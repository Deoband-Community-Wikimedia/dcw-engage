<?php
/**
 * DCW Engage - contest and event titles as shown on the home page.
 *
 * The cards already show the dates, so a date written into the name is left out of the heading:
 * "Urdu Writing Contest December 2026" shows as "Urdu Writing Contest". Display only; nothing stored changes.
 * A month name is removed only when a day or year goes with it, or when it ends the title, so "May Day
 * Editathon" keeps its name. A title that is nothing but a date is left as it is.
 */
function home_title(string $title): string
{
    $month = '(?:January|February|March|April|May|June|July|August|September|October|November|December'
        . '|Jan|Feb|Mar|Apr|Jun|Jul|Aug|Sept|Sep|Oct|Nov|Dec'
        . '|جنوری|فروری|مارچ|اپریل|مئی|جون|جولائی|اگست|ستمبر|اکتوبر|نومبر|دسمبر)';
    $year  = '(?:(?:19|20)\d{2}|۲۰[۰-۹]{2})';
    $day   = '(?:3[01]|[12]\d|0?[1-9])(?:st|nd|rd|th)?';
    $to    = '\s*(?:-|–|—|to)\s*';
    $b     = '(?<![\p{L}\p{M}\p{N}])';   // word edges that also work for Urdu
    $e     = '(?![\p{L}\p{M}\p{N}])';

    // Longest forms first. "12-18 December 2026", "Dec 5, 2026", "November to December 2026", and so on.
    $patterns = [
        "$b\\d{4}-\\d{2}-\\d{2}$e",
        "$b\\d{1,2}[/.]\\d{1,2}[/.]\\d{4}$e",
        "$b(?:$day(?:$to$day)?\\s+)?$month\\.?(?:$to(?:$day\\s+)?$month\\.?)?,?\\s*$year(?:$to(?:$year|\\d{2}))?$e",
        "$b$day(?:$to$day)?\\s+$month$e(?:,?\\s*$year)?",
        "$b$month\\.?\\s+$day(?:$to$day)?$e(?:,?\\s*$year)?",
        "$b$year(?:$to(?:$year|\\d{2}))?$e",
        "$b$month\\.?(?=\\s*[)\\]]?\\s*$)",
    ];
    $out = $title;
    foreach ($patterns as $p) $out = preg_replace('~' . $p . '~iu', ' ', $out) ?? $out;
    if ($out === $title) return $title;

    // Tidy what the date leaves behind: empty brackets, doubled or trailing separators, a dangling "of" or "for".
    $out = preg_replace(['~[(\[]\s*[,\-–—/]*\s*[)\]]~u', '~\s+~u', '~\s+([,:])~u'], [' ', ' ', '$1'], $out) ?? $out;
    $trim = fn(string $s): string => preg_replace('~^[\s,:;|/\-–—]+|[\s,:;|/\-–—]+$~u', '', $s) ?? $s;
    $out = $trim(preg_replace('~\s+(?:of|for|in|on)$~iu', '', $trim($out)) ?? $out);
    return $out === '' ? $title : $out;
}
