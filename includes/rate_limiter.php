<?php
/**
 * DCW Engage - Database-backed rate limiting.
 *
 * The old limits lived in $_SESSION, so clearing cookies reset them. These live in the database
 * (migrations/2026_12_18_rate_limits.sql, table rate_limit_hits), keyed by account AND by IP, so a script that
 * throws its cookies away still hits the wall.
 *
 * How it works: a sliding window. Each failed (or counted) attempt adds one row. A rule such as
 * "10 hits in 900 seconds" is full when the 10th most recent hit is still inside the window; the person is told
 * to wait until that hit falls out of it.
 *
 *   $rules = [
 *       RateLimiter::rule('acct:' . strtolower($email), 10, 900),
 *       RateLimiter::rule('ip:' . RateLimiter::ip(),    20, 900),
 *   ];
 *   $wait = RateLimiter::retryAfter('admin_login', $rules);   // seconds, 0 = go ahead
 *   ...on a failure:   RateLimiter::hit('admin_login', $rules);
 *   ...on a success:   RateLimiter::clear('admin_login', 'acct:' . strtolower($email));
 *
 * Design choices worth knowing:
 *   - Keys are stored as an HMAC, never as the plain email or IP, so the table holds no personal data.
 *   - A success clears the ACCOUNT key only, never the IP key. Otherwise someone could reset their own IP
 *     counter by signing in to an account they legitimately own between guesses.
 *   - Fails open: if the table does not exist yet (migration not run) or the database errors, nobody is
 *     locked out and the problem is logged. The old per-session limits stay in place as a second layer.
 *   - The IP is REMOTE_ADDR, with IPv6 grouped by /64. Behind a CDN or proxy every visitor can look like one
 *     address: set security.trusted_ip_header in config.php (for example 'HTTP_CF_CONNECTING_IP') ONLY if the
 *     host really sets that header, because anyone can forge it otherwise.
 *   - Old rows are deleted now and then while the limiter is used, so no cron job is needed.
 */
class RateLimiter {
    /** Rows older than this are deleted. Must be at least the longest window used anywhere. */
    private const KEEP_SECONDS = 86400;

    /** About one hit in this many also cleans out old rows. */
    private const CLEANUP_ONE_IN = 50;

    /** Used by tests to point the limiter at another database. */
    private static ?PDO $pdo = null;

    public static function useConnection(?PDO $pdo): void {
        self::$pdo = $pdo;
    }

    private static function db(): PDO {
        return self::$pdo ?? DB::getInstance()->getConnection();
    }

    /** One limit: at most $max hits for $key within $window seconds. */
    public static function rule(string $key, int $max, int $window): array {
        return ['key' => $key, 'max' => max(1, $max), 'window' => max(1, $window)];
    }

    /**
     * The caller's IP address, normalised for use as a key: IPv6 is cut to its /64 (one household or
     * network gets one address's worth of attempts, not 2^64 of them). 'unknown' if nothing usable.
     */
    public static function ip(): string {
        $ip = '';
        $header = self::config('security', 'trusted_ip_header');
        if (is_string($header) && $header !== '' && !empty($_SERVER[$header])) {
            // X-Forwarded-For style lists: the client is the first entry.
            $first = trim(explode(',', (string) $_SERVER[$header])[0]);
            if (filter_var($first, FILTER_VALIDATE_IP)) {
                $ip = $first;
            }
        }
        if ($ip === '') {
            $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
            $ip = filter_var($remote, FILTER_VALIDATE_IP) ? $remote : '';
        }
        if ($ip === '') {
            return 'unknown';
        }
        if (strpos($ip, ':') !== false) {
            $bin = @inet_pton($ip);
            if ($bin !== false && strlen($bin) === 16) {
                return bin2hex(substr($bin, 0, 8)) . '::/64';
            }
        }
        return $ip;
    }

