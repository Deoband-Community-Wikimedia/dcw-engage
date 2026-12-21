<?php
/** Changing a Member ID must take the member's records with it (MemberModel::moveMemberRecords). */
final class MemberIdMoveTest extends DatabaseTestCase
{
    /** Columns that hold a Member ID but are deliberately not in MEMBER_ID_COLUMNS. */
    private const NOT_MOVED = [
        'members.member_id',                // changed by the caller
        'membership_id_links.member_id',    // the link itself, saved by the caller
        'member_bulk_recipients.member_id', // who a bulk email was queued for
    ];

    private function move(string $old, string $new): void
    {
        $method = new ReflectionMethod(MemberModel::class, 'moveMemberRecords');
        $method->setAccessible(true);
        $method->invoke(new MemberModel(), $old, $new);
    }

    private function profile(string $id): void
    {
        self::$db->prepare('INSERT INTO member_profile (member_id, bio) VALUES (?, ?)')->execute([$id, $id]);
    }

    private function points(string $id): void
    {
        self::$db->prepare("INSERT INTO points_ledger (member_id, points, entry_type, reason, actor_email)
                            VALUES (?, 10, 'award', 'test', 'a@example.org')")->execute([$id]);
    }

    public function testRecordsMoveToTheNewId(): void
    {
        $this->profile('OLD1');
        $this->points('OLD1');
        $this->move('OLD1', 'NEW1');
        $this->assertSame('OLD1', $this->value('SELECT bio FROM member_profile WHERE member_id = ?', ['NEW1']));
        $this->assertSame(10, (new PointsModel(self::$db))->balance('NEW1'));
        $this->assertSame(0, (new PointsModel(self::$db))->balance('OLD1'));
    }

    public function testClashStopsAndTheTransactionKeepsEverything(): void
    {
        $this->points('OLD2');
        $this->profile('OLD2');
        $this->profile('NEW2');
        self::$db->beginTransaction();
        try {
            $this->move('OLD2', 'NEW2');
            $this->fail('expected a clash');
        } catch (Exception $e) {
            $this->assertStringContainsString('member_profile', $e->getMessage());
        } finally {
            self::$db->rollBack();
        }
        $this->assertSame(10, (new PointsModel(self::$db))->balance('OLD2'));
    }

    public function testEveryMemberIdColumnInTheSchemaIsCovered(): void
    {
        $listed = array_map(fn($pair) => implode('.', $pair),
            (new ReflectionClassConstant(MemberModel::class, 'MEMBER_ID_COLUMNS'))->getValue());
        $schema = self::$db->query("SELECT CONCAT(TABLE_NAME, '.', COLUMN_NAME) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME LIKE '%member\\_id'")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertSame([], array_values(array_diff($schema, $listed, self::NOT_MOVED)));
    }
}
