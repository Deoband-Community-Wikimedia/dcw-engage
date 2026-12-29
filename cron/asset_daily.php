<?php
/** Gadgets: the daily job. */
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
