<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for includes/totp.php. No framework, no database, no config:
 *
 * Uses the published test vectors of RFC 6238 (appendix B, SHA-1, secret "12345678901234567890"), which an
 * authenticator app must agree with; the RFC lists 8 digits, we use the last 6 of each. Exits with status 1 if any
 * check fails. Meant to be ported to PHPUnit when that is added.
 */
/** @preserveGlobalState disabled */
final class TotpTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../includes/totp.php';

        $failures = 0; $checks = 0;

        $secret = Totp::base32Encode('12345678901234567890');
        check('base32 of the RFC secret', $secret === 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ');

        // --- RFC 6238 vectors (8-digit codes in the RFC, so compare the last 6) ---------------------------------------------
        foreach ([59 => '94287082', 1111111109 => '07081804', 1111111111 => '14050471', 1234567890 => '89005924',
                  2000000000 => '69279037', 20000000000 => '65353130'] as $time => $rfc) {
            check("RFC vector at $time", Totp::code($secret, $time) === substr($rfc, -6));
        }

        // --- base32 -----------------------------------------------------------------------------------------------------------
        check('base32 round trip', Totp::base32Decode(Totp::base32Encode("\x00\xff\x10abc")) === "\x00\xff\x10abc");
        check('decode ignores case, spaces and dashes', Totp::base32Decode('gezd gnbv-GY3TQOJQ') === '1234567890');
        check('decode refuses other characters', Totp::base32Decode('GEZD1') === null && Totp::base32Decode('GEZD!') === null);
        check('decode of nothing is null', Totp::base32Decode('') === null && Totp::base32Decode(' - ') === null);
        $s = Totp::generateSecret();
        check('generated secret: 32 base32 characters (160 bits)', preg_match('/^[A-Z2-7]{32}$/', $s) === 1);
        check('generated secrets differ', Totp::generateSecret() !== Totp::generateSecret());
        $threw = false; try { Totp::code('not base32!', 59); } catch (InvalidArgumentException $e) { $threw = true; }
        check('a bad secret throws instead of giving a code', $threw);

        // --- verify: the window -------------------------------------------------------------------------------------------------
        $t = 1700000000; $step = intdiv($t, 30);
        $now = Totp::code($secret, $t);
        check('current code accepted', Totp::verify($secret, $now, null, $m, $t) && $m === $step);
        check('previous step accepted (clock behind)', Totp::verify($secret, Totp::codeForStep($secret, $step - 1), null, $m, $t) && $m === $step - 1);
        check('next step accepted (clock ahead)', Totp::verify($secret, Totp::codeForStep($secret, $step + 1), null, $m, $t) && $m === $step + 1);
        check('two steps old refused', !Totp::verify($secret, Totp::codeForStep($secret, $step - 2), null, $m, $t) && $m === null);
        check('two steps ahead refused', !Totp::verify($secret, Totp::codeForStep($secret, $step + 2), null, $m, $t));
        check('wrong code refused', !Totp::verify($secret, $now === '000000' ? '000001' : '000000', null, $m, $t));

        // --- verify: a code is never accepted twice -----------------------------------------------------------------------------
        check('the step already used is refused', !Totp::verify($secret, $now, $step, $m, $t) && $m === null);
        check('an older step than the last used is refused', !Totp::verify($secret, Totp::codeForStep($secret, $step - 1), $step, $m, $t));
        check('a later step than the last used is fine', Totp::verify($secret, Totp::codeForStep($secret, $step + 1), $step, $m, $t) && $m === $step + 1);
        check('last used one step back: the current code is fine', Totp::verify($secret, $now, $step - 1, $m, $t));

        // --- verify: input shape ----------------------------------------------------------------------------------------------------
        check('spaces ignored', Totp::verify($secret, substr($now, 0, 3) . ' ' . substr($now, 3), null, $m, $t));
        check('dash ignored', Totp::verify($secret, substr($now, 0, 3) . '-' . substr($now, 3), null, $m, $t));
        check('surrounding space ignored', Totp::verify($secret, "  $now\n", null, $m, $t));
        check('too short refused', !Totp::verify($secret, substr($now, 0, 5), null, $m, $t));
        check('too long refused', !Totp::verify($secret, $now . '0', null, $m, $t));
        check('letters refused', !Totp::verify($secret, 'abcdef', null, $m, $t));
        check('empty refused', !Totp::verify($secret, '', null, $m, $t));
        check('a code with leading zeros keeps them', strlen(Totp::codeForStep($secret, 1)) === 6);

        // --- the QR text -------------------------------------------------------------------------------------------------------------
        $uri = Totp::uri('ABCDEFGH', 'a+b@example.org', 'DCW Engage');
        check('uri scheme and type', strpos($uri, 'otpauth://totp/') === 0);
        check('uri carries the secret, issuer, digits and period', strpos($uri, 'secret=ABCDEFGH') !== false && strpos($uri, 'issuer=DCW%20Engage') !== false && strpos($uri, 'digits=6') !== false && strpos($uri, 'period=30') !== false);
        check('uri escapes the account', strpos($uri, 'a%2Bb%40example.org') !== false);

        // --- the compact address for the small QR encoder -------------------------------------------------------------------------------
        require_once ENGAGE_TESTS_DIR . '/../includes/qr.php';
        $sec = Totp::generateSecret();
        $short = Totp::compactUri($sec, 'asha@dcwwiki.org');
        check('compact uri: issuer and account in the label', strpos($short, 'otpauth://totp/DCW:asha@dcwwiki.org?secret=' . $sec) === 0 && substr($short, -11) === '&issuer=DCW');
        check('compact uri: fits the QR encoder', strlen($short) <= 106 && QrCode::matrix($short)['size'] > 0);
        $long = Totp::compactUri($sec, str_repeat('very.long.name', 6) . '@dcwwiki.org');
        check('compact uri: a long address falls back to the issuer alone', strpos($long, 'otpauth://totp/DCW?secret=') === 0 && strlen($long) <= 106);
        check('compact uri: the fallback still draws', QrCode::matrix($long)['size'] > 0);
        $edge = Totp::compactUri($sec, str_repeat('a', 36 - strlen('@x.org')) . '@x.org');
        check('compact uri: an address at the limit keeps its label', strpos($edge, 'DCW:') !== false && strlen($edge) <= 106);
        check('compact uri: odd characters in the account are escaped', strpos(Totp::compactUri($sec, "a b&c=d?e@x.org"), 'a%20b%26c%3Dd%3Fe@x.org') !== false);
        check('compact uri: a code from its secret still matches the app', Totp::code($sec, 59) === Totp::code(Totp::base32Encode(Totp::base32Decode($sec)), 59));
    }
}
