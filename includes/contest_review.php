<?php
/** Review (jury) queue shared by /contests and /admin/contests. Styles: engage.css, "Jury queue". */

/** Progress bar plus Pending / Accepted / Rejected filter. $base ends with "?c=slug&tab=...". */
function contest_review_nav(string $base, string $f, array $count, array $extra = []): void
{
    $h = fn($v) => htmlspecialchars((string) $v);
    $a = (int) ($count['accepted'] ?? 0); $r = (int) ($count['rejected'] ?? 0); $p = (int) ($count['pending'] ?? 0);
    $all = $a + $r + $p;
    if ($all) {
        echo '<div class="jprog"><strong><span data-j-done>' . ($a + $r) . '</span> of ' . $all . ' reviewed</strong><span><span data-j-count="pending">' . $p . '</span> waiting' . (!empty($count['own']) ? ', ' . (int) $count['own'] . ' of them yours' : '') . '</span>'
           . '<div class="jbar" aria-hidden="true"><i class="ok" data-j-bar="accepted" data-css="flex:' . $a . '"></i><i class="no" data-j-bar="rejected" data-css="flex:' . $r . '"></i><i data-j-bar="pending" data-css="flex:' . $p . '"></i></div></div>';
    }
    echo '<nav class="jfilter">';
    foreach (['pending' => 'Pending', 'accepted' => 'Accepted', 'rejected' => 'Rejected'] + $extra as $k => $label) {
        echo '<a class="' . ($k === $f ? 'on' : '') . '" href="' . $h($base . '&f=' . $k) . '">' . $h($label)
           . ' <b data-j-count="' . $h($k) . '">' . (int) ($count[$k] ?? 0) . '</b></a>';
    }
    echo '</nav>';
}

/** Was this decision sent by assets/js/review.js, which wants JSON back and not a new page? */
function contest_review_is_fetch(): bool
{
    return ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch' && ($_POST['action'] ?? '') === 'review';
}

