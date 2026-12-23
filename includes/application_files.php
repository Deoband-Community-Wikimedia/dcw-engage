<?php
/**
 * DCW Engage - the application_files table: which uploads each application's answers point at.
 *
 * It is an index, not the record. applications.form_data stays the source of truth, so /file still checks the
 * decoded answers, and bin/backfill_application_files.php can rebuild the table at any time. Before
 * migrations/2026_12_23_application_files.sql has run, saving works as before and /file scans the answers.
 */
require_once __DIR__ . '/app_log.php';

class ApplicationFiles {
    /** The upload paths among one application's answers (form_data as an array or as JSON). */
    public static function paths($formData): array {
        if (is_string($formData)) $formData = json_decode($formData, true);
        if (!is_array($formData)) return [];

        $paths = [];
        foreach ($formData as $value) {
            // The same names /file accepts: a plain file directly inside uploads/.
            if (is_string($value) && strlen($value) <= 255 && !str_contains($value, '..')
                && preg_match('#^uploads/[A-Za-z0-9._-]+$#D', $value)) {
                $paths[$value] = true;
            }
        }
        return array_keys($paths);
    }

    /**
     * Makes the rows for one application match its answers. Never throws: saving an application must not fail
     * because of the index. Returns false when the rows could not be written.
     */
    public static function sync(PDO $db, int $appId, $formData): bool {
        try {
            $db->prepare('DELETE FROM application_files WHERE application_id = ?')->execute([$appId]);
            $insert = $db->prepare('INSERT INTO application_files (application_id, file_path) VALUES (?, ?)');
            foreach (self::paths($formData) as $path) $insert->execute([$appId, $path]);
            return true;
        } catch (PDOException $e) {
            app_log_ignored('application_files:sync #' . $appId, $e);
            return false;
        }
    }

    /** Ids of the applications that hold $path, or null when the table cannot be read (migration not run). */
    public static function applicationIds(PDO $db, string $path): ?array {
        try {
            $st = $db->prepare('SELECT application_id FROM application_files WHERE file_path = ?');
            $st->execute([$path]);
            return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        } catch (PDOException $e) {
            app_log_ignored('application_files:lookup', $e);
            return null;
        }
    }
}
