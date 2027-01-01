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
     * $in: name, starts_on, ends_on (new projects only), approved, spent, and optionally returned, interest,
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
        if ($carried > $spent) throw new InvalidArgumentException('The amount paid from earlier underspend is more than the total spent.');
        if ($later !== null && $later > $spent) throw new InvalidArgumentException('The amount spent in the later year is more than the total spent.');
        // Overspending is recorded as it was, but then there is nothing left to send back.
        if ($returned > 0 && $spent + $returned > $approved + $interest + $carried) {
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
            $this->q('UPDATE finance_projects SET approved_total_paise = ?, past_spent_paise = ?, returned_paise = ?, past_interest_paise = ?,
                      past_carried_in_paise = ?, past_later_year_paise = ? WHERE id = ?', [$approved, $spent, $returned, $interest, $carried, $later, $id]);
            AuditLog::activity('finance.past_totals', 'Project #' . $id, "$name: approved " . FinanceLedger::money($approved)
                . ', spent ' . FinanceLedger::money($spent) . ', returned ' . FinanceLedger::money($returned)
                . ', interest ' . FinanceLedger::money($interest) . ', from earlier underspend ' . FinanceLedger::money($carried)
                . ($later === null ? '' : ', in the later year ' . FinanceLedger::money($later)), $by);
            $this->db->commit();
            return $id;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Underspend of totals-only projects not yet used by a later one. Negative: an earlier project is still to be added. */
    public function underspendHeld(FinanceLedger $ledger): int
    {
        $held = 0;
        foreach ($this->q('SELECT id, returned_paise, past_carried_in_paise FROM finance_projects WHERE past_spent_paise IS NOT NULL')->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $t = $ledger->totals((int) $p['id']);
            // An overspend is not taken out of what other projects kept.
            $carried = (int) $p['past_carried_in_paise'];
            $held += max(0, $t['approved'] + $t['interest'] + $carried - $t['spent'] - (int) $p['returned_paise']) - $carried;
        }
        return $held;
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
        foreach ($this->q('SELECT spent_on, SUM(total_paise) AS paise FROM finance_expenses WHERE voided_at IS NULL GROUP BY spent_on') as $e) {
            $add(substr($e['spent_on'], 0, 4), (int) $e['paise'], false);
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
