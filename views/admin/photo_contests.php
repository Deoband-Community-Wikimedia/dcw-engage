<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../includes/contest_winners_admin.php';
require_once __DIR__ . '/../../includes/amount_helpers.php';
require_once __DIR__ . '/../../models/PhotoContestModel.php';
require_once __DIR__ . '/../../models/ContestRewardModel.php';
requireRole(['organizer', 'owner']);

$m = new PhotoContestModel(); $by = currentAdminIdentifier();
$h = fn($v) => htmlspecialchars((string) $v);
$cm = new ContestModel(); $rm = new ContestRewardModel();
$all = $m->all();
$c = null;
foreach ($all as $x) if ((int) $x['id'] === (int) ($_GET['c'] ?? 0)) $c = $x;
$f = in_array($_GET['f'] ?? '', ['in', 'out'], true) ? $_GET['f'] : 'flagged';
$tab = in_array($_GET['tab'] ?? '', ['overview', 'images', 'jury', 'rewards', 'results'], true) ? $_GET['tab'] : 'overview';
$error = '';
$ok = (string) ($_SESSION['aflash'] ?? ''); unset($_SESSION['aflash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    try {
        $a = (string) ($_POST['action'] ?? '');
        $id = $c ? (int) $c['id'] : 0;
        if ($a === 'create') { $id = $m->create($_POST, $by); $_SESSION['aflash'] = 'Saved. Import the images after the deadline.'; }
        elseif ($c && $a === 'import') $_SESSION['aflash'] = $m->import($c) . ' images imported.';
        elseif ($c && $a === 'decide') $m->decide($id, (int) ($_POST['photo_id'] ?? 0), (string) ($_POST['decision'] ?? ''), $by);
        elseif ($c && $a === 'remove_all') $m->removeAllFlagged($id, $by);
        elseif ($c && $a === 'status') $cm->setStatus($id, (string) ($_POST['status'] ?? ''), $by);
        elseif ($c && $a === 'jurors') $m->saveJuryAndRules($c, (string) ($_POST['jurors'] ?? ''), (string) ($_POST['rules'] ?? ''), $by, (string) ($_POST['wiki_page'] ?? ''));
        elseif ($c && $a === 'rewards') $rm->save($id, 'both', (array) ($_POST['r'] ?? []));
        elseif ($c && $a === 'start') $m->startRound($c, (string) ($_POST['type'] ?? ''), (int) ($_POST['advance'] ?? 0), $by);
        elseif ($c && $a === 'close') $m->closeRound($c, $by);
        elseif ($c && $a === 'reopen') $m->reopenRound($c, $by);
        elseif ($c && ($a === 'notify' || $a === 'claim_link')) $_SESSION['aflash'] = contest_winner_action($c, $a, (int) ($_POST['winner_id'] ?? 0), $by);
        elseif ($c && $a === 'publish') {
            if (empty($_POST['checked'])) throw new InvalidArgumentException('Confirm the copyright check first.');
            $m->publish($c, (array) ($_POST['win'] ?? []), $by, Auth::isOwner());
            $_SESSION['aflash'] = (new ContestClaim())->afterPublish($c);
        }
        header('Location: /admin/photo-contests?c=' . $id . '&tab=' . $tab . '&f=' . $f); exit;
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    } catch (RuntimeException $e) {
        app_log('Photo contest: ' . $e->getMessage());
        $error = 'Commons or the database did not respond. Try again.';
    }
}

if (!$c && ($_GET['new'] ?? '') !== '1' && !$error) { header('Location: /admin/contests'); exit; }

engage_header(['page' => 'admin-contests', 'title' => $c ? $c['name'] : 'Photo contests', 'back' => ['All contests', '/admin/contests'], 'wide' => true]);
if ($ok) echo '<div class="alert ok">' . $h($ok) . '</div>';
if ($error) echo '<div class="alert error">' . $h($error) . '</div>';
$csrf = CSRF::getInputField();

