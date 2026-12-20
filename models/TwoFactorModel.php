<?php
/**
 * DCW Engage - two-factor sign-in (TOTP) for staff accounts.
 *
 * Who needs it: owners and finance (ROLES). Everyone else may turn it on from /admin/security. Whether it is in
 * use right now is active(): the config switch security.two_factor_required (on by default), a usable
 * field_encryption_key (the authenticator secret is stored encrypted with it) and the tables. With no usable key
 * nobody could enrol, so enforcing would lock every owner out; /admin/tech-diagnostics reports it instead.
 *
 * Tables (migrations/2026_12_21_admin_2fa.sql):
 *   admin_2fa              one row per enrolled account: encrypted secret, last accepted 30-second step
 *   admin_recovery_codes   ten single-use codes per account, stored only as a keyed hash
 *
 * A code is never accepted twice: the step of the last accepted code is saved with an UPDATE that only succeeds
 * if it moves the step forward, so two requests carrying the same code cannot both pass.
 *
 * The secret is NOT saved until the person has typed a correct code from it (the pending secret lives in their
 * session), so a half-finished set-up never leaves an account that nobody can sign in to.
 */
require_once __DIR__ . '/../includes/totp.php';
require_once __DIR__ . '/../includes/crypto.php';
require_once __DIR__ . '/../includes/db.php';

class TwoFactorModel {
    /** Roles that must use two-factor. */
    public const ROLES = ['owner', 'finance'];

    public const RECOVERY_CODES = 10;
    private const RECOVERY_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';   // no I, O, 0 or 1: easy to misread
    private const RECOVERY_LENGTH = 10;

    private PDO $db;

    /** $db is only given by tests. */
    public function __construct(?PDO $db = null) {
        $this->db = $db ?? DB::getInstance()->getConnection();
    }

    // ---- who must use it ---------------------------------------------------------------------------------

    /** True when at least one of these roles must use two-factor. */
    public static function rolesRequire(array $roles): bool {
        return (bool) array_intersect($roles, self::ROLES);
    }

    /**
     * Is two-factor in use on this server at all? Three things must hold: the switch security.two_factor_required
     * in config.php is not set to false (a way out if something goes wrong; it defaults to on), the field encryption
     * key is usable (the secret is stored encrypted with it), and the tables exist (the migration has been run).
     * When any fails nobody is asked for a code and nobody is forced to set one up, so a missing key or migration
     * can never lock the owners out; /admin/tech-diagnostics says which one it is.
     */
    public static function active(): bool {
        return self::inactiveReason() === null;
    }

    /** Why two-factor is not in use ('switched_off', 'no_key', 'no_tables', 'no_config'), or null when it is. */
    public static function inactiveReason(): ?string {
        static $cache = null;
        if ($cache !== null) return $cache === '' ? null : $cache;

        $file = __DIR__ . '/../includes/config.php';
        $reason = null;
        if (!is_file($file)) {
            $reason = 'no_config';
        } else {
            $config = require $file;
            if (is_array($config) && array_key_exists('two_factor_required', $config['security'] ?? []) && !$config['security']['two_factor_required']) {
                $reason = 'switched_off';
            } elseif (Crypto::keyProblem() !== null) {
                $reason = 'no_key';
            } else {
                try {
                    DB::getInstance()->getConnection()->query('SELECT 1 FROM admin_2fa LIMIT 1');
                    DB::getInstance()->getConnection()->query('SELECT 1 FROM admin_recovery_codes LIMIT 1');
                } catch (Throwable $e) {
                    $reason = 'no_tables';
                }
            }
        }
        $cache = $reason ?? '';
        return $reason;
    }

    // ---- state -------------------------------------------------------------------------------------------

    public function isEnrolled(int $adminId): bool {
        $st = $this->db->prepare('SELECT 1 FROM admin_2fa WHERE admin_id = :id');
        $st->execute(['id' => $adminId]);
        return (bool) $st->fetchColumn();
    }

