<?php
use PHPUnit\Framework\TestCase;

/**
 * Sentence-case check for email subjects, buttons and headings. No framework needed:
 *
 * Fails when one of these texts has a capital letter on a word after the first that is not a proper noun, a
 * product term or an acronym. The house style is "Save as draft", not "Save As Draft".
 *
 * Checked:
 *   - email subjects in includes/mail/ ('subject' => '...', $subject = '...', and the [subject, body] pairs in AssetMail)
 *   - <button>, <h1>-<h4>, <legend> and <summary> text in views/ (PHP and tags are stripped first)
 *   - page title and heading values passed to engage_header()
 *   - button, heading and option text built in assets/js/builder.js
 *
 * $allowed lists the capitalised words that stay capitalised (names, defined terms). Add a word there only when it
 * really is a name or a defined term; otherwise lower-case the text.
 *
 * Reads files only. Exits with status 1 if any check fails. Meant to be ported to PHPUnit when that is added.
 */
/** @preserveGlobalState disabled */
final class SentenceCaseTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        $root = dirname(ENGAGE_TESTS_DIR);

        $allowed = array_flip([
            // Names and defined terms used across the portal
            'DCW', 'Engage', 'Member', 'ID', 'Support', 'Wikimedia', 'Wikipedia', 'Wikidata', 'Wiktionary', 'Commons',
            'Meta-Wiki', 'MediaWiki', 'Deoband', 'Community', 'Conversation', 'Hour', 'Hours', 'WhatsApp', 'YouTube',
            'Telegram', 'Google', 'Facebook', 'Instagram', 'Gmail', 'Outlook', 'PDF', 'QR', 'IST', 'UPI', 'OTP',
            'English', 'Hindi', 'Urdu', 'Punjabi', 'Indian', 'India', 'Heritage', 'Lens', 'Scholarship', 'Internship',
        ]);

        $failures = 0;
        $checks = 0;

        /** Words after the first that start with a capital and are neither acronyms nor on the allowed list. */
        function stray_capitals(string $text, array $allowed): array {
            $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
            $text = preg_replace('/\{[^}]*\}|\$\w+|%\d*\$?[sd]/', ' ', $text);                   // placeholders
            $text = preg_replace('/\(e\.g\.[^)]*\)|\be\.g\.\s.*$/u', ' ', $text);                 // examples
            $text = trim(preg_replace('/^[^A-Za-z]+/', '', $text));                                // leading "+ ", "• "
            // Text after a colon or a dash starts a new clause: "Reminder: Please" would be wrong, so it is checked too.
            preg_match_all("/[A-Za-z][A-Za-z'’-]*/", $text, $m);
            $words = $m[0];
            $bad = [];
            foreach (array_slice($words, 1) as $w) {
                if (strlen($w) < 2 || ctype_upper(str_replace(["'", '’', '-'], '', $w))) continue;   // acronyms: DCW, PDF
                if ($w[0] !== strtoupper($w[0]) || $w[0] === strtolower($w[0])) continue;           // already lower case
                if (isset($allowed[$w])) continue;
                $bad[] = $w;
            }
            return $bad;
        }

        function plain(string $html): string {
            $html = preg_replace('/<\?(?:php|=).*?\?>/s', ' ', $html);
            $html = preg_replace('/<[^>]+>/', ' ', $html);
            return trim(preg_replace('/\s+/', ' ', $html));
        }

        $items = [];   // [where, text]
        $exempt = ['Option 1, Option 2, Option 3'];   // placeholder that lists three example options

        $mail = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/includes/mail", FilesystemIterator::SKIP_DOTS));
        foreach ($mail as $f) {
            if ($f->getExtension() !== 'php') continue;
            $src = file_get_contents($f->getPathname());
            $rel = 'includes/mail/' . $f->getFilename();
            if (preg_match_all('/[\'"]subject[\'"]\s*=>\s*([\'"])((?:(?!\1).)*)\1/', $src, $m, PREG_OFFSET_CAPTURE)) {
                foreach ($m[2] as $hit) $items[] = ["$rel subject", $hit[0]];
            }
            if (preg_match_all('/\$subj(?:ect)?\s*=\s*([\'"])((?:(?!\1).)*)\1/', $src, $m)) {
                foreach ($m[2] as $t) $items[] = ["$rel subject", $t];
            }
            // AssetMail keeps [subject, body] pairs: 'key' => ['Subject', 'Body ...'],
            if (preg_match_all('/=>\s*\[\s*\'([^\']+)\'\s*,\s*\'/', $src, $m)) {
                foreach ($m[1] as $t) $items[] = ["$rel subject", $t];
            }
        }

        $views = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/views", FilesystemIterator::SKIP_DOTS));
        foreach ($views as $f) {
            if ($f->getExtension() !== 'php') continue;
            $src = file_get_contents($f->getPathname());
            $rel = 'views/' . ltrim(substr($f->getPathname(), strlen("$root/views")), '/');
            // Strings passed to engage_header() are read from the PHP; markup is read with the PHP blocks blanked out,
            // so the closing tag of a PHP block inside an attribute cannot end an HTML tag early.
            if (preg_match_all('/[\'"](?:title|heading)[\'"]\s*=>\s*([\'"])((?:(?!\1).)*)\1/', $src, $m)) {
                foreach ($m[2] as $t) $items[] = ["$rel engage_header", $t];
            }
            $markup = preg_replace('/<\?(?:php|=).*?\?>/s', ' ', $src);
            if (preg_match_all('/<(button|h[1-4]|legend|summary)\b[^>]*>(.*?)<\/\1>/is', $markup, $m)) {
                foreach ($m[2] as $t) {
                    // Only the text before the first child tag: a heading's small sub-line is its own sentence.
                    $first = trim(preg_replace('/\s+/', ' ', explode('<', $t, 2)[0]));
                    if ($first !== '' && preg_match('/[A-Za-z]/', $first)) $items[] = ["$rel <button/heading>", $first];
                }
            }
        }

        $js = file_get_contents("$root/assets/js/builder.js");
        if (preg_match_all('/<(button|h[1-4]|legend)\b[^>]*>([^<$]+)<\//i', $js, $m)) {
            foreach ($m[2] as $t) $items[] = ['assets/js/builder.js', trim($t)];
        }
        if (preg_match_all('/placeholder="([^"$]+)"/', $js, $m)) {
            foreach ($m[1] as $t) $items[] = ['assets/js/builder.js placeholder', $t];
        }

        foreach ($items as [$where, $text]) {
            if (in_array($text, $exempt, true)) continue;
            $bad = stray_capitals($text, $allowed);
            check("$where \"" . mb_substr($text, 0, 60) . "\" has capitals after the first word: " . implode(', ', $bad), $bad === []);
        }
        check('found texts to check', count($items) > 100);
    }
}
