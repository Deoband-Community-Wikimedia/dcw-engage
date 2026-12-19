<?php
/**
 * "What happens next" block for success screens.
 *
 * A success message says that something worked; this says what the person should expect and where to look. Every
 * success screen uses it so the guidance looks the same and is escaped the same way.
 *
 *   echo engage_next_steps(
 *       ['Keep your tracking ID.', 'We will email you when the status changes.'],
 *       ['Check status' => '/track?id=DCW-1234', 'Back to home' => '/']
 *   );
 *
 * Steps are plain text (escaped here). Links are label => internal path; anything that is not a path on this site is
 * dropped, so a stray value cannot turn into an outside link.
 */

/** "+7 days" -> "7 days", "+1 day" -> "1 day", "+2 hours" -> "2 hours". '' when the setting is not in that form. */
function engage_relative_time_text(string $relative): string
{
    if (!preg_match('/^\s*\+?\s*(\d{1,3})\s*(minute|hour|day|week)s?\s*$/i', $relative, $m)) return '';
    $n = (int) $m[1];
    if ($n < 1) return '';
    return $n . ' ' . strtolower($m[2]) . ($n === 1 ? '' : 's');
}

/** How long the emailed link works, from config ('' if it cannot be read). $draft: the "finish your draft" link. */
function engage_magic_link_lifetime(bool $draft = true): string
{
    try {
        $config = require __DIR__ . '/config.php';
        $key = $draft ? 'magic_link_expiry_draft' : 'magic_link_expiry_edit';
        return engage_relative_time_text((string) ($config['security'][$key] ?? ''));
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * @param string[]              $steps  plain-text sentences, in the order they will happen
 * @param array<string,string>  $links  label => path on this site (for example '/track?id=DCW-1')
 */
function engage_next_steps(array $steps, array $links = []): string
{
    $steps = array_values(array_filter(array_map('trim', array_map('strval', $steps)), fn($s) => $s !== ''));
    $safe = [];
    foreach ($links as $label => $path) {
        $path = (string) $path;
        // A path on this site: starts with one slash, not two (a protocol-relative URL) and not a backslash.
        if ($path === '' || $path[0] !== '/' || (isset($path[1]) && ($path[1] === '/' || $path[1] === '\\'))) continue;
        $safe[(string) $label] = $path;
    }
    if (!$steps && !$safe) return '';

    $out = '<div class="next-steps">';
    if ($steps) {
        $out .= '<h4>What happens next</h4><ol>';
        foreach ($steps as $s) $out .= '<li>' . htmlspecialchars($s, ENT_QUOTES, 'UTF-8') . '</li>';
        $out .= '</ol>';
    }
    if ($safe) {
        $out .= '<p class="next-steps-links">';
        $first = true;
        foreach ($safe as $label => $path) {
            $out .= '<a class="' . ($first ? 'btn' : 'btn-outline') . ' btn-small" href="'
                . htmlspecialchars($path, ENT_QUOTES, 'UTF-8') . '">'
                . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a> ';
            $first = false;
        }
        $out .= '</p>';
    }
    return $out . '</div>';
}
