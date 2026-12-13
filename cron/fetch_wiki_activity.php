<?php
/**
 * Wikimedia activity: the nightly job. Fetches global edits and the last 30 days for every active
 * member with a verified username, and deletes stats of anyone no longer eligible.
 * Safe to run twice; a lock stops two runs overlapping.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../models/WikiActivityModel.php';

set_time_limit(0);

$lock = fopen(sys_get_temp_dir() . '/dcw_wiki_activity.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit("Wiki activity: already running.\n");
}

try {
    $model   = new WikiActivityModel();
    $targets = $model->targets();
    $model->purgeExcept(array_keys($targets));

    $ok = $failed = 0;
    foreach ($targets as $memberId => $username) {
        try {
            $model->refresh((string) $memberId, (string) $username);
            $ok++;
        } catch (Throwable $e) {
            app_log('Wiki activity failed for ' . $memberId . ': ' . $e->getMessage());
            $failed++;
        }
    }
} catch (Throwable $e) {
    app_log('Wiki activity job failed: ' . $e->getMessage());
    fwrite(STDERR, "Wiki activity job failed. See app_errors.log.\n");
    exit(1);
}

echo "Wiki activity: fetched=$ok, failed=$failed\n";
