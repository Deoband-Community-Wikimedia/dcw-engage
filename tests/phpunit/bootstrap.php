<?php
/** PHPUnit setup; database tests need a throwaway database ending in _test. */
date_default_timezone_set('UTC');
$root = dirname(__DIR__, 2);
foreach (['includes/app_log.php', 'includes/audit.php', 'includes/db.php', 'includes/crypto.php', 'includes/csrf.php',
          'models/MemberModel.php', 'models/PointsModel.php', 'models/ReimbursementModel.php', 'models/AssetModel.php',
          'models/InternetSupportModel.php', 'includes/retention.php'] as $file) {
    require_once $root . '/' . $file;
}
require_once __DIR__ . '/DatabaseTestCase.php';
