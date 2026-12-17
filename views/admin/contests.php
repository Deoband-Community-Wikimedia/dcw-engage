<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../includes/amount_helpers.php';
require_once __DIR__ . '/../../models/ContestRewardModel.php';
requireRole(['organizer', 'owner']);

// Review queue pieces (cards with Accept / Reject), used by the Entries tab.
/** The Pending / Accepted / Rejected pills. $base is the page address up to and including "?c=slug&tab=...". */
function contest_review_nav(string $base, string $f, array $count, array $extra = []): void
{
    $h = fn($v) => htmlspecialchars((string) $v);
    echo '<nav class="tabs">';
    foreach (['pending' => 'Pending', 'accepted' => 'Accepted', 'rejected' => 'Rejected'] + $extra as $k => $label) {
        echo '<a class="tab' . ($k === $f ? ' on' : '') . '" href="' . $h($base . '&f=' . $k) . '">' . $h($label)
           . ' <span class="count">' . (int) ($count[$k] ?? 0) . '</span></a>';
    }
    echo '</nav>';
}

/**
 * One card per entry, with a comment box and Accept / Reject. $locked = results published (no buttons).
 * $rows must already be filtered to the queue being shown.
 */
function contest_review_cards(array $rows, string $f, bool $locked = false): void
{
    $h = fn($v) => htmlspecialchars((string) $v);
    if (!$rows) { echo '<div class="empty-note">Nothing here.</div>'; return; }
    foreach ($rows as $p) {
        $title = rawurlencode(str_replace(' ', '_', $p['title']));
        $page  = 'https://' . $h($p['wiki']) . '/wiki/' . $title;
        $hist  = 'https://' . $h($p['wiki']) . '/w/index.php?title=' . $title . '&amp;action=history';
        ?>
    <form method="POST" class="qcard"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="review"><input type="hidden" name="page_id" value="<?= (int) $p['id'] ?>"><input type="hidden" name="f" value="<?= $h($f) ?>">
        <div class="qhead"><h3><a dir="auto" target="_blank" rel="noopener" href="<?= $page ?>"><?= $h($p['title']) ?></a></h3><span class="qamount"><?= number_format((int) $p['words']) ?> words</span></div>
        <p class="qmeta"><?= $h($p['username']) ?> &middot; <?= $p['is_new'] ? 'New page' : 'Expanded' ?> &middot; <?= $h($p['wiki']) ?> &middot; <a target="_blank" rel="noopener" href="<?= $hist ?>">History</a></p>
        <?php if ($locked): ?>
            <?php if ($p['comment']): ?><p class="qmeta">Comment: <?= $h($p['comment']) ?></p><?php endif; ?>
        <?php else: ?>
        <div class="qform"><textarea name="comment" rows="2" maxlength="500" placeholder="Comment (the participant sees it)"><?= $h($p['comment']) ?></textarea>
            <div class="qactions"><button class="btn-ok" name="decision" value="accepted">Accept</button><button class="btn-bad" name="decision" value="rejected">Reject</button></div></div>
        <?php endif; ?>
    </form>
<?php
    }
}

$m = new ContestModel(); $rm = new ContestRewardModel(); $by = currentAdminIdentifier();
$c = isset($_GET['c']) ? $m->find((string) $_GET['c']) : null;
if ($c && $c['type'] === 'photo') { header('Location: /admin/photo-contests?c=' . (int) $c['id']); exit; }
$tab = in_array($_GET['tab'] ?? '', ['overview', 'entries', 'rewards', 'results'], true) ? $_GET['tab'] : 'overview';
$f = in_array($_GET['f'] ?? '', ['accepted', 'rejected', 'people'], true) ? $_GET['f'] : 'pending';
$url = fn(string $slug, string $t = 'overview', string $more = '') => '/admin/contests?c=' . rawurlencode($slug) . '&tab=' . $t . $more;
$error = '';
$ok = (string) ($_SESSION['aflash'] ?? ''); unset($_SESSION['aflash']);

