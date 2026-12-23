<?php
require_once __DIR__ . '/../../models/ApplicationStatsModel.php';

/** The counts on /admin/stats, against a real database. */
class ApplicationStatsTest extends DatabaseTestCase
{
    public function testEveryApplicationIsCountedOnce(): void
    {
        if (!self::$db) $this->markTestSkipped('No test database.');
        self::$db->exec("INSERT INTO forms (id, form_type, schema_json) VALUES (901, 'stats', '{}')");
        $add = self::$db->prepare('INSERT INTO applications (id, form_id, email, status, sent_back_at) VALUES (?, 901, ?, ?, ?)');
        $rows = [['New', null], ['Under Review', null], ['Accepted', null], ['Dispatched', null], ['Rejected', null],
                 ['Discarded', null], ['Discarded', null], ['Draft', null], ['Draft', '2026-12-01 00:00:00']];
        foreach ($rows as $i => [$status, $sentBack]) $add->execute([9100 + $i, "s$i@x.org", $status, $sentBack]);
        // 9106 was an unsubmitted draft the scrub job closed.
        self::$db->exec("INSERT INTO application_history (application_id, decision, decided_by) VALUES (9106, 'discarded', 'system')");

        $this->assertSame(['applied' => 7, 'waiting' => 2, 'awaiting' => 1, 'accepted' => 2, 'rejected' => 1,
            'discarded' => 1, 'unsubmitted' => 2], (new ApplicationStatsModel(self::$db))->countsByForm()[901]);
    }
}
