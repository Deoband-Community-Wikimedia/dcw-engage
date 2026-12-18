<?php
/**
 * Sends queued bulk emails to members (queued from /admin/email-bulk), a few at a time.
 * Run every 5 minutes from cron. At most BULK_PER_RUN emails per run, so 30 per run is 360 an hour;
 * set it to fit your mail host's hourly limit. Safe to run twice at once: a lock lets only one run send.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}
const BULK_PER_RUN = 30;

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/app_log.php';
require_once __DIR__ . '/../includes/mailer.php';
require_once __DIR__ . '/../includes/mail/MemberMessageMail.php';
require_once __DIR__ . '/../models/MemberBulkMailModel.php';
require_once __DIR__ . '/../models/MemberStrikeModel.php';

$db = DB::getInstance()->getConnection();
if ((int) $db->query("SELECT GET_LOCK('member_bulk_send', 0)")->fetchColumn() !== 1) exit("Another run is sending.\n");

$bulk = new MemberBulkMailModel();
$strikes = new MemberStrikeModel();
$sent = 0;
try {
    foreach ($bulk->nextBatch(BULK_PER_RUN) as $r) {
        if ($strikes->isStruck($r['member_id'])) { $bulk->mark((int) $r['id'], 'skipped'); continue; }
        try {
            $ok = MemberMessageMail::send($r['email'], $r['name'], $r['subject'], $r['body'], null);
        } catch (Throwable $e) {
            app_log("Bulk email {$r['bulk_id']} to {$r['member_id']} failed: " . $e->getMessage());
            $ok = false;
        }
        if ($ok) { $bulk->mark((int) $r['id'], 'sent'); $sent++; } else { $bulk->retryOrFail((int) $r['id']); }
    }
    foreach ($bulk->closeFinished() as $id) {
        AuditLog::record('member.bulk_email_done', null, 'cron', 'bulk #' . $id, 'All queued emails handled.');
    }
} finally {
    $db->query("SELECT RELEASE_LOCK('member_bulk_send')");
}
echo "Sent $sent.\n";
