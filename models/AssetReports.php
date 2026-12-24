<?php
/**
 * DCW Engage - quarterly usage reports: opening them, submitting, review and reminders.
 * Part of AssetModel, moved out unchanged (#391). It uses AssetModel's $pdo and private helpers.
 */
trait AssetReports
{
    // ======================================================================================================
    // Phase 2: quarterly reports
    // ======================================================================================================
    //
    // On the first day of each calendar quarter (Jan, Apr, Jul, Oct) the daily job opens a report for every ACTIVE loan
    // to a member that existed before the quarter began. Owner-held loans are skipped (live role check), and a report
    // already open for someone who has since become an owner is deleted. A loan that has been recalled, or that a picker
    // has collected, is skipped too (its holder's reporting duty is over). The member has REPORT_DAYS to answer.
    // Reminders go out once each: when the report opens, 7 days before it is due, on the due date, 7 and 14 days late.
    // At 14 days late staff get one alert (claimed separately, so it is sent once even if the member's email keeps failing).
    // The unique keys (asset_reports: loan, period; asset_reminders: loan, kind, ref) make the job safe to run twice.

    public const REPORT_DAYS  = 14;
    public const USAGE_LEVELS = ['Not used', 'Occasionally', 'Regularly', 'Daily'];
    private const STAGES = ['report_open', 'report_due_soon', 'report_due', 'report_late_7', 'report_late_14'];
    private const STAGE_MAIL = ['report_open' => 'open', 'report_due_soon' => 'soon', 'report_due' => 'due', 'report_late_7' => 'late', 'report_late_14' => 'late'];

    /** @return array{period:string, start:string} the calendar quarter a date falls in */
    public static function quarterOf(DateTimeImmutable $d): array
    {
        $q = (int) ceil(((int) $d->format('n')) / 3);
        return ['period' => $d->format('Y') . '-Q' . $q, 'start' => $d->setDate((int) $d->format('Y'), ($q - 1) * 3 + 1, 1)->format('Y-m-d')];
    }

