<?php
require_once dirname(__DIR__, 2) . '/models/ContestModel.php';
require_once dirname(__DIR__, 2) . '/models/ContestRewardModel.php';

final class ContestScoreTest extends DatabaseTestCase
{
    private function input(array $tiers): array
    {
        return ['name' => 'C', 'slug' => 'score-test', 'wiki' => 'ur.wikipedia.org', 'starts_at' => '2026-01-01T00:00', 'ends_at' => '2026-02-01T00:00',
            'min_new_words' => 300, 'points_new' => 3, 'min_expand_words' => 200, 'points_expand' => 1, 'tiers' => $tiers];
    }

    public function testLevelsAndReferencesDecideTheScore(): void
    {
        $m = new ContestModel(self::$db);
        $m->create($this->input(['new' => [['words' => '1000', 'score' => '8'], ['words' => '500', 'score' => '5']],
                                 'expand' => [['words' => '500', 'score' => '3'], ['words' => '', 'score' => '']]]), 'x');
        $id = (int) $m->find('score-test')['id'];
        $this->assertSame([1 => [500 => 5, 1000 => 8], 0 => [500 => 3]], $m->tiers($id));

        self::$db->exec("INSERT INTO contest_participants (contest_id,member_id,username) VALUES ($id,'A1','Asha'), ($id,'B1','Bilal')");
        self::$db->exec("INSERT INTO contest_pages (contest_id,member_id,wiki,page_id,title,is_new,words,refs,decision) VALUES
            ($id,'A1','ur.wikipedia.org',1,'a',1,499,1,'accepted'), ($id,'A1','ur.wikipedia.org',2,'b',1,1000,2,'accepted'),
            ($id,'B1','ur.wikipedia.org',3,'c',0,500,1,'accepted'), ($id,'B1','ur.wikipedia.org',4,'d',1,5000,0,'accepted'),
            ($id,'B1','ur.wikipedia.org',5,'e',0,199,1,'accepted'), ($id,'B1','ur.wikipedia.org',6,'f',0,200,NULL,'accepted')");

        $board = $m->leaderboard($id);
        $this->assertSame(['Asha', 'Bilal'], array_column($board, 'username'));
        $this->assertSame([11, 4], array_map('intval', array_column($board, 'points')));   // 3+8, and 3+1
        $standings = (new ContestRewardModel())->standings($id);
        $this->assertSame([11, 4], array_map('intval', array_column($standings, 'score')));
    }

    public function testBadLevelsAreRefused(): void
    {
        $m = new ContestModel(self::$db);
        foreach ([[['words' => '300', 'score' => '5']], [['words' => '500', 'score' => '3']], [['words' => '500', 'score' => '']],
                  [['words' => '500', 'score' => '5'], ['words' => '500', 'score' => '6']]] as $rows) {
            try {
                $m->create(['slug' => 'bad-levels'] + $this->input(['new' => $rows]), 'x');
                $this->fail('Accepted: ' . json_encode($rows));
            } catch (InvalidArgumentException $e) {
                $this->assertStringStartsWith('New pages', $e->getMessage());
            }
        }
        $this->assertNull($m->find('bad-levels'));
    }

    public function testOnlyStaffCanPutAnEntryBackToPending(): void
    {
        $m = new ContestModel(self::$db);
        $m->create(['slug' => 'undo-test'] + $this->input([]), 'x');
        $c = $m->find('undo-test');
        $id = (int) $c['id'];
        self::$db->exec("UPDATE contests SET status = 'open' WHERE id = $id");
        self::$db->exec("INSERT INTO contest_participants (contest_id,member_id,username) VALUES ($id,'A1','Asha')");
        self::$db->exec("INSERT INTO contest_pages (contest_id,member_id,wiki,page_id,title,is_new,words,refs,decision,reviewed_by)
            VALUES ($id,'A1','ur.wikipedia.org',1,'a',1,400,1,'accepted','jury:J')");
        $page = (int) self::$db->lastInsertId();
        $c = $m->find('undo-test');

        try {
            $m->review($c, $page, 'pending', '', 'jury:J', 'wm-9');
            $this->fail('A juror undid a decision.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('accepted', $this->value("SELECT decision FROM contest_pages WHERE id = $page"));
        }
        $m->review($c, $page, 'pending', '', 'org@example.org');
        $this->assertSame('pending', $this->value("SELECT decision FROM contest_pages WHERE id = $page"));
        $this->assertNull($this->value("SELECT reviewed_by FROM contest_pages WHERE id = $page"));
    }
}
