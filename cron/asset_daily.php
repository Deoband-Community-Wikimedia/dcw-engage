<?php
/**
 * Gadgets: the daily job.
 *   - closes borrow requests that went nowhere (approved but never handed over, or "needs info" never answered)
 *   - opens this quarter's usage reports (first run on or after 1 Jan / 1 Apr / 1 Jul / 1 Oct)
 *   - sends each report's reminder, once: when it opens, 7 days before it is due, on the due date, 7 and 14 days late
 *   - at 14 days late, one alert to support reviewers and owners
 *
 * Run once a day from cron. It is safe to run twice: nothing is created or emailed a second time.
 * Dates are worked out in Indian Standard Time.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/mailer.php';
require_once __DIR__ . '/../models/AssetModel.php';

try {
    $r = (new AssetModel())->dailyJob();
} catch (Throwable $e) {
    app_log('Gadget daily job failed: ' . $e->getMessage());
    fwrite(STDERR, "Gadget daily job failed. See app_errors.log.\n");
    exit(1);
}

echo 'Gadgets: ' . implode(', ', array_map(fn($k, $v) => "$k=$v", array_keys($r), $r)) . "\n";
