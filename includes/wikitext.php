<?php
/** Minimal, safe wikitext formatting for form descriptions */
class MiniWikiText {
    /** How far margin-left grows per indent level, in pixels. */
    const INDENT_STEP_PX = 24;

    /** Indent nests at most this many levels (see #44). */
    const MAX_INDENT_LEVEL = 3;

    /** Render admin-entered description text to safe HTML. */
    public static function render($text) {
        $lines = explode("\n", (string) $text);
        $htmlLines = [];
        $prevWasBlock = false;
        $openListType = null; // null, 'ul', or 'ol' — a list left open across lines

        foreach ($lines as $line) {
            $escaped = htmlspecialchars($line, ENT_QUOTES, 'UTF-8');

            // '*' and '#' lines group into one list.
            if (preg_match('/^([*#])\s*(.*)$/', $escaped, $m)) {
                $listType = $m[1] === '*' ? 'ul' : 'ol';
                if ($openListType !== null && $openListType !== $listType) {
                    $htmlLines[] = $openListType === 'ul' ? '</ul>' : '</ol>';
                    $openListType = null;
                }
                if ($openListType === null) {
                    $htmlLines[] = $listType === 'ul'
                        ? '<ul class="u-margin-6px-0-padding-left-24px">'
                        : '<ol class="u-margin-6px-0-padding-left-24px">';
                    $openListType = $listType;
                }
                $htmlLines[] = '<li>' . self::inline($m[2]) . '</li>';
                $prevWasBlock = true;
                continue;
            }
            if ($openListType !== null) {
                $htmlLines[] = $openListType === 'ul' ? '</ul>' : '</ol>';
                $openListType = null;
            }

            if (preg_match('/^===\s+(.*?)\s+===$/', $escaped, $m)) {
                $htmlLines[] = '<div class="u-font-size-1p15em-font-weight-344d2a">' . self::inline($m[1]) . '</div>';
                $prevWasBlock = true;
                continue;
            }
            if (preg_match('/^==\s+(.*?)\s+==$/', $escaped, $m)) {
                $htmlLines[] = '<div class="u-font-size-1p35em-font-weight-9ab17f">' . self::inline($m[1]) . '</div>';
                $prevWasBlock = true;
                continue;
            }
            if (preg_match('/^(:+)\s*(.*)$/', $escaped, $m)) {
                $level = min(strlen($m[1]), self::MAX_INDENT_LEVEL);
                $px = $level * self::INDENT_STEP_PX;
                $htmlLines[] = '<div data-css="margin-left:' . $px . 'px;">' . self::inline($m[2]) . '</div>';
                $prevWasBlock = true;
                continue;
            }

            // Mirrors the plain nl2br this replaced: a <br> between lines, but skipped right after a block line.
            if (!$prevWasBlock && !empty($htmlLines)) {
                $htmlLines[] = '<br>';
            }
            $htmlLines[] = self::inline($escaped);
            $prevWasBlock = false;
        }

        if ($openListType !== null) {
            $htmlLines[] = $openListType === 'ul' ? '</ul>' : '</ol>';
        }

        return implode("\n", $htmlLines);
    }

    /** Bold / italic / link, applied within a single already-escaped line. */
    public static function inline($escaped) {
        // Links first, so URL punctuation is not read as formatting.
        $escaped = preg_replace_callback(
            '/\[(https?:\/\/[^\s\]]+)\s+([^\]]+)\]/',
            function ($m) {
                return '<a href="' . $m[1] . '" target="_blank" rel="noopener noreferrer">' . $m[2] . '</a>';
            },
            $escaped
        );

        // Bare web addresses become links too; ones already inside a tag made above are skipped.
        $escaped = preg_replace('~(?<![">=/])\bhttps?://[^\s<\[\]]+(?<![.,;:!?)])~', '<a href="$0" target="_blank" rel="noopener noreferrer">$0</a>', $escaped);

        $q = '&#039;';
        $escaped = preg_replace('/(?:' . $q . '){5}(.+?)(?:' . $q . '){5}/', '<strong><em>$1</em></strong>', $escaped);
        $escaped = preg_replace('/(?:' . $q . '){3}(.+?)(?:' . $q . '){3}/', '<strong>$1</strong>', $escaped);
        $escaped = preg_replace('/(?:' . $q . '){2}(.+?)(?:' . $q . '){2}/', '<em>$1</em>', $escaped);

        return $escaped;
    }

    /** Strip the syntax back to plain text. */
    public static function stripToPlainText($text) {
        $text = (string) $text;
        $text = preg_replace('/^={2,3}\s+(.*?)\s+={2,3}$/m', '$1', $text);
        $text = preg_replace('/^:+\s*/m', '', $text);
        $text = preg_replace('/^[*#]\s*/m', '', $text);
        $text = preg_replace('/\[https?:\/\/\S+\s+([^\]]+)\]/', '$1', $text);
        $text = preg_replace("/'{5}(.+?)'{5}/", '$1', $text);
        $text = preg_replace("/'{3}(.+?)'{3}/", '$1', $text);
        $text = preg_replace("/'{2}(.+?)'{2}/", '$1', $text);
        return trim($text);
    }
}
