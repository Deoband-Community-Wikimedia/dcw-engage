<?php
/**
 * A project's Wikimedia metrics, pulled only when an owner or organiser asks. Counts the content pages each listed
 * username created or edited between the project's dates, on every Wikimedia project and translatewiki.net.
 */
require_once __DIR__ . '/WikiActivityModel.php';

class ProjectMetricsModel
{
    /** Wiki families in the order the grant report lists them. */
    public const WIKIS = [
        'wikipedia' => 'Wikipedia', 'commons' => 'Wikimedia Commons', 'wikidata' => 'Wikidata', 'wiktionary' => 'Wiktionary',
        'wikisource' => 'Wikisource', 'incubator' => 'Wikimedia Incubator', 'translatewiki' => 'Translatewiki', 'mediawiki' => 'MediaWiki',
        'wikiquote' => 'Wikiquote', 'wikivoyage' => 'Wikivoyage', 'wikibooks' => 'Wikibooks', 'wikiversity' => 'Wikiversity',
        'wikinews' => 'Wikinews', 'wikispecies' => 'Wikispecies', 'wikifunctions' => 'Wikifunctions',
    ];
    public const PEOPLE = ['participants' => 'Participants', 'editors' => 'Editors', 'organisers' => 'Organisers'];
    /** is_organiser holds the role: 0 a typed participant, 1 an organiser, 2 a member added from Engage. */
    private const MEMBER = 2;
    private const TRANSLATEWIKI = 'https://translatewiki.net';

    private PDO $db;
    /** @var callable(string, array): array */
    private $api;

