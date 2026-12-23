<?php
/**
 * DCW Engage - aggregate application counts per form, for /admin/stats.
 *
 * Counts only, no personal data. They are read from the applications themselves: scrubbing removes what people
 * wrote but keeps each row and its status. Deleting a form deletes its applications, and so its counts.
 */
require_once __DIR__ . '/../includes/retention.php';

class ApplicationStatsModel {
    /** applied = waiting + awaiting + accepted + rejected + discarded. unsubmitted is not part of it. */
    public const COLUMNS = ['applied', 'waiting', 'awaiting', 'accepted', 'rejected', 'discarded', 'unsubmitted'];

    public function __construct(private PDO $db) {}

    /** form id => [column => count]. A form with no applications has no entry. */
    public function countsByForm(): array {
        // An unsubmitted draft that expired is stored as Discarded; the scrub job logs that as its own doing.
        $rows = $this->db->query(
            "SELECT form_id, bucket, COUNT(*) AS n FROM (
                SELECT a.form_id, CASE
                    WHEN a.status IN ('New', 'Submitted', 'Under Review') THEN 'waiting'
                    WHEN a.status IN ('Accepted', 'Dispatched') THEN 'accepted'
                    WHEN a.status = 'Rejected' THEN 'rejected'
                    WHEN a.status = 'Discarded' THEN
                        CASE WHEN EXISTS (SELECT 1 FROM application_history h WHERE h.application_id = a.id
                                AND h.decision = 'discarded' AND h.decided_by = '" . Retention::SYSTEM . "')
                             THEN 'unsubmitted' ELSE 'discarded' END
                    WHEN a.sent_back_at IS NOT NULL OR EXISTS (SELECT 1 FROM application_history h
                            WHERE h.application_id = a.id AND h.decision = 'info_requested') THEN 'awaiting'
                    ELSE 'unsubmitted'
                END AS bucket
                FROM applications a
             ) t GROUP BY form_id, bucket"
        )->fetchAll(PDO::FETCH_ASSOC);

        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['form_id'];
            $out[$id] ??= array_fill_keys(self::COLUMNS, 0);
            $out[$id][$r['bucket']] = (int) $r['n'];
            if ($r['bucket'] !== 'unsubmitted') $out[$id]['applied'] += (int) $r['n'];
        }
        return $out;
    }
}
