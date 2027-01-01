<?php
require_once __DIR__ . '/WikiActivityModel.php';
require_once __DIR__ . '/../includes/wiki_words.php';
require_once __DIR__ . '/../includes/wiki_quotes.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/dates.php';
require_once __DIR__ . '/ContestModeration.php';

class ContestModel
{
    /** A page counts when it meets the contest's size rule and the participant added a reference. refs IS NULL. */
    public const ELIGIBLE = '(((p.is_new = 1 AND p.words >= c.min_new_words) OR (p.is_new = 0 AND p.words >= c.min_expand_words))
        AND (p.refs IS NULL OR p.refs > 0)
        AND (p.is_new = 0 OR p.intro_words IS NULL OR p.intro_words >= c.min_intro_words)
        AND NOT EXISTS (SELECT 1 FROM contest_blocks b JOIN contest_participants bp ON bp.contest_id = p.contest_id AND bp.member_id = p.member_id
            WHERE b.lifted_at IS NULL AND (b.member_id = p.member_id OR b.username = bp.username)
              AND (b.contest_id = c.id OR (b.contest_id IS NULL AND c.ends_at > b.created_at))))';

    /** What one page earns: the highest level its words reach, else the first level. */
    public const SCORE = 'COALESCE((SELECT t.score FROM contest_score_tiers t WHERE t.contest_id = p.contest_id AND t.is_new = p.is_new
        AND t.min_words <= p.words ORDER BY t.min_words DESC LIMIT 1), IF(p.is_new = 1, c.points_new, c.points_expand))';

    /** Rows offered in the form for higher levels, for new and for expanded pages. */
    public const TIER_ROWS = 5;

    /** Wikis offered in the dropdown. "Other" still accepts any supported Wikimedia host (see parseWiki). */
    public const WIKIS = [
        'ur.wikipedia.org'  => 'Urdu Wikipedia',
        'hi.wikipedia.org'  => 'Hindi Wikipedia',
        'en.wikipedia.org'  => 'English Wikipedia',
        'ur.wikisource.org' => 'Urdu Wikisource',
        'ur.wikiquote.org'  => 'Urdu Wikiquote',
        'ur.wiktionary.org' => 'Urdu Wiktionary',
    ];

    /** A quote contest runs on one of these. */
    public const QUOTE_WIKIS = [
        'en.wikiquote.org' => 'English Wikiquote',
        'ur.wikiquote.org' => 'Urdu Wikiquote',
    ];

    /** What a contest counts in a page: 'quotes' for Wikiquote contests, else 'words'. */
    public static function unit(array $c): string
    {
        return ($c['type'] ?? '') === 'quote' ? 'quotes' : 'words';
    }

    private PDO $db;

    /** A datetime-local value typed in IST, or null if it is not one. */
    private static function fromIst(string $typed): ?DateTimeImmutable
    {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $typed, new DateTimeZone('Asia/Kolkata'));
        return $d ? $d->setTimezone(new DateTimeZone('UTC')) : null;
    }

    /** One Wikimedia username, compared the way MediaWiki does: case-insensitive, "_" = space. */
    public static function userKey(string $name): string
    {
        return mb_strtolower(trim(str_replace('_', ' ', $name)));
    }

    /** A dcwwiki.org page, typed as its address or its title, returned as the title. '' when left empty. */
    public static function wikiPageTitle(string $typed): string
    {
        $t = trim($typed);
        if ($t === '') return '';
        if (preg_match('#^(?:https?://)?(?:www\.)?dcwwiki\.org/(.*)$#i', $t, $x)) {
            $t = preg_match('#^index\.php\?(?:.*&)?title=([^&\#]+)#i', $x[1], $q) ? $q[1] : strtok($x[1], '?#');
            $t = rawurldecode((string) $t);
        } elseif (preg_match('#^https?://#i', $t)) {
            throw new InvalidArgumentException('The wiki event page must be on dcwwiki.org.');
        }
        $t = trim(str_replace('_', ' ', $t));
        if (mb_strlen($t) > 255) throw new InvalidArgumentException('That wiki page title is too long.');
        return $t;
    }

    /** The jury list (one username per line) as a clean array. */
    public static function jurorList(?string $raw): array
    {
        $out = [];
        foreach (preg_split('/\R/', (string) $raw) as $line) {
            $line = trim($line);
            if ($line !== '') $out[self::userKey($line)] = $line;
        }
        return array_values($out);
    }

    /** Higher score levels as [is_new => [min words => score]], lowest first. */
    public function tiers(int $id): array
    {
        $out = [1 => [], 0 => []];
        foreach ($this->q('SELECT is_new, min_words, score FROM contest_score_tiers WHERE contest_id = ? ORDER BY min_words', [$id])->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $out[(int) $t['is_new']][(int) $t['min_words']] = (int) $t['score'];
        }
        return $out;
    }

    /** The typed rows of one page type, checked against its first level. */
    private static function cleanTiers(array $rows, int $min, int $score, string $label, string $unit): array
    {
        $out = [];
        foreach ($rows as $r) {
            $words = trim((string) ($r['words'] ?? ''));
            $points = trim((string) ($r['score'] ?? ''));
            if ($words === '' && $points === '') continue;
            if (!ctype_digit($words) || !ctype_digit($points) || (int) $words > 60000 || (int) $points > 60000) {
                throw new InvalidArgumentException($label . ': each level needs ' . $unit . ' and a score (whole numbers up to 60000).');
            }
            if (isset($out[(int) $words])) throw new InvalidArgumentException($label . ': two levels need the same number of ' . $unit . '.');
            $out[(int) $words] = (int) $points;
        }
        ksort($out);
        foreach ($out as $words => $points) {
            if ($words <= $min) throw new InvalidArgumentException($label . ': higher levels must need more ' . $unit . ' than the minimum (' . $min . ').');
            if ($points <= $score) throw new InvalidArgumentException($label . ': each level must score more than the one below it.');
            $score = $points;
        }
        return $out;
    }

    private function saveTiers(int $id, array $tiers): void
    {
        $this->q('DELETE FROM contest_score_tiers WHERE contest_id = ?', [$id]);
        foreach ($tiers as $isNew => $levels) {
            foreach ($levels as $words => $score) {
                $this->q('INSERT INTO contest_score_tiers (contest_id, is_new, min_words, score) VALUES (?,?,?,?)', [$id, $isNew, $words, $score]);
            }
        }
    }

    /** Is this signed-in person on the jury of this contest? */
    public function isJuror(array $c, ?array $u): bool
    {
        if (!$u || empty($u['username'])) return false;
        return in_array(self::userKey($u['username']), array_map([self::class, 'userKey'], self::jurorList($c['jurors'] ?? '')), true);
    }

    /** Is the person signed in to the admin area an Engage owner? */
    public static function isOwner(): bool
    {
        require_once __DIR__ . '/../includes/auth.php';
        return Auth::check() && Auth::hasAnyRole('owner');
    }

    /** Same key, or the same Wikimedia account under another key (Member ID vs wm-<id>). */
    public function isOwnEntry(array $entry, array $u): bool
    {
        return (string) $entry['member_id'] === (string) $u['key']
            || self::userKey((string) $entry['username']) === self::userKey($u['username']);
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
        return $this->q("SELECT * FROM contests WHERE type IN ('article', 'quote')" . ($drafts ? '' : " AND status <> 'draft'") . ' ORDER BY starts_at DESC')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function find(string $slug): ?array
    {
        return $this->q('SELECT * FROM contests WHERE slug = ?', [$slug])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function findById(int $id): ?array
    {
        return $this->q('SELECT * FROM contests WHERE id = ?', [$id])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** One Wikimedia host. Only Wikimedia hosts: the server sends requests to this host. */
    private static function parseWiki(string $raw): string
    {
        $wikis = preg_split('/[\s,]+/', strtolower(trim($raw)), -1, PREG_SPLIT_NO_EMPTY);
        if (count($wikis) !== 1) throw new InvalidArgumentException('Enter exactly one wiki, for example ur.wikipedia.org.');
        if (!preg_match('/^[a-z0-9-]+\.(wikipedia|wikiquote|wiktionary|wikisource|wikibooks|wikivoyage)\.org$/', $wikis[0])) {
            throw new InvalidArgumentException('Not a supported wiki: ' . $wikis[0]);
        }
        return $wikis[0];
    }

    /** Checks the typed details and returns them ready for the database (dates in UTC). */
    private function clean(array $in, ?array $c = null): array
    {
        $locked = $c !== null && $c['status'] !== 'draft';
        $type = $c['type'] ?? (($in['type'] ?? '') === 'quote' ? 'quote' : 'article');
        $unit = self::unit(['type' => $type]);
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 160) throw new InvalidArgumentException('Enter a name (up to 160 characters).');

        if ($locked) {
            $slug = $c['slug'];
            $wiki = $c['wikis'];
            $start = new DateTimeImmutable($c['starts_at'], new DateTimeZone('UTC'));
        } else {
            $slug = trim((string) ($in['slug'] ?? ''));
            if (!preg_match('/^[a-z0-9-]{3,60}$/', $slug)) throw new InvalidArgumentException('Enter a slug of 3 to 60 characters (a-z, 0-9, hyphens).');
            $other = $this->find($slug);
            if ($other && (!$c || (int) $other['id'] !== (int) $c['id'])) throw new InvalidArgumentException('That slug is already used.');
            $wiki = self::parseWiki((string) ($in['wiki'] ?? ''));
            if ($type === 'quote' && !isset(self::QUOTE_WIKIS[$wiki])) throw new InvalidArgumentException('Choose English or Urdu Wikiquote.');
            $start = self::fromIst((string) ($in['starts_at'] ?? ''));
        }
        $end = self::fromIst((string) ($in['ends_at'] ?? ''))?->modify('+59 seconds');   // the whole last minute counts
        if (!$start || !$end || $end <= $start) throw new InvalidArgumentException('Check the dates: the end must be after the start.');

        $jurors = implode("\n", self::jurorList((string) ($in['jurors'] ?? '')));
        if (mb_strlen($jurors) > 1000) throw new InvalidArgumentException('The jury list is too long.');

        $num = fn($k) => max(0, min(60000, (int) ($in[$k] ?? 0)));
        // Levels not sent at all (not the form): keep the saved ones.
        $saved = $c ? $this->tiers((int) $c['id']) : [1 => [], 0 => []];
        $tiers = [];
        foreach ([1 => ['new', 'min_new_words', 'points_new', 'New pages'], 0 => ['expand', 'min_expand_words', 'points_expand', 'Expanded pages']] as $isNew => [$k, $min, $pts, $label]) {
            $rows = isset($in['tiers']) ? (array) ($in['tiers'][$k] ?? [])
                : array_map(fn($w, $s) => ['words' => $w, 'score' => $s], array_keys($saved[$isNew]), $saved[$isNew]);
            $tiers[$isNew] = self::cleanTiers($rows, $num($min), $num($pts), $label, $unit);
        }
        if ($type === 'quote' && (!$num('min_new_words') || !$num('min_expand_words'))) {
            throw new InvalidArgumentException('Ask for at least one quote, for new and for expanded pages.');
        }
        return [
            'type' => $type, 'min_intro_words' => $type === 'quote' ? $num('min_intro_words') : 0,
            'tiers' => $tiers,
            'slug' => $slug, 'name' => $name, 'rules' => trim((string) ($in['rules'] ?? '')), 'wikis' => $wiki, 'jurors' => $jurors,
            'starts_at' => $start->format('Y-m-d H:i:s'), 'ends_at' => $end->format('Y-m-d H:i:s'),
            'min_new_words' => $num('min_new_words'), 'min_expand_words' => $num('min_expand_words'),
            'points_new' => $num('points_new'), 'points_expand' => $num('points_expand'),
            'wiki_page' => self::wikiPageTitle((string) ($in['wiki_page'] ?? ($c['wiki_page'] ?? ''))),
        ];
    }

    /** Creates a draft and returns its slug. */
    public function create(array $in, string $by): string
    {
        $v = $this->clean($in);
        $this->q('INSERT INTO contests (slug, name, rules, wikis, jurors, starts_at, ends_at, min_new_words, min_expand_words, points_new, points_expand, created_by, wiki_page, type, min_intro_words)
                  VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$v['slug'], $v['name'], $v['rules'], $v['wikis'], $v['jurors'], $v['starts_at'], $v['ends_at'],
             $v['min_new_words'], $v['min_expand_words'], $v['points_new'], $v['points_expand'], $by, $v['wiki_page'], $v['type'], $v['min_intro_words']]);
        $this->saveTiers((int) $this->db->lastInsertId(), $v['tiers']);
        AuditLog::activity('contest.created', $v['slug'], $v['name'], $by);
        return $v['slug'];
    }

    /** Edits a contest. */
    public function update(array $c, array $in, string $by): void
    {
        if ($c['status'] === 'closed') throw new InvalidArgumentException('A closed contest cannot be edited.');
        $v = $this->clean($in, $c);
        if ($c['status'] === 'open' && $v['ends_at'] <= gmdate('Y-m-d H:i:s')) {
            throw new InvalidArgumentException('The end date must be in the future while the contest is open. Close it instead.');
        }
        $changed = [];
        foreach (['name', 'slug', 'rules', 'wikis', 'jurors', 'starts_at', 'ends_at', 'min_new_words', 'min_expand_words', 'points_new', 'points_expand', 'wiki_page', 'min_intro_words'] as $k) {
            if ((string) ($c[$k] ?? '') !== (string) $v[$k]) $changed[] = $k;
        }
        if ($this->tiers((int) $c['id']) !== $v['tiers']) $changed[] = 'score levels';
        if (!$changed) return;
        $this->q('UPDATE contests SET slug = ?, name = ?, rules = ?, wikis = ?, jurors = ?, starts_at = ?, ends_at = ?,
                  min_new_words = ?, min_expand_words = ?, points_new = ?, points_expand = ?, wiki_page = ?, min_intro_words = ? WHERE id = ?',
            [$v['slug'], $v['name'], $v['rules'], $v['wikis'], $v['jurors'], $v['starts_at'], $v['ends_at'],
             $v['min_new_words'], $v['min_expand_words'], $v['points_new'], $v['points_expand'], $v['wiki_page'], $v['min_intro_words'], $c['id']]);
        $this->saveTiers((int) $c['id'], $v['tiers']);
        $detail = implode(', ', $changed);
        foreach (['starts_at', 'ends_at'] as $k) {
            if (in_array($k, $changed, true)) $detail .= ' (' . $k . ' ' . ist_datetime($c[$k]) . ' -> ' . ist_datetime($v[$k]) . ')';
        }
        AuditLog::activity('contest.updated', $v['slug'], mb_substr($detail, 0, 480), $by);
    }

    public function setStatus(int $id, string $status, string $by): void
    {
        if (!in_array($status, ['draft', 'open', 'closed'], true)) return;
        $c = $this->findById($id);
        if (!$c || $c['status'] === $status) return;
        $joined = (int) $this->q('SELECT COUNT(*) FROM contest_participants WHERE contest_id = ?', [$id])->fetchColumn();
        $won    = (int) $this->q('SELECT COUNT(*) FROM contest_winners WHERE contest_id = ?', [$id])->fetchColumn();
        if ($status === 'draft' && $joined) throw new InvalidArgumentException('People have already joined, so it cannot go back to draft. Close it instead.');
        if ($status === 'open' && $c['status'] === 'closed' && $won) throw new InvalidArgumentException('Results are published, so it cannot be reopened.');
        $this->q('UPDATE contests SET status = ? WHERE id = ?', [$status, $id]);
        AuditLog::activity('contest.status', (string) $id, $c['status'] . ' -> ' . $status, $by);
    }

    /** Deletes a draft (its rewards go with it). */
    public function deleteDraft(array $c, string $by): void
    {
        if ($c['status'] !== 'draft') throw new InvalidArgumentException('Only a draft can be deleted.');
        try {
            $this->q('DELETE FROM contests WHERE id = ? AND status = ?', [$c['id'], 'draft']);
        } catch (PDOException $e) {
            throw new InvalidArgumentException('This draft cannot be deleted because other records depend on it.');
        }
        AuditLog::activity('contest.deleted', $c['slug'], $c['name'], $by);
    }

    /** A new draft with the same details and rewards. Returns its slug. */
    public function duplicate(array $c, string $by): string
    {
        $base = substr(preg_replace('/-copy(-\d+)?$/', '', $c['slug']), 0, 50);
        $i = 1;
        do { $slug = $base . '-copy' . ($i > 1 ? '-' . $i : ''); $i++; } while ($this->find($slug));
        $this->q('INSERT INTO contests (slug, name, rules, wikis, jurors, starts_at, ends_at, min_new_words, min_expand_words, points_new, points_expand, created_by, type, min_intro_words)
                  VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [$slug, mb_substr($c['name'], 0, 150) . ' (copy)', $c['rules'], $c['wikis'], $c['jurors'], $c['starts_at'], $c['ends_at'],
             $c['min_new_words'], $c['min_expand_words'], $c['points_new'], $c['points_expand'], $by, $c['type'], $c['min_intro_words']]);
        $new = $this->find($slug);
        $this->q('INSERT INTO contest_rewards (contest_id, position, label, amount_paise, prize_type, points)
                  SELECT ?, position, label, amount_paise, prize_type, points FROM contest_rewards WHERE contest_id = ?', [$new['id'], $c['id']]);
        $this->saveTiers((int) $new['id'], $this->tiers((int) $c['id']));
        AuditLog::activity('contest.duplicated', $slug, 'from ' . $c['slug'], $by);
        return $slug;
    }

    public function participant(int $id, string $memberId): ?array
    {
        return $this->q('SELECT * FROM contest_participants WHERE contest_id = ? AND member_id = ?', [$id, $memberId])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Keys starting wm- are Wikimedia-only sign-ins; anything else is a Member ID. */
    private static function isGuestKey(string $key): bool
    {
        return strncmp($key, 'wm-', 3) === 0;
    }

    /** Participant keys in this contest that carry this Wikimedia username. */
    private function keysFor(int $id, string $username): array
    {
        $keys = [];
        foreach ($this->participantsOf($id) as $p) {
            if (self::userKey((string) $p['username']) === self::userKey($username)) $keys[] = (string) $p['member_id'];
        }
        return $keys;
    }

    /** Moves a member's earlier Wikimedia-only (wm-) entries to their Member ID. Published contests stay frozen. */
    public function mergeIdentity(array $c, array $u): void
    {
        $id = (int) $c['id'];
        $key = (string) $u['key'];
        if (self::isGuestKey($key)) return;
        $guests = array_filter($this->keysFor($id, $u['username']), fn($k) => self::isGuestKey($k));
        if (!$guests || $this->q('SELECT COUNT(*) FROM contest_winners WHERE contest_id = ?', [$id])->fetchColumn()) return;

        $this->db->beginTransaction();
        try {
            $this->q('INSERT IGNORE INTO contest_participants (contest_id, member_id, username) VALUES (?,?,?)', [$id, $key, $u['username']]);
            foreach ($guests as $g) {
                // Same page under both: a reviewed copy wins over a pending one, otherwise the member's stays.
                $this->q("DELETE m FROM contest_pages m JOIN contest_pages g ON g.contest_id = m.contest_id AND g.wiki = m.wiki AND g.page_id = m.page_id AND g.member_id = ?
                          WHERE m.contest_id = ? AND m.member_id = ? AND m.decision = 'pending' AND g.decision <> 'pending'", [$g, $id, $key]);
                $this->q('DELETE g FROM contest_pages g JOIN contest_pages m ON m.contest_id = g.contest_id AND m.wiki = g.wiki AND m.page_id = g.page_id AND m.member_id = ?
                          WHERE g.contest_id = ? AND g.member_id = ?', [$key, $id, $g]);
                $this->q('UPDATE contest_pages SET member_id = ? WHERE contest_id = ? AND member_id = ?', [$key, $id, $g]);
                $this->q('DELETE FROM contest_participants WHERE contest_id = ? AND member_id = ?', [$id, $g]);
            }
            $this->db->commit();
        } catch (Throwable $e) { $this->db->rollBack(); throw $e; }
        AuditLog::activity('contest.merged', $c['slug'], $u['username'] . ' -> ' . $key, $key);
    }

    public function join(array $contest, string $memberId, string $username): void
    {
        if ($contest['status'] !== 'open' || strtotime($contest['ends_at'] . ' UTC') < time()) throw new InvalidArgumentException('This contest is not open.');
        if (self::isGuestKey($memberId)) {
            foreach ($this->keysFor((int) $contest['id'], $username) as $k) {
                if (!self::isGuestKey($k)) throw new InvalidArgumentException('You are an Engage member. Sign in with your Member ID to continue.');
            }
        }
        $this->refuseBlocked($contest, $memberId, $username);
        $this->q('INSERT IGNORE INTO contest_participants (contest_id, member_id, username) VALUES (?,?,?)', [$contest['id'], $memberId, $username]);
    }

    private function refuseBlocked(array $c, string $key, string $username): void
    {
        if ((new ContestModeration($this->db))->blockFor($c, $key, $username)) {
            throw new InvalidArgumentException('The organisers have stopped your participation in this contest. Contact them if you think this is a mistake.');
        }
    }

    public function participantsOf(int $id): array
    {
        return $this->q('SELECT * FROM contest_participants WHERE contest_id = ?', [$id])->fetchAll(PDO::FETCH_ASSOC);
    }

    /** How many people joined, and how many of them have a saved entry. */
    public function participation(int $id): array
    {
        return array_map('intval', $this->q('SELECT COUNT(DISTINCT cp.username) AS joined,
                   COUNT(DISTINCT IF(p.id IS NULL, NULL, cp.username)) AS submitted
              FROM contest_participants cp
              LEFT JOIN contest_pages p ON p.contest_id = cp.contest_id AND p.member_id = cp.member_id
             WHERE cp.contest_id = ?', [$id])->fetch(PDO::FETCH_ASSOC));
    }

    /** Accepted and rejected article counts for every contest, keyed by contest id (eligible entries only). */
    public function decisionTotals(): array
    {
        $e = self::ELIGIBLE;
        $rows = $this->q("SELECT p.contest_id,
                   COALESCE(SUM($e AND p.decision = 'accepted'), 0) AS accepted,
                   COALESCE(SUM($e AND p.decision = 'rejected'), 0) AS rejected
              FROM contest_pages p JOIN contests c ON c.id = p.contest_id
             GROUP BY p.contest_id")->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) $out[(int) $r['contest_id']] = ['accepted' => (int) $r['accepted'], 'rejected' => (int) $r['rejected']];
        return $out;
    }

    /** Numbers for the Overview tab. "below" = saved entries under the word minimum (they cannot be reviewed). */
    public function counts(int $id): array
    {
        $e = self::ELIGIBLE;
        $r = $this->q("SELECT COUNT(*) AS entries,
                   COALESCE(SUM($e), 0) AS eligible,
                   COALESCE(SUM($e AND p.decision = 'pending'), 0) AS pending,
                   COALESCE(SUM($e AND p.decision = 'accepted'), 0) AS accepted,
                   COALESCE(SUM($e AND p.decision = 'rejected'), 0) AS rejected
              FROM contest_pages p JOIN contests c ON c.id = p.contest_id WHERE p.contest_id = ?", [$id])->fetch(PDO::FETCH_ASSOC);
        $r['participants'] = $this->q('SELECT COUNT(*) FROM contest_participants WHERE contest_id = ?', [$id])->fetchColumn();
        $r['below'] = (int) $r['entries'] - (int) $r['eligible'];
        return array_map('intval', $r);
    }

    /** Every saved entry, eligible or not (eligible = 1 or 0), for the Entries tab and the jury. */
    public function entries(int $id): array
    {
        return $this->q('SELECT p.*, cp.username, (' . self::ELIGIBLE . ') AS eligible, ' . self::SCORE . ' AS score
              FROM contest_pages p JOIN contests c ON c.id = p.contest_id
              JOIN contest_participants cp ON cp.contest_id = p.contest_id AND cp.member_id = p.member_id
             WHERE p.contest_id = ? ORDER BY cp.username, p.title', [$id])->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Everyone who joined, with their entry and word totals (including people with no entries). */
    public function people(int $id): array
    {
        return $this->q('SELECT cp.member_id, cp.username, COUNT(p.id) AS entries, COALESCE(SUM(p.words), 0) AS words,
                   COALESCE(SUM(CASE WHEN p.id IS NOT NULL AND ' . self::ELIGIBLE . ' THEN 1 ELSE 0 END), 0) AS ok
              FROM contest_participants cp JOIN contests c ON c.id = cp.contest_id
              LEFT JOIN contest_pages p ON p.contest_id = cp.contest_id AND p.member_id = cp.member_id
             WHERE cp.contest_id = ? GROUP BY cp.member_id, cp.username ORDER BY cp.username', [$id])->fetchAll(PDO::FETCH_ASSOC);
    }

    /** A page URL, or a bare title, as [wiki, title]. The wiki is always the contest's own, set by the organiser. */
    public function parseTarget(array $c, string $input): array
    {
        $wikis = explode(' ', $c['wikis']);
        $input = trim($input);
        if (preg_match('#^https?://#i', $input)) {
            $u = parse_url($input);
            $wiki = preg_replace('/^([a-z0-9-]+)\.m\./', '$1.', strtolower((string) ($u['host'] ?? '')));
            parse_str((string) ($u['query'] ?? ''), $q);
            $title = isset($q['title']) ? (string) $q['title'] : (preg_match('#^/wiki/(.+)$#', (string) ($u['path'] ?? ''), $m) ? rawurldecode($m[1]) : '');
        } else {
            // A bare title belongs to the contest's wiki. (Older contests with several wikis need the full address.)
            $wiki = count($wikis) === 1 ? $wikis[0] : '';
            $title = $input;
        }
        $title = trim(str_replace('_', ' ', $title));
        if ($wiki === '') throw new InvalidArgumentException('Paste the full page address.');
        if (!in_array($wiki, $wikis, true)) throw new InvalidArgumentException('This contest counts only pages on ' . implode(', ', $wikis) . '.');
        if ($title === '' || mb_strlen($title) > 255) throw new InvalidArgumentException('Enter a page title or address.');
        return [$wiki, $title];
    }

    /**
     * Check one page against the rules and save it.
     * @return array{title:string, words:int, refs:int, new:bool, eligible:bool, min:int}
     */
    public function submit(array $c, array $u, string $input): array
    {
        $now = time();
        if ($c['status'] !== 'open' || $now < strtotime($c['starts_at'] . ' UTC') || $now > strtotime($c['ends_at'] . ' UTC')) {
            throw new InvalidArgumentException('Entries can only be added while the contest is running.');
        }
        if (!$this->participant((int) $c['id'], (string) $u['key'])) throw new InvalidArgumentException('Join the contest first.');
        $this->refuseBlocked($c, (string) $u['key'], (string) $u['username']);
        [$wiki, $title] = $this->parseTarget($c, $input);

        $api = new WikiActivityModel($this->db);
        $api->interactive = true;   // someone is waiting
        return $this->measure($c, $u, $wiki, $title, $api);
    }

    /** Counts one person's edits on a page inside the contest dates and saves the result. */
    private function measure(array $c, array $u, string $wiki, string $title, WikiActivityModel $api, ?int $onlyPageId = null): array
    {
        $iso = fn($t) => str_replace(' ', 'T', $t) . 'Z';
        $params = ['action' => 'query', 'titles' => $title, 'redirects' => 1, 'prop' => 'revisions', 'rvuser' => $u['username'],
            'rvprop' => 'ids|tags', 'rvlimit' => 'max', 'rvdir' => 'newer', 'rvstart' => $iso($c['starts_at']), 'rvend' => $iso($c['ends_at'])];
        $edits = []; $next = [];
        do {
            $data = $api->api('https://' . $wiki . '/w/api.php', $params + $next);
            $page = $data['query']['pages'][0] ?? null;
            if (!$page || !empty($page['missing']) || !empty($page['invalid'])) throw new InvalidArgumentException('That page does not exist.');
            if ((int) $page['ns'] !== 0) throw new InvalidArgumentException('Only pages in the main namespace count.');
            if ($onlyPageId !== null && (int) $page['pageid'] !== $onlyPageId) throw new InvalidArgumentException('The title now leads to a different page.');
            foreach ($page['revisions'] ?? [] as $r) {
                // Reverted edits don't count, and nor does restoring text by undo or rollback.
                if (!array_intersect(['mw-reverted', 'mw-rollback', 'mw-undo', 'mw-manual-revert'], $r['tags'] ?? [])) $edits[] = $r;
            }
            $next = $data['continue'] ?? [];
        } while ($next);
        if (!$edits) throw new InvalidArgumentException('You have no counted edits on this page during the contest.');

        // Back-to-back edits are compared as one, from the text before the first to the text after the last.
        $runs = [];
        foreach ($edits as $e) {
            $last = count($runs) - 1;
            if ($last >= 0 && (int) ($e['parentid'] ?? 0) === (int) $runs[$last]['to']) $runs[$last]['to'] = $e['revid'];
            else $runs[] = ['from' => (int) ($e['parentid'] ?? 0), 'to' => $e['revid']];
        }
        $texts = $this->textsFor($api, $wiki, array_merge(array_column($runs, 'from'), array_column($runs, 'to')));
        $total = 0; $refs = 0; $new = false; $measured = 0;
        $quotes = ($c['type'] ?? '') === 'quote';
        $added = []; $final = '';
        foreach ($runs as $r) {
            $isNew = !$r['from'];
            // A hidden or deleted revision cannot be measured, so that run of edits is skipped.
            if (!isset($texts[$r['to']]) || (!$isNew && !isset($texts[$r['from']]))) continue;
            $old = $isNew ? '' : $texts[$r['from']];
            if ($quotes) {
                $added = array_merge($added, wiki_quotes_added($old, $texts[$r['to']]));
                $final = $texts[$r['to']];   // runs are oldest first
            } else {
                $total += wiki_words_added($old, $texts[$r['to']]);
                $refs += wiki_refs_added($old, $texts[$r['to']]);
            }
            $new = $new || $isNew;
            $measured++;
        }
        if (!$measured) throw new InvalidArgumentException('Those edits cannot be measured (hidden or deleted text).');
        $intro = null;
        if ($quotes) {
            // A quote counts when it is the participant's, still on their last version, and has a source.
            $total = $refs = wiki_quotes_counted($added, $final);
            $intro = $new ? wiki_quote_intro_words($final) : null;
        }
        $min = $new ? (int) $c['min_new_words'] : (int) $c['min_expand_words'];
        $shortIntro = $intro !== null && $intro < (int) ($c['min_intro_words'] ?? 0);
        $exists = $this->q('SELECT 1 FROM contest_pages WHERE contest_id = ? AND member_id = ? AND wiki = ? AND page_id = ?', [$c['id'], $u['key'], $wiki, $page['pageid']])->fetchColumn();
        if (!$exists && $total < $min) {
            throw new InvalidArgumentException('Not eligible yet: you added ' . max(0, $total) . ($quotes ? ' quotes with a source' : ' words') . ' to "' . $page['title'] . '", and ' . $min . ' are needed.');
        }
        if (!$exists && !$refs) {
            throw new InvalidArgumentException('Not eligible yet: add at least one reference to "' . $page['title'] . '" using <ref>...</ref>.');
        }
        if (!$exists && $shortIntro) {
            throw new InvalidArgumentException('Not eligible yet: the introduction of "' . $page['title'] . '" has ' . $intro . ' words, and ' . (int) $c['min_intro_words'] . ' are needed.');
        }
        $this->q('INSERT INTO contest_participants (contest_id, member_id, username) VALUES (?,?,?) ON DUPLICATE KEY UPDATE username = VALUES(username)', [$c['id'], $u['key'], $u['username']]);
        // A page that changed after review goes back to pending. Order matters: words is updated last.
        $this->q("INSERT INTO contest_pages (contest_id, member_id, wiki, page_id, title, is_new, words, refs, intro_words) VALUES (?,?,?,?,?,?,?,?,?)
                  ON DUPLICATE KEY UPDATE decision = IF(words = VALUES(words) AND (refs IS NULL OR refs = VALUES(refs)), decision, 'pending'),
                  title = VALUES(title), is_new = VALUES(is_new), words = VALUES(words), refs = VALUES(refs), intro_words = VALUES(intro_words)",
            [$c['id'], $u['key'], $wiki, $page['pageid'], $page['title'], (int) $new, $total, $refs, $intro]);
        return ['title' => $page['title'], 'words' => $total, 'refs' => $refs, 'new' => $new, 'eligible' => $total >= $min && $refs > 0 && !$shortIntro, 'min' => $min,
            'intro' => $intro, 'short_intro' => $shortIntro];
    }

    /** Check an existing entry again, after more edits. */
    public function recheck(array $c, array $u, int $pageId): array
    {
        $p = $this->q('SELECT wiki, title FROM contest_pages WHERE id = ? AND contest_id = ? AND member_id = ?', [$pageId, $c['id'], $u['key']])->fetch(PDO::FETCH_ASSOC);
        if (!$p) throw new InvalidArgumentException('That entry no longer exists.');
        return $this->submit($c, $u, 'https://' . $p['wiki'] . '/wiki/' . rawurlencode(str_replace(' ', '_', $p['title'])));
    }

    /**
     * Counts a participant's saved entries again, for cron/fetch_contests.php.
     * @return array{checked:int, failed:list<string>}
     */
    public function refresh(array $c, array $participant, ?WikiActivityModel $api = null): array
    {
        $out = ['checked' => 0, 'failed' => []];
        if ($c['status'] !== 'open') return $out;
        // Their entries do not count, so there is nothing to recount.
        if ((new ContestModeration($this->db))->blockFor($c, (string) $participant['member_id'], (string) $participant['username'])) return $out;
        $api = $api ?? new WikiActivityModel($this->db);
        $u = ['key' => (string) $participant['member_id'], 'username' => (string) $participant['username']];
        $entries = $this->q('SELECT wiki, page_id, title FROM contest_pages WHERE contest_id = ? AND member_id = ?', [$c['id'], $u['key']])->fetchAll(PDO::FETCH_ASSOC);
        foreach ($entries as $p) {
            try {
                $this->measure($c, $u, $p['wiki'], $p['title'], $api, (int) $p['page_id']);
                $out['checked']++;
            } catch (Throwable $e) {
                $out['failed'][] = $p['title'] . ': ' . $e->getMessage();
            }
        }
        return $out;
    }

    /** A participant removes their own entry while the contest runs. Accepted entries stay. */
    public function withdraw(array $c, array $u, int $pageId): void
    {
        if ($c['status'] !== 'open') throw new InvalidArgumentException('The contest is not open.');
        $this->q("DELETE FROM contest_pages WHERE id = ? AND contest_id = ? AND member_id = ? AND decision <> 'accepted'", [$pageId, $c['id'], $u['key']]);
    }

    /** Wikitext of the given revisions: [revision ID => text]. Hidden and deleted ones are left out. */
    private function textsFor(WikiActivityModel $api, string $wiki, array $ids): array
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique(array_filter($ids))), 50) as $chunk) {
            $params = ['action' => 'query', 'prop' => 'revisions', 'revids' => implode('|', $chunk), 'rvprop' => 'ids|content', 'rvslots' => 'main'];
            $next = [];
            do {
                $data = $api->api('https://' . $wiki . '/w/api.php', $params + $next);
                foreach ($data['query']['pages'] ?? [] as $page) {
                    foreach ($page['revisions'] ?? [] as $r) {
                        if (isset($r['slots']['main']['content'])) $out[$r['revid']] = $r['slots']['main']['content'];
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
        // Same order as ContestRewardModel::standings(), so the top of the board is the suggested winner.
        return $this->q('SELECT cp.username, COUNT(*) AS pages, SUM(' . self::SCORE . ") AS points, SUM(p.is_new) AS new_pages
              FROM contest_pages p JOIN contests c ON c.id = p.contest_id
              JOIN contest_participants cp ON cp.contest_id = p.contest_id AND cp.member_id = p.member_id
             WHERE p.contest_id = ? AND p.decision = 'accepted' AND " . self::ELIGIBLE . '
             GROUP BY cp.member_id, cp.username ORDER BY points DESC, new_pages DESC, cp.username', [$contestId])->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Accept or reject one entry. */
    public function review(array $c, int $pageId, string $decision, string $comment, string $by, ?string $selfKey = null): void
    {
        $allowed = $selfKey === null ? ['accepted', 'rejected', 'pending'] : ['accepted', 'rejected'];
        if (!in_array($decision, $allowed, true)) throw new InvalidArgumentException('Choose Accept or Reject.');
        if ($c['status'] === 'draft') throw new InvalidArgumentException('The contest has not opened yet.');
        if ($this->q('SELECT COUNT(*) FROM contest_winners WHERE contest_id = ?', [$c['id']])->fetchColumn()) {
            throw new InvalidArgumentException('Results are published, so entries can no longer be reviewed.');
        }
        $entry = $this->q('SELECT p.member_id, p.decision, cp.username FROM contest_pages p
                  JOIN contest_participants cp ON cp.contest_id = p.contest_id AND cp.member_id = p.member_id
                 WHERE p.id = ? AND p.contest_id = ?', [$pageId, $c['id']])->fetch(PDO::FETCH_ASSOC);
        if (!$entry) throw new InvalidArgumentException('That entry no longer exists.');
        if ($selfKey !== null && $entry['decision'] !== 'pending') {
            throw new InvalidArgumentException('This entry has already been reviewed.');
        }
        if ($selfKey !== null) {
            $own = $this->isOwnEntry($entry, ['key' => $selfKey, 'username' => preg_replace('/^jury:/', '', $by)]);
        } else {
            $own = (bool) $this->q('SELECT 1 FROM contest_pages p JOIN members m ON m.member_id = p.member_id
                              WHERE p.id = ? AND LOWER(m.email) = LOWER(?)', [$pageId, $by])->fetchColumn();
        }
        if ($own && !self::isOwner()) throw new InvalidArgumentException('You cannot review your own entry.');
        $this->q('UPDATE contest_pages SET decision = ?, comment = ?, reviewed_by = ? WHERE id = ? AND contest_id = ?',
            [$decision, mb_substr(trim($comment), 0, 500) ?: null, $decision === 'pending' ? null : $by, $pageId, $c['id']]);
        AuditLog::activity('contest.review', (string) $pageId, $decision . ($own ? ' (own entry, as owner)' : ''), $by);
    }
}