// The wiki comes from the dropdown, or from the free-text box when "Other" is chosen.
$in = $_POST;
$in['wiki'] = (($_POST['wiki_choice'] ?? '') === 'other') ? (string) ($_POST['wiki_other'] ?? '') : (string) ($_POST['wiki_choice'] ?? ($_POST['wiki'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) die('Invalid CSRF token.');
    try {
        $a = (string) ($_POST['action'] ?? '');
        if ($a === 'create') {
            $slug = $m->create($in, $by);
            $_SESSION['aflash'] = 'Saved as a draft. Finish the checklist below, then open it.';
            header('Location: ' . $url($slug)); exit;
        }
        if ($c) {
            $id = (int) $c['id'];
            if ($a === 'update') {
                $m->update($c, $in, $by);
                $_SESSION['aflash'] = 'Details saved.';
                header('Location: ' . $url($m->findById($id)['slug'])); exit;
            }
            if ($a === 'status') {
                $m->setStatus($id, (string) $_POST['status'], $by);
                header('Location: ' . $url($c['slug'], $tab)); exit;
            }
            if ($a === 'rewards') {
                if ($rm->winners($id)) throw new InvalidArgumentException('Results are published, so the rewards can no longer change.');
                $rm->save($id, (string) $_POST['mode'], (array) ($_POST['r'] ?? []));
                $_SESSION['aflash'] = 'Rewards saved.';
                header('Location: ' . $url($c['slug'], 'rewards')); exit;
            }
            if ($a === 'review') {
                $m->review($c, (int) $_POST['page_id'], (string) $_POST['decision'], (string) ($_POST['comment'] ?? ''), $by);
                header('Location: ' . $url($c['slug'], 'entries', '&f=' . rawurlencode((string) ($_POST['f'] ?? 'pending')))); exit;
            }
            if ($a === 'publish') {
                $rm->publish($c, (array) ($_POST['win'] ?? []), $by, Auth::isOwner());
                header('Location: ' . $url($c['slug'], 'results')); exit;
            }
            if ($a === 'duplicate') {
                $slug = $m->duplicate($c, $by);
                $_SESSION['aflash'] = 'Duplicated as a draft. Check the dates, then open it.';
                header('Location: ' . $url($slug)); exit;
            }
            if ($a === 'delete') {
                $m->deleteDraft($c, $by);
                $_SESSION['aflash'] = 'Draft deleted.';
                header('Location: /admin/contests'); exit;
            }
        }
        header('Location: /admin/contests' . ($c ? '?c=' . rawurlencode($c['slug']) : '')); exit;
    } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
}
$h = fn($v) => htmlspecialchars((string) $v);

/** What the details form shows: what was just typed (after an error), else the contest, else the defaults. */
function contest_form_values(?array $c, string $error): array
{
    $p = fn($k, $d) => ($error !== '' && isset($_POST[$k])) ? (string) $_POST[$k] : (string) $d;
    $wiki = ($error !== '' && isset($_POST['wiki_choice']))
        ? (($_POST['wiki_choice'] === 'other') ? (string) ($_POST['wiki_other'] ?? '') : (string) $_POST['wiki_choice'])
        : ($c['wikis'] ?? 'ur.wikipedia.org');
    return [
        'name' => $p('name', $c['name'] ?? ''), 'slug' => $p('slug', $c['slug'] ?? ''), 'wiki' => $wiki,
        'starts_at' => $p('starts_at', $c ? ContestModel::ist($c['starts_at'], 'Y-m-d\TH:i') : ''),
        'ends_at' => $p('ends_at', $c ? ContestModel::ist($c['ends_at'], 'Y-m-d\TH:i') : ''),
        'jurors' => $p('jurors', $c['jurors'] ?? ''), 'rules' => $p('rules', $c['rules'] ?? ''),
        'min_new_words' => $p('min_new_words', $c['min_new_words'] ?? 300), 'points_new' => $p('points_new', $c['points_new'] ?? 3),
        'min_expand_words' => $p('min_expand_words', $c['min_expand_words'] ?? 150), 'points_expand' => $p('points_expand', $c['points_expand'] ?? 1),
    ];
}

/** The create / edit form. In an open contest the wiki, slug and start date are shown but locked. */
function contest_form(array $v, ?array $c, string $action): void
{
    $h = fn($x) => htmlspecialchars((string) $x);
    $lock = $c !== null && $c['status'] !== 'draft';
    $d = $lock ? ' disabled' : '';
    $isOther = !isset(ContestModel::WIKIS[$v['wiki']]);
    ?>
<form method="POST" class="fcard wide" id="cform"<?= $c ? '' : ' data-autoslug="1"' ?>><?= CSRF::getInputField() ?><input type="hidden" name="action" value="<?= $h($action) ?>">
    <h3>Basics</h3>
    <?php if ($lock): ?><p class="hint">The wiki, slug and start date are locked while the contest is open, because entries depend on them.</p><?php endif; ?>
    <div class="row">
        <div class="field wide-field"><label>Name</label><input name="name" type="text" value="<?= $h($v['name']) ?>" required maxlength="160"></div>
        <div class="field"><label>Slug (web address)</label><input name="slug" type="text" value="<?= $h($v['slug']) ?>" required maxlength="60"<?= $d ?>><span class="hint">Filled in from the name. a-z, 0-9, hyphens.</span></div>
    </div>
    <div class="row">
        <div class="field"><label>Wiki (one, fixed for this contest)</label>
            <select name="wiki_choice"<?= $d ?>>
                <?php foreach (ContestModel::WIKIS as $host => $label): ?><option value="<?= $h($host) ?>"<?= $v['wiki'] === $host ? ' selected' : '' ?>><?= $h($label) ?> (<?= $h($host) ?>)</option><?php endforeach; ?>
                <option value="other"<?= $isOther ? ' selected' : '' ?>>Other Wikimedia wiki&hellip;</option>
            </select></div>
        <div class="field wiki-other"<?= $isOther ? '' : ' hidden' ?>><label>Wiki address</label><input name="wiki_other" type="text" value="<?= $isOther ? $h($v['wiki']) : '' ?>" placeholder="pa.wikipedia.org"<?= $d ?>></div>
    </div>
    <div class="row">
        <div class="field"><label>Starts (IST)</label><input name="starts_at" type="datetime-local" value="<?= $h($v['starts_at']) ?>" required<?= $d ?>></div>
        <div class="field"><label>Ends (IST)</label><input name="ends_at" type="datetime-local" value="<?= $h($v['ends_at']) ?>" required></div>
    </div>
    <div class="row">
        <div class="field"><label>Jury usernames (one per line)</label><textarea name="jurors" rows="4"><?= $h($v['jurors']) ?></textarea><span class="hint">Jurors review entries from the public contest page after signing in. They can enter the contest too, but cannot review their own entries. A jury decision is final; only organisers and owners can change it here.</span></div>
        <div class="field wide-field"><label>Rules</label><textarea name="rules" rows="4"><?= $h($v['rules']) ?></textarea></div>
    </div>
    <h3>Scoring</h3>
    <div class="row">
        <div class="field"><label>Minimum words, new page</label><input name="min_new_words" type="number" min="0" value="<?= $h($v['min_new_words']) ?>" required></div>
        <div class="field"><label>Score, new page</label><input name="points_new" type="number" min="0" value="<?= $h($v['points_new']) ?>" required></div>
        <div class="field"><label>Minimum words, expanded</label><input name="min_expand_words" type="number" min="0" value="<?= $h($v['min_expand_words']) ?>" required></div>
        <div class="field"><label>Score, expanded</label><input name="points_expand" type="number" min="0" value="<?= $h($v['points_expand']) ?>" required></div>
    </div>
    <?php if ($lock): ?><p class="hint">Changing the scoring while the contest is open applies to every entry, including ones already reviewed.</p><?php endif; ?>
    <button type="submit"><?= $c ? 'Save changes' : 'Save as draft' ?></button>
</form>
<script>
(function () {
    var f = document.getElementById('cform'); if (!f) return;
    var n = f.querySelector('[name=name]'), s = f.querySelector('[name=slug]');
    var w = f.querySelector('[name=wiki_choice]'), o = f.querySelector('.wiki-other');
    if (w && o) { var t = function () { o.hidden = w.value !== 'other'; }; w.addEventListener('change', t); t(); }
    if (f.dataset.autoslug && n && s) {
        var touched = s.value !== '';
        s.addEventListener('input', function () { touched = true; });
        n.addEventListener('input', function () {
            if (touched) return;
            s.value = n.value.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 60);
        });
    }
})();
</script>
<?php }

