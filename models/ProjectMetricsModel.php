<?php
/**
 * A project's Wikimedia metrics: the content pages each listed username or member created or edited between the
 * project's dates (read from the wikis only when an owner or organiser asks), plus the entries to DCW contests.
 */
require_once __DIR__ . '/WikiActivityModel.php';
require_once __DIR__ . '/ProjectClosureModel.php';

class ProjectMetricsModel
{
    /** The only wikis read for a person's edits, by host. translatewiki.net is never read: it is counted by hand. */
    public const HOSTS = [
        'en.wikipedia.org' => 'wikipedia', 'ar.wikipedia.org' => 'wikipedia', 'hi.wikipedia.org' => 'wikipedia', 'ks.wikipedia.org' => 'wikipedia', 'ur.wikipedia.org' => 'wikipedia',
        'commons.wikimedia.org' => 'commons', 'www.wikidata.org' => 'wikidata', 'en.wikiquote.org' => 'wikiquote', 'ur.wikiquote.org' => 'wikiquote',
    ];
    public const WIKIS = [
        'wikipedia' => 'Wikipedia', 'commons' => 'Wikimedia Commons', 'wikidata' => 'Wikidata', 'wikiquote' => 'Wikiquote', 'translatewiki' => 'Translatewiki',
    ];
    public const PEOPLE = ['participants' => 'Participants', 'editors' => 'Editors', 'organisers' => 'Organisers'];
    /** is_organiser holds the role: 0 a typed participant, 1 an organiser, 2 a member added from Engage. */
    private const MEMBER = 2;
    /** Added to a role for a name whose edits are not to be read, because they are mostly unrelated work. */
    public const LEFT_OUT = 4;
    /** Role 3 held translatewiki.net names, no longer used; such rows are ignored and cleared. */
    private const RETIRED = 3;

    private PDO $db;
    /** @var callable(string, array): array */
    private $api;
    /** @var ?callable(): PDO */
    private $reconnect;

    public function __construct(?PDO $db = null, ?callable $api = null, ?callable $reconnect = null)
    {
        $this->reconnect = $reconnect ?? ($db ? null : [DB::class, 'reconnect']);
        $this->db = $db ?? DB::getInstance()->getConnection();
        if (!$api) {
            $wiki = new WikiActivityModel($this->db);
            $wiki->interactive = true;
            $api = [$wiki, 'api'];
        }
        $this->api = $api;
    }

