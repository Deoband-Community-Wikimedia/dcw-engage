<?php
/** /contests and /contests?c=slug. Public to read; adding entries needs Wikimedia sign-in. */
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/engage_page.php';
require_once __DIR__ . '/../includes/amount_helpers.php';
require_once __DIR__ . '/../includes/wm_oauth.php';
require_once __DIR__ . '/../models/ContestRewardModel.php';

$u = ContestAuth::user();
$m = new ContestModel(); $rm = new ContestRewardModel();
$c = isset($_GET['c']) ? $m->find((string) $_GET['c']) : null;
if ($c && $c['status'] === 'draft') $c = null;
$self = '/contests' . ($c ? '?c=' . rawurlencode($c['slug']) : '');
$ok = (string) ($_SESSION['cflash'] ?? ''); unset($_SESSION['cflash']);
$error = isset($_GET['login']) ? 'Sign-in did not work. Please try again.' : '';

if ($c && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) die('Invalid CSRF token.');
    try {
        if (!$u) throw new InvalidArgumentException('Please log in first.');
        if (time() - (int) ($_SESSION['cs_last'] ?? 0) < 3) throw new InvalidArgumentException('Please wait a few seconds between requests.');
        $_SESSION['cs_last'] = time();
        $a = (string) ($_POST['action'] ?? '');
        $say = function (array $r) {
            return $r['eligible'] ? $r['title'] . ': ' . $r['words'] . ' words (' . ($r['new'] ? 'new page' : 'expanded') . '). The jury will review it.'
                                  : $r['title'] . ' is saved, but it is below the minimum: ' . $r['words'] . ' of ' . $r['min'] . ' words.';
        };
        if ($a === 'add') $_SESSION['cflash'] = 'Added. ' . $say($m->submit($c, $u, (string) ($_POST['entry'] ?? '')));
        elseif ($a === 'recheck') $_SESSION['cflash'] = 'Checked again. ' . $say($m->recheck($c, $u, (int) $_POST['page_id']));
        elseif ($a === 'withdraw') { $m->withdraw($c, $u, (int) $_POST['page_id']); $_SESSION['cflash'] = 'Entry removed.'; }
        elseif ($a === 'upi') $rm->saveUpi((int) $_POST['winner_id'], $u['key'], (string) $_POST['upi']);
        elseif ($a === 'email') $rm->saveEmail((int) $_POST['winner_id'], $u['key'], (string) $_POST['email']);
        header('Location: ' . $self);
        exit;
    } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
    catch (Throwable $e) { app_log('Contest: ' . $e->getMessage()); $error = 'Could not reach Wikimedia. Please try again.'; }
}
$h = fn($v) => htmlspecialchars((string) $v);
$date = fn($v) => ContestModel::ist($v);
$prize = fn($r) => implode(' + ', array_filter([$r['amount_paise'] ? rupees_label((int) $r['amount_paise']) . ' ' . $r['prize_type'] : '', ($r['points'] && strncmp($r['member_id'] ?? 'x', 'wm-', 3) !== 0) ? $r['points'] . ' points' : '']));
$login = '/contests/login?next=' . rawurlencode($self);
$memberLogin = '/member/login?next=' . rawurlencode($self);
$mrow = MemberSession::current();   // a member signed in to the portal gets the member look and menu
$wmChip = ($u && empty($u['portal'])) ? '<a class="chip-btn" href="/contests/logout">Sign out ' . $h($u['username']) . '</a>' : '';
engage_header(['page' => 'contests', 'title' => $c['name'] ?? 'Contests', 'wide' => true, 'member' => $mrow,
    'lead' => $c ? '' : 'Join a Wikimedia contest, add your entries and follow the leaderboard.',
    'description' => $c ? mb_strimwidth(trim(preg_replace('/\s+/', ' ', (string) $c['rules'])), 0, 160, '...') : 'Wikimedia contests by Deoband Community Wikimedia.',
    'back' => $c ? ['All contests', '/contests'] : ($mrow ? ['Dashboard', '/member/dashboard'] : ['Home', '/']),
    'tools' => $wmChip . ($mrow ? engage_member_menu($mrow, ['current' => '/contests']) : '')]);
if ($error) echo '<div class="alert error">' . $h($error) . '</div>';
if ($ok) echo '<div class="alert ok">' . $h($ok) . '</div>';

if (!$c): $list = $m->all(); ?>
<?php if (!$list): ?><div class="empty-note">No contests yet.</div><?php else: ?><div class="tiles">
<?php foreach ($list as $x): ?>
    <a class="tile has-pill" href="/contests?c=<?= $h($x['slug']) ?>"><span class="tick">&#9733;</span>
        <span><h3><?= $h($x['name']) ?></h3><p><?= $date($x['starts_at']) ?> to <?= $date($x['ends_at']) ?> IST</p></span>
        <span class="pill"><?= $h(ucfirst($x['status'])) ?></span></a>
<?php endforeach; ?></div><?php endif; ?>
<?php else:
    $running = $c['status'] === 'open' && time() >= strtotime($c['starts_at'] . ' UTC') && time() <= strtotime($c['ends_at'] . ' UTC');
    $left = (int) ceil((strtotime($c['ends_at'] . ' UTC') - time()) / 86400);
    $tab = in_array($_GET['tab'] ?? '', ['mine', 'rules'], true) ? $_GET['tab'] : 'board';
    $winners = $rm->winners((int) $c['id']); ?>
