<?php
require_once __DIR__ . '/../../includes/auth.php';

final class TeamAgreementTest extends DatabaseTestCase
{
    public function testNoAccessUntilTheCurrentVersionIsAccepted(): void
    {
        self::$db->exec("INSERT INTO admin_users (id, email, password_hash, role) VALUES (1, 'o@x.org', 'x', 'organizer')");
        $_SESSION = ['admin_id' => 1, 'admin_email' => 'o@x.org', 'admin_pw_stamp' => null];
        $m = new TeamAgreementModel();

        $this->assertTrue(Auth::signedIn());
        $this->assertFalse(Auth::check());
        $this->assertSame(['o@x.org'], $m->pendingEmails());

        $m->accept(1, 'o@x.org');
        $m->accept(1, 'o@x.org');   // twice is fine

        $this->assertTrue(Auth::check());
        $this->assertSame([], $m->pendingEmails());
        $this->assertSame([1], array_keys($m->acceptedDates()));

        // An acceptance of another version does not count.
        self::$db->exec('UPDATE admin_agreements SET version = 0');
        $this->assertFalse(Auth::check());
    }

    public function testNotEnforcedBeforeTheMigration(): void
    {
        self::$db->exec('DROP TABLE admin_agreements');
        $this->assertFalse((new TeamAgreementModel())->needsAcceptance(1));
    }
}