/** Answers that script and stops. */
function contest_review_reply(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($data);
    exit;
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
 * One collapsed group per submitter, holding one collapsible row per entry. $rows must already be filtered to the queue being shown.
 * Without JavaScript it still works: rows are <details> and each decision is an ordinary form post.
 * Options: locked   results are published, no buttons
 *          redecide organisers: keep Accept / Reject on decided entries, and offer Undo
 *          blocked  callable($row), true when this viewer may not review it (their own)
 *          person   callable($memberId, $username), prints tools for a submitter inside their group
 *          open     id of a row to show expanded, along with its group (where a no-JavaScript decision lands)
 */
function contest_review_cards(array $rows, string $f, array $opt = []): void
{
    $h = fn($v) => htmlspecialchars((string) $v);
    if (!$rows) {
        echo '<div class="empty-note">' . ($f === 'pending' ? 'All caught up. No entries are waiting.' : 'No ' . $h($f) . ' entries yet.') . '</div>';
        return;
    }
    $locked = !empty($opt['locked']); $redecide = !empty($opt['redecide']); $blocked = $opt['blocked'] ?? null;
    $rows = array_values($rows);
    $open = (int) ($opt['open'] ?? 0);
    $groups = [];
    foreach ($rows as $p) $groups[(string) $p['member_id']][] = $p;
    $rows = array_merge(...array_values($groups));   // "next" below must follow the order shown
    $names = array_unique(array_column($rows, 'username'));
    natcasesort($names);
    ?>
    <div class="jtools" hidden>
        <input type="search" data-j-search aria-label="Search by article or participant" placeholder="Search article or participant">
        <select data-j-user aria-label="Participant"><option value="">All participants</option><?php foreach ($names as $n): ?><option value="<?= $h($n) ?>"><?= $h($n) ?></option><?php endforeach; ?></select>
        <select data-j-type aria-label="Page type"><option value="">New and expanded</option><option value="new">New</option><option value="expand">Expanded</option></select>
        <select data-j-sort aria-label="Sort by"><option value="">Sort: participant</option><option value="words">Sort: most words</option><option value="score">Sort: highest score</option></select>
    </div>
    <div class="jlist" data-tab="<?= $h($f) ?>"<?= $redecide ? ' data-undo' : '' ?>>
<?php
    $i = 0;
    foreach ($groups as $group):
        $words = array_sum(array_column($group, 'words'));
        $score = array_sum(array_column($group, 'score'));
        $here  = in_array($open, array_map(fn($p) => (int) $p['id'], $group), true);
        // On the Pending tab, opening a group shows its first reviewable entry straight away.
        $first = 0;
        if ($f === 'pending' && !$locked && !$here) {
            foreach ($group as $p) if (!$blocked || !$blocked($p)) { $first = (int) $p['id']; break; }
        }
        ?>
    <details class="jgroup" data-user="<?= $h($group[0]['username']) ?>"<?= $here ? ' open' : '' ?>>
        <summary>
            <b><bdi><?= $h($group[0]['username']) ?></bdi></b>
            <span class="jfacts"><?= count($group) ?> <?= count($group) === 1 ? 'entry' : 'entries' ?> &middot; <?= number_format($words) ?> words &middot; score <?= (int) $score ?></span>
            <span class="jleft is-<?= $h($f) ?>"><?= count($group) . ' ' . $h($f) ?></span>
        </summary>
        <div class="jrows">
<?php if (isset($opt['person'])) $opt['person']((string) $group[0]['member_id'], (string) $group[0]['username']); ?>
<?php
    foreach ($group as $p) {
        // Without JavaScript, where to land after deciding: the next row, or the previous one for the last.
        $next = (int) ($rows[$i + 1]['id'] ?? $rows[$i - 1]['id'] ?? 0);
        $i++;
        $title = rawurlencode(str_replace(' ', '_', $p['title']));
        $page  = 'https://' . $h($p['wiki']) . '/wiki/' . $title;
        $hist  = 'https://' . $h($p['wiki']) . '/w/index.php?title=' . $title . '&amp;action=history';
        $d     = in_array($p['decision'], ['accepted', 'rejected'], true) ? $p['decision'] : 'pending';
        $act   = !$locked && ($redecide || $d === 'pending');
        $own   = $act && $blocked && $blocked($p);
        ?>
    <details id="e<?= (int) $p['id'] ?>" class="jcard is-<?= $d ?>" data-status="<?= $d ?>" data-user="<?= $h($p['username']) ?>" data-title="<?= $h($p['title']) ?>" data-type="<?= $p['is_new'] ? 'new' : 'expand' ?>" data-words="<?= (int) $p['words'] ?>" data-score="<?= (int) $p['score'] ?>"<?= $own ? ' data-own' : '' ?><?= in_array((int) $p['id'], [$open, $first], true) ? ' open' : '' ?>>
        <summary>
            <span class="jname"><b><bdi><?= $h($p['title']) ?></bdi></b></span>
            <span class="jfacts"><?= $p['is_new'] ? 'New' : 'Expanded' ?> &middot; <?= number_format((int) $p['words']) ?> words &middot; <?= $p['refs'] === null ? 'refs not checked' : 'refs: ' . (int) $p['refs'] ?> &middot; score <?= (int) $p['score'] ?></span>
            <span class="jstatus"><?= ucfirst($d) ?></span>
        </summary>
        <div class="jbody">
            <p class="jlinks"><a target="_blank" rel="noopener" href="<?= $page ?>">Open article</a> <a target="_blank" rel="noopener" href="<?= $hist ?>">Edit history</a> <span><?= $h($p['wiki']) ?></span></p>
        <?php if ($own): ?><p class="jnote">This is your entry, so someone else has to review it.</p>
        <?php elseif ($act): ?>
            <form method="POST" data-review><input type="hidden" name="next" value="<?= $next ?>"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="review"><input type="hidden" name="page_id" value="<?= (int) $p['id'] ?>"><input type="hidden" name="f" value="<?= $h($f) ?>">
                <details class="jcomment"<?= (string) $p['comment'] !== '' ? ' open' : '' ?>><summary>Add comment</summary>
                    <textarea name="comment" rows="2" maxlength="500" aria-label="Comment" placeholder="Comment (the participant sees it)"><?= $h($p['comment']) ?></textarea></details>
                <div class="jact">
                <?php foreach (['accepted' => ['yes', 'Accept'], 'rejected' => ['no', 'Reject']] as $v => [$cls, $label]):
                    $ask = !$redecide ? ($v === 'rejected' ? 'Reject this entry? A jury decision cannot be changed.' : '')
                        : ($d !== 'pending' && $d !== $v ? "This entry is $d. Change it to $v?" : ''); ?>
                    <button class="<?= $cls . ($d === $v ? ' cur' : '') ?>" name="decision" value="<?= $v ?>" aria-pressed="<?= $d === $v ? 'true' : 'false' ?>"<?= $ask !== '' ? ' data-confirm="' . $h($ask) . '"' : '' ?>><?= $d === $v ? ucfirst($v) : $label ?></button>
                <?php endforeach; ?></div>
                <p class="jerror" role="alert" hidden></p>
            </form>
        <?php elseif ($p['comment']): ?><p class="jnote">Comment: <?= $h($p['comment']) ?></p><?php endif; ?>
        </div>
    </details>
<?php
    }
        ?>
        </div>
    </details>
<?php endforeach;
    echo '</div><div class="empty-note" data-j-none hidden></div><div class="jtoast" role="status" hidden><span></span> <button type="button" class="btn-ghost sm">Undo</button></div>';
    echo '<script src="' . $h(engage_asset('/assets/js/review.js')) . '" defer></script>';
}
