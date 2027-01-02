<?php
require_once __DIR__ . '/FinanceLedger.php';

/** Past projects recorded by their totals, and spending per year across all projects. */
class PastProjects
{
    private PDO $db;

    public function __construct(?PDO $db = null) { $this->db = $db ?? DB::getInstance()->getConnection(); }

    private function q(string $sql, array $args = []): PDOStatement
    {
        $st = $this->db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    private static function amount($text, string $label): int
    {
        $paise = FinanceLedger::paise($text);
        if ($paise === null) throw new InvalidArgumentException($label . ': enter an amount (0 if none).');
        return $paise;
    }

    /**
     * Adds a past project ($id 0) or sets the totals of one that has no expense entries. Returns its id.
     * $in: name, starts_on, ends_on (new projects only), approved, spent, and optionally tds (not part of spent), returned, interest,
     * carried_in (part of spent paid from earlier underspend) and later_year (part of spent in the end date's year).
     * What is neither spent nor returned is kept for later activities. Spending above the money is an overspend.
     */
    public function save(int $id, array $in, string $by): int
    {
        $approved = self::amount($in['approved'] ?? '', 'Total approved');
        $spent = self::amount($in['spent'] ?? '', 'Total spent');
        $optional = fn(string $k, string $label) => trim((string) ($in[$k] ?? '')) === '' ? null : self::amount($in[$k], $label);
        $returned = $optional('returned', 'Returned to IIIT-H') ?? 0;
        $interest = $optional('interest', 'Bank interest') ?? 0;
        $carried = $optional('carried_in', 'Paid from earlier underspend') ?? 0;
        $later = $optional('later_year', 'Spent in the later year');
        $tds = $optional('tds', 'TDS deducted') ?? 0;
        if ($tds > $approved) throw new InvalidArgumentException('TDS cannot be more than the approved amount.');
        if ($carried > $spent) throw new InvalidArgumentException('The amount paid from earlier underspend is more than the total spent.');
        if ($later !== null && $later > $spent) throw new InvalidArgumentException('The amount spent in the later year is more than the total spent.');
        // Overspending is recorded as it was, but then there is nothing left to send back.
        if ($returned > 0 && $spent + $returned > $approved - $tds + $interest + $carried) {
            throw new InvalidArgumentException('Spent and returned come to more than the approved amount, interest and earlier underspend together.');
        }
        $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');

        $this->db->beginTransaction();
        try {
            if ($id) {
                ProjectClosureModel::guard($this->db, $id, 'financial');
                $p = $this->q('SELECT * FROM finance_projects WHERE id = ? FOR UPDATE', [$id])->fetch(PDO::FETCH_ASSOC);
                if (!$p) throw new InvalidArgumentException('That project does not exist.');
                if ($p['ends_on'] >= $today) throw new InvalidArgumentException('Only a project that has ended can be recorded by its totals.');
                if ($this->q('SELECT COUNT(*) FROM finance_expenses WHERE project_id = ? AND voided_at IS NULL', [$id])->fetchColumn()) {
                    throw new InvalidArgumentException('This project has expense entries, which the totals would count twice.');
                }
                $name = $p['name'];
                [$start, $end] = [$p['starts_on'], $p['ends_on']];
            } else {
                $name = mb_substr(trim((string) ($in['name'] ?? '')), 0, 200);
                if ($name === '') throw new InvalidArgumentException('Enter a project name.');
                [$start, $end] = [(string) ($in['starts_on'] ?? ''), (string) ($in['ends_on'] ?? '')];
                foreach ([$start, $end] as $date) {
                    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
                    if (!$d || $d->format('Y-m-d') !== $date) throw new InvalidArgumentException('Enter the start and end dates.');
                }
                if ($end < $start) throw new InvalidArgumentException('The end date is before the start date.');
                if ($end >= $today) throw new InvalidArgumentException('A past project must have ended.');
                $this->q('INSERT INTO finance_projects (name, starts_on, ends_on, original_ends_on, created_by) VALUES (?,?,?,?,?)', [$name, $start, $end, $end, $by]);
                $id = (int) $this->db->lastInsertId();
                $this->q('INSERT INTO finance_project_categories (project_id, category_id, active, requestable)
                          SELECT ?, id, 1, requestable FROM finance_categories WHERE standard = 1 AND active = 1', [$id]);
            }
            if ($later !== null && (int) substr($end, 0, 4) !== (int) substr($start, 0, 4) + 1) {
                throw new InvalidArgumentException('Spent in the later year is only for a project that crosses from one year into the next.');
            }
            if ($approved - $tds + $interest + $carried - $spent - $returned < $this->used($id) && $this->used($id) > 0) {
                throw new InvalidArgumentException('These totals leave less underspend than has already been recorded as spent.');
            }
            if ($carried < $this->reportedIn($id)) {
                throw new InvalidArgumentException('Underspend recorded as part of this project is ' . FinanceLedger::money($this->reportedIn($id)) . '. The amount from earlier underspend cannot be less.');
            }
            $this->q('UPDATE finance_projects SET approved_total_paise = ?, past_spent_paise = ?, returned_paise = ?, past_interest_paise = ?,
                      past_carried_in_paise = ?, past_later_year_paise = ?, past_tds_paise = ? WHERE id = ?', [$approved, $spent, $returned, $interest, $carried, $later, $tds, $id]);
            AuditLog::activity('finance.past_totals', 'Project #' . $id, "$name: approved " . FinanceLedger::money($approved)
                . ', TDS ' . FinanceLedger::money($tds) . ', spent ' . FinanceLedger::money($spent) . ', returned ' . FinanceLedger::money($returned)
                . ', interest ' . FinanceLedger::money($interest) . ', from earlier underspend ' . FinanceLedger::money($carried)
                . ($later === null ? '' : ', in the later year ' . FinanceLedger::money($later)), $by);
            $this->db->commit();
            return $id;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * What an ended project still holds, in paise: above zero is underspend, below zero an overspend, zero is cleared.
     * $p is the project row and $t its FinanceLedger::totals().
     */
    public function balance(array $p, array $t): int
    {
        if (!isset($p['past_spent_paise'])) return $t['in_hand'];
        return $t['approved'] - $t['tds'] + $t['interest'] + (int) $p['past_carried_in_paise']
            - $t['spent'] - (int) $p['returned_paise'] - $this->used((int) $p['id']);
    }

    /** Underspend of this project already recorded as spent or dismissed. */
    public function used(int $id): int
    {
        return (int) $this->q('SELECT COALESCE(SUM(amount_paise), 0) FROM finance_underspend_uses WHERE project_id = ? AND voided_at IS NULL', [$id])->fetchColumn();
    }

    private function reportedIn(int $id): int
    {
        return (int) $this->q('SELECT COALESCE(SUM(amount_paise), 0) FROM finance_underspend_uses WHERE reported_project_id = ? AND voided_at IS NULL', [$id])->fetchColumn();
    }

    public function uses(int $id): array
    {
        return $this->q('SELECT u.*, p.name AS reported_name FROM finance_underspend_uses u LEFT JOIN finance_projects p ON p.id = u.reported_project_id
                         WHERE u.project_id = ? AND u.voided_at IS NULL ORDER BY u.spent_on, u.id', [$id])->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Projects whose total spent may already include a use. */
    public function otherProjects(int $id): array
    {
        return $this->q('SELECT id, name FROM finance_projects WHERE id <> ? ORDER BY starts_on DESC', [$id])->fetchAll(PDO::FETCH_ASSOC);
    }

    /** $in: spent_on, amount, activity, approved_by, and reported_project_id if another project's total spent already has it, or dismissed to write it off. */
    public function addUse(int $id, array $in, string $by): void
    {
        $amount = FinanceLedger::paise($in['amount'] ?? '');
        if (!$amount || $amount < 0) throw new InvalidArgumentException('Enter the amount spent.');
        $activity = mb_substr(trim((string) ($in['activity'] ?? '')), 0, 255);
        $officer = mb_substr(trim((string) ($in['approved_by'] ?? '')), 0, 150);
        if ($activity === '' || $officer === '') throw new InvalidArgumentException('Enter the activity and the program officer who approved it.');
        $date = (string) ($in['spent_on'] ?? '');
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        if (!$d || $d->format('Y-m-d') !== $date || $date > $today) throw new InvalidArgumentException('Enter the date it was spent, not in the future.');
        $reported = (int) ($in['reported_project_id'] ?? 0) ?: null;
        $dismissed = empty($in['dismissed']) ? 0 : 1;
        if ($dismissed) $reported = null;

        $this->db->beginTransaction();
        try {
            ProjectClosureModel::guard($this->db, $id, 'financial');
            $p = $this->q('SELECT * FROM finance_projects WHERE id = ? FOR UPDATE', [$id])->fetch(PDO::FETCH_ASSOC);
            if (!$p || $p['past_spent_paise'] === null) throw new InvalidArgumentException('Record the totals of this project first.');
            if ($date < $p['starts_on']) throw new InvalidArgumentException('That date is before this project started.');
            $t = (new FinanceLedger($this->db))->totals($id);
            $held = $t['approved'] - $t['tds'] + $t['interest'] + (int) $p['past_carried_in_paise'] - $t['spent'] - (int) $p['returned_paise'] - $this->used($id);
            if ($amount > $held) throw new InvalidArgumentException('Only ' . FinanceLedger::money(max(0, $held)) . ' is still on hold.');
            if ($reported !== null) {
                $other = $this->q('SELECT * FROM finance_projects WHERE id = ? AND id <> ? FOR UPDATE', [$reported, $id])->fetch(PDO::FETCH_ASSOC);
                if (!$other) throw new InvalidArgumentException('Choose another project.');
                if ($other['past_spent_paise'] !== null && $this->reportedIn($reported) + $amount > (int) $other['past_carried_in_paise']) {
                    throw new InvalidArgumentException('First include this amount in "from earlier underspend" on ' . $other['name'] . '.');
                }
            }
            $this->q('INSERT INTO finance_underspend_uses (project_id, spent_on, amount_paise, activity, approved_by, reported_project_id, created_by, dismissed) VALUES (?,?,?,?,?,?,?,?)',
                [$id, $date, $amount, $activity, $officer, $reported, $by, $dismissed]);
            AuditLog::activity('finance.underspend_used', 'Project #' . $id, ($dismissed ? 'dismissed ' : '') . FinanceLedger::money($amount) . " on $date for $activity, approved by $officer", $by);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function voidUse(int $id, int $use, string $by): void
    {
        ProjectClosureModel::guard($this->db, $id, 'financial');
        $st = $this->q('UPDATE finance_underspend_uses SET voided_at = NOW(), voided_by = ? WHERE id = ? AND project_id = ? AND voided_at IS NULL', [$by, $use, $id]);
        if ($st->rowCount()) AuditLog::activity('finance.underspend_use_removed', 'Project #' . $id, 'entry #' . $use, $by);
    }

    /** Underspend of totals-only projects not yet used by a later one. Negative: an earlier project is still to be added. */
    public function underspendHeld(FinanceLedger $ledger): int
    {
        $held = 0;
        foreach ($this->q('SELECT id, returned_paise, past_carried_in_paise FROM finance_projects WHERE past_spent_paise IS NOT NULL')->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $t = $ledger->totals((int) $p['id']);
            // An overspend is not taken out of what other projects kept.
            $carried = (int) $p['past_carried_in_paise'];
            $held += max(0, $t['approved'] - $t['tds'] + $t['interest'] + $carried - $t['spent'] - (int) $p['returned_paise']) - $carried;
        }
        // Uses that are part of a totals-only project were taken off above, as its earlier underspend.
        return $held - (int) $this->q('SELECT COALESCE(SUM(u.amount_paise), 0) FROM finance_underspend_uses u
            LEFT JOIN finance_projects p ON p.id = u.reported_project_id WHERE u.voided_at IS NULL AND p.past_spent_paise IS NULL')->fetchColumn();
    }

    /**
     * Spending per DCW year (1 January to 31 December), newest first: year => ['spent' => paise, 'estimated' => bool].
     * A totals-only project that crosses years uses the recorded later-year amount, else is shared out by days.
     */
    public function spendingByYear(): array
    {
        $out = [];
        $add = function (string $year, int $paise, bool $estimated) use (&$out): void {
            $out[$year]['spent'] = ($out[$year]['spent'] ?? 0) + $paise;
            $out[$year]['estimated'] = !empty($out[$year]['estimated']) || $estimated;
        };
        // Staff and communications paid on 1 January are for December, so they count in the year before.
        foreach ($this->q("SELECT e.spent_on, e.total_paise AS paise,
                                  (e.component = 'staff' OR c.name LIKE 'Staff%' OR c.name LIKE 'Communications%') AS for_december
                             FROM finance_expenses e LEFT JOIN finance_categories c ON c.id = e.category_id WHERE e.voided_at IS NULL") as $e) {
            $year = (int) substr($e['spent_on'], 0, 4);
            if ($e['for_december'] && substr($e['spent_on'], 5) === '01-01') $year--;
            $add((string) $year, (int) $e['paise'], false);
        }
        // Underspend spent later, unless another project's spending already has it.
        foreach ($this->q('SELECT spent_on, amount_paise FROM finance_underspend_uses WHERE voided_at IS NULL AND reported_project_id IS NULL AND dismissed = 0') as $u) {
            $add(substr($u['spent_on'], 0, 4), (int) $u['amount_paise'], false);
        }
        foreach ($this->q('SELECT starts_on, ends_on, past_spent_paise AS paise, past_later_year_paise AS later FROM finance_projects WHERE past_spent_paise IS NOT NULL') as $p) {
            if ($p['later'] !== null) {
                $add(substr($p['starts_on'], 0, 4), (int) $p['paise'] - (int) $p['later'], false);
                $add(substr($p['ends_on'], 0, 4), (int) $p['later'], false);
                continue;
            }
            $days = [];
            $end = new DateTimeImmutable($p['ends_on']);
            for ($d = new DateTimeImmutable($p['starts_on']); $d <= $end; $d = $d->modify('+1 day')) {
                $y = $d->format('Y');
                $days[$y] = ($days[$y] ?? 0) + 1;
            }
            // Running totals, so that rounded shares add up to the whole.
            $all = array_sum($days); $seen = 0; $given = 0;
            foreach ($days as $y => $n) {
                $seen += $n;
                $upTo = (int) round((int) $p['paise'] * $seen / $all);
                $add((string) $y, $upTo - $given, count($days) > 1);
                $given = $upTo;
            }
        }
        krsort($out);
        return $out;
    }
}
