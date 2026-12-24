<?php
use PHPUnit\Framework\TestCase;

/**
 * Markup check for form labels in views/ (and views/forms/). No framework needed:
 *
 * Fails when a view has
 *   - a <label> with no "for" that does not wrap its own field (a screen reader cannot tell what it names), or
 *   - a <label for="x"> whose static id "x" is not on any element in the same file.
 * Use <span class="lbl"> (or class="lab" inside .fields) for a caption that is not tied to one field, and
 * role="group" / role="radiogroup" with aria-labelledby for a group of checkboxes or radios.
 *
 * Labels inside a <template> are skipped: a script clones the row and links each label to its field when it
 * adds the row (see linkRowLabels() in views/member/request.php and views/member/support.php).
 *
 * Reads files only. Exits with status 1 if any check fails. Meant to be ported to PHPUnit when that is added.
 */
/** @preserveGlobalState disabled */
final class LabelLintTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        $root = dirname(ENGAGE_TESTS_DIR) . '/views';

        $failures = 0;
        $checks = 0;

        /** Replace every PHP block with same-length filler so "?>" inside it cannot end a tag early. */
        function mask_php(string $src): string {
            // Newlines inside the block are kept, so reported line numbers match the file.
            return preg_replace_callback('/<\?(?:php|=).*?\?>/s', fn($m) => "\x01" . preg_replace('/[^\n]/', 'x', substr($m[0], 1, -1)) . "\x02", $src);
        }

        /**
         * Ids that a PHP helper builds at run time, so a static scan cannot see them. Keep this list short: each entry
         * names the file and the label target, and the helper that makes the id.
         */
        $builtInPhp = [
            // $yesNoSelect() / $yesNoOrLocked() in views/member/request.php write id="is-<field name>".
            'views/member/request.php' => ['is-edits_80', 'is-attended_ch', 'is-tech_contributor'],
        ];

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        $seen = 0;
        foreach ($files as $f) {
            if ($f->getExtension() !== 'php') continue;
            $seen++;
            $raw = file_get_contents($f->getPathname());
            $s = mask_php($raw);
            $rel = 'views/' . ltrim(substr($f->getPathname(), strlen($root)), '/');

            // Blank out <template> blocks (same length, so line numbers stay right).
            $s = preg_replace_callback('/<template\b.*?<\/template>/is', fn($m) => preg_replace('/[^\n]/', ' ', $m[0]), $s);

            preg_match_all('/\bid\s*=\s*"([^"\x01\x02]+)"/i', $s, $ids);
            $staticIds = array_flip($ids[1]);

            preg_match_all('/<label\b([^>]*)>(.*?)<\/label>/is', $s, $labels, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
            foreach ($labels as $m) {
                $attrs = $m[1][0];
                $inner = $m[2][0];
                $line = substr_count($s, "\n", 0, $m[0][1]) + 1;
                $where = "$rel:$line";
                if (preg_match('/\bfor\s*=\s*"([^"]*)"/i', $attrs, $fm)) {
                    $target = $fm[1];
                    if (strpbrk($target, "\x01\x02") === false) {
                        $ok = isset($staticIds[$target]) || in_array($target, $builtInPhp[$rel] ?? [], true);
                        check("$where label for=\"$target\" points at an id in the same file", $ok);
                    }
                    continue;
                }
                $wraps = (bool) preg_match('/<(input|select|textarea)\b/i', $inner);
                $text = trim(preg_replace('/\s+/', ' ', strip_tags(preg_replace('/\x01x*\x02/', '', $inner))));
                check("$where label \"" . mb_substr($text, 0, 40) . "\" has no for and does not wrap a field", $wraps);
            }
        }
        check('scanned the views folder', $seen > 20);
    }
}