function reward_fields(array $saved): void {
    $amt = (bool) array_filter(array_column($saved, 'amount_paise')); $pts = (bool) array_filter(array_column($saved, 'points'));
    $mode = $amt && $pts ? 'both' : ($amt ? 'prizes' : ($pts ? 'points' : 'none'));
    echo '<div class="field"><label>Reward type</label><select name="mode">';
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
    'lead' => $c ? '' : 'Create contests, review entries and publish results.',
    'back' => $c ? ['All contests', '/admin/contests'] : ['Workspace', '/admin/dashboard']]);
if ($ok) echo '<div class="alert ok">' . $h($ok) . '</div>';
if ($error) echo '<div class="alert error">' . $h($error) . '</div>';

if (!$c): ?>
<h2 class="sec-title">All contests</h2>
<?php if (!$m->all(true)): ?><div class="empty-note">No contests yet. Create the first one below.</div><?php endif; ?>
<p><a href="/admin/photo-contests">Photo contests</a></p>
<div class="tiles"><?php foreach ($m->all(true) as $x): ?>
    <a class="tile has-pill" href="<?= $h($url($x['slug'])) ?>"><span class="tick">&#9733;</span><span><h3><?= $h($x['name']) ?></h3><p>Ends <?= ContestModel::ist($x['ends_at']) ?></p></span><span class="pill"><?= $h(ucfirst($x['status'])) ?></span></a>
