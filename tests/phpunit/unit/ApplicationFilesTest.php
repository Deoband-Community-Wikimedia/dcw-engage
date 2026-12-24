<?php
use PHPUnit\Framework\TestCase;

/** Tests for includes/application_files.php (in-memory SQLite). */
/** @preserveGlobalState disabled */
final class ApplicationFilesTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../includes/application_files.php';

        $failures = 0;

        check('only upload paths are listed, once each', ApplicationFiles::paths([
            'cv' => 'uploads/a.pdf', 'again' => 'uploads/a.pdf', 'text' => 'see uploads/b.pdf', 'up' => 'uploads/..',
            'deep' => 'uploads/x/y.pdf', 'line' => "uploads/c.pdf\n", 'list' => ['uploads/d.pdf'], 'gone' => '[FILE_DELETED]',
        ]) === ['uploads/a.pdf']);
        check('JSON is accepted, with escaped slashes', ApplicationFiles::paths(json_encode(['cv' => 'uploads/a.pdf'])) === ['uploads/a.pdf']);
        check('bad data gives nothing', ApplicationFiles::paths('{nope') === [] && ApplicationFiles::paths(null) === []);

        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        check('no table: lookup says so, sync does not throw',
            ApplicationFiles::applicationIds($db, 'uploads/a.pdf') === null
            && ApplicationFiles::sync($db, 1, ['cv' => 'uploads/a.pdf']) === false);

        $db->exec('CREATE TABLE application_files (application_id INT, file_path TEXT, PRIMARY KEY (application_id, file_path))');
        ApplicationFiles::sync($db, 1, ['cv' => 'uploads/a.pdf']);
        check('indexed', ApplicationFiles::applicationIds($db, 'uploads/a.pdf') === [1]);
        ApplicationFiles::sync($db, 1, ['cv' => 'uploads/b.pdf']);
        check('a replaced file leaves the index', ApplicationFiles::applicationIds($db, 'uploads/a.pdf') === []
            && ApplicationFiles::applicationIds($db, 'uploads/b.pdf') === [1]);
        ApplicationFiles::sync($db, 1, ['cv' => '[FILE_DELETED]']);
        check('a scrubbed application has no rows', ApplicationFiles::applicationIds($db, 'uploads/b.pdf') === []);
    }
}
