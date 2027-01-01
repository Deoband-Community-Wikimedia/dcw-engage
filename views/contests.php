<?php
/** /contests and /contests?c=slug. Public to read; joining needs a member or Wikimedia sign-in. Jurors review entries here. */
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/engage_page.php';
require_once __DIR__ . '/../includes/amount_helpers.php';
require_once __DIR__ . '/../includes/wikitext.php';
require_once __DIR__ . '/../includes/wm_oauth.php';
require_once __DIR__ . '/../models/ContestRewardModel.php';
require_once __DIR__ . '/../models/ContestClaim.php';
require_once __DIR__ . '/../includes/contest_prize_ui.php';


require_once __DIR__ . '/../includes/contest_review.php';

$u = ContestAuth::user();
$m = new ContestModel(); $rm = new ContestRewardModel();
$c = isset($_GET['c']) ? $m->find((string) $_GET['c']) : null;
if ($c && $c['status'] === 'draft') $c = null;
// A winner's private link: keep the token in the session and take it out of the address bar.
if ($c && isset($_GET['claim'])) {
    $_SESSION['contest_claim'][(int) $c['id']] = (string) $_GET['claim'];
    header('Location: /contests?c=' . rawurlencode($c['slug']));
    exit;
}
$claim = null; $claimError = '';
if ($c && isset($_SESSION['contest_claim'][(int) $c['id']])) {
    $claim = (new ContestClaim())->winnerByToken((int) $c['id'], $_SESSION['contest_claim'][(int) $c['id']]);
    if (!$claim) {
        unset($_SESSION['contest_claim'][(int) $c['id']]);
        $claimError = 'That link has expired or was replaced. Ask the organisers to send a new one.';
    }
}
$prize = fn($r) => implode(' + ', array_filter([$r['amount_paise'] ? rupees_label((int) $r['amount_paise']) . ' ' . $r['prize_type'] : '', ($r['points'] && strncmp($r['member_id'] ?? 'x', 'wm-', 3) !== 0) ? $r['points'] . ' points' : '']));
if ($c && $c['type'] === 'photo') { require __DIR__ . '/contests_photo.php'; return; }
require_once __DIR__ . '/../includes/contest_moderation_ui.php';
$isJuror = $c && $m->isJuror($c, $u);
if ($c && $u) {
    try { $m->mergeIdentity($c, $u); }
    catch (Throwable $e) { app_log('Contest merge: ' . $e->getMessage()); }
}
if ($c && $u && empty($u['member'])) (new ContestClaim())->rememberEmail((int) $c['id'], (string) $u['key'], (string) $u['email']);
$self = '/contests' . ($c ? '?c=' . rawurlencode($c['slug']) : '');
$ok = (string) ($_SESSION['cflash'] ?? ''); unset($_SESSION['cflash']);
$error = isset($_GET['login']) ? 'Sign-in did not work. Please try again.' : $claimError;

