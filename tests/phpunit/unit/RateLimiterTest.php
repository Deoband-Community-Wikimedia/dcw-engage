<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for includes/rate_limiter.php. No framework needed:
 *
 * Runs against an in-memory SQLite database (needs the pdo_sqlite extension), so it touches no real data.
 * Exits with status 1 if any check fails. Meant to be ported to PHPUnit when that is added.
 */
/** @preserveGlobalState disabled */
final class RateLimiterTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../includes/rate_limiter.php';

        $failures = 0;
        $checks = 0;

        function freshDb(): PDO {
            $pdo = new PDO('sqlite::memory:', null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $pdo->exec('CREATE TABLE rate_limit_hits (
                id INTEGER PRIMARY KEY AUTOINCREMENT, bucket TEXT NOT NULL, key_hash TEXT NOT NULL, hit_at TEXT NOT NULL)');
            RateLimiter::useConnection($pdo);
            return $pdo;
        }

        /** Put a hit in the table as if it happened $secondsAgo seconds ago, through the same hashing as the class. */
        function hitAt(PDO $pdo, string $bucket, string $key, int $secondsAgo): void {
            // hit() always stamps "now", so write the row directly, using hit() once to learn the stored hash.
            RateLimiter::hit($bucket, [RateLimiter::rule($key, 1, 60)]);
            $pdo->prepare('UPDATE rate_limit_hits SET hit_at = :t WHERE id = (SELECT MAX(id) FROM rate_limit_hits)')
                ->execute(['t' => gmdate('Y-m-d H:i:s', time() - $secondsAgo)]);
        }

        // --- below the limit: allowed -----------------------------------------------------------------------------
        $pdo = freshDb();
        $rules = [RateLimiter::rule('acct:a@example.org', 3, 900)];
        check('no hits: allowed', RateLimiter::retryAfter('admin_login', $rules) === 0);
        RateLimiter::hit('admin_login', $rules);
        RateLimiter::hit('admin_login', $rules);
        check('2 of 3 hits: still allowed', RateLimiter::retryAfter('admin_login', $rules) === 0);

        // --- at the limit: blocked, with a sensible wait ----------------------------------------------------------
        RateLimiter::hit('admin_login', $rules);
        $wait = RateLimiter::retryAfter('admin_login', $rules);
        check('3 of 3 hits: blocked', $wait > 0);
        check('wait is within the window', $wait <= 900);

        // --- the window slides: old hits stop counting ------------------------------------------------------------
        $pdo = freshDb();
        hitAt($pdo, 'admin_login', 'acct:a@example.org', 1000);   // older than the 900 s window
        hitAt($pdo, 'admin_login', 'acct:a@example.org', 1000);
        hitAt($pdo, 'admin_login', 'acct:a@example.org', 1000);
        check('hits older than the window do not count', RateLimiter::retryAfter('admin_login', $rules) === 0);

        // The wait is until the OLDEST hit that still matters expires, not the newest.
        $pdo = freshDb();
        hitAt($pdo, 'admin_login', 'acct:a@example.org', 800);    // expires in 100 s
        hitAt($pdo, 'admin_login', 'acct:a@example.org', 300);
        hitAt($pdo, 'admin_login', 'acct:a@example.org', 10);
        $wait = RateLimiter::retryAfter('admin_login', $rules);
        check('wait ends when the 3rd most recent hit expires (about 100 s)', $wait >= 99 && $wait <= 101);

        // --- isolation --------------------------------------------------------------------------------------------
        $pdo = freshDb();
        for ($i = 0; $i < 3; $i++) RateLimiter::hit('admin_login', $rules);
        check('a different account is not affected',
            RateLimiter::retryAfter('admin_login', [RateLimiter::rule('acct:other@example.org', 3, 900)]) === 0);
        check('a different bucket is not affected', RateLimiter::retryAfter('track', $rules) === 0);

        // --- several rules: the strictest applies -----------------------------------------------------------------
        $pdo = freshDb();
        $both = [RateLimiter::rule('ip:203.0.113.9', 2, 900), RateLimiter::rule('acct:a@example.org', 10, 900)];
        RateLimiter::hit('admin_login', $both);
        RateLimiter::hit('admin_login', $both);
        check('IP rule blocks even though the account rule is not full', RateLimiter::retryAfter('admin_login', $both) > 0);
        // Same IP, a different account: still blocked by the IP rule (this is what per-session counting missed).
        $other = [RateLimiter::rule('ip:203.0.113.9', 2, 900), RateLimiter::rule('acct:b@example.org', 10, 900)];
        check('same IP, another account: blocked', RateLimiter::retryAfter('admin_login', $other) > 0);

        // --- clear() removes one key only -------------------------------------------------------------------------
        RateLimiter::clear('admin_login', 'acct:a@example.org');
        check('after clearing the account, the IP is still blocked', RateLimiter::retryAfter('admin_login', $both) > 0);
        RateLimiter::clear('admin_login', 'ip:203.0.113.9');
        check('after clearing the IP too, allowed', RateLimiter::retryAfter('admin_login', $both) === 0);

        // --- no personal data in the table ------------------------------------------------------------------------
        $pdo = freshDb();
        RateLimiter::hit('forgot_id', [RateLimiter::rule('email:person@example.org', 3, 3600), RateLimiter::rule('ip:198.51.100.7', 10, 900)]);
        $dump = json_encode($pdo->query('SELECT * FROM rate_limit_hits')->fetchAll());
        check('plain email is not stored', strpos($dump, 'person@example.org') === false);
        check('plain IP is not stored', strpos($dump, '198.51.100.7') === false);
        check('one row per distinct key', count($pdo->query('SELECT * FROM rate_limit_hits')->fetchAll()) === 2);

        // --- fails open when the table is missing -----------------------------------------------------------------
        $empty = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        RateLimiter::useConnection($empty);
        check('missing table: retryAfter allows', RateLimiter::retryAfter('admin_login', $rules) === 0);
        $threw = false;
        try { RateLimiter::hit('admin_login', $rules); RateLimiter::clear('admin_login', 'acct:a@example.org'); } catch (Throwable $e) { $threw = true; }
        check('missing table: hit() and clear() do not throw', !$threw);

        // --- ip() ---------------------------------------------------------------------------------------------------
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        check('IPv4 is used as is', RateLimiter::ip() === '203.0.113.9');
        $_SERVER['REMOTE_ADDR'] = '2001:db8:1:2:aaaa:bbbb:cccc:dddd';
        $a = RateLimiter::ip();
        $_SERVER['REMOTE_ADDR'] = '2001:db8:1:2:1111:2222:3333:4444';
        check('two IPv6 addresses in one /64 share a key', $a === RateLimiter::ip());
        $_SERVER['REMOTE_ADDR'] = '2001:db8:1:3::1';
        check('a different /64 gets a different key', $a !== RateLimiter::ip());
        $_SERVER['REMOTE_ADDR'] = 'not an ip';
        check('garbage REMOTE_ADDR gives "unknown"', RateLimiter::ip() === 'unknown');
        unset($_SERVER['REMOTE_ADDR']);
        check('missing REMOTE_ADDR gives "unknown"', RateLimiter::ip() === 'unknown');
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.50';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        check('forwarded headers are ignored unless configured', RateLimiter::ip() === '203.0.113.9');

        // --- allow() ----------------------------------------------------------------------------------------------
        $pdo = freshDb();
        check('allow: first two pass', RateLimiter::allow('x', 'k', 2, 900) && RateLimiter::allow('x', 'k', 2, 900));
        check('allow: third is refused', !RateLimiter::allow('x', 'k', 2, 900));
        check('allow: a refusal is not counted', (int) $pdo->query('SELECT COUNT(*) FROM rate_limit_hits')->fetchColumn() === 2);

        // --- minutes() ----------------------------------------------------------------------------------------------
        check('1 second shows as 1 minute', RateLimiter::minutes(1) === '1 minute');
        check('61 seconds rounds up to 2 minutes', RateLimiter::minutes(61) === '2 minutes');
        check('900 seconds is 15 minutes', RateLimiter::minutes(900) === '15 minutes');
    }
}
