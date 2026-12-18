<?php
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/MemberModel.php';   // CHAPTER_NAMES only

/**
 * Bulk email to members. A message is queued with its recipients; cron/send_member_bulk.php sends a few
 * at a time. Active members only, one email per address, struck-off members left out (and checked again
 * at send time). Text only: no attachment.
 */
class MemberBulkMailModel
{
    const MAX_ATTEMPTS = 3;
    private PDO $db;

    public function __construct() { $this->db = DB::getInstance()->getConnection(); }

    /** 'all' or a chapter key => label. */
    public static function audiences(): array
    {
        return ['all' => 'All active members'] + array_map(fn($n) => $n . ' members', MemberModel::CHAPTER_NAMES);
    }

    /** Who would receive it: [['member_id','name','email'], ...], one per address, struck-off excluded. */
    public function recipients(string $audience): array
    {
        if ($audience !== 'all' && !isset(MemberModel::CHAPTER_NAMES[$audience])) return [];
        $sql = "SELECT member_id, full_name, email FROM members WHERE status = 'active'"
             . ($audience === 'all' ? '' : ' AND chapter = :c')
             . " ORDER BY (chapter = 'generic') DESC, id ASC";
        $st = $this->db->prepare($sql);
        $st->execute($audience === 'all' ? [] : ['c' => $audience]);
        $struck = array_flip($this->db->query('SELECT DISTINCT member_id FROM member_strikes WHERE lifted_at IS NULL')
                                      ->fetchAll(PDO::FETCH_COLUMN));
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $email = strtolower(trim((string) $r['email']));
            if (isset($out[$email]) || isset($struck[$r['member_id']]) || !filter_var($email, FILTER_VALIDATE_EMAIL)) continue;
            $out[$email] = ['member_id' => $r['member_id'], 'name' => (string) $r['full_name'], 'email' => $email];
        }
        return array_values($out);
    }

    /** Queues the message for everyone in the audience. Returns [id, number of recipients]. */
    public function queue(string $subject, string $body, string $audience, string $by): array
    {
        $people = $this->recipients($audience);
        if (!$people) throw new InvalidArgumentException('That audience has no one to email.');
        $this->db->beginTransaction();
        try {
            $this->db->prepare('INSERT INTO member_bulk_emails (subject, body, audience, created_by, total) VALUES (?,?,?,?,?)')
                     ->execute([$subject, $body, $audience, $by, count($people)]);
            $id = (int) $this->db->lastInsertId();
            $ins = $this->db->prepare('INSERT INTO member_bulk_recipients (bulk_id, member_id, email, name) VALUES (?,?,?,?)');
            foreach ($people as $p) $ins->execute([$id, $p['member_id'], $p['email'], $p['name']]);
            $this->db->commit();
            return [$id, count($people)];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /** Recent messages with progress counts. */
    public function recent(int $limit = 20): array
    {
        return $this->db->query("SELECT b.*, 
                SUM(r.status = 'sent') AS sent, SUM(r.status = 'failed') AS failed,
                SUM(r.status = 'pending') AS pending, SUM(r.status = 'skipped') AS skipped
            FROM member_bulk_emails b LEFT JOIN member_bulk_recipients r ON r.bulk_id = b.id
            GROUP BY b.id ORDER BY b.id DESC LIMIT " . max(1, $limit))->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Stops a queued message. Already sent emails stay sent. */
    public function cancel(int $id): bool
    {
        $st = $this->db->prepare("UPDATE member_bulk_emails SET status = 'cancelled' WHERE id = ? AND status = 'queued'");
        $st->execute([$id]);
        return $st->rowCount() === 1;
    }

    /** The next recipients to send to, oldest message first. */
    public function nextBatch(int $n): array
    {
        $st = $this->db->prepare("SELECT r.id, r.member_id, r.email, r.name, b.id AS bulk_id, b.subject, b.body
            FROM member_bulk_recipients r JOIN member_bulk_emails b ON b.id = r.bulk_id
            WHERE b.status = 'queued' AND r.status = 'pending' ORDER BY b.id, r.id LIMIT " . max(1, $n));
        $st->execute();
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public function mark(int $recipientId, string $status): void
    {
        $this->db->prepare('UPDATE member_bulk_recipients SET status = ?, attempts = attempts + 1,
            sent_at = IF(? = \'sent\', NOW(), sent_at) WHERE id = ?')->execute([$status, $status, $recipientId]);
    }

    /** A failed send is tried again on the next run, up to MAX_ATTEMPTS times. */
    public function retryOrFail(int $recipientId): void
    {
        $this->db->prepare("UPDATE member_bulk_recipients SET attempts = attempts + 1,
            status = IF(attempts + 1 >= " . self::MAX_ATTEMPTS . ", 'failed', 'pending') WHERE id = ?")->execute([$recipientId]);
    }

    /** Messages with nothing left to send are closed. Returns the ids that just finished. */
    public function closeFinished(): array
    {
        $ids = $this->db->query("SELECT b.id FROM member_bulk_emails b WHERE b.status = 'queued'
            AND NOT EXISTS (SELECT 1 FROM member_bulk_recipients r WHERE r.bulk_id = b.id AND r.status = 'pending')")
            ->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) $this->db->prepare("UPDATE member_bulk_emails SET status = 'done' WHERE id = ?")->execute([$id]);
        return array_map('intval', $ids);
    }
}
