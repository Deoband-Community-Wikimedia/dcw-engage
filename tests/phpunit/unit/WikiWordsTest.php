<?php
use PHPUnit\Framework\TestCase;

final class WikiWordsTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once ENGAGE_TESTS_DIR . '/../includes/wiki_words.php';
    }

    public function testReplacingPoorTextCountsEverythingWritten(): void
    {
        $old = "The town is old. It is the best town in the whole wide world and nobody can deny it.";
        $new = "The town is old. The census of 2011 recorded 97 thousand people in the town.<ref>Census</ref>";
        $this->assertSame(11, wiki_words_added($old, $new));
        $this->assertLessThan(wiki_word_count($old), wiki_word_count($new), 'the page got shorter');
    }

    public function testRemovingMovingAndReferencingEarnNothing(): void
    {
        $text = "First sentence is here. Second sentence follows it.\nThird one closes.";
        $this->assertSame(0, wiki_words_added($text, "First sentence is here."));
        $this->assertSame(0, wiki_words_added($text, "Third one closes.\nFirst sentence is here. Second sentence follows it."));
        $this->assertSame(0, wiki_words_added($text, $text . "<ref>A long citation of a book, page 4.</ref>{{citation needed}}"));
    }

    public function testEditingSplittingAndMergingSentences(): void
    {
        $this->assertSame(3, wiki_words_added('The school was founded by scholars.', 'The famous school was founded in 1866 by scholars.'));
        $this->assertSame(0, wiki_words_added('The school is large and the library is very old.', 'The school is large. And the library is very old.'));
        $this->assertSame(0, wiki_words_added('The school is large. The library is very old.', 'The school is large the library is very old.'));
    }

    public function testNewPageAndUrdu(): void
    {
        $this->assertSame(4, wiki_words_added('', 'One two three four.'));
        $this->assertSame(4, wiki_words_added('یہ پرانا متن ہے۔', 'دیوبند ایک مشہور شہر۔'));
    }

    public function testCountsOnlyReferencesThatWereAdded(): void
    {
        $old = 'Text.<ref name="a">Old book, page 4</ref>';
        $this->assertSame(0, wiki_refs_added($old, $old . ' More words.'));
        $this->assertSame(0, wiki_refs_added($old, 'Text.<ref name="a">Old book, page 4, 2nd ed.</ref>'));   // touched up
        $this->assertSame(1, wiki_refs_added($old, $old . ' More.<ref name="a" />'));                        // reused
        $this->assertSame(1, wiki_refs_added($old, $old . ' More.<REF>Another source</REF>'));
        $this->assertSame(1, wiki_refs_added('', 'Text.{{sfn|Khan|1990|p=4}}'));
        $this->assertSame(1, wiki_refs_added('<ref>{{cite web|url=http://a.example/x}}</ref>', '<ref>{{cite web|url=http://b.example/x}}</ref>'));
    }

    public function testIgnoresThingsThatCiteNothing(): void
    {
        foreach (['<ref></ref>', '<ref />', '<!-- <ref>x</ref> -->', '<nowiki><ref>x</ref></nowiki>',
                  '<references />', '{{reflist}}', 'See http://example.org/page'] as $text) {
            $this->assertSame(0, wiki_refs_added('', $text), $text);
        }
    }
}
