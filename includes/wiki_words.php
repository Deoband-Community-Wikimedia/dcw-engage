<?php
/** Readable words in wikitext. References, templates, tables, files and categories do not count. */
function wiki_word_count(string $t): int
{
    $strip = [
        '/<!--.*?-->/su', '/<ref[^>]*\/>/iu', '/<(ref|math|gallery|source|syntaxhighlight)\b[^>]*>.*?<\/\1>/isu',
        '/\{\{(?:[^{}]++|\{(?!\{)|\}(?!\})|(?R))*\}\}/u',   // templates, nested
        '/^\s*\{\|.*?^\s*\|\}/msu',                          // tables
        '/\[\[(?:[^\[\]|]*:)(?:[^\[\]]++|\[\[[^\[\]]*\]\])*\]\]/u',   // files, categories, other namespaces
    ];
    foreach ($strip as $re) $t = preg_replace($re, ' ', $t) ?? $t;
    $t = preg_replace('/\[\[(?:[^\[\]|]*\|)?([^\[\]]*)\]\]/u', '$1', $t) ?? $t;   // links keep their label
    $t = preg_replace(['/\[?https?:\/\/[^\s\]]+/u', '/<[^>]+>/u', '/__[A-Z]+__/u'], ' ', $t) ?? $t;
    return (int) preg_match_all('/[\p{L}\p{N}][\p{L}\p{M}\p{N}\'’\x{200C}]*/u', $t);
}
