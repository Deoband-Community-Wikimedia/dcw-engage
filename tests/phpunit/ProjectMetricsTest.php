<?php
require_once __DIR__ . '/../../models/ProjectMetricsModel.php';

class ProjectMetricsTest extends DatabaseTestCase
{
    private function project(string $from, string $to): array
    {
        self::$db->prepare("INSERT INTO finance_projects (name, starts_on, ends_on, original_ends_on, created_by) VALUES ('P', ?, ?, ?, 'f@x')")->execute([$from, $to, $to]);
        return ['id' => (int) self::$db->lastInsertId(), 'starts_on' => $from, 'ends_on' => $to];
    }

    private static function wiki(array $contribs): callable
    {
        return function (string $url, array $p) use ($contribs): array {
            if (strpos($url, 'translatewiki') !== false) throw new LogicException('translatewiki.net must not be read');
            if (isset($p['meta'])) {
                if ($p['guiuser'] === 'Nobody') return ['query' => ['globaluserinfo' => ['missing' => true]]];
                return ['query' => ['globaluserinfo' => ['merged' => [
                    ['url' => 'https://en.wikipedia.org', 'editcount' => 5], ['url' => 'https://commons.wikimedia.org', 'editcount' => 5]]]]];
            }
            return ['query' => ['usercontribs' => $contribs[$p['ucuser']][parse_url($url, PHP_URL_HOST)] ?? []]];
        };
    }

    public function testCountsContentEditsAndUploadsOnly(): void
    {
        $project = $this->project('2026-01-01', '2026-06-30');
        $m = new ProjectMetricsModel(self::$db, self::wiki([
            'Asha' => ['en.wikipedia.org' => [['ns' => 0, 'title' => 'Deoband', 'new' => true]],
                       'commons.wikimedia.org' => [['ns' => 6, 'title' => 'File:A.jpg', 'new' => true], ['ns' => 6, 'title' => 'File:Old.jpg']]],
            'Bilal' => ['en.wikipedia.org' => [['ns' => 0, 'title' => 'Deoband'], ['ns' => 3, 'title' => 'User talk:X']]],
            'Talker' => ['en.wikipedia.org' => [['ns' => 1, 'title' => 'Talk:Deoband']]],
        ]));
        $m->save($project['id'], "user:bilal\nTalker\nNobody", 'Asha', ['wikipedia' => '250', 'extra_participants' => '4', 'manual_translatewiki' => '40', 'junk' => '1']);
        $this->assertSame(0, $m->step($project, 60));

        $r = $m->report($project);
        $this->assertSame([1, 0], $r['wikis']['wikipedia']);
        $this->assertSame([1, 0], $r['wikis']['commons']);
        $this->assertSame([8, 2, 1, 40], [$r['metrics']['participants'], $r['metrics']['editors'], $r['metrics']['organisers'], $r['metrics']['translatewiki']]);
    }

