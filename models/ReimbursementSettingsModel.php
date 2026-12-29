<?php
/** Reimbursement Settings (global, singleton) */
class ReimbursementSettingsModel {
    private $db;

    public function __construct() {
        $this->db = DB::getInstance()->getConnection();
    }

    public function get() {
        $stmt = $this->db->query("SELECT * FROM reimbursement_settings WHERE id = 1");
        $row = $stmt->fetch();

        if ($row) {
            $row['expense_categories'] = json_decode($row['expense_categories'], true) ?: [];
        }

        return $row ?: null;
    }

    public function save(array $data) {
        $categories = array_values(array_filter(array_map('trim', $data['expense_categories'] ?? [])));

        if (empty($categories)) {
            throw new \InvalidArgumentException('At least one expense category is required.');
        }

        $stmt = $this->db->prepare(
            "UPDATE reimbursement_settings
             SET is_active = :active, expense_categories = :categories, instructions = :instructions
             WHERE id = 1"
        );
        $stmt->execute([
            'active'       => !empty($data['is_active']) ? 1 : 0,
            'categories'   => json_encode($categories),
            'instructions' => $data['instructions'] ?? null,
        ]);
    }

    public function addEligibility($email, $addedBy) {
        $email = strtolower(trim($email));

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException("Not a valid email address: $email");
        }

        $stmt = $this->db->prepare(
            "INSERT IGNORE INTO reimbursement_global_eligibility (email, added_by)
             VALUES (:email, :added_by)"
        );
        $stmt->execute(['email' => $email, 'added_by' => $addedBy]);
    }

    public function removeEligibility($email) {
        $stmt = $this->db->prepare(
            "DELETE FROM reimbursement_global_eligibility WHERE email = :email"
        );
        $stmt->execute(['email' => strtolower(trim($email))]);
    }

    public function listEligibility() {
        return $this->db->query(
            "SELECT email, added_by, created_at FROM reimbursement_global_eligibility ORDER BY created_at DESC"
        )->fetchAll();
    }
}
