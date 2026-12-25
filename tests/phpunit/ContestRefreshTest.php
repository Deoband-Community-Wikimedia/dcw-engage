<?php
require_once dirname(__DIR__, 2) . '/models/ContestModel.php';

/** A wiki that answers from memory: titles to page IDs, one edit by the participant on each. */
final class FakeContestWiki extends WikiActivityModel
{
    public array $pages = [];

    public function api(string $url, array $params): array
    {
        if (isset($params['titles'])) {
            $id = $this->pages[$params['titles']] ?? null;
            return ['query' => ['pages' => [$id === null ? ['missing' => true]
                : ['pageid' => $id, 'ns' => 0, 'title' => $params['titles'], 'revisions' => [['revid' => $id * 10, 'parentid' => 0]]]]]];
        }
        $revs = array_map(fn($r) => ['revid' => (int) $r, 'slots' => ['main' => ['content' => 'one two three four five']]], explode('|', $params['revids']));
        return ['query' => ['pages' => [['revisions' => $revs]]]];
    }
}

final class ContestRefreshTest extends DatabaseTestCase
{
    public function testRecountsSavedEntriesAfterTheEndWithoutAddingAny(): void
    {
        $m = new ContestModel(self::$db);
        self::$db->exec("INSERT INTO contests (id,slug,name,rules,wikis,starts_at,ends_at,min_new_words,min_expand_words,points_new,points_expand,status,created_by)
            VALUES (1,'c','C','','ur.wikipedia.org',UTC_TIMESTAMP()-INTERVAL 5 DAY,UTC_TIMESTAMP()-INTERVAL 1 DAY,1,1,1,1,'open','x')");
        self::$db->exec("INSERT INTO contest_participants (contest_id,member_id,username) VALUES (1,'A1','Asha')");
        self::$db->exec("INSERT INTO contest_pages (contest_id,member_id,wiki,page_id,title,is_new,words)
            VALUES (1,'A1','ur.wikipedia.org',7,'Kept',1,1), (1,'A1','ur.wikipedia.org',8,'Gone',1,1), (1,'A1','ur.wikipedia.org',9,'Moved',1,1)");

        $wiki = new FakeContestWiki(self::$db);
        $wiki->pages = ['Kept' => 7, 'Moved' => 99];
        $r = $m->refresh($m->findById(1), ['member_id' => 'A1', 'username' => 'Asha'], $wiki);

        $this->assertSame(1, $r['checked']);
        $this->assertCount(2, $r['failed']);
        $this->assertSame(5, (int) $this->value("SELECT words FROM contest_pages WHERE page_id = 7"));
        $this->assertSame(1, (int) $this->value("SELECT words FROM contest_pages WHERE page_id = 9"));
        $this->assertSame(3, (int) $this->value("SELECT COUNT(*) FROM contest_pages"));
    }
}
