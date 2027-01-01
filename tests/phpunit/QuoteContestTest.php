<?php
require_once dirname(__DIR__, 2) . '/models/ContestModel.php';

/** One page with one run of edits by the participant: $before (null for a new page) to $after. */
final class FakeQuoteWiki extends WikiActivityModel
{
    public ?string $before = null;
    public string $after = '';

    public function api(string $url, array $params): array
    {
        if (isset($params['titles'])) {
            return ['query' => ['pages' => [['pageid' => 5, 'ns' => 0, 'title' => $params['titles'], 'revisions' => [['revid' => 2, 'parentid' => $this->before === null ? 0 : 1]]]]]];
        }
        $text = [1 => (string) $this->before, 2 => $this->after];
        $revs = array_map(fn($r) => ['revid' => (int) $r, 'slots' => ['main' => ['content' => $text[(int) $r]]]], explode('|', $params['revids']));
        return ['query' => ['pages' => [['revisions' => $revs]]]];
    }
}

final class QuoteContestTest extends DatabaseTestCase
{
    private const PAGE = <<<'WIKI'
[[File:Addison.jpg|thumb|right|A caption that is not a quote.]]
'''[[w:Joseph Addison|Joseph Addison]]''' (1672 – 1719) was an English politician and writer.

== Quotes ==
* '''[[Music]], the greatest good that mortals know,<br/>And all of heaven we have below.'''
** ''Song for [[w:Saint Cecilia|St. Cecilia]]'s Day'' (1692), st. 3

* Music religious heat inspires, it wakes the soul, and lifts it high.<ref>{{cite book
|title=Works}}</ref>
* A quote that nobody has sourced yet.
** {{citation needed}}
* میں نے علم کو دولت سے بہتر پایا۔
:A translation of the line above.
** [[حوالہ]] صفحہ ۱۲

== See also ==
* [[Richard Steele]]
** A note under a link that is not a quote.

== External links ==
* [https://example.org Works online]
WIKI;

    public function testCountsSourcedQuotesOutsideTheClosingSections(): void
    {
        $quotes = wiki_quotes(self::PAGE);
        $this->assertSame([true, true, false, true], array_column($quotes, 'sourced'));
        $this->assertGreaterThan(8, wiki_quote_intro_words(self::PAGE));
    }

    public function testMovedAndCorrectedQuotesAreNotNew(): void
    {
        $old = "== Quotes ==\n* The first saying about honest work.\n** Letters\n* The second saying about patient study.\n** Diary";
        $new = "== Quotes ==\n* The second saying about patient study.\n** Diary\n* The first saying about honest work!\n** Letters\n* A wholly different remark on rivers and rain.\n** Essays";
        $added = wiki_quotes_added($old, $new);
        $this->assertCount(1, $added);
        $this->assertSame(1, wiki_quotes_counted($added, $new));
        $this->assertSame(0, wiki_quotes_counted($added, $old));   // gone from the final version
    }

    public function testEntryNeedsEnoughQuotesAndAnIntroduction(): void
    {
        $m = new ContestModel(self::$db);
        $in = ['type' => 'quote', 'slug' => 'quote-one', 'name' => 'Q', 'wiki' => 'en.wikiquote.org', 'min_new_words' => 3, 'min_expand_words' => 1, 'points_new' => 5,
            'points_expand' => 2, 'min_intro_words' => 5, 'starts_at' => '2020-01-01T00:00', 'ends_at' => '2099-01-01T00:00'];
        $m->create($in, 'o@x');
        $m->setStatus((int) $m->find('quote-one')['id'], 'open', 'o@x');
        $c = $m->find('quote-one');
        $u = ['key' => 'wm-1', 'username' => 'Asha'];
        $m->join($c, $u['key'], $u['username']);
        $wiki = new FakeQuoteWiki(self::$db);
        $measure = new ReflectionMethod(ContestModel::class, 'measure');
        $measure->setAccessible(true);
        $try = fn(array $c) => $measure->invoke($m, $c, $u, 'en.wikiquote.org', 'Joseph Addison', $wiki);

        $wiki->after = self::PAGE;
        $r = $try($c);
        $this->assertSame([3, true, true], [$r['words'], $r['new'], $r['eligible']]);
        $this->assertCount(1, $m->pages((int) $c['id']));

        // A higher introduction minimum applies to the saved entry too.
        $this->assertCount(0, (function () use ($m, $c) {
            self::$db->exec('UPDATE contests SET min_intro_words = 500 WHERE id = ' . (int) $c['id']);
            return $m->pages((int) $c['id']);
        })());
    }

    public function testOnlyEnglishAndUrduWikiquote(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ContestModel(self::$db))->create(['type' => 'quote', 'slug' => 'quote-two', 'name' => 'Q', 'wiki' => 'ur.wikipedia.org', 'min_new_words' => 1,
            'min_expand_words' => 1, 'starts_at' => '2020-01-01T00:00', 'ends_at' => '2099-01-01T00:00'], 'o@x');
    }
}
