<?php
require_once dirname(__DIR__, 2) . '/includes/auth.php';

/** The confirmation time kept on a remembered device (includes/remember.php). */
final class RememberConfirmTest extends DatabaseTestCase
{
    public function testOnlyTheOwnersDeviceIsConfirmed(): void
    {
        self::$db->exec('DELETE FROM remember_tokens');
        $selector = str_repeat('a', 24);
        $validator = str_repeat('b', 64);
        self::$db->prepare("INSERT INTO remember_tokens (user_type, user_id, selector, validator_hash, created_at, last_used_at, expires_at)
            VALUES ('admin', 7, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL 1 DAY)")
            ->execute([$selector, hash('sha256', $validator)]);
        $_COOKIE['engage_ra'] = "$selector.$validator";

        $this->assertNull(Remember::confirmedAt('admin', 7));
        Remember::confirm('admin', 8);
        $this->assertNull(Remember::confirmedAt('admin', 7));
        Remember::confirm('admin', 7);
        $this->assertTrue(Auth::deviceConfirmationValid(Remember::confirmedAt('admin', 7)));
        $this->assertNull(Remember::confirmedAt('admin', 8));
        unset($_COOKIE['engage_ra']);
        $this->assertNull(Remember::confirmedAt('admin', 7));
    }
}
