<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for includes/csp.php. No framework, no database, no config.php:
 *
 * Covers the policy text (a nonce for scripts, no 'unsafe-inline' for scripts, the other safety rules kept), the nonce,
 * the mode setting, the header name and the log line made from a violation report. Exits with status 1 if any check
 * fails. Meant to be ported to PHPUnit when that is added.
 */
/** @preserveGlobalState disabled */
final class CspTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../includes/csp.php';

        $failures = 0; $checks = 0;

        // --- the nonce ----------------------------------------------------------------------------------------------------------
        $n = Csp::nonce();
        check('nonce is url-safe base64 of 16 bytes (22 characters)', preg_match('/^[A-Za-z0-9_-]{22}$/', $n) === 1);
        check('nonce is the same for the whole request', Csp::nonce() === $n);

        // --- the policy -----------------------------------------------------------------------------------------------------------
        $p = Csp::policy('abc123');
        $dir = [];
        foreach (explode('; ', $p) as $d) { $bits = explode(' ', $d, 2); $dir[$bits[0]] = $bits[1] ?? ''; }
        check('script-src: self and the nonce only', $dir['script-src'] === "'self' 'nonce-abc123'");
        check("script-src has no 'unsafe-inline' and no 'unsafe-eval'", strpos($dir['script-src'], 'unsafe') === false);
        check('script-src has no wildcard or https: source', !preg_match('/\*|https:/', $dir['script-src']));
        check('style-src needs the nonce and has no unsafe-inline',
            strpos($dir['style-src'], "'nonce-abc123'") !== false && strpos($dir['style-src'], 'unsafe') === false);
        $preview = Csp::policy('abc123', null, true);
        check('a preview page allows inline styles, with no nonce that would switch that off',
            preg_match("~style-src 'self' 'unsafe-inline' https://fonts\.googleapis\.com;~", $preview) === 1);
        check('a preview page keeps the strict script policy', strpos($preview, "script-src 'self' 'nonce-abc123';") !== false);
        check('default-src is self', $dir['default-src'] === "'self'");
        check('frames cannot be embedded elsewhere', $dir['frame-ancestors'] === "'self'");
        check('base-uri is self', $dir['base-uri'] === "'self'");
        check('forms post to this site only', $dir['form-action'] === "'self'");
        check('no plugins', $dir['object-src'] === "'none'");
        check('connections only to this site', $dir['connect-src'] === "'self'");
        check('fonts from Google Fonts only', strpos($dir['font-src'], 'fonts.gstatic.com') !== false && strpos($dir['style-src'], 'fonts.googleapis.com') !== false);
        check('violations are reported to this site', $dir['report-uri'] === '/csp-report');
        check('no report-uri when none is given', strpos(Csp::policy('x', null), 'report-uri') === false && strpos(Csp::policy('x', ''), 'report-uri') === false);
        check('policy has no newline (it goes in a header)', strpos($p, "\n") === false && strpos($p, "\r") === false);
        check('a different nonce gives a different policy', Csp::policy('one') !== Csp::policy('two'));

        // --- the mode ---------------------------------------------------------------------------------------------------------------
        check('mode: report-only', Csp::mode('report-only') === 'report-only');
        check('mode: enforce', Csp::mode('enforce') === 'enforce');
        check('mode: off', Csp::mode('off') === 'off');
        check('mode: case and spaces forgiven', Csp::mode('  Enforce ') === 'enforce');
        check('mode: a typo falls back to report-only, never to off', Csp::mode('enforcing') === 'report-only' && Csp::mode('') === 'report-only');
        check('mode: junk falls back to report-only', Csp::mode('1') === 'report-only' && Csp::mode('true') === 'report-only');
        check('header names', Csp::headerName('enforce') === 'Content-Security-Policy' && Csp::headerName('report-only') === 'Content-Security-Policy-Report-Only' && Csp::headerName('off') === null);

        // --- the log line from a report ---------------------------------------------------------------------------------------------------
        $legacy = ['csp-report' => ['document-uri' => 'https://engage.example.org/admin/team?token=SECRET&x=1#frag', 'effective-directive' => 'script-src-elem',
            'blocked-uri' => 'inline', 'source-file' => 'https://engage.example.org/admin/team?q=private', 'line-number' => 511, 'script-sample' => 'var csrf = "TOKEN"']];
        $l = Csp::summarizeReport($legacy);
        check('legacy report: directive, blocked, page', strpos($l, 'CSP violation: script-src-elem blocked=inline page=https://engage.example.org/admin/team') === 0);
        check('legacy report: query strings and fragments are removed', strpos($l, 'SECRET') === false && strpos($l, 'private') === false && strpos($l, '#frag') === false && strpos($l, '?') === false);
        check('legacy report: file and line kept', strpos($l, 'source=https://engage.example.org/admin/team:511') !== false);
        check('the script sample is never logged', strpos($l, 'TOKEN') === false && strpos($l, 'csrf') === false);

        $modern = [['type' => 'csp-violation', 'body' => ['documentURL' => 'https://e.example/a', 'effectiveDirective' => 'img-src', 'blockedURL' => 'https://evil.example/x.png?u=1', 'sourceFile' => '', 'lineNumber' => 0]]];
        $l = Csp::summarizeReport($modern);
        check('Reporting API report is read', $l !== null && strpos($l, 'img-src blocked=https://evil.example/x.png page=https://e.example/a') !== false);
        check('Reporting API: no source part when there is none', strpos($l, 'source=') === false);
        check('a single Reporting API body is read', Csp::summarizeReport(['body' => ['effectiveDirective' => 'script-src', 'blockedURL' => 'eval', 'documentURL' => 'https://e.example/']]) !== null);
        check('violated-directive is used when there is no effective one', strpos((string) Csp::summarizeReport(['csp-report' => ['violated-directive' => 'script-src', 'blocked-uri' => 'eval', 'document-uri' => 'https://e.example/']]), 'script-src blocked=eval') !== false);

        check('garbage is refused', Csp::summarizeReport('x') === null && Csp::summarizeReport(null) === null && Csp::summarizeReport(42) === null && Csp::summarizeReport([]) === null);
        check('a report with no directive is refused', Csp::summarizeReport(['csp-report' => ['blocked-uri' => 'inline']]) === null);
        check('a report that is not an object is refused', Csp::summarizeReport(['csp-report' => 'text']) === null);

        $evil = Csp::summarizeReport(['csp-report' => ['effective-directive' => "script-src\nFAKE LOG LINE", 'blocked-uri' => "https://a.example/\r\n[ERROR] forged", 'document-uri' => str_repeat('a', 5000), 'source-file' => 'x', 'line-number' => "1\n2"]]);
        check('control characters cannot forge log lines', strpos($evil, "\n") === false && strpos($evil, "\r") === false);
        check('long values are cut', strlen($evil) < 500);
        check('non-scalar fields are ignored, not fatal', Csp::summarizeReport(['csp-report' => ['effective-directive' => 'script-src', 'blocked-uri' => ['x'], 'document-uri' => ['y']]]) === 'CSP violation: script-src blocked= page=');
    }
}
