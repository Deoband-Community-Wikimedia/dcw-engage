<?php
/** Database migrations. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/../includes/db.php';
require __DIR__ . '/../includes/migrator.php';

$command = $argv[1] ?? 'status';
$name = basename($argv[2] ?? '');
$dir = __DIR__ . '/../migrations';

try {
    $db = DB::getInstance()->getConnection();
    $db->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);   // migrations may use PREPARE / EXECUTE
    $m = new Migrator($db, $dir);
    if (!$m->files()) throw new RuntimeException('No .sql files found in migrations/. Are they on this server?');

    // One run at a time.
    if ((int) $db->query("SELECT GET_LOCK('engage_migrate', 0)")->fetchColumn() !== 1) {
        throw new RuntimeException('Another migration run is in progress.');
    }

    if ($command === 'status') {
        $pending = $m->pending();
        echo $pending ? "Pending:\n  " . implode("\n  ", $pending) . "\n" : "Nothing pending.\n";
    } elseif ($command === 'baseline') {
        echo 'Recorded ' . $m->baseline() . " files as already applied.\n";
    } elseif ($command === 'up') {
        $m->up(function (string $file) { echo "Applied $file\n"; });
        echo "Done.\n";
    } elseif (($command === 'mark' || $command === 'forget') && in_array($name, $m->files(), true)) {
        $command === 'mark' ? $m->record($name) : $m->forget($name);
        echo "OK: $command $name\n";
    } else {
        throw new RuntimeException('Usage: php bin/migrate.php [status|baseline|up|mark NAME.sql|forget NAME.sql]');
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
