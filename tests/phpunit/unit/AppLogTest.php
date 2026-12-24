<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for the log rotation in includes/app_log.php. No framework, no database; it works in a throwaway
 * folder in the system temp directory and removes it afterwards:
 *
 * Exits with status 1 if any check fails. Meant to be ported to PHPUnit when that is added.
 */
/** @preserveGlobalState disabled */
final class AppLogTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../includes/app_log.php';

        $failures = 0;
        $checks = 0;

        function names(string $dir): array {
            $n = array_values(array_diff((array) scandir($dir), ['.', '..']));
            sort($n);
            return $n;
        }

        $dir = sys_get_temp_dir() . '/dcw_log_test_' . bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        $log = $dir . '/app_errors.log';

        // --- a missing table is reported once an hour, not on every page view ----------------------------------------
        $key = 'no such table ' . bin2hex(random_bytes(4));
        check('first time is logged', app_log_once_per_hour($key, $dir));
        check('repeat within the hour is not', !app_log_once_per_hour($key, $dir));
        check('another table is logged', app_log_once_per_hour($key . '2', $dir));
        foreach ((array) glob($dir . '/engage_log_*') as $marker) touch($marker, time() - 3601);
        check('logged again after an hour', app_log_once_per_hour($key, $dir));
        foreach ((array) glob($dir . '/engage_log_*') as $marker) unlink($marker);

        // --- one entry stays on one line, whatever kind of line break it holds -------------------------------------
        check('LF becomes " | "', app_log_single_line("a\nb") === 'a | b');
        check('CRLF becomes one " | "', app_log_single_line("a\r\nb") === 'a | b');
        check('a bare CR becomes " | " (it must not survive)', app_log_single_line("a\rb") === 'a | b');
        check('mixed line breaks', app_log_single_line("a\r\nb\rc\nd") === 'a | b | c | d');
        check('no line break of any kind is left',
            preg_match('/[\r\n]/', app_log_single_line("x\r\ny\rz\nw\n\n")) === 0);
        check('non-strings are turned into text', app_log_single_line(42) === '42');
        check('the redacted path folds a bare CR too', app_log_redact("one\rtwo") === 'one | two');

        // --- a log under the limit is left alone -----------------------------------------------------------------
        file_put_contents($log, str_repeat('x', 100));
        check('under the limit: nothing rotated', app_log_rotate_if_needed($log, 1000, 5) === false);
        check('under the limit: file untouched', names($dir) === ['app_errors.log'] && filesize($log) === 100);
        check('exactly at the limit: nothing rotated', app_log_rotate_if_needed($log, 100, 5) === false);

        // --- a missing log is not an error -----------------------------------------------------------------------
        @unlink($log);
        check('no log file yet: nothing rotated, no error', app_log_rotate_if_needed($log, 10, 5) === false);

        // --- over the limit: renamed, content kept, .log ending kept ---------------------------------------------
        file_put_contents($log, str_repeat('y', 500));
        check('over the limit: rotated', app_log_rotate_if_needed($log, 100, 5) === true);
        $after = names($dir);
        check('the live log is gone, so the next line starts a new file', !is_file($log));
        check('exactly one rotated file exists', count($after) === 1);
        check('rotated name is app_errors-YYYYmmdd-HHiiss-xxxx.log',
            count($after) === 1 && preg_match('/^app_errors-\d{8}-\d{6}-[0-9a-f]{4}\.log$/', $after[0]) === 1);
        check('rotated file still ends in .log (the .htaccess rule refuses *.log over HTTP)', substr($after[0] ?? '', -4) === '.log');
        check('rotated file holds the old content', count($after) === 1 && filesize($dir . '/' . $after[0]) === 500);

        // --- only the newest $keep rotated files are kept --------------------------------------------------------
        foreach (names($dir) as $n) { unlink($dir . '/' . $n); }
        foreach (['20010101', '20010102', '20010103', '20010104', '20010105', '20010106'] as $day) {
            file_put_contents($dir . "/app_errors-$day-120000-abcd.log", 'old');
        }
        file_put_contents($dir . '/other.log', 'not ours');                  // another log: never touched
        file_put_contents($dir . '/app_errors-notes.log', 'not rotated');    // looks similar, is not a rotation
        file_put_contents($dir . '/app_errors.log.bak', 'backup');
        file_put_contents($log, str_repeat('z', 500));
        check('rotated with 6 older files present', app_log_rotate_if_needed($log, 100, 3) === true);
        $rotated = array_values(array_filter(names($dir), fn($n) => preg_match('/^app_errors-\d{8}-\d{6}-[0-9a-f]{4}\.log$/', $n)));
        check('only 3 rotated files remain', count($rotated) === 3);
        check('the four oldest were removed',
            !is_file($dir . '/app_errors-20010101-120000-abcd.log') && !is_file($dir . '/app_errors-20010102-120000-abcd.log')
            && !is_file($dir . '/app_errors-20010103-120000-abcd.log') && !is_file($dir . '/app_errors-20010104-120000-abcd.log'));
        check('the two newest old files were kept',
            is_file($dir . '/app_errors-20010105-120000-abcd.log') && is_file($dir . '/app_errors-20010106-120000-abcd.log'));
        check('the freshly rotated file was kept', count(array_filter($rotated, fn($n) => !str_contains($n, '-2001010'))) === 1);
        check('unrelated files are not touched',
            is_file($dir . '/other.log') && is_file($dir . '/app_errors-notes.log') && is_file($dir . '/app_errors.log.bak'));

        // --- a log file name without an extension ----------------------------------------------------------------
        $plain = $dir . '/engage';
        file_put_contents($plain, str_repeat('p', 500));
        check('extension-less log rotates', app_log_rotate_if_needed($plain, 100, 5) === true && !is_file($plain));
        check('extension-less rotated name is engage-YYYYmmdd-HHiiss-xxxx',
            count(array_filter(names($dir), fn($n) => preg_match('/^engage-\d{8}-\d{6}-[0-9a-f]{4}$/', $n))) === 1);

        // --- clean up ---------------------------------------------------------------------------------------------
        foreach (names($dir) as $n) { @unlink($dir . '/' . $n); }
        @rmdir($dir);
    }
}
