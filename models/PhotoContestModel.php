<?php
require_once __DIR__ . '/ContestModel.php';
require_once __DIR__ . '/WikiActivityModel.php';

/** Photo contests: import from a Commons category, then screen by file size and upload time. */
class PhotoContestModel
{
    private PDO $db;
    public function __construct(?PDO $db = null) { $this->db = $db ?? DB::getInstance()->getConnection(); }

    private function q(string $sql, array $args = []): PDOStatement
    {
        $st = $this->db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    public function all(): array
    {
        return $this->q('SELECT c.*, s.category, s.min_bytes FROM contests c JOIN photo_contest_settings s ON s.contest_id = c.id ORDER BY c.starts_at DESC')->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Creates a draft. Dates are typed in IST and stored in UTC. */
    public function create(array $in, string $by): int
    {
        $name = trim((string) ($in['name'] ?? ''));
        $slug = trim((string) ($in['slug'] ?? ''));
        $cat  = rawurldecode(trim((string) ($in['category'] ?? '')));
        $cat  = trim(str_replace('_', ' ', preg_replace('#^.*?Category:#i', '', $cat)));
        $mb   = (float) ($in['min_mb'] ?? 2);
        $utc  = function (string $v): ?string {
            $d = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $v, new DateTimeZone('Asia/Kolkata'));
            return $d ? $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s') : null;
        };
        $start = $utc((string) ($in['starts_at'] ?? ''));
        $end = $utc((string) ($in['ends_at'] ?? ''));
        if ($end) $end = substr($end, 0, 17) . '59';
        if ($name === '' || mb_strlen($name) > 160 || !preg_match('/^[a-z0-9-]{3,60}$/', $slug)) throw new InvalidArgumentException('Enter a name and a slug (a-z, 0-9, hyphens).');
        if ($cat === '' || mb_strlen($cat) > 255) throw new InvalidArgumentException('Enter the Commons category.');
        if (!$start || !$end || $end <= $start) throw new InvalidArgumentException('The end must be after the start.');
        if ($mb < 0 || $mb > 100) throw new InvalidArgumentException('Minimum size must be 0 to 100 MB.');
        if ($this->q('SELECT 1 FROM contests WHERE slug = ?', [$slug])->fetchColumn()) throw new InvalidArgumentException('That slug is already used.');

        $this->db->beginTransaction();
        $this->q("INSERT INTO contests (slug, name, rules, wikis, starts_at, ends_at, min_new_words, min_expand_words, points_new, points_expand, created_by, type)
                  VALUES (?,?,'','commons.wikimedia.org',?,?,0,0,0,0,?,'photo')", [$slug, $name, $start, $end, $by]);
        $id = (int) $this->db->lastInsertId();
        $this->q('INSERT INTO photo_contest_settings (contest_id, category, min_bytes) VALUES (?,?,?)', [$id, $cat, (int) round($mb * 1000000)]);
        $this->db->commit();
        AuditLog::activity('contest.created', $slug, $name, $by);
        return $id;
    }

    /**
     * One file's history (any order) as a row: the version standing at the deadline is the one judged.
     * $start / $end are UTC 'Y-m-d H:i:s'.
     */
    public static function screen(array $versions, string $start, string $end, int $minBytes): array
    {
        $utc = fn($t) => gmdate('Y-m-d H:i:s', strtotime($t));
        usort($versions, fn($a, $b) => strcmp($a['timestamp'], $b['timestamp']));
        $first = $versions[0];
        $judged = null;
        foreach ($versions as $v) if ($utc($v['timestamp']) <= $end) $judged = $v;
        $flags = [];
        if (!$judged) $flags[] = 'Uploaded after the deadline';
        elseif ($utc($first['timestamp']) < $start) $flags[] = 'Uploaded before the contest';
        $judged ??= end($versions);
        if (($judged['size'] ?? 0) < $minBytes) $flags[] = 'Below minimum size';
        return [
            'uploader' => $first['user'] ?? '(hidden)', 'uploaded_at' => $utc($first['timestamp']),
            'bytes' => (int) ($judged['size'] ?? 0), 'width' => (int) ($judged['width'] ?? 0), 'height' => (int) ($judged['height'] ?? 0),
            'thumb_url' => $judged['thumburl'] ?? '', 'page_url' => $judged['descriptionurl'] ?? '',
            'flag' => $flags ? implode(', ', $flags) : null,
        ];
    }

    /** Reads the category (direct files only, not subcategories). Safe to run again. */
    public function import(array $c): int
    {
        $api = new WikiActivityModel($this->db);
        $api->interactive = true;
        $params = ['action' => 'query', 'generator' => 'categorymembers', 'gcmtitle' => 'Category:' . $c['category'], 'gcmtype' => 'file', 'gcmlimit' => 50,
            'prop' => 'imageinfo', 'iiprop' => 'timestamp|user|size|url|mediatype|extmetadata', 'iiextmetadatafilter' => 'LicenseShortName', 'iiurlwidth' => 1280, 'iilimit' => 'max'];
        $files = []; $next = [];
        do {
            $data = $api->api('https://commons.wikimedia.org/w/api.php', $params + $next);
            foreach ($data['query']['pages'] ?? [] as $p) {
                $files[$p['pageid']]['title'] = $p['title'];
                foreach ($p['imageinfo'] ?? [] as $v) $files[$p['pageid']]['versions'][$v['timestamp']] = $v;
            }
            $next = $data['continue'] ?? [];
        } while ($next);
        $files = array_filter($files, fn($f) => !empty($f['versions']) && in_array(reset($f['versions'])['mediatype'] ?? '', ['BITMAP', 'DRAWING'], true));
        if ($this->rounds((int) $c['id'])) throw new InvalidArgumentException('Judging has started, so the image list is locked.');
        // An empty answer is more likely a typo or an outage than an emptied category: change nothing.
        if (!$files) throw new InvalidArgumentException('No images found in that category.');

        $this->db->beginTransaction();
        foreach ($files as $pageId => $f) {
            $r = self::screen(array_values($f['versions']), $c['starts_at'], $c['ends_at'], (int) $c['min_bytes']);
            // An organiser's decision is dropped if the judged file changed. MySQL applies these left to right.
            $this->q('INSERT INTO contest_photos (contest_id, page_id, title, uploader, uploaded_at, bytes, width, height, thumb_url, page_url, flag)
                      VALUES (?,?,?,?,?,?,?,?,?,?,?)
                      ON DUPLICATE KEY UPDATE decision = IF(bytes = VALUES(bytes), decision, \'auto\'), title = VALUES(title), bytes = VALUES(bytes),
                      width = VALUES(width), height = VALUES(height), thumb_url = VALUES(thumb_url), page_url = VALUES(page_url), flag = VALUES(flag)',
                [$c['id'], $pageId, mb_substr($f['title'], 0, 255), $r['uploader'], $r['uploaded_at'], $r['bytes'], $r['width'], $r['height'], $r['thumb_url'], $r['page_url'], $r['flag']]);
            $licence = null;
            foreach ($f['versions'] as $v) $licence = $v['extmetadata']['LicenseShortName']['value'] ?? $licence;
            $this->q('UPDATE contest_photos SET licence = ? WHERE contest_id = ? AND page_id = ?', [$licence ? mb_substr(strip_tags($licence), 0, 80) : null, $c['id'], $pageId]);
        }
        $in = implode(',', array_fill(0, count($files), '?'));
        $this->q("DELETE FROM contest_photos WHERE contest_id = ? AND page_id NOT IN ($in)", [$c['id'], ...array_keys($files)]);
        $this->db->commit();
        return count($files);
    }

    public function photos(int $id): array
    {
        return $this->q('SELECT * FROM contest_photos WHERE contest_id = ? ORDER BY uploaded_at, id', [$id])->fetchAll(PDO::FETCH_ASSOC);
    }

    /** 'flagged' waits for the organiser, 'out' is confirmed removed, 'in' goes to the jury. */
    public static function bucket(array $p): string
    {
        if ($p['decision'] === 'removed') return 'out';
        return $p['flag'] !== null && $p['decision'] === 'auto' ? 'flagged' : 'in';
    }

    public function decide(int $contestId, int $photoId, string $decision, string $by): void
    {
        if (!in_array($decision, ['removed', 'kept'], true)) return;
        if ($this->rounds($contestId)) throw new InvalidArgumentException('Judging has started, so the image list is locked.');
        $this->q('UPDATE contest_photos SET decision = ?, decided_by = ? WHERE id = ? AND contest_id = ?', [$decision, $by, $photoId, $contestId]);
        AuditLog::activity('contest.photo', (string) $photoId, $decision, $by);
    }

    public function removeAllFlagged(int $contestId, string $by): void
    {
        if ($this->rounds($contestId)) throw new InvalidArgumentException('Judging has started, so the image list is locked.');
        $n = $this->q("UPDATE contest_photos SET decision = 'removed', decided_by = ? WHERE contest_id = ? AND decision = 'auto' AND flag IS NOT NULL", [$by, $contestId])->rowCount();
        AuditLog::activity('contest.photo', (string) $contestId, "removed all flagged ($n)", $by);
    }

    /**
     * The jury list and the rules. They can change while judging runs, also after the contest is closed (to
     * replace a juror, say), but not once the results are published.
     */
    public function saveJuryAndRules(array $c, string $jurorList, string $rules, string $by, ?string $wikiPage = null): void
    {
        if ($this->q('SELECT COUNT(*) FROM contest_winners WHERE contest_id = ?', [$c['id']])->fetchColumn()) {
            throw new InvalidArgumentException('Results are published, so the jury and rules are locked.');
        }
        $jurors = implode("\n", ContestModel::jurorList($jurorList));
        if (mb_strlen($jurors) > 1000) throw new InvalidArgumentException('The jury list is too long.');
        $page = $wikiPage === null ? null : ContestModel::wikiPageTitle($wikiPage);   // checked before anything is saved
        $this->q('UPDATE contests SET jurors = ?, rules = ? WHERE id = ?', [$jurors, trim($rules), $c['id']]);
        if ($page !== null) $this->q('UPDATE contests SET wiki_page = ? WHERE id = ?', [$page, $c['id']]);
        AuditLog::activity('contest.updated', $c['slug'], 'jury and rules', $by);
    }

    // ---- Jury rounds ----

    public function rounds(int $contestId): array
    {
        return $this->q('SELECT * FROM photo_rounds WHERE contest_id = ? ORDER BY id', [$contestId])->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Photos in a round with their scores, best first. */
    public function entries(int $roundId): array
    {
        return $this->q('SELECT p.*, e.score, e.advanced FROM photo_round_entries e JOIN contest_photos p ON p.id = e.photo_id
                          WHERE e.round_id = ? ORDER BY e.score DESC, p.id', [$roundId])->fetchAll(PDO::FETCH_ASSOC);
    }

    public function startRound(array $c, string $type, int $advance, string $by): void
    {
        $id = (int) $c['id'];
        if (!in_array($type, ['yesno', 'rating', 'ranking'], true)) throw new InvalidArgumentException('Choose a round type.');
        if (strtotime($c['ends_at'] . ' UTC') > time()) throw new InvalidArgumentException('Rounds can start after the deadline.');
        if (!ContestModel::jurorList($c['jurors'])) throw new InvalidArgumentException('Add at least one juror.');
        if ($type !== 'ranking' && $advance < 1) throw new InvalidArgumentException('Enter how many images go through.');
        $rounds = $this->rounds($id);
        $last = $rounds ? end($rounds) : null;
        if ($last && $last['status'] === 'open') throw new InvalidArgumentException('Close the current round first.');
        if ($last && $last['type'] === 'ranking') throw new InvalidArgumentException('The final round is done.');
        if ($last) {
            $ids = array_column(array_filter($this->entries((int) $last['id']), fn($e) => $e['advanced']), 'id');
        } else {
            $photos = $this->photos($id);
            foreach ($photos as $p) if (self::bucket($p) === 'flagged') throw new InvalidArgumentException('Decide every flagged image first.');
            $ids = array_column(array_filter($photos, fn($p) => self::bucket($p) === 'in'), 'id');
        }
        if (!$ids) throw new InvalidArgumentException('There are no images to judge.');
        $this->db->beginTransaction();
        $this->q('INSERT INTO photo_rounds (contest_id, type, advance) VALUES (?,?,?)', [$id, $type, $type === 'ranking' ? 0 : $advance]);
        $round = (int) $this->db->lastInsertId();
        foreach ($ids as $photo) $this->q('INSERT INTO photo_round_entries (round_id, photo_id) VALUES (?,?)', [$round, $photo]);
        $this->db->commit();
        AuditLog::activity('contest.round', $c['slug'], "started $type round, " . count($ids) . ' images', $by);
    }

    /** This juror's votes in a round: [photo id => value]. */
    public function votes(int $roundId, string $juror): array
    {
        return $this->q('SELECT photo_id, value FROM photo_votes WHERE round_id = ? AND juror = ?', [$roundId, ContestModel::userKey($juror)])->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** What a juror may judge: everything in the round except their own uploads. */
    public function ballot(int $roundId, string $juror): array
    {
        $key = ContestModel::userKey($juror);
        $list = array_filter($this->entries($roundId), fn($e) => ContestModel::userKey($e['uploader']) !== $key);
        usort($list, fn($a, $b) => strcmp(md5($key . $a['id']), md5($key . $b['id'])));   // a stable order, different for each juror
        return $list;
    }

    private function openRound(array $c): array
    {
        $rounds = $this->rounds((int) $c['id']);
        $r = $rounds ? end($rounds) : null;
        if (!$r || $r['status'] !== 'open') throw new InvalidArgumentException('No round is open.');
        return $r;
    }

    /** One keep/drop or 1-5 vote. $roundId is the round the juror was looking at. */
    public function vote(array $c, int $roundId, int $photoId, int $value, string $juror): void
    {
        $r = $this->openRound($c);
        if ((int) $r['id'] !== $roundId) throw new InvalidArgumentException('That round has closed.');
        $ok = $r['type'] === 'yesno' ? ($value === 0 || $value === 1) : ($r['type'] === 'rating' && $value >= 1 && $value <= 5);
        if (!$ok || !in_array($photoId, array_map('intval', array_column($this->ballot($roundId, $juror), 'id')), true)) {
            throw new InvalidArgumentException('That vote is not valid.');
        }
        $this->q('INSERT INTO photo_votes (round_id, photo_id, juror, value) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE value = VALUES(value)',
            [$roundId, $photoId, ContestModel::userKey($juror), $value]);
    }

    /** The final: places 1 to 6 (or fewer), each used once. $places = [photo id => place, 0 = none]. */
    public function rank(array $c, int $roundId, array $places, string $juror): void
    {
        $r = $this->openRound($c);
        if ((int) $r['id'] !== $roundId || $r['type'] !== 'ranking') throw new InvalidArgumentException('That round has closed.');
        $allowed = array_map('intval', array_column($this->ballot($roundId, $juror), 'id'));
        $places = array_filter(array_map('intval', $places));
        $need = min(6, count($allowed));
        $got = array_values($places);
        sort($got);
        if ($got !== range(1, $need) || array_diff(array_keys($places), $allowed)) throw new InvalidArgumentException("Give places 1 to $need, each to one image.");
        $key = ContestModel::userKey($juror);
        $this->db->beginTransaction();
        $this->q('DELETE FROM photo_votes WHERE round_id = ? AND juror = ?', [$roundId, $key]);
        foreach ($places as $photo => $place) $this->q('INSERT INTO photo_votes (round_id, photo_id, juror, value) VALUES (?,?,?,?)', [$roundId, $photo, $key, $place]);
        $this->db->commit();
    }

    /** Ids that go through: the top $n, plus anything tied with the last of them. $scores = [id => score]. */
    public static function cut(array $scores, int $n): array
    {
        if (!$scores) return [];
        $sorted = array_values($scores);
        rsort($sorted);
        $min = $sorted[min($n, count($sorted)) - 1];
        return array_keys(array_filter($scores, fn($s) => $s >= $min));
    }

    public function closeRound(array $c, string $by): void
    {
        $r = $this->openRound($c);
        $rid = (int) $r['id'];
        $votes = [];
        $jurors = [];
        foreach ($this->q('SELECT * FROM photo_votes WHERE round_id = ?', [$rid]) as $v) {
            $votes[$v['photo_id']][] = (int) $v['value'];
            $jurors[$v['juror']] = true;
        }
        if (!$jurors) throw new InvalidArgumentException('Nobody has voted yet.');
        $scores = [];
        foreach ($this->entries($rid) as $e) {
            $v = $votes[$e['id']] ?? [];
            if ($r['type'] === 'ranking') {
                // 1st = 6 points ... 6th = 1, averaged over the ballots of jurors who could rank this image.
                $voters = count($jurors) - (isset($jurors[ContestModel::userKey($e['uploader'])]) ? 1 : 0);
                $scores[$e['id']] = $voters ? array_sum(array_map(fn($p) => 7 - $p, $v)) / $voters : 0;
            } else {
                if (!$v) throw new InvalidArgumentException('Some images have no votes yet.');
                $scores[$e['id']] = array_sum($v) / count($v);
            }
        }
        $through = $r['type'] === 'ranking' ? array_keys($scores) : self::cut($scores, (int) $r['advance']);
        $this->db->beginTransaction();
        foreach ($scores as $photo => $s) {
            $this->q('UPDATE photo_round_entries SET score = ?, advanced = ? WHERE round_id = ? AND photo_id = ?', [round($s, 3), (int) in_array($photo, $through), $rid, $photo]);
        }
        $this->q("UPDATE photo_rounds SET status = 'closed' WHERE id = ?", [$rid]);
        $this->db->commit();
        AuditLog::activity('contest.round', $c['slug'], 'closed ' . $r['type'] . ' round', $by);
    }

    public function reopenRound(array $c, string $by): void
    {
        $rounds = $this->rounds((int) $c['id']);
        if (!$rounds || end($rounds)['status'] !== 'closed') throw new InvalidArgumentException('There is no closed round to reopen.');
        if ($this->q('SELECT COUNT(*) FROM contest_winners WHERE contest_id = ?', [$c['id']])->fetchColumn()) throw new InvalidArgumentException('Results are published.');
        $this->q("UPDATE photo_rounds SET status = 'open' WHERE id = ?", [end($rounds)['id']]);
        AuditLog::activity('contest.round', $c['slug'], 'reopened a round', $by);
    }

    // ---- Results ----

    /** The finished final's images, best first, or [] while it is not finished. */
    public function finalists(int $contestId): array
    {
        $rounds = $this->rounds($contestId);
        $r = $rounds ? end($rounds) : null;
        return $r && $r['type'] === 'ranking' && $r['status'] === 'closed' ? $this->entries((int) $r['id']) : [];
    }

    /** Suggested winners: [position => photo id]. One prize per person, so later images move up. */
    public static function suggest(array $finalists, array $positions): array
    {
        $seen = [];
        $out = [];
        foreach ($finalists as $p) {
            $who = ContestModel::userKey($p['uploader']);
            if (!$positions) break;
            if (isset($seen[$who])) continue;
            $seen[$who] = true;
            $out[array_shift($positions)] = (int) $p['id'];
        }
        return $out;
    }

    /** Member ID for a verified member, otherwise wm-<global account id>, matching contest sign-in. */
    private function keyFor(string $username): string
    {
        require_once __DIR__ . '/MemberProfileModel.php';
        $id = $this->q('SELECT member_id FROM member_profile WHERE username_key = ? AND username_verified_at IS NOT NULL', [MemberProfileModel::usernameKey($username)])->fetchColumn();
        if ($id) return (string) $id;
        $api = new WikiActivityModel($this->db);
        $api->interactive = true;
        $d = $api->api('https://meta.wikimedia.org/w/api.php', ['action' => 'query', 'meta' => 'globaluserinfo', 'guiuser' => $username]);
        $gid = (int) ($d['query']['globaluserinfo']['id'] ?? 0);
        if (!$gid) throw new InvalidArgumentException('No Wikimedia account found for ' . $username . '.');
        return 'wm-' . $gid;
    }

    /** $picks = [position => photo id], as confirmed by the organiser. */
    public function publish(array $c, array $picks, string $by, bool $isOwner): void
    {
        require_once __DIR__ . '/ContestRewardModel.php';
        $final = array_column($this->finalists((int) $c['id']), null, 'id');
        if (!$final) throw new InvalidArgumentException('Finish the ranking round first.');
        $winners = [];
        $people = [];
        foreach (array_filter($picks) as $pos => $photo) {
            $p = $final[(int) $photo] ?? null;
            if (!$p) throw new InvalidArgumentException('Invalid winner.');
            $who = ContestModel::userKey($p['uploader']);
            if (isset($people[$who])) throw new InvalidArgumentException('Each person can win one prize.');
            $people[$who] = true;
            $winners[(int) $pos] = ['member_id' => $this->keyFor($p['uploader']), 'username' => $p['uploader'], 'photo_id' => (int) $p['id']];
        }
        (new ContestRewardModel())->award($c, $winners, $by, $isOwner);
    }

    public function results(int $contestId): array
    {
        return $this->q('SELECT w.*, p.title, p.thumb_url, p.page_url, p.licence FROM contest_winners w JOIN contest_photos p ON p.id = w.photo_id
                          WHERE w.contest_id = ? ORDER BY w.position', [$contestId])->fetchAll(PDO::FETCH_ASSOC);
    }
}
