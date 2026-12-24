<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for includes/not_found_log.php, on an in-memory SQLite database:
 */
/** @preserveGlobalState disabled */
final class NotFoundLogTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../includes/not_found_log.php';

        $failures = 0;
        $checks = 0;

        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE rate_limit_hits (
            id INTEGER PRIMARY KEY AUTOINCREMENT, bucket TEXT NOT NULL, key_hash TEXT NOT NULL, hit_at TEXT NOT NULL)');
        RateLimiter::useConnection($pdo);

        check('first hit on an address is logged', nf_should_log('/missing') === true);
        check('a repeat is not', nf_should_log('/missing') === false);
        check('a different address is', nf_should_log('/other') === true);

        $pdo->exec("UPDATE rate_limit_hits SET hit_at = '" . gmdate('Y-m-d H:i:s', time() - NF_LOG_WINDOW - 5) . "'");
        check('logged again after the window', nf_should_log('/missing') === true);

        $pdo->exec('DELETE FROM rate_limit_hits');
        $logged = 0;
        for ($i = 0; $i < NF_LOG_MAX + 20; $i++) {
            if (nf_should_log('/scan-' . $i)) $logged++;
        }
        check('total lines are capped', $logged === NF_LOG_MAX);
    }
}
