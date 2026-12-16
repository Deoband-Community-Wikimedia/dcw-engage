<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../includes/amount_helpers.php';
require_once __DIR__ . '/../../models/ContestRewardModel.php';
requireRole(['organizer', 'owner']);
$m = new ContestModel(); $rm = new ContestRewardModel(); $by = currentAdminIdentifier();
$c = isset($_GET['c']) ? $m->find((string) $_GET['c']) : null;
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) die('Invalid CSRF token.');
    try {
        $a = $_POST['action'] ?? '';
        if ($a === 'create') { $m->create($_POST, $by); $c = $m->find(trim($_POST['slug'])); }
        if ($c && ($a === 'create' || $a === 'rewards')) $rm->save((int) $c['id'], (string) $_POST['mode'], (array) ($_POST['r'] ?? []));
        if ($c && $a === 'status') $m->setStatus((int) $c['id'], (string) $_POST['status'], $by);
        if ($c && $a === 'review') $m->review((int) $_POST['page_id'], (string) $_POST['decision'], (string) $_POST['comment'], $by);
        if ($c && $a === 'publish') $rm->publish($c, (array) ($_POST['win'] ?? []), $by, Auth::isOwner());
        header('Location: /admin/contests' . ($c ? '?c=' . rawurlencode($c['slug']) : ''));
        exit;
    } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
}
$h = fn($v) => htmlspecialchars((string) $v);
$field = fn($n, $l, $t, $v = '') => '<div class="field"><label>' . $l . '</label><input name="' . $n . '" type="' . $t . '" value="' . $h($_POST[$n] ?? $v) . '" required></div>';
function reward_fields(array $saved): void {
    $amt = (bool) array_filter(array_column($saved, 'amount_paise')); $pts = (bool) array_filter(array_column($saved, 'points'));
    $mode = $amt && $pts ? 'both' : ($amt ? 'prizes' : ($pts ? 'points' : 'none'));
    echo '<div class="field"><label>Rewards</label><select name="mode">';
    foreach (['none' => 'No rewards', 'prizes' => 'Prizes (voucher or cash)', 'points' => 'Goodies points', 'both' => 'Prizes and points'] as $k => $l) echo "<option value=\"$k\"" . ($k === $mode ? ' selected' : '') . ">$l</option>";
    echo '</select><span class="hint">Leave a place blank if it has no reward.</span></div>';
    foreach (ContestRewardModel::PLACES as $i => $label) {
        $r = $saved[$i + 1] ?? [];
        echo '<div class="row"><div class="field"><label>' . $label . ' (&#8377;)</label><input type="text" inputmode="decimal" name="r[' . $i . '][amount]" value="' . (!empty($r['amount_paise']) ? htmlspecialchars((string) paise_to_rupees((int) $r['amount_paise'])) : '') . '"></div>'
           . '<div class="field"><label>Paid as</label><select name="r[' . $i . '][type]"><option value="voucher">Voucher</option><option value="cash"' . (($r['prize_type'] ?? '') === 'cash' ? ' selected' : '') . '>Cash (UPI)</option></select></div>'
           . '<div class="field"><label>Goodies points</label><input type="number" min="0" name="r[' . $i . '][points]" value="' . (int) ($r['points'] ?? 0) . '"></div></div>';
    }
}
engage_header(['page' => 'admin-contests', 'title' => 'Contests', 'heading' => $c['name'] ?? 'Contests', 'wide' => true,
    'lead' => $c ? 'Review entries, then close the contest and publish the results.' : 'Create contests, review entries and publish results.',
    'back' => $c ? ['All contests', '/admin/contests'] : ['Workspace', '/admin/dashboard']]);
if ($error) echo '<div class="alert error">' . $h($error) . '</div>';
if (!$c): ?>
<h2 class="sec-title">All contests</h2>
<?php if (!$m->all(true)): ?><div class="empty-note">No contests yet. Create the first one below.</div><?php endif; ?>
<div class="tiles"><?php foreach ($m->all(true) as $x): ?>
    <a class="tile has-pill" href="?c=<?= $h($x['slug']) ?>"><span class="tick">&#9733;</span><span><h3><?= $h($x['name']) ?></h3><p>Ends <?= ContestModel::ist($x['ends_at']) ?></p></span><span class="pill"><?= $h(ucfirst($x['status'])) ?></span></a>
