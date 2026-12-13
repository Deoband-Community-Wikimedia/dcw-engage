<?php
require_once __DIR__ . '/WikiActivityModel.php';
require_once __DIR__ . '/../includes/audit.php';

class ContestModel
{
    /** A page counts when it meets the contest's size rule. */
    private const ELIGIBLE = '((p.is_new = 1 AND p.bytes >= c.min_new_bytes) OR (p.is_new = 0 AND p.bytes >= c.min_expand_bytes))';
    private PDO $db;

    public function __construct(?PDO $db = null) { $this->db = $db ?? DB::getInstance()->getConnection(); }

    private function q(string $sql, array $args = []): PDOStatement
    {
        $st = $this->db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public function all(bool $drafts = false): array
    {
        return $this->q('SELECT * FROM contests' . ($drafts ? '' : " WHERE status <> 'draft'") . ' ORDER BY starts_at DESC')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function find(string $slug): ?array
    {
        return $this->q('SELECT * FROM contests WHERE slug = ?', [$slug])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function create(array $in, string $by): void
    {
        $slug = trim((string) ($in['slug'] ?? ''));
        $name = trim((string) ($in['name'] ?? ''));
        if (!preg_match('/^[a-z0-9-]{3,60}$/', $slug) || $name === '') throw new InvalidArgumentException('Enter a name and a slug (a-z, 0-9, hyphens).');
        if ($this->find($slug)) throw new InvalidArgumentException('That slug is already used.');

        // Only Wikimedia hosts: the server sends requests to these.
        $wikis = preg_split('/[\s,]+/', strtolower(trim((string) ($in['wikis'] ?? ''))), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($wikis as $w) {
            if (!preg_match('/^[a-z0-9-]+\.(wikipedia|wikiquote|wiktionary|wikisource|wikibooks|wikivoyage)\.org$/', $w)) {
                throw new InvalidArgumentException('Not a supported wiki: ' . $w);
            }
        }
        $start = strtotime(($in['starts_at'] ?? '') . ' UTC');
        $end   = strtotime(($in['ends_at'] ?? '') . ' UTC');
        if (!$wikis || !$start || !$end || $end <= $start) throw new InvalidArgumentException('Check the wikis and dates.');

        $num = fn($k) => max(0, min(60000, (int) ($in[$k] ?? 0)));
        $this->q('INSERT INTO contests (slug, name, rules, wikis, starts_at, ends_at, min_new_bytes, min_expand_bytes, points_new, points_expand, created_by)
                  VALUES (?,?,?,?,?,?,?,?,?,?,?)', [$slug, $name, trim((string) ($in['rules'] ?? '')), implode(' ', $wikis),
                  gmdate('Y-m-d H:i:s', $start), gmdate('Y-m-d H:i:s', $end),
                  $num('min_new_bytes'), $num('min_expand_bytes'), $num('points_new'), $num('points_expand'), $by]);
        AuditLog::activity('contest.created', $slug, $name, $by);
    }

    public function setStatus(int $id, string $status, string $by): void
    {
        if (!in_array($status, ['draft', 'open', 'closed'], true)) return;
        $this->q('UPDATE contests SET status = ? WHERE id = ?', [$status, $id]);
        AuditLog::activity('contest.status', (string) $id, $status, $by);
    }

    public function participant(int $id, string $memberId): ?array
    {
        return $this->q('SELECT * FROM contest_participants WHERE contest_id = ? AND member_id = ?', [$id, $memberId])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function join(array $contest, string $memberId, string $username): void
    {
        if ($contest['status'] !== 'open' || strtotime($contest['ends_at'] . ' UTC') < time()) throw new InvalidArgumentException('This contest is not open.');
        $this->q('INSERT IGNORE INTO contest_participants (contest_id, member_id, username) VALUES (?,?,?)', [$contest['id'], $memberId, $username]);
    }

    public function participantsOf(int $id): array
    {
        return $this->q('SELECT * FROM contest_participants WHERE contest_id = ?', [$id])->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Fetch one participant's edits. Nothing is stored unless every wiki answered. */
    public function refresh(array $c, array $p): void
    {
        $api = new WikiActivityModel($this->db);
        $iso = fn($t) => str_replace(' ', 'T', $t) . 'Z';
        $pages = [];
        foreach (explode(' ', $c['wikis']) as $wiki) {
            $params = ['action' => 'query', 'list' => 'usercontribs', 'ucuser' => $p['username'], 'ucnamespace' => 0,
                'ucprop' => 'ids|title|sizediff|flags|tags', 'uclimit' => 'max', 'ucdir' => 'newer',
                'ucstart' => $iso($c['starts_at']), 'ucend' => $iso($c['ends_at'])];
            $next = [];
            do {
                $data = $api->api('https://' . $wiki . '/w/api.php', $params + $next);
                foreach ($data['query']['usercontribs'] ?? [] as $e) {
                    if (in_array('mw-reverted', $e['tags'] ?? [], true)) continue;
                    $k = $wiki . '|' . $e['pageid'];
                    $pages[$k] ??= ['wiki' => $wiki, 'id' => $e['pageid'], 'title' => $e['title'], 'new' => 0, 'bytes' => 0];
                    $pages[$k]['bytes'] += (int) ($e['sizediff'] ?? 0);
                    if (!empty($e['new'])) $pages[$k]['new'] = 1;
                }
                $next = $data['continue'] ?? [];
            } while ($next);
        }

        $key = [$c['id'], $p['member_id']];
        $this->db->beginTransaction();
        try {
            foreach ($this->q('SELECT id, wiki, page_id FROM contest_pages WHERE contest_id = ? AND member_id = ?', $key)->fetchAll(PDO::FETCH_ASSOC) as $old) {
                if (!isset($pages[$old['wiki'] . '|' . $old['page_id']])) $this->q('DELETE FROM contest_pages WHERE id = ?', [$old['id']]);
            }
            foreach ($pages as $pg) {
                // A page that changed after review goes back to pending. Order matters: bytes is updated last.
                $this->q("INSERT INTO contest_pages (contest_id, member_id, wiki, page_id, title, is_new, bytes) VALUES (?,?,?,?,?,?,?)
                          ON DUPLICATE KEY UPDATE decision = IF(bytes = VALUES(bytes), decision, 'pending'),
                          title = VALUES(title), is_new = VALUES(is_new), bytes = VALUES(bytes)",
                    [...$key, $pg['wiki'], $pg['id'], $pg['title'], $pg['new'], $pg['bytes']]);
            }
            $this->q('UPDATE contest_participants SET fetched_at = UTC_TIMESTAMP() WHERE contest_id = ? AND member_id = ?', $key);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Eligible pages, for one member or everyone (jury). */
    public function pages(int $contestId, ?string $memberId = null): array
    {
        $sql = 'SELECT p.*, cp.username FROM contest_pages p JOIN contests c ON c.id = p.contest_id
                  JOIN contest_participants cp ON cp.contest_id = p.contest_id AND cp.member_id = p.member_id
                 WHERE p.contest_id = ? AND ' . self::ELIGIBLE;
        $args = [$contestId];
        if ($memberId !== null) { $sql .= ' AND p.member_id = ?'; $args[] = $memberId; }
        return $this->q($sql . " ORDER BY p.decision = 'pending' DESC, cp.username, p.title", $args)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function leaderboard(int $contestId): array
    {
        return $this->q("SELECT cp.username, COUNT(*) AS pages, SUM(IF(p.is_new = 1, c.points_new, c.points_expand)) AS points
              FROM contest_pages p JOIN contests c ON c.id = p.contest_id
              JOIN contest_participants cp ON cp.contest_id = p.contest_id AND cp.member_id = p.member_id
             WHERE p.contest_id = ? AND p.decision = 'accepted' AND " . self::ELIGIBLE . '
             GROUP BY cp.member_id, cp.username ORDER BY points DESC, pages DESC', [$contestId])->fetchAll(PDO::FETCH_ASSOC);
    }

    public function review(int $pageId, string $decision, string $comment, string $by): void
    {
        if (!in_array($decision, ['accepted', 'rejected'], true)) return;
        $own = $this->q('SELECT 1 FROM contest_pages p JOIN members m ON m.member_id = p.member_id
                          WHERE p.id = ? AND LOWER(m.email) = LOWER(?)', [$pageId, $by])->fetchColumn();
        if ($own) throw new InvalidArgumentException('You cannot review your own entry.');
        $this->q('UPDATE contest_pages SET decision = ?, comment = ?, reviewed_by = ? WHERE id = ?',
            [$decision, mb_substr(trim($comment), 0, 500) ?: null, $by, $pageId]);
        AuditLog::activity('contest.review', (string) $pageId, $decision, $by);
    }
}
