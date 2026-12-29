<?php
/** Audit Log */
require_once __DIR__ . '/app_log.php';

class AuditLog {
    /** Record one action. */
    /** Record something that happened, from code that doesn't know who is signed in (models). */
    public static function activity(string $action, ?string $target = null, ?string $detail = null, string $by = ''): void {
        $id = null;
        $who = $by;
        if (class_exists('Auth') && Auth::id()) {
            $id = Auth::id();
            $who = (string) Auth::email();
        }
        self::record($action, $id, $who !== '' ? $who : 'system', $target, $detail);
    }

    public static function record($action, $actorId, $actorEmail, $target = null, $detail = null) {
        try {
            $db = DB::getInstance()->getConnection();
            $stmt = $db->prepare(
                "INSERT INTO audit_log (actor_id, actor_email, action, target, detail, ip_address)
                 VALUES (:actor_id, :actor_email, :action, :target, :detail, :ip)"
            );
            $stmt->execute([
                'actor_id'    => $actorId ? (int) $actorId : null,
                'actor_email' => (string) $actorEmail,
                'action'      => (string) $action,
                'target'      => $target !== null ? (string) $target : null,
                'detail'      => $detail !== null ? (string) $detail : null,
                'ip'          => $_SERVER['REMOTE_ADDR'] ?? null,
            ]);
        } catch (Throwable $e) {
            app_log("Audit log write failed for action '$action': " . $e->getMessage());
        }
    }

    /** Most recent entries first, for the audit view. */
    public static function recent($limit = 100) {
        try {
            $db = DB::getInstance()->getConnection();
            $limit = max(1, min(500, (int) $limit));
            return $db->query(
                "SELECT actor_email, action, target, detail, ip_address, created_at
                 FROM audit_log
                 ORDER BY created_at DESC, id DESC
                 LIMIT $limit"
            )->fetchAll();
        } catch (Throwable $e) {
            app_log("Audit log read failed: " . $e->getMessage());
            return [];
        }
    }
}
