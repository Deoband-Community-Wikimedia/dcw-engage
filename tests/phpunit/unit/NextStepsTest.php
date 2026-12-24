<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for the success-screen "What happens next" block (includes/next_steps.php). No framework needed:
 *
 * Touches no database. Exits with status 1 if any check fails. Meant to be ported to PHPUnit when that is added.
 */
/** @preserveGlobalState disabled */
final class NextStepsTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../includes/next_steps.php';

        $failures = 0;
        $checks = 0;
        function same(string $name, $got, $want): void {
            check("$name (got " . var_export($got, true) . ", want " . var_export($want, true) . ")", $got === $want);
        }

        // How long a link works, from the config strings
        same('days',          engage_relative_time_text('+7 days'), '7 days');
        same('one day',       engage_relative_time_text('+1 day'), '1 day');
        same('hours',         engage_relative_time_text('+2 hours'), '2 hours');
        same('no plus sign',  engage_relative_time_text('3 days'), '3 days');
        same('upper case',    engage_relative_time_text('+7 DAYS'), '7 days');
        same('weeks',         engage_relative_time_text('+2 weeks'), '2 weeks');
        same('zero',          engage_relative_time_text('+0 days'), '');
        same('free text',     engage_relative_time_text('next friday'), '');
        same('empty',         engage_relative_time_text(''), '');

        // Rendering
        $html = engage_next_steps(['First.', 'Second.'], ['Check status' => '/track?id=DCW-1', 'Back to home' => '/']);
        check('has a heading',        strpos($html, '<h4>What happens next</h4>') !== false);
        check('numbered list',        substr_count($html, '<li>') === 2 && strpos($html, '<ol>') !== false);
        check('first link is the main button', strpos($html, 'class="btn btn-small" href="/track?id=DCW-1"') !== false);
        check('later links are outlined',      strpos($html, 'class="btn-outline btn-small" href="/"') !== false);
        same('nothing to show',       engage_next_steps([], []), '');
        same('blank steps dropped',   substr_count(engage_next_steps(['', '  ', 'Only.']), '<li>'), 1);
        check('links only, no heading', strpos(engage_next_steps([], ['Home' => '/']), '<h4>') === false);

        // Escaping: steps and labels are text, links must be paths on this site
        $html = engage_next_steps(['<script>alert(1)</script> & more'], ['<b>x</b>' => '/ok?a=1&b="2"']);
        check('step escaped',         strpos($html, '<script>') === false && strpos($html, '&lt;script&gt;') !== false);
        check('label escaped',        strpos($html, '<b>') === false);
        check('href escaped',         strpos($html, 'href="/ok?a=1&amp;b=&quot;2&quot;"') !== false);
        foreach (['https://evil.example/', '//evil.example/', '/\\evil.example', 'javascript:alert(1)', 'data:text/html,x', 'track', ''] as $bad) {
            check("link refused: $bad", engage_next_steps([], ['x' => $bad]) === '');
        }
        check('a tracking id is encoded in the link', strpos(
            engage_next_steps([], ['Check' => '/track?id=' . rawurlencode('DCW 1&x')]), 'id=DCW%201%26x') !== false);
    }
}
