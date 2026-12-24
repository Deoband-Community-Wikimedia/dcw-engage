<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for the breached-password check (includes/password_breach.php). No framework, no network:
 */
/** @preserveGlobalState disabled */
final class PasswordBreachTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../includes/password_breach.php';
        require ENGAGE_TESTS_DIR . '/../models/MemberAuthModel.php';

        $failures = 0;

        $hash = strtoupper(sha1('password123'));
        $suffix = substr($hash, 5);
        $sent = [];
        $reply = function (?string $body) use (&$sent) {
            PasswordBreach::useFetcherForTests(function (string $prefix) use (&$sent, $body) { $sent[] = $prefix; return $body; });
        };

        $reply("0000000000000000000000000000000000A:3\r\n$suffix:42\r\n");
        check('listed password is refused', PasswordBreach::isBreached('password123'));
        check('only the 5-character prefix is sent', $sent === [substr($hash, 0, 5)]);
        check('unlisted password passes', !PasswordBreach::isBreached('a different passphrase'));
        $reply("$suffix:0\r\n");
        check('padding line is ignored', !PasswordBreach::isBreached('password123'));
        $reply(null);
        check('outage lets the password through', !PasswordBreach::isBreached('password123'));

        $reply("$suffix:42\r\n");
        check('members get the message', MemberAuthModel::passwordError('password123') === PasswordBreach::MESSAGE);
        $sent = [];
        MemberAuthModel::passwordError('short');
        check('a too-short password is never looked up', $sent === []);
    }
}
