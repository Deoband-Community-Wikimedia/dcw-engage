<?php
require_once __DIR__ . '/FinanceLedger.php';

/** Writes a paid reimbursement or internet recharge into a project's expenses. */
class PaidExpense
{
    public const NONE = 'none';   // the money did not come from a project
    public const INTERNET_CATEGORY = 'Internet and services';

    private PDO $db;
    private FinanceLedger $ledger;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? DB::getInstance()->getConnection();
        $this->ledger = new FinanceLedger($this->db);
    }

    public static function today(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    }

    /** "project:category" => [project name, category name], for projects running today and not financially closed. */
    public function choices(): array
    {
        $out = [];
        $today = self::today();
        foreach ($this->ledger->projects() as $p) {
            if ($today < $p['starts_on'] || $today > $p['ends_on']) continue;
            $st = $this->db->prepare("SELECT 1 FROM project_closures WHERE project_id = ? AND kind = 'financial' AND reopened_at IS NULL");
            $st->execute([$p['id']]);
            if ($st->fetchColumn()) continue;
            foreach ($this->ledger->categories(true, (int) $p['id']) as $c) $out[$p['id'] . ':' . $c['id']] = [$p['name'], $c['name']];
        }
        return $out;
    }

    /** The rate of the newest expense, to start the form with; '' when there is none. */
    public function lastRate(): string
    {
        $rate = $this->db->query('SELECT inr_per_usd FROM finance_expenses WHERE voided_at IS NULL ORDER BY id DESC LIMIT 1')->fetchColumn();
        return $rate === false ? '' : (string) (float) $rate;
    }

    /**
     * Runs $pay and records the expense in one transaction: both happen or neither does.
     * Returns false when $pay does (already handled). Throws InvalidArgumentException if the expense is refused.
     */
    public function payAndRecord(callable $pay, string $choice, $rate, array $expense, string $by): bool
    {
        if ($choice !== self::NONE && !isset($this->choices()[$choice])) {
            throw new InvalidArgumentException('Choose the project and category this was paid from, or "Not from a project".');
        }
        $this->db->beginTransaction();
        try {
            $paid = (bool) $pay();
            if ($paid && $choice !== self::NONE) {
                [$project, $category] = array_map('intval', explode(':', $choice));
                $name = $this->choices()[$choice][1];
                $this->ledger->addExpense($project, $expense + [
                    'spent_on' => self::today(), 'category_id' => $category,
                    'component' => $name === 'Staff related expenses' ? 'staff' : 'project',
                    'units' => '1', 'inr_per_usd' => $rate, 'receipt_status' => 'Pending',
                    'use_reserved' => 1,   // the money has already left the bank
                ], '', $by);
            }
            $this->db->commit();
            return $paid;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** A recharge closed with no receipt: say so on its expense, unless finance has since voided it. */
    public function noReceipt(string $trackingId): void
    {
        $this->db->prepare("UPDATE finance_expenses SET receipt_status = 'Not available' WHERE receipt_no = ? AND voided_at IS NULL")
            ->execute([$trackingId]);
    }
}