    /**
     * Seconds the caller must wait before trying again, or 0 if no rule is full.
     * With several rules the longest wait wins. Never throws.
     */
    public static function retryAfter(string $bucket, array $rules): int {
        $wait = 0;
        try {
            $db  = self::db();
            $now = time();
            foreach ($rules as $r) {
                $since = gmdate('Y-m-d H:i:s', $now - $r['window']);
                // The $max-th most recent hit inside the window. If it exists the rule is full, and it
                // stops counting when it is $window seconds old.
                $st = $db->prepare('SELECT hit_at FROM rate_limit_hits
                    WHERE bucket = :b AND key_hash = :k AND hit_at > :since
                    ORDER BY hit_at DESC LIMIT 1 OFFSET ' . ((int) $r['max'] - 1));
                $st->execute(['b' => $bucket, 'k' => self::hash($bucket, $r['key']), 'since' => $since]);
                $at = $st->fetchColumn();
                if ($at !== false) {
                    $ts = (int) strtotime($at . ' UTC');
                    $wait = max($wait, $ts + $r['window'] - $now, 1);
                }
            }
        } catch (Throwable $e) {
            self::logProblem('rate_limiter:retryAfter', $e);
            return 0;   // fail open
        }
        return $wait;
    }

    /** Count one hit against every rule's key. Never throws. */
    public static function hit(string $bucket, array $rules): void {
        try {
            $db  = self::db();
            $now = gmdate('Y-m-d H:i:s');
            $ins = $db->prepare('INSERT INTO rate_limit_hits (bucket, key_hash, hit_at) VALUES (:b, :k, :t)');
            $done = [];
            foreach ($rules as $r) {
                $h = self::hash($bucket, $r['key']);
                if (isset($done[$h])) continue;
                $done[$h] = true;
                $ins->execute(['b' => $bucket, 'k' => $h, 't' => $now]);
            }
            if (random_int(1, self::CLEANUP_ONE_IN) === 1) {
                $db->prepare('DELETE FROM rate_limit_hits WHERE hit_at < :t')
                   ->execute(['t' => gmdate('Y-m-d H:i:s', time() - self::KEEP_SECONDS)]);
            }
        } catch (Throwable $e) {
            self::logProblem('rate_limiter:hit', $e);
        }
    }

    /** Check one limit and count the attempt. False when it is full. Fails open. */
    public static function allow(string $bucket, string $key, int $max, int $window): bool {
        $rules = [self::rule($key, $max, $window)];
        if (self::retryAfter($bucket, $rules) > 0) return false;
        self::hit($bucket, $rules);
        return true;
    }

    /** Forget one key's hits (after a success, for the ACCOUNT key only: see the note at the top). */
    public static function clear(string $bucket, string $key): void {
        try {
            self::db()->prepare('DELETE FROM rate_limit_hits WHERE bucket = :b AND key_hash = :k')
                ->execute(['b' => $bucket, 'k' => self::hash($bucket, $key)]);
        } catch (Throwable $e) {
            self::logProblem('rate_limiter:clear', $e);
        }
    }

    /** "5 minutes" / "1 minute" for messages. */
    public static function minutes(int $seconds): string {
        $m = max(1, (int) ceil($seconds / 60));
        return $m . ' minute' . ($m === 1 ? '' : 's');
    }

    // ---- internals -------------------------------------------------------------------------------------

    private static function hash(string $bucket, string $key): string {
        $secret = (string) self::config('security', 'otp_secret');
        if ($secret === '') {
            $secret = 'engage-rate-limit';
        }
        return hash_hmac('sha256', $bucket . '|' . $key, $secret);
    }

    /** One value from config.php, or null. */
    private static function config(string $section, string $name) {
        static $cfg = null;
        if ($cfg === null) {
            $file = __DIR__ . '/config.php';
            $cfg = is_file($file) ? (require $file) : [];
            if (!is_array($cfg)) $cfg = [];
        }
        return $cfg[$section][$name] ?? null;
    }

    /**
     * Log loudly, including a missing table: app_log_ignored() stays quiet about those, but here a missing
     * table means rate limiting is silently OFF, which someone must notice (run the migration).
     */
    private static function logProblem(string $where, Throwable $e): void {
        if (function_exists('app_log')) {
            app_log("$where: rate limiting is NOT working (failing open): " . get_class($e) . ': ' . $e->getMessage());
        }
    }
}
