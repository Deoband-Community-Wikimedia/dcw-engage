<?php
use PHPUnit\Framework\TestCase;

final class HomeTitleTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once ENGAGE_TESTS_DIR . '/../includes/home_title.php';
    }

    public function testDatesAreDroppedAndOtherNamesKept(): void
    {
        $cases = [
            'Urdu Writing Contest December 2026'       => 'Urdu Writing Contest',
            'Urdu Writing Contest 2026'                => 'Urdu Writing Contest',
            'Wiki Loves Ramadan 2025-26'               => 'Wiki Loves Ramadan',
            'Editathon (12-18 December 2026)'          => 'Editathon',
            'Meetup, Dec 5, 2026'                      => 'Meetup',
            'Workshop - 5th January'                   => 'Workshop',
            'Contest for November to December 2026'    => 'Contest',
            '2026 Photo Walk'                          => 'Photo Walk',
            'Editathon December'                       => 'Editathon',
            'Meetup 2026-12-05'                        => 'Meetup',
            'تحریری مقابلہ دسمبر ۲۰۲۶'                  => 'تحریری مقابلہ',
            'May Day Editathon'                        => 'May Day Editathon',
            'Women in Science, Edition 3'              => 'Women in Science, Edition 3',
            'Marathon'                                 => 'Marathon',
            'December 2026'                            => 'December 2026',
        ];
        foreach ($cases as $in => $want) $this->assertSame($want, home_title((string) $in), (string) $in);
    }
}
