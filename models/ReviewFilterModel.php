<?php
/**
 * DCW Engage - named filters for Application review, private to the staff account that saved them.
 *
 * Only the queue's own address parameters are kept, so a saved filter is a link back to the queue and grants
 * nothing: the queue still decides which programs the person may see.
 */
class ReviewFilterModel {
    public const KEYS      = ['form', 'status', 'answer'];
    public const MAX       = 20;
    public const NAME_MAX  = 60;
    public const QUERY_MAX = 1000;

    public function __construct(private PDO $db) {}

    /** The person's filters by name, or null before the migration has been run. */
    public function forAdmin(int $adminId): ?array {
        try {
            $st = $this->db->prepare('SELECT id, name, query FROM admin_review_filters WHERE admin_id = ? ORDER BY name');
            $st->execute([$adminId]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            app_log_ignored('ReviewFilterModel::forAdmin', $e);
            return null;
        }
    }

    /** The query string for the filter parameters in $params; '' when nothing is filtered. */
    public static function queryFrom(array $params): string {
        $keep = [];
        foreach (self::KEYS as $key) {
            if (is_string($params[$key] ?? null) && $params[$key] !== '') $keep[$key] = $params[$key];
        }
        return http_build_query($keep);
    }

    /** Saves under $name, replacing the person's filter of that name. Returns an error message, or null. */
    public function save(int $adminId, string $name, array $params): ?string {
        $name = trim($name);
        $query = self::queryFrom($params);
        if ($name === '') return 'Give the filter a name.';
        if (mb_strlen($name) > self::NAME_MAX) return 'Use a shorter name (up to ' . self::NAME_MAX . ' characters).';
        if ($query === '') return 'Choose a program or status before saving.';
        if (strlen($query) > self::QUERY_MAX) return 'This filter is too long to save.';

        $st = $this->db->prepare('SELECT COUNT(*) FROM admin_review_filters WHERE admin_id = ? AND name <> ?');
        $st->execute([$adminId, $name]);
        if ((int) $st->fetchColumn() >= self::MAX) {
            return 'You can keep ' . self::MAX . ' saved filters. Delete one first.';
        }
        $this->db->prepare('INSERT INTO admin_review_filters (admin_id, name, query) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE query = VALUES(query)')->execute([$adminId, $name, $query]);
        return null;
    }

    public function delete(int $adminId, int $filterId): void {
        $this->db->prepare('DELETE FROM admin_review_filters WHERE id = ? AND admin_id = ?')->execute([$filterId, $adminId]);
    }
}
