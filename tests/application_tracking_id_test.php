<?php
/**
 * Tests that a new application keeps the tracking ID reserved for its uploads. No framework needed:
 *
 *     php tests/application_tracking_id_test.php
 *
 * Runs saveApplication() against an in-memory SQLite database. Exits with status 1 if any check fails.
 */
class DB {
    private static $instance;
    private $pdo;
    private function __construct() {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }
    public static function getInstance() { return self::$instance ??= new self(); }
    public function getConnection() { return $this->pdo; }
}
require __DIR__ . '/../models/ApplicationModel.php';
require __DIR__ . '/../models/FileUploader.php';

$db = DB::getInstance()->getConnection();
$db->exec('CREATE TABLE forms (id INTEGER PRIMARY KEY, form_type TEXT, is_active INTEGER, deadline_at TEXT)');
$db->exec('CREATE TABLE applications (id INTEGER PRIMARY KEY, form_id INTEGER, email TEXT, applicant_name TEXT,
    status TEXT, form_data TEXT, tracking_id TEXT UNIQUE, UNIQUE (form_id, email))');
$db->exec("INSERT INTO forms VALUES (1, 'scholarship', 1, NULL)");

$failures = 0;
function check(string $name, bool $ok): void {
    global $failures;
    if (!$ok) { $failures++; echo "FAIL: $name\n"; }
}

$model = new ApplicationModel();
$save = fn(string $email, ?string $reserved = null) =>
    $model->getTrackingId($model->saveApplication(1, $email, 'Test', 'New', '{}', null, $reserved));

$reserved = ApplicationModel::generateTrackingId();
check('reserved ID has the usual shape', (bool) preg_match('/^DCW-[2-9A-HJKMNP-Z]{8}\z/', $reserved));
check('file name carries the reserved ID',
    str_starts_with(FileUploader::storedName($reserved, 'cv', 'pdf', 'abc'), "application_{$reserved}_cv_"));
check('the row is saved with the reserved ID', $save('a@example.org', $reserved) === $reserved);

$second = $save('b@example.org', $reserved);
check('a clashing reserved ID is replaced, not fatal', $second !== $reserved && str_starts_with($second, 'DCW-'));
check('without a reserved ID one is still generated', str_starts_with($save('c@example.org'), 'DCW-'));

echo $failures === 0 ? "OK: all checks passed\n" : "$failures checks FAILED\n";
exit($failures === 0 ? 0 : 1);
