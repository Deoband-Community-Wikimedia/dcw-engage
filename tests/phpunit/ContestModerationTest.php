<?php
require_once dirname(__DIR__, 2) . '/models/ContestModel.php';
require_once dirname(__DIR__, 2) . '/models/ContestRewardModel.php';

final class ContestModerationTest extends DatabaseTestCase
{
    private ContestModel $m;

    protected function setUp(): void
    {
        parent::setUp();
        self::$db->exec('DELETE FROM contests');   // cascades to participants, entries, blocks and messages
        $this->m = new ContestModel(self::$db);
    }

    private function contest(string $slug): array
    {
        $this->m->create(['name' => $slug, 'slug' => $slug, 'wiki' => 'ur.wikipedia.org', 'starts_at' => '2026-01-01T00:00', 'ends_at' => '2099-02-01T00:00',
            'min_new_words' => 100, 'points_new' => 3, 'min_expand_words' => 100, 'points_expand' => 1], 'x@example.org');
        $id = (int) $this->m->find($slug)['id'];
        self::$db->exec("UPDATE contests SET status = 'open' WHERE id = $id");
        self::$db->exec("INSERT INTO contest_participants (contest_id,member_id,username) VALUES ($id,'A1','Asha'), ($id,'B1','Bilal')");
        self::$db->exec("INSERT INTO contest_pages (contest_id,member_id,wiki,page_id,title,is_new,words,refs,decision) VALUES
            ($id,'A1','ur.wikipedia.org',1,'a',1,500,1,'accepted'), ($id,'B1','ur.wikipedia.org',2,'b',1,500,1,'accepted')");
        return $this->m->find($slug);
    }

    private function board(array $c): array { return array_column($this->m->leaderboard((int) $c['id']), 'username'); }

    private function refused(callable $work): void
    {
        try { $work(); } catch (InvalidArgumentException $e) { $this->addToAssertionCount(1); return; }
        $this->fail('Should have been refused.');
    }

    public function testADisallowedParticipantStopsCountingUntilAllowedAgain(): void
    {
        $c = $this->contest('one');
        $other = $this->contest('two');
        $mod = new ContestModeration(self::$db);
        $this->refused(fn() => $mod->block($c, 'B1', '', false, 'jury:J', false));
        $this->refused(fn() => $mod->block($c, 'B1', 'why', true, 'jury:J', false));   // every contest: organisers only
        $mod->block($c, 'B1', 'machine text', false, 'jury:J', false);

        $this->assertSame(['Asha'], $this->board($c));
        $this->assertSame(['Asha', 'Bilal'], $this->board($other));
        $this->assertCount(1, (new ContestRewardModel())->standings((int) $c['id']));
        $this->refused(fn() => $this->m->join($c, 'B1', 'Bilal'));
        $this->refused(fn() => $this->m->join($c, 'wm-9', 'Bilal'));   // same account under another key

        $mod->lift($c, (int) $mod->blocked($c)[0]['id'], 'jury:J', false);
        $this->assertSame(['Asha', 'Bilal'], $this->board($c));
    }

    public function testOnlyOrganisersCoverEveryContestAndLiftIt(): void
    {
        $c = $this->contest('one');
        $other = $this->contest('two');
        $mod = new ContestModeration(self::$db);
        $mod->block($c, 'B1', 'repeated', true, 'o@example.org', true);
        $this->assertSame(['Asha'], $this->board($other));
        $this->refused(fn() => $mod->lift($c, (int) $mod->blocked($c)[0]['id'], 'jury:J', false));
    }

    public function testQuestionsAreSentWithoutShowingTheAddressAndAreLimited(): void
    {
        $c = $this->contest('one');
        self::$db->exec("UPDATE contest_participants SET member_id = 'wm-5' WHERE member_id = 'B1'");
        $sent = [];
        $mod = new ContestModeration(self::$db, function (...$a) use (&$sent) { $sent[] = $a; return true; });
        $this->refused(fn() => $mod->send($c, 'wm-5', 'Hello', 'Question', 'jury:J', false));   // no address kept
        (new ContestClaim())->rememberEmail((int) $c['id'], 'wm-5', 'b@example.org');
        for ($i = 0; $i < ContestModeration::DAILY_LIMIT; $i++) $mod->send($c, 'wm-5', "Sources\n$i", 'Which book?', 'jury:J', false);
        $this->refused(fn() => $mod->send($c, 'wm-5', 'Again', 'x', 'jury:J', false));
        $this->assertSame('b@example.org', $sent[0][0]);
        $this->assertSame('Sources 0', $sent[0][3]);
        $this->assertCount(3, $mod->messages($c, 'wm-5'));
        $this->assertStringNotContainsString('b@example.org', json_encode($mod->messages($c, 'wm-5')));
    }
}
