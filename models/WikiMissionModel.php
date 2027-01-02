<?php
/** Wiki missions: small edits members make on Wikidata and Commons. Engage only reads the public history. */
require_once __DIR__ . '/WikiActivityModel.php';
require_once __DIR__ . '/PointsModel.php';

class WikiMissionModel
{
    public const KINDS = ['label' => 'Wikidata label or description', 'statement' => 'Sourced Wikidata statement', 'commons' => 'Commons caption or "depicts"'];
    public const LANGS = ['en' => 'English', 'ur' => 'Urdu', 'ks' => 'Kashmiri', 'ar' => 'Arabic'];
    public const WAIT_DAYS = 7;
    public const DAILY_CAP = 10;     // edits counted per member, mission and day
    public const MAX_POINTS = 20;    // per edit: a point is a rupee
    private const API = ['label' => 'https://www.wikidata.org/w/api.php', 'statement' => 'https://www.wikidata.org/w/api.php', 'commons' => 'https://commons.wikimedia.org/w/api.php'];

    /** Ready-made searches. People count only where Wikidata records their religion as Islam. */
    public const THEMES = [
        'historians' => 'Muslim historians', 'science' => 'Muslim scientists, mathematicians and astronomers', 'poets' => 'Muslim poets',
        'translators' => 'Muslim translators', 'women' => 'Muslim women scholars and writers', 'mosques' => 'Mosques',
    ];
    private const OCCUPATIONS = ['historians' => 'wd:Q201788', 'science' => 'wd:Q901 wd:Q170790 wd:Q11063', 'poets' => 'wd:Q49757',
        'translators' => 'wd:Q333634', 'women' => 'wd:Q201788 wd:Q901 wd:Q49757 wd:Q36180'];
    public const FIND_LIMIT = 200;

    private PDO $db;
    private bool $shared;          // the site's own connection, which can be reopened
    private bool $waited = false;  // a wiki was asked since the last query
    /** @var callable(string, array<string, mixed>): array<string, mixed> */
    private $api;

    public function __construct(?PDO $db = null, ?callable $api = null)
    {
        $this->shared = $db === null;
        $this->db = $db ?? DB::getInstance()->getConnection();
        $ask = $api ?? function (string $url, array $params): array {
            $wiki = new WikiActivityModel($this->db);
            $wiki->interactive = true;
            return $wiki->api($url, $params);
        };
        $this->api = function (string $url, array $params) use ($ask): array {
            try { return $ask($url, $params); }
            finally { $this->waited = true; }
        };
    }

    /** MySQL drops a connection that sits idle while a wiki answers, so open a new one after waiting. */
    private function db(): PDO
    {
        if ($this->waited && $this->shared) $this->db = DB::reconnect();
        $this->waited = false;
        return $this->db;
    }

