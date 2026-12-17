<?php
/** A photo contest on /contests?c=slug: public page, jury voting and results. Included by contests.php. */
require_once __DIR__ . '/../models/PhotoContestModel.php';

require_once __DIR__ . '/../includes/wikitext.php';
$pm = new PhotoContestModel();
$h = fn($v) => htmlspecialchars((string) $v);
$id = (int) $c['id'];
$self = '/contests?c=' . rawurlencode($c['slug']);
$isJuror = $m->isJuror($c, $u);
$rounds = $pm->rounds($id);
$round = $rounds ? end($rounds) : null;
$voting = $isJuror && $round && $round['status'] === 'open';
$error = '';
$ok = (string) ($_SESSION['cflash'] ?? ''); unset($_SESSION['cflash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    try {
        if (!$u) throw new InvalidArgumentException('Please log in first.');
        $a = (string) ($_POST['action'] ?? '');
        $rid = (int) ($_POST['round_id'] ?? 0);
        $next = '';
        if ($a === 'vote' || $a === 'rank') {
            if (!$isJuror) throw new InvalidArgumentException('Only jury members can vote.');
            if ($a === 'vote') {
                $pm->vote($c, $rid, (int) ($_POST['photo_id'] ?? 0), (int) ($_POST['value'] ?? -1), $u['username']);
                $next = '&n=' . ((int) ($_POST['n'] ?? 0) + 1);
            } else {
                $pm->rank($c, $rid, (array) ($_POST['place'] ?? []), $u['username']);
                $_SESSION['cflash'] = 'Your ranking is saved.';
            }
        }
        elseif ($a === 'upi') $rm->saveUpi((int) $_POST['winner_id'], $u['key'], (string) $_POST['upi']);
        elseif ($a === 'email') $rm->saveEmail((int) $_POST['winner_id'], $u['key'], (string) $_POST['email']);
        header('Location: ' . $self . $next);
        exit;
    } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
}

engage_header(['page' => 'contests', 'title' => $c['name'], 'wide' => true, 'member' => MemberSession::current(), 'back' => ['All contests', '/contests']]);
if ($error) echo '<div class="alert error">' . $h($error) . '</div>';
if ($ok) echo '<div class="alert ok">' . $h($ok) . '</div>';
$csrf = CSRF::getInputField();
$results = $pm->results($id);

if ($results): ?>
<h2 class="sec-title">Winners</h2>
<div class="tiles"><?php foreach ($results as $w): ?>
    <div class="qcard">
        <a href="<?= $h($w['page_url']) ?>" target="_blank" rel="noopener"><img class="photo-thumb" loading="lazy" src="<?= $h($w['thumb_url']) ?>" alt="<?= $h(preg_replace('/^File:|\.\w+$/', '', $w['title'])) ?>"></a>
        <h3><?= $h($w['label']) ?></h3>
        <p class="qmeta">Photo by <?= $h($w['username']) ?><?= $w['licence'] ? ', ' . $h($w['licence']) : '' ?></p>
        <?php if ($u && $u['key'] === $w['member_id'] && in_array($w['status'], ['awaiting_details', 'ready'], true) && $w['prize_type'] !== 'none'): $cash = $w['prize_type'] === 'cash'; ?>
        <form method="POST" class="qform"><?= $csrf ?><input type="hidden" name="winner_id" value="<?= (int) $w['id'] ?>">
            <input name="<?= $cash ? 'upi' : 'email' ?>" required placeholder="<?= $cash ? 'Your UPI ID' : 'Email for your voucher' ?>" value="<?= $h($cash ? $w['upi_id'] : $w['email']) ?>">
            <button name="action" value="<?= $cash ? 'upi' : 'email' ?>">Save</button></form>
        <?php endif; ?>
    </div>
<?php endforeach; ?></div>
<?php if (!$u): ?><p><a href="/contests/login?next=<?= $h(rawurlencode($self)) ?>">Winners: sign in with Wikimedia to add your prize details</a></p><?php endif; ?>
<?php else:
    $total = count($pm->photos($id));
    $cat = (string) (array_column($pm->all(), 'category', 'id')[$id] ?? '');
    $live = $c['status'] === 'open' && time() >= strtotime($c['starts_at'] . ' UTC') && time() <= strtotime($c['ends_at'] . ' UTC'); ?>
