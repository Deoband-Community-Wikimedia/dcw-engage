<?php
/** One place that turns a stored UTC time into India time for display. */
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
