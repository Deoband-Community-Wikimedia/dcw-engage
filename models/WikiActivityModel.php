<?php
/**
 * Wikimedia activity (global edits, last 30 days) for members with a VERIFIED username.
 * Pages only read the database; cron/fetch_wiki_activity.php is the only thing that calls Wikimedia.
 */
class WikiActivityModel
{
    private const META = 'https://meta.wikimedia.org/w/api.php';
    private const UA   = 'DCWEngage/1.0 (https://engage.dcwwiki.org/)';

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? DB::getInstance()->getConnection();
    }

    /** First day (UTC) of the 30-day window, today included. */
    public static function since(): string
    {
        return gmdate('Y-m-d', time() - 29 * 86400);
    }

    // ---- Reading -------------------------------------------------------------------------------

    /** One member's figures, or null if not fetched yet. */
    public function forMember(string $memberId): ?array
    {
        $st = $this->db->prepare('SELECT * FROM wiki_activity_members WHERE member_id = ?');
        $st->execute([$memberId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;

        $st = $this->db->prepare(
            'SELECT wiki, SUM(edits) AS edits FROM wiki_activity_daily
              WHERE member_id = ? AND day >= ? GROUP BY wiki ORDER BY edits DESC'
        );
        $st->execute([$memberId, self::since()]);
        $row['wikis']  = $st->fetchAll(PDO::FETCH_KEY_PAIR);
        $row['recent'] = (int) array_sum($row['wikis']);
        return $row;
    }

    /** All fetched members, for organisers. */
    public function overview(): array
    {
        $st = $this->db->prepare(
            'SELECT a.member_id, a.username, a.global_edits, a.complete, a.fetched_at,
                    (SELECT MAX(m.full_name) FROM members m WHERE m.member_id = a.member_id) AS full_name,
                    (SELECT COALESCE(SUM(d.edits), 0) FROM wiki_activity_daily d
                      WHERE d.member_id = a.member_id AND d.day >= ?) AS recent
               FROM wiki_activity_members a
              ORDER BY recent DESC, a.global_edits DESC'
        );
        $st->execute([self::since()]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    // ---- Fetching (cron only) ------------------------------------------------------------------

    /** Active members with a verified username: [member_id => username]. */
    public function targets(): array
    {
        return $this->db->query(
            "SELECT p.member_id, p.wikimedia_username FROM member_profile p
              WHERE p.wikimedia_username IS NOT NULL AND p.username_verified_at IS NOT NULL
                AND EXISTS (SELECT 1 FROM members m WHERE m.member_id = p.member_id
                             AND m.status = 'active' AND m.expires_at > UTC_TIMESTAMP())"
        )->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** Delete stats of anyone no longer eligible (lapsed, unverified, username removed). */
    public function purgeExcept(array $memberIds): void
    {
        $stored = $this->db->query('SELECT member_id FROM wiki_activity_members')->fetchAll(PDO::FETCH_COLUMN);
        foreach (array_diff($stored, array_map('strval', $memberIds)) as $id) $this->forget($id);
        $this->db->prepare('DELETE FROM wiki_activity_daily WHERE day < ?')->execute([self::since()]);
    }

    private function forget(string $memberId): void
    {
        foreach (['wiki_activity_members', 'wiki_activity_wikis', 'wiki_activity_daily'] as $table) {
            $this->db->prepare("DELETE FROM $table WHERE member_id = ?")->execute([$memberId]);
        }
    }

    public function refresh(string $memberId, string $username): void
    {
        $data = $this->api(self::META, [
            'action' => 'query', 'meta' => 'globaluserinfo',
            'guiuser' => $username, 'guiprop' => 'merged|editcount',
        ]);
        $info = $data['query']['globaluserinfo'] ?? null;
        if (!$info || isset($info['missing'])) throw new RuntimeException('Global account not found');

        // A changed username means the stored figures belong to another account.
        $st = $this->db->prepare('SELECT username FROM wiki_activity_members WHERE member_id = ?');
        $st->execute([$memberId]);
        $old = $st->fetchColumn();
        if ($old !== false && $old !== $username) $this->forget($memberId);

        $st = $this->db->prepare('SELECT wiki, editcount FROM wiki_activity_wikis WHERE member_id = ?');
        $st->execute([$memberId]);
        $known = $st->fetchAll(PDO::FETCH_KEY_PAIR);

        $complete = true;
        foreach ($info['merged'] ?? [] as $w) {
            $wiki  = (string) $w['wiki'];
            $count = (int) ($w['editcount'] ?? 0);
            if ($count === 0 || (isset($known[$wiki]) && (int) $known[$wiki] === $count)) continue;
            try {
                $this->storeWiki($memberId, $wiki, $count, $this->recentDays($w['url'], $username));
            } catch (Throwable $e) {
                app_log('Wiki activity: ' . $wiki . ' failed for ' . $memberId . ': ' . $e->getMessage());
                $complete = false;   // editcount not saved, so the next run retries
            }
        }

        $this->db->prepare(
            'INSERT INTO wiki_activity_members (member_id, username, global_edits, complete, fetched_at)
             VALUES (?, ?, ?, ?, UTC_TIMESTAMP())
             ON DUPLICATE KEY UPDATE username = VALUES(username), global_edits = VALUES(global_edits),
                    complete = VALUES(complete), fetched_at = VALUES(fetched_at)'
        )->execute([$memberId, $username, (int) ($info['editcount'] ?? 0), (int) $complete]);
    }

    /** Edits per UTC day on one wiki inside the window. */
    private function recentDays(string $siteUrl, string $username): array
    {
        $params = [
            'action' => 'query', 'list' => 'usercontribs', 'ucuser' => $username,
            'ucprop' => 'timestamp', 'uclimit' => 'max', 'ucend' => self::since() . 'T00:00:00Z',
        ];
        $days = [];
        $next = [];
        do {
            $data = $this->api(rtrim($siteUrl, '/') . '/w/api.php', $params + $next);
            foreach ($data['query']['usercontribs'] ?? [] as $c) {
                $day = substr($c['timestamp'], 0, 10);
                $days[$day] = ($days[$day] ?? 0) + 1;
            }
            $next = $data['continue'] ?? [];
        } while ($next);
        return $days;
    }

    private function storeWiki(string $memberId, string $wiki, int $count, array $days): void
    {
        $this->db->beginTransaction();
        try {
            $this->db->prepare('DELETE FROM wiki_activity_daily WHERE member_id = ? AND wiki = ?')
                     ->execute([$memberId, $wiki]);
            $ins = $this->db->prepare('INSERT INTO wiki_activity_daily (member_id, wiki, day, edits) VALUES (?, ?, ?, ?)');
            foreach ($days as $day => $n) $ins->execute([$memberId, $wiki, $day, $n]);
            $this->db->prepare(
                'INSERT INTO wiki_activity_wikis (member_id, wiki, editcount) VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE editcount = VALUES(editcount)'
            )->execute([$memberId, $wiki, $count]);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** One polite, serial API GET. Retries when Wikimedia asks us to slow down. */
    private function api(string $url, array $params): array
    {
        $query = http_build_query($params + ['format' => 'json', 'formatversion' => 2, 'maxlag' => 5]);
        for ($try = 1; $try <= 3; $try++) {
            $wait = 5;
            $ch = curl_init($url . '?' . $query);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
                CURLOPT_USERAGENT => self::UA, CURLOPT_ENCODING => '',
                CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$wait) {
                    if (stripos($line, 'Retry-After:') === 0) $wait = max(1, min(60, (int) substr($line, 12)));
                    return strlen($line);
                },
            ]);
            $body = curl_exec($ch);
            $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            $data = is_string($body) ? json_decode($body, true) : null;
            $code = $data['error']['code'] ?? '';
            if ($http === 200 && is_array($data) && $code === '') return $data;
            if ($http !== 429 && $http !== 503 && !in_array($code, ['maxlag', 'ratelimited'], true)) break;
            sleep($wait);
        }
        throw new RuntimeException('API request failed (HTTP ' . $http . ($code !== '' ? ", $code" : '') . ')');
    }
}
