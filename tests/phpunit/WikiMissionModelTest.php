<?php
require_once __DIR__ . '/DatabaseTestCase.php';
require_once __DIR__ . '/../../models/WikiMissionModel.php';

class WikiMissionModelTest extends DatabaseTestCase
{
    public function testEditSummariesAreMatchedByTypeAndLanguage(): void
    {
        $label = ['kind' => 'label', 'lang' => 'ur', 'property' => ''];
        $this->assertTrue(WikiMissionModel::matches($label, '/* wbsetdescription-add:1|ur */ text'));
        $this->assertTrue(WikiMissionModel::matches($label, '/* wbeditentity-update-languages-short:0||ar, ur */'));
        $this->assertFalse(WikiMissionModel::matches($label, '/* wbsetlabel-add:1|en */ Name'));
        $this->assertFalse(WikiMissionModel::matches($label, '/* wbsetdescription-remove:1|ur */'));
        $claim = '/* wbsetclaim-create:2||1 */ [[Property:P106]]: [[Q201788]]';
        $this->assertTrue(WikiMissionModel::matches(['kind' => 'statement', 'lang' => 'en', 'property' => 'P106'], $claim));
        $this->assertFalse(WikiMissionModel::matches(['kind' => 'statement', 'lang' => 'en', 'property' => 'P10'], $claim));
        $this->assertTrue(WikiMissionModel::matches(['kind' => 'commons', 'lang' => 'ks', 'property' => ''], '/* wbcreateclaim-create:1| */ [[d:Special:EntityPage/P180]]: x'));
    }

    public function testAMissionNeedsAVerifiedNameBeforeEditsCount(): void
    {
        $model = new WikiMissionModel(self::$db, fn() => []);
        $id = $model->create(['title' => 'T', 'kind' => 'label', 'lang' => 'ur', 'points' => '2', 'ends_on' => '2099-01-01', 'items' => 'Q1 Q2 Q1'], 'o@x');
        $this->assertCount(2, json_decode($model->missions(true)[0]['items'], true));
        $this->expectException(InvalidArgumentException::class);
        $model->check($id, 'A00000009');
    }

    public function testACheckedEditPaysItsPointsOnlyAfterTheWait(): void
    {
        self::$db->exec("INSERT INTO member_profile (member_id, wikimedia_username, username_verified_at) VALUES ('A00000007', 'Editor', NOW())");
        $edit = ['title' => 'Q5', 'pageid' => 1, 'revid' => 9, 'comment' => '/* wbsetlabel-add:1|ks */ x', 'tags' => [], 'timestamp' => gmdate('Y-m-d\TH:i:s\Z')];
        $model = new WikiMissionModel(self::$db, fn(string $url, array $p) => isset($p['list'])
            ? ['query' => ['usercontribs' => [$edit]]] : ['query' => ['pages' => [['revisions' => [['tags' => []]]]]]]);
        $id = $model->create(['title' => 'K', 'kind' => 'label', 'lang' => 'ks', 'points' => '3', 'ends_on' => '2099-01-01', 'items' => 'Q5'], 'o@x');
        $this->assertSame([1, 0], [$model->check($id, 'A00000007'), $model->check($id, 'A00000007')]);
        $entry = (int) $model->entries()[0]['id'];
        try { $model->review($entry, true, 'o@x'); $this->fail('Too soon'); } catch (InvalidArgumentException $e) { $this->addToAssertionCount(1); }
        self::$db->exec("UPDATE wiki_mission_entries SET edited_at = UTC_TIMESTAMP() - INTERVAL 8 DAY WHERE id = $entry");
        $model->review($entry, true, 'o@x');
        $this->assertSame(3, (new PointsModel(self::$db))->balance('A00000007'));
    }

    public function testItemsAreFoundByThemeOrCategory(): void
    {
        $model = new WikiMissionModel(self::$db, fn(string $url, array $p) => match (true) {
            str_contains($url, 'sparql') => ['results' => ['bindings' => [['item' => ['value' => 'http://www.wikidata.org/entity/Q7']]]]],
            isset($p['generator']) => ['query' => ['pages' => $p['gcmtitle'] === 'Category:Top'
                ? [['ns' => 0, 'pageprops' => ['wikibase_item' => 'Q1']], ['ns' => 14, 'title' => 'Category:Sub']]
                : [['ns' => 0, 'pageprops' => ['wikibase_item' => 'Q2']]]]],
            default => ['entities' => ['Q1' => ['descriptions' => ['ur' => []]], 'Q2' => []]],
        });
        $base = ['kind' => 'label', 'lang' => 'ur'];
        $this->assertSame('Q7', $model->find(['theme' => 'historians'] + $base)['text']);
        $this->assertSame('Q2', $model->find(['category' => 'Category:Top', 'wiki' => 'en'] + $base)['text']);
        $this->assertStringContainsString('wdt:P21 wd:Q6581072', WikiMissionModel::themeQuery('women', 'statement', 'en', 'P69'));
    }
}
