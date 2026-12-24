<?php
/**
 * DCW Engage - recalls, gadgets lost on loan, and defaults.
 * Part of AssetModel, moved out unchanged (#391). It uses AssetModel's $pdo and private helpers.
 */
trait AssetRecalls
{
    // ======================================================================================================
    // Phase 3: recalls, lost on loan, returns, export
    // ======================================================================================================
    //
    // Staff recall a gadget (reason + due date, 7 days by default). The gadget becomes "Return requested", an
    // asset_recalls row is opened, and the holder is emailed and sees a banner in My gadgets with the recall chat.
    // Staff can ask another member to collect it (assignPickup, below). Staff record the return with receive().
    // Reminders: 2 days before the due date, the day after, and 7 days after (that last one also alerts the owners).
    // They go to whoever has the gadget: the holder, or the picker once the picker has collected it.
    // A recall can be cancelled (not after a collection: reverse that first). Every type is handover-only today.
    // DCW does not cover courier costs, so no type allows shipping today; handovers happen in person (at a Mehfil-e-Wiki, not at an online Conversation Hour).

    public const RECALL_REASONS = [
        'inactive'      => 'Not in active use',
        'no_report'     => 'Quarterly report not submitted',
        'project_ended' => 'Project or event ended',
        'reallocation'  => 'Needed elsewhere',
        'repair'        => 'Needs repair or inspection',
    ];
    public const RECALL_DEFAULT_DAYS = 7;
    public const RECALL_MAX_DAYS     = 60;
    private const RECALL_STAGES = ['recall_due_soon', 'recall_late', 'recall_final'];
    private const RECALL_MAIL   = ['recall_due_soon' => 'soon', 'recall_late' => 'late', 'recall_final' => 'final'];

