<?php
/**
 * Gadgets: the daily job.
 *   - closes borrow requests that went nowhere (approved but never handed over, or "needs info" never answered)
 *   - opens this quarter's usage reports (first run on or after 1 Jan / 1 Apr / 1 Jul / 1 Oct); recalled and collected gadgets get none
 *   - sends each report's reminder, once: when it opens, 7 days before it is due, on the due date, 7 and 14 days late
 *   - at 14 days late, one alert to support reviewers and owners
 *   - recall reminders, once each: on the recall, 2 days before the date (skipped if the recall was that short), on the day after, and a final notice
 *     7 days late (with an alert to owners). They go to the holder, or to the member who collected it. A failed final email is retried for 3 days.
 *   - agreement: one email per loan per agreement version to holders still on an older agreement (a newer one binds them only if they accept it)
 *   - chat: one alert to support reviewers and owners for a collector or holder who has not answered in 3 days, or a pickup not collected by the
 *     day after the date
 *   - default: flags a recalled gadget still with its holder 3 days after the date (agreement v3 or later, recall made after they accepted it) and
 *     adds it to the same staff alert. Staff then confirm or dismiss; the job never records a default itself.
 *   - privacy: deletes chats and pickup notes 30 days after a recall closes (completed, cancelled or lost)
 *
 * Run once a day from cron. It is safe to run twice: nothing is created, emailed or deleted a second time.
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
