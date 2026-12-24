<?php
require_once __DIR__ . '/FakeMailer.php';

/**
 * Covers the parts of PointsModel that PointsTest does not: bulk awards, Conversation Hour awards, activities,
 * the catalogue and orders. Written before the file was split (#391), so the move can be checked against it.
 */
final class PointsAreasTest extends DatabaseTestCase
{
    private const STAFF = 'a@example.org';

    private PointsModel $points;

    protected function setUp(): void
    {
        parent::setUp();
        Mailer::$sent = [];
        Mailer::$works = true;
        $this->points = new PointsModel(self::$db);
    }

    private function member(string $name = 'Test Member'): string
    {
        $id = 'T' . strtoupper(bin2hex(random_bytes(4)));
        self::$db->prepare("INSERT INTO members (member_id, email, full_name, chapter, expires_at)
                            VALUES (?, ?, ?, 'generic', '2099-01-01')")->execute([$id, strtolower($id) . '@example.org', $name]);
        return $id;
    }

    private function activity(int $points, array $extra = []): int
    {
        $name = 'Activity ' . bin2hex(random_bytes(4));
        $r = $this->points->saveActivity(null, $extra + ['name' => $name, 'category' => 'contribute', 'points' => $points, 'is_active' => 1], self::STAFF);
        $this->assertTrue($r['ok'], $r['error'] ?? '');
        return (int) $this->value('SELECT id FROM activity_types WHERE name = ?', [$name]);
    }

    private function goody(int $cost, string $variants = '', ?array $stock = null, ?int $max = null): int
    {
        $r = $this->points->saveGoody(null, 'Goody ' . bin2hex(random_bytes(4)), 'x', $cost, $variants, true, self::STAFF, $stock, $max);
        $this->assertTrue($r['ok'], $r['error'] ?? '');
        return $r['id'];
    }

    private function fund(string $member, int $points): void
    {
        $this->assertTrue($this->points->createAward($member, $this->activity($points), '', '', self::STAFF, true)['ok']);
    }

    private function stock(int $goodyId): ?array
    {
        return PointsModel::decodeStock($this->value('SELECT stock_json FROM goodies WHERE id = ?', [$goodyId]));
    }

    // ---- Finding members and bulk awards ---------------------------------------------------------

    public function testFindMemberAndDirectory(): void
    {
        $m = $this->member('Zainab Findable');
        $this->assertSame($m, $this->points->findMember(strtolower($m))['member_id']);
        $this->assertSame($m, $this->points->findMember('  zainab   findable ')['member_id']);
        $this->assertArrayHasKey('error', $this->points->findMember('Nobody At All'));
        $this->assertSame('Zainab Findable', $this->points->memberDirectory()[$m]['name']);
    }

    public function testBulkAwardPlanSaveAndReplay(): void
    {
        $a = $this->member();
        $own = $this->member();
        $type = $this->activity(10);
        $entries = PointsModel::parseBulkLines("$a https://example.org/diff\n$a\n$own\nNo Such Person\n");
        $this->assertSame('https://example.org/diff', $entries[0]['evidence']);

        $plan = $this->points->bulkPlan($entries, $type, '', [$own], false);
        $this->assertSame([$a], array_column($plan['ready'], 'member_id'));
        $this->assertSame(1, $plan['dupes']);
        $this->assertCount(1, $plan['own']);
        $this->assertSame(['No Such Person'], $plan['notfound']);

        $first = $this->points->bulkAward($plan['ready'], $type, '', self::STAFF, false, 'token1');
        $again = $this->points->bulkAward($plan['ready'], $type, '', self::STAFF, false, 'token1');
        $this->assertSame([1, 0], [$first['awarded'], $again['awarded']]);
        $this->assertSame(1, $again['skipped']);
        $this->assertSame(10, $this->points->balance($a));
    }

    // ---- Conversation Hour -------------------------------------------------------------------------

    public function testSessionAwardsAreMadeOnce(): void
    {
        $host = $this->member();
        $guest = $this->member();
        self::$db->exec("INSERT INTO ch_sessions (title, held_on, created_by) VALUES ('Hour', '2026-12-01', 'a@example.org')");
        $session = (int) self::$db->lastInsertId();
        $log = self::$db->prepare("INSERT INTO ch_attendance (session_id, person_key, member_id, logged_by) VALUES (?, ?, ?, 'a@example.org')");
        foreach ([$host, $guest, 'T00000000'] as $m) $log->execute([$session, $m, $m]);
        $this->assertTrue($this->points->addChHost($session, $host, self::STAFF)['ok']);
        $this->assertSame([$host], $this->points->chHosts($session));
        $this->assertContains($session, array_map('intval', array_column($this->points->chSessions(), 'id')));

        $plan = $this->points->chPlan($session);
        $this->assertSame(3, $plan['present']);
        $this->assertSame(['T00000000'], $plan['unresolved']);
        $this->assertSame(50, $plan['host_points'], 'fewer than 3 others attended');

        $this->assertSame(2, $this->points->awardForSession($session, self::STAFF)['awarded']);
        $this->assertSame(0, $this->points->awardForSession($session, self::STAFF)['awarded']);
        $this->assertSame([50, 20], [$this->points->balance($host), $this->points->balance($guest)]);

        $this->points->removeChHost($session, $host, self::STAFF);
        $this->assertSame([], $this->points->chHosts($session));
    }

    // ---- Activities --------------------------------------------------------------------------------

    public function testChangingPointsRevisesPastAwards(): void
    {
        $m = $this->member();
        $type = $this->activity(40);
        $this->points->createAward($m, $type, '', '', self::STAFF);
        $row = $this->points->activityType($type);

        $r = $this->points->saveActivity($type, ['name' => $row['name'], 'category' => 'contribute', 'points' => 30, 'is_active' => 1], self::STAFF);
        $this->assertSame([1, -10], [$r['revised'], $r['change']]);
        $this->assertSame(30, $this->points->balance($m));

        $preview = $this->points->previewPointChanges([$type => ['points' => 35]]);
        $this->assertSame([1, 5], [$preview['awards'], $preview['net']]);
        $this->assertSame(30, $this->points->balance($m), 'a preview changes nothing');
        $this->assertTrue($this->points->savePointChanges([$type => ['points' => 35]], self::STAFF)['ok']);
        $this->assertSame(35, $this->points->balance($m));

        $this->assertSame(1, $this->points->activityUsage()[$type]);
        $this->assertFalse($this->points->deleteActivity($type, self::STAFF)['ok'], 'used activities stay');
        $this->assertTrue($this->points->deleteActivity($this->activity(5), self::STAFF)['ok']);
    }

    // ---- Catalogue ---------------------------------------------------------------------------------

    public function testCatalogueSizesStockAndPictures(): void
    {
        $id = $this->goody(100, 'S, M, S', ['S' => 2], 3);
        $goody = array_values(array_filter($this->points->goodies(), fn($g) => (int) $g['id'] === $id))[0];
        $this->assertSame(['S', 'M'], $goody['variants']);
        $this->assertSame([2, 0], [PointsModel::stockFor($goody, 'S'), PointsModel::stockFor($goody, 'M')]);
        $this->assertTrue(PointsModel::inStock($goody));

        $images = [['file' => '7f3a9c1e5b2d4a60.jpg', 'alt' => 'Front']];
        $this->points->setGoodyImages($id, $images, self::STAFF);
        $this->assertSame($images, $this->points->goodyImages($id));
        $this->assertFalse($this->points->saveGoody(null, $goody['name'], '', 1, '', true, self::STAFF)['ok'], 'names are unique');
    }

    // ---- Orders ------------------------------------------------------------------------------------

    public function testOrderSpendsPointsAndStockAndCancellingReturnsBoth(): void
    {
        $m = $this->member();
        $this->fund($m, 300);
        $id = $this->goody(100, '', [PointsModel::STOCK_ALL => 2]);

        $this->assertFalse($this->points->redeem($m, $this->goody(400), '', [])['ok'], 'not enough points');
        $order = $this->points->redeemCart($m, [['goody_id' => $id, 'variant' => '', 'qty' => 2]], ['name' => 'x']);
        $this->assertTrue($order['ok'], $order['error'] ?? '');
        $this->assertSame(100, $this->points->balance($m));
        $this->assertSame(0, $this->stock($id)[PointsModel::STOCK_ALL]);
        $this->assertFalse($this->points->redeem($m, $id, '', [])['ok'], 'out of stock');

        $row = $this->points->redemptionsForMember($m)[0];
        $this->assertSame($order['tracking_id'], $row['tracking_id']);
        $this->assertSame(2, $row['items'][0]['qty_open']);

        $this->assertTrue($this->points->setRedemptionStatus((int) $row['id'], 'Cancelled', self::STAFF)['ok']);
        $this->assertSame(300, $this->points->balance($m));
        $this->assertSame(2, $this->stock($id)[PointsModel::STOCK_ALL]);
        $this->assertSame(['sendOrderPlaced', 'sendOrderCancelled'], array_column(Mailer::$sent, 0));
    }

    public function testPartRefundDispatchAndScrub(): void
    {
        $m = $this->member();
        $this->fund($m, 200);
        $this->assertTrue($this->points->redeemCart($m, [['goody_id' => $this->goody(100), 'variant' => '', 'qty' => 2]], ['name' => 'x'])['ok']);
        $row = $this->points->redemptionsForMember($m)[0];
        $id = (int) $row['id'];

        $this->assertFalse($this->points->refundItem((int) $row['items'][0]['id'], 1, '', false, self::STAFF)['ok'], 'needs a reason');
        $refund = $this->points->refundItem((int) $row['items'][0]['id'], 1, 'Damaged', false, self::STAFF);
        $this->assertSame([100, false, true], [$refund['points'], $refund['cancelled'], $refund['email']]);
        $this->assertSame(100, $this->points->balance($m));

        $this->assertTrue($this->points->setRedemptionStatus($id, 'Ordered', self::STAFF)['ok']);
        $this->assertFalse($this->points->setRedemptionStatus($id, 'Shipped', self::STAFF)['ok'], 'dispatch details needed');
        $this->assertTrue($this->points->setRedemptionStatus($id, 'Shipped', self::STAFF, ['method' => 'hand', 'handover_note' => 'At the meetup'])['email']);
        $this->assertTrue($this->points->resendDispatchEmail($id, self::STAFF)['ok']);
        $this->assertTrue($this->points->setRedemptionStatus($id, 'Delivered', self::STAFF)['ok']);

        $queued = array_values(array_filter($this->points->redemptionQueue('Delivered'), fn($r) => (int) $r['id'] === $id))[0];
        $this->assertSame(100, $queued['net_points']);

        self::$db->exec("UPDATE redemptions SET updated_at = NOW() - INTERVAL 40 DAY WHERE id = $id");
        $this->assertSame(1, $this->points->scrubShipping(30, true));
        $this->assertSame(1, $this->points->scrubShipping(30));
        $this->assertNull($this->value('SELECT shipping_json FROM redemptions WHERE id = ?', [$id]));
    }
}
