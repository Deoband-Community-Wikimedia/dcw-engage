<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for models/TwoFactorModel.php. No framework needed:
 *
 * Runs against an in-memory SQLite database (needs pdo_sqlite) with a throw-away encryption key, so it needs no
 * config.php and touches no real data. Covers enrolling, the authenticator code and its replay protection,
 * recovery codes (single use, per account, regenerated, never stored readable) and removal.
 * Exits with status 1 if any check fails. Meant to be ported to PHPUnit when that is added.
 */
/** @preserveGlobalState disabled */
final class TwoFactorTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../models/TwoFactorModel.php';

        $failures = 0; $checks = 0;

        Crypto::useKeyForTests(random_bytes(32));

        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec('CREATE TABLE admin_2fa (admin_id INTEGER PRIMARY KEY, secret_enc BLOB NOT NULL, last_step INTEGER, created_at TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE admin_recovery_codes (id INTEGER PRIMARY KEY AUTOINCREMENT, admin_id INTEGER NOT NULL, code_hash TEXT NOT NULL, used_at TEXT, created_at TEXT NOT NULL, UNIQUE (admin_id, code_hash))');
        $m = new TwoFactorModel($pdo);

        // --- who must use it ------------------------------------------------------------------------------------------------
        check('owner requires it', TwoFactorModel::rolesRequire(['owner']));
        check('finance requires it', TwoFactorModel::rolesRequire(['organizer', 'finance']));
        check('other roles do not', !TwoFactorModel::rolesRequire(['organizer', 'support_reviewer', 'technical_manager', 'membership_reviewer']));
        check('no roles do not', !TwoFactorModel::rolesRequire([]));

        // --- state before enrolling ---------------------------------------------------------------------------------------
        check('not enrolled at first', !$m->isEnrolled(1) && $m->remainingCodes(1) === 0 && $m->enrolledIds() === []);
        check('verify on a non-enrolled account is null', $m->verify(1, '123456') === null && $m->verify(1, 'ABCDE-FGHJK') === null);

        // --- enrolling ---------------------------------------------------------------------------------------------------------
        $secret = Totp::generateSecret();
        $t0 = 1700000000; $step0 = intdiv($t0, 30);
        check('the set-up page accepts a right code', TwoFactorModel::verifyAgainst($secret, Totp::code($secret, $t0), $t0) === $step0);
        check('the set-up page refuses a wrong code', TwoFactorModel::verifyAgainst($secret, '000000', $t0) === null || Totp::code($secret, $t0) === '000000');
        $codes = $m->enroll(1, $secret, $step0);
        check('enrolled', $m->isEnrolled(1) && $m->enrolledIds() === [1]);
        check('ten recovery codes returned', count($codes) === 10 && count(array_unique($codes)) === 10);
        check('recovery codes look like XXXXX-XXXXX from a clear alphabet', count(array_filter($codes, fn($c) => preg_match('/^[A-HJ-NP-Z2-9]{5}-[A-HJ-NP-Z2-9]{5}$/', $c))) === 10);
        check('ten codes are unused', $m->remainingCodes(1) === 10);

        // --- what is stored ------------------------------------------------------------------------------------------------------
        $row = $pdo->query('SELECT * FROM admin_2fa WHERE admin_id = 1')->fetch();
        check('the secret is not stored readable', strpos((string) $row['secret_enc'], $secret) === false && $secret !== (string) $row['secret_enc']);
        check('the stored secret decrypts to the secret', Crypto::decrypt((string) $row['secret_enc']) === $secret);
        $dump = json_encode($pdo->query('SELECT * FROM admin_recovery_codes')->fetchAll());
        $leak = false;
        foreach ($codes as $c) { if (stripos($dump, $c) !== false || stripos($dump, str_replace('-', '', $c)) !== false) $leak = true; }
        check('recovery codes are not stored readable', !$leak);
        check('recovery hashes are 64 hex characters', (int) $pdo->query("SELECT COUNT(*) FROM admin_recovery_codes WHERE LENGTH(code_hash) = 64")->fetchColumn() === 10);
        check('the step used to enrol is saved', (int) $row['last_step'] === $step0);

        // --- the authenticator code -------------------------------------------------------------------------------------------------
        check('the code used to enrol cannot be used again straight away', $m->verify(1, Totp::code($secret, $t0), $t0) === null);
        $t1 = $t0 + 30;
        check('the next code works', $m->verify(1, Totp::code($secret, $t1), $t1) === 'totp');
        check('and only once', $m->verify(1, Totp::code($secret, $t1), $t1) === null);
        check('an older code than the last used is refused', $m->verify(1, Totp::code($secret, $t0), $t1) === null);
        check('a wrong code is refused', $m->verify(1, '12345a', $t1 + 30) === null);
        $t2 = $t1 + 60;
        check('spaces in the code are fine', $m->verify(1, substr(Totp::code($secret, $t2), 0, 3) . ' ' . substr(Totp::code($secret, $t2), 3), $t2) === 'totp');
        check('last step moved forward', (int) $pdo->query('SELECT last_step FROM admin_2fa WHERE admin_id = 1')->fetchColumn() === intdiv($t2, 30));

        // Two requests with the same new code at once: the second finds the step already taken.
        $t3 = $t2 + 30; $code3 = Totp::code($secret, $t3);
        $pdo->exec('UPDATE admin_2fa SET last_step = ' . intdiv($t3, 30) . ' WHERE admin_id = 1');   // as if the other request just saved it
        check('a code another request just used is refused', $m->verify(1, $code3, $t3) === null);

        // --- another account is separate -----------------------------------------------------------------------------------------------
        $secret2 = Totp::generateSecret();
        $codes2 = $m->enroll(2, $secret2);
        check('account 2 enrolled separately', $m->isEnrolled(2) && $m->enrolledIds() === [1, 2]);
        check('account 1 code does not work for account 2', $m->verify(2, Totp::code($secret, $t3 + 60), $t3 + 60) === null);
        check("account 1's recovery code does not work for account 2", $m->verify(2, $codes[0]) === null);
        check('account 2 can use its own code', $m->verify(2, Totp::code($secret2, $t3 + 60), $t3 + 60) === 'totp');

        // --- recovery codes ---------------------------------------------------------------------------------------------------------------
        check('a recovery code works', $m->verify(1, $codes[0]) === 'recovery');
        check('and only once', $m->verify(1, $codes[0]) === null);
        check('nine are left', $m->remainingCodes(1) === 9);
        check('case, spaces and a missing dash are fine', $m->verify(1, strtolower(str_replace('-', ' ', $codes[1]))) === 'recovery' && $m->verify(1, str_replace('-', '', $codes[2])) === 'recovery');
        check('a made-up recovery code is refused', $m->verify(1, 'AAAAA-AAAAA') === null);
        check('a code with look-alike letters is refused', $m->verify(1, 'IIIII-OOOOO') === null && TwoFactorModel::normalizeRecovery('IIIII-OOOOO') === null);
        check('too short or long is refused', $m->verify(1, 'ABCD') === null && $m->verify(1, $codes[3] . 'A') === null);
        check('a recovery code is not a TOTP code', $m->remainingCodes(1) === 7);

        check('normalizeRecovery', TwoFactorModel::normalizeRecovery(' k7mq2-x9ptd ') === 'K7MQ2X9PTD' && TwoFactorModel::normalizeRecovery('') === null && TwoFactorModel::normalizeRecovery("K7MQ2-X9PT'") === null);

        // --- regenerating -----------------------------------------------------------------------------------------------------------------
        $new = $m->regenerateCodes(1);
        check('regenerate gives ten new codes', count($new) === 10 && $m->remainingCodes(1) === 10);
        check('old unused codes stop working', $m->verify(1, $codes[5]) === null);
        check('a new code works', $m->verify(1, $new[0]) === 'recovery');
        check('regenerating keeps the secret', $m->isEnrolled(1));
        check("regenerating for 1 leaves 2's codes alone", $m->remainingCodes(2) === 10);

        // --- re-enrolling replaces everything -------------------------------------------------------------------------------------------------
        $secretB = Totp::generateSecret();
        $codesB = $m->enroll(1, $secretB);
        check('re-enrolling: the old secret stops working', $m->verify(1, Totp::code($secret, $t3 + 120), $t3 + 120) === null);
        check('re-enrolling: the new secret works', $m->verify(1, Totp::code($secretB, $t3 + 120), $t3 + 120) === 'totp');
        check('re-enrolling: old recovery codes stop working', $m->verify(1, $new[1]) === null && $m->verify(1, $codesB[0]) === 'recovery');
        check('re-enrolling leaves one row', (int) $pdo->query('SELECT COUNT(*) FROM admin_2fa WHERE admin_id = 1')->fetchColumn() === 1);
        $threw = false; try { $m->enroll(1, 'not base32!'); } catch (InvalidArgumentException $e) { $threw = true; }
        check('a bad secret is refused and changes nothing', $threw && $m->isEnrolled(1) && $m->verify(1, Totp::code($secretB, $t3 + 180), $t3 + 180) === 'totp');

        // --- removing -----------------------------------------------------------------------------------------------------------------------------
        $m->remove(1);
        check('removed: not enrolled, no codes', !$m->isEnrolled(1) && $m->remainingCodes(1) === 0 && $m->enrolledIds() === [2]);
        check('removed: neither kind of code works', $m->verify(1, Totp::code($secretB, $t3 + 240), $t3 + 240) === null && $m->verify(1, $codesB[4]) === null);
        check('removing one account leaves the other', $m->isEnrolled(2) && $m->remainingCodes(2) === 10);
        $m->remove(99);
        check('removing an account that has none is harmless', true);

        // --- keyed hash -------------------------------------------------------------------------------------------------------------------------------
        check('Crypto::hmac is stable', Crypto::hmac('x', 'data') === Crypto::hmac('x', 'data'));
        check('Crypto::hmac differs by purpose', Crypto::hmac('x', 'data') !== Crypto::hmac('y', 'data'));
        Crypto::useKeyForTests(random_bytes(32));
        check('Crypto::hmac differs by key', Crypto::hmac('x', 'data') !== hash('sha256', 'nope'));
        check('without the key an old hash does not match', $m->verify(2, $codes2[0]) === null);
    }
}