if ($c && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    try {
        $a = (string) ($_POST['action'] ?? '');
        if ($a === 'upi' || $a === 'email') {
            contest_prize_save($rm, $rm->winners((int) $c['id']), $claim, $u, MemberSession::current());
            header('Location: ' . $self);
            exit;
        }
        if (!$u) throw new InvalidArgumentException('Please log in first.');
        // The pause protects the Wikimedia API, so it applies to adding and re-checking only, not to reviewing.
        if (in_array($a, ['add', 'recheck'], true)) {
            if (time() - (int) ($_SESSION['cs_last'] ?? 0) < 3) throw new InvalidArgumentException('Please wait a few seconds between requests.');
            $_SESSION['cs_last'] = time();
            // The pause above is per session; this cap follows the account.
            if (!RateLimiter::allow('contest_check', 'acct:' . $u['key'], 200, 3600)) throw new InvalidArgumentException('You have checked many entries in the last hour. Please try again later.');
        }
        $say = function (array $r) use ($c) {
            $unit = ContestModel::unit($c);
            $kind = $r['new'] ? 'new page' : 'expanded';
            if ($r['eligible']) return $r['title'] . ': ' . $r['words'] . ' ' . ($unit === 'quotes' ? 'sourced quotes (' . $kind . ').' : 'words (' . $kind . '), references added: ' . $r['refs'] . '.') . ' The jury will review it.';
            return $r['title'] . ' is saved, but it is not eligible: ' . ($r['words'] < $r['min'] ? $r['words'] . ' of ' . $r['min'] . ' ' . $unit . '.'
                : (!empty($r['short_intro']) ? 'its introduction is too short.' : 'it has no reference added by you.'));
        };
        if (in_array($a, ['contest_block', 'contest_allow', 'contest_mail'], true)) {
            if (!$isJuror) throw new InvalidArgumentException('Only jury members can do this.');
            $_SESSION['cflash'] = contest_moderation_post($c, $a, 'jury:' . $u['username'], false, $u['username']);
            header('Location: ' . $self . '&tab=review');
            exit;
        }
        if ($a === 'review') {
            if (!$isJuror) throw new InvalidArgumentException('Only jury members can review entries.');
            $m->review($c, (int) $_POST['page_id'], (string) $_POST['decision'], (string) ($_POST['comment'] ?? ''), 'jury:' . $u['username'], $u['key']);
            if (contest_review_is_fetch()) contest_review_reply(['ok' => true, 'counts' => $m->counts((int) $c['id'])]);
            $_SESSION['cflash'] = 'Saved.';
            $next = (int) ($_POST['next'] ?? 0);
            header('Location: ' . $self . '&tab=review&f=' . rawurlencode((string) ($_POST['f'] ?? 'pending')) . '&open=' . $next . '#e' . $next);
            exit;
        }
        if ($a === 'join') { $m->join($c, $u['key'], $u['username']); $_SESSION['cflash'] = 'You have joined the contest.'; }
        elseif ($a === 'add') $_SESSION['cflash'] = 'Added. ' . $say($m->submit($c, $u, (string) ($_POST['entry'] ?? '')));
        elseif ($a === 'recheck') $_SESSION['cflash'] = 'Checked again. ' . $say($m->recheck($c, $u, (int) $_POST['page_id']));
        elseif ($a === 'withdraw') { $m->withdraw($c, $u, (int) $_POST['page_id']); $_SESSION['cflash'] = 'Entry removed.'; }
        header('Location: ' . $self);
        exit;
    } catch (InvalidArgumentException $e) {
        if (contest_review_is_fetch()) contest_review_reply(['ok' => false, 'error' => $e->getMessage()], 422);
        $error = $e->getMessage();
    } catch (Throwable $e) {
        app_log('Contest: ' . $e->getMessage());
        if (contest_review_is_fetch()) contest_review_reply(['ok' => false, 'error' => 'Could not save. Please try again.'], 500);
        $error = 'Could not reach Wikimedia. Please try again.';
    }
}
$h = fn($v) => htmlspecialchars((string) $v);
$date = fn($v) => ist_datetime($v);
$login = '/contests/login?next=' . rawurlencode($self);
$wmLogin = WmOAuth::configured();   // no Wikimedia links until it is set up: they would answer 503
$memberLogin = '/member/login?next=' . rawurlencode($self);
$mrow = MemberSession::current();   // a member signed in to the portal gets the member look and menu
$wmChip = ($u && empty($u['portal'])) ? '<a class="chip-btn" href="/contests/logout">Sign out ' . $h($u['username']) . '</a>' : '';
engage_header(['page' => 'contests', 'title' => $c['name'] ?? 'Contests', 'wide' => true, 'member' => $mrow,
    'lead' => $c ? '' : 'Join a Wikimedia contest, add your entries and follow the leaderboard.',
    'description' => $c ? mb_strimwidth(trim(preg_replace('/\s+/', ' ', MiniWikiText::stripToPlainText($c['rules']))), 0, 160, '...') : 'Wikimedia contests by Deoband Community Wikimedia.',
    'back' => $c ? ['All contests', '/contests'] : ($mrow ? ['Dashboard', '/member/dashboard'] : ['Home', '/']),
    'tools' => $wmChip . ($mrow ? engage_member_menu($mrow, ['current' => '/contests']) : '')]);