<div class="mstrip">
    <div><span class="pill"><?= $running ? $left . ' day' . ($left === 1 ? '' : 's') . ' left' : 'Not running' ?></span>
        <p><?= $date($c['starts_at']) ?> to <?= $date($c['ends_at']) ?> IST &middot; <?= $h($c['wikis']) ?></p></div>
    <?php if (!$u && $mrow): ?><a class="btn-pill" href="/member/profile#wikimedia">Verify your Wikimedia username to join</a>
    <?php elseif (!$u): ?><a class="btn-pill" href="<?= $h($memberLogin) ?>">Member login</a> <a class="btn-pill" href="<?= $h($login) ?>">Log in with Wikimedia</a><?php endif; ?>
</div>
<?php foreach ($winners as $w): if (!$u || $w['member_id'] !== $u['key'] || $w['status'] === 'no_payment') continue; ?>
    <div class="action-banner"><strong><?= $h($w['label']) ?>: <?= $h($prize($w)) ?></strong>
    <?php if ($w['status'] === 'paid'): ?><span>Sent.</span>
    <?php elseif ($w['prize_type'] === 'cash'): ?>
        <form method="POST" class="qform"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="upi"><input type="hidden" name="winner_id" value="<?= (int) $w['id'] ?>"><input type="text" name="upi" required placeholder="Your UPI ID" value="<?= $h($w['upi_id']) ?>"><button class="btn-ok">Save</button></form>
    <?php elseif (!$u['member']): ?>
        <form method="POST" class="qform"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="email"><input type="hidden" name="winner_id" value="<?= (int) $w['id'] ?>"><input type="text" name="email" required placeholder="Email for your voucher" value="<?= $h($w['email'] ?: $u['email']) ?>"><button class="btn-ok">Save</button></form>
    <?php else: ?><span>Your voucher will be emailed to your member email.</span><?php endif; ?></div>
<?php endforeach; ?>
<?php $show = $winners ?: $rm->rewards((int) $c['id']); if ($show): ?><div class="kv">
    <?php foreach ($show as $r): ?><div><span><?= $h($r['label']) ?></span><strong><?= isset($r['username']) ? $h($r['username']) . ' &middot; ' : '' ?><?= $h($prize($r)) ?></strong></div><?php endforeach; ?>
</div><?php endif; ?>
<nav class="tabs"><?php foreach (['board' => 'Leaderboard', 'mine' => 'My entries', 'rules' => 'Rules'] as $k => $l): ?>
    <a class="tab<?= $k === $tab ? ' on' : '' ?>" href="?c=<?= $h($c['slug']) ?>&amp;tab=<?= $k ?>"><?= $l ?></a><?php endforeach; ?></nav>
<?php if ($tab === 'rules'): ?><div class="fcard wide"><?= nl2br($h($c['rules'])) ?>
    <p class="hint">Entries need at least <?= (int) $c['min_new_words'] ?> words added for a new page, or <?= (int) $c['min_expand_words'] ?> for an expanded one, from your own edits made during the contest.</p></div>
<?php elseif ($tab === 'board'): $board = $m->leaderboard((int) $c['id']); if (!$board): ?><div class="empty-note">No accepted entries yet.</div><?php else: ?>
    <div class="tbl-wrap"><table class="tbl"><tr><th>Rank</th><th>Participant</th><th class="num">Pages</th><th class="num">Score</th></tr>
    <?php foreach ($board as $i => $r): ?><tr><td><?= $i + 1 ?></td><td><?= $h($r['username']) ?></td><td class="num"><?= (int) $r['pages'] ?></td><td class="num"><?= (int) $r['points'] ?></td></tr><?php endforeach; ?></table></div>
<?php endif; else: ?>
    <?php if (!$u): ?><div class="empty-note"><?php if ($mrow): ?>Verify your Wikimedia username in <a href="/member/profile#wikimedia">your profile</a> to add entries.<?php else: ?>DCW members: <a href="<?= $h($memberLogin) ?>">log in with your Member ID</a>. Everyone else: <a href="<?= $h($login) ?>">log in with Wikimedia</a> to add entries.<?php endif; ?></div>
    <?php else: ?>
        <?php if ($running): ?><form method="POST" class="fcard wide"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="add">
            <div class="field"><label>Page title</label>
                <input type="text" name="entry" required placeholder="Page title or address"><span class="hint">Wiki: <?= $h($c['wikis']) ?> (set for this contest). We check it straight away against the contest rules.</span></div>
            <button type="submit">Add entry</button></form><?php endif; ?>
        <?php $mine = $m->pages((int) $c['id'], $u['key']); if (!$mine): ?><div class="empty-note">No entries yet.</div><?php else: ?>
        <div class="tbl-wrap"><table class="tbl"><tr><th>Page</th><th>Type</th><th class="num">Words</th><th>Status</th><th></th></tr>
        <?php foreach ($mine as $p): ?><tr><td><a dir="auto" href="https://<?= $h($p['wiki']) ?>/wiki/<?= rawurlencode(str_replace(' ', '_', $p['title'])) ?>"><?= $h($p['title']) ?></a><span class="sub"><?= $h($p['comment']) ?></span></td>
            <td><?= $p['is_new'] ? 'New' : 'Expanded' ?></td><td class="num"><?= number_format((int) $p['words']) ?></td><td><?= $h(ucfirst($p['decision'])) ?></td>
            <td class="act"><?php if ($running): foreach (['recheck' => 'Re-check', 'withdraw' => 'Remove'] as $a => $l): if ($a === 'withdraw' && $p['decision'] === 'accepted') continue; ?>
                <form method="POST" class="inline"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="<?= $a ?>"><input type="hidden" name="page_id" value="<?= (int) $p['id'] ?>"><button class="btn-ghost sm"><?= $l ?></button></form>
            <?php endforeach; endif; ?></td></tr><?php endforeach; ?></table></div>
    <?php endif; endif; endif; endif; engage_footer(); ?>