<?php endforeach; ?></div>
<h2 class="sec-title">New contest</h2>
<?php contest_form(contest_form_values(null, $_POST && ($_POST['action'] ?? '') === 'create' ? $error : ''), null, 'create'); ?>
<?php else:
    $id = (int) $c['id']; $slug = $c['slug']; $counts = $m->counts($id); $rewards = $rm->rewards($id); $winners = $rm->winners($id);
    $origin = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'engage.dcwwiki.org');
    $public = $origin . '/contests?c=' . rawurlencode($slug);
    $edit = ($_GET['edit'] ?? '') === '1' && $c['status'] !== 'closed';
    $moves = ['draft' => ['open' => 'Open contest'], 'open' => ['closed' => 'Close contest', 'draft' => 'Move to draft'], 'closed' => ['open' => 'Reopen']][$c['status']];
    if ($c['status'] === 'open' && $counts['participants']) unset($moves['draft']);
    if ($c['status'] === 'closed' && $winners) $moves = [];
    ?>
<form method="POST" class="mstrip is-<?= $h($c['status']) ?>"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="status"><span class="pill"><?= $h(ucfirst($c['status'])) ?></span>
    <span><?= ContestModel::ist($c['starts_at']) ?> to <?= ContestModel::ist($c['ends_at']) ?> IST</span>
    <div><?php foreach ($moves as $k => $l): ?><button class="btn-ghost" name="status" value="<?= $k ?>"<?= $k === 'closed' ? ' onclick="return confirm(\'Close this contest? Nobody can add entries after this.\')"' : '' ?>><?= $h($l) ?></button> <?php endforeach; ?></div></form>
<nav class="tabs"><?php foreach (['overview' => 'Overview', 'entries' => 'Entries', 'rewards' => 'Rewards', 'results' => 'Results'] as $k => $l): ?>
    <a class="tab<?= $k === $tab ? ' on' : '' ?>" href="<?= $h($url($slug, $k)) ?>"><?= $l ?><?php if ($k === 'entries' && $counts['pending']): ?> <span class="count"><?= $counts['pending'] ?></span><?php endif; ?></a><?php endforeach; ?></nav>

