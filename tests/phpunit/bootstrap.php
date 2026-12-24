<?php
/**
 * PHPUnit setup:  phpunit -c tests/phpunit/phpunit.xml
 * Database tests need a THROWAWAY MariaDB database whose name ends in "_test" (it is dropped and recreated):
 *   ENGAGE_TEST_DB_NAME, ENGAGE_TEST_DB_USER, ENGAGE_TEST_DB_PASSWORD, ENGAGE_TEST_DB_HOST
 * Without ENGAGE_TEST_DB_NAME they are skipped. includes/config.php is never read or written.
 */
date_default_timezone_set('UTC');
$root = dirname(__DIR__, 2);
foreach (['includes/app_log.php', 'includes/audit.php', 'includes/db.php', 'includes/crypto.php', 'includes/csrf.php',
          'models/MemberModel.php', 'models/PointsModel.php', 'models/ReimbursementModel.php', 'models/AssetModel.php',
          'models/InternetSupportModel.php', 'includes/retention.php'] as $file) {
    require_once $root . '/' . $file;
}
require_once __DIR__ . '/DatabaseTestCase.php';
