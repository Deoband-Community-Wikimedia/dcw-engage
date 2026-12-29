<?php
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/MemberModel.php';   // CHAPTER_NAMES only

/** Bulk email to members. */
class MemberBulkMailModel
{
    const MAX_ATTEMPTS = 3;
    /** Where queued PDFs are kept, relative to the app root. */
    const ATTACHMENT_DIR = 'uploads/bulk_email';
    private PDO $db;
    private string $root;

    /** $db and $root are only given by tests. */
    public function __construct(?PDO $db = null, ?string $root = null)
    {
        $this->db   = $db ?? DB::getInstance()->getConnection();
        $this->root = rtrim($root ?? dirname(__DIR__), '/');
    }

    /** 'all' or a chapter key => label. */
    public static function audiences(): array
    {
        return ['all' => 'All active members'] + array_map(fn($n) => $n . ' members', MemberModel::CHAPTER_NAMES);
    }

    /** Who would receive it: [['member_id','name','email'], ...], one per address, struck-off excluded. */
    public function recipients(string $audience, ?array $only = null): array
    {
        if ($audience !== 'all' && !isset(MemberModel::CHAPTER_NAMES[$audience])) return [];
        $sql = "SELECT member_id, full_name, email FROM members WHERE status = 'active'"
             . ($audience === 'all' ? '' : ' AND chapter = :c')
             . " ORDER BY (chapter = 'generic') DESC, id ASC";
        $st = $this->db->prepare($sql);
        $st->execute($audience === 'all' ? [] : ['c' => $audience]);
        $struck = array_flip($this->db->query('SELECT DISTINCT member_id FROM member_strikes WHERE lifted_at IS NULL')
                                      ->fetchAll(PDO::FETCH_COLUMN));
        $keep = $only === null ? null : array_flip(array_map('strval', $only));
        $optedOut = array_flip($this->optedOutIds());
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $email = strtolower(trim((string) $r['email']));
            if ($keep !== null && !isset($keep[(string) $r['member_id']])) continue;
            if (isset($out[$email]) || isset($struck[$r['member_id']]) || isset($optedOut[$r['member_id']])
                    || !filter_var($email, FILTER_VALIDATE_EMAIL)) continue;
            $out[$email] = ['member_id' => $r['member_id'], 'name' => (string) $r['full_name'], 'email' => $email];
        }
        return array_values($out);
    }

    /** Queues the message. */
    public function queue(string $subject, string $body, string $audience, string $by, ?array $attachment = null, ?array $only = null): array
    {
        $people = $this->recipients($audience, $only);
        if (!$people) throw new InvalidArgumentException('That audience has no one to email.');
        $stored = null;
        $this->db->beginTransaction();
        try {
            $this->db->prepare('INSERT INTO member_bulk_emails (subject, body, audience, created_by, total, doc_type, doc_other) VALUES (?,?,?,?,?,?,?)')
                     ->execute([$subject, $body, $audience, $by, count($people),
                                $attachment ? (string) ($attachment['doc_type'] ?? '') : '',
                                $attachment ? (string) ($attachment['doc_other'] ?? '') : '']);
            $id = (int) $this->db->lastInsertId();

            if ($attachment) {
                $stored = $this->store((string) $attachment['path'], $id);
                $this->db->prepare('UPDATE member_bulk_emails SET attachment_path = ?, attachment_size = ?, attachment_sha = ? WHERE id = ?')
                         ->execute([$stored, (int) ($attachment['size'] ?? 0), (string) ($attachment['sha'] ?? ''), $id]);
            }

            $ins = $this->db->prepare('INSERT INTO member_bulk_recipients (bulk_id, member_id, email, name) VALUES (?,?,?,?)');
            foreach ($people as $p) $ins->execute([$id, $p['member_id'], $p['email'], $p['name']]);
            $this->db->commit();
            return [$id, count($people)];
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            if ($stored !== null) @unlink($this->root . '/' . $stored);
            throw $e;
        }
    }

    /** Copies the checked PDF into ATTACHMENT_DIR under a name nobody can guess. Returns the path relative to the app root. */
    private function store(string $source, int $bulkId): string
    {
        $dir = $this->root . '/' . self::ATTACHMENT_DIR;
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create the bulk email folder.');
        }
        $rel = self::ATTACHMENT_DIR . '/bulk_' . $bulkId . '_' . bin2hex(random_bytes(8)) . '.pdf';
        $ok = is_uploaded_file($source) ? move_uploaded_file($source, $this->root . '/' . $rel) : @copy($source, $this->root . '/' . $rel);
        if (!$ok) throw new RuntimeException('Cannot save the PDF.');
        @chmod($this->root . '/' . $rel, 0640);
        return $rel;
    }

    /** The attachment for a queued row: array, null if none, false if missing. */
    public function attachmentFor(array $row)
    {
        $rel = (string) ($row['attachment_path'] ?? '');
        if ($rel === '') return null;
        // Only ever a file inside ATTACHMENT_DIR, whatever the column holds.
        if (strpos($rel, self::ATTACHMENT_DIR . '/') !== 0 || strpos($rel, '..') !== false) return false;
        $full = $this->root . '/' . $rel;
        if (!is_file($full)) return false;
        return ['path' => $full, 'doc_type' => (string) ($row['doc_type'] ?? ''), 'doc_other' => (string) ($row['doc_other'] ?? ''), 'type' => 'application/pdf'];
    }

    /** Deletes the PDF of every message that is no longer queued (done or cancelled). Returns how many files went. */
    public function purgeFinishedAttachments(): int
    {
        $rows = $this->db->query("SELECT id, attachment_path FROM member_bulk_emails
                                  WHERE attachment_path IS NOT NULL AND status <> 'queued'")->fetchAll(PDO::FETCH_ASSOC);
        $n = 0;
        foreach ($rows as $r) {
            $rel = (string) $r['attachment_path'];
            if (strpos($rel, self::ATTACHMENT_DIR . '/') === 0 && strpos($rel, '..') === false) {
                $full = $this->root . '/' . $rel;
                if (is_file($full) && @unlink($full)) $n++;
            }
            $this->db->prepare('UPDATE member_bulk_emails SET attachment_path = NULL WHERE id = ?')->execute([(int) $r['id']]);
        }
        return $n;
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
        $done = $st->rowCount() === 1;
        if ($done) $this->purgeFinishedAttachments();
        return $done;
    }

    /** The next recipients to send to, oldest message first. */
    public function nextBatch(int $n): array
    {
        $st = $this->db->prepare("SELECT r.id, r.member_id, r.email, r.name, b.id AS bulk_id, b.subject, b.body,
                   b.attachment_path, b.doc_type, b.doc_other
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

    // ---- unsubscribe ---------------------------------------------------------------------------------------

    /** Is the opt-out table there (has migrations/033_member_bulk_optout.sql been run)? */
    public function optoutReady(): bool {
        try {
            $this->db->query('SELECT 1 FROM member_bulk_optout LIMIT 1');
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Member IDs that unsubscribed. Empty (not an error) while the table does not exist yet: nobody can have used it. */
    public function optedOutIds(): array {
        try {
            return array_map('strval', $this->db->query('SELECT member_id FROM member_bulk_optout')->fetchAll(PDO::FETCH_COLUMN));
        } catch (Throwable $e) {
            return [];
        }
    }

    public function isOptedOut(string $memberId): bool {
        try {
            $st = $this->db->prepare('SELECT 1 FROM member_bulk_optout WHERE member_id = ?');
            $st->execute([$memberId]);
            return (bool) $st->fetchColumn();
        } catch (Throwable $e) {
            return false;
        }
    }

    /** Leaves the member out of bulk announcements. Doing it twice is fine. $source: 'link', 'one-click' or 'staff'. */
    public function optOut(string $memberId, string $source = 'link'): void {
        if ($this->isOptedOut($memberId)) return;
        try {
            $this->db->prepare('INSERT INTO member_bulk_optout (member_id, opted_out_at, source) VALUES (?, ?, ?)')
                     ->execute([$memberId, gmdate('Y-m-d H:i:s'), mb_substr($source, 0, 20)]);
        } catch (PDOException $e) {
            if ($e->getCode() !== '23000') throw $e;   // a second click at the same moment: already recorded
        }
    }

    /** Puts the member back on the list. Doing it twice is fine. */
    public function optIn(string $memberId): void {
        $this->db->prepare('DELETE FROM member_bulk_optout WHERE member_id = ?')->execute([$memberId]);
    }

    /** Stops a queued message whose PDF has gone missing, so nobody gets the text without the document it promises. */
    public function cancelMissingAttachment(int $id): void
    {
        $this->db->prepare("UPDATE member_bulk_emails SET status = 'cancelled' WHERE id = ? AND status = 'queued'")->execute([$id]);
    }
}