    public function getReport(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT r.*, l.holder_type, l.holder_member_id, l.asset_id, l.status AS loan_status, l.condition_at_issue, a.tag, a.make_model
                                     FROM asset_reports r JOIN asset_loans l ON l.id = r.loan_id JOIN assets a ON a.id = l.asset_id WHERE r.id = :id');
        $st->execute([':id' => $id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if ($r && $r['holder_member_id']) $r['holder_name'] = $this->memberNames([$r['holder_member_id']])[$r['holder_member_id']] ?? '';
        return $r ?: null;
    }

    /** A member's own reports, newest first. */
    public function reportsForMember(string $memberId): array
    {
        $st = $this->pdo->prepare("SELECT r.*, a.tag, a.make_model FROM asset_reports r JOIN asset_loans l ON l.id = r.loan_id JOIN assets a ON a.id = l.asset_id
                                    WHERE l.holder_type = 'member' AND l.holder_member_id = :m ORDER BY r.id DESC");
        $st->execute([':m' => strtoupper(trim($memberId))]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Staff list. $filter: 'attention' (submitted and flagged but not reviewed, or overdue), 'open' (not submitted yet),
     * 'all'. Each row has 'overdue' (bool).
     */
    public function reportsList(string $filter = 'attention'): array
    {
        $today = $this->today();
        $where = ['attention' => '(r.submitted_at IS NOT NULL AND r.flagged = 1 AND r.reviewed_at IS NULL) OR (r.submitted_at IS NULL AND r.due_on < :t)',
                  'open' => 'r.submitted_at IS NULL', 'all' => '1=1'][$filter] ?? '1=1';
        $st = $this->pdo->prepare("SELECT r.*, l.holder_member_id, a.tag, a.make_model, a.id AS asset_id FROM asset_reports r
                                    JOIN asset_loans l ON l.id = r.loan_id JOIN assets a ON a.id = l.asset_id
                                   WHERE $where ORDER BY r.due_on ASC, r.id DESC LIMIT 300");
        $st->execute($filter === 'attention' ? [':t' => $today] : []);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $names = $this->memberNames(array_filter(array_column($rows, 'holder_member_id')));
        foreach ($rows as &$r) {
            $r['holder_name'] = $names[$r['holder_member_id']] ?? '';
            $r['overdue'] = $r['submitted_at'] === null && (string) $r['due_on'] < $today;
        }
        unset($r);
        return $rows;
    }

    /** Reports that need staff: flagged and unreviewed, or overdue. For the dashboard badge. */
    public function reportAttentionCount(): int
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM asset_reports r WHERE (r.submitted_at IS NOT NULL AND r.flagged = 1 AND r.reviewed_at IS NULL)
                                      OR (r.submitted_at IS NULL AND r.due_on < :t)');
        $st->execute([':t' => $this->today()]);
        return (int) $st->fetchColumn();
    }

    /** The member's report for this loan that is still to be filled in, or null. */
    public function openReportForLoan(int $loanId): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM asset_reports WHERE loan_id = :l AND submitted_at IS NULL ORDER BY id DESC LIMIT 1');
        $st->execute([':l' => $loanId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * A member submits their own report. $in: used_where, usage_level, evidence_url (optional), condition_now,
     * still_needed ('yes'|'no'), notes (optional). It is flagged for staff when the gadget is damaged or needs repair,
     * is no longer needed, or was not used.
     */
    public function submitReport(int $reportId, string $memberId, array $in): array
    {
        $mid = strtoupper(trim($memberId));
        $r = $this->getReport($reportId);
        if (!$r || $r['holder_type'] !== 'member' || strtoupper((string) $r['holder_member_id']) !== $mid || $r['loan_status'] !== 'Active' || $r['submitted_at'] !== null) {
            return ['ok' => false, 'error' => 'This report is not waiting for you.'];
        }
        $where = trim((string) ($in['used_where'] ?? ''));
        if ($where === '' || mb_strlen($where) > 1000) return ['ok' => false, 'error' => 'Say where and how you used the gadget (up to 1000 characters).'];
        $level = (string) ($in['usage_level'] ?? '');
        if (!in_array($level, self::USAGE_LEVELS, true)) return ['ok' => false, 'error' => 'Choose how often you used it.'];
        $cond = (string) ($in['condition_now'] ?? '');
        if (!in_array($cond, self::CONDITIONS, true)) return ['ok' => false, 'error' => 'Choose its condition now.'];
        $need = (string) ($in['still_needed'] ?? '');
        if (!in_array($need, ['yes', 'no'], true)) return ['ok' => false, 'error' => 'Say whether you still need it.'];
        $url = trim((string) ($in['evidence_url'] ?? ''));
        if ($url !== '' && (!preg_match('#^https?://\S+$#i', $url) || mb_strlen($url) > 500)) return ['ok' => false, 'error' => 'The link must start with http:// or https://.'];
        $notes = trim((string) ($in['notes'] ?? ''));
        if (mb_strlen($notes) > 1000) return ['ok' => false, 'error' => 'The notes are too long.'];

        $flagged = in_array($cond, ['Needs repair', 'Damaged'], true) || $need === 'no' || $level === 'Not used';
        $st = $this->pdo->prepare(
            'UPDATE asset_reports SET submitted_at = :n, used_where = :w, usage_level = :u, evidence_url = :e, condition_now = :c,
                    still_needed = :sn, notes = :no, flagged = :f WHERE id = :id AND submitted_at IS NULL'
        );
        $st->execute([':n' => gmdate('Y-m-d H:i:s'), ':w' => $where, ':u' => $level, ':e' => $url !== '' ? $url : null, ':c' => $cond,
                      ':sn' => $need === 'yes' ? 1 : 0, ':no' => $notes !== '' ? $notes : null, ':f' => $flagged ? 1 : 0, ':id' => $reportId]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'This report was already submitted.'];
        $this->event((int) $r['asset_id'], (int) $r['loan_id'], 'report', $r['period'] . ': ' . $level . ', ' . $cond . ($flagged ? ' (flagged)' : ''), $mid);
        return ['ok' => true, 'flagged' => $flagged];
    }

    /** Staff mark a submitted report as looked at. */
    public function reviewReport(int $reportId, string $actor): array
    {
        $st = $this->pdo->prepare('UPDATE asset_reports SET reviewed_by = :by, reviewed_at = :n WHERE id = :id AND submitted_at IS NOT NULL AND reviewed_at IS NULL');
        $st->execute([':by' => $actor, ':n' => gmdate('Y-m-d H:i:s'), ':id' => $reportId]);
        return $st->rowCount() === 1 ? ['ok' => true] : ['ok' => false, 'error' => 'That report is not waiting for review.'];
    }

    // ---- The daily job ---------------------------------------------------------------------------

    /** Open this quarter's reports. Safe to run any number of times. @return array{created:int, cancelled:int} */
    public function createDueReports(): array
    {
        $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata'));
        $q = self::quarterOf($today);
        // Normally quarter start + 14 days. The first run in a quarter that has already begun gets a full window.
        $due = max((new DateTimeImmutable($q['start']))->modify('+' . self::REPORT_DAYS . ' days'), $today->modify('+' . self::REPORT_DAYS . ' days'))->format('Y-m-d');
        $created = $cancelled = 0;

        $ins = $this->pdo->prepare('INSERT IGNORE INTO asset_reports (loan_id, period, due_on) VALUES (:l, :p, :d)');
        $del = $this->pdo->prepare('DELETE FROM asset_reports WHERE loan_id = :l AND submitted_at IS NULL');
        $loans = $this->pdo->query("SELECT * FROM asset_loans WHERE status = 'Active' AND holder_type = 'member'")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($loans as $l) {
            if (!empty($l['recall_requested_at']) || !empty($l['custodian_member_id'])) continue;   // recalled, or a picker has it
            if ($this->holderIsExempt($l)) { $del->execute([':l' => $l['id']]); $cancelled += $del->rowCount(); continue; }
            if ((string) $l['issued_on'] >= $q['start']) continue;   // issued this quarter: first report next quarter
            $ins->execute([':l' => $l['id'], ':p' => $q['period'], ':d' => $due]);
            $created += $ins->rowCount();
        }
        return ['created' => $created, 'cancelled' => $cancelled];
    }

    /**
     * Send the reminder each open report has reached, once. If the job was down for days only the latest stage is
     * emailed (earlier ones are recorded without an email). Loans that are recalled, or that a picker holds, get none.
     * A failed email is tried again the next day; the last stage is tried again for 3 days, then given up and written
     * to the app log. The staff alert at 14 days late is claimed on its own, so it goes out once whatever happens to
     * the member's email.
     * @return array{sent:int, escalations:list<array>}
     */
    public function sendReminders(): array
    {
        $todayStr = $this->today();
        $today = new DateTimeImmutable($todayStr);
        $rows = $this->pdo->query(
            "SELECT r.id, r.loan_id, r.period, r.due_on, l.holder_member_id, a.tag, a.make_model
               FROM asset_reports r JOIN asset_loans l ON l.id = r.loan_id JOIN assets a ON a.id = l.asset_id
              WHERE r.submitted_at IS NULL AND l.status = 'Active' AND l.holder_type = 'member'
                AND l.recall_requested_at IS NULL AND l.custodian_member_id IS NULL"
        )->fetchAll(PDO::FETCH_ASSOC);

        $have = $this->pdo->prepare('SELECT kind FROM asset_reminders WHERE loan_id = :l AND ref = :r');
        $claim = $this->pdo->prepare('INSERT IGNORE INTO asset_reminders (loan_id, kind, ref, sent_at) VALUES (:l, :k, :r, :n)');
        $drop = $this->pdo->prepare('DELETE FROM asset_reminders WHERE loan_id = :l AND kind = :k AND ref = :r');
        $names = $this->memberNames(array_column($rows, 'holder_member_id'));
        $sent = 0; $escal = [];

        foreach ($rows as $r) {
            $due = new DateTimeImmutable((string) $r['due_on']);
            $idx = 0;
            if ($today >= $due->modify('-7 days'))  $idx = 1;
            if ($today >= $due)                     $idx = 2;
            if ($today >= $due->modify('+7 days'))  $idx = 3;
            if ($today >= $due->modify('+14 days')) $idx = 4;

            if ($idx === 4 && $this->claimOnce((int) $r['loan_id'], 'report_late_14_staff', (string) $r['period'])) {
                $escal[] = ['tag' => (string) $r['tag'], 'gadget' => (string) $r['make_model'], 'member_id' => (string) $r['holder_member_id'],
                            'name' => $names[$r['holder_member_id']] ?? '', 'due' => date('j M Y', strtotime((string) $r['due_on']))];
            }

            $have->execute([':l' => $r['loan_id'], ':r' => $r['period']]);
            $done = array_flip($have->fetchAll(PDO::FETCH_COLUMN));
            $top = self::STAGES[$idx];
            $topClaimed = false;
            for ($i = 0; $i <= $idx; $i++) {
                $k = self::STAGES[$i];
                if (isset($done[$k])) continue;
                $claim->execute([':l' => $r['loan_id'], ':k' => $k, ':r' => $r['period'], ':n' => gmdate('Y-m-d H:i:s')]);
                if ($k === $top && $claim->rowCount() === 1) $topClaimed = true;
            }
            if (!$topClaimed) continue;

            $ok = $this->mailMember((string) $r['holder_member_id'], 'sendAssetReportReminder',
                                    [(string) $r['tag'], self::STAGE_MAIL[$top], date('j M Y', strtotime((string) $r['due_on']))]);
            if ($ok) { $sent++; continue; }
            if ($idx < 4 || $today < $due->modify('+17 days')) {
                $drop->execute([':l' => $r['loan_id'], ':k' => $top, ':r' => $r['period']]);   // try again tomorrow
            } else {
                $this->log('report reminder email to ' . $r['holder_member_id'] . ' (' . $r['tag'] . ', ' . $r['period'] . ') failed for 3 days; giving up');
            }
        }
        return ['sent' => $sent, 'escalations' => $escal];
    }
}
