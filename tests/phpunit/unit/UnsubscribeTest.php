<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for the unsubscribe link in bulk announcements (includes/unsubscribe.php, models/MemberBulkMailModel.php and the
 * email built by MemberMessageMail). No framework, no config.php, no real database:
 *
 * Uses a throw-away encryption key and an in-memory SQLite database (needs pdo_sqlite). Covers the signed token (cannot be
 * made for another member, tampered with or guessed), the link, opting out and back in (twice is harmless), who is left out
 * of a bulk email, and what the email contains: the link and headers on announcements, and nothing on one-to-one messages.
 * Exits with status 1 if any check fails. Meant to be ported to PHPUnit when that is added.
 */
/** @preserveGlobalState disabled */
final class UnsubscribeTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../includes/unsubscribe.php';
        require ENGAGE_TESTS_DIR . '/../models/MemberBulkMailModel.php';
        require ENGAGE_TESTS_DIR . '/../includes/mail/MemberMessageMail.php';

        // The mail builder reads the site address from includes/config.php; use the example for this run if there is none.
        $configFile = ENGAGE_TESTS_DIR . '/../includes/config.php';
        if (!is_file($configFile) && copy(ENGAGE_TESTS_DIR . '/../includes/config.example.php', $configFile)) {
            register_shutdown_function(static function () use ($configFile) { @unlink($configFile); });
        }

        $failures = 0; $checks = 0;

        Crypto::useKeyForTests(random_bytes(32));
        $BASE = 'https://engage.example.org';

        // --- the token ---------------------------------------------------------------------------------------------------------
        $t = BulkUnsubscribe::token('A00000001');
        check('token: 32 hex characters', preg_match('/^[a-f0-9]{32}$/', $t) === 1);
        check('token: the same every time (links in old emails keep working)', $t === BulkUnsubscribe::token('A00000001'));
        check('token: case of the Member ID does not matter', $t === BulkUnsubscribe::token('a00000001'));
        check('token: differs per member', $t !== BulkUnsubscribe::token('A00000002'));
        check('verify: the right token', BulkUnsubscribe::verify('A00000001', $t));
        check('verify: another member\'s token is refused', !BulkUnsubscribe::verify('A00000002', $t));
        check('verify: one changed character is refused', !BulkUnsubscribe::verify('A00000001', substr($t, 0, 31) . ($t[31] === 'a' ? 'b' : 'a')));
        check('verify: uppercase token is refused (exact form only)', !BulkUnsubscribe::verify('A00000001', strtoupper($t)));
        check('verify: empty, short, long and junk tokens are refused', !BulkUnsubscribe::verify('A00000001', '') && !BulkUnsubscribe::verify('A00000001', substr($t, 0, 16)) && !BulkUnsubscribe::verify('A00000001', $t . '0') && !BulkUnsubscribe::verify('A00000001', str_repeat('z', 32)));
        check('verify: a bad Member ID is refused', !BulkUnsubscribe::verify('', $t) && !BulkUnsubscribe::verify("A0000'0001", $t) && !BulkUnsubscribe::verify(str_repeat('A', 30), $t));
        check('verify: an array or odd input never throws', !BulkUnsubscribe::verify('A00000001', '%00'));
        Crypto::useKeyForTests(random_bytes(32));
        check('a token from another key is refused (the key is the secret)', !BulkUnsubscribe::verify('A00000001', $t));
        check('token needs a Member ID', (function () { try { BulkUnsubscribe::token(''); return false; } catch (InvalidArgumentException $e) { return true; } })());
        check('available() is true with a key', BulkUnsubscribe::available());

        check('cleanId', BulkUnsubscribe::cleanId(' a00000001 ') === 'A00000001' && BulkUnsubscribe::cleanId('A-1') === '' && BulkUnsubscribe::cleanId('') === '');

        $url = BulkUnsubscribe::url('a00000001', $BASE . '/');
        check('url: address, Member ID and token', $url === $BASE . '/unsubscribe?m=A00000001&t=' . BulkUnsubscribe::token('A00000001'));
        check('url: no double slash from a trailing slash', strpos($url, '.org//') === false);
        check('url: holds nothing but the Member ID and the token (no name, no email)', preg_match('~^https://[^/]+/unsubscribe\?m=[A-Z0-9]+&t=[a-f0-9]{32}$~', $url) === 1);

        // --- opt out / opt in -----------------------------------------------------------------------------------------------------
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec("CREATE TABLE members (id INTEGER PRIMARY KEY AUTOINCREMENT, member_id TEXT, full_name TEXT, email TEXT, chapter TEXT, status TEXT)");
        $pdo->exec("CREATE TABLE member_strikes (id INTEGER PRIMARY KEY AUTOINCREMENT, member_id TEXT, lifted_at TEXT)");
        $pdo->exec("CREATE TABLE member_bulk_emails (id INTEGER PRIMARY KEY AUTOINCREMENT, subject TEXT, body TEXT, audience TEXT, created_by TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, status TEXT DEFAULT 'queued', total INTEGER DEFAULT 0, attachment_path TEXT, attachment_size INTEGER, attachment_sha TEXT, doc_type TEXT DEFAULT '', doc_other TEXT DEFAULT '')");
        $pdo->exec("CREATE TABLE member_bulk_recipients (id INTEGER PRIMARY KEY AUTOINCREMENT, bulk_id INTEGER, member_id TEXT, email TEXT, name TEXT DEFAULT '', status TEXT DEFAULT 'pending', attempts INTEGER DEFAULT 0, sent_at TEXT, UNIQUE (bulk_id, email))");
        foreach ([['A00000001', 'Asha Verma', 'asha@example.org'], ['A00000002', 'Bilal Khan', 'bilal@example.org'], ['A00000003', 'Chitra Rao', 'chitra@example.org']] as $r) {
            $pdo->prepare("INSERT INTO members (member_id, full_name, email, chapter, status) VALUES (?,?,?,'generic','active')")->execute($r);
        }
        $m = new MemberBulkMailModel($pdo, sys_get_temp_dir());

        check('before the migration: not ready, nobody is opted out, and nothing breaks', !$m->optoutReady() && $m->optedOutIds() === [] && !$m->isOptedOut('A00000001') && count($m->recipients('all')) === 3);

        $pdo->exec("CREATE TABLE member_bulk_optout (member_id TEXT PRIMARY KEY, opted_out_at TEXT NOT NULL, source TEXT NOT NULL DEFAULT 'link')");
        check('after the migration: ready', $m->optoutReady());

        $m->optOut('A00000002', 'link');
        check('opt out: recorded', $m->isOptedOut('A00000002') && $m->optedOutIds() === ['A00000002']);
        $m->optOut('A00000002', 'one-click');
        check('opt out twice: still one row, first source kept', (int) $pdo->query('SELECT COUNT(*) FROM member_bulk_optout')->fetchColumn() === 1 && $pdo->query("SELECT source FROM member_bulk_optout")->fetchColumn() === 'link');
        check('others are not affected', !$m->isOptedOut('A00000001') && !$m->isOptedOut('A00000003'));
        check('time recorded in UTC', preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', (string) $pdo->query('SELECT opted_out_at FROM member_bulk_optout')->fetchColumn()) === 1);

        $ids = fn(array $people) => array_column($people, 'member_id');
        check('recipients leave the unsubscribed member out', $ids($m->recipients('all')) === ['A00000001', 'A00000003']);
        check('a hand-picked list cannot bring them back', $ids($m->recipients('all', ['A00000001', 'A00000002'])) === ['A00000001']);
        [$bid, $n] = $m->queue('Hello', 'Body', 'all', 'owner@example.org');
        check('queueing leaves them out and counts correctly', $n === 2 && $pdo->query("SELECT COUNT(*) FROM member_bulk_recipients WHERE member_id = 'A00000002'")->fetchColumn() == 0);

        // someone unsubscribes AFTER the message was queued: the cron's check at send time sees it
        $m->optOut('A00000003', 'link');
        check('opted out after queueing: the send-time check sees it', $m->isOptedOut('A00000003'));

        $m->optIn('A00000002');
        check('subscribe again: back in the recipients', !$m->isOptedOut('A00000002') && in_array('A00000002', $ids($m->recipients('all')), true));
        $m->optIn('A00000002');
        check('subscribe again twice is harmless', !$m->isOptedOut('A00000002'));

        // --- the email ------------------------------------------------------------------------------------------------------------------
        $link = BulkUnsubscribe::url('A00000001', $BASE);
        $out = MemberMessageMail::outgoing('asha@example.org', 'Asha Verma', 'News', "Dear member,\n\nSomething **new**.", null, $link);
        check('announcement: link in the html (escaped)', strpos($out['html'], 'href=\'' . str_replace('&', '&amp;', $link) . '\'') !== false);
        check('announcement: the visible words', strpos($out['html'], 'Unsubscribe from announcements') !== false && strpos($out['html'], 'sign-in codes') !== false);
        check('announcement: link in the plain-text part', strpos($out['alt'], "\n" . $link . "\n") !== false);
        check('announcement: List-Unsubscribe header holds the link in angle brackets', ($out['headers']['List-Unsubscribe'] ?? '') === '<' . $link . '>');
        check('announcement: one-click header (RFC 8058)', ($out['headers']['List-Unsubscribe-Post'] ?? '') === 'List-Unsubscribe=One-Click');
        check('announcement: marked as bulk', ($out['headers']['Precedence'] ?? '') === 'bulk');
        check('announcement: no header holds a line break', count(array_filter($out['headers'], fn($v) => preg_match('/[\r\n]/', $v))) === 0);
        check('announcement: the link is for this member only (token matches)', strpos($link, BulkUnsubscribe::token('A00000001')) !== false && strpos($out['alt'], BulkUnsubscribe::token('A00000002')) === false);

        $one = MemberMessageMail::outgoing('asha@example.org', 'Asha Verma', 'Hi', 'A message just for you.', null, null);
        check('one-to-one message: no link in the html', stripos($one['html'], 'unsubscribe') === false);
        check('one-to-one message: no link in the plain text', stripos($one['alt'], 'unsubscribe') === false);
        check('one-to-one message: no extra headers', !isset($one['headers']));

        $pv = MemberMessageMail::preview('Member Name', 'News', "Dear member,\n\nSomething **new**.", null, $link);
        check('preview shows the footer as sent', strpos($pv['html'], 'Unsubscribe from announcements') !== false);
        $body = CoreMail::template($out['html'], $out['header_sub'] ?? null, $out['footer_note'] ?? null);
        $pv2 = MemberMessageMail::preview('Asha Verma', 'News', "Dear member,\n\nSomething **new**.", null, $link);
        check('preview is the sent body byte for byte, link included', $pv2['html'] === $body);
        check('preview without a link has none', stripos(MemberMessageMail::preview('X', 'S', 'B')['html'], 'unsubscribe') === false);

        $evil = MemberMessageMail::outgoing('a@example.org', 'A', 'S', 'B', null, "https://x.example/u?m=A1&t=\"><script>alert(1)</script>");
        check('a hostile link cannot break out of the href', strpos($evil['html'], '<script>') === false);
    }
}
