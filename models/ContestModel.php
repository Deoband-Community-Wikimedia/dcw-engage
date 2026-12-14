<?php
require_once __DIR__ . '/WikiActivityModel.php';
require_once __DIR__ . '/../includes/wiki_words.php';
require_once __DIR__ . '/../includes/audit.php';

class ContestModel
{
    /** A page counts when it meets the contest's size rule. */
    private const ELIGIBLE = '((p.is_new = 1 AND p.words >= c.min_new_words) OR (p.is_new = 0 AND p.words >= c.min_expand_words))';
    private PDO $db;

    /** The database holds UTC; people type and read IST. */
    public static function ist(string $utc, string $format = 'j M Y, g:i a'): string
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format($format);
    }

    /** A datetime-local value typed in IST, or null if it is not one. */
    private static function fromIst(string $typed): ?DateTimeImmutable
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $typed, new DateTimeZone('Asia/Kolkata'));
        return $d ? $d->setTimezone(new DateTimeZone('UTC')) : null;
    }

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
        $start = self::fromIst((string) ($in['starts_at'] ?? ''));
        $end   = self::fromIst((string) ($in['ends_at'] ?? ''))?->modify('+59 seconds');   // the whole last minute counts
        if (!$wikis || !$start || !$end || $end <= $start) throw new InvalidArgumentException('Check the wikis and dates.');

        $num = fn($k) => max(0, min(60000, (int) ($in[$k] ?? 0)));
        $this->q('INSERT INTO contests (slug, name, rules, wikis, starts_at, ends_at, min_new_words, min_expand_words, points_new, points_expand, created_by)
                  VALUES (?,?,?,?,?,?,?,?,?,?,?)', [$slug, $name, trim((string) ($in['rules'] ?? '')), implode(' ', $wikis),
                  $start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s'),
                  $num('min_new_words'), $num('min_expand_words'), $num('points_new'), $num('points_expand'), $by]);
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
        $api->interactive = PHP_SAPI !== 'cli';   // "Update my edits" has someone waiting
        $iso = fn($t) => str_replace(' ', 'T', $t) . 'Z';
        $pages = [];
        foreach (explode(' ', $c['wikis']) as $wiki) {
            $params = ['action' => 'query', 'list' => 'usercontribs', 'ucuser' => $p['username'], 'ucnamespace' => 0,
                'ucprop' => 'ids|title|tags', 'uclimit' => 'max', 'ucdir' => 'newer',
                'ucstart' => $iso($c['starts_at']), 'ucend' => $iso($c['ends_at'])];
            $next = []; $edits = [];
            do {
                $data = $api->api('https://' . $wiki . '/w/api.php', $params + $next);
                foreach ($data['query']['usercontribs'] ?? [] as $e) {
                    // Reverted edits don't count, and nor does restoring text by undo or rollback.
                    if (array_intersect(['mw-reverted', 'mw-rollback', 'mw-undo', 'mw-manual-revert'], $e['tags'] ?? [])) continue;
                    $edits[] = $e;
                }
                $next = $data['continue'] ?? [];
            } while ($next);

            $words = $this->wordsFor($api, $wiki, array_merge(array_column($edits, 'revid'), array_column($edits, 'parentid')));
            foreach ($edits as $e) {
                $new = empty($e['parentid']);
                // A hidden or deleted revision cannot be measured, so that edit is skipped.
                if (!isset($words[$e['revid']]) || (!$new && !isset($words[$e['parentid']]))) continue;
                $k = $wiki . '|' . $e['pageid'];
                $pages[$k] ??= ['wiki' => $wiki, 'id' => $e['pageid'], 'title' => $e['title'], 'new' => 0, 'words' => 0];
                $pages[$k]['words'] += $words[$e['revid']] - ($new ? 0 : $words[$e['parentid']]);
                if ($new) $pages[$k]['new'] = 1;
            }
        }

        $key = [$c['id'], $p['member_id']];
        $this->db->beginTransaction();
        try {
            foreach ($this->q('SELECT id, wiki, page_id FROM contest_pages WHERE contest_id = ? AND member_id = ?', $key)->fetchAll(PDO::FETCH_ASSOC) as $old) {
                if (!isset($pages[$old['wiki'] . '|' . $old['page_id']])) $this->q('DELETE FROM contest_pages WHERE id = ?', [$old['id']]);
            }
            foreach ($pages as $pg) {
                // A page that changed after review goes back to pending. Order matters: words is updated last.
                $this->q("INSERT INTO contest_pages (contest_id, member_id, wiki, page_id, title, is_new, words) VALUES (?,?,?,?,?,?,?)
                          ON DUPLICATE KEY UPDATE decision = IF(words = VALUES(words), decision, 'pending'),
                          title = VALUES(title), is_new = VALUES(is_new), words = VALUES(words)",
                    [...$key, $pg['wiki'], $pg['id'], $pg['title'], $pg['new'], $pg['words']]);
            }
            $this->q('UPDATE contest_participants SET fetched_at = UTC_TIMESTAMP() WHERE contest_id = ? AND member_id = ?', $key);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** [revision id => word count], from the cache or from the wiki. */
    private function wordsFor(WikiActivityModel $api, string $wiki, array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $out += $this->q("SELECT rev_id, words FROM contest_revision_words WHERE wiki = ? AND rev_id IN ($in)", [$wiki, ...$chunk])->fetchAll(PDO::FETCH_KEY_PAIR);
        }
        foreach (array_chunk(array_values(array_diff($ids, array_keys($out))), 50) as $chunk) {
            $params = ['action' => 'query', 'prop' => 'revisions', 'revids' => implode('|', $chunk), 'rvprop' => 'ids|content', 'rvslots' => 'main'];
            $next = [];
            do {
                $data = $api->api('https://' . $wiki . '/w/api.php', $params + $next);
                foreach ($data['query']['pages'] ?? [] as $page) {
                    foreach ($page['revisions'] ?? [] as $r) {
                        if (!isset($r['slots']['main']['content'])) continue;
                        $out[$r['revid']] = wiki_word_count($r['slots']['main']['content']);
                        $this->q('INSERT IGNORE INTO contest_revision_words (wiki, rev_id, words) VALUES (?,?,?)', [$wiki, $r['revid'], $out[$r['revid']]]);
                    }
                }
                $next = $data['continue'] ?? [];
            } while ($next);
        }
        return $out;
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