    private function q(string $sql, array $args = []): PDOStatement
    {
        $st = $this->db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    /** Reading the wikis can outlast MySQL's idle limit, which closes the connection. */
    private function alive(): void
    {
        if (!$this->reconnect) return;
        try {
            $this->db->query('SELECT 1')->fetchAll();
        } catch (PDOException $e) {
            $this->db = ($this->reconnect)();
        }
    }

    public function people(int $project): array
    {
        return $this->q('SELECT * FROM project_metric_people WHERE project_id = ? AND is_organiser <> ? ORDER BY username', [$project, self::RETIRED])->fetchAll(PDO::FETCH_ASSOC);
    }

    public function targets(int $project): array
    {
        return array_map('intval', $this->q("SELECT metric, target FROM project_metric_targets WHERE project_id = ? AND metric NOT LIKE 'period%'", [$project])->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** [from, to] dates to count: the project's own, unless others were chosen for it. */
    public function period(array $project): array
    {
        $set = $this->q("SELECT metric, target FROM project_metric_targets WHERE project_id = ? AND metric LIKE 'period%'", [$project['id']])->fetchAll(PDO::FETCH_KEY_PAIR);
        $date = fn($n) => preg_replace('/^(\d{4})(\d\d)(\d\d)$/', '$1-$2-$3', (string) $n);   // stored as 20270131
        return [isset($set['period_from']) ? $date($set['period_from']) : $project['starts_on'],
                isset($set['period_to']) ? $date($set['period_to']) : $project['ends_on']];
    }

    public function setPeriod(array $project, string $from, string $to): void
    {
        ProjectClosureModel::guard($this->db, (int) $project['id'], 'procedural');
        foreach ([$from, $to] as $d) {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
            if (!$parsed || $parsed->format('Y-m-d') !== $d) throw new InvalidArgumentException('Choose both dates.');
        }
        if ($from > $to) throw new InvalidArgumentException('The first date is after the last.');
        if ($from > gmdate('Y-m-d')) throw new InvalidArgumentException('Nothing can be counted from a future date. Choose an earlier first date.');
        $this->q("DELETE FROM project_metric_targets WHERE project_id = ? AND metric LIKE 'period%'", [$project['id']]);
        foreach (['period_from' => [$from, $project['starts_on']], 'period_to' => [$to, $project['ends_on']]] as $key => [$chosen, $own]) {
            if ($chosen !== $own) $this->q('INSERT INTO project_metric_targets (project_id, metric, target) VALUES (?, ?, ?)', [$project['id'], $key, (int) str_replace('-', '', $chosen)]);
        }
    }

    /** Members who had joined by $to: their verified usernames, '' for a member without one. */
    private function members(string $to): array
    {
        $rows = $this->q('SELECT MAX(CASE WHEN p.username_verified_at IS NOT NULL THEN p.wikimedia_username END)
            FROM members m LEFT JOIN member_profile p ON p.member_id = m.member_id GROUP BY m.member_id HAVING DATE(MIN(m.joined_at)) <= ?', [$to])->fetchAll(PDO::FETCH_COLUMN);
        return array_map(fn($u) => $u ? self::names($u)[0] ?? '' : '', $rows);
    }

    /** How many members have no verified username, so their edits cannot be checked. */
    public function unchecked(array $project): int
    {
        return count(array_filter($this->members($this->period($project)[1]), fn($u) => $u === ''));
    }

    /** One username a line, as typed on a wiki; "User:" and underscores are tidied. */
    private static function names(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/u', $text) as $line) {
            $name = trim(preg_replace(['/^\s*User:/iu', '/[_\s]+/u'], ['', ' '], $line));
            if ($name === '') continue;
            if (mb_strlen($name) > 255 || preg_match('/[#<>\[\]{}|\/@]/u', $name)) throw new InvalidArgumentException('Not a username: ' . mb_substr($name, 0, 60));
            $name = mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);
            $out[$name] = $name;
        }
        return array_values($out);
    }

    /** Replaces the lists and targets. Figures already fetched for a name that stays are kept. */
    public function save(int $project, string $participants, string $organisers, array $targets, string $leaveOut = ''): void
    {
        ProjectClosureModel::guard($this->db, $project, 'procedural');
        $organisers = self::names($organisers);
        $leaveOut = self::names($leaveOut);
        $listed = array_values(array_unique(array_merge($organisers, self::names($participants))));
        $all = array_values(array_unique(array_merge($listed, $leaveOut)));
        $known = array_keys(self::PEOPLE + self::WIKIS + ['extra_participants' => '', 'manual_translatewiki' => '']);
        $this->db->beginTransaction();
        try {
            $this->q('DELETE FROM project_metric_people WHERE project_id = ? AND is_organiser = ?', [$project, self::RETIRED]);
            foreach ($this->people($project) as $p) {
                if ((int) $p['is_organiser'] === self::MEMBER) continue;   // a left-out one goes, and the next fetch reads it again
                if (!in_array($p['username'], $all, true)) $this->q('DELETE FROM project_metric_people WHERE project_id = ? AND username = ?', [$project, $p['username']]);
            }
            foreach ($all as $name) {
                $this->q('INSERT INTO project_metric_people (project_id, username, is_organiser) VALUES (?, ?, ?)
                          ON DUPLICATE KEY UPDATE is_organiser = VALUES(is_organiser)', [$project, $name, (in_array($name, $listed, true) ? (int) in_array($name, $organisers, true) : self::MEMBER)
                    + (in_array($name, $leaveOut, true) ? self::LEFT_OUT : 0)]);
            }
            $this->q("DELETE FROM project_metric_targets WHERE project_id = ? AND metric NOT LIKE 'period%'", [$project]);
            foreach ($targets as $metric => $value) {
                $value = trim((string) $value);
                if ($value === '' || !in_array($metric, $known, true)) continue;
                if (!ctype_digit($value) || strlen($value) > 8) throw new InvalidArgumentException('Targets must be whole numbers.');
                $this->q('INSERT INTO project_metric_targets (project_id, metric, target) VALUES (?, ?, ?)', [$project, $metric, (int) $value]);
            }
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** Adds Engage members with a verified username, then marks everyone to be fetched again. */
    public function start(array $project): void
    {
        ProjectClosureModel::guard($this->db, (int) $project['id'], 'procedural');
        $usernames = array_filter($this->members($this->period($project)[1]));
        $this->q('DELETE FROM project_metric_people WHERE project_id = ? AND is_organiser IN (?, ?)', [$project['id'], self::MEMBER, self::RETIRED]);
        foreach ($usernames as $name) {
            // A name already typed in keeps its own role.
            $this->q('INSERT IGNORE INTO project_metric_people (project_id, username, is_organiser) VALUES (?, ?, ?)', [$project['id'], $name, self::MEMBER]);
        }
        $project = (int) $project['id'];
        $this->q("UPDATE project_metric_people SET fetched_at = NULL, error = '' WHERE project_id = ?", [$project]);
    }

    public function pending(int $project): int
    {
        return (int) $this->q('SELECT COUNT(*) FROM project_metric_people WHERE project_id = ? AND is_organiser <> ? AND is_organiser < ? AND fetched_at IS NULL',
            [$project, self::RETIRED, self::LEFT_OUT])->fetchColumn();
    }

    /**
     * Fetches waiting people until about $seconds have passed (at least one), so a long list never outlives the request.
     * $project is a finance_projects row. Returns how many are still waiting.
     */
    public function step(array $project, int $seconds = 20): int
    {
        ProjectClosureModel::guard($this->db, (int) $project['id'], 'procedural');
        [$first, $last] = $this->period($project);
        $from = $first . 'T00:00:00Z';
        $to = min($last . 'T23:59:59Z', gmdate('Y-m-d\TH:i:s\Z'));
        if ($from > $to) throw new InvalidArgumentException('Nothing can be counted from a future date. Choose an earlier first date.');
        $stop = time() + $seconds;
        foreach ($this->people((int) $project['id']) as $p) {
            if ($p['fetched_at'] !== null || (int) $p['is_organiser'] >= self::LEFT_OUT) continue;
            // Marked before reading, so an account that kills the request is reported and not tried for ever.
            $this->q("UPDATE project_metric_people SET fetched_at = UTC_TIMESTAMP(), error = 'The fetch stopped while reading this account' WHERE project_id = ? AND username = ?",
                [$project['id'], $p['username']]);
            [$pages, $error] = $this->fetch($p['username'], $from, $to);
            $this->alive();
            $this->q('UPDATE project_metric_people SET fetched_at = UTC_TIMESTAMP(), error = ?, pages = ? WHERE project_id = ? AND username = ?',
                [mb_substr($error, 0, 500), json_encode($pages, JSON_UNESCAPED_UNICODE), $project['id'], $p['username']]);
            if (time() >= $stop) break;
        }
        return $this->pending((int) $project['id']);
    }

    /** [ [family, "host|title", created], what went wrong ]. Only content pages count. */
    private function fetch(string $username, string $from, string $to): array
    {
        try {
            $data = ($this->api)('https://meta.wikimedia.org/w/api.php', ['action' => 'query', 'meta' => 'globaluserinfo', 'guiuser' => $username, 'guiprop' => 'merged']);
        } catch (Throwable $e) {
            app_log('Project metrics: ' . $e->getMessage());
            return [[], 'Wikimedia could not be reached'];
        }
        $info = $data['query']['globaluserinfo'] ?? null;
        if (!$info || isset($info['missing'])) return [[], 'No Wikimedia account has this name'];

        $sites = [];
        foreach ($info['merged'] ?? [] as $w) {
            if (($w['editcount'] ?? 0) > 0 && isset(self::HOSTS[(string) parse_url($w['url'], PHP_URL_HOST)])) $sites[] = $w['url'];
        }
        return $this->read($username, $sites, $from, $to);
    }

    private function read(string $username, array $sites, string $from, string $to): array
    {
        $pages = [];
        $failed = [];
        $content = ['commons' => [6], 'wikidata' => [0, 146]];
        foreach ($sites as $site) {
            $host = (string) parse_url($site, PHP_URL_HOST);
            $family = self::HOSTS[$host];
            $params = [
                'action' => 'query', 'list' => 'usercontribs', 'ucuser' => $username, 'ucprop' => 'title|flags',
                'uclimit' => 'max', 'ucdir' => 'newer', 'ucstart' => $from, 'ucend' => $to,
            ];
            try {
                $next = [];
                do {
                    $data = ($this->api)(rtrim($site, '/') . '/w/api.php', $params + $next);
                    foreach ($data['query']['usercontribs'] ?? [] as $c) {
                        if (!in_array((int) ($c['ns'] ?? 0), $content[$family] ?? [0], true)) continue;   // talk, user and other pages
                        $key = $host . '|' . $c['title'];
                        $pages[$key] = [$family, $key, !empty($c['new']) || !empty($pages[$key][2])];
                    }
                    $next = $data['continue'] ?? [];
                } while ($next);
            } catch (Throwable $e) {
                app_log('Project metrics: ' . $e->getMessage());
                // The reason in brackets, for example "HTTP 429".
                $failed[] = $host . (preg_match('/failed \((.*)\)$/s', $e->getMessage(), $why) ? ' (' . $why[1] . ')' : '');
            }
        }
        return [array_values($pages), $failed ? 'Could not read ' . implode(', ', $failed) : ''];
    }

    /**
     * Entries to DCW contests in the dates, from members and non-members alike: [username, family, "host|title", created].
     * Rejected, removed, unresolved flagged and disallowed entries are left out. An article contest counts when its
     * run overlaps the dates, a photo by when it was uploaded.
     */
    private function contestEntries(string $from, string $to): array
    {
        $out = [];
        $articles = $this->q("SELECT cp.username, p.wiki, p.title, p.is_new FROM contest_pages p
            JOIN contests c ON c.id = p.contest_id
            JOIN contest_participants cp ON cp.contest_id = p.contest_id AND cp.member_id = p.member_id
            WHERE p.decision <> 'rejected' AND DATE(c.starts_at) <= ? AND DATE(c.ends_at) >= ?
              AND NOT EXISTS (SELECT 1 FROM contest_blocks b WHERE b.lifted_at IS NULL AND (b.member_id = p.member_id OR b.username = cp.username)
                  AND (b.contest_id = c.id OR (b.contest_id IS NULL AND c.ends_at > b.created_at)))", [$to, $from])->fetchAll(PDO::FETCH_ASSOC);
        foreach ($articles as $r) {
            // A contest may run on a language we do not otherwise read; it still counts for its project family.
            $family = self::HOSTS[$r['wiki']] ?? (preg_match('/\.(wikipedia|wikiquote)\.org$/', $r['wiki'], $mm) ? $mm[1] : null);
            if ($family !== null) $out[] = [$r['username'], $family, $r['wiki'] . '|' . $r['title'], (bool) $r['is_new']];
        }
        $photos = $this->q("SELECT uploader, title FROM contest_photos WHERE (decision = 'kept' OR (decision = 'auto' AND flag IS NULL))
            AND DATE(uploaded_at) BETWEEN ? AND ?", [$from, $to])->fetchAll(PDO::FETCH_ASSOC);
        foreach ($photos as $r) $out[] = [$r['uploader'], 'commons', 'commons.wikimedia.org|' . $r['title'], true];
        return $out;
    }

    /**
     * Editors: people who created or improved a content page, or entered a contest. Participants: editors, the names
     * listed or left out, and the number of attendees without a username. Commons counts files uploaded only. Each page counts once.
     * ['metrics' => [key => number], 'wikis' => [family => [created, improved]], 'pages' => [[family, "host|title", created]]]
     */
    public function report(array $project): array
    {
        $id = (int) $project['id'];
        $closed = ProjectClosureModel::current($this->db, $id, 'procedural');
        if ($closed) return json_decode((string) $closed['snapshot'], true);
        [$from, $to] = $this->period($project);
        $pages = $who = $edited = [];
        $organisers = 0;
        $add = function (string $family, string $key, bool $created) use (&$pages): void {
            if ($family === 'commons' && !$created) return;
            $pages[$key] = [$family, $key, $created || !empty($pages[$key][2])];
        };
        foreach ($this->people($id) as $p) {
            $name = mb_strtolower($p['username']);
            $role = (int) $p['is_organiser'] % self::LEFT_OUT;
            if ($role === 1) $organisers++;
            $leftOut = (int) $p['is_organiser'] >= self::LEFT_OUT;
            if ($leftOut || $role !== self::MEMBER) $who[$name] = true;   // left out of reading, still took part
            if ($leftOut) continue;
            foreach (json_decode((string) $p['pages'], true) ?: [] as [$family, $key, $created]) {
                // Anything stored from a page or wiki that is no longer counted is left out.
                if (!isset(self::HOSTS[explode('|', $key, 2)[0]])) continue;
                $edited[$name] = $who[$name] = true;
                $add($family, $key, (bool) $created);
            }
        }
        $contestants = [];
        foreach ($this->contestEntries($from, $to) as [$username, $family, $key, $created]) {
            $name = mb_strtolower(str_replace('_', ' ', $username));
            $edited[$name] = $who[$name] = $contestants[$name] = true;
            $add($family, $key, $created);
        }
        $wikis = array_fill_keys(array_keys(self::WIKIS), [0, 0]);
        foreach ($pages as [$family, , $created]) $wikis[$family][$created ? 0 : 1]++;
        $targets = $this->targets($id);
        $metrics = [
            'participants' => count($who) + ($targets['extra_participants'] ?? 0),
            'editors' => count($edited), 'organisers' => $organisers,
        ] + array_map('array_sum', $wikis);
        $metrics['translatewiki'] = $targets['manual_translatewiki'] ?? 0;
        return ['metrics' => $metrics, 'wikis' => $wikis, 'pages' => array_values($pages), 'contestants' => count($contestants)];
    }
}