if ($error) echo '<div class="alert error">' . $h($error) . '</div>';
if ($ok) echo '<div class="alert ok">' . $h($ok) . '</div>';

if (!$c):
require_once __DIR__ . '/../models/PhotoContestModel.php';
$tot = $m->decisionTotals(); $pm = new PhotoContestModel(); $list = $m->all();
foreach ($pm->all() as $x) if ($x['status'] !== 'draft') $list[] = $x;
usort($list, fn($a, $b) => [$b['status'] === 'open', $b['starts_at']] <=> [$a['status'] === 'open', $a['starts_at']]); ?>
<?php if (!$list): ?><div class="empty-note">No contests yet.</div><?php else: ?><div class="cgrid">
<?php foreach ($list as $x): $photo = $x['type'] === 'photo'; $t = $tot[(int) $x['id']] ?? ['accepted' => 0]; ?>
    <a class="ccard<?= $photo ? ' photo' : '' ?>" href="/contests?c=<?= $h($x['slug']) ?>">
        <div><span><?= $photo ? 'Photo contest' : ($x['type'] === 'quote' ? 'Wikiquote contest' : 'Writing contest') ?></span><span class="st <?= $h($x['status']) ?>"><?= $h(ucfirst($x['status'])) ?></span></div>
        <h3 dir="auto"><?= $h($x['name']) ?></h3><p><?= $date($x['starts_at']) ?><br>to <?= $date($x['ends_at']) ?> IST</p>
        <p><b><?= $photo ? count($pm->photos((int) $x['id'])) : (int) $t['accepted'] ?></b> <?= $photo ? 'images received' : ($x['type'] === 'quote' ? 'pages accepted' : 'articles accepted') ?></p></a>
<?php endforeach; ?></div><?php endif; ?>
<?php else:
    $running = $c['status'] === 'open' && time() >= strtotime($c['starts_at'] . ' UTC') && time() <= strtotime($c['ends_at'] . ' UTC');
    $open = $c['status'] === 'open' && time() <= strtotime($c['ends_at'] . ' UTC');   // joining is allowed before the start too
    $left = (int) ceil((strtotime($c['ends_at'] . ' UTC') - time()) / 86400);
    $tabs = ['board' => 'Leaderboard', 'mine' => 'My entries', 'rules' => 'Rules'] + ($isJuror ? ['review' => 'Jury review'] : []);
    $winners = $rm->winners((int) $c['id']);
    if ($winners && !$u) unset($tabs['mine']);   // published: nothing to sign in for
    $tab = isset($tabs[$_GET['tab'] ?? '']) ? $_GET['tab'] : 'board';
    $joined = $u && $m->participant((int) $c['id'], (string) $u['key']);
    $people = $m->participation((int) $c['id']);
    // Empty unless this is a juror, who is the only one to get the review tab and its badge.
    $pending = 0; $ownPending = 0; $all = []; $blocked = fn(array $e): bool => false;
    if ($isJuror) {
        $cnt = $m->counts((int) $c['id']);
        $owner = ContestModel::isOwner();
        $blocked = fn($e) => !$owner && $m->isOwnEntry($e, $u);
        $all = array_values(array_filter($m->entries((int) $c['id']), fn($e) => $e['eligible']));
        $waiting = array_filter($all, fn($e) => $e['decision'] === 'pending');
        $ownPending = count(array_filter($waiting, $blocked));
        $pending = count($waiting) - $ownPending;
    } ?>
