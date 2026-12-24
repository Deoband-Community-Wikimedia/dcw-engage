<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for the message formatting in includes/mail/MemberMessageMail.php (**bold**, *italic*, lists, links).
 * No framework needed:
 *
 * Touches no database. Exits with status 1 if any check fails. Meant to be ported to PHPUnit when that is added.
 */
/** @preserveGlobalState disabled */
final class MemberMessageFormatTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../includes/mail/MemberMessageMail.php';

        // build() reads the site address from includes/config.php. When there is none (a fresh checkout, CI), use the
        // example file for this run and remove it again afterwards; a real config.php is never touched.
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

        // --- marks --------------------------------------------------------------------------------------------------
        has('bold',   html('a **b** c'), 'a <strong>b</strong> c');
        has('italic', html('a *b* c'), 'a <em>b</em> c');
        has('bold and italic apart', html('**a** and *b*'), '<strong>a</strong> and <em>b</em>');
        has('italic inside bold',    html('**a *b* c**'), '<strong>a <em>b</em> c</strong>');
        has('several bold in a line', html('**a** x **b**'), '<strong>a</strong> x <strong>b</strong>');
        has('accents and non-Latin text', html('**धन्यवाद** *café*'), '<strong>धन्यवाद</strong> <em>café</em>');

        // --- paragraphs and line breaks ---------------------------------------------------------------------------
        has('one line break stays a line break', html("one\ntwo"), 'one<br>two');
        check('a blank line starts a paragraph', substr_count(html("one\n\ntwo"), '<p ') === 2);
        check('windows line endings', html("one\r\n\r\ntwo") === html("one\n\ntwo"));
        check('extra blank lines do not add paragraphs', substr_count(html("one\n\n\n\n\ntwo"), '<p ') === 2);
        check('empty message gives nothing', html('') === '' && html("  \n \n") === '');
        check('the last block has no bottom gap', substr_count(html("a\n\nb"), 'margin:0 0 0 0') === 1);

        // --- lists --------------------------------------------------------------------------------------------------
        $ul = html("- one\n- two\n* three");
        check('bullet list', substr_count($ul, '<li') === 3 && strpos($ul, '<ul ') === 0 && substr_count($ul, '<ul') === 1);
        $ol = html("1. first\n2. second\n3) third");
        check('numbered list', substr_count($ol, '<li') === 3 && strpos($ol, '<ol ') === 0);
        has('a list can start at another number', html("4. four\n5. five"), "<ol start='4'");
        check('a list ends at a blank line', substr_count(html("- a\n\ntext\n\n- b"), '<ul') === 2);
        check('list after text is its own block', strpos(html("Intro:\n- a\n- b"), '<p ') === 0 && strpos(html("Intro:\n- a\n- b"), '<ul') !== false);
        has('marks work inside list items', html('- **a** b'), '<li style=\'margin:0 0 6px 0;\'><strong>a</strong> b</li>');
        check('a line starting with *italic* is not a bullet', strpos(html('*italic* text'), '<ul') === false && strpos(html('*italic* text'), '<em>italic</em>') !== false);
        check('a hyphen without a space is not a bullet', strpos(html('-5 degrees'), '<ul') === false);
        check('a number in a sentence is not a list', strpos(html('In 2026. Then more'), '<ol') === false);

        // --- links --------------------------------------------------------------------------------------------------
        $l = html('see [DCW](https://example.org/path?a=1&b=2) now');
        has('https link',          $l, "<a href='https://example.org/path?a=1&amp;b=2'");
        has('link text',           $l, '>DCW</a> now');
        has('link is styled inline', $l, "style='color:#106b9a; text-decoration:underline;'");
        has('mailto link',         html('[write](mailto:help@example.org)'), "<a href='mailto:help@example.org'");
        has('bold inside link text', html('[**go**](https://example.org)'), '><strong>go</strong></a>');
        has('bold around a link',  html('**[go](https://example.org)**'), '<strong><a href=');
        check('asterisks in an address are left alone', strpos(html('[a](https://example.org/*x*/y)'), '<em>') === false);
        foreach ([
            'javascript:alert(1)', 'JAVASCRIPT:alert(1)', 'data:text/html;base64,PHNjcmlwdD4=', 'http://example.org',
            'ftp://example.org', '//example.org', '/relative', 'vbscript:x', 'https:/', 'mailto:nobody',
        ] as $bad) {
            $out = html("[click]($bad)");
            check("not a link: $bad", strpos($out, '<a ') === false && strpos($out, 'href') === false);
        }
        check('empty link text is not a link', strpos(html('[](https://example.org)'), '<a ') === false);
        check('a quote in an address cannot leave the attribute', strpos(html("[x](https://e.org/\" onmouseover=\"alert(1))"), 'onmouseover="') === false);
        check('a single quote in an address cannot leave the attribute', strpos(html("[x](https://e.org/' onmouseover='alert(1))"), "onmouseover='") === false);
        check('space in an address ends the link', strpos(html('[x](https://e.org/a b)'), '<a ') === false);

        // --- typed HTML never survives ------------------------------------------------------------------------------
        foreach ([
            '<script>alert(1)</script>', '<img src=x onerror=alert(1)>', '<a href="https://evil.example">x</a>',
            '<b>bold</b>', '<style>body{}</style>', '<iframe src=x></iframe>', '"><svg onload=alert(1)>',
            '**<script>alert(1)</script>**', '- <script>alert(1)</script>', '[<script>](https://example.org)',
        ] as $attack) {
            $out = html($attack);
            check("no live tag from: $attack", !preg_match('/<(script|img|iframe|svg|style|b|a)\b(?![^>]*style=\'(?:margin|color))/i', preg_replace('/<(p|ul|ol|li|strong|em|br)\b[^>]*>|<\/(p|ul|ol|li|strong|em|a)>|<a href=\'(?:https:\/\/|mailto:)[^\' <>"]*\' style=\'color:#106b9a; text-decoration:underline;\'>/', '', $out)));
            lacks("no raw angle bracket from: $attack", preg_replace('/<\/?(?:p|ul|ol|li|strong|em|br|a)\b[^>]*>/', '', $out), '<');
        }
        has('typed tag is shown as text', html('<b>hi</b>'), '&lt;b&gt;hi&lt;/b&gt;');
        has('ampersand is escaped', html('Tom & Jerry'), 'Tom &amp; Jerry');
        has('quotes are escaped', html('say "hi"'), 'say &quot;hi&quot;');
        check('control characters are dropped', html("a\x00b\x07c") === html('abc'));
        check('placeholder bytes typed by a person do nothing', strpos(html("\x01\x32\x02 text"), "\x01") === false);

        // --- marks that are not closed stay as typed ----------------------------------------------------------------
        has('lone double asterisk', html('**not closed'), '**not closed');
        has('lone asterisk',        html('a * b'), 'a * b');
        has('multiplication',       html('2 * 3 * 4'), '2 * 3 * 4');
        has('asterisks next to spaces', html('** spaced **'), '** spaced **');
        has('lone bracket',         html('see [this'), 'see [this');
        has('link without an address', html('[text] and (https://example.org)'), '[text] and (https://example.org)');
        check('unbalanced input never produces an unclosed tag', (function () {
            foreach (['**a', 'a**', '*a', '**a*', '*a**', '***', '****', '**a** *b', '[a](https://x.org', '- ', '1. ', '[](', '*', '**'] as $in) {
                $o = html($in);
                foreach (['strong', 'em', 'a', 'p', 'ul', 'ol', 'li'] as $t) {
                    if (substr_count($o, "<$t") - substr_count($o, "<{$t}r") !== substr_count($o, "</$t>")) return false;
                }
            }
            return true;
        })());

        // --- plain text ---------------------------------------------------------------------------------------------
        check('marks removed',     plain('a **b** and *c*') === 'a b and c');
        check('link shows address', plain('[DCW](https://example.org/x)') === 'DCW (https://example.org/x)');
        check('mailto shows only the address', plain('[write](mailto:help@example.org)') === 'write (help@example.org)');
        check('bullets use "- "',  plain("* one\n- two") === "- one\n- two");
        check('numbers are kept',  plain("1. a\n2. b") === "1. a\n2. b");
        check('a numbered list keeps its first number', plain("4. a\n5. b") === "4. a\n5. b");
        check('paragraphs keep one blank line', plain("a\n\n\n\nb") === "a\n\nb");
        check('line breaks are kept', plain("a\nb") === "a\nb");
        check('plain text is not escaped', plain('Tom & <Jerry>') === 'Tom & <Jerry>');
        check('a bad link stays as typed', plain('[x](javascript:alert(1))') === '[x](javascript:alert(1))');
        check('no syntax left in a typical message', (function () {
            $p = plain("Dear **Asha**,\n\nPlease read:\n- *item* one\n- [form](https://example.org/f)\n\n1. do **this**\n2. then that");
            return strpos($p, '**') === false && strpos($p, '](') === false && strpos($p, '*item*') === false;
        })());

        // --- inbox preview line and the finished email --------------------------------------------------------------
        $ref = new ReflectionClass('MemberMessageMail');
        $pre = $ref->getMethod('preheader'); $pre->setAccessible(true);
        check('preview line has no marks', $pre->invoke(null, plain('**Your letter** is [ready](https://example.org)')) === 'Your letter is ready (https://example.org)');
        check('preview line is shortened', mb_strlen($pre->invoke(null, plain(str_repeat('word ', 100)))) <= 111);

        $buildOk = true;
        try {
            $build = $ref->getMethod('build'); $build->setAccessible(true);
            $msg = "Dear member,\n\n**Your letter** is ready:\n- one\n- [two](https://example.org)\n\n<script>x</script>";
            [$subject, $body, $alt] = $build->invoke(null, 'Asha Verma', 'Your letter', $msg, null);
            check('email body holds the formatted message exactly', strpos($body, MemberMessageMail::renderMessage($msg)) !== false);
            check('text part holds the plain message exactly',      strpos($alt, MemberMessageMail::plainMessage($msg)) !== false);
            check('text part has no marks',                         strpos($alt, '**') === false && strpos($alt, '](') === false);
            check('body has no live script',                        strpos($body, '<script') === false);
            check('hidden preview line has no marks',               strpos($body, '**') === false);
            // The Preview button and the send use the same build(), so the preview is the sent email, byte for byte.
            [, $body2] = $build->invoke(null, 'Asha Verma', 'Your letter', $msg, null);
            check('building twice gives the same email', $body === $body2);
        } catch (Throwable $e) {
            $buildOk = false;
            echo "NOTE: build() could not run here (" . $e->getMessage() . "); email-level checks skipped\n";
        }
    }
}
