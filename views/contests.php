<?php
/** /contests and /contests?c=slug. Public to read; joining needs a member or Wikimedia sign-in. Jurors review entries here. */
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/engage_page.php';
require_once __DIR__ . '/../includes/amount_helpers.php';
require_once __DIR__ . '/../includes/wm_oauth.php';
require_once __DIR__ . '/../models/ContestRewardModel.php';


// Review queue pieces (cards with Accept / Reject), used by the Entries tab and the jury tab.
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
 * One card per entry, with a comment box and Accept / Reject for pending entries only.
 * $locked = results published (no buttons). A decided entry (accepted or rejected) shows no buttons either.
 * $blocked($row) = true when this viewer may not review that entry (their own).
 * $rows must already be filtered to the queue being shown.
 */
function contest_review_cards(array $rows, string $f, bool $locked = false, ?callable $blocked = null): void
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
        <?php if ($locked || $p['decision'] !== 'pending'): ?>
            <?php if ($p['comment']): ?><p class="qmeta">Comment: <?= $h($p['comment']) ?></p><?php endif; ?>
        <?php elseif ($blocked && $blocked($p)): ?>
            <p class="qmeta">Your entry. Someone else has to review it.</p>
        <?php else: ?>
        <div class="qform"><textarea name="comment" rows="2" maxlength="500" placeholder="Comment (the participant sees it)"><?= $h($p['comment']) ?></textarea>
            <div class="qactions"><button class="btn-ok" name="decision" value="accepted">Accept</button><button class="btn-bad" name="decision" value="rejected">Reject</button></div></div>
        <?php endif; ?>
    </form>
<?php
    }
}

$u = ContestAuth::user();
$m = new ContestModel(); $rm = new ContestRewardModel();
$c = isset($_GET['c']) ? $m->find((string) $_GET['c']) : null;
if ($c && $c['status'] === 'draft') $c = null;
if ($c && $c['type'] === 'photo') { require __DIR__ . '/contests_photo.php'; return; }
$isJuror = $c && $m->isJuror($c, $u);
if ($c && $u) {
    try { $m->mergeIdentity($c, $u); }
    catch (Throwable $e) { app_log('Contest merge: ' . $e->getMessage()); }
}
$self = '/contests' . ($c ? '?c=' . rawurlencode($c['slug']) : '');
$ok = (string) ($_SESSION['cflash'] ?? ''); unset($_SESSION['cflash']);
$error = isset($_GET['login']) ? 'Sign-in did not work. Please try again.' : '';

