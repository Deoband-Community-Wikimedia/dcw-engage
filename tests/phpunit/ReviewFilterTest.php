<?php
require_once __DIR__ . '/../../models/ReviewFilterModel.php';

/** Saved review filters, against a real database. */
class ReviewFilterTest extends DatabaseTestCase
{
    public function testFiltersArePrivateReplaceableAndCapped(): void
    {
        if (!self::$db) $this->markTestSkipped('No test database.');
        self::$db->exec("INSERT INTO admin_users (id, email, password_hash) VALUES (801, 'a@x.org', 'x'), (802, 'b@x.org', 'x')");
        $m = new ReviewFilterModel(self::$db);

        $this->assertNull($m->save(801, ' Mine ', ['form' => 'grant', 'page' => '3', 'id' => '7']));
        $this->assertNull($m->save(801, 'Mine', ['form' => 'grant', 'status' => 'Under Review']));
        $this->assertSame(['form=grant&status=Under+Review'], array_column($m->forAdmin(801), 'query'));
        $this->assertSame([], $m->forAdmin(802));

        $this->assertNotNull($m->save(801, '', ['form' => 'grant']));
        $this->assertNotNull($m->save(801, 'Nothing', ['form' => '', 'status' => ['x']]));

        // Another account cannot delete it.
        $id = (int) $m->forAdmin(801)[0]['id'];
        $m->delete(802, $id);
        $this->assertCount(1, $m->forAdmin(801));

        for ($i = 1; $i < ReviewFilterModel::MAX; $i++) $this->assertNull($m->save(801, "f$i", ['status' => 'New']));
        $this->assertNotNull($m->save(801, 'one too many', ['status' => 'New']));
        $this->assertNull($m->save(801, 'Mine', ['status' => 'New']));   // replacing still works at the limit

        $m->delete(801, $id);
        $this->assertCount(ReviewFilterModel::MAX - 1, $m->forAdmin(801));
    }
}
