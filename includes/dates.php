<?php
/**
 * DCW Engage - one place that turns a stored UTC time into India time for display.
 *
 * The database holds UTC (the connection is set to UTC, see includes/db.php); people read India Standard Time.
 * Every screen, email and PDF goes through ist_format() so the conversion is written once. It uses explicit time
 * zones, so it does not depend on the server's default PHP time zone.
 *
 *   ist_format($utc)                    "4 Oct 2026"
 *   ist_datetime($utc)                  "4 Oct 2026, 3:45 pm"
 *   ist_label($utc)                     "4 Oct 2026, 3:45 PM IST"   (always labelled, for emails and notices)
 *   ist_format($utc, 'H:i', '—')        a custom layout, and what to print when there is no time
 *
 * Empty, zero ("0000-00-00") and unreadable values give $empty instead of an error or the current time.
 * A value that carries its own offset (for example "2026-12-18T10:15:00+05:30") keeps it. Date-only columns
 * (a "date" in MySQL, no time of day) are not times and must not be converted: print them with date() or format().
 */
const IST_ZONE = 'Asia/Kolkata';
const IST_DATE_FORMAT = 'j M Y';
const IST_DATETIME_FORMAT = 'j M Y, g:i a';
const IST_LABEL_FORMAT = 'j M Y, g:i A';

/** A stored UTC time as text in India time, in the given PHP date() layout. '' (or $empty) when there is none. */
function ist_format($utc, string $format = IST_DATE_FORMAT, string $empty = ''): string
{
    if ($utc === null) return $empty;
    $utc = trim((string) $utc);
    if ($utc === '' || strpos($utc, '0000-00-00') === 0) return $empty;
    try {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone(IST_ZONE))->format($format);
    } catch (Throwable $e) {
        return $empty;
    }
}

/** Date and time, e.g. "4 Oct 2026, 3:45 pm". */
function ist_datetime($utc, string $empty = ''): string
{
    return ist_format($utc, IST_DATETIME_FORMAT, $empty);
}

/** Date and time with "IST" after it, e.g. "4 Oct 2026, 3:45 PM IST". '' when there is no time. */
function ist_label($utc, string $format = IST_LABEL_FORMAT): string
{
    $text = ist_format($utc, $format);
    return $text === '' ? '' : $text . ' IST';
}
