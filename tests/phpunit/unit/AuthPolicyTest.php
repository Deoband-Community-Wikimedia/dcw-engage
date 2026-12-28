<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for the policy parts of includes/auth.php that need no database: how long a remembered login may last,
 * when a password confirmation counts as recent, the waiting two-factor sign-in, and the hidden-field replay used by
 * the "confirm your password" page. No framework, no config.php:
 *
 * Exits with status 1 if any check fails. Meant to be ported to PHPUnit when that is added.
 */
/** @preserveGlobalState disabled */
final class AuthPolicyTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../includes/auth.php';

        $failures = 0; $checks = 0;

        // --- remember-me for owners and finance ----------------------------------------------------------------------------------
        check('owner: 30 days', Auth::rememberDays(['owner']) === 30);
        check('finance: 30 days', Auth::rememberDays(['organizer', 'finance']) === 30);
        check('organizer: the usual 6 months (null)', Auth::rememberDays(['organizer']) === null);
        check('no roles: the usual', Auth::rememberDays([]) === null);

        $now = strtotime('2026-12-20 12:00:00 UTC');
        $ago = fn(int $seconds) => gmdate('Y-m-d H:i:s', $now - $seconds);
        check('owner: a login from 1 day ago is fine', Auth::rememberAllowed(['owner'], $ago(86400), $now));
        check('owner: exactly 30 days is fine', Auth::rememberAllowed(['owner'], $ago(30 * 86400), $now));
        check('owner: 30 days and a second is not', !Auth::rememberAllowed(['owner'], $ago(30 * 86400 + 1), $now));
        check('owner: a 5-month-old login (the old rule) is cut', !Auth::rememberAllowed(['owner'], $ago(150 * 86400), $now));
        check('finance: 31 days is not', !Auth::rememberAllowed(['finance'], $ago(31 * 86400), $now));
        check('organizer: 5 months is fine', Auth::rememberAllowed(['organizer'], $ago(150 * 86400), $now));
        check('owner: an unreadable date is refused', !Auth::rememberAllowed(['owner'], 'garbage', $now));
        check('organizer: an unreadable date does not matter', Auth::rememberAllowed(['organizer'], 'garbage', $now));
        check('someone who became an owner after the cookie was made is cut', !Auth::rememberAllowed(['owner', 'organizer'], $ago(31 * 86400), $now));

        check('device: 30 days is still good', Auth::deviceConfirmationValid($ago(30 * 86400), $now));
        check('device: 30 days and a second is not', !Auth::deviceConfirmationValid($ago(30 * 86400 + 1), $now));
        check('device: never confirmed is not', !Auth::deviceConfirmationValid(null, $now));
        check('device: a future time is not trusted', !Auth::deviceConfirmationValid($ago(-3600), $now));

        // --- a recent confirmation -----------------------------------------------------------------------------------------------------------
        $_SESSION = [];
        check('no sign-in time: not recent', !Auth::recentlyAuthenticated(900, $now));
        $_SESSION['admin_auth_at'] = $now - 60;
        check('1 minute ago: recent', Auth::recentlyAuthenticated(900, $now));
        $_SESSION['admin_auth_at'] = $now - 900;
        check('exactly 15 minutes: still recent', Auth::recentlyAuthenticated(900, $now));
        $_SESSION['admin_auth_at'] = $now - 901;
        check('15 minutes and a second: not recent', !Auth::recentlyAuthenticated(900, $now));
        $_SESSION['admin_auth_at'] = $now + 3600;
        check('a time in the future is not trusted', !Auth::recentlyAuthenticated(900, $now));
        $_SESSION['admin_auth_at'] = 0;
        check('zero is not recent', !Auth::recentlyAuthenticated(900, $now));
        $_SESSION['admin_auth_at'] = 'abc';
        check('junk is not recent', !Auth::recentlyAuthenticated(900, $now));
        $_SESSION['admin_auth_at'] = $now - 100;
        check('a custom window', Auth::recentlyAuthenticated(300, $now) && !Auth::recentlyAuthenticated(60, $now));
        check('the default window is 30 days', Auth::REAUTH_SECONDS === 30 * 86400);

        // --- the waiting two-factor sign-in --------------------------------------------------------------------------------------------------------
        $_SESSION = [];
        check('no pending sign-in', Auth::pending() === null);
        $_SESSION['pending_2fa'] = ['admin_id' => 5, 'mode' => 'setup', 'remember' => false, 'pw_stamp' => 'x', 'expires' => time() + 60, 'tries' => 0, 'secret' => null];
        check('a live pending sign-in is returned', Auth::pending()['admin_id'] === 5);
        $s1 = Auth::pendingSecret();
        check('a set-up sign-in gets a secret', is_string($s1) && preg_match('/^[A-Z2-7]{32}$/', $s1) === 1);
        check('the secret stays the same on a reload', Auth::pendingSecret() === $s1);
        $_SESSION['pending_2fa']['mode'] = 'verify';
        check('a verify sign-in gets no secret', Auth::pendingSecret() === null);
        $_SESSION['pending_2fa']['expires'] = time() - 1;
        check('an expired pending sign-in is gone', Auth::pending() === null && !isset($_SESSION['pending_2fa']));
        check('verifying with nothing pending fails safely', Auth::verifySecondFactor('123456')['ok'] === false);
        check('confirming a set-up with nothing pending fails safely', Auth::confirmPendingSetup('123456')['ok'] === false);
        $_SESSION['pending_2fa'] = ['admin_id' => 5, 'mode' => 'verify', 'expires' => time() + 60];
        Auth::cancelPending();
        check('cancel drops it', Auth::pending() === null);
        check('a pending sign-in is not a signed-in session', empty($_SESSION['admin_id']));

        // --- the hidden fields that repeat a form -----------------------------------------------------------------------------------------------------
        $html = Auth::replayFields(['csrf_token' => 'abc', 'action' => 'update_roles', 'admin_id' => '7', 'roles' => ['finance', 'organizer'], 'reauth_password' => 'secret', 'reauth_code' => '123456']);
        check('plain fields repeated', strpos($html, 'name="csrf_token" value="abc"') !== false && strpos($html, 'name="action" value="update_roles"') !== false);
        check('a list keeps its shape (roles[])', substr_count($html, 'name="roles[]"') === 2 && strpos($html, 'value="finance"') !== false);
        check('the confirm fields are never repeated', strpos($html, 'reauth') === false && strpos($html, 'secret') === false && strpos($html, '123456') === false);
        $html = Auth::replayFields(['a' => ['b' => 'c', 'd' => ['e' => 'f']]]);
        check('nested keys keep their shape', strpos($html, 'name="a[b]" value="c"') !== false && strpos($html, 'name="a[d][e]" value="f"') !== false, );
        $html = Auth::replayFields(['note' => '"><script>alert(1)</script>', 'x"y' => "a'b"]);
        check('values are escaped', strpos($html, '<script>') === false && strpos($html, '&quot;&gt;&lt;script&gt;') !== false);
        check('names are escaped', strpos($html, 'name="x"y"') === false && strpos($html, 'name="x&quot;y"') !== false);
        check('single quotes in values are escaped', strpos($html, "value=\"a&#039;b\"") !== false);
        check('an empty form repeats nothing', Auth::replayFields([]) === '');
        check('a reauth field name nested deeper is NOT special-cased', strpos(Auth::replayFields(['a' => ['reauth_password' => 'k']]), 'a[reauth_password]') !== false);

        // --- the guard does nothing on GET ---------------------------------------------------------------------------------------------------------------
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SESSION = [];
        Auth::requireRecentAuth();
        check('requireRecentAuth ignores GET (it is a POST guard)', true);
    }
}
