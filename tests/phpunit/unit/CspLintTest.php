<?php
use PHPUnit\Framework\TestCase;

/**
 * Keeps the markup compatible with the Content-Security-Policy (includes/csp.php). No framework, no database:
 *
 * Reads the source of every PHP view and include (and the JS in assets/js) and fails when:
 *   - an inline <script> has no nonce (it would be blocked once the policy is enforced). A script with a src, or a
 *     JSON data block, needs none. This also catches a <script> built inside a PHP string;
 *   - an element has an inline event handler (onclick="..." and the like), or a link uses javascript:;
 *   - the JS uses eval(), new Function(), document.write() or a string passed to setTimeout/setInterval;
 *   - .htaccess sets its own Content-Security-Policy (the browser would apply two);
 *   - the number of style="" attributes or <style> blocks in pages goes UP. Those are still allowed by the policy, but
 *     they should only ever shrink (moving them into CSS files is the next step). When a change lowers the count,
 *     lower STYLE_ATTR_MAX / STYLE_BLOCK_MAX below to match, so it cannot creep back.
 *
 * Email templates (includes/mail/) and the PDF/card templates are not browser pages, so their inline styles are not
 * counted. Exits with status 1 if any check fails. Meant to be ported to PHPUnit when that is added.
 */
/** @preserveGlobalState disabled */
final class CspLintTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        define('STYLE_ATTR_MAX', 0);     // the policy blocks style attributes
        define('STYLE_BLOCK_MAX', 2);     // the chapter theme and the fatal-error page, both with a nonce

        $root = dirname(ENGAGE_TESTS_DIR);
        $failures = 0; $checks = 0;
        function lint_check(string $name, bool $ok, string $why = ''): void {
            \PHPUnit\Framework\Assert::assertTrue($ok, $name . ($why !== '' ? "\n      $why" : ''));
        }

        /** Every .php file under the given folders (plus index.php), as [relative path => source]. */
        function csp_sources(string $root, array $dirs): array {
            $out = [];
            $files = [$root . '/index.php'];
            foreach ($dirs as $d) {
                $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $d, FilesystemIterator::SKIP_DOTS));
                foreach ($it as $f) if ($f->isFile() && substr($f->getFilename(), -4) === '.php') $files[] = $f->getPathname();
            }
            foreach ($files as $f) $out[substr($f, strlen($root) + 1)] = (string) file_get_contents($f);
            return $out;
        }
        function line_of(string $src, int $offset): int { return substr_count($src, "\n", 0, $offset) + 1; }

        $all = csp_sources($root, ['views', 'includes']);

        // Not browser pages: email bodies and the card/PDF templates (rendered by mPDF or put in an email).
        $notPage = static fn(string $p): bool => (bool) preg_match('~^includes/(mail/|(event|member)_card_(template|pdf)\.php$|(internet|reimbursement|contest_prize)_receipt_template\.php$)~', $p);

        // The policy's own docs and the test helper mention tags as text.
        $skipText = ['includes/csp.php'];

        $scriptBad = []; $handlerBad = []; $jsUrlBad = [];
        foreach ($all as $path => $src) {
            if (in_array($path, $skipText, true)) continue;

            // 1. inline <script> without a nonce
            if (preg_match_all('~<script\b([^>]*)>~i', $src, $m, PREG_OFFSET_CAPTURE)) {
                foreach ($m[1] as $i => [$attrs, $off]) {
                    if (preg_match('~\bsrc\s*=~i', $attrs) || preg_match('~type\s*=\s*["\']application/(ld\+)?json~i', $attrs)) continue;
                    if (!preg_match('~\bnonce\s*=~i', $attrs)) $scriptBad[] = $path . ':' . line_of($src, $m[0][$i][1]);
                }
            }
            // 2. inline event handlers and javascript: links
            if (preg_match_all('~[\s"\']on(?:click|dblclick|change|submit|input|load|error|focus|blur|key\w+|mouse\w+|toggle|reset|select|invalid|touch\w+|drag\w*|drop|scroll|resize|wheel|pointer\w+|animation\w+)\s*=\s*["\']~i', $src, $h, PREG_OFFSET_CAPTURE)) {
                foreach ($h[0] as [, $off]) $handlerBad[] = $path . ':' . line_of($src, $off);
            }
            if (preg_match_all('~(?:href|src|action|formaction)\s*=\s*["\']\s*javascript:~i', $src, $j, PREG_OFFSET_CAPTURE)) {
                foreach ($j[0] as [, $off]) $jsUrlBad[] = $path . ':' . line_of($src, $off);
            }
        }
        lint_check('every inline <script> carries a nonce', $scriptBad === [], 'missing: ' . implode(', ', array_slice($scriptBad, 0, 12)));
        lint_check('no inline event handlers', $handlerBad === [], 'found: ' . implode(', ', array_slice($handlerBad, 0, 12)));
        lint_check('no javascript: links', $jsUrlBad === [], 'found: ' . implode(', ', array_slice($jsUrlBad, 0, 12)));

        // 3. the JS files
        $jsBad = [];
        foreach (glob($root . '/assets/js/*.js') as $f) {
            $s = (string) file_get_contents($f);
            if (preg_match('~(?<![\w.$])eval\s*\(|new\s+Function\s*\(|document\.write(ln)?\s*\(|set(?:Timeout|Interval)\s*\(\s*[\'"`]~', $s, $mm, PREG_OFFSET_CAPTURE)) {
                $jsBad[] = basename($f) . ':' . line_of($s, $mm[0][1]);
            }
            // HTML built in JS must not bring handlers or inline scripts back
            if (preg_match('~<script\b|\bon(click|change|submit|error|load)\s*=~i', $s, $mm, PREG_OFFSET_CAPTURE)) {
                $jsBad[] = basename($f) . ':' . line_of($s, $mm[0][1]) . ' (markup built in JS)';
            }
        }
        lint_check('JS files use no eval, Function(), document.write or string timers, and build no handlers', $jsBad === [], 'found: ' . implode(', ', $jsBad));

        // A <style> block in a page only applies with the nonce.
        $styleBad = [];
        foreach ($all as $path => $src) {
            if ($notPage($path) || in_array($path, $skipText, true)) continue;
            if (preg_match('~<style\b(?![^\n]*nonce=)~i', $src)) $styleBad[] = $path;
        }
        lint_check('every <style> block carries a nonce', $styleBad === [], 'missing: ' . implode(', ', $styleBad));

        // Markup built in JS is held to none: a style attribute there needs 'unsafe-inline' just like one in a page.
        $jsStyle = [];
        foreach (glob($root . '/assets/js/*.js') as $f) {
            if (preg_match('~\sstyle\s*=\s*["\']|<style\b~i', (string) file_get_contents($f))) $jsStyle[] = basename($f);
        }
        lint_check('JS files build no inline styles', $jsStyle === [], 'found: ' . implode(', ', $jsStyle));

        // 4. one source for the header
        $ht = (string) file_get_contents($root . '/.htaccess');
        lint_check('.htaccess does not set a Content-Security-Policy header (PHP sends it, with the nonce)', !preg_match('~^\s*Header\s+(always\s+)?(set|add|append)\s+Content-Security-Policy~mi', $ht));
        $init = (string) file_get_contents($root . '/includes/init.php');
        lint_check('init.php sends the policy', strpos($init, 'Csp::send()') !== false);

        // 5. the ratchet: inline styles in pages may only go down
        $attrs = 0; $blocks = 0;
        foreach ($all as $path => $src) {
            if ($notPage($path) || in_array($path, $skipText, true)) continue;
            $attrs  += preg_match_all('~\sstyle\s*=\s*["\']~i', $src);
            $blocks += preg_match_all('~<style\b~i', $src);
        }
        lint_check("style=\"\" attributes in pages ($attrs) are not more than STYLE_ATTR_MAX (" . STYLE_ATTR_MAX . ')', $attrs <= STYLE_ATTR_MAX,
            'Do not add inline styles: use a class in assets/css. If a change REMOVED some, lower STYLE_ATTR_MAX to ' . $attrs . '.');
        lint_check("<style> blocks in pages ($blocks) are not more than STYLE_BLOCK_MAX (" . STYLE_BLOCK_MAX . ')', $blocks <= STYLE_BLOCK_MAX,
            'Put the rules in assets/css. If a change REMOVED some, lower STYLE_BLOCK_MAX to ' . $blocks . '.');
        if ($attrs < STYLE_ATTR_MAX || $blocks < STYLE_BLOCK_MAX) {
            echo "NOTE: inline styles went down (now $attrs attributes, $blocks blocks). Lower STYLE_ATTR_MAX / STYLE_BLOCK_MAX in this test to keep the gain.\n";
        }

        $this->assertSame(0, $failures + $failed, 'see the FAIL lines in the output');
    }
}