if ($c && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) die('Invalid CSRF token.');
    try {
        if (!$u) throw new InvalidArgumentException('Please log in first.');
        $a = (string) ($_POST['action'] ?? '');
        // The pause protects the Wikimedia API, so it applies to adding and re-checking only, not to reviewing.
        if (in_array($a, ['add', 'recheck'], true)) {
            if (time() - (int) ($_SESSION['cs_last'] ?? 0) < 3) throw new InvalidArgumentException('Please wait a few seconds between requests.');
            $_SESSION['cs_last'] = time();
        }
        $say = function (array $r) {
            return $r['eligible'] ? $r['title'] . ': ' . $r['words'] . ' words (' . ($r['new'] ? 'new page' : 'expanded') . '). The jury will review it.'
                                  : $r['title'] . ' is saved, but it is below the minimum: ' . $r['words'] . ' of ' . $r['min'] . ' words.';
        };
        if ($a === 'review') {
            if (!$isJuror) throw new InvalidArgumentException('Only jury members can review entries.');
            $m->review($c, (int) $_POST['page_id'], (string) $_POST['decision'], (string) ($_POST['comment'] ?? ''), 'jury:' . $u['username'], $u['key']);
            $_SESSION['cflash'] = 'Saved.';
            header('Location: ' . $self . '&tab=review&f=' . rawurlencode((string) ($_POST['f'] ?? 'pending')));
            exit;
        }
        if ($a === 'join') { $m->join($c, $u['key'], $u['username']); $_SESSION['cflash'] = 'You have joined the contest.'; }
        elseif ($a === 'add') $_SESSION['cflash'] = 'Added. ' . $say($m->submit($c, $u, (string) ($_POST['entry'] ?? '')));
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

if (!$c): $list = $m->all(); $tot = $m->decisionTotals(); ?>
<?php require_once __DIR__ . '/../models/PhotoContestModel.php';
$photoList = array_filter((new PhotoContestModel())->all(), fn($x) => $x['status'] !== 'draft');
if ($photoList): ?><div class="tiles"><?php foreach ($photoList as $x): ?>
    <a class="tile has-pill" href="/contests?c=<?= $h($x['slug']) ?>"><span class="tick">&#9733;</span>
        <span><h3><?= $h($x['name']) ?></h3><p><?= $date($x['starts_at']) ?> to <?= $date($x['ends_at']) ?> IST</p><p>Photo contest</p></span>
        <span class="pill"><?= $h(ucfirst($x['status'])) ?></span></a>
<?php endforeach; ?></div><?php endif; ?>
<?php if (!$list && !$photoList): ?><div class="empty-note">No contests yet.</div><?php elseif ($list): ?><div class="tiles">
<?php foreach ($list as $x): $t = $tot[(int) $x['id']] ?? ['accepted' => 0, 'rejected' => 0]; ?>
    <a class="tile has-pill" href="/contests?c=<?= $h($x['slug']) ?>"><span class="tick">&#9733;</span>
        <span><h3><?= $h($x['name']) ?></h3><p><?= $date($x['starts_at']) ?> to <?= $date($x['ends_at']) ?> IST</p>
        <p>Accepted <?= (int) $t['accepted'] ?> &middot; Rejected <?= (int) $t['rejected'] ?> articles</p></span>
        <span class="pill"><?= $h(ucfirst($x['status'])) ?></span></a>
<?php endforeach; ?></div><?php endif; ?>
<?php else:
    $running = $c['status'] === 'open' && time() >= strtotime($c['starts_at'] . ' UTC') && time() <= strtotime($c['ends_at'] . ' UTC');
    $open = $c['status'] === 'open' && time() <= strtotime($c['ends_at'] . ' UTC');   // joining is allowed before the start too
    $left = (int) ceil((strtotime($c['ends_at'] . ' UTC') - time()) / 86400);
    $tabs = ['board' => 'Leaderboard', 'mine' => 'My entries', 'rules' => 'Rules'] + ($isJuror ? ['review' => 'Jury review'] : []);
    $tab = isset($tabs[$_GET['tab'] ?? '']) ? $_GET['tab'] : 'board';
    $winners = $rm->winners((int) $c['id']);
    $joined = $u && $m->participant((int) $c['id'], (string) $u['key']);
    $people = $m->participation((int) $c['id']);
    $pending = 0;
    if ($isJuror) {
        $cnt = $m->counts((int) $c['id']);
        $owner = ContestModel::isOwner();
        $blocked = fn($e) => !$owner && $m->isOwnEntry($e, $u);
        $all = array_values(array_filter($m->entries((int) $c['id']), fn($e) => $e['eligible']));
        $pending = count(array_filter($all, fn($e) => $e['decision'] === 'pending' && !$blocked($e)));
    } ?>
<div class="mstrip">
    <div><span class="pill"><?= $running ? $left . ' day' . ($left === 1 ? '' : 's') . ' left' : 'Not running' ?></span>
        <p><?= $date($c['starts_at']) ?> to <?= $date($c['ends_at']) ?> IST &middot; <?= $h($c['wikis']) ?> &middot; <?= $people['joined'] ?> joined &middot; <?= $people['submitted'] ?> submitted</p></div>
    <?php if ($joined): ?><span class="pill">Joined</span>
    <?php elseif ($u && $open): ?><form method="POST" class="inline"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="join"><button class="btn-ok">Join contest</button></form><?php endif; ?>
    <?php if (!$u && $mrow): ?><a class="btn-pill" href="/member/profile#wikimedia">Verify your Wikimedia username to join</a>
    <?php elseif (!$u): ?><a class="btn-pill" href="<?= $h($memberLogin) ?>"><?= $open ? 'Join as member' : 'Member login' ?></a> <a class="btn-pill" href="<?= $h($login) ?>"><?= $open ? 'Join with Wikimedia' : 'Log in with Wikimedia' ?></a><?php endif; ?>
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
<nav class="tabs"><?php foreach ($tabs as $k => $l): ?>
    <a class="tab<?= $k === $tab ? ' on' : '' ?>" href="?c=<?= $h($c['slug']) ?>&amp;tab=<?= $k ?>"><?= $l ?><?php if ($k === 'review' && $pending): ?> <span class="count"><?= (int) $pending ?></span><?php endif; ?></a><?php endforeach; ?></nav>
<?php if ($tab === 'rules'): ?><div class="fcard wide"><?= nl2br($h($c['rules'])) ?>
    <p class="hint">Entries need at least <?= (int) $c['min_new_words'] ?> words added for a new page, or <?= (int) $c['min_expand_words'] ?> for an expanded one, from your own edits made during the contest.</p></div>
<?php elseif ($tab === 'board'): $board = $m->leaderboard((int) $c['id']); if (!$board): ?><div class="empty-note">No accepted entries yet.</div><?php else: ?>
    <div class="tbl-wrap"><table class="tbl"><tr><th>Rank</th><th>Participant</th><th class="num">Pages</th><th class="num">Score</th></tr>
    <?php foreach ($board as $i => $r): ?><tr><td><?= $i + 1 ?></td><td><?= $h($r['username']) ?></td><td class="num"><?= (int) $r['pages'] ?></td><td class="num"><?= (int) $r['points'] ?></td></tr><?php endforeach; ?></table></div>
<?php endif; elseif ($tab === 'review'):
    $f = in_array($_GET['f'] ?? '', ['accepted', 'rejected'], true) ? $_GET['f'] : 'pending';
    contest_review_nav('?c=' . rawurlencode($c['slug']) . '&tab=review', $f, ['pending' => $cnt['pending'], 'accepted' => $cnt['accepted'], 'rejected' => $cnt['rejected']]);
    contest_review_cards(array_values(array_filter($all, fn($e) => $e['decision'] === $f)), $f, (bool) $winners, $blocked);
else: ?>
    <?php if (!$u): ?><div class="empty-note"><?php if ($mrow): ?>Verify your Wikimedia username in <a href="/member/profile#wikimedia">your profile</a> to add entries.<?php else: ?>DCW members: <a href="<?= $h($memberLogin) ?>">log in with your Member ID</a>. Everyone else: <a href="<?= $h($login) ?>">log in with Wikimedia</a> to join and add entries.<?php endif; ?></div>
    <?php else: ?>
        <?php if ($open && !$joined): ?><div class="empty-note">Press Join contest above to add entries.</div>
        <?php elseif ($running && $joined): ?><form method="POST" class="fcard wide"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="add">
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
