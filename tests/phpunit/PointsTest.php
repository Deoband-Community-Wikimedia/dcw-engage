<?php
final class PointsTest extends DatabaseTestCase
{
    private const MEMBER = 'A00000001';

    private PointsModel $points;

    protected function setUp(): void
    {
        parent::setUp();
        $this->points = new PointsModel(self::$db);
    }

    private function type(int $points, int $evidence = 0, int $oneTime = 0): int
    {
        $code = 't' . bin2hex(random_bytes(4));
        self::$db->prepare("INSERT INTO activity_types (code, name, category, points, needs_evidence, one_time)
                            VALUES (?, ?, 'contribute', ?, ?, ?)")->execute([$code, $code, $points, $evidence, $oneTime]);
        return (int) self::$db->lastInsertId();
    }

    private function member(): string { return 'T' . strtoupper(bin2hex(random_bytes(4))); }

    public function testSmallAwardIsApprovedAtOnce(): void
    {
        $m = $this->member();
        $result = $this->points->createAward($m, $this->type(PointsModel::SECOND_APPROVAL_AT - 1), '', '', 'a@example.org');
        $this->assertSame('Approved', $result['status']);
        $this->assertSame(PointsModel::SECOND_APPROVAL_AT - 1, $this->points->balance($m));
    }

    public function testLargeAwardNeedsADifferentReviewer(): void
    {
        $m = $this->member();
        $result = $this->points->createAward($m, $this->type(PointsModel::SECOND_APPROVAL_AT), '', '', 'a@example.org');
        $this->assertSame('Needs Second Approval', $result['status']);
        $this->assertSame(0, $this->points->balance($m));
        $id = (int) $this->value('SELECT id FROM point_awards WHERE member_id = ?', [$m]);

        $this->assertFalse($this->points->approveAward($id, 'A@example.org')['ok']);
        $this->assertTrue($this->points->approveAward($id, 'b@example.org')['ok']);
        $this->assertFalse($this->points->approveAward($id, 'c@example.org')['ok'], 'not twice');
        $this->assertSame(PointsModel::SECOND_APPROVAL_AT, $this->points->balance($m));
    }

    public function testOwnerAwardSkipsSecondApproval(): void
    {
        $result = $this->points->createAward($this->member(), $this->type(500), '', '', 'o@example.org', true);
        $this->assertSame('Approved', $result['status']);
    }

    public function testEvidenceAndOneTimeRules(): void
    {
        $m = $this->member();
        $this->assertFalse($this->points->createAward($m, $this->type(10, 1), '', '', 'a@example.org')['ok']);
        $once = $this->type(10, 0, 1);
        $this->assertTrue($this->points->createAward($m, $once, '', '', 'a@example.org')['ok']);
        $this->assertFalse($this->points->createAward($m, $once, '', '', 'a@example.org')['ok']);
        $this->assertSame(10, $this->points->balance($m));
    }

    public function testReversalTakesPointsBack(): void
    {
        $m = $this->member();
        $this->points->createAward($m, $this->type(50), '', '', 'a@example.org');
        $this->assertFalse($this->points->reverse($m, -5, 'x', 'a@example.org')['ok']);
        $this->assertFalse($this->points->reverse($m, 5, ' ', 'a@example.org')['ok']);
        $this->assertTrue($this->points->reverse($m, 20, 'Wrong award', 'a@example.org')['ok']);
        $this->assertSame(30, $this->points->balance($m));
    }
}
