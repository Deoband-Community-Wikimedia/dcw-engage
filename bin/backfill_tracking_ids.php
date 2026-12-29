<?php
/** Backfill tracking IDs on an existing install */
if (php_sapi_name() !== 'cli') {
    die("ERROR: This script can only be executed via terminal.");
}

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../models/ApplicationModel.php';

$appModel = new ApplicationModel();
$updated = $appModel->backfillMissingTrackingIds();

echo "[✓] Assigned tracking IDs to $updated application(s).\n";