<?php endforeach; ?></div>
<h2 class="sec-title">New contest</h2>
<form method="POST" class="fcard wide"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="create">
    <h3>Basics</h3>
    <?= $field('name', 'Name', 'text') . $field('slug', 'Slug (web address)', 'text') . $field('wiki', 'Wiki (one, fixed for this contest)', 'text', 'ur.wikipedia.org') ?>
    <div class="row"><?= $field('starts_at', 'Starts (IST)', 'datetime-local') . $field('ends_at', 'Ends (IST)', 'datetime-local') ?></div>
    <div class="field"><label>Jury usernames (one per line)</label><textarea name="jurors" rows="3"><?= $h($_POST['jurors'] ?? '') ?></textarea><span class="hint">They cannot enter this contest.</span></div>
    <div class="field"><label>Rules</label><textarea name="rules" rows="5"><?= $h($_POST['rules'] ?? '') ?></textarea></div>
    <h3>Scoring</h3>
    <div class="row"><?= $field('min_new_words', 'Minimum words, new page', 'number', '300') . $field('points_new', 'Score, new page', 'number', '3') ?></div>
    <div class="row"><?= $field('min_expand_words', 'Minimum words, expanded', 'number', '150') . $field('points_expand', 'Score, expanded', 'number', '1') ?></div>
    <h3>Rewards</h3><?php reward_fields([]); ?>
    <button type="submit">Save as draft</button>
</form>
<?php else: $id = (int) $c['id']; $pages = $m->pages($id); $winners = $rm->winners($id); $rewards = $rm->rewards($id);
    $f = in_array($_GET['f'] ?? '', ['accepted', 'rejected'], true) ? $_GET['f'] : 'pending';
    $count = array_count_values(array_column($pages, 'decision')); ?>
<form method="POST" class="mstrip" style="--tone: <?= $c['status'] === 'open' ? 'var(--leaf-dark)' : ($c['status'] === 'closed' ? 'var(--accent)' : 'var(--slate)') ?>"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="status"><span class="pill"><?= $h(ucfirst($c['status'])) ?></span>
    <span><?= ContestModel::ist($c['starts_at']) ?> to <?= ContestModel::ist($c['ends_at']) ?> IST</span>
    <div><?php foreach (['draft' => 'Move to draft', 'open' => 'Open', 'closed' => 'Close'] as $k => $l): if ($k !== $c['status']): ?><button class="btn-ghost" name="status" value="<?= $k ?>"><?= $l ?></button> <?php endif; endforeach; ?></div></form>
<nav class="tabs"><?php foreach (['pending', 'accepted', 'rejected'] as $k): ?><a class="tab<?= $k === $f ? ' on' : '' ?>" href="?c=<?= $h($c['slug']) ?>&amp;f=<?= $k ?>"><?= ucfirst($k) ?> <span class="count"><?= $count[$k] ?? 0 ?></span></a><?php endforeach; ?></nav>
<?php if (empty($count[$f])): ?><div class="empty-note">Nothing here.</div><?php endif; ?>
<?php foreach ($pages as $p): if ($p['decision'] !== $f) continue; ?>
    <form method="POST" class="qcard"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="review"><input type="hidden" name="page_id" value="<?= (int) $p['id'] ?>">
        <div class="qhead"><h3><a dir="auto" target="_blank" rel="noopener" href="https://<?= $h($p['wiki']) ?>/wiki/<?= rawurlencode(str_replace(' ', '_', $p['title'])) ?>"><?= $h($p['title']) ?></a></h3><span class="qamount"><?= number_format((int) $p['words']) ?> words</span></div>
        <p class="qmeta"><?= $h($p['username']) ?> &middot; <?= $p['is_new'] ? 'New page' : 'Expanded' ?> &middot; <?= $h($p['wiki']) ?></p>
        <div class="qform"><textarea name="comment" rows="2" maxlength="500" placeholder="Comment (the participant sees it)"><?= $h($p['comment']) ?></textarea>
            <div class="qactions"><button class="btn-ok" name="decision" value="accepted">Accept</button><button class="btn-bad" name="decision" value="rejected">Reject</button></div></div>
    </form>
<?php endforeach; ?>
<?php if ($winners): ?><h2 class="sec-title">Results</h2><div class="kv"><?php foreach ($winners as $w): ?><div><span><?= $h($w['label']) ?></span><strong><?= $h($w['username']) ?></strong> <?= $h(str_replace('_', ' ', $w['status'])) ?></div><?php endforeach; ?></div>
<?php else: ?>
    <form method="POST" class="fcard wide"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="rewards"><h3>Rewards</h3><?php reward_fields($rewards); ?><button type="submit">Save rewards</button></form>
    <?php if ($c['status'] === 'closed' && $rewards): $board = $rm->standings($id); $n = 0; ?>
    <form method="POST" class="fcard wide"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="publish"><h3>Publish results</h3><p class="intro">Filled in by score. Change a name to settle a tie. This cannot be undone.</p>
        <?php foreach ($rewards as $pos => $r): $pick = $board[$n++]['member_id'] ?? ''; ?>
            <div class="field"><label><?= $h($r['label']) ?></label><select name="win[<?= $pos ?>]"><option value="">Nobody</option><?php foreach ($board as $b): ?><option value="<?= $h($b['member_id']) ?>"<?= $b['member_id'] === $pick ? ' selected' : '' ?>><?= $h($b['username']) ?> (<?= (int) $b['score'] ?>)</option><?php endforeach; ?></select></div>
        <?php endforeach; ?><button type="submit">Publish results</button></form>
<?php endif; endif; endif; engage_footer(); ?>