    private function q(string $sql, array $args = []): PDOStatement
    {
        $st = $this->db()->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public function missions(bool $openOnly = false): array
    {
        $where = $openOnly ? 'WHERE m.closed_at IS NULL AND m.ends_on >= ?' : '';
        return $this->q("SELECT m.*, (SELECT COUNT(DISTINCT e.item) FROM wiki_mission_entries e WHERE e.mission_id = m.id AND e.status <> 'rejected') AS done
                         FROM wiki_missions m $where ORDER BY m.id DESC", $openOnly ? [gmdate('Y-m-d')] : [])->fetchAll(PDO::FETCH_ASSOC);
    }

    /** $in: title, kind, lang, property (statements), points, ends_on, items (text holding Q or M ids, or File: names). */
    public function create(array $in, string $by): int
    {
        $title = trim((string) ($in['title'] ?? ''));
        $kind = (string) ($in['kind'] ?? '');
        $lang = (string) ($in['lang'] ?? '');
        $property = strtoupper(trim((string) ($in['property'] ?? '')));
        $points = (int) ($in['points'] ?? 0);
        $ends = (string) ($in['ends_on'] ?? '');
        if ($title === '' || mb_strlen($title) > 200) throw new InvalidArgumentException('Give the mission a title of up to 200 characters.');
        if (!isset(self::KINDS[$kind], self::LANGS[$lang])) throw new InvalidArgumentException('Choose the type and language.');
        if ($kind === 'statement' && !preg_match('/^P\d+$/', $property)) throw new InvalidArgumentException('Enter the property, such as P106.');
        if ($points < 1 || $points > self::MAX_POINTS) throw new InvalidArgumentException('Points per edit must be 1 to ' . self::MAX_POINTS . '.');
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $ends);
        if (!$d || $d->format('Y-m-d') !== $ends || $ends < gmdate('Y-m-d')) throw new InvalidArgumentException('Choose an end date that has not passed.');
        $items = $this->items($kind, (string) ($in['items'] ?? ''));
        $this->q('INSERT INTO wiki_missions (title, kind, lang, property, items, points, ends_on, created_by) VALUES (?,?,?,?,?,?,?,?)',
            [$title, $kind, $lang, $kind === 'statement' ? $property : '', json_encode($items, JSON_UNESCAPED_UNICODE), $points, $ends, $by]);
        return (int) $this->db->lastInsertId();
    }

    /** id => name shown to members. */
    private function items(string $kind, string $text): array
    {
        $items = [];
        if ($kind === 'commons') {
            preg_match_all('/File:[^\r\n|\[\]#]+/u', str_replace('_', ' ', $text), $files);
            preg_match_all('/\bM\d+\b/', $text, $ids);
            foreach ($ids[0] as $id) $items[$id] = $id;
            foreach (array_chunk(array_unique(array_map('trim', $files[0])), 50) as $chunk) {
                foreach (($this->api)(self::API[$kind], ['action' => 'query', 'titles' => implode('|', $chunk)])['query']['pages'] ?? [] as $page) {
                    if (!empty($page['pageid'])) $items['M' . $page['pageid']] = $page['title'];
                }
            }
        } else {
            preg_match_all('/\bQ\d+\b/', $text, $ids);
            foreach ($ids[0] as $id) $items[$id] = $id;
        }
        if (!$items || count($items) > 500) throw new InvalidArgumentException('List between 1 and 500 items.');
        if ($kind !== 'commons') {
            foreach (array_chunk(array_keys($items), 50) as $chunk) {
                $got = ($this->api)(self::API[$kind], ['action' => 'wbgetentities', 'ids' => implode('|', $chunk), 'props' => 'labels', 'languages' => 'en'])['entities'] ?? [];
                foreach ($got as $id => $e) if (isset($e['labels']['en']['value'])) $items[$id] = $e['labels']['en']['value'];
            }
        }
        return $items;
    }

    public static function themeQuery(string $theme, string $kind, string $lang, string $property): string
    {
        $where = $theme === 'mosques' ? '?item wdt:P31 wd:Q32815 .'
            : 'VALUES ?job { ' . self::OCCUPATIONS[$theme] . ' } ?item wdt:P140 wd:Q432 ; wdt:P31 wd:Q5 ; wdt:P106 ?job .' . ($theme === 'women' ? ' ?item wdt:P21 wd:Q6581072 .' : '');
        if ($kind === 'commons') $where .= ' ?item wdt:P18 ?image .';
        // Only what still needs doing.
        if ($kind === 'label') $where .= ' FILTER NOT EXISTS { ?item schema:description ?d . FILTER(LANG(?d) = "' . $lang . '") }';
        if ($kind === 'statement') $where .= ' FILTER NOT EXISTS { ?item wdt:' . $property . ' ?has . }';
        return 'SELECT DISTINCT ?item' . ($kind === 'commons' ? ' ?image' : '') . " WHERE { $where } LIMIT " . self::FIND_LIMIT;
    }

    /**
     * Items for a new mission, as lines for its Items box. $in: kind, lang, property, and theme, or category with wiki
     * (a Wikipedia language; Commons missions always use a Commons category).
     * @return array{text:string, count:int}
     */
    public function find(array $in): array
    {
        $kind = (string) ($in['kind'] ?? '');
        $lang = (string) ($in['lang'] ?? '');
        $property = strtoupper(trim((string) ($in['property'] ?? '')));
        if (!isset(self::KINDS[$kind], self::LANGS[$lang])) throw new InvalidArgumentException('Choose the type and language first.');
        if ($kind === 'statement' && !preg_match('/^P\d+$/', $property)) throw new InvalidArgumentException('Enter the property first, such as P106.');
        $theme = (string) ($in['theme'] ?? '');
        $category = trim(str_replace('_', ' ', (string) preg_replace('/^\s*Category:/i', '', (string) ($in['category'] ?? ''))));

        if (isset(self::THEMES[$theme])) {
            $rows = ($this->api)('https://query.wikidata.org/sparql', ['query' => self::themeQuery($theme, $kind, $lang, $property)])['results']['bindings'] ?? [];
            $found = array_map(fn($r) => $kind === 'commons'
                ? 'File:' . rawurldecode(basename($r['image']['value'])) : basename($r['item']['value']), $rows);
        } elseif ($category !== '') {
            $wiki = (string) ($in['wiki'] ?? 'en');
            if (!isset(self::LANGS[$wiki])) throw new InvalidArgumentException('Choose the Wikipedia.');
            $found = $kind === 'commons' ? $this->members(self::API['commons'], $category, true)
                : $this->unfinished($this->members("https://$wiki.wikipedia.org/w/api.php", $category, false), $kind, $lang, $property);
        } else {
            throw new InvalidArgumentException('Choose a theme or enter a category.');
        }
        $found = array_slice(array_values(array_unique($found)), 0, self::FIND_LIMIT);
        if (!$found) throw new InvalidArgumentException('Nothing was found that still needs this. Try another theme, category or language.');
        return ['text' => implode("\n", $found), 'count' => count($found)];
    }

    /** What a category and its first ten subcategories hold: file names on Commons, else Wikidata ids. */
    private function members(string $api, string $category, bool $files): array
    {
        $found = [];
        $queue = ['Category:' . $category];
        for ($i = 0; $i < count($queue) && $i < 11 && count($found) < 2 * self::FIND_LIMIT; $i++) {
            $pages = ($this->api)($api, ['action' => 'query', 'generator' => 'categorymembers', 'gcmtitle' => $queue[$i], 'gcmlimit' => 500,
                'gcmnamespace' => $files ? '6|14' : '0|14', 'prop' => 'pageprops', 'ppprop' => 'wikibase_item'])['query']['pages'] ?? [];
            foreach ($pages as $p) {
                if ($p['ns'] === 14) { if ($i === 0) $queue[] = $p['title']; }
                elseif ($files) $found[] = $p['title'];
                elseif (!empty($p['pageprops']['wikibase_item'])) $found[] = $p['pageprops']['wikibase_item'];
            }
        }
        return array_values(array_unique($found));
    }

    /** Leaves out items that already have the description or statement the mission would add. */
    private function unfinished(array $ids, string $kind, string $lang, string $property): array
    {
        $left = [];
        foreach (array_chunk($ids, 50) as $chunk) {
            $got = ($this->api)(self::API['label'], ['action' => 'wbgetentities', 'ids' => implode('|', $chunk), 'props' => 'descriptions|claims'])['entities'] ?? [];
            foreach ($got as $id => $e) {
                if ($kind === 'label' ? !isset($e['descriptions'][$lang]) : empty($e['claims'][$property])) $left[] = $id;
            }
            if (count($left) >= self::FIND_LIMIT) break;
        }
        return $left;
    }

    public function close(int $id): void { $this->q('UPDATE wiki_missions SET closed_at = NOW() WHERE id = ? AND closed_at IS NULL', [$id]); }

    public function verifiedName(string $member): string
    {
        return (string) $this->q('SELECT wikimedia_username FROM member_profile WHERE member_id = ? AND username_verified_at IS NOT NULL', [$member])->fetchColumn();
    }

    /** Whether an edit summary is the kind of edit the mission asks for. */
    public static function matches(array $m, string $comment): bool
    {
        $lang = preg_quote($m['lang'], '~') . '(-[a-z]+)?';
        $text = '~/\* (wbset(label|description|labeldescriptionaliases)-?(add|set)?:\d+\|' . $lang . '\b|wbeditentity-(create|update)-languages[^*]*\b' . $lang . '\b)~';
        $claim = fn(string $p) => (bool) preg_match('~/\* (wbsetclaim-create|wbcreateclaim)[^*]*\*/.*' . $p . '\b~', $comment);
        if ($m['kind'] === 'statement') return $claim($m['property']);
        return preg_match($text, $comment) || ($m['kind'] === 'commons' && $claim('P180'));
    }

    /** Reads the member's edits since the mission began and records the new ones. Returns how many. */
    public function check(int $missionId, string $member): int
    {
        $m = $this->q('SELECT * FROM wiki_missions WHERE id = ? AND closed_at IS NULL AND ends_on >= ?', [$missionId, gmdate('Y-m-d')])->fetch(PDO::FETCH_ASSOC);
        if (!$m) throw new InvalidArgumentException('That mission has ended.');
        $name = $this->verifiedName($member);
        if ($name === '') throw new InvalidArgumentException('Verify your Wikimedia username on your profile first.');
        $items = json_decode($m['items'], true);

        $params = ['action' => 'query', 'list' => 'usercontribs', 'ucuser' => $name, 'ucnamespace' => $m['kind'] === 'commons' ? 6 : 0,
            'ucprop' => 'ids|title|comment|timestamp|tags', 'uclimit' => 500, 'ucend' => gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($m['created_at'] . ' UTC'))];
        $found = [];
        for ($page = 0; $page < 4; $page++) {
            $res = ($this->api)(self::API[$m['kind']], $params);
            foreach ($res['query']['usercontribs'] ?? [] as $edit) {
                $item = $m['kind'] === 'commons' ? 'M' . $edit['pageid'] : $edit['title'];
                if (isset($items[$item]) && !in_array('mw-reverted', $edit['tags'] ?? [], true) && self::matches($m, $edit['comment'] ?? '')) $found[$item] = $edit;   // newest first: keeps the oldest
            }
            if (empty($res['continue'])) break;
            $params = $res['continue'] + $params;
        }
        if ($m['kind'] === 'statement' && $found) {
            foreach (array_chunk(array_keys($found), 50) as $chunk) {
                $got = ($this->api)(self::API['statement'], ['action' => 'wbgetentities', 'ids' => implode('|', $chunk), 'props' => 'claims'])['entities'] ?? [];
                foreach ($chunk as $id) {
                    if (!array_filter($got[$id]['claims'][$m['property']] ?? [], fn($c) => !empty($c['references']))) unset($found[$id]);
                }
            }
        }

        $new = 0;
        uasort($found, fn($a, $b) => strcmp($a['timestamp'], $b['timestamp']));
        foreach ($found as $item => $edit) {
            if ($this->q("SELECT 1 FROM wiki_mission_entries WHERE mission_id = ? AND item = ? AND (status <> 'rejected' OR member_id = ?)", [$missionId, $item, $member])->fetchColumn()) continue;
            $at = gmdate('Y-m-d H:i:s', (int) strtotime($edit['timestamp']));
            $today = (int) $this->q('SELECT COUNT(*) FROM wiki_mission_entries WHERE mission_id = ? AND member_id = ? AND DATE(edited_at) = ?', [$missionId, $member, substr($at, 0, 10)])->fetchColumn();
            if ($today >= self::DAILY_CAP) continue;
            $this->q('INSERT INTO wiki_mission_entries (mission_id, member_id, item, revid, edited_at) VALUES (?,?,?,?,?)', [$missionId, $member, $item, $edit['revid'], $at]);
            $new++;
        }
        return $new;
    }

