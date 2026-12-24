<?php
/**
 * DCW Engage - "Keep me signed in" (remember-me) logins.
 *
 * Shared hosting clears PHP session files after a short idle time, and the session cookie dies when the
 * browser closes, so a plain session cannot last months. This keeps a second, long-lived cookie instead:
 *
 *   cookie  engage_ra (organizers) / engage_rm (members) = <selector>.<validator>
 *           24 + 64 hex characters, HttpOnly, SameSite=Lax, Secure on HTTPS, expires in about 6 months.
 *   table   remember_tokens (migrations/2026_12_06_remember_tokens.sql): one row per signed-in device. Only the
 *           SHA-256 of the validator is stored, never the cookie value itself.
 *
 * Auth::check() and MemberSession::check() call lookup() when there is no live session, and rebuild the session
 * from the account row. So every check they already make still runs on a restored login: an organizer's roles are
 * re-read from the database, a member who has been struck off is signed out, and a changed password ends it.
 *
 * Lifetime: 6 months from LAST ACTIVITY. Each use pushes the expiry forward, at most once a day.
 *
 * What ends a remembered login: signing out on that device (forget), "Sign out on all devices" (forgetAll plus the
 * password stamp, see Auth::logoutEverywhere() and MemberSession::logoutEverywhere()), a password change (the
 * stored stamp no longer matches), a strike-off, or the 6 months running out.
 *
 * The validator is NOT rotated on use. Browsers fire several requests at once; rotating would make the second one
 * look like a stolen cookie. A wrong validator for a real selector deletes that one row.
 *
 * All dates in remember_tokens are UTC, written and compared in PHP (the app runs on UTC).
 *
 * Nothing here may break a login: every database call is wrapped, so if the table has not been created yet the
 * person simply is not remembered.
 */
class Remember {
    /** About six months. */
    public const DAYS = 183;

    /** The expiry moves forward at most once per this many seconds (one day). */
    private const SLIDE_AFTER_SECONDS = 86400;

    /** Devices remembered per person at once. The least recently used are dropped. */
    private const MAX_PER_USER = 10;

    private const COOKIES = ['admin' => 'engage_ra', 'member' => 'engage_rm'];
    private const FORMAT  = '/^([a-f0-9]{24})\.([a-f0-9]{64})$/';

    // ---- small helpers ---------------------------------------------------------------------------------

    private static function name(string $type): string {
        if (!isset(self::COOKIES[$type])) {
            throw new InvalidArgumentException('Unknown remember-me type.');
        }
        return self::COOKIES[$type];
    }

    private static function now(): string {
        return gmdate('Y-m-d H:i:s');
    }

    private static function ts(string $utc): int {
        return (int) strtotime($utc . ' UTC');
    }

    private static function db(): PDO {
        return DB::getInstance()->getConnection();
    }

