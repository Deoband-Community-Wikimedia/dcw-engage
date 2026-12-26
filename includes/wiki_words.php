<?php
/** Readable words in wikitext. References, templates, tables, files and categories do not count. */
function wiki_word_count(string $t): int
{
    return array_sum(array_map('count', wiki_sentences($t)));
}

/** The readable text as sentences, each a list of words. */
function wiki_sentences(string $t): array
{
    $strip = [
        '/<!--.*?-->/su', '/<ref[^>]*\/>/iu', '/<(ref|math|gallery|source|syntaxhighlight)\b[^>]*>.*?<\/\1>/isu',
        '/\{\{(?:[^{}]++|\{(?!\{)|\}(?!\})|(?R))*\}\}/u',   // templates, nested
        '/^\s*\{\|.*?^\s*\|\}/msu',                          // tables
        '/\[\[(?:[^\[\]|]*:)(?:[^\[\]]++|\[\[[^\[\]]*\]\])*\]\]/u',   // files, categories, other namespaces
    ];
    foreach ($strip as $re) $t = preg_replace($re, ' ', $t) ?? $t;
    $t = preg_replace('/\[\[(?:[^\[\]|]*\|)?([^\[\]]*)\]\]/u', '$1', $t) ?? $t;   // links keep their label
    $t = preg_replace(['/\[?https?:\/\/[^\s\]]+/u', '/<[^>]+>/u', '/__[A-Z]+__/iu'], ' ', $t) ?? $t;
    $out = [];
    foreach (preg_split('/\R|(?<=[.!?۔؟।])\s+/u', $t) ?: [] as $part) {
        if (preg_match_all('/[\p{L}\p{N}][\p{L}\p{M}\p{N}\'’\x{200C}]*/u', $part, $m)) $out[] = $m[0];
    }
    return $out;
}

/**
 * Words written between two versions of a page. Text that was removed is NOT taken off, so replacing poor
 * material with referenced material counts in full. Sentences that only moved count nothing, and in a sentence
 * that was edited only the new words count.
 */
function wiki_words_added(string $old, string $new): int
{
    // A change of capital letters is not new writing, so both versions are compared in lower case.
    $old = mb_strtolower($old);
    $new = mb_strtolower($new);

    // Sentences present in both versions are set aside first, wherever they now sit.
    $left = [];
    foreach (wiki_sentences($old) as $s) $left[implode(' ', $s)][] = $s;
    $fresh = [];
    foreach (wiki_sentences($new) as $s) {
        $k = implode(' ', $s);
        if (!empty($left[$k])) array_pop($left[$k]);
        else $fresh[] = $s;
    }
    $gone = $left ? array_values(array_merge(...array_values($left))) : [];
    $bags = array_map('array_count_values', $gone);

    // Each remaining new sentence is matched against the old ones it was edited from (several, if merged).
    $added = 0;
    foreach ($fresh as $words) {
        while ($words) {
            $bag = array_count_values($words);
            $best = null; $score = 0;
            foreach ($bags as $i => $old_bag) {
                $n = 0;
                foreach ($bag as $w => $c) $n += min($c, $old_bag[$w] ?? 0);
                if ($n > $score) { $score = $n; $best = $i; }
            }
            // Under half in common (or one or two stray words) is new writing, not an edit.
            if ($best === null || $score * 2 < count($words) || ($score < 3 && $score < count($words))) break;
            [$rest, $old_rest] = wiki_words_uncommon($words, $gone[$best]);
            if ((count($words) - count($rest)) * 2 < count($words)) break;   // same words, but not in the same order
            $words = $rest;
            $gone[$best] = $old_rest;                                       // what is left can match a split sentence
            $bags[$best] = array_count_values($old_rest);
        }
        $added += count($words);
    }
    return $added;
}

/** The words of $a and of $b that are outside their longest common sequence. */
function wiki_words_uncommon(array $a, array $b): array
{
    $n = count($a); $m = count($b);
    $len = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
    for ($i = $n - 1; $i >= 0; $i--) {
        for ($j = $m - 1; $j >= 0; $j--) {
            $len[$i][$j] = $a[$i] === $b[$j] ? $len[$i + 1][$j + 1] + 1 : max($len[$i + 1][$j], $len[$i][$j + 1]);
        }
    }
    for ($i = 0, $j = 0; $i < $n && $j < $m;) {
        if ($a[$i] === $b[$j]) { unset($a[$i], $b[$j]); $i++; $j++; }
        elseif ($len[$i + 1][$j] >= $len[$i][$j + 1]) $i++;
        else $j++;
    }
    return [array_values($a), array_values($b)];
}

/** Every reference written in the wikitext: <ref> tags (including reuse by name) and short footnotes. */
function wiki_refs(string $t): array
{
    // Markup that is shown as text, or not shown at all, cites nothing.
    $t = preg_replace(['/<!--.*?-->/su', '/<(nowiki|pre|math|source|syntaxhighlight)\b[^>]*>.*?<\/\1\s*>/isu'], ' ', mb_strtolower($t)) ?? $t;
    $found = [];
    $t = preg_replace_callback('/<ref(?=[\s\/>])[^>]*?(?:\/>|>(.*?)<\/ref\s*>)/su', function ($m) use (&$found) {
        $full = isset($m[1]);
        // An empty <ref></ref>, or <ref /> with no name, points at no source.
        if ($full ? trim($m[1]) !== '' : str_contains($m[0], 'name')) $found[] = $m[0];
        return ' ';
    }, $t) ?? $t;
    preg_match_all('/\{\{\s*(?:sfn|sfnp|sfnm)\s*\|(?:[^{}]++|\{\{[^{}]*\}\})*\}\}/u', $t, $short);
    return array_map(fn($r) => trim(preg_replace('/\s+/u', ' ', $r)), array_merge($found, $short[0]));
}

/** Is $new just an edited copy of the reference $old? Same name or same link, or nearly the same text. */
function wiki_ref_edited(string $old, string $new): bool
{
    $name = fn($r) => preg_match('/^<ref\b[^>]*?\bname\s*=\s*["\']?([^"\'\/>]+)/u', $r, $m) ? trim($m[1]) : '';
    $url  = fn($r) => preg_match('#https?://[^\s|<>\]}]+#u', $r, $m) ? $m[0] : '';
    if ($name($new) !== '' && $name($new) === $name($old)) return true;
    if ($url($new) !== '' && $url($old) !== '') return $url($new) === $url($old);
    similar_text($old, $new, $percent);
    return $percent >= 85;
}

/** References added between two versions. Ones already there, moved or touched up do not count. */
function wiki_refs_added(string $old, string $new): int
{
    $gone = wiki_refs($old);
    $fresh = [];
    foreach (wiki_refs($new) as $r) {
        $i = array_search($r, $gone, true);
        if ($i === false) $fresh[] = $r;
        else unset($gone[$i]);
    }
    $added = 0;
    foreach ($fresh as $r) {
        foreach ($gone as $i => $o) {
            if (wiki_ref_edited($o, $r)) { unset($gone[$i]); continue 2; }
        }
        $added++;
    }
    return $added;
}
