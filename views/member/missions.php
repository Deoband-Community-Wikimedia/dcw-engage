<?php
/** Wiki missions (/member/missions). */
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../includes/member_session.php';
require_once __DIR__ . '/../../models/WikiMissionModel.php';
MemberSession::requireLogin();
$member = MemberSession::current();
$memberId = (string) $member['member_id'];
$model = new WikiMissionModel();
$h = fn($v) => htmlspecialchars((string) $v);
$error = ''; $done = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_forbidden('This page expired. Go back, reload it and try again.', '/member/missions', 'Back to missions');
    try {
        // One look at the wikis a minute per member is plenty.
        if (time() - ($_SESSION['mission_checked'] ?? 0) < 60) throw new InvalidArgumentException('Wait a minute before checking again.');
        $_SESSION['mission_checked'] = time();
        $new = $model->check((int) ($_POST['mission_id'] ?? 0), $memberId);
        $done = $new ? "$new new edit(s) found. Points follow after review." : 'No new matching edits yet.';
    } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
    catch (RuntimeException $e) { $error = 'The wiki could not be reached. Try again later.'; }
}
$lang = (string) ($_GET['lang'] ?? '');
$missions = array_filter($model->missions(true), fn($m) => !isset(WikiMissionModel::LANGS[$lang]) || $m['lang'] === $lang);
$mine = $model->entries($memberId);
$claimed = array_flip(array_map(fn($e) => $e['mission_id'] . '/' . $e['item'], $mine));

engage_header(['title' => 'Wiki missions', 'lead' => 'Small edits that help tell the story of Muslim scholarship and heritage.', 'member' => $member,
    'tools' => engage_member_menu($member, ['current' => '/member/missions']), 'back' => ['My dashboard', '/member/dashboard']]);
if ($error) echo '<div class="alert error">' . $h($error) . '</div>';
if ($done) echo '<div class="alert success">' . $h($done) . '</div>';
if ($model->verifiedName($memberId) === '') echo '<div class="alert">To take part, <a href="/member/profile#wikimedia">verify your Wikimedia username</a>.</div>';
?>
<nav class="jfilter" aria-label="Language">
    <?php foreach (['' => 'All'] + WikiMissionModel::LANGS as $code => $label): ?><a<?= $code === $lang ? ' class="on" aria-current="page"' : '' ?> href="/member/missions?lang=<?= $h($code) ?>"><?= $h($label) ?></a><?php endforeach; ?>
</nav>
<?php if (!$missions): ?><div class="empty-note">No mission is open right now.</div><?php endif; ?>
<?php foreach ($missions as $m): $items = json_decode($m['items'], true);
    $left = array_filter($items, fn($id) => !isset($claimed[$m['id'] . '/' . $id]), ARRAY_FILTER_USE_KEY); ?>
<div class="qcard">
    <h3><?= $h($m['title']) ?></h3>
    <p><?= $h(WikiMissionModel::KINDS[$m['kind']] . ' · ' . WikiMissionModel::LANGS[$m['lang']] . ($m['property'] ? ' · ' . $m['property'] . ', with a reference' : '')) ?>
        · <?= (int) $m['points'] ?> point(s) an edit · until <?= $h(date('j M Y', strtotime($m['ends_on']))) ?></p>
    <p><progress value="<?= (int) $m['done'] ?>" max="<?= count($items) ?>"></progress> <?= (int) $m['done'] ?> of <?= count($items) ?> done by the community</p>
    <details><summary>Items to work on</summary><ul>
        <?php foreach (array_slice($left, 0, 50, true) as $id => $name): ?>
        <li><a target="_blank" rel="noopener noreferrer" href="<?= $m['kind'] === 'commons' ? 'https://commons.wikimedia.org/entity/' : 'https://www.wikidata.org/wiki/' ?><?= $h($id) ?>"><bdi><?= $h($name) ?></bdi></a></li>
        <?php endforeach; ?>
    </ul></details>
    <form method="POST"><?= CSRF::getInputField() ?><input type="hidden" name="mission_id" value="<?= (int) $m['id'] ?>"><button class="btn-ok">Check my edits</button></form>
</div>
<?php endforeach; ?>
<?php if ($mine): ?>
<h2 class="sec-title">Your edits</h2>
<div class="tbl-wrap"><table class="tbl"><tr><th>Mission</th><th>Edit</th><th>Status</th></tr>
<?php foreach (array_reverse($mine) as $e): ?><tr><td><?= $h($e['title']) ?></td><td><a target="_blank" rel="noopener noreferrer" href="<?= $h(WikiMissionModel::diffUrl($e)) ?>"><?= $h($e['item']) ?></a></td><td><?= $h(ucfirst($e['status'])) ?></td></tr><?php endforeach; ?>
</table></div>
<?php endif;
engage_footer();