    private static function send(string $type, string $value, int $expires): void {
        if (headers_sent()) return;
        setcookie(self::name($type), $value, [
            'expires'  => $expires,
            'path'     => '/',
            'secure'   => function_exists('engage_cookie_secure') ? engage_cookie_secure() : (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on'),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    private static function clearCookie(string $type): void {
        self::send($type, '', time() - 86400);
        unset($_COOKIE[self::name($type)]);
    }

    // ---- start, read, extend, end ----------------------------------------------------------------------

    /**
     * Remember this device. Call right after a successful sign in, before any output.
     * $pwStamp is the account's password stamp (admin_users.password_changed_at or members.password_set_at),
     * so a later password change makes this token useless.
     * $days: how long it lasts, when shorter than DAYS (owners and finance: see Auth::rememberDays()).
     */
    public static function issue(string $type, int $userId, $pwStamp, ?int $days = null): void {
        if (headers_sent()) return;
        try {
            $db       = self::db();
            $now      = self::now();
            $selector = bin2hex(random_bytes(12));
            $validator = bin2hex(random_bytes(32));
            $expires  = time() + ($days !== null ? max(1, min($days, self::DAYS)) : self::DAYS) * 86400;

            // Housekeeping, so no cron job is needed.
            $db->prepare('DELETE FROM remember_tokens WHERE expires_at < :n')->execute(['n' => $now]);

$db->prepare('INSERT INTO remember_tokens
        (user_type, user_id, selector, validator_hash, pw_stamp, created_at, last_used_at, expires_at)
    VALUES (:t, :u, :s, :h, :p, :c, :l, :x)')
   ->execute([
       't' => $type,
       'u' => $userId,
       's' => $selector,
       'h' => hash('sha256', $validator),
       'p' => $pwStamp === null ? null : (string) $pwStamp,
       'c' => $now,
       'l' => $now,
       'x' => gmdate('Y-m-d H:i:s', $expires),
   ]);

            // Signing in is a confirmation. A separate statement, so remember-me still works before the migration.
            if ($type === 'admin') self::setConfirmed((int) $db->lastInsertId());

            // Keep only the newest few devices for this person.
            $st = $db->prepare('SELECT id FROM remember_tokens WHERE user_type = :t AND user_id = :u
                ORDER BY last_used_at DESC, id DESC LIMIT 100 OFFSET ' . (int) self::MAX_PER_USER);
            $st->execute(['t' => $type, 'u' => $userId]);
            $old = $st->fetchAll(PDO::FETCH_COLUMN);
            if ($old) {
                $db->exec('DELETE FROM remember_tokens WHERE id IN (' . implode(',', array_map('intval', $old)) . ')');
            }

            self::send($type, $selector . '.' . $validator, $expires);
        } catch (Throwable $e) {
            app_log_ignored('remember.php:issue', $e);
        }
    }

    /**
     * The valid remembered login for this browser, or null. Returns the token row to hand to touch() or drop().
     * A malformed, unknown or expired cookie is cleared; a wrong validator deletes that token.
     * This only proves the cookie is good: the caller still checks the account (password stamp, strike, roles).
     */
    public static function lookup(string $type): ?array {
        $raw = $_COOKIE[self::name($type)] ?? '';
        if (!is_string($raw) || $raw === '') return null;

        if (!preg_match(self::FORMAT, $raw, $m)) {
            self::clearCookie($type);
            return null;
        }

        try {
            $st = self::db()->prepare('SELECT id, user_id, validator_hash, pw_stamp, created_at, last_used_at
                FROM remember_tokens WHERE selector = :s AND user_type = :t AND expires_at > :n');
            $st->execute(['s' => $m[1], 't' => $type, 'n' => self::now()]);
            $row = $st->fetch();

            if (!$row) {
                self::clearCookie($type);
                return null;
            }
            if (!hash_equals((string) $row['validator_hash'], hash('sha256', $m[2]))) {
                self::db()->prepare('DELETE FROM remember_tokens WHERE id = :id')->execute(['id' => $row['id']]);
                self::clearCookie($type);
                return null;
            }

            return [
                'id'           => (int) $row['id'],
                'user_id'      => (int) $row['user_id'],
                'pw_stamp'     => $row['pw_stamp'],
                'created_at'   => (string) $row['created_at'],
                'last_used_at' => (string) $row['last_used_at'],
                'type'         => $type,
                'raw'          => $raw,
            ];
        } catch (Throwable $e) {
            app_log_ignored('remember.php:lookup', $e);
            return null;
        }
    }

    /** When this browser's remembered device last confirmed who it is (UTC), or null. Only for $userId's own device. */
    public static function confirmedAt(string $type, int $userId): ?string {
        $tok = self::lookup($type);
        if (!$tok || $tok['user_id'] !== $userId) return null;
        try {
            $st = self::db()->prepare('SELECT confirmed_at FROM remember_tokens WHERE id = :id');
            $st->execute(['id' => $tok['id']]);
            $at = $st->fetchColumn();
            return is_string($at) ? $at : null;
        } catch (Throwable $e) {
            app_log_ignored('remember.php:confirmedAt', $e);
            return null;
        }
    }

    /** Restart the confirmation window of this browser's remembered device, if it is $userId's. */
    public static function confirm(string $type, int $userId): void {
        $tok = self::lookup($type);
        if ($tok && $tok['user_id'] === $userId) self::setConfirmed($tok['id']);
    }

    private static function setConfirmed(int $tokenId): void {
        try {
            self::db()->prepare('UPDATE remember_tokens SET confirmed_at = :n WHERE id = :id')
                ->execute(['n' => self::now(), 'id' => $tokenId]);
        } catch (Throwable $e) {
            app_log_ignored('remember.php:setConfirmed', $e);
        }
    }

    /**
     * The device was used: push the expiry 6 months ahead of now (at most once a day).
     * $slide false leaves the expiry where it is (owners and finance, whose remembered login is a fixed few days).
     */
    public static function touch(array $tok, bool $slide = true): void {
        if (!$slide) return;
        if (self::ts((string) $tok['last_used_at']) > time() - self::SLIDE_AFTER_SECONDS) return;
        try {
            $expires = time() + self::DAYS * 86400;
            self::db()->prepare('UPDATE remember_tokens SET last_used_at = :n, expires_at = :x WHERE id = :id')
                ->execute(['n' => self::now(), 'x' => gmdate('Y-m-d H:i:s', $expires), 'id' => $tok['id']]);
            self::send($tok['type'], (string) $tok['raw'], $expires);
        } catch (Throwable $e) {
            app_log_ignored('remember.php:touch', $e);
        }
    }

    /** Throw away one token found by lookup() that turned out not to be usable (password changed, account gone). */
    public static function drop(array $tok): void {
        try {
            self::db()->prepare('DELETE FROM remember_tokens WHERE id = :id')->execute(['id' => $tok['id']]);
        } catch (Throwable $e) {
            app_log_ignored('remember.php:drop', $e);
        }
        self::clearCookie($tok['type']);
    }

    /** Sign out of this device: delete its token (if any) and clear the cookie. Safe to call at any time. */
    public static function forget(string $type): void {
        $raw = $_COOKIE[self::name($type)] ?? '';
        if (is_string($raw) && preg_match(self::FORMAT, $raw, $m)) {
            try {
                self::db()->prepare('DELETE FROM remember_tokens WHERE selector = :s AND user_type = :t')
                    ->execute(['s' => $m[1], 't' => $type]);
            } catch (Throwable $e) {
                app_log_ignored('remember.php:forget', $e);
            }
        }
        self::clearCookie($type);
    }

    /** Delete every remembered device of one person. $userId is admin_users.id or members.id. */
    public static function forgetAll(string $type, int $userId): void {
        try {
            self::db()->prepare('DELETE FROM remember_tokens WHERE user_type = :t AND user_id = :u')
                ->execute(['t' => $type, 'u' => $userId]);
        } catch (Throwable $e) {
            app_log_ignored('remember.php:forgetAll', $e);
        }
        self::clearCookie($type);
    }
}