<section class="chero">
    <span class="st <?= $live ? 'open' : '' ?>"><?= $live ? 'Open for uploads' : (time() < strtotime($c['starts_at'] . ' UTC') ? 'Starting soon' : 'Uploads closed') ?></span>
    <p><?= ContestModel::ist($c['starts_at']) ?> to <?= ContestModel::ist($c['ends_at']) ?> IST</p>
    <?php if ($total): ?><p class="big"><b><?= $total ?></b> images received</p><?php endif; ?>
    <div><a class="go" href="https://commons.wikimedia.org/wiki/Category:<?= $h(rawurlencode(str_replace(' ', '_', $cat))) ?>" target="_blank" rel="noopener">See the entries on Commons</a>
    <?php if (!$u): ?><a href="/contests/login?next=<?= $h(rawurlencode($self)) ?>">Jury sign in</a><?php endif; ?></div>
</section>
<?php if (trim((string) $c['rules']) !== ''): ?><div class="fcard wide" dir="auto"><h2>About and rules</h2><?= MiniWikiText::render($c['rules']) ?></div><?php endif; ?>
<?php endif;

if ($voting && !$results):
    $list = $pm->ballot((int) $round['id'], $u['username']);
    $mine = $pm->votes((int) $round['id'], $u['username']);
    if ($round['type'] === 'ranking'): $top = min(6, count($list)); ?>
<form method="POST" class="fcard wide"><?= $csrf ?><input type="hidden" name="round_id" value="<?= (int) $round['id'] ?>">
    <h2>Final ranking</h2><p>Give places 1 to <?= $top ?>. 1 is the best.</p>
    <div class="tiles"><?php foreach ($list as $k => $p): ?>
        <div class="qcard"><a href="<?= $h($p['thumb_url']) ?>" target="_blank" rel="noopener"><img class="photo-thumb" loading="lazy" src="<?= $h($p['thumb_url']) ?>" alt="Image <?= $k + 1 ?>"></a>
            <label>Place <select name="place[<?= (int) $p['id'] ?>]"><option value="0">None</option>
                <?php for ($i = 1; $i <= $top; $i++): ?><option<?= (int) ($_POST['place'][$p['id']] ?? $mine[$p['id']] ?? 0) === $i ? ' selected' : '' ?>><?= $i ?></option><?php endfor; ?></select></label></div>
    <?php endforeach; ?></div>
    <button class="btn-solid" name="action" value="rank">Save ranking</button>
</form>
<?php elseif ($list):
        // Without ?n=, continue from the first image not voted on.
        $n = isset($_GET['n']) ? max(0, (int) $_GET['n']) : null;
        if ($n === null) foreach ($list as $k => $p) if (!isset($mine[$p['id']])) { $n = $k; break; }
        $n = min($n ?? 0, count($list) - 1);
        $p = $list[$n];
        $options = $round['type'] === 'yesno' ? [1 => 'Keep', 0 => 'Drop'] : [1 => '1', 2 => '2', 3 => '3', 4 => '4', 5 => '5'];
?>
<form method="POST" class="fcard wide"><?= $csrf ?><input type="hidden" name="round_id" value="<?= (int) $round['id'] ?>"><input type="hidden" name="photo_id" value="<?= (int) $p['id'] ?>"><input type="hidden" name="n" value="<?= $n ?>"><input type="hidden" name="action" value="vote">
    <h2>Image <?= $n + 1 ?> of <?= count($list) ?></h2><p><?= count($mine) ?> done</p>
    <img class="photo-large" src="<?= $h($p['thumb_url']) ?>" alt="Image <?= $n + 1 ?>">
    <div class="qactions"><?php foreach ($options as $value => $label): ?>
        <button name="value" value="<?= $value ?>"<?= isset($mine[$p['id']]) && (int) $mine[$p['id']] === $value ? ' aria-pressed="true" class="btn-ok"' : '' ?>><?= $label ?></button>
    <?php endforeach; ?></div>
    <p><?php if ($n): ?><a href="<?= $h($self . '&n=' . ($n - 1)) ?>">Previous</a> <?php endif; ?><?php if ($n < count($list) - 1): ?><a href="<?= $h($self . '&n=' . ($n + 1)) ?>">Next</a><?php endif; ?></p>
</form>
<?php endif;
endif;
engage_footer();
