<?php
/**
 * Tests for includes/not_found_log.php, on an in-memory SQLite database:
 *
 *     php tests/not_found_log_test.php
 */
require __DIR__ . '/../includes/not_found_log.php';

$failures = 0;
$checks = 0;
function check(string $name, bool $ok): void {
    global $failures, $checks;
    $checks++;
    if (!$ok) {
        $failures++;
        echo "FAIL: $name\n";
    }
}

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

echo $failures ? "$failures of $checks checks FAILED\n" : "OK: $checks checks passed\n";
exit($failures ? 1 : 0);