    public function __construct(?PDO $db = null, ?callable $api = null)
    {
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

    public function people(int $project): array
    {
        return $this->q('SELECT * FROM project_metric_people WHERE project_id = ? ORDER BY username', [$project])->fetchAll(PDO::FETCH_ASSOC);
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

    /** Everyone who had joined by $to: member id => [first joined date, verified username or '']. */
    private function members(string $to): array
    {
        $rows = $this->q('SELECT m.member_id, DATE(MIN(m.joined_at)) AS joined, MAX(CASE WHEN p.username_verified_at IS NOT NULL THEN p.wikimedia_username END) AS username
            FROM members m LEFT JOIN member_profile p ON p.member_id = m.member_id GROUP BY m.member_id HAVING joined <= ?', [$to])->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) $out[$r['member_id']] = [$r['joined'], $r['username'] ? self::names($r['username'])[0] ?? '' : ''];
        return $out;
    }

    /** How many members joined in the period, and how many members have no verified username to check. */
    public function memberCounts(array $project): array
    {
        [$from, $to] = $this->period($project);
        $all = $this->members($to);
        return ['joined' => count(array_filter($all, fn($m) => $m[0] >= $from)), 'unchecked' => count(array_filter($all, fn($m) => $m[1] === ''))];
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
    public function save(int $project, string $participants, string $organisers, array $targets): void
    {
        $organisers = self::names($organisers);
        $all = array_values(array_unique(array_merge($organisers, self::names($participants))));
        $known = array_keys(self::PEOPLE + self::WIKIS + ['extra_participants' => '']);
        $this->db->beginTransaction();
        try {
            foreach ($this->people($project) as $p) {
                if ((int) $p['is_organiser'] === self::MEMBER) continue;
                if (!in_array($p['username'], $all, true)) $this->q('DELETE FROM project_metric_people WHERE project_id = ? AND username = ?', [$project, $p['username']]);
            }
            foreach ($all as $name) {
                $this->q('INSERT INTO project_metric_people (project_id, username, is_organiser) VALUES (?, ?, ?)
                          ON DUPLICATE KEY UPDATE is_organiser = VALUES(is_organiser)', [$project, $name, (int) in_array($name, $organisers, true)]);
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
        $usernames = array_filter(array_column($this->members($this->period($project)[1]), 1));
        $this->q('DELETE FROM project_metric_people WHERE project_id = ? AND is_organiser = ?', [$project['id'], self::MEMBER]);
        foreach ($usernames as $name) {
            // A name already typed in keeps its own role.
            $this->q('INSERT IGNORE INTO project_metric_people (project_id, username, is_organiser) VALUES (?, ?, ?)', [$project['id'], $name, self::MEMBER]);
        }
        $project = (int) $project['id'];
        $this->q("UPDATE project_metric_people SET fetched_at = NULL, error = '' WHERE project_id = ?", [$project]);
    }

    public function pending(int $project): int
    {
        return (int) $this->q('SELECT COUNT(*) FROM project_metric_people WHERE project_id = ? AND fetched_at IS NULL', [$project])->fetchColumn();
    }

    /**
     * Fetches waiting people until about $seconds have passed (at least one), so a long list never outlives the request.
     * $project is a finance_projects row. Returns how many are still waiting.
     */
    public function step(array $project, int $seconds = 20): int
    {
        [$first, $last] = $this->period($project);
        $from = $first . 'T00:00:00Z';
        $to = min($last . 'T23:59:59Z', gmdate('Y-m-d\TH:i:s\Z'));
        if ($from > $to) throw new InvalidArgumentException('Nothing can be counted from a future date. Choose an earlier first date.');
        $stop = time() + $seconds;
        foreach ($this->people((int) $project['id']) as $p) {
            if ($p['fetched_at'] !== null) continue;
            [$pages, $error] = $this->fetch($p['username'], $from, $to);
            $this->q('UPDATE project_metric_people SET fetched_at = UTC_TIMESTAMP(), error = ?, pages = ? WHERE project_id = ? AND username = ?',
                [mb_substr($error, 0, 500), json_encode($pages, JSON_UNESCAPED_UNICODE), $project['id'], $p['username']]);
            if (time() >= $stop) break;
        }
        return $this->pending((int) $project['id']);
    }

    public static function family(string $url): ?string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $exact = [
            'commons.wikimedia.org' => 'commons', 'www.wikidata.org' => 'wikidata', 'incubator.wikimedia.org' => 'incubator',
            'www.mediawiki.org' => 'mediawiki', 'species.wikimedia.org' => 'wikispecies', 'www.wikifunctions.org' => 'wikifunctions',
            'wikisource.org' => 'wikisource', 'translatewiki.net' => 'translatewiki',
        ];
        if (isset($exact[$host])) return $exact[$host];
        if (strpos($host, 'test') === 0) return null;
        return preg_match('/\.(wikipedia|wiktionary|wikisource|wikiquote|wikivoyage|wikibooks|wikiversity|wikinews)\.org$/', $host, $m) ? $m[1] : null;
    }

    /** [ [family, "host|title", created], what went wrong ] */
    private function fetch(string $username, string $from, string $to): array
    {
        $pages = [];
        $failed = [];
        try {
            $data = ($this->api)('https://meta.wikimedia.org/w/api.php', ['action' => 'query', 'meta' => 'globaluserinfo', 'guiuser' => $username, 'guiprop' => 'merged']);
        } catch (Throwable $e) {
            app_log('Project metrics: ' . $e->getMessage());
            return [[], 'Wikimedia could not be reached'];
        }
        $info = $data['query']['globaluserinfo'] ?? null;
        if (!$info || isset($info['missing'])) return [[], 'No Wikimedia account has this name'];

        $sites = [self::TRANSLATEWIKI];
        foreach ($info['merged'] ?? [] as $w) {
            if (($w['editcount'] ?? 0) > 0) $sites[] = $w['url'];
        }
        foreach ($sites as $site) {
            $family = self::family($site);
            if ($family === null) continue;
            $host = (string) parse_url($site, PHP_URL_HOST);
            $params = [
                'action' => 'query', 'list' => 'usercontribs', 'ucuser' => $username, 'ucprop' => 'title|flags',
                'uclimit' => 'max', 'ucdir' => 'newer', 'ucstart' => $from, 'ucend' => $to,
            ];
            // Content namespaces. Translations live in many, so translatewiki is filtered below instead.
            $spaces = ['commons' => '6', 'wikidata' => '0|146', 'wikisource' => '0|104|106'];
            if ($family !== 'translatewiki') $params['ucnamespace'] = $spaces[$family] ?? '0';
            try {
                $next = [];
                do {
                    $data = ($this->api)(rtrim($site, '/') . '/w/api.php', $params + $next);
                    foreach ($data['query']['usercontribs'] ?? [] as $c) {
                        $ns = (int) ($c['ns'] ?? 0);
                        if ($family === 'translatewiki' && ($ns % 2 !== 0 || $ns === 2)) continue;   // talk and user pages
                        $key = $host . '|' . $c['title'];
                        $pages[$key] = [$family, $key, !empty($c['new']) || !empty($pages[$key][2])];
                    }
                    $next = $data['continue'] ?? [];
                } while ($next);
            } catch (Throwable $e) {
                app_log('Project metrics: ' . $e->getMessage());
                $failed[] = $host;
            }
        }
        return [array_values($pages), $failed ? 'Could not read ' . implode(', ', $failed) : ''];
    }

    /**
     * Participants: typed names, members who joined in the period, and any member who edited in it. Editors: whoever of
     * them made a content edit. Each page counts once, and as created if anyone here created it.
     * ['metrics' => [key => number], 'wikis' => [family => [created, improved]], 'pages' => [[family, "host|title", created]]]
     */
    public function report(array $project): array
    {
        $id = (int) $project['id'];
        [$from, $to] = $this->period($project);
        $pages = $who = [];
        $editors = $organisers = 0;
        foreach ($this->people($id) as $p) {
            $mine = json_decode((string) $p['pages'], true) ?: [];
            if ($mine) $editors++;
            if ((int) $p['is_organiser'] === 1) $organisers++;
            if ($mine || (int) $p['is_organiser'] !== self::MEMBER) $who[mb_strtolower($p['username'])] = true;
            foreach ($mine as [$family, $key, $created]) $pages[$key] = [$family, $key, $created || !empty($pages[$key][2])];
        }
        foreach ($this->members($to) as $memberId => [$joined, $username]) {
            if ($joined >= $from) $who[$username !== '' ? mb_strtolower($username) : '#' . $memberId] = true;
        }
        $wikis = array_fill_keys(array_keys(self::WIKIS), [0, 0]);
        foreach ($pages as [$family, , $created]) $wikis[$family][$created ? 0 : 1]++;
        $metrics = [
            'participants' => count($who) + ($this->targets($id)['extra_participants'] ?? 0),
            'editors' => $editors, 'organisers' => $organisers,
        ] + array_map('array_sum', $wikis);
        return ['metrics' => $metrics, 'wikis' => $wikis, 'pages' => array_values($pages)];
    }
}