if (!$c): ?>
<form method="POST" class="fcard wide"><?= $csrf ?><input type="hidden" name="action" value="create">
    <h2>New photo contest</h2>
    <div class="field"><label>Name <input type="text" name="name" maxlength="160" required></label></div>
    <div class="field"><label>Slug <input type="text" name="slug" pattern="[a-z0-9\-]{3,60}" required></label></div>
    <div class="field"><label>Commons category (name or address) <input type="text" name="category" required></label></div>
    <div class="field"><label>Opens (IST) <input type="datetime-local" name="starts_at" required></label></div>
    <div class="field"><label>Closes (IST) <input type="datetime-local" name="ends_at" required></label></div>
    <div class="field"><label>Minimum file size (MB) <input type="number" name="min_mb" value="2" min="0" max="100" step="0.1" required></label></div>
    <button class="btn-solid sm">Save draft</button>
</form>
<?php else:
    $photos = $m->photos((int) $c['id']);
    $count = ['flagged' => 0, 'in' => 0, 'out' => 0];
    foreach ($photos as $p) $count[PhotoContestModel::bucket($p)]++;
    $base = '/admin/photo-contests?c=' . (int) $c['id'] . '&tab=' . $tab . '&f=';
?>
<?php
    $rounds = $m->rounds((int) $c['id']);
    $last = $rounds ? end($rounds) : null;
    $rewards = $rm->rewards((int) $c['id']);
    $results = $m->results((int) $c['id']);
    $finalists = $m->finalists((int) $c['id']);
    $post = '<form method="POST" action="' . $h($base . $f) . '" class="fcard wide">' . $csrf;
    $names = ['yesno' => 'Keep or drop', 'rating' => 'Rating 1 to 5', 'ranking' => 'Final ranking'];
?>
<form method="POST" action="<?= $h($base . $f) ?>" class="mstrip"><?= $csrf ?><input type="hidden" name="action" value="status">
    <span class="tag st-<?= $h($c['status']) ?>"><?= $h(ucfirst($c['status'])) ?></span>
    <span><?= ist_datetime($c['starts_at']) ?> to <?= ist_datetime($c['ends_at']) ?> IST</span>
    <?php if ($c['status'] !== 'open' && !$results): ?><button class="<?= $c['status'] === 'closed' ? 'btn-ghost' : 'btn-solid sm' ?>" name="status" value="open"><?= $c['status'] === 'closed' ? 'Reopen' : 'Open contest' ?></button><?php endif; ?>
    <?php if ($c['status'] === 'open'): ?><button class="btn-danger-ghost caution" name="status" value="closed" data-confirm="Close this contest? Nobody can add entries after this.">Close</button><?php endif; ?>
</form>
<nav class="tabs"><?php foreach (['overview' => 'Overview', 'images' => 'Images', 'jury' => 'Jury rounds', 'rewards' => 'Rewards', 'results' => 'Results'] as $k => $l): ?>
    <a class="tab<?= $k === $tab ? ' on' : '' ?>" href="<?= $h('/admin/photo-contests?c=' . (int) $c['id'] . '&tab=' . $k) ?>"><?= $l ?><?php if ($k === 'images' && $count['flagged']): ?> <span class="count"><?= $count['flagged'] ?></span><?php endif; ?></a>
<?php endforeach; ?></nav>
<?php if ($tab === 'overview'):
    $to = fn($t) => '/admin/photo-contests?c=' . (int) $c['id'] . '&tab=' . $t;
    [$next, $where] = $results ? ['Results are published.', 'results'] : (!$photos ? ['Import the images after the deadline.', 'images']
        : ($count['flagged'] && !$rounds ? ['Check the flagged images.', 'images'] : ($finalists ? ['Publish the results.', 'results'] : ['Run the jury rounds.', 'jury'])));
    $public = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'engage.dcwwiki.org') . '/contests?c=' . rawurlencode($c['slug']); ?>
<div class="kv"><div><span>Images</span><strong class="big"><?= count($photos) ?></strong></div><div><span>Flagged</span><strong class="big"><?= $count['flagged'] ?></strong></div>
    <div><span>Going to jury</span><strong class="big"><?= $count['in'] ?></strong></div><div><span>Rounds</span><strong class="big"><?= count($rounds) ?></strong></div></div>
