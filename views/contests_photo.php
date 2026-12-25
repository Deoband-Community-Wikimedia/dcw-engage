<?php
/** A photo contest on /contests?c=slug: public page, jury voting and results. Included by contests.php. */
require_once __DIR__ . '/../models/PhotoContestModel.php';

require_once __DIR__ . '/../includes/wikitext.php';
require_once __DIR__ . '/../includes/wm_oauth.php';
$pm = new PhotoContestModel();
$h = fn($v) => htmlspecialchars((string) $v);
$id = (int) $c['id'];
$self = '/contests?c=' . rawurlencode($c['slug']);
$isJuror = $m->isJuror($c, $u);
$rounds = $pm->rounds($id);
$round = $rounds ? end($rounds) : null;
$voting = $isJuror && $round && $round['status'] === 'open';
$error = $claimError;
$mrow = MemberSession::current();
$ok = (string) ($_SESSION['cflash'] ?? ''); unset($_SESSION['cflash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    try {
        $a = (string) ($_POST['action'] ?? '');
        if ($a === 'upi' || $a === 'email') {
            contest_prize_save($rm, $rm->winners($id), $claim, $u, $mrow);
            header('Location: ' . $self);
            exit;
        }
        if (!$u) throw new InvalidArgumentException('Please log in first.');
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
        header('Location: ' . $self . $next);
        exit;
    } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
}

engage_header(['page' => 'contests', 'title' => $c['name'], 'wide' => true, 'member' => $mrow, 'back' => ['All contests', '/contests']]);
if ($error) echo '<div class="alert error">' . $h($error) . '</div>';
if ($ok) echo '<div class="alert ok">' . $h($ok) . '</div>';
$csrf = CSRF::getInputField();
$results = $pm->results($id);

if ($results):
    contest_prize_banners($results, $claim, $u, $mrow, $prize);
    contest_winner_cards($results, $prize);
    $cat = (string) (array_column($pm->all(), 'category', 'id')[$id] ?? ''); ?>
<p><a href="https://commons.wikimedia.org/wiki/Category:<?= $h(rawurlencode(str_replace(' ', '_', $cat))) ?>" target="_blank" rel="noopener">See all entries on Commons</a></p>
<?php if (trim((string) $c['rules']) !== ''): ?><div class="fcard wide" dir="auto"><h2>About and rules</h2><?= MiniWikiText::render($c['rules']) ?></div><?php endif; ?>
<?php else:
    $total = count($pm->photos($id));
    $cat = (string) (array_column($pm->all(), 'category', 'id')[$id] ?? '');
    $live = $c['status'] === 'open' && time() >= strtotime($c['starts_at'] . ' UTC') && time() <= strtotime($c['ends_at'] . ' UTC'); ?>
<section class="chero">
    <span class="st <?= $live ? 'open' : '' ?>"><?= $live ? 'Open for uploads' : (time() < strtotime($c['starts_at'] . ' UTC') ? 'Starting soon' : 'Uploads closed') ?></span>
    <p><?= ist_datetime($c['starts_at']) ?> to <?= ist_datetime($c['ends_at']) ?> IST</p>
    <?php if ($total): ?><p class="big"><b><?= $total ?></b> images received</p><?php endif; ?>
    <div><a class="go" href="https://commons.wikimedia.org/wiki/Category:<?= $h(rawurlencode(str_replace(' ', '_', $cat))) ?>" target="_blank" rel="noopener">See the entries on Commons</a>
    <?php if (!$u && WmOAuth::configured()): ?><a href="/contests/login?next=<?= $h(rawurlencode($self)) ?>">Jury sign in</a><?php endif; ?></div>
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
