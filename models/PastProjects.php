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
     * $in: name, starts_on, ends_on (new projects only), approved, spent, returned.
     */
    public function save(int $id, array $in, string $by): int
    {
        $approved = self::amount($in['approved'] ?? '', 'Total approved');
        $spent = self::amount($in['spent'] ?? '', 'Total spent');
        $returned = self::amount($in['returned'] ?? '', 'Returned to IIIT-H');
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
            $this->q('UPDATE finance_projects SET approved_total_paise = ?, past_spent_paise = ?, returned_paise = ? WHERE id = ?', [$approved, $spent, $returned, $id]);
            AuditLog::activity('finance.past_totals', 'Project #' . $id, "$name: approved " . FinanceLedger::money($approved)
                . ', spent ' . FinanceLedger::money($spent) . ', returned ' . FinanceLedger::money($returned), $by);
            $this->db->commit();
            return $id;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private static function year(string $date, bool $financial): string
    {
        $y = (int) substr($date, 0, 4);
        if (!$financial) return (string) $y;
        if ((int) substr($date, 5, 2) < 4) $y--;
        return $y . '-' . substr((string) ($y + 1), 2);
    }

    /**
     * Spending per year, newest first: year => ['spent' => paise, 'estimated' => bool]. $financial: April to March.
     * A totals-only project that crosses years is shared out by the number of days in each.
     */
    public function spendingByYear(bool $financial): array
    {
        $out = [];
        $add = function (string $year, int $paise, bool $estimated) use (&$out): void {
            $out[$year]['spent'] = ($out[$year]['spent'] ?? 0) + $paise;
            $out[$year]['estimated'] = !empty($out[$year]['estimated']) || $estimated;
        };
        foreach ($this->q('SELECT spent_on, SUM(total_paise) AS paise FROM finance_expenses WHERE voided_at IS NULL GROUP BY spent_on') as $e) {
            $add(self::year($e['spent_on'], $financial), (int) $e['paise'], false);
        }
        foreach ($this->q('SELECT starts_on, ends_on, past_spent_paise AS paise FROM finance_projects WHERE past_spent_paise IS NOT NULL') as $p) {
            $days = [];
            $end = new DateTimeImmutable($p['ends_on']);
            for ($d = new DateTimeImmutable($p['starts_on']); $d <= $end; $d = $d->modify('+1 day')) {
                $y = self::year($d->format('Y-m-d'), $financial);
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
