<?php
/** Review (jury) queue shared by /contests and /admin/contests. Styles: engage.css, "Jury queue". */

/** Progress bar plus Pending / Accepted / Rejected filter. $base ends with "?c=slug&tab=...". */
function contest_review_nav(string $base, string $f, array $count, array $extra = []): void
{
    $h = fn($v) => htmlspecialchars((string) $v);
    $a = (int) ($count['accepted'] ?? 0); $r = (int) ($count['rejected'] ?? 0); $p = (int) ($count['pending'] ?? 0);
    $all = $a + $r + $p;
    if ($all) {
        echo '<div class="jprog"><strong>' . ($a + $r) . ' of ' . $all . ' reviewed</strong><span>' . $p . ' waiting' . (!empty($count['own']) ? ', ' . (int) $count['own'] . ' of them yours' : '') . '</span>'
           . '<div class="jbar" aria-hidden="true"><i class="ok" data-css="flex:' . $a . '"></i><i class="no" data-css="flex:' . $r . '"></i><i data-css="flex:' . $p . '"></i></div></div>';
    }
    echo '<nav class="jfilter">';
    foreach (['pending' => 'Pending', 'accepted' => 'Accepted', 'rejected' => 'Rejected'] + $extra as $k => $label) {
        echo '<a class="' . ($k === $f ? 'on' : '') . '" href="' . $h($base . '&f=' . $k) . '">' . $h($label)
           . ' <b>' . (int) ($count[$k] ?? 0) . '</b></a>';
    }
    echo '</nav>';
}

/** Who is at the top of a leaderboard (ContestModel::leaderboard()), ties included. */
function contest_leader_line(array $board): void
{
    if (!$board || !(int) $board[0]['points']) return;
    $top = (int) $board[0]['points'];
    $names = array_map(fn($r) => '<strong>' . htmlspecialchars((string) $r['username']) . '</strong>',
        array_values(array_filter($board, fn($r) => (int) $r['points'] === $top)));
    $last = array_pop($names);
    echo '<p>' . ($names ? implode(', ', $names) . ' and ' . $last . ' are joint top' : $last . ' is at the top') . ' with a score of ' . $top . '.</p>';
}

/** Every score level of a contest, the first one included, for new and for expanded pages. $tiers = ContestModel::tiers(). */
function contest_score_table(array $c, array $tiers): void
{
    echo '<div class="tbl-wrap"><table class="tbl"><tr><th>Page type</th><th class="num">Words added (at least)</th><th class="num">Score</th></tr>';
    foreach ([1 => ['New', 'new'], 0 => ['Expanded', 'expand']] as $isNew => [$label, $k]) {
        foreach ([(int) $c['min_' . $k . '_words'] => (int) $c['points_' . $k]] + $tiers[$isNew] as $words => $score) {
            echo '<tr><td>' . $label . '</td><td class="num">' . number_format($words) . '</td><td class="num">' . (int) $score . '</td></tr>';
        }
    }
    echo '</table></div>';
}

/**
 * One card per entry. $rows must already be filtered to the queue being shown.
 * Options: locked   results are published, no buttons
 *          redecide organisers: keep Accept / Reject on decided entries
 *          blocked  callable($row), true when this viewer may not review it (their own)
 */
function contest_review_cards(array $rows, string $f, array $opt = []): void
{
    $h = fn($v) => htmlspecialchars((string) $v);
    if (!$rows) {
        echo '<div class="empty-note">' . ($f === 'pending' ? 'All caught up. No entries are waiting.' : 'No ' . $h($f) . ' entries yet.') . '</div>';
        return;
    }
    $locked = !empty($opt['locked']); $redecide = !empty($opt['redecide']); $blocked = $opt['blocked'] ?? null;
    echo '<div class="jlist">';
    $rows = array_values($rows);
    foreach ($rows as $i => $p) {
        // Where to land after deciding: the next card, or the previous one for the last.
        $next = (int) ($rows[$i + 1]['id'] ?? $rows[$i - 1]['id'] ?? 0);
        $title = rawurlencode(str_replace(' ', '_', $p['title']));
        $page  = 'https://' . $h($p['wiki']) . '/wiki/' . $title;
        $hist  = 'https://' . $h($p['wiki']) . '/w/index.php?title=' . $title . '&amp;action=history';
        $d     = in_array($p['decision'], ['accepted', 'rejected'], true) ? $p['decision'] : 'pending';
        $act   = !$locked && ($redecide || $d === 'pending');
        $own   = $act && $blocked && $blocked($p);
        ?>
    <form method="POST" id="e<?= (int) $p['id'] ?>" class="jcard is-<?= $d ?>"><input type="hidden" name="next" value="<?= $next ?>"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="review"><input type="hidden" name="page_id" value="<?= (int) $p['id'] ?>"><input type="hidden" name="f" value="<?= $h($f) ?>">
        <header>
            <div><h3><a dir="auto" target="_blank" rel="noopener" href="<?= $page ?>"><?= $h($p['title']) ?></a></h3>
                <p>by <strong><?= $h($p['username']) ?></strong> on <?= $h($p['wiki']) ?></p></div>
            <div class="jwords"><b><?= number_format((int) $p['words']) ?></b> words</div>
        </header>
        <div class="jmeta"><span><?= $p['is_new'] ? 'New page' : 'Expanded' ?></span><span><?= $p['refs'] === null ? 'References not checked' : 'References added: ' . (int) $p['refs'] ?></span><span>Score <?= (int) $p['score'] ?></span><span class="st"><?= ucfirst($d) ?></span>
            <a target="_blank" rel="noopener" href="<?= $hist ?>">Edit history</a></div>
        <?php if ($own): ?><p class="jnote">This is your entry, so someone else has to review it.</p>
        <?php elseif ($act): ?>
        <div class="jact"><textarea name="comment" rows="2" maxlength="500" aria-label="Comment" placeholder="Comment (the participant sees it)"><?= $h($p['comment']) ?></textarea>
            <?php foreach (['accepted' => ['yes', 'Accept'], 'rejected' => ['no', 'Reject']] as $v => [$cls, $label]): ?>
            <button class="<?= $cls . ($d === $v ? ' cur' : '') ?>" name="decision" value="<?= $v ?>" aria-pressed="<?= $d === $v ? 'true' : 'false' ?>"<?php if ($d !== 'pending' && $d !== $v): ?> data-confirm="This entry is <?= $d ?>. Change it to <?= $v ?>?"<?php endif; ?>><?= $d === $v ? ucfirst($v) : $label ?></button>
            <?php endforeach; ?></div>
        <?php elseif ($p['comment']): ?><p class="jnote">Comment: <?= $h($p['comment']) ?></p><?php endif; ?>
    </form>
<?php
    }
    echo '</div>';
}
