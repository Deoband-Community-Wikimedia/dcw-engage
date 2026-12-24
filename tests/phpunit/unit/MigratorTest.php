<?php
use PHPUnit\Framework\TestCase;

/** Tests for includes/migrator.php (in-memory SQLite). */
/** @preserveGlobalState disabled */
final class MigratorTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../includes/migrator.php';

        $failures = 0;
        function refused(callable $fn): bool {
            try { $fn(); } catch (RuntimeException $e) { return true; }
            return false;
        }

        check('split ignores ; in strings and comments', Migrator::split("-- a; b\nSELECT 'x;y'; /* ; */ SELECT `a;b`, \"c;\" # ;\n;")
            === ["SELECT 'x;y'", 'SELECT `a;b`, "c;"']);
        check('DELIMITER is refused', refused(fn() => Migrator::split("DELIMITER $$\nSELECT 1$$")));

        $dir = sys_get_temp_dir() . '/migrator_' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("$dir/2026_01_01_old.sql", 'CREATE TABLE old_one (id INT);');
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $m = new Migrator($db, $dir);
        $log = function (string $f) {};

        check('up refuses before baseline', refused(fn() => $m->up($log)));
        check('baseline records without running', $m->baseline() === 1 && $m->pending() === []
            && !$db->query("SELECT 1 FROM sqlite_master WHERE name = 'old_one'")->fetch());
        check('baseline only once', refused(fn() => $m->baseline()));

        file_put_contents("$dir/2026_02_01_new.sql", 'CREATE TABLE new_one (id INT); INSERT INTO new_one VALUES (1);');
        $m->up($log);
        check('new file runs and is recorded', (int) $db->query('SELECT COUNT(*) FROM new_one')->fetchColumn() === 1 && $m->pending() === []);

        file_put_contents("$dir/2026_03_01_bad.sql", 'CREATE TABLE half (id INT); NOT SQL;');
        check('a failing file stops the run', refused(fn() => $m->up($log)));
        check('and stays pending', $m->pending() === ['2026_03_01_bad.sql']);

        array_map('unlink', glob("$dir/*"));
        rmdir($dir);
    }
}
