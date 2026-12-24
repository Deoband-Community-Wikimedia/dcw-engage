<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for includes/member_email_flow.php (the rules behind /admin/email-member). No framework needed:
 *
 * Touches no database and sends nothing. Covers:
 *   - the checks a send and a preview share (em_compose_error)
 *   - the live preview's answer (em_preview_payload) and who may use it (em_live_preview_gate)
 *   - that the audit log names the PDF exactly as the member receives it (em_audit_detail against
 *     MemberMessageMail::outgoing(), the array send() hands to the mailer)
 *   - that the preview is the email body byte for byte
 * Exits with status 1 if any check fails. Meant to be ported to PHPUnit when that is added.
 */
/** @preserveGlobalState disabled */
final class MemberEmailFlowTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../includes/member_email_flow.php';

        // The builder reads the site address from includes/config.php. When there is none (a fresh checkout, CI), use the
        // example file for this run and remove it again afterwards; a real config.php is never touched.
        $configFile = ENGAGE_TESTS_DIR . '/../includes/config.php';
        if (!is_file($configFile) && copy(ENGAGE_TESTS_DIR . '/../includes/config.example.php', $configFile)) {
            register_shutdown_function(static function () use ($configFile) { @unlink($configFile); });
        }

        $failures = 0;
        $checks = 0;

        $asha = ['member_id' => 'A48213977', 'name' => 'Asha Verma', 'email' => 'asha@example.org', 'struck' => false];

        // --- em_compose_error -----------------------------------------------------------------------------------------
        check('fine', em_compose_error($asha, 'Hello', 'Body') === '');
        check('no member', em_compose_error(null, 'Hello', 'Body') === 'Choose a member first.');
        check('struck off', strpos(em_compose_error(['struck' => true] + $asha, 'Hello', 'Body'), 'struck off') !== false);
        check('no valid address', strpos(em_compose_error(['email' => 'nope'] + $asha, 'Hello', 'Body'), 'no valid email') !== false);
        check('empty subject', strpos(em_compose_error($asha, '', 'Body'), 'subject') !== false);
        check('subject at the limit', em_compose_error($asha, str_repeat('s', EM_SUBJECT_MAX), 'Body') === '');
        check('subject over the limit', em_compose_error($asha, str_repeat('s', EM_SUBJECT_MAX + 1), 'Body') !== '');
        check('empty message', strpos(em_compose_error($asha, 'Hello', ''), 'message') !== false);
        check('message at the limit', em_compose_error($asha, 'Hello', str_repeat('m', EM_BODY_MAX)) === '');
        check('message over the limit', em_compose_error($asha, 'Hello', str_repeat('m', EM_BODY_MAX + 1)) !== '');
        check('limit counts characters, not bytes', em_compose_error($asha, 'Hello', str_repeat('é', EM_BODY_MAX)) === '');
        check('live preview: empty subject is fine while typing', em_compose_error($asha, '', 'Body', false) === '');
        check('live preview: a too-long subject is still refused', em_compose_error($asha, str_repeat('s', EM_SUBJECT_MAX + 1), 'Body', false) !== '');

        // --- cleaning -------------------------------------------------------------------------------------------------
        check('subject: control characters become spaces', em_clean_subject("Hi\r\nBcc: x@y.z") === 'Hi Bcc: x@y.z');
        check('message: line breaks are normalised', em_clean_message("a\r\nb\rc ") === "a\nb\nc");

        // --- doc type -------------------------------------------------------------------------------------------------
        $att = [];
        check('known doc type accepted', em_apply_doc_type($att, 'certificate', '') === '' && $att['doc_type'] === 'certificate');
        $att = [];
        check('unknown doc type refused', em_apply_doc_type($att, 'invoice', '') !== '' && !isset($att['doc_type']));
        $att = [];
        em_apply_doc_type($att, 'other', "  Bona\x00fide\nLetter  " . str_repeat('x', 200));
        check('doc_other: control characters removed', strpos($att['doc_other'], "\x00") === false && strpos($att['doc_other'], "\n") === false);
        check('doc_other: limited in length', mb_strlen($att['doc_other']) <= EM_DOC_OTHER_MAX);

        // --- live preview: who may use it -----------------------------------------------------------------------------
        check('gate: signed out is 401', em_live_preview_gate(false, false, true)[0] === 401);
        check('gate: signed out is 401 even with a good token', em_live_preview_gate(false, true, true)[0] === 401);
        check('gate: wrong role is 403', em_live_preview_gate(true, false, true)[0] === 403);
        check('gate: bad CSRF token is 403', em_live_preview_gate(true, true, false)[0] === 403);
        check('gate: allowed', em_live_preview_gate(true, true, true) === null);
        check('gate: refusals are JSON-shaped', em_live_preview_gate(false, false, false)[1]['ok'] === false);

        // The live preview's rate limit, on an in-memory database.
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE rate_limit_hits (
            id INTEGER PRIMARY KEY AUTOINCREMENT, bucket TEXT NOT NULL, key_hash TEXT NOT NULL, hit_at TEXT NOT NULL)');
        RateLimiter::useConnection($pdo);
        $allowed = 0;
        for ($i = 0; $i < EM_PREVIEW_MAX; $i++) {
            if (em_live_preview_throttle(1) === null) $allowed++;
        }
        check('throttle: allows up to the limit', $allowed === EM_PREVIEW_MAX);
        $limited = em_live_preview_throttle(1);
        check('throttle: then 429', $limited !== null && $limited[0] === 429 && $limited[1]['ok'] === false);
        check('throttle: says how long to wait', $limited !== null && $limited[1]['retry_after'] > 0 && $limited[1]['retry_after'] <= EM_PREVIEW_WINDOW);
        check('throttle: refused requests are not counted', (int) $pdo->query('SELECT COUNT(*) FROM rate_limit_hits')->fetchColumn() === EM_PREVIEW_MAX);
        check('throttle: another account is unaffected', em_live_preview_throttle(2) === null);
        RateLimiter::useConnection(null);

        // --- live preview: the answer ---------------------------------------------------------------------------------
        [$st, $p] = em_preview_payload($asha, 'Hello', 'Dear friend, **bold** text', '', '', false);
        check('preview ok: 200', $st === 200 && $p['ok'] === true);
        check('preview: greets the member by the name looked up on the server', strpos($p['html'], 'Asha') !== false);
        check('preview: bold rendered', strpos($p['html'], '<strong>bold</strong>') !== false);
        check('preview: no attachment row without a file', $p['file'] === '');
        check('preview: subject returned cleaned', $p['subject'] === 'Hello');

        [$st, $p] = em_preview_payload($asha, '', 'Body only', '', '', false);
        check('preview: no subject yet is fine', $st === 200 && $p['subject'] === '');

        [$st, $p] = em_preview_payload($asha, 'Hello', str_repeat('m', EM_BODY_MAX + 1), '', '', false);
        check('preview: body over EM_BODY_MAX is 422', $st === 422 && $p['ok'] === false);
        [$st] = em_preview_payload($asha, 'Hello', str_repeat('m', EM_BODY_MAX * 4 + 1), '', '', false);
        check('preview: absurdly large body is refused early', $st === 422);
        [$st] = em_preview_payload($asha, 'Hello', '   ', '', '', false);
        check('preview: blank message is 422', $st === 422);
        [$st] = em_preview_payload(null, 'Hello', 'Body', '', '', false);
        check('preview: no such member is 422', $st === 422);
        [$st] = em_preview_payload(['struck' => true] + $asha, 'Hello', 'Body', '', '', false);
        check('preview: struck-off member is 422', $st === 422);

        [$st, $p] = em_preview_payload($asha, 'Hello', 'Body', 'support_letter', '', true);
        check('preview with a chosen file: shows the final name', $st === 200 && $p['file'] === 'Asha Verma - Support Letter.pdf');
        check('preview with a chosen file: attachment row in the html', strpos($p['html'], 'Asha Verma - Support Letter.pdf') !== false);
        [$st, $p] = em_preview_payload($asha, 'Hello', 'Body', 'other', 'Bonafide Letter', true);
        check('preview: Other uses the typed name', $p['file'] === 'Asha Verma - Bonafide Letter.pdf');
        [$st] = em_preview_payload($asha, 'Hello', 'Body', 'invoice', '', true);
        check('preview: bad doc type with a file is 422', $st === 422);
        [$st, $p] = em_preview_payload($asha, 'Hello', 'Body', 'invoice', '', false);
        check('preview: doc type is not checked when no file is chosen', $st === 200 && $p['file'] === '');

        [$st, $p] = em_preview_payload($asha, 'Hello', '<script>alert(1)</script> *x*', '', '', false);
        check('preview: typed HTML is escaped', strpos($p['html'], '<script>alert(1)</script>') === false && strpos($p['html'], '&lt;script&gt;') !== false);

        // --- the preview is the email body, byte for byte -------------------------------------------------------------
        foreach ([
            ['Hello', "Line one\n\n- a\n- b\n\n[site](https://example.org) and **bold**", null],
            ['Letter', 'Please see the attached letter.', ['doc_type' => 'support_letter', 'doc_other' => '']],
            ['Other', 'Text', ['doc_type' => 'other', 'doc_other' => 'Bonafide: Letter?']],
        ] as [$subject, $message, $attachment]) {
            $sentAtt = $attachment === null ? null : $attachment + ['path' => '/tmp/none.pdf', 'size' => 10, 'sha' => 'abc'];
            $out = MemberMessageMail::outgoing($asha['email'], $asha['name'], $subject, $message, $sentAtt);
            // CoreMail::send() gives PHPMailer template(html, header_sub, footer_note) with no footer_note.
            $body = CoreMail::template($out['html'], $out['header_sub'] ?? null, $out['footer_note'] ?? null);
            [, $p] = em_preview_payload($asha, $subject, $message, (string) ($attachment['doc_type'] ?? ''), (string) ($attachment['doc_other'] ?? ''), $attachment !== null);
            check("preview html is the sent body byte for byte ($subject)", $p['html'] === $body);
        }

        // --- the audit log names the PDF exactly as the member receives it --------------------------------------------
        $cases = [
            ['Asha Verma',                         ['doc_type' => 'support_letter']],
            ['Asha Verma',                         ['doc_type' => 'certificate']],
            ['Asha Verma',                         ['doc_type' => 'statement']],
            ['Asha Verma',                         ['doc_type' => 'other', 'doc_other' => 'Bonafide Letter']],
            ['Asha Verma',                         ['doc_type' => 'other', 'doc_other' => '']],
            ['Asha Verma',                         ['doc_type' => 'nope']],
            ['Asha Verma (21)',                    ['doc_type' => 'certificate']],                       // typed age is dropped
            ['Asha: "The/Great" Verma',            ['doc_type' => 'other', 'doc_other' => 'A/B:C*D?']], // characters that break file names
            [str_repeat('Long Name ', 20),         ['doc_type' => 'other', 'doc_other' => str_repeat('Doc ', 30)]],   // 80-character cap
            ['',                                   ['doc_type' => 'support_letter']],                    // no name on file
            ['आशा वर्मा',                            ['doc_type' => 'other', 'doc_other' => 'प्रमाण पत्र']],             // non-Latin
        ];
        foreach ($cases as $i => [$memberName, $docAtt]) {
            $att = $docAtt + ['path' => '/tmp/none.pdf', 'type' => 'application/pdf', 'size' => 1234, 'sha' => 'abcdef012345'];
            $out  = MemberMessageMail::outgoing('a@example.org', $memberName, 'Subject', 'Body', $att);
            $sent = $out['attachments'][0]['name'];
            $detail = em_audit_detail($memberName, 'Subject', $att);
            check("case $i: audit names the sent file ($sent)", strpos($detail, "PDF: $sent, 1234 bytes, sha256 abcdef012345") !== false);
            check("case $i: sent name is a .pdf, one line, at most 80 characters",
                substr($sent, -4) === '.pdf' && !preg_match('/[\x00-\x1F]/', $sent) && mb_strlen($sent) <= 80);
        }
        check('audit: no attachment is recorded as such', strpos(em_audit_detail('Asha', 'Subject', null), 'no attachment') !== false);
        check('audit: never holds the message text', strpos(em_audit_detail('Asha', 'Subject', null), 'Body') === false);
        check('audit: stays within the 500-character column', mb_strlen(em_audit_detail(str_repeat('N', 300), str_repeat('S', 150), ['doc_type' => 'other', 'doc_other' => str_repeat('D', 60), 'size' => 1, 'sha' => 'x'])) <= 500);
        $none = MemberMessageMail::outgoing('a@example.org', 'Asha', 'Subject', 'Body', null);
        check('outgoing without a PDF has no attachments', !isset($none['attachments']));
    }
}
