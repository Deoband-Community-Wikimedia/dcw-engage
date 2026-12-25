<?php
require_once dirname(__DIR__, 2) . '/models/ContestModel.php';

/** One article: the participant makes two edits back to back. */
final class ImprovedArticleWiki extends WikiActivityModel
{
    public array $texts = [];

    public function api(string $url, array $params): array
    {
        if (isset($params['titles'])) {
            return ['query' => ['pages' => [['pageid' => 7, 'ns' => 0, 'title' => 'Town',
                'revisions' => [['revid' => 2, 'parentid' => 1], ['revid' => 3, 'parentid' => 2]]]]]];
        }
        $revs = array_map(fn($r) => ['revid' => (int) $r, 'slots' => ['main' => ['content' => $this->texts[(int) $r]]]], explode('|', $params['revids']));
        return ['query' => ['pages' => [['revisions' => $revs]]]];
    }
}

final class ContestWordsTest extends DatabaseTestCase
{
    public function testAnImprovedButShorterArticleCounts(): void
    {
        self::$db->exec("INSERT INTO contests (id,slug,name,rules,wikis,starts_at,ends_at,min_new_words,min_expand_words,points_new,points_expand,status,created_by)
            VALUES (1,'c','C','','ur.wikipedia.org',UTC_TIMESTAMP()-INTERVAL 5 DAY,UTC_TIMESTAMP()+INTERVAL 1 DAY,1,1,1,1,'open','x')");
        self::$db->exec("INSERT INTO contest_participants (contest_id,member_id,username) VALUES (1,'A1','Asha')");
        self::$db->exec("INSERT INTO contest_pages (contest_id,member_id,wiki,page_id,title,is_new,words) VALUES (1,'A1','ur.wikipedia.org',7,'Town',0,0)");

        $wiki = new ImprovedArticleWiki(self::$db);
        $wiki->texts = [
            1 => 'This is absurd unsourced praise that goes on and on without any support at all.',
            2 => '',
            3 => 'The town has a famous library.<ref>Book</ref>',
        ];
        $m = new ContestModel(self::$db);
        $r = $m->refresh($m->findById(1), ['member_id' => 'A1', 'username' => 'Asha'], $wiki);

        $this->assertSame([], $r['failed']);
        $this->assertSame(6, (int) $this->value('SELECT words FROM contest_pages WHERE page_id = 7'));
    }
}
