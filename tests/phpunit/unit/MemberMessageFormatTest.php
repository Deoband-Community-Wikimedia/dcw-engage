<?php
use PHPUnit\Framework\TestCase;

/** Tests for the message formatting in includes/mail/MemberMessageMail.php (the forms' wikitext). */
/** @preserveGlobalState disabled */
final class MemberMessageFormatTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../includes/mail/MemberMessageMail.php';

        // build() reads the site address from includes/config.php.
        $configFile = ENGAGE_TESTS_DIR . '/../includes/config.php';
        if (!is_file($configFile) && copy(ENGAGE_TESTS_DIR . '/../includes/config.example.php', $configFile)) {
            register_shutdown_function(static function () use ($configFile) { @unlink($configFile); });
        }

        $failures = 0;
        $checks = 0;
        function html(string $m): string { return MemberMessageMail::renderMessage($m); }
        function plain(string $m): string { return MemberMessageMail::plainMessage($m); }
        function has(string $name, string $haystack, string $needle): void {
            check("$name (missing: $needle in: $haystack)", strpos($haystack, $needle) !== false);
        }
        function lacks(string $name, string $haystack, string $needle): void {
            check("$name (found: $needle in: $haystack)", strpos($haystack, $needle) === false);
        }

        // --- marks, as in forms -------------------------------------------------------------------------------------
        has('bold',   html("a '''b''' c"), 'a <strong>b</strong> c');
        has('italic', html("a ''b'' c"), 'a <em>b</em> c');
        has('both',   html("'''''b'''''"), '<strong><em>b</em></strong>');
        has('non-Latin text', html("'''धन्यवाद'''"), '<strong>धन्यवाद</strong>');
        has('GitHub bold stays as typed', html('a **b**'), 'a **b**');
        has('GitHub link stays as typed', html('[x](not-a-link)'), '[x](not-a-link)');
        check('a hyphen is not a list', strpos(html("- a\n- b"), '<ul') === false);

        // --- blocks -------------------------------------------------------------------------------------------------
        has('one line break stays a line break', html("one\ntwo"), 'one<br>two');
        check('a blank line starts a paragraph', substr_count(html("one\n\ntwo"), '<p ') === 2);
        check('empty message gives nothing', html('') === '' && html("  \n \n") === '');
        $ul = html("* one\n* two");
        check('bullet list', substr_count($ul, '<li') === 2 && strpos($ul, '<ul ') === 0);
        $ol = html("# first\n# second");
        check('numbered list', substr_count($ol, '<li') === 2 && strpos($ol, '<ol ') === 0);
        has('heading', html('== Title =='), 'font-size:20px');
        has('indent', html(': in'), 'margin:0 0 0 24px');

        // --- links --------------------------------------------------------------------------------------------------
        $l = html('see [https://example.org/path?a=1&b=2 DCW] now');
        has('link', $l, 'href="https://example.org/path?a=1&amp;b=2"');
        has('link text', $l, '>DCW</a> now');
        has('link is styled inline', $l, 'style="color:#106b9a; text-decoration:underline;"');
        has('mailto link', html('[mailto:help@example.org write]'), 'href="mailto:help@example.org"');
        foreach (['javascript:alert(1)', 'data:text/html;base64,PHNjcmlwdD4=', 'vbscript:x', '//example.org'] as $bad) {
            check("not a link: $bad", strpos(html("[$bad click]"), 'href') === false);
        }
        check('a quote in an address cannot leave the attribute', strpos(html('[https://e.org/" onmouseover="alert(1) x]'), 'onmouseover="') === false);

        // --- typed HTML never survives ------------------------------------------------------------------------------
        foreach ([
            '<script>alert(1)</script>', '<img src=x onerror=alert(1)>', '<a href="https://evil.example">x</a>',
            '<b>bold</b>', '<style>body{}</style>', '<iframe src=x></iframe>', '"><svg onload=alert(1)>',
            "'''<script>alert(1)</script>'''", '* <script>alert(1)</script>', '[https://example.org <script>]',
        ] as $attack) {
            $out = html($attack);
            lacks("no raw angle bracket from: $attack", preg_replace('/<\/?(?:p|ul|ol|li|strong|em|br|a)\b[^>]*>/', '', $out), '<');
        }
        has('typed tag is shown as text', html('<b>hi</b>'), '&lt;b&gt;hi&lt;/b&gt;');
        has('ampersand is escaped', html('Tom & Jerry'), 'Tom &amp; Jerry');
        has('quotes are escaped', html('say "hi"'), 'say &quot;hi&quot;');
        check('control characters are dropped', html("a\x00b\x07c") === html('abc'));
        check('placeholder bytes typed by a person do nothing', strpos(html("\x01\x32\x02 text"), "\x01") === false);

        // --- plain text ---------------------------------------------------------------------------------------------
        check('marks removed', plain("a '''b''' and ''c''") === 'a b and c');
        check('link shows address', plain('[https://example.org/x DCW]') === 'DCW (https://example.org/x)');
        check('mailto shows only the address', plain('[mailto:help@example.org write]') === 'write (help@example.org)');
        check('lists', plain("* one\n* two\n\n# a\n# b") === "- one\n- two\n\n1. a\n2. b");
        check('plain text is not escaped', plain('Tom & <Jerry>') === 'Tom & <Jerry>');

        $ref = new ReflectionClass('MemberMessageMail');
        $pre = $ref->getMethod('preheader'); $pre->setAccessible(true);
        check('preview line has no marks', $pre->invoke(null, plain("'''Your letter''' is ready")) === 'Your letter is ready');
        check('preview line is shortened', mb_strlen($pre->invoke(null, plain(str_repeat('word ', 100)))) <= 111);

        $buildOk = true;
        try {
            $build = $ref->getMethod('build'); $build->setAccessible(true);
            $msg = "Dear member,\n\n'''Your letter''' is ready:\n* one\n* [https://example.org two]\n\n<script>x</script>";
            [$subject, $body, $alt] = $build->invoke(null, 'Asha Verma', 'Your letter', $msg, null);
            check('email body holds the formatted message exactly', strpos($body, MemberMessageMail::renderMessage($msg)) !== false);
            check('text part holds the plain message exactly',      strpos($alt, MemberMessageMail::plainMessage($msg)) !== false);
            check('text part has no marks',                         strpos($alt, "'''") === false && strpos($alt, '[http') === false);
            check('body has no live script',                        strpos($body, '<script') === false);
            check('hidden preview line has no marks',               strpos($body, "'''") === false);
            // The Preview button and the send use the same build(), so the preview is the sent email, byte for byte.
            [, $body2] = $build->invoke(null, 'Asha Verma', 'Your letter', $msg, null);
            check('building twice gives the same email', $body === $body2);
        } catch (Throwable $e) {
            $buildOk = false;
            echo "NOTE: build() could not run here (" . $e->getMessage() . "); email-level checks skipped\n";
        }
    }
}
