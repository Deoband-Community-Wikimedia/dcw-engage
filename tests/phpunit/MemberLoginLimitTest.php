<?php
require_once dirname(__DIR__, 2) . '/models/MemberAuthModel.php';

final class MemberLoginLimitTest extends DatabaseTestCase
{
    public function testAStrangerCannotLockTheOwnerOut(): void
    {
        self::$db->prepare("INSERT INTO members (member_id, full_name, email, chapter, expires_at, password_hash) VALUES ('A00000001','Asha','a@example.org','Generic',UTC_TIMESTAMP()+INTERVAL 1 YEAR,?)")
            ->execute([password_hash('right-password-123', PASSWORD_DEFAULT)]);
        $auth = new MemberAuthModel();
        $from = function (string $ip, string $password) use ($auth) {
            $_SERVER['REMOTE_ADDR'] = $ip;
            return $auth->authenticate('A00000001', $password)['status'];
        };

        for ($i = 0; $i < 5; $i++) $this->assertSame('invalid', $from('203.0.113.9', 'wrong'));
        $this->assertSame('locked', $from('203.0.113.9', 'right-password-123'), 'the stranger is paused');
        $this->assertSame('ok', $from('198.51.100.7', 'right-password-123'), 'the owner is not');

        // Guessing from many addresses still locks the account itself.
        for ($i = 0; $i < MemberAuthModel::MAX_FAILED_LOGINS; $i++) $from('192.0.2.' . $i, 'wrong');
        $this->assertSame('locked', $from('198.51.100.7', 'right-password-123'));

        // A reset link lifts both the account lock and the pause on the address that used it.
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        $row = (int) $this->value("SELECT id FROM members WHERE member_id = 'A00000001'");
        $auth->setPassword($auth->createToken($row, 'reset'), 'a-fresh-Passphrase-77');
        $this->assertSame('ok', $from('203.0.113.9', 'a-fresh-Passphrase-77'));
    }
}