<?php if ($tab === 'overview'): ?>
    <div class="kv">
        <div><span>Participants</span><strong class="big"><?= $counts['participants'] ?></strong></div>
        <div><span>Entries</span><strong class="big"><?= $counts['entries'] ?></strong></div>
        <div><span>Waiting for review</span><strong class="big"><?= $counts['pending'] ?></strong></div>
        <div><span>Accepted</span><strong class="big"><?= $counts['accepted'] ?></strong></div>
    </div>
    <div class="fcard wide">
        <h3>Public link</h3>
        <div class="copy-row"><input id="plink" type="text" readonly value="<?= $h($public) ?>">
            <button type="button" class="btn-ghost" onclick="var i=document.getElementById('plink');i.select();var b=this;(navigator.clipboard?navigator.clipboard.writeText(i.value):Promise.reject()).catch(function(){document.execCommand('copy')});b.textContent='Copied';setTimeout(function(){b.textContent='Copy'},1800)">Copy</button>
            <?php if ($c['status'] !== 'draft'): ?><a class="btn-ghost" href="<?= $h($public) ?>" target="_blank" rel="noopener">View public page</a><?php endif; ?></div>
        <?php if ($c['status'] === 'draft'): ?><p class="hint">The public page appears once you open the contest.</p><?php endif; ?>
    </div>

    <?php if ($c['status'] === 'draft'):
        $list = [['Rules are written', trim($c['rules']) !== '', $url($slug, 'overview', '&edit=1')],
                 ['At least one juror is added', (bool) ContestModel::jurorList($c['jurors']), $url($slug, 'overview', '&edit=1')],
                 ['Rewards are set (skip this if there are no prizes)', (bool) $rewards, $url($slug, 'rewards')]]; ?>
    <div class="fcard wide">
        <h3>Before you open it</h3>
        <ul class="cl"><?php foreach ($list as [$label, $done, $href]): ?>
            <li class="<?= $done ? 'done' : 'todo' ?>"><span class="mark"><?= $done ? '&#10003;' : '&#9675;' ?></span><?= $h($label) ?><?php if (!$done): ?> <a href="<?= $h($href) ?>">Do it</a><?php endif; ?></li>
        <?php endforeach; ?></ul>
    </div>
    <?php endif; ?>

    <?php if ($edit): contest_form(contest_form_values($c, $_POST && ($_POST['action'] ?? '') === 'update' ? $error : ''), $c, 'update'); ?>
        <p><a class="btn-ghost" href="<?= $h($url($slug)) ?>">Cancel</a></p>
    <?php else: $jur = ContestModel::jurorList($c['jurors']); ?>
    <div class="fcard wide">
        <h3>Details</h3>
        <div class="kv">
            <div><span>Wiki</span><strong><?= $h($c['wikis']) ?></strong></div>
            <div><span>Starts</span><strong><?= ContestModel::ist($c['starts_at']) ?> IST</strong></div>
            <div><span>Ends</span><strong><?= ContestModel::ist($c['ends_at']) ?> IST</strong></div>
            <div><span>Jury</span><strong><?= $jur ? $h(implode(', ', $jur)) : 'None yet' ?></strong></div>
            <div><span>New page</span><strong><?= (int) $c['min_new_words'] ?> words &middot; score <?= (int) $c['points_new'] ?></strong></div>
            <div><span>Expanded page</span><strong><?= (int) $c['min_expand_words'] ?> words &middot; score <?= (int) $c['points_expand'] ?></strong></div>
            <div><span>Created by</span><strong><?= $h($c['created_by']) ?></strong></div>
        </div>
        <p><strong>Rules</strong></p>
        <p><?= trim($c['rules']) !== '' ? nl2br($h($c['rules'])) : '<em>No rules yet.</em>' ?></p>
        <div class="actrow">
            <?php if ($c['status'] !== 'closed'): ?><a class="btn-ghost" href="<?= $h($url($slug, 'overview', '&edit=1')) ?>">Edit details</a><?php endif; ?>
            <form method="POST" class="inline"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="duplicate"><button class="btn-ghost">Duplicate</button></form>
            <?php if ($c['status'] === 'draft'): ?><form method="POST" class="inline" onsubmit="return confirm('Delete this draft? This cannot be undone.')"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="delete"><button class="btn-danger-ghost">Delete draft</button></form><?php endif; ?>
        </div>
        <?php if ($c['status'] === 'closed'): ?><p class="hint">A closed contest's details are read-only.</p>
        <?php elseif ($c['status'] === 'open'): ?><p class="hint">The wiki, slug and start date are locked while the contest is open.</p><?php endif; ?>
    </div>
    <?php endif; ?>