<div class="mstrip">
    <div><span class="pill"><?= $winners ? 'Results published' : ($running ? $left . ' day' . ($left === 1 ? '' : 's') . ' left' : 'Not running') ?></span>
        <p><?= $date($c['starts_at']) ?> to <?= $date($c['ends_at']) ?> IST &middot; <?= $h($c['wikis']) ?> &middot; <?= $people['joined'] ?> joined &middot; <?= $people['submitted'] ?> submitted</p></div>
    <?php if ($u && (new ContestModeration())->blockFor($c, (string) $u['key'], (string) $u['username'])): ?><span class="pill">Participation stopped by the organisers</span>
    <?php elseif ($joined): ?><span class="pill">Joined</span>
    <?php elseif ($u && $open): ?><form method="POST" class="inline"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="join"><button class="btn-ok">Join contest</button></form><?php endif; ?>
    <?php if ($winners): // no join or sign-in prompts once results are out ?>
    <?php elseif (!$u && $mrow): ?><a class="btn-pill" href="/member/profile#wikimedia">Verify your Wikimedia username to join</a>
    <?php elseif (!$u): ?><a class="btn-pill" href="<?= $h($memberLogin) ?>"><?= $open ? 'Join as member' : 'Member login' ?></a><?php if ($wmLogin): ?> <a class="btn-pill" href="<?= $h($login) ?>"><?= $open ? 'Join with Wikimedia' : 'Log in with Wikimedia' ?></a><?php endif; endif; ?>
</div>
<?php if ($open && !$winners && empty($u['member']) && !$mrow): ?><p class="hint">If you join with Wikimedia, we keep your account’s email, encrypted, to tell you if you win, or so the organisers and jury can ask about your entries. They do not see the address.</p><?php endif; ?>
<?php if ($winners) { contest_prize_banners($winners, $claim, $u, $mrow, $prize); contest_winner_cards($winners, $prize); }
else { $show = $rm->rewards((int) $c['id']); if ($show): ?><div class="kv">
    <?php foreach ($show as $r): ?><div><span><?= $h($r['label']) ?></span><strong><?= $h($prize($r)) ?></strong></div><?php endforeach; ?>
</div><?php endif; } ?>
<nav class="tabs"><?php foreach ($tabs as $k => $l): ?>
    <a class="tab<?= $k === $tab ? ' on' : '' ?>" href="?c=<?= $h($c['slug']) ?>&amp;tab=<?= $k ?>"><?= $l ?><?php if ($k === 'review'): ?> <span class="count" data-j-badge="<?= $ownPending ?>"<?= $pending ? '' : ' hidden' ?>><?= (int) $pending ?></span><?php endif; ?></a><?php endforeach; ?></nav>
<?php if ($tab === 'rules'): ?><div class="fcard wide" dir="auto"><?= MiniWikiText::render($c['rules']) ?>
    <h3>Scoring</h3>
    <?php contest_score_table($c, $m->tiers((int) $c['id'])); ?>
    <?php if ($c['type'] === 'quote'): ?><p class="hint">Only quotes you add during the contest count, and each needs a source: a line starting ** under the quote, or &lt;ref&gt;…&lt;/ref&gt;. Moving or rewording a quote already on the page does not count.</p>
    <?php else: ?><p class="hint">Only your own edits made during the contest count. Each entry must include at least one reference you added, as &lt;ref&gt;…&lt;/ref&gt; or a short footnote such as {{sfn}}. Removing poor text does not reduce your word count.</p><?php endif; ?></div>
<?php elseif ($tab === 'board'): $board = $m->leaderboard((int) $c['id']); if (!$board): ?><div class="empty-note">No accepted entries yet.</div><?php else: contest_leader_line($board); ?>
    <div class="tbl-wrap"><table class="tbl"><tr><th>Rank</th><th>Participant</th><th class="num">Pages</th><th class="num">Score</th></tr>
    <?php foreach ($board as $i => $r): ?><tr><td><?= $i + 1 ?></td><td><?= $h($r['username']) ?></td><td class="num"><?= (int) $r['pages'] ?></td><td class="num"><?= (int) $r['points'] ?></td></tr><?php endforeach; ?></table></div>
