<?php
/**
 * Fills application_files from the answers already stored. Server command line only.
 *
 *   php bin/backfill_application_files.php
 *
 * Run once after migrations/2026_12_23_application_files.sql. Safe to run again: it rebuilds each
 * application's rows from its answers. Applications are never changed.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/application_files.php';

$db = DB::getInstance()->getConnection();
$batch = $db->prepare('SELECT id, form_data FROM applications WHERE id > ? ORDER BY id LIMIT 500');

$last = 0;
$seen = 0;
$failed = 0;
do {
    $batch->execute([$last]);
    $rows = $batch->fetchAll();
    foreach ($rows as $row) {
        $last = (int) $row['id'];
        $seen++;
        if (!ApplicationFiles::sync($db, $last, $row['form_data'])) $failed++;
    }
} while ($rows);

echo "Indexed $seen application(s), $failed failed.\n";
exit($failed ? 1 : 0);
