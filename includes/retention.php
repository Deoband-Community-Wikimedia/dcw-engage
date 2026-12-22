<?php
/**
 * DCW Engage - retention rules for applications, used by cron/scrub_pii.php.
 *
 * "Awaiting applicant" means staff sent the application back for information. A draft that was never sent back
 * is the applicant's own unsubmitted draft. Both are stored as status 'Draft'.
 *
 *   - Awaiting applicant for more than AWAITING_DAYS: rejected automatically.
 *   - Rejected that way: scrubbed AUTO_REJECTED_DAYS after the rejection.
 *   - Own draft, not edited for DRAFT_DAYS, on a closed form: scrubbed.
 *   - Discarded: scrubbed after 6 months. Rejected/Accepted (6 months) and Dispatched (30 days) as before.
 *   - New / Under Review are never changed here; old ones are only listed for a person.
 *
 * The caller skips membership applications when scrubbing.
 */
final class Retention {
    public const AWAITING_DAYS      = 30;
    public const AUTO_REJECTED_DAYS = 90;
    public const DRAFT_DAYS         = 90;
    public const STALE_OPEN_DAYS    = 90;
    public const SYSTEM             = 'system';

    public const AUTO_REJECT_NOTE = 'Closed automatically: we did not receive the information the reviewers asked for within 30 days.';

    /** An application was sent back if it carries the time, or (older rows) a logged request for information. */
    private const ASKED = "EXISTS (SELECT 1 FROM application_history h WHERE h.application_id = a.id AND h.decision = 'info_requested')
        OR EXISTS (SELECT 1 FROM membership_decisions m WHERE m.application_id = a.id AND m.decision = 'info_requested')";

    private const ASKED_AT = "COALESCE(a.sent_back_at,
        (SELECT MAX(h.decided_at) FROM application_history h WHERE h.application_id = a.id AND h.decision = 'info_requested'),
        (SELECT MAX(m.decided_at) FROM membership_decisions m WHERE m.application_id = a.id AND m.decision = 'info_requested'))";

    public function __construct(private PDO $db) {}

    /** The new rules need both decision tables; an old database may not have application_history yet. */
    public function ready(): bool {
        try {
            $this->db->query('SELECT 1 FROM application_history LIMIT 1')->fetchAll();
            $this->db->query('SELECT 1 FROM membership_decisions LIMIT 1')->fetchAll();
            return true;
        } catch (PDOException $e) {
            return false;
        }
    }

    private static function overdue(): string {
        return "a.status = 'Draft' AND a.email NOT LIKE '[REDACTED]%'
            AND (a.sent_back_at IS NOT NULL OR " . self::ASKED . ")
            AND " . self::ASKED_AT . " < UTC_TIMESTAMP() - INTERVAL " . self::AWAITING_DAYS . " DAY";
    }

    /** Applications that have waited too long for the applicant. */
    public function overdueAwaiting(): array {
        return $this->db->query(
            "SELECT a.id, a.email, a.applicant_name, a.tracking_id, f.form_type, f.schema_json
               FROM applications a JOIN forms f ON f.id = a.form_id
              WHERE " . self::overdue() . " ORDER BY a.id"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Reject one overdue application and record that the system did it. The conditions are checked again in the
     * UPDATE, so a reply that arrives mid-run wins. $membership picks the decision table.
     */
    public function autoReject(int $id, bool $membership): bool {
        $this->db->beginTransaction();
        try {
            $up = $this->db->prepare("UPDATE applications a SET a.status = 'Rejected' WHERE a.id = :id AND " . self::overdue());
            $up->execute(['id' => $id]);
            if ($up->rowCount() !== 1) {
                $this->db->rollBack();
                return false;
            }
            $table = $membership ? 'membership_decisions' : 'application_history';
            $this->db->prepare("INSERT INTO $table (application_id, decision, reason, decided_by) VALUES (:a, 'rejected', :r, :b)")
                ->execute(['a' => $id, 'r' => self::AUTO_REJECT_NOTE, 'b' => self::SYSTEM]);
            $this->db->prepare('DELETE FROM magic_links WHERE application_id = :a')->execute(['a' => $id]);
            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Applications whose personal data is due to be scrubbed. With $newRules false this is only the older rule.
     * Rows already scrubbed are left out: scrubbing touches updated_at, so they would otherwise come back.
     */
    public function dueForScrub(bool $newRules): array {
        $rules = ["a.status IN ('Rejected', 'Accepted') AND a.updated_at < NOW() - INTERVAL 6 MONTH",
                  "a.status = 'Dispatched' AND a.updated_at < NOW() - INTERVAL 30 DAY"];
        if ($newRules) {
            $rules[] = "a.status = 'Discarded' AND a.updated_at < NOW() - INTERVAL 6 MONTH";
            $rules[] = "a.status = 'Draft' AND a.sent_back_at IS NULL AND NOT (" . self::ASKED . ")
                AND a.updated_at < NOW() - INTERVAL " . self::DRAFT_DAYS . " DAY
                AND (f.is_active = 0 OR f.deadline_at < UTC_TIMESTAMP())";
            // The latest rejection has to be the automatic one: a person's later decision gets the 6-month rule.
            $days = self::AUTO_REJECTED_DAYS;
            foreach (['application_history', 'membership_decisions'] as $table) {
                $rules[] = "a.status = 'Rejected' AND a.updated_at < NOW() - INTERVAL $days DAY
                    AND (SELECT CASE WHEN d.decided_by = '" . self::SYSTEM . "' AND d.decided_at < NOW() - INTERVAL $days DAY
                                THEN 1 ELSE 0 END
                           FROM $table d WHERE d.application_id = a.id AND d.decision = 'rejected'
                          ORDER BY d.id DESC LIMIT 1) = 1";
            }
        }
        return $this->db->query(
            "SELECT a.id, a.status, a.form_data, f.form_type
               FROM applications a JOIN forms f ON f.id = a.form_id
              WHERE ((" . implode(') OR (', $rules) . ")) AND a.email NOT LIKE '[REDACTED]%' ORDER BY a.id"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Old applications still waiting on a reviewer. Listed only. */
    public function staleOpen(): array {
        return $this->db->query(
            "SELECT id, status FROM applications
              WHERE status IN ('New', 'Under Review') AND email NOT LIKE '[REDACTED]%'
                AND updated_at < NOW() - INTERVAL " . self::STALE_OPEN_DAYS . " DAY ORDER BY id"
        )->fetchAll(PDO::FETCH_ASSOC);
    }
}