    private function openRecallRow(int $loanId): ?array
    {
        $st = $this->pdo->prepare("SELECT * FROM asset_recalls WHERE loan_id = :l AND status = 'Open' ORDER BY id DESC LIMIT 1");
        $st->execute([':l' => $loanId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function openPickupRow(int $recallId): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM asset_pickups WHERE open_recall_id = :r LIMIT 1');
        $st->execute([':r' => $recallId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Staff start a recall on an active loan. @return array{ok:bool, error?:string, emailed?:?bool} */
    public function recall(int $loanId, string $reason, string $dueOn, string $note, string $actor): array
    {
        if (!isset(self::RECALL_REASONS[$reason])) return ['ok' => false, 'error' => 'Choose the reason for the recall.'];
        $today = $this->today();
        $dueOn = trim($dueOn);
        if ($dueOn === '') {
            $dueOn = (new DateTimeImmutable($today))->modify('+' . self::RECALL_DEFAULT_DAYS . ' days')->format('Y-m-d');
        } else {
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $dueOn);
            if (!$d || $d->format('Y-m-d') !== $dueOn || $dueOn < $today || $dueOn > (new DateTimeImmutable($today))->modify('+' . self::RECALL_MAX_DAYS . ' days')->format('Y-m-d')) {
                return ['ok' => false, 'error' => 'Choose a return date from today up to ' . self::RECALL_MAX_DAYS . ' days away.'];
            }
        }
        $note = mb_substr(trim($note), 0, 500);

        $l0 = $this->getLoan($loanId);
        if (!$l0) return ['ok' => false, 'error' => 'That loan no longer exists.'];
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM assets WHERE id = :id FOR UPDATE')->execute([':id' => $l0['asset_id']]);
            $st = $this->pdo->prepare('SELECT * FROM asset_loans WHERE id = :id FOR UPDATE');
            $st->execute([':id' => $loanId]);
            $l = $st->fetch(PDO::FETCH_ASSOC);
            if (!$l || $l['status'] !== 'Active') { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'Only an active loan can be recalled.']; }
            if ($l['recall_requested_at'] !== null) { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'This gadget has already been recalled.']; }

            $this->pdo->prepare('UPDATE asset_loans SET recall_reason = :r, recall_requested_at = :n, recall_requested_by = :by, recall_due_on = :d WHERE id = :id')
                ->execute([':r' => $reason, ':n' => $now, ':by' => $actor, ':d' => $dueOn, ':id' => $loanId]);
            $this->pdo->prepare("INSERT INTO asset_recalls (loan_id, reason, requested_at, requested_by, due_on) VALUES (:l, :r, :n, :by, :d)")
                ->execute([':l' => $loanId, ':r' => $reason, ':n' => $now, ':by' => $actor, ':d' => $dueOn]);
            $this->pdo->prepare("UPDATE assets SET status = 'Return requested' WHERE id = :id AND status = 'Issued'")->execute([':id' => $l0['asset_id']]);
            $this->pdo->prepare('INSERT IGNORE INTO asset_reminders (loan_id, kind, ref, sent_at) VALUES (:l, :k, :r, :n)')
                ->execute([':l' => $loanId, ':k' => 'recall_notice', ':r' => $dueOn, ':n' => $now]);
            $this->event((int) $l0['asset_id'], $loanId, 'recalled', self::RECALL_REASONS[$reason] . ', due back ' . $dueOn . ($note !== '' ? '. ' . $note : ''), $actor);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('recall failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not start the recall.'];
        }
        $this->audit($actor, 'assets.recall', (string) $l0['tag'], self::RECALL_REASONS[$reason] . ', due ' . $dueOn);
        $emailed = null;
        if ($l0['holder_type'] === 'member') {
            $emailed = $this->mailMember((string) $l0['holder_member_id'], 'sendAssetRecall',
                [(string) $l0['tag'], (string) $l0['make_model'], date('j M Y', strtotime($dueOn)), self::RECALL_REASONS[$reason], (int) ($l0['agreement_version'] ?? 0) >= self::DEFAULT_MIN_AGREEMENT]);
        }
        return ['ok' => true, 'emailed' => $emailed];
    }

    /**
     * Staff withdraw a recall. The gadget goes back to "Issued". Refused once a picker has collected it (reverse that first).
     * The open pickup is cleared and the picker is told. The chat is kept until the retention job deletes it.
     */
    public function cancelRecall(int $loanId, string $actor): array
    {
        $l0 = $this->getLoan($loanId);
        if (!$l0) return ['ok' => false, 'error' => 'That loan no longer exists.'];
        $pickerToTell = null;
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM assets WHERE id = :id FOR UPDATE')->execute([':id' => $l0['asset_id']]);
            $st = $this->pdo->prepare('SELECT * FROM asset_loans WHERE id = :id FOR UPDATE');
            $st->execute([':id' => $loanId]);
            $l = $st->fetch(PDO::FETCH_ASSOC);
            if (!$l || $l['status'] !== 'Active' || $l['recall_requested_at'] === null) { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'There is no recall to cancel.']; }
            if (!empty($l['custodian_member_id'])) {
                $this->pdo->rollBack();
                return ['ok' => false, 'error' => 'A picker has already collected the gadget. Reverse the collection first, or record the return.'];
            }
            $rc = $this->openRecallRow($loanId);
            $pk = $rc ? $this->openPickupRow((int) $rc['id']) : null;
            if ($pk) $pickerToTell = (string) $pk['picker_member_id'];

            $this->pdo->prepare("UPDATE asset_loans SET recall_reason = NULL, recall_requested_at = NULL, recall_requested_by = NULL, recall_due_on = NULL,
                    return_method = NULL, return_tracking = NULL, handover_proposal = NULL, picker_member_id = NULL, pickup_note = NULL, pickup_set_at = NULL
                    WHERE id = :id")->execute([':id' => $loanId]);
            $this->pdo->prepare("UPDATE assets SET status = 'Issued' WHERE id = :id AND status = 'Return requested'")->execute([':id' => $l0['asset_id']]);
            $this->pdo->prepare("DELETE FROM asset_reminders WHERE loan_id = :l AND kind LIKE 'recall\\_%'")->execute([':l' => $loanId]);
            $this->closeRecallRecords($loanId, 'Cancelled', false, $actor);
            $this->event((int) $l0['asset_id'], $loanId, 'recall_cancelled', '', $actor);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('cancelRecall failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not cancel the recall.'];
        }
        $this->audit($actor, 'assets.recall_cancel', (string) $l0['tag'], '');
        if ($pickerToTell) $this->mailMember($pickerToTell, 'sendAssetPickupUpdate', [(string) $l0['tag'], 'cancelled', '']);
        return ['ok' => true];
    }

