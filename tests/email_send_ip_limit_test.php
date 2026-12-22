<?php
/**
 * Tests for EmailVerificationModel::allowSendFromIp().  php tests/email_send_ip_limit_test.php
 * Runs against in-memory SQLite (needs pdo_sqlite).
 */
require __DIR__ . '/../includes/rate_limiter.php';
require __DIR__ . '/../models/EmailVerificationModel.php';

$failures = 0;
function check(string $name, bool $ok): void {
    global $failures;
    if (!$ok) { $failures++; echo "FAIL: $name\n"; }
}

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

echo $failures === 0 ? "OK: all checks passed\n" : "$failures checks FAILED\n";
exit($failures === 0 ? 0 : 1);
