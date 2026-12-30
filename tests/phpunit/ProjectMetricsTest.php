<?php
require_once __DIR__ . '/../../models/ProjectMetricsModel.php';

class ProjectMetricsTest extends DatabaseTestCase
{
    public function testCountsEachPageOnceAcrossPeople(): void
    {
        self::$db->exec("INSERT INTO finance_projects (name, starts_on, ends_on, original_ends_on, created_by) VALUES ('P', '2026-01-01', '2026-06-30', '2026-06-30', 'f@x')");
        $project = ['id' => (int) self::$db->lastInsertId(), 'starts_on' => '2026-01-01', 'ends_on' => '2026-06-30'];
        $api = function (string $url, array $p): array {
            if (isset($p['meta'])) {
                if ($p['guiuser'] === 'Nobody') return ['query' => ['globaluserinfo' => ['missing' => true]]];
                return ['query' => ['globaluserinfo' => ['merged' => [
                    ['url' => 'https://ur.wikipedia.org', 'editcount' => 5], ['url' => 'https://meta.wikimedia.org', 'editcount' => 5]]]]];
            }
            $this->assertStringNotContainsString('meta.wikimedia', $url);
            if (strpos($url, 'translatewiki') !== false) {
                return ['query' => ['usercontribs' => [['ns' => 8, 'title' => 'MediaWiki:Ok/ur'], ['ns' => 3, 'title' => 'User talk:X']]]];
            }
            $new = $p['ucuser'] === 'Asha';
            return ['query' => ['usercontribs' => [['ns' => 0, 'title' => 'Deoband', 'new' => $new], ['ns' => 0, 'title' => 'Deoband']]]];
        };
        $m = new ProjectMetricsModel(self::$db, $api);
        $m->save($project['id'], "user:bilal\nNobody\nAsha", 'Asha', ['wikipedia' => '250', 'extra_participants' => '4', 'junk' => '1']);
        $this->assertSame(0, $m->step($project, 60));

        $r = $m->report($project);
        $this->assertSame([1, 0], $r['wikis']['wikipedia']);
        $this->assertSame([0, 1], $r['wikis']['translatewiki']);
        $this->assertSame([7, 2, 1], [$r['metrics']['participants'], $r['metrics']['editors'], $r['metrics']['organisers']]);
        $this->assertEquals(['wikipedia' => 250, 'extra_participants' => 4], array_intersect_key($m->targets($project['id']), ['wikipedia' => 1, 'extra_participants' => 1, 'junk' => 1]));
    }

    public function testEngageMembersAreCounted(): void
    {
        self::$db->exec("INSERT INTO finance_projects (name, starts_on, ends_on, original_ends_on, created_by) VALUES ('Q', '2099-01-01', '2099-06-30', '2099-06-30', 'f@x')");
        $project = ['id' => (int) self::$db->lastInsertId(), 'starts_on' => '2099-01-01', 'ends_on' => '2099-06-30'];
        $member = self::$db->prepare("INSERT INTO members (member_id, email, full_name, chapter, joined_at, expires_at) VALUES (?, ?, 'N', 'generic', ?, '2100-01-01')");
        $member->execute(['M1', 'a@x.org', '2025-01-01 10:00:00']);   // old member who edits
        $member->execute(['M2', 'b@x.org', '2026-02-01 10:00:00']);   // joined in the period, no username
        $member->execute(['M3', 'c@x.org', '2025-01-01 10:00:00']);   // old member who does not edit
        $profile = self::$db->prepare('INSERT INTO member_profile (member_id, wikimedia_username, username_key, username_verified_at) VALUES (?, ?, ?, NOW())');
        $profile->execute(['M1', 'Editor', 'editor']);
        $profile->execute(['M3', 'Quiet', 'quiet']);
        $api = function (string $url, array $p): array {
            if (isset($p['meta'])) return ['query' => ['globaluserinfo' => ['merged' => []]]];
            return ['query' => ['usercontribs' => $p['ucuser'] === 'Editor' ? [['ns' => 8, 'title' => 'MediaWiki:Ok/ur']] : []]];
        };
        $m = new ProjectMetricsModel(self::$db, $api);
        $this->expectFuture($m, $project);
        $m->setPeriod($project, '2026-01-01', '2026-06-30');
        $m->start($project);
        $this->assertSame(0, $m->step($project, 60));
        $r = $m->report($project)['metrics'];
        $this->assertSame([2, 1], [$r['participants'], $r['editors']]);
    }

    private function expectFuture(ProjectMetricsModel $m, array $project): void
    {
        try {
            $m->step($project);
            $this->fail('A future period was accepted.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('future', $e->getMessage());
        }
    }
}
