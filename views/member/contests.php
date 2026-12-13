<?php
/** /member/contests and /member/contests?c=slug */
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../models/MemberAuthModel.php';
require_once __DIR__ . '/../../includes/member_session.php';
require_once __DIR__ . '/../../models/ContestModel.php';
require_once __DIR__ . '/../../models/MemberProfileModel.php';
MemberSession::requireLogin();

$member = MemberSession::current();
$mid = (string) $member['member_id'];
$m = new ContestModel();
$c = isset($_GET['c']) ? $m->find((string) $_GET['c']) : null;
if ($c && $c['status'] === 'draft') $c = null;
$me = $c ? $m->participant((int) $c['id'], $mid) : null;
$error = '';

if ($c && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) die('Invalid CSRF token.');
    try {
        if (!$me) {
            $name = (new MemberProfileModel())->verifiedUsername($mid);
            if ($name === '' || !MemberAuthModel::isActive($member)) throw new InvalidArgumentException('You need an active membership and a verified Wikimedia username.');
            $m->join($c, $mid, $name);
        } elseif (!$me['fetched_at'] || time() - strtotime($me['fetched_at'] . ' UTC') > 600) {
            if ($c['status'] === 'open') $m->refresh($c, $me);
        } else {
            throw new InvalidArgumentException('Updated recently. Try again in 10 minutes.');
        }
        header('Location: /member/contests?c=' . rawurlencode($c['slug']));
        exit;
    } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
    catch (Throwable $e) { app_log('Contest: ' . $e->getMessage()); $error = 'Could not reach Wikimedia. Please try again.'; }
}
$h = fn($v) => htmlspecialchars((string) $v);
engage_header(['title' => $c['name'] ?? 'Contests', 'heading' => $c['name'] ?? 'Contests', 'member' => $member,
    'tools' => engage_member_menu($member, ['current' => '/member/contests']), 'wide' => true]);
?>
<?php if ($error): ?><div class="alert error"><?= $h($error) ?></div><?php endif; ?>
<?php if (!$c): ?>
<section class="panel"><ul>
    <?php foreach ($m->all() as $x): ?><li><a href="/member/contests?c=<?= $h($x['slug']) ?>"><?= $h($x['name']) ?></a> (<?= $h($x['status']) ?>)</li><?php endforeach; ?>
</ul></section>
<?php else: ?>
<section class="panel">
    <p><?= nl2br($h($c['rules'])) ?></p>
    <p><?= $h($c['starts_at']) ?> to <?= $h($c['ends_at']) ?> UTC. Wikis: <?= $h($c['wikis']) ?></p>
    <?php if ($c['status'] === 'open'): ?>
        <form method="POST"><?= CSRF::getInputField() ?><button class="btn-ghost"><?= $me ? 'Update my edits' : 'Join contest' ?></button></form>
    <?php endif; ?>
</section>
<?php if ($me): ?>
<section class="panel"><h2>My entries</h2><ul>
    <?php foreach ($m->pages((int) $c['id'], $mid) as $p): ?>
        <li><a dir="auto" href="https://<?= $h($p['wiki']) ?>/wiki/<?= rawurlencode(str_replace(' ', '_', $p['title'])) ?>"><?= $h($p['title']) ?></a>:
            <?= $p['is_new'] ? 'new' : 'expanded' ?>, <?= number_format((int) $p['bytes']) ?> bytes, <?= $h($p['decision']) ?><?= $p['comment'] ? '. ' . $h($p['comment']) : '' ?></li>
    <?php endforeach; ?>
</ul></section>
<?php endif; ?>
<section class="panel"><h2>Leaderboard</h2><ol>
    <?php foreach ($m->leaderboard((int) $c['id']) as $r): ?><li><?= $h($r['username']) ?>: <?= (int) $r['points'] ?> points, <?= (int) $r['pages'] ?> pages</li><?php endforeach; ?>
</ol></section>
<?php endif; ?>
<?php engage_footer(); ?>
