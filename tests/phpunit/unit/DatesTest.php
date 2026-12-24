<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for the India-time display helpers (includes/dates.php) and the older formatters that now call them.
 * No framework needed:
 *
 * Touches no database. Exits with status 1 if any check fails. Meant to be ported to PHPUnit when that is added.
 */
/** @preserveGlobalState disabled */
final class DatesTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        date_default_timezone_set('UTC');   // what includes/init.php sets; the helper must not depend on it
        require ENGAGE_TESTS_DIR . '/../includes/dates.php';
        require ENGAGE_TESTS_DIR . '/../includes/mail/CoreMail.php';

        $failures = 0;
        $checks = 0;
        function same(string $name, $got, $want): void {
            check("$name (got " . var_export($got, true) . ", want " . var_export($want, true) . ")", $got === $want);
        }

        // ist_format(): conversion, layouts, and what comes back when there is nothing to show
        same('date',            ist_format('2026-10-04 10:15:00'), '4 Oct 2026');
        same('date and time',   ist_datetime('2026-10-04 10:15:00'), '4 Oct 2026, 3:45 pm');
        same('labelled',        ist_label('2026-10-04 10:15:00'), '4 Oct 2026, 3:45 PM IST');
        same('custom layout',   ist_format('2026-10-04 10:15:00', 'H:i'), '15:45');
        same('custom label',    ist_label('2026-10-04 10:15:00', 'j M Y, H:i'), '4 Oct 2026, 15:45 IST');

        // The day changes in India at 18:30 UTC: 23:00 UTC on the 4th is 4:30 on the 5th.
        same('evening UTC is the next day in India', ist_format('2026-10-04 23:00:00'), '5 Oct 2026');
        same('18:29 UTC is still the same day',      ist_format('2026-10-04 18:29:59'), '4 Oct 2026');
        same('18:30 UTC is the next day',            ist_format('2026-10-04 18:30:00'), '5 Oct 2026');
        same('year end',                             ist_format('2026-12-31 20:00:00'), '1 Jan 2027');

        // Independent of the server's default zone
        date_default_timezone_set('America/New_York');
        same('default zone does not matter', ist_format('2026-10-04 10:15:00', 'j M Y, g:i a'), '4 Oct 2026, 3:45 pm');
        date_default_timezone_set('UTC');

        // No value
        same('null',            ist_format(null), '');
        same('empty string',    ist_format(''), '');
        same('blank string',    ist_format('   '), '');
        same('zero date',       ist_format('0000-00-00 00:00:00'), '');
        same('unreadable',      ist_format('not a date'), '');
        same('custom empty',    ist_format(null, 'j M Y', '—'), '—');
        same('label of nothing', ist_label(null), '');
        same('datetime custom empty', ist_datetime('', 'n/a'), 'n/a');

        // A value with its own offset keeps it (the review snapshot stores one)
        same('offset is kept',  ist_format('2026-12-18T10:15:00+05:30', 'j M Y, g:i a'), '18 Dec 2026, 10:15 am');
        same('other offset',    ist_format('2026-12-18T10:15:00+00:00', 'j M Y, g:i a'), '18 Dec 2026, 3:45 pm');

        // The one formatter that does more than convert: it never shows a blank expiry time
        same('CoreMail::formatExpiryIST',       CoreMail::formatExpiryIST('2026-09-28 13:25:00'), '28 Sep 2026, 6:55 PM IST');
        same('CoreMail::formatExpiryIST unreadable shows it as stored', CoreMail::formatExpiryIST('junk'), 'junk UTC');
    }
}
