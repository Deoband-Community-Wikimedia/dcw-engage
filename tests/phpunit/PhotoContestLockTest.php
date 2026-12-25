<?php
require_once dirname(__DIR__, 2) . '/models/PhotoContestModel.php';

final class PhotoContestLockTest extends DatabaseTestCase
{
    public function testJuryAndRulesChangeAfterClosingButNotAfterPublishing(): void
    {
        self::$db->exec("INSERT INTO contests (id,slug,name,rules,wikis,starts_at,ends_at,min_new_words,min_expand_words,points_new,points_expand,status,created_by,type)
            VALUES (1,'p','P','Old','',UTC_TIMESTAMP()-INTERVAL 5 DAY,UTC_TIMESTAMP()-INTERVAL 1 DAY,0,0,0,0,'closed','x','photo')");
        $m = new PhotoContestModel(self::$db);
        $c = ['id' => 1, 'slug' => 'p'];

        $m->saveJuryAndRules($c, "Juror one\nJuror two", 'New', 'x');
        $this->assertSame('New', $this->value('SELECT rules FROM contests WHERE id = 1'));

        self::$db->exec("INSERT INTO contest_winners (contest_id,position,label,member_id,username,amount_paise,prize_type,points,status)
            VALUES (1,1,'First','wm-1','Z',0,'none',0,'no_payment')");
        try {
            $m->saveJuryAndRules($c, 'Someone else', 'Changed', 'x');
            $this->fail('Published results must lock the jury and rules.');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('New', $this->value('SELECT rules FROM contests WHERE id = 1'));
        }
    }
}