<?php elseif ($tab === 'entries'):
    $entries = $m->entries($id);
    $queue = fn($d) => array_values(array_filter($entries, fn($e) => $e['eligible'] && $e['decision'] === $d));
    $people = $m->people($id);
    contest_review_nav($url($slug, 'entries'), $f, ['pending' => $counts['pending'], 'accepted' => $counts['accepted'], 'rejected' => $counts['rejected'], 'people' => $counts['participants']], ['people' => 'Participants']);
    if ($f === 'people'):
        if (!$people): ?><div class="empty-note">Nobody has joined yet.</div><?php else:
        $byMember = []; foreach ($entries as $e) $byMember[$e['member_id']][] = $e; ?>
        <div class="tbl-wrap"><table class="tbl"><tr><th>Participant</th><th class="num">Entries</th><th class="num">Words</th><th>Status</th></tr>
        <?php foreach ($people as $p): $mine = $byMember[$p['member_id']] ?? []; $below = (int) $p['entries'] - (int) $p['ok']; ?>
            <tr><td><?= $h($p['username']) ?>
                <?php if ($mine): ?><details class="ppl"><summary>Show entries</summary><ul>
                    <?php foreach ($mine as $e): ?><li><a dir="auto" target="_blank" rel="noopener" href="https://<?= $h($e['wiki']) ?>/wiki/<?= rawurlencode(str_replace(' ', '_', $e['title'])) ?>"><?= $h($e['title']) ?></a>
                        &middot; <?= number_format((int) $e['words']) ?> words &middot; <?= $e['is_new'] ? 'new' : 'expanded' ?> &middot; <?= $e['eligible'] ? $h($e['decision']) : '<strong>below minimum</strong>' ?></li><?php endforeach; ?>
                </ul></details><?php endif; ?></td>
                <td class="num"><?= (int) $p['entries'] ?></td><td class="num"><?= number_format((int) $p['words']) ?></td>
                <td><?= !$p['entries'] ? 'Joined, no entries' : ($below ? $below . ' below minimum' : 'All entries eligible') ?></td></tr>
        <?php endforeach; ?></table></div>
        <?php endif;
    else:
        contest_review_cards($queue($f), $f, (bool) $winners);
    endif; ?>

<?php elseif ($tab === 'rewards'): ?>
    <?php if ($winners): ?><div class="fcard wide"><h3>Rewards</h3><p>Results are published, so the rewards are fixed. See the Results tab.</p></div>
    <?php else: ?>
    <form method="POST" class="fcard wide"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="rewards">
        <?php reward_fields($rewards); ?>
        <?php if ($c['status'] === 'open'): ?><p class="hint">You can still change the rewards while the contest is open.</p><?php endif; ?>
        <button type="submit">Save rewards</button></form>
    <?php endif; ?>

<?php else: /* results */ ?>
    <?php if ($winners): ?><h2 class="sec-title">Results</h2><div class="kv"><?php foreach ($winners as $w): ?><div><span><?= $h($w['label']) ?></span><strong><?= $h($w['username']) ?></strong> <?= $h(str_replace('_', ' ', $w['status'])) ?></div><?php endforeach; ?></div><?php endif; ?>
    <h2 class="sec-title"><?= $c['status'] === 'closed' ? 'Final standings' : 'Standing so far' ?></h2>
    <?php $board = $m->leaderboard($id); if (!$board): ?><div class="empty-note">No accepted entries yet.</div><?php else: ?>
        <div class="tbl-wrap"><table class="tbl"><tr><th>Rank</th><th>Participant</th><th class="num">Pages</th><th class="num">Score</th></tr>
        <?php foreach ($board as $i => $r): ?><tr><td><?= $i + 1 ?></td><td><?= $h($r['username']) ?></td><td class="num"><?= (int) $r['pages'] ?></td><td class="num"><?= (int) $r['points'] ?></td></tr><?php endforeach; ?></table></div>
    <?php endif; ?>
    <?php if (!$winners): ?>
        <?php if ($c['status'] === 'closed' && $rewards): $standings = $rm->standings($id); $n = 0; ?>
        <form method="POST" class="fcard wide"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="publish"><h3>Publish results</h3><p class="intro">Filled in by score. Change a name to settle a tie. This cannot be undone.</p>
            <?php foreach ($rewards as $pos => $r): $pick = $standings[$n++]['member_id'] ?? ''; ?>
                <div class="field"><label><?= $h($r['label']) ?></label><select name="win[<?= $pos ?>]"><option value="">Nobody</option><?php foreach ($standings as $b): ?><option value="<?= $h($b['member_id']) ?>"<?= $b['member_id'] === $pick ? ' selected' : '' ?>><?= $h($b['username']) ?> (<?= (int) $b['score'] ?>)</option><?php endforeach; ?></select></div>
            <?php endforeach; ?><button type="submit">Publish results</button></form>
        <?php else: ?><p class="hint">Close the contest<?= $rewards ? '' : ' and set the rewards' ?> to publish the results.</p><?php endif; ?>
    <?php endif; ?>
<?php endif; endif; engage_footer(); ?>
