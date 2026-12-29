<?php
/** Password Resets */

require_once __DIR__ . '/../includes/auth.php';

class PasswordResetModel {
    /** How long a reset link stays usable. */
    private const DEFAULT_EXPIRY = '+1 hour';

    /** Requests allowed per account per hour. */
    private const MAX_REQUESTS_PER_HOUR = 3;

    private $db;
    private $expiry;

    public function __construct() {
        $this->db = DB::getInstance()->getConnection();

        $config = require __DIR__ . '/../includes/config.php';
        $this->expiry = $config['security']['password_reset_expiry'] ?? self::DEFAULT_EXPIRY;
    }

    private function hashToken($token) {
        return hash('sha256', $token);
    }

    /** Start a reset. */
    public function request($email) {
        $stmt = $this->db->prepare(
            "SELECT id, email FROM admin_users WHERE email = :email"
        );
        $stmt->execute(['email' => $email]);
        $admin = $stmt->fetch();

        if (!$admin) {
            return null;
        }

        if ($this->recentRequestCount($admin['id']) >= self::MAX_REQUESTS_PER_HOUR) {
            return null;
        }

        $token = bin2hex(random_bytes(32));

        $this->db->beginTransaction();

        try {
            // Asking again supersedes the previous link, so a forwarded or shoulder-surfed older email stops working.
            $this->db->prepare(
                "UPDATE password_resets SET invalidated_at = NOW()
                 WHERE admin_id = :id AND used_at IS NULL AND invalidated_at IS NULL"
            )->execute(['id' => $admin['id']]);

            // Expiry is computed by the database, not by PHP.
            $seconds = max(60, strtotime($this->expiry) - time());

            $this->db->prepare(
                "INSERT INTO password_resets (admin_id, token_hash, expires_at)
                 VALUES (:id, :hash, NOW() + INTERVAL :seconds SECOND)"
            )->execute([
                'id'      => $admin['id'],
                'hash'    => $this->hashToken($token),
                'seconds' => $seconds,
            ]);

            // Read back what the database actually stored, so the time shown in the email is the time the link really dies.
            $expiresAt = $this->db->query(
                "SELECT expires_at FROM password_resets WHERE id = " . (int) $this->db->lastInsertId()
            )->fetchColumn();

            $this->db->commit();
        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }

        return [
            'token'      => $token,
            'email'      => $admin['email'],
            'expires_at' => $expiresAt,
        ];
    }

    /** How many resets this account has asked for in the last hour, counting superseded ones. */
    private function recentRequestCount($adminId) {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM password_resets
             WHERE admin_id = :id AND created_at > (NOW() - INTERVAL 1 HOUR)"
        );
        $stmt->execute(['id' => $adminId]);

        return (int) $stmt->fetchColumn();
    }

    /** A reset that is still usable: unused, not superseded, not expired. */
    public function findUsableByToken($token) {
        if (!is_string($token) || $token === '') {
            return null;
        }

        $stmt = $this->db->prepare(
            "SELECT r.*, a.email
             FROM password_resets r
             JOIN admin_users a ON a.id = r.admin_id
             WHERE r.token_hash = :hash
               AND r.used_at IS NULL
               AND r.invalidated_at IS NULL
               AND r.expires_at > NOW()"
        );
        $stmt->execute(['hash' => $this->hashToken($token)]);

        return $stmt->fetch() ?: null;
    }

    /** Set the new password. */
    public function complete($token, $newPassword) {
        $this->db->beginTransaction();

        try {
            $reset = $this->findUsableByToken($token);

            if (!$reset) {
                $this->db->rollBack();
                return null;
            }

            $claim = $this->db->prepare(
                "UPDATE password_resets SET used_at = NOW()
                 WHERE id = :id AND used_at IS NULL AND invalidated_at IS NULL"
            );
            $claim->execute(['id' => $reset['id']]);

            if ($claim->rowCount() !== 1) {
                $this->db->rollBack();
                return null;
            }

            $this->db->prepare(
                "UPDATE admin_users
                 SET password_hash = :hash, password_changed_at = NOW()
                 WHERE id = :id"
            )->execute([
                'hash' => password_hash($newPassword, PASSWORD_DEFAULT),
                'id'   => $reset['admin_id'],
            ]);

                        // Remembered logins on other devices are dead now (the stamp changed); remove the rows.
            try {
                $this->db->prepare("DELETE FROM remember_tokens WHERE user_type = 'admin' AND user_id = :id")
                    ->execute(['id' => $reset['admin_id']]);
            } catch (Throwable $ignored) {
                // Table not created yet: nothing to remove.
            }

            // Any other link this account was issued is now pointless.
            $this->db->prepare(
                "UPDATE password_resets SET invalidated_at = NOW()
                 WHERE admin_id = :id AND used_at IS NULL AND invalidated_at IS NULL"
            )->execute(['id' => $reset['admin_id']]);

            $this->db->commit();

            return ['id' => (int) $reset['admin_id'], 'email' => $reset['email']];
        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