    /** Ids of every enrolled account, for the Team page. */
    public function enrolledIds(): array {
        return array_map('intval', $this->db->query('SELECT admin_id FROM admin_2fa')->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Recovery codes not yet used. */
    public function remainingCodes(int $adminId): int {
        $st = $this->db->prepare('SELECT COUNT(*) FROM admin_recovery_codes WHERE admin_id = :id AND used_at IS NULL');
        $st->execute(['id' => $adminId]);
        return (int) $st->fetchColumn();
    }

    // ---- turning it on and off ---------------------------------------------------------------------------

    /**
     * Saves a confirmed secret and makes a fresh set of recovery codes. Any earlier secret and codes are replaced.
     * Returns the new codes in plain text: the only time they exist in readable form.
     * Call it only after a correct code from $secret has been typed (see verifyAgainst()).
     */
    public function enroll(int $adminId, string $secret, ?int $acceptedStep = null): array {
        if (Totp::base32Decode($secret) === null) throw new InvalidArgumentException('Not a valid secret.');
        $enc = Crypto::encrypt($secret);
        $now = gmdate('Y-m-d H:i:s');

        $this->db->beginTransaction();
        try {
            $this->db->prepare('DELETE FROM admin_2fa WHERE admin_id = :id')->execute(['id' => $adminId]);
            $st = $this->db->prepare('INSERT INTO admin_2fa (admin_id, secret_enc, last_step, created_at) VALUES (:id, :s, :step, :n)');
            $st->bindValue(':id', $adminId, PDO::PARAM_INT);
            $st->bindValue(':s', $enc, PDO::PARAM_LOB);
            $st->bindValue(':step', $acceptedStep, $acceptedStep === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            $st->bindValue(':n', $now);
            $st->execute();
            $codes = $this->writeRecoveryCodes($adminId);
            $this->db->commit();
            return $codes;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /** Turns two-factor off for an account: the secret and every recovery code go. */
    public function remove(int $adminId): void {
        $this->db->beginTransaction();
        try {
            $this->db->prepare('DELETE FROM admin_recovery_codes WHERE admin_id = :id')->execute(['id' => $adminId]);
            $this->db->prepare('DELETE FROM admin_2fa WHERE admin_id = :id')->execute(['id' => $adminId]);
            $this->db->commit();
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /** Replaces all recovery codes with ten new ones. Returns them in plain text. Old codes stop working. */
    public function regenerateCodes(int $adminId): array {
        $this->db->beginTransaction();
        try {
            $codes = $this->writeRecoveryCodes($adminId);
            $this->db->commit();
            return $codes;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    private function writeRecoveryCodes(int $adminId): array {
        $this->db->prepare('DELETE FROM admin_recovery_codes WHERE admin_id = :id')->execute(['id' => $adminId]);
        $ins = $this->db->prepare('INSERT INTO admin_recovery_codes (admin_id, code_hash, created_at) VALUES (:id, :h, :n)');
        $codes = [];
        while (count($codes) < self::RECOVERY_CODES) {
            $code = self::newRecoveryCode();
            $h = self::recoveryHash($code);
            if (isset($codes[$h])) continue;   // never twice in one set
            $codes[$h] = $code;
            $ins->execute(['id' => $adminId, 'h' => $h, 'n' => gmdate('Y-m-d H:i:s')]);
        }
        return array_values($codes);
    }

    // ---- checking a code ---------------------------------------------------------------------------------

    /**
     * Checks what was typed at sign-in or re-confirmation: a 6-digit authenticator code or a recovery code.
     * Returns 'totp', 'recovery', or null when it is wrong, already used, or the account has no two-factor.
     * Never more than one use per code.
     */
    public function verify(int $adminId, string $input, ?int $time = null): ?string {
        $clean = str_replace([' ', '-'], '', trim($input));
        if (preg_match('/^\d{' . Totp::DIGITS . '}$/', $clean)) {
            return $this->verifyTotp($adminId, $clean, $time) ? 'totp' : null;
        }
        return $this->useRecoveryCode($adminId, $input) ? 'recovery' : null;
    }

    private function verifyTotp(int $adminId, string $code, ?int $time): bool {
        $st = $this->db->prepare('SELECT secret_enc, last_step FROM admin_2fa WHERE admin_id = :id');
        $st->execute(['id' => $adminId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return false;

        try {
            $secret = Crypto::decrypt(self::bytes($row['secret_enc']));
        } catch (Throwable $e) {
            if (function_exists('app_log')) app_log('Two-factor secret could not be read for account ' . $adminId . ': ' . get_class($e));
            return false;
        }

        $last = $row['last_step'] === null ? null : (int) $row['last_step'];
        if (!Totp::verify($secret, $code, $last, $step, $time)) return false;

        // The step only moves forward. If another request used this code a moment ago, this changes no row.
        $up = $this->db->prepare('UPDATE admin_2fa SET last_step = :s WHERE admin_id = :id AND (last_step IS NULL OR last_step < :s2)');
        $up->execute(['s' => $step, 'id' => $adminId, 's2' => $step]);
        return $up->rowCount() === 1;
    }

    /**
     * Is $code right for a secret that is not saved yet (the set-up page)? Returns the matched step, or null.
     * The step is then saved with the secret by enroll(), so the same code cannot be used straight afterwards.
     */
    public static function verifyAgainst(string $secret, string $code, ?int $time = null): ?int {
        return Totp::verify($secret, $code, null, $step, $time) ? $step : null;
    }

    private function useRecoveryCode(int $adminId, string $input): bool {
        $code = self::normalizeRecovery($input);
        if ($code === null) return false;
        $st = $this->db->prepare('UPDATE admin_recovery_codes SET used_at = :n WHERE admin_id = :id AND code_hash = :h AND used_at IS NULL');
        $st->execute(['n' => gmdate('Y-m-d H:i:s'), 'id' => $adminId, 'h' => self::recoveryHash($code)]);
        return $st->rowCount() === 1;
    }

    // ---- recovery code format ----------------------------------------------------------------------------

    /** A new code such as "K7MQ2-X9PTD": 10 characters from an alphabet without look-alikes, shown in two groups. */
    public static function newRecoveryCode(): string {
        $out = '';
        $max = strlen(self::RECOVERY_ALPHABET);
        for ($i = 0; $i < self::RECOVERY_LENGTH; $i++) {
            $out .= self::RECOVERY_ALPHABET[random_int(0, $max - 1)];
        }
        return substr($out, 0, 5) . '-' . substr($out, 5);
    }

    /** What was typed as a recovery code, cleaned (case, spaces and dashes ignored), or null when it cannot be one. */
    public static function normalizeRecovery(string $input): ?string {
        $s = strtoupper(str_replace([' ', '-'], '', trim($input)));
        if (strlen($s) !== self::RECOVERY_LENGTH) return null;
        return strspn($s, self::RECOVERY_ALPHABET) === self::RECOVERY_LENGTH ? $s : null;
    }

    private static function recoveryHash(string $codeWithOrWithoutDash): string {
        $clean = strtoupper(str_replace(['-', ' '], '', $codeWithOrWithoutDash));
        return Crypto::hmac('2fa-recovery', $clean);
    }

    /** A BLOB column can come back as a string or as a stream, depending on the driver. */
    private static function bytes($v): string {
        return is_resource($v) ? (string) stream_get_contents($v) : (string) $v;
    }
}