<?php endif; elseif ($tab === 'review'):
    $f = in_array($_GET['f'] ?? '', ['accepted', 'rejected'], true) ? $_GET['f'] : 'pending';
    contest_review_nav('?c=' . rawurlencode($c['slug']) . '&tab=review', $f, ['pending' => $cnt['pending'], 'accepted' => $cnt['accepted'], 'rejected' => $cnt['rejected'],
        'own' => $ownPending]);
    contest_review_cards(array_values(array_filter($all, fn($e) => $e['decision'] === $f)), $f, ['unit' => ContestModel::unit($c), 'locked' => (bool) $winners, 'blocked' => $blocked, 'open' => (int) ($_GET['open'] ?? 0),
        'person' => fn($key, $name) => contest_person_tools($c, $key, $name, false, (bool) $winners)]);
    contest_blocked_list($c, false, (bool) $winners);
else: ?>
    <?php if (!$u): ?><div class="empty-note"><?php if ($mrow): ?>Verify your Wikimedia username in <a href="/member/profile#wikimedia">your profile</a> to add entries.<?php else: ?>DCW members: <a href="<?= $h($memberLogin) ?>">log in with your Member ID</a><?php if ($wmLogin): ?>. Everyone else: <a href="<?= $h($login) ?>">log in with Wikimedia</a><?php endif; ?> to join and add entries.<?php endif; ?></div>
    <?php else: ?>
        <?php if ($open && !$joined): ?><div class="empty-note">Press Join contest above to add entries.</div>
        <?php elseif ($running && $joined): ?><form method="POST" class="fcard wide"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="add">
            <div class="field"><label for="contests-entry">Page title</label>
                <input id="contests-entry" type="text" name="entry" required placeholder="Page title or address"><span class="hint">Wiki: <?= $h($c['wikis']) ?> (set for this contest). We check it straight away against the contest rules.</span></div>
            <button type="submit">Add entry</button></form><?php endif; ?>
        <?php // Ineligible entries are listed too, so the participant can see what is missing.
        $mine = array_values(array_filter($m->entries((int) $c['id']), fn($e) => (string) $e['member_id'] === (string) $u['key'])); if (!$mine): ?><div class="empty-note">No entries yet.</div><?php else: ?>
        <div class="tbl-wrap"><table class="tbl"><tr><th>Page</th><th>Type</th><th class="num"><?= ucfirst(ContestModel::unit($c)) ?></th><th class="num">References</th><th class="num">Score</th><th>Status</th><th></th></tr>
        <?php foreach ($mine as $p): ?><tr><td><a dir="auto" href="https://<?= $h($p['wiki']) ?>/wiki/<?= rawurlencode(str_replace(' ', '_', $p['title'])) ?>"><?= $h($p['title']) ?></a><span class="sub"><?= $h($p['comment']) ?></span></td>
            <td><?= $p['is_new'] ? 'New' : 'Expanded' ?></td><td class="num"><?= number_format((int) $p['words']) ?></td><td class="num"><?= $p['refs'] === null ? '–' : (int) $p['refs'] ?></td>
            <td class="num"><?= $p['eligible'] ? (int) $p['score'] : '–' ?></td>
            <td><?= $p['eligible'] ? $h(ucfirst($p['decision'])) : ($p['refs'] !== null && !(int) $p['refs'] ? 'Needs a source' : ((int) $p['words'] < (int) $c[$p['is_new'] ? 'min_new_words' : 'min_expand_words'] ? 'Below minimum ' . ContestModel::unit($c) : 'Introduction too short')) ?></td>
            <td class="act"><?php if ($running): foreach (['recheck' => 'Re-check', 'withdraw' => 'Remove'] as $a => $l): if ($a === 'withdraw' && $p['decision'] === 'accepted') continue; ?>
                <form method="POST" class="inline"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="<?= $a ?>"><input type="hidden" name="page_id" value="<?= (int) $p['id'] ?>"><button class="btn-ghost sm"><?= $l ?></button></form>
            <?php endforeach; endif; ?></td></tr><?php endforeach; ?></table></div>
    <?php endif; endif; endif; endif; engage_footer(); ?>
