<?php
/**
 * DCW Engage - runs the files in migrations/ once each and records them in schema_migrations.
 * Used by bin/migrate.php. MySQL/MariaDB commit on every ALTER/CREATE, so a failed file cannot be rolled back:
 * it stops there, stays unrecorded, and a person has to finish or undo it.
 */
class Migrator {
    private PDO $db;
    private string $dir;

    public function __construct(PDO $db, string $dir) {
        $this->db = $db;
        $this->dir = rtrim($dir, '/');
        $db->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
            filename VARCHAR(190) NOT NULL PRIMARY KEY, applied_at DATETIME NOT NULL)');
        $this->carryOverRenamed();
    }

    /** Records made under a file's old name move to its new one, so a renamed file is not run again. */
    private function carryOverRenamed(): void {
        $map = is_file($this->dir . '/renamed.php') ? require $this->dir . '/renamed.php' : [];
        if (!$map) return;
        $rename = $this->db->prepare('UPDATE schema_migrations SET filename = ? WHERE filename = ?');
        foreach (array_intersect($this->applied(), array_keys($map)) as $old) $rename->execute([$map[$old], $old]);
    }

    /** Every .sql file name, sorted. New migrations take the next number, as in 050_name.sql, so they run in order. */
    public function files(): array {
        $files = array_map('basename', glob($this->dir . '/*.sql') ?: []);
        sort($files, SORT_STRING);
        return $files;
    }

    public function applied(): array {
        return $this->db->query('SELECT filename FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
    }

    public function pending(): array {
        return array_values(array_diff($this->files(), $this->applied()));
    }

    public function record(string $file): void {
        $this->db->prepare('INSERT INTO schema_migrations (filename, applied_at) VALUES (?, ?)')
            ->execute([$file, gmdate('Y-m-d H:i:s')]);
    }

    public function forget(string $file): void {
        $this->db->prepare('DELETE FROM schema_migrations WHERE filename = ?')->execute([$file]);
    }

    /** Marks everything present as already applied, without running it. Only on a database never recorded before. */
    public function baseline(): int {
        if ($this->applied()) throw new RuntimeException('Already baselined. Nothing was changed.');
        foreach ($this->files() as $file) $this->record($file);
        return count($this->files());
    }

    /** Runs the pending files in order. $log is called with each file name once it has succeeded. */
    public function up(callable $log): void {
        if (!$this->applied()) {
            throw new RuntimeException('Nothing is recorded yet. Run "baseline" first, or every old migration would run again.');
        }
        foreach ($this->pending() as $file) {
            if (!preg_match('/^\d{3}_[A-Za-z0-9_]+\.sql$/', $file)) {
                throw new RuntimeException("$file: name new migrations like 050_name.sql, with the next number. Delete old-named copies from the server.");
            }
            $sql = (string) file_get_contents($this->dir . '/' . $file);
            foreach (self::split($sql) as $i => $statement) {
                try {
                    $result = $this->db->query($statement);
                    if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') while ($result->nextRowset()) {}   // CALL returns several
                    $result->closeCursor();
                } catch (PDOException $e) {
                    throw new RuntimeException("$file, statement " . ($i + 1) . ': ' . $e->getMessage()
                        . ' Earlier statements in this file have already been applied.');
                }
            }
            $this->record($file);
            $log($file);
        }
    }

    /** Splits SQL on semicolons that are not inside a string, a quoted name or a comment. */
    public static function split(string $sql): array {
        if (preg_match('/^\s*DELIMITER\b/mi', $sql)) {
            throw new RuntimeException('DELIMITER is not supported. Run this file in phpMyAdmin, then "mark" it.');
        }
        $token = '~\'(?:\\\\.|\'\'|[^\'\\\\])*+\'|"(?:\\\\.|""|[^"\\\\])*+"|`(?:``|[^`])*+`'
               . '|(?:--(?=\s|$)|\#)[^\n]*|/\*.*?\*/|;|.~s';
        preg_match_all($token, $sql, $m);
        $out = [];
        $current = '';
        foreach ($m[0] as $t) {
            if ($t === ';') {
                if (trim($current) !== '') $out[] = trim($current);
                $current = '';
            } elseif (str_starts_with($t, '--') || $t[0] === '#' || (str_starts_with($t, '/*') && !str_starts_with($t, '/*!'))) {
                $current .= ' ';
            } else {
                $current .= $t;
            }
        }
        if (trim($current) !== '') $out[] = trim($current);
        return $out;
    }
}