    /** Staff close a loan because the gadget was lost or never came back. The gadget becomes Lost and leaves the public register. */
    public function markLost(int $loanId, string $note, string $actor): array
    {
        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 1000) return ['ok' => false, 'error' => 'Say what happened (up to 1000 characters).'];
        $l0 = $this->getLoan($loanId);
        if (!$l0) return ['ok' => false, 'error' => 'That loan no longer exists.'];
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM assets WHERE id = :id FOR UPDATE')->execute([':id' => $l0['asset_id']]);
            $u = $this->pdo->prepare("UPDATE asset_loans SET status = 'Returned', open_asset_id = NULL, open_member_id = NULL, returned_at = :n, received_by = :by, return_note = :note
                                       WHERE id = :id AND status <> 'Returned'");
            $u->execute([':n' => gmdate('Y-m-d H:i:s'), ':by' => $actor, ':note' => 'Lost or not returned: ' . mb_substr($note, 0, 950), ':id' => $loanId]);
            if ($u->rowCount() !== 1) { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'That loan is already closed.']; }
            $this->pdo->prepare("UPDATE assets SET status = 'Lost', visibility = 'hidden' WHERE id = :id")->execute([':id' => $l0['asset_id']]);
            $this->pdo->prepare('DELETE FROM asset_reports WHERE loan_id = :l AND submitted_at IS NULL')->execute([':l' => $loanId]);
            $this->closeRecallRecords($loanId, 'Completed', false, $actor);
            $with = !empty($l0['custodian_member_id']) ? ' (with the picker ' . strtoupper((string) $l0['custodian_member_id']) . ')' : '';
            $this->event((int) $l0['asset_id'], $loanId, 'lost', mb_substr($note, 0, 400) . $with, $actor);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('markLost failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not record it.'];
        }
        $this->audit($actor, 'assets.lost', (string) $l0['tag'], mb_substr($note, 0, 200));
        return ['ok' => true];
    }

    /** Recalls past their due date, for the staff badge. */
    public function overdueRecallCount(): int
    {
        $st = $this->pdo->prepare("SELECT COUNT(*) FROM asset_loans WHERE status = 'Active' AND recall_requested_at IS NOT NULL AND recall_due_on < :t");
        $st->execute([':t' => $this->today()]);
        return (int) $st->fetchColumn();
    }

    /**
     * Daily: remind whoever has a recalled gadget (the holder, or the picker once they have collected it), once each:
     * 2 days before the due date, the day after, and 7 days after. Only the latest stage is emailed if the job was down.
     * A recall made within 2 days of the due date skips the "soon" stage (the notice already gave the date).
     * The owners' alert at 7 days after is claimed on its own, so it goes out once. A failed email is tried again the next
     * day; the last stage for 3 days, then it is given up and logged.
     * @return array{sent:int, final:list<array>}
     */
    public function sendRecallReminders(): array
    {
        $today = new DateTimeImmutable($this->today());
        $rows = $this->pdo->query(
            "SELECT l.id, l.holder_member_id, l.custodian_member_id, l.recall_due_on, l.recall_reason, l.recall_requested_at, l.agreement_version, a.tag, a.make_model
               FROM asset_loans l JOIN assets a ON a.id = l.asset_id
              WHERE l.status = 'Active' AND l.recall_requested_at IS NOT NULL AND l.holder_type = 'member'"
        )->fetchAll(PDO::FETCH_ASSOC);

        $have = $this->pdo->prepare('SELECT kind FROM asset_reminders WHERE loan_id = :l AND ref = :r');
        $claim = $this->pdo->prepare('INSERT IGNORE INTO asset_reminders (loan_id, kind, ref, sent_at) VALUES (:l, :k, :r, :n)');
        $drop = $this->pdo->prepare('DELETE FROM asset_reminders WHERE loan_id = :l AND kind = :k AND ref = :r');
        $names = $this->memberNames(array_merge(array_column($rows, 'holder_member_id'), array_filter(array_column($rows, 'custodian_member_id'))));
        $sent = 0; $final = [];

        foreach ($rows as $r) {
            $due = new DateTimeImmutable((string) $r['recall_due_on']);
            $idx = -1;
            if ($today >= $due->modify('-2 days')) $idx = 0;
            if ($today >  $due)                    $idx = 1;
            if ($today >= $due->modify('+7 days')) $idx = 2;
            if ($idx < 0) continue;

            $ref = (string) $r['recall_due_on'];
            $target = !empty($r['custodian_member_id']) ? (string) $r['custodian_member_id'] : (string) $r['holder_member_id'];

            if ($idx === 2 && $this->claimOnce((int) $r['id'], 'recall_final_staff', $ref)) {
                $final[] = ['tag' => (string) $r['tag'], 'gadget' => (string) $r['make_model'], 'member_id' => $target,
                            'name' => ($names[$target] ?? '') . (!empty($r['custodian_member_id']) ? ' (collector)' : ''), 'due' => date('j M Y', strtotime($ref))];
            }

            $reqDay = new DateTimeImmutable(substr((string) $r['recall_requested_at'], 0, 10));
            if ($idx === 0 && $reqDay >= $due->modify('-2 days')) continue;

            $have->execute([':l' => $r['id'], ':r' => $ref]);
            $done = array_flip($have->fetchAll(PDO::FETCH_COLUMN));
            $top = self::RECALL_STAGES[$idx];
            $topClaimed = false;
            for ($i = 0; $i <= $idx; $i++) {
                $k = self::RECALL_STAGES[$i];
                if (isset($done[$k])) continue;
                $claim->execute([':l' => $r['id'], ':k' => $k, ':r' => $ref, ':n' => gmdate('Y-m-d H:i:s')]);
                if ($k === $top && $claim->rowCount() === 1) $topClaimed = true;
            }
            if (!$topClaimed) continue;

            $ok = $this->mailMember($target, 'sendAssetRecallReminder', [(string) $r['tag'], self::RECALL_MAIL[$top], date('j M Y', strtotime($ref)), empty($r['custodian_member_id']) && (int) $r['agreement_version'] >= self::DEFAULT_MIN_AGREEMENT]);
            if ($ok) { $sent++; continue; }
            if ($idx < 2 || $today < $due->modify('+10 days')) {
                $drop->execute([':l' => $r['id'], ':k' => $top, ':r' => $ref]);   // try again tomorrow
            } else {
                $this->log('recall reminder email to ' . $target . ' (' . $r['tag'] . ') failed for 3 days; giving up');
            }
        }
        return ['sent' => $sent, 'final' => $final];
    }

    public const DEFAULT_AFTER_DAYS      = 3;
    public const DEFAULT_MIN_AGREEMENT   = 3;
    public const REMIND_COOLDOWN_HOURS   = 24;

    /** True while the member has a confirmed, unlifted default. Fails OPEN if the table is missing (logged), so a missed migration cannot lock everyone out. */
    public function isDefaulted(string $memberId): bool
    {
        try {
            $st = $this->pdo->prepare("SELECT 1 FROM asset_defaults WHERE member_id = :m AND status = 'Defaulted' LIMIT 1");
            $st->execute([':m' => strtoupper(trim($memberId))]);
            return $st->fetchColumn() !== false;
        } catch (Throwable $e) {
            $this->log('isDefaulted failed: ' . $e->getMessage());
            return false;
        }
    }

    /** The default record of one loan, or null. */
    public function defaultFor(int $loanId): ?array
    {
        try {
            $st = $this->pdo->prepare('SELECT * FROM asset_defaults WHERE loan_id = :l');
            $st->execute([':l' => $loanId]);
            return $st->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable $e) {
            $this->log('defaultFor failed: ' . $e->getMessage());
            return null;
        }
    }

    /** Every default record of one member, newest first, for the member's profile (staff only). */
    public function defaultsForMember(string $memberId): array
    {
        try {
            $st = $this->pdo->prepare(
                'SELECT d.*, a.tag, a.make_model FROM asset_defaults d JOIN asset_loans l ON l.id = d.loan_id JOIN assets a ON a.id = l.asset_id
                  WHERE d.member_id = :m ORDER BY d.id DESC'
            );
            $st->execute([':m' => strtoupper(trim($memberId))]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $this->log('defaultsForMember failed: ' . $e->getMessage());
            return [];
        }
    }

    /** What the MEMBER may see about their own defaults: only confirmed, unlifted ones (tag, gadget, since). */
    public function memberDefaultState(string $memberId): array
    {
        try {
            $st = $this->pdo->prepare(
                "SELECT a.tag, a.make_model, d.decided_at FROM asset_defaults d JOIN asset_loans l ON l.id = d.loan_id JOIN assets a ON a.id = l.asset_id
                  WHERE d.member_id = :m AND d.status = 'Defaulted' ORDER BY d.id DESC"
            );
            $st->execute([':m' => strtoupper(trim($memberId))]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $this->log('memberDefaultState failed: ' . $e->getMessage());
            return [];
        }
    }

    /** Flagged and confirmed defaults, oldest first, for the staff Loans view. Each row: default fields, tag, make_model, asset_id, loan_status, member_name. */
    public function defaultsToAct(): array
    {
        try {
            $rows = $this->pdo->query(
                "SELECT d.*, a.tag, a.make_model, a.id AS asset_id, l.status AS loan_status
                   FROM asset_defaults d JOIN asset_loans l ON l.id = d.loan_id JOIN assets a ON a.id = l.asset_id
                  WHERE d.status IN ('Flagged','Defaulted') ORDER BY (d.status = 'Flagged') DESC, d.id ASC LIMIT 200"
            )->fetchAll(PDO::FETCH_ASSOC);
            $names = $this->memberNames(array_column($rows, 'member_id'));
            foreach ($rows as &$r) $r['member_name'] = $names[$r['member_id']] ?? '';
            unset($r);
            return $rows;
        } catch (Throwable $e) {
            $this->log('defaultsToAct failed: ' . $e->getMessage());
            return [];
        }
    }

    /** Flags waiting for a staff decision, for the staff attention badge. */
    public function defaultsAwaitingStaffCount(): int
    {
        try {
            return (int) $this->pdo->query("SELECT COUNT(*) FROM asset_defaults WHERE status = 'Flagged'")->fetchColumn();
        } catch (Throwable $e) {
            $this->log('defaultsAwaitingStaffCount failed: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Daily: flag recalled loans still with their holder DEFAULT_AFTER_DAYS after the due date. Once per loan. Returns the staff
     * alert rows (tag, gadget, issue) for the loans flagged now.
     */
    public function defaultFlags(): array
    {
        $out = [];
        try {
            $today = new DateTimeImmutable($this->today());
            $st = $this->pdo->prepare(
                "SELECT r.id AS recall_id, l.id AS loan_id, l.holder_member_id, r.due_on, a.tag, a.make_model,
                        EXISTS(SELECT 1 FROM asset_loan_messages m WHERE m.recall_id = r.id AND m.sender IN ('holder','member') AND m.hidden_at IS NULL) AS replied
                   FROM asset_recalls r JOIN asset_loans l ON l.id = r.loan_id JOIN assets a ON a.id = l.asset_id
                  WHERE r.status = 'Open' AND l.status = 'Active' AND l.holder_type = 'member' AND l.custodian_member_id IS NULL
                    AND l.agreement_version >= :v AND l.agreement_ack_at IS NOT NULL AND r.requested_at > l.agreement_ack_at AND r.due_on <= :cut"
            );
            $st->execute([':v' => self::DEFAULT_MIN_AGREEMENT, ':cut' => $today->modify('-' . self::DEFAULT_AFTER_DAYS . ' days')->format('Y-m-d')]);
            $ins = $this->pdo->prepare("INSERT IGNORE INTO asset_defaults (loan_id, recall_id, member_id, status, flagged_at) VALUES (:l, :r, :m, 'Flagged', :n)");
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $ins->execute([':l' => $r['loan_id'], ':r' => $r['recall_id'], ':m' => $r['holder_member_id'], ':n' => gmdate('Y-m-d H:i:s')]);
                if ($ins->rowCount() !== 1) continue;
                $late = (int) $today->diff(new DateTimeImmutable((string) $r['due_on']))->days;
                $out[] = ['tag' => (string) $r['tag'], 'gadget' => (string) $r['make_model'],
                          'issue' => 'Overdue by ' . $late . ' days and ' . ($r['replied'] ? 'the holder has written in the thread' : 'the holder has not replied') . '. Confirm or dismiss the default'];
            }
        } catch (Throwable $e) {
            $this->log('defaultFlags failed: ' . $e->getMessage());
        }
        return $out;
    }

    /** Load a default row and its gadget for a decision, locked. Caller owns the transaction. */
    private function lockedDefault(int $loanId): ?array
    {
        $st = $this->pdo->prepare(
            'SELECT d.*, l.asset_id, a.tag FROM asset_defaults d JOIN asset_loans l ON l.id = d.loan_id JOIN assets a ON a.id = l.asset_id WHERE d.loan_id = :l FOR UPDATE'
        );
        $st->execute([':l' => $loanId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Staff confirm a flagged default. $reason is internal (recorded on the profile) and required. */
    public function confirmDefault(int $loanId, string $actor, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) return ['ok' => false, 'error' => 'Say why you are recording this default (up to 500 characters). It is kept on the member\'s profile.'];
        $this->pdo->beginTransaction();
        try {
            $d = $this->lockedDefault($loanId);
            if (!$d || $d['status'] !== 'Flagged') { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'There is no flagged default on this loan waiting for a decision.']; }
            $this->pdo->prepare("UPDATE asset_defaults SET status = 'Defaulted', decided_at = :n, decided_by = :a, reason = :r WHERE id = :id")
                ->execute([':n' => gmdate('Y-m-d H:i:s'), ':a' => mb_substr($actor, 0, 255), ':r' => $reason, ':id' => $d['id']]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('confirmDefault failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not save that. Please try again.'];
        }
        $this->event((int) $d['asset_id'], $loanId, 'default_confirmed', $reason, $actor);
        $this->audit($actor, 'asset_default_confirmed', (string) $d['tag'], $reason);
        if ($rc = $this->openRecallRow($loanId)) $this->systemMessage($loanId, (int) $rc['id'], null, 'The DCW team has recorded this loan as in default. New gadget loans are on hold until the DCW team lifts it.');
        $emailed = $this->mailMember((string) $d['member_id'], 'sendAssetDefaultNotice', [(string) $d['tag']]);
        return ['ok' => true, 'emailed' => $emailed];
    }

    /** Staff decide a flag is not a default. */
    public function dismissDefault(int $loanId, string $actor, string $note): array
    {
        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 500) return ['ok' => false, 'error' => 'Say why this is not a default (up to 500 characters).'];
        $this->pdo->beginTransaction();
        try {
            $d = $this->lockedDefault($loanId);
            if (!$d || $d['status'] !== 'Flagged') { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'There is no flagged default on this loan waiting for a decision.']; }
            $this->pdo->prepare("UPDATE asset_defaults SET status = 'Dismissed', decided_at = :n, decided_by = :a, reason = :r WHERE id = :id")
                ->execute([':n' => gmdate('Y-m-d H:i:s'), ':a' => mb_substr($actor, 0, 255), ':r' => $note, ':id' => $d['id']]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('dismissDefault failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not save that. Please try again.'];
        }
        $this->event((int) $d['asset_id'], $loanId, 'default_dismissed', $note, $actor);
        $this->audit($actor, 'asset_default_dismissed', (string) $d['tag'], $note);
        return ['ok' => true];
    }

    /**
     * Staff lift a confirmed default. A default never expires by itself: the member writes to DCW Support first, and $note
     * records what they said or what staff decided. Returning the gadget does NOT lift it.
     */
    public function clearDefault(int $loanId, string $actor, string $note): array
    {
        $note = trim($note);
        if ($note === '' || mb_strlen($note) > 500) return ['ok' => false, 'error' => 'Record what the member told DCW Support, or why you are lifting it (up to 500 characters).'];
        $this->pdo->beginTransaction();
        try {
            $d = $this->lockedDefault($loanId);
            if (!$d || $d['status'] !== 'Defaulted') { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'This loan has no default to lift.']; }
            $this->pdo->prepare("UPDATE asset_defaults SET status = 'Cleared', cleared_at = :n, cleared_by = :a, clear_note = :c WHERE id = :id")
                ->execute([':n' => gmdate('Y-m-d H:i:s'), ':a' => mb_substr($actor, 0, 255), ':c' => $note, ':id' => $d['id']]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('clearDefault failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not save that. Please try again.'];
        }
        $this->event((int) $d['asset_id'], $loanId, 'default_cleared', $note, $actor);
        $this->audit($actor, 'asset_default_cleared', (string) $d['tag'], $note);
        $emailed = $this->mailMember((string) $d['member_id'], 'sendAssetDefaultCleared', [(string) $d['tag']]);
        return ['ok' => true, 'emailed' => $emailed];
    }

    /** Staff remind the holder of an overdue recall. Once per REMIND_COOLDOWN_HOURS. @return array{ok:bool, error?:string} */
    public function remindHolder(int $loanId, string $actor): array
    {
        $l = $this->recalledMemberLoan($loanId);
        if (!$l) return ['ok' => false, 'error' => 'There is no recalled loan to a member here.'];
        if (!empty($l['custodian_member_id'])) return ['ok' => false, 'error' => 'The collector has the gadget now, so the holder is no longer the one to remind.'];
        $due = (string) $l['recall_due_on'];
        $today = $this->today();
        if ($due === '' || $due >= $today) return ['ok' => false, 'error' => 'This recall is not overdue yet.'];

        // The database's own clock does the sums, so a server time zone cannot skew the cooldown.
        $st = $this->pdo->prepare("SELECT TIMESTAMPDIFF(SECOND, MAX(created_at), NOW()) FROM asset_events WHERE loan_id = :l AND event = 'holder_reminded'");
        $st->execute([':l' => $loanId]);
        $ago = $st->fetchColumn();
        if ($ago !== false && $ago !== null) {
            $wait = self::REMIND_COOLDOWN_HOURS * 3600 - (int) $ago;
            if ($wait > 0) return ['ok' => false, 'error' => 'The holder was reminded recently. You can remind them again in about ' . max(1, (int) ceil($wait / 3600)) . ' hour(s).'];
        }
        $ts = $this->pdo->prepare('SELECT tag FROM assets WHERE id = :a');
        $ts->execute([':a' => $l['asset_id']]);
        $tag = (string) $ts->fetchColumn();
        $daysLate = (int) (new DateTimeImmutable($today))->diff(new DateTimeImmutable($due))->days;
        $policy = (int) ($l['agreement_version'] ?? 0) >= self::DEFAULT_MIN_AGREEMENT;
        $ok = $this->mailMember((string) $l['holder_member_id'], 'sendAssetOverdueReminder', [$tag, date('j M Y', strtotime($due)), $daysLate, $policy]);
        if (!$ok) return ['ok' => false, 'error' => 'The reminder email could not be sent. Please try again later or tell the holder directly.'];
        $this->event((int) $l['asset_id'], $loanId, 'holder_reminded', $daysLate . ' days overdue', $actor);
        if ($rc = $this->openRecallRow($loanId)) $this->systemMessage($loanId, (int) $rc['id'], null, 'The DCW team sent the holder a reminder that the gadget is overdue.');
        return ['ok' => true];
    }

    /** Emails of owners only (the final recall notice). */
    private function ownerEmails(): array
    {
        return $this->pdo->query(
            "SELECT DISTINCT u.email FROM admin_users u
              WHERE EXISTS (SELECT 1 FROM admin_user_roles r WHERE r.admin_id = u.id AND r.role = 'owner')
                 OR (u.role = 'owner' AND NOT EXISTS (SELECT 1 FROM admin_user_roles r2 WHERE r2.admin_id = u.id))
              ORDER BY u.email"
        )->fetchAll(PDO::FETCH_COLUMN);
    }
}
