<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../includes/amount_helpers.php';
require_once __DIR__ . '/../../models/MemberAuthModel.php';
require_once __DIR__ . '/../../includes/member_session.php';
require_once __DIR__ . '/../../models/ContestRewardModel.php';
require_once __DIR__ . '/../../models/MemberProfileModel.php';
MemberSession::requireLogin();
$member = MemberSession::current();
$mid = (string) $member['member_id'];
$m = new ContestModel(); $rm = new ContestRewardModel();
$c = isset($_GET['c']) ? $m->find((string) $_GET['c']) : null;
if ($c && $c['status'] === 'draft') $c = null;
$me = $c ? $m->participant((int) $c['id'], $mid) : null;
$error = '';
if ($c && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) die('Invalid CSRF token.');
    try {
        if (isset($_POST['upi'])) $rm->saveUpi((int) $_POST['winner_id'], $mid, (string) $_POST['upi']);
        elseif (!$me) {
            $name = (new MemberProfileModel())->verifiedUsername($mid);
            if ($name === '' || !MemberAuthModel::isActive($member)) throw new InvalidArgumentException('You need an active membership and a verified Wikimedia username.');
            $m->join($c, $mid, $name);
        } elseif ($c['status'] === 'open' && (!$me['fetched_at'] || time() - strtotime($me['fetched_at'] . ' UTC') > 600)) $m->refresh($c, $me);
        else throw new InvalidArgumentException('Updated recently. Try again in 10 minutes.');
        header('Location: /member/contests?c=' . rawurlencode($c['slug']));
        exit;
    } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
    catch (Throwable $e) { app_log('Contest: ' . $e->getMessage()); $error = 'Something went wrong. Please try again.'; }
}
$h = fn($v) => htmlspecialchars((string) $v);
$date = fn($v) => date('j M Y', strtotime($v));
$prize = fn($r) => implode(' + ', array_filter([$r['amount_paise'] ? rupees_label((int) $r['amount_paise']) . ' ' . $r['prize_type'] : '', $r['points'] ? $r['points'] . ' points' : '']));
engage_header(['page' => 'contests', 'title' => $c['name'] ?? 'Contests', 'member' => $member, 'wide' => true,
    'back' => $c ? ['All contests', '/member/contests'] : ['Dashboard', '/member/dashboard'],
    'tools' => engage_member_menu($member)]);
if ($error) echo '<div class="alert error">' . $h($error) . '</div>';
if (!$c): $list = $m->all(); ?>
<?php if (!$list): ?><div class="empty-note">No contests yet.</div><?php else: ?><div class="tiles">
<?php foreach ($list as $x): ?>
    <a class="tile has-pill" href="/member/contests?c=<?= $h($x['slug']) ?>"><span class="tick">&#9733;</span>
        <span><h3><?= $h($x['name']) ?></h3><p><?= $date($x['starts_at']) ?> to <?= $date($x['ends_at']) ?></p></span>
        <span class="pill"><?= $h(ucfirst($x['status'])) ?></span></a>
<?php endforeach; ?></div><?php endif; ?>
<?php else:
    $left = (int) ceil((strtotime($c['ends_at'] . ' UTC') - time()) / 86400);
    $tab = in_array($_GET['tab'] ?? '', ['mine', 'rules'], true) ? $_GET['tab'] : 'board';
    $winners = $rm->winners((int) $c['id']); ?>
<div class="mstrip">
    <div><span class="pill"><?= $c['status'] === 'open' && $left > 0 ? $left . ' day' . ($left === 1 ? '' : 's') . ' left' : 'Closed' ?></span>
        <p><?= $date($c['starts_at']) ?> to <?= $date($c['ends_at']) ?> (UTC) &middot; <?= $h($c['wikis']) ?></p></div>
    <?php if ($c['status'] === 'open' && $left > 0): ?><form method="POST"><?= CSRF::getInputField() ?><button class="btn-pill" style="border:0;cursor:pointer"><?= $me ? 'Update my edits' : 'Join contest' ?></button></form><?php endif; ?>
</div>
<?php foreach ($winners as $w): if ($w['member_id'] !== $mid || $w['status'] === 'no_payment') continue; ?>
    <div class="action-banner"><strong><?= $h($w['label']) ?>: <?= $h($prize($w)) ?></strong>
    <?php if ($w['prize_type'] === 'cash' && $w['status'] !== 'paid'): ?>
        <form method="POST" class="qform"><?= CSRF::getInputField() ?><input type="hidden" name="winner_id" value="<?= (int) $w['id'] ?>"><input type="text" name="upi" required placeholder="Your UPI ID" value="<?= $h($w['upi_id']) ?>"><button class="btn-ok">Save</button></form>
    <?php else: ?><span><?= $w['status'] === 'paid' ? 'Sent.' : 'Your voucher will be emailed to you.' ?></span><?php endif; ?></div>
<?php endforeach; ?>
<?php $show = $winners ?: $rm->rewards((int) $c['id']); if ($show): ?><div class="kv">
    <?php foreach ($show as $r): ?><div><span><?= $h($r['label']) ?></span><strong><?= isset($r['username']) ? $h($r['username']) . ' &middot; ' : '' ?><?= $h($prize($r)) ?></strong></div><?php endforeach; ?>
</div><?php endif; ?>
<nav class="tabs"><?php foreach (['board' => 'Leaderboard', 'mine' => 'My entries', 'rules' => 'Rules'] as $k => $l): ?>
    <a class="tab<?= $k === $tab ? ' on' : '' ?>" href="?c=<?= $h($c['slug']) ?>&amp;tab=<?= $k ?>"><?= $l ?></a><?php endforeach; ?></nav>
<?php if ($tab === 'rules'): ?><div class="fcard wide"><?= nl2br($h($c['rules'])) ?></div>
<?php elseif ($tab === 'board'): $board = $m->leaderboard((int) $c['id']); if (!$board): ?><div class="empty-note">No accepted entries yet.</div><?php else: ?>
    <div class="tbl-wrap"><table class="tbl"><tr><th>Rank</th><th>Participant</th><th class="num">Pages</th><th class="num">Score</th></tr>
    <?php foreach ($board as $i => $r): ?><tr><td><?= $i + 1 ?></td><td><?= $h($r['username']) ?></td><td class="num"><?= (int) $r['pages'] ?></td><td class="num"><?= (int) $r['points'] ?></td></tr><?php endforeach; ?></table></div>
<?php endif; else: $mine = $me ? $m->pages((int) $c['id'], $mid) : []; if (!$mine): ?><div class="empty-note">No eligible entries yet.</div><?php else: ?>
    <div class="tbl-wrap"><table class="tbl"><tr><th>Page</th><th>Type</th><th class="num">Words</th><th>Status</th></tr>
    <?php foreach ($mine as $p): ?><tr><td><a dir="auto" href="https://<?= $h($p['wiki']) ?>/wiki/<?= rawurlencode(str_replace(' ', '_', $p['title'])) ?>"><?= $h($p['title']) ?></a><span class="sub"><?= $h($p['comment']) ?></span></td><td><?= $p['is_new'] ? 'New' : 'Expanded' ?></td><td class="num"><?= number_format((int) $p['words']) ?></td><td><?= $h(ucfirst($p['decision'])) ?></td></tr><?php endforeach; ?></table></div>
<?php endif; endif; endif; engage_footer(); ?>
