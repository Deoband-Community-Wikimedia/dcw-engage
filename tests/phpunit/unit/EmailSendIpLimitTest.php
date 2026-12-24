<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for EmailVerificationModel::allowSendFromIp().
 * Runs against in-memory SQLite (needs pdo_sqlite).
 */
/** @preserveGlobalState disabled */
final class EmailSendIpLimitTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../includes/rate_limiter.php';
        require ENGAGE_TESTS_DIR . '/../models/EmailVerificationModel.php';

        $failures = 0;

        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE rate_limit_hits (
            id INTEGER PRIMARY KEY AUTOINCREMENT, bucket TEXT NOT NULL, key_hash TEXT NOT NULL, hit_at TEXT NOT NULL)');
        RateLimiter::useConnection($pdo);

        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $allowed = 0;
        for ($i = 0; $i < EmailVerificationModel::MAX_SENDS_PER_IP + 5; $i++) {
            if (EmailVerificationModel::allowSendFromIp()) $allowed++;
        }
        check('one IP stops at the cap', $allowed === EmailVerificationModel::MAX_SENDS_PER_IP);
        check('refused attempts are not counted',
            (int) $pdo->query('SELECT COUNT(*) FROM rate_limit_hits')->fetchColumn() === EmailVerificationModel::MAX_SENDS_PER_IP);

        $_SERVER['REMOTE_ADDR'] = '198.51.100.7';
        check('another IP is not affected', EmailVerificationModel::allowSendFromIp());
    }
}