<div class="mstrip"><strong>Next step</strong><span><?= $next ?></span><a class="btn-solid sm" href="<?= $h($to($where)) ?>">Go</a></div>
<?php if ($c['status'] !== 'draft'): ?><div class="mstrip"><strong>Public page</strong><span dir="ltr"><?= $h($public) ?></span><a class="btn-ghost" href="<?= $h($public) ?>" target="_blank" rel="noopener">View</a></div><?php endif; ?>
<?php if ($results): ?><div class="empty-note">Results are published, so the jury, rules and event page are locked.</div>
<?php else: ?>
<?= $post ?><input type="hidden" name="action" value="jurors">
    <h2>Jury and rules</h2>
    <div class="field"><label>Jury Wikimedia usernames, one per line <textarea name="jurors" rows="4"><?= $h($c['jurors']) ?></textarea></label></div>
    <div class="field"><label>Rules <textarea name="rules" rows="5" dir="auto"><?= $h($c['rules']) ?></textarea></label><span class="hint">Wikitext: '''bold''', == heading ==, * list, [https://… link text]</span></div>
    <div class="field"><label>Event page on dcwwiki.org (optional) <input type="text" name="wiki_page" maxlength="500" value="<?= $h($c['wiki_page'] ?? '') ?>"></label><span class="hint">Address or title. The home page then lists this contest once, not also as an event.</span></div>
    <button class="btn-solid sm">Save</button>
</form>
<?php endif; ?>
<?php elseif ($tab === 'rewards'): ?>
<?php if (!$results): ?>
<?= $post ?><input type="hidden" name="action" value="rewards">
    <h2>Rewards</h2>
    <?php foreach (ContestRewardModel::PLACES as $i => $label): $r = $rewards[$i + 1] ?? []; ?>
    <div class="field"><label><?= $h($label) ?>: rupees <input type="text" name="r[<?= $i ?>][amount]" inputmode="decimal" value="<?= !empty($r['amount_paise']) ? $h($r['amount_paise'] / 100) : '' ?>"></label>
        <label>Paid as <select name="r[<?= $i ?>][type]"><option value="voucher">Voucher</option><option value="cash"<?= ($r['prize_type'] ?? '') === 'cash' ? ' selected' : '' ?>>Cash</option></select></label>
        <label>Points <input type="number" min="0" name="r[<?= $i ?>][points]" value="<?= (int) ($r['points'] ?? 0) ?>"></label></div>
    <?php endforeach; ?>
    <button class="btn-solid sm">Save rewards</button>
</form>
<?php endif; ?>
<?php if ($results): ?><div class="empty-note">Results are published, so rewards are fixed.</div><?php endif; ?>
<?php elseif ($tab === 'jury'): ?>
<?= $post ?>
    <h2>Rounds</h2>
    <?php foreach ($rounds as $n => $r): $entries = $m->entries((int) $r['id']); ?>
    <p>Round <?= $n + 1 ?>: <?= $names[$r['type']] ?>, <?= count($entries) ?> images, <?= $h($r['status']) ?></p>
    <?php if ($r['status'] === 'open'): foreach (ContestModel::jurorList($c['jurors']) as $j): ?>
        <p class="qmeta"><?= $h($j) ?>: <?= count($m->votes((int) $r['id'], $j)) ?> of <?= $r['type'] === 'ranking' ? min(6, count($m->ballot((int) $r['id'], $j))) : count($m->ballot((int) $r['id'], $j)) ?></p>
    <?php endforeach; endif; endforeach; ?>
    <?php if ($last && $last['status'] === 'open'): ?>
        <button class="btn-danger-ghost caution" name="action" value="close">Close this round</button>
    <?php elseif (!$results): ?>
        <?php if ($last): ?><button class="btn-ghost" name="action" value="reopen">Reopen last round</button><?php endif; ?>
        <?php if (!$last || $last['type'] !== 'ranking'): ?>
        <div class="field"><label>Next round <select name="type"><?php foreach ($names as $k => $v): ?><option value="<?= $k ?>"><?= $v ?></option><?php endforeach; ?></select></label></div>
        <div class="field"><label>How many go through (not used for the final) <input type="number" name="advance" min="1" value="30"></label></div>
        <button class="btn-solid sm" name="action" value="start">Start round</button>
        <?php endif; ?>
    <?php endif; ?>
</form>
<?php elseif ($tab === 'results'): ?>
<?php if ($results): ?>
<h2 class="sec-title">Winners</h2><?php contest_winners_admin($results); ?>
<?php elseif ($finalists): $places = array_keys($rewards); $pick = PhotoContestModel::suggest($finalists, $places); ?>
<?= $post ?><input type="hidden" name="action" value="publish">
    <h2>Publish results</h2>
    <p>Filled in by final score, one prize per person. As chair, change a choice to settle a tie. This cannot be undone.</p>
    <?php if (!$rewards): ?><p>Save the rewards first.</p><?php endif; ?>
    <div class="tiles"><?php foreach ($finalists as $n => $p): ?><a class="qcard" href="<?= $h($p['page_url']) ?>" target="_blank" rel="noopener">
        <img class="photo-thumb" loading="lazy" src="<?= $h($p['thumb_url']) ?>" alt="Finalist <?= $n + 1 ?>"><p class="qmeta">#<?= $n + 1 ?>, <?= $h($p['uploader']) ?>, score <?= $h($p['score']) ?></p></a><?php endforeach; ?></div>
    <?php foreach ($places as $pos): ?>
    <div class="field"><label><?= $h($rewards[$pos]['label']) ?> <select name="win[<?= (int) $pos ?>]"><option value="">Nobody</option>
        <?php foreach ($finalists as $n => $p): ?><option value="<?= (int) $p['id'] ?>"<?= ($pick[$pos] ?? 0) === (int) $p['id'] ? ' selected' : '' ?>>#<?= $n + 1 ?> <?= $h($p['uploader']) ?></option><?php endforeach; ?>
    </select></label></div>
    <?php endforeach; ?>
    <label><input type="checkbox" name="checked" value="1" required> I have checked the winning files for copyright problems</label>
    <button class="btn-solid sm">Publish</button>
</form>
<?php endif; ?>
<?php if (!$results && !$finalists): ?><div class="empty-note">Results appear here after the final ranking round.</div><?php endif; ?>
<?php else: ?>
<?php if (!$rounds): ?><form method="POST" action="<?= $h($base . $f) ?>"><?= $csrf ?><button class="btn-ghost" name="action" value="import">Import from Commons</button></form><?php endif; ?>
<nav class="tabs"><?php foreach (['flagged' => 'Flagged', 'in' => 'Going to jury', 'out' => 'Removed'] as $k => $label): ?>
    <a class="tab<?= $k === $f ? ' on' : '' ?>" href="<?= $h($base . $k) ?>"><?= $label ?> <span class="count"><?= $count[$k] ?></span></a>
<?php endforeach; ?></nav>
<?php if ($f === 'flagged' && $count['flagged'] && !$rounds): ?>
<form method="POST" action="<?= $h($base . $f) ?>"><?= $csrf ?><button class="btn-bad" name="action" value="remove_all">Remove all flagged</button></form>
<?php endif; ?>
<?php if (!$count[$f]): ?><div class="empty-note">Nothing here.</div><?php endif; ?>
<div class="tiles"><?php foreach ($photos as $p): if (PhotoContestModel::bucket($p) !== $f) continue; ?>
    <form method="POST" action="<?= $h($base . $f) ?>" class="qcard"><?= $csrf ?><input type="hidden" name="action" value="decide"><input type="hidden" name="photo_id" value="<?= (int) $p['id'] ?>">
        <a href="<?= $h($p['page_url']) ?>" target="_blank" rel="noopener"><img class="photo-thumb" loading="lazy" src="<?= $h($p['thumb_url']) ?>" alt="<?= $h($p['title']) ?>"></a>
        <p class="qmeta" dir="auto"><?= $h(preg_replace('/^File:/', '', $p['title'])) ?><br><?= $h($p['uploader']) ?><br><?= number_format($p['bytes'] / 1000000, 2) ?> MB, <?= (int) $p['width'] ?> × <?= (int) $p['height'] ?></p>
        <?php if ($p['flag']): ?><p class="qmeta"><?= $h($p['flag']) ?></p><?php endif; ?>
        <div class="qactions">
            <?php if (!$rounds): ?>
            <?php if ($f !== 'out'): ?><button class="btn-bad" name="decision" value="removed">Remove</button><?php endif; ?>
            <?php if ($f !== 'in'): ?><button class="btn-ok" name="decision" value="kept">Keep</button><?php endif; ?>
            <?php endif; ?>
        </div>
    </form>
<?php endforeach; ?></div>
<?php endif; ?>
<?php endif;
engage_footer();