    public function testMembersCountOnlyWhenTheyEdit(): void
    {
        $project = $this->project('2099-01-01', '2099-06-30');
        $member = self::$db->prepare("INSERT INTO members (member_id, email, full_name, chapter, joined_at, expires_at) VALUES (?, ?, 'N', 'generic', ?, '2100-01-01')");
        $member->execute(['M1', 'a@x.org', '2025-01-01 10:00:00']);
        $member->execute(['M2', 'b@x.org', '2026-02-01 10:00:00']);
        $profile = self::$db->prepare('INSERT INTO member_profile (member_id, wikimedia_username, username_key, username_verified_at) VALUES (?, ?, ?, NOW())');
        $profile->execute(['M1', 'Editor', 'editor']);
        $profile->execute(['M2', 'Quiet', 'quiet']);
        $m = new ProjectMetricsModel(self::$db, self::wiki(['Editor' => ['en.wikipedia.org' => [['ns' => 0, 'title' => 'X']]]]));
        try {
            $m->step($project);
            $this->fail('A future period was accepted.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('future', $e->getMessage());
        }
        $m->setPeriod($project, '2026-01-01', '2026-06-30');
        $m->start($project);
        $this->assertSame(0, $m->step($project, 60));
        $r = $m->report($project)['metrics'];
        $this->assertSame([1, 1], [$r['participants'], $r['editors']]);
    }

    public function testLeftOutNamesAreNotReadOrCounted(): void
    {
        $project = $this->project('2026-01-01', '2026-06-30');
        $page = fn(string $title) => ['en.wikipedia.org' => [['ns' => 0, 'title' => $title, 'new' => true]]];
        $m = new ProjectMetricsModel(self::$db, self::wiki(['Busy' => $page('Unrelated'), 'Asha' => $page('Related'), 'Lead' => $page('Elsewhere')]));
        $m->save($project['id'], "Asha\nBusy", '', []);
        $m->step($project, 60);
        $this->assertSame(2, $m->report($project)['metrics']['wikipedia']);

        // Takes effect at once; an organiser stays an organiser while their edits are left out.
        $m->save($project['id'], "Asha", 'Lead', [], "Busy\nLead");
        $this->assertSame(0, $m->pending($project['id']));
        $r = $m->report($project)['metrics'];
        $this->assertSame([1, 1, 1], [$r['wikipedia'], $r['editors'], $r['organisers']]);

        $m->start($project);
        $m->step($project, 60);
        $this->assertSame(1, $m->report($project)['metrics']['wikipedia']);
        $this->assertContains('Busy', array_column($m->people($project['id']), 'username'));   // still left out after a fetch
        $this->assertSame(3, $m->report($project)['metrics']['participants']);   // Asha, Lead, and Busy who is only left out
    }

    public function testContestEntriesFromNonMembersCount(): void
    {
        $project = $this->project('2031-01-01', '2031-06-30');
        self::$db->exec("INSERT INTO contests (slug, name, rules, wikis, starts_at, ends_at, min_new_words, min_expand_words, points_new, points_expand, created_by)
            VALUES ('c31', 'C', 'r', 'ur.wikipedia.org', '2031-02-01', '2031-03-01', 1, 1, 1, 1, 'o@x')");
        $contest = (int) self::$db->lastInsertId();
        foreach (['guest', 'other'] as $key) self::$db->exec("INSERT INTO contest_participants (contest_id, member_id, username) VALUES ($contest, '$key', 'Guest_$key')");
        self::$db->exec("INSERT INTO contest_pages (contest_id, member_id, wiki, page_id, title, is_new, words, decision) VALUES
            ($contest, 'guest', 'ur.wikipedia.org', 1, 'New page', 1, 500, 'accepted'),
            ($contest, 'guest', 'ur.wikipedia.org', 2, 'Older page', 0, 500, 'pending'),
            ($contest, 'other', 'ur.wikipedia.org', 3, 'Refused', 1, 500, 'rejected')");
        self::$db->exec("INSERT INTO contest_photos (contest_id, page_id, title, uploader, uploaded_at, bytes, width, height, thumb_url, page_url, flag, decision) VALUES
            ($contest, 10, 'File:Good.jpg', 'Snapper', '2031-02-10', 1, 1, 1, 't', 'p', NULL, 'auto'),
            ($contest, 11, 'File:Flagged.jpg', 'Flagged', '2031-02-10', 1, 1, 1, 't', 'p', 'small', 'auto')");

        $r = (new ProjectMetricsModel(self::$db, self::wiki([])))->report($project);
        $this->assertSame([1, 1], $r['wikis']['wikipedia']);
        $this->assertSame([1, 0], $r['wikis']['commons']);
        $this->assertSame([2, 2, 2], [$r['metrics']['participants'], $r['metrics']['editors'], $r['contestants']]);
    }

    public function testReconnectsAfterTheDatabaseDropsTheConnection(): void
    {
        $project = $this->project('2026-01-01', '2026-06-30');
        $connect = fn() => new PDO(sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', getenv('ENGAGE_TEST_DB_HOST') ?: '127.0.0.1', getenv('ENGAGE_TEST_DB_NAME')),
            getenv('ENGAGE_TEST_DB_USER') ?: 'root', (string) getenv('ENGAGE_TEST_DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $own = $connect();
        $api = function () use ($own): array {
            self::$db->exec('KILL ' . (int) $own->query('SELECT CONNECTION_ID()')->fetchColumn());   // as an idle limit would
            throw new RuntimeException('API request to meta failed (HTTP 429)');
        };
        $m = new ProjectMetricsModel($own, $api, $connect);
        $m->save($project['id'], 'Asha', '', []);
        $this->assertSame(0, $m->step($project, 60));
        $this->assertSame('Wikimedia could not be reached', $m->people($project['id'])[0]['error']);
    }
}
