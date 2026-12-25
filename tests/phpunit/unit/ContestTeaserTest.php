<?php
use PHPUnit\Framework\TestCase;

final class ContestTeaserTest extends TestCase
{
    private PDO $db;
    private int $now;

    protected function setUp(): void
    {
        require_once ENGAGE_TESTS_DIR . '/../includes/contest_teaser.php';
        $this->now = strtotime('2026-12-25 06:00:00 UTC');
        $this->db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db->exec('CREATE TABLE contests (id INTEGER PRIMARY KEY, slug, name, type, status, starts_at, ends_at, wiki_page)');
        $this->db->exec('CREATE TABLE contest_participants (contest_id INTEGER, member_id, username)');
        $this->db->exec('CREATE TABLE contest_winners (contest_id)');
        $this->db->exec('CREATE TABLE audit_log (action, target, created_at)');
    }

    private function add(int $id, string $status, int $startDays, int $endDays, ?int $publishedDaysAgo = null): void
    {
        $at = fn(int $d) => gmdate('Y-m-d H:i:s', $this->now + $d * 86400);
        $this->db->prepare('INSERT INTO contests (id, slug, name, type, status, starts_at, ends_at) VALUES (?,?,?,?,?,?,?)')->execute([$id, "c$id", "Contest $id", 'article', $status, $at($startDays), $at($endDays)]);
        if ($publishedDaysAgo !== null) {
            $this->db->exec("INSERT INTO contest_winners VALUES ($id)");
            $this->db->prepare("INSERT INTO audit_log VALUES ('contest.published', ?, ?)")->execute(["c$id", $at(-$publishedDaysAgo)]);
        }
    }

    private function ids(array $rows): array
    {
        return array_column($rows, 'id');
    }

    public function testNothingToShow(): void
    {
        $this->assertSame([], contest_teasers($this->db, '', '', $this->now));
    }

    public function testOpenUpcomingAndRecentResultsInOrder(): void
    {
        $this->add(1, 'open', 3, 10);              // upcoming
        $this->add(2, 'open', -5, 4);              // running
        $this->add(3, 'open', -5, 2);              // running, closes first
        $this->add(4, 'draft', -1, 5);             // never listed
        $this->add(5, 'open', -9, -1);             // ended, not yet closed
        $this->add(6, 'closed', -30, -20, 13);     // results, inside 14 days
        $this->add(7, 'closed', -40, -30, 15);     // results, too old
        $this->add(8, 'closed', -30, -2);          // closed, results not published
        $rows = contest_teasers($this->db, '', '', $this->now);
        $this->assertSame([3, 2, 1, 6], $this->ids($rows));
        $this->assertSame(['open', 'open', 'upcoming', 'results'], array_column($rows, 'state'));
        $this->assertSame(['2 days left', '4 days left', 'Starts in 3 days', 'Results published'], array_column($rows, 'when'));
    }

    public function testJoinedByMemberIdOrEarlierWikimediaSignIn(): void
    {
        foreach ([1, 2, 3, 4] as $id) $this->add($id, 'open', -1, $id);
        $this->db->exec("INSERT INTO contest_participants VALUES (1,'DCW1','A'), (2,'wm-9','Some_User'), (3,'DCW2','Some User')");
        $rows = contest_teasers($this->db, 'DCW1', 'some user', $this->now);
        $this->assertSame([true, true, false, false], array_column($rows, 'joined'));
    }

    public function testDayWording(): void
    {
        $this->assertSame('Ends today', contest_teaser_when('open', '2026-12-25 12:00:00', $this->now));
        // 19:00 UTC is already the next day in India.
        $this->assertSame('1 day left', contest_teaser_when('open', '2026-12-25 19:00:00', $this->now));
        $this->assertSame('Starts tomorrow', contest_teaser_when('upcoming', '2026-12-26 06:00:00', $this->now));
    }

    public function testWikiEventLinkedByItsPageIsDropped(): void
    {
        $events = [['title' => 'Urdu Contest, December 2026'], ['title' => 'Workshop']];
        $contests = [['name' => 'Winter writing drive', 'wiki_page' => 'Urdu Contest, December 2026']];
        $this->assertSame(['Workshop'], array_column(contest_teaser_without_duplicates($events, $contests), 'title'));
    }

    public function testWikiEventWithTheSameNameIsDropped(): void
    {
        $events = [['title' => 'Urdu Writing Contest, 2026'], ['title' => 'اردو مقابلہ'], ['title' => 'Workshop']];
        $contests = [['name' => 'urdu writing contest 2026'], ['name' => 'اردو مقابلہ']];
        $this->assertSame(['Workshop'], array_column(contest_teaser_without_duplicates($events, $contests), 'title'));
    }
}
