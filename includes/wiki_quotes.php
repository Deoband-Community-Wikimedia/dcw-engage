<?php
/**
 * Quotes on a Wikiquote page: a top-level bullet is a quote, and the deeper lines under it ("** ...") or a <ref> on it
 * give its source. Tuned for English and Urdu Wikiquote.
 */
require_once __DIR__ . '/wiki_words.php';

/** Sections whose bullets are not quotes to count, by the start of the heading (lower case). */
const WIKI_QUOTE_SKIP = [
    'see also', 'external link', 'reference', 'source', 'bibliography', 'further reading', 'note', 'disputed', 'misattributed',
    'مزید دیکھی', 'بیرونی روابط', 'بیرونی ربط', 'حوالہ', 'حوالے', 'حوالہ جات', 'کتابیات', 'مآخذ', 'متنازع', 'غلط منسوب',
];

/** Links to sister projects keep their label, and markup that shows nothing is dropped. */
function wiki_quote_clean(string $t): string
{
    $t = preg_replace('/<!--.*?-->/su', '', str_replace(["\r\n", "\r"], "\n", $t)) ?? $t;
    $t = preg_replace('/\[\[:?(?:w|wikipedia|s|wikisource|wikt|b|[a-z]{2}):(?:[^\[\]|]*\|)?([^\[\]]*)\]\]/iu', '$1', $t) ?? $t;
    // A reference or template written over several lines belongs to the line it starts on.
    return preg_replace_callback('/<ref\b[^>\/]*>.*?<\/ref\s*>|\{\{(?:[^{}]++|\{(?!\{)|\}(?!\})|(?R))*\}\}/isu',
        fn($m) => str_replace("\n", ' ', $m[0]), $t) ?? $t;
}

/** @return list<array{text:string, sourced:bool}> */
function wiki_quotes(string $wikitext): array
{
    $out = [];
    $skip = 0;      // heading level of the section being skipped, 0 if none
    $open = null;   // index of the quote that following source lines belong to
    foreach (explode("\n", wiki_quote_clean($wikitext)) as $line) {
        $line = trim($line);
        if ($line === '') continue;
        if (preg_match('/^(={2,6})\s*(.*?)\s*\1$/u', $line, $m)) {
            $open = null;
            $level = strlen($m[1]);
            if ($skip && $level > $skip) continue;
            $name = mb_strtolower(trim($m[2], " '[]"));
            $skip = 0;
            foreach (WIKI_QUOTE_SKIP as $s) if (str_starts_with($name, $s)) $skip = $level;
            continue;
        }
        if ($skip) continue;
        if (preg_match('/^[*#](?![*#:])\s*(.*)$/u', $line, $m)) {
            $words = array_merge([], ...wiki_sentences(mb_strtolower($m[1])));
            $open = null;
            if (!$words) continue;
            $out[] = ['text' => implode(' ', $words), 'sourced' => (bool) wiki_refs($m[1])];
            $open = count($out) - 1;
        } elseif ($open !== null && preg_match('/^[*#:]/u', $line)) {
            // A ":" line alone is a translation; a second bullet is the attribution, unless it only asks for one.
            $source = trim(preg_replace(['/^[*#:]+/u', '/\{\{\s*(?:citation needed|fact|cn|unsourced|حوالہ درکار)\b[^{}]*\}\}/iu'], '', $line) ?? '', " '");
            if (wiki_refs($line) || (preg_match('/^[*#]{2,}|^[*#]:*[*#]/u', $line) && $source !== '')) $out[$open]['sourced'] = true;
        } else {
            $open = null;
        }
    }
    return $out;
}

/** The same quote, allowing for a corrected spelling or punctuation. */
function wiki_quote_same(string $a, string $b): bool
{
    if ($a === $b) return true;
    $short = min(strlen($a), strlen($b));
    if ($short === 0 || max(strlen($a), strlen($b)) > $short * 1.3) return false;
    similar_text($a, $b, $percent);
    return $percent >= 85;
}

/** Where $text is in $list, or null. */
function wiki_quote_find(string $text, array $list): ?int
{
    $i = array_search($text, $list, true);
    if ($i !== false) return $i;
    foreach ($list as $i => $other) if (wiki_quote_same($text, $other)) return $i;
    return null;
}

/** Quotes in $new that were not in $old. Moved, reordered and touched-up quotes are not new. */
function wiki_quotes_added(string $old, string $new): array
{
    $gone = array_column(wiki_quotes($old), 'text');
    $added = [];
    foreach (wiki_quotes($new) as $q) {
        $i = wiki_quote_find($q['text'], $gone);
        if ($i === null) $added[] = $q['text'];
        else unset($gone[$i]);
    }
    return $added;
}

/** How many of the added quotes are on the final page with a source, each counted once. */
function wiki_quotes_counted(array $added, string $final): int
{
    $n = 0;
    $seen = [];
    foreach (wiki_quotes($final) as $q) {
        $i = wiki_quote_find($q['text'], $added);
        if ($i === null || !$q['sourced'] || wiki_quote_find($q['text'], $seen) !== null) continue;
        unset($added[$i]);
        $seen[] = $q['text'];
        $n++;
    }
    return $n;
}

/** Words in the introduction: the prose before the first heading, without quote bullets. */
function wiki_quote_intro_words(string $wikitext): int
{
    $lead = preg_split('/^={2,6}.*={2,6}\s*$/mu', wiki_quote_clean($wikitext))[0];
    return wiki_word_count(preg_replace('/^[*#:].*$/mu', '', $lead) ?? $lead);
}
