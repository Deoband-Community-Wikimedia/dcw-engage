<?php
final class RetentionTest extends DatabaseTestCase
{
    private Retention $rules;

    protected function setUp(): void
    {
        parent::setUp();
        self::$db->exec('DELETE FROM applications');
        self::$db->exec('DELETE FROM membership_decisions');
        self::$db->exec('DELETE FROM forms');
        self::$db->exec("INSERT INTO forms (id, form_type, schema_json, is_active) VALUES (1, 'open', '{}', 1), (2, 'closed', '{}', 0)");
        $this->rules = new Retention(self::$db);
    }

    /** An application last edited $age days ago, optionally sent back $sentBack days ago. */
    private function app(string $status, int $age, ?int $sentBack = null, int $form = 2): int
    {
        $email = bin2hex(random_bytes(4)) . '@example.org';
        self::$db->prepare("INSERT INTO applications (form_id, email, status, form_data, updated_at, sent_back_at)
            VALUES (?, ?, ?, '{}', NOW() - INTERVAL ? DAY, IF(? IS NULL, NULL, UTC_TIMESTAMP() - INTERVAL ? DAY))")
            ->execute([$form, $email, $status, $age, $sentBack, $sentBack]);
        return (int) self::$db->lastInsertId();
    }

    private function due(): array { return array_map('intval', array_column($this->rules->dueForScrub(true), 'id')); }

    public function testOnlySentBackApplicationsAreAutoRejected(): void
    {
        $late = $this->app('Draft', 31, 31);
        $this->app('Draft', 29, 29);   // still has time
        $this->app('Draft', 200);      // the applicant's own draft
        $this->assertSame([$late], array_map('intval', array_column($this->rules->overdueAwaiting(), 'id')));

        $this->assertTrue($this->rules->autoReject($late, false));
        $this->assertFalse($this->rules->autoReject($late, false), 'only once');
        $this->assertSame('Rejected', $this->value('SELECT status FROM applications WHERE id = ?', [$late]));
        $this->assertSame('system', $this->value('SELECT decided_by FROM application_history WHERE application_id = ?', [$late]));
    }

    public function testAutoRejectedIsScrubbedAfter90Days(): void
    {
        foreach ([false, true] as $membership) {
            $id = $this->app('Draft', 40, 40);
            $this->rules->autoReject($id, $membership);
            $this->assertNotContains($id, $this->due());
            $table = $membership ? 'membership_decisions' : 'application_history';
            self::$db->exec("UPDATE $table SET decided_at = NOW() - INTERVAL 91 DAY WHERE application_id = $id");
            self::$db->exec("UPDATE applications SET updated_at = NOW() - INTERVAL 91 DAY WHERE id = $id");
            $this->assertContains($id, $this->due());
        }
    }

    public function testRejectionByAPersonKeepsTheSixMonthRule(): void
    {
        $id = $this->app('Rejected', 100);
        self::$db->exec("INSERT INTO application_history (application_id, decision, decided_by, decided_at)
                         VALUES ($id, 'rejected', 'rev@example.org', NOW() - INTERVAL 100 DAY)");
        $this->assertNotContains($id, $this->due());
    }

    public function testDraftsAndDiscarded(): void
    {
        $old       = $this->app('Draft', 91);
        $recent    = $this->app('Draft', 89);
        $openForm  = $this->app('Draft', 91, null, 1);
        $discarded = $this->app('Discarded', 200);
        $this->assertSame([$old, $discarded], $this->due());
        $this->assertSame([], $this->rules->dueForScrub(false), 'switched off, nothing new is touched');
    }

    public function testOldOpenApplicationsAreOnlyListed(): void
    {
        $id = $this->app('New', 91);
        $this->assertSame([$id], array_map('intval', array_column($this->rules->staleOpen(), 'id')));
        $this->assertNotContains($id, $this->due());
    }
}
