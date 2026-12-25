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
}