    /** Entries with their mission, oldest first: one member's, or all that wait for review. */
    public function entries(?string $member = null): array
    {
        return $this->q('SELECT e.*, m.title, m.kind, m.points FROM wiki_mission_entries e JOIN wiki_missions m ON m.id = e.mission_id WHERE '
            . ($member === null ? "e.status = 'waiting'" : 'e.member_id = ?') . ' ORDER BY e.edited_at', $member === null ? [] : [$member])->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function ready(array $e): bool { return strtotime($e['edited_at'] . ' UTC') <= time() - self::WAIT_DAYS * 86400; }

    public static function diffUrl(array $e): string { return str_replace('api.php', 'index.php', self::API[$e['kind']]) . '?diff=' . (int) $e['revid']; }

    /** A reviewer accepts an edit (which pays its points) or rejects it. */
    public function review(int $id, bool $accept, string $by): void
    {
        $e = $this->q("SELECT e.*, m.title, m.kind, m.points FROM wiki_mission_entries e JOIN wiki_missions m ON m.id = e.mission_id WHERE e.id = ? AND e.status = 'waiting'", [$id])->fetch(PDO::FETCH_ASSOC);
        if (!$e) throw new InvalidArgumentException('That edit is already reviewed.');
        if ($accept) {
            if (!self::ready($e)) throw new InvalidArgumentException('Wait ' . self::WAIT_DAYS . ' days after the edit, so that bad edits can be reverted first.');
            $pages = ($this->api)(self::API[$e['kind']], ['action' => 'query', 'prop' => 'revisions', 'revids' => $e['revid'], 'rvprop' => 'ids|tags'])['query']['pages'] ?? [];
            $rev = array_values($pages)[0]['revisions'][0] ?? null;
            if (!$rev || in_array('mw-reverted', $rev['tags'] ?? [], true)) throw new InvalidArgumentException('That edit was reverted or deleted. Reject it.');
            $points = new PointsModel($this->db());
            $type = $points->activityTypeByCode('wiki_mission');
            if (!$type || !$points->insertSourceAward($e['member_id'], $type, (int) $e['points'], 'standard', 'wm-' . $id, 'Mission: ' . $e['title'], $by, true, self::diffUrl($e))) {
                throw new InvalidArgumentException('The points could not be saved.');
            }
        }
        $this->q('UPDATE wiki_mission_entries SET status = ?, reviewed_by = ? WHERE id = ?', [$accept ? 'approved' : 'rejected', $by, $id]);
    }
}
