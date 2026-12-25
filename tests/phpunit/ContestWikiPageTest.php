<?php
require_once dirname(__DIR__, 2) . '/models/ContestModel.php';

final class ContestWikiPageTest extends DatabaseTestCase
{
    public function testAddressOrTitleIsSavedAsTheTitleAndSurvivesAnEdit(): void
    {
        $this->assertSame('Urdu Contest, 2026', ContestModel::wikiPageTitle('https://dcwwiki.org/Urdu_Contest%2C_2026'));
        $this->assertSame('A B', ContestModel::wikiPageTitle('https://www.dcwwiki.org/index.php?title=A_B&oldid=3'));

        $m = new ContestModel(self::$db);
        $in = ['name' => 'C', 'slug' => 'abc', 'wiki' => 'ur.wikipedia.org', 'starts_at' => '2027-01-01T10:00',
               'ends_at' => '2027-01-09T10:00', 'wiki_page' => 'My_Event'];
        $m->create($in, 'x');
        $this->assertSame('My Event', $this->value("SELECT wiki_page FROM contests WHERE slug = 'abc'"));

        unset($in['wiki_page']);
        $m->update($m->find('abc'), ['name' => 'Renamed'] + $in, 'x');
        $this->assertSame('My Event', $this->value("SELECT wiki_page FROM contests WHERE slug = 'abc'"));

        $this->expectException(InvalidArgumentException::class);
        ContestModel::wikiPageTitle('https://example.org/x');
    }
}
