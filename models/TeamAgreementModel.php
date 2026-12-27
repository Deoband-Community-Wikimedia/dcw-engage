<?php
/**
 * Who has accepted the team confidentiality agreement (includes/team_agreement.php).
 * One row per account and version; rows stay when an account is removed, so the record is kept.
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/team_agreement.php';

class TeamAgreementModel
{
    private PDO $db;

    public function __construct(?PDO $db = null) { $this->db = $db ?? DB::getInstance()->getConnection(); }

    /**
     * Must this account still accept the current version? False while the table does not exist (the migration has
     * not been run), so a deploy cannot lock everyone out. Any other database error is thrown: no access.
     */
    public function needsAcceptance(int $adminId): bool
    {
        try {
            $st = $this->db->prepare('SELECT 1 FROM admin_agreements WHERE admin_id = ? AND version = ?');
            $st->execute([$adminId, TEAM_AGREEMENT_VERSION]);
        } catch (PDOException $e) {
            if ($e->getCode() === '42S02') return false;
            throw $e;
        }
        return !$st->fetchColumn();
    }

    /** Records the acceptance. Accepting twice keeps the first date. */
    public function accept(int $adminId, string $email): void
    {
        $this->db->prepare('INSERT IGNORE INTO admin_agreements (admin_id, version, email, accepted_at) VALUES (?, ?, ?, ?)')
            ->execute([$adminId, TEAM_AGREEMENT_VERSION, $email, gmdate('Y-m-d H:i:s')]);
    }

    /** admin_id => when (UTC) the current version was accepted. */
    public function acceptedDates(): array
    {
        $st = $this->db->prepare('SELECT admin_id, accepted_at FROM admin_agreements WHERE version = ?');
        $st->execute([TEAM_AGREEMENT_VERSION]);
        return $st->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** Email addresses of accounts that have not accepted the current version. */
    public function pendingEmails(): array
    {
        $st = $this->db->prepare('SELECT u.email FROM admin_users u LEFT JOIN admin_agreements a ON a.admin_id = u.id AND a.version = ?
                                  WHERE a.admin_id IS NULL ORDER BY u.email');
        $st->execute([TEAM_AGREEMENT_VERSION]);
        return $st->fetchAll(PDO::FETCH_COLUMN);
    }
}
