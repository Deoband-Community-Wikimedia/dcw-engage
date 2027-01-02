<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../models/WikiMissionModel.php';
requireRole(['organizer', 'owner']);
$model = new WikiMissionModel();
$h = fn($v) => htmlspecialchars((string) $v);
$error = ''; $found = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    try {
        switch ($_POST['action'] ?? '') {
            case 'find':
                $result = $model->find($_POST);
                $_POST['items'] = $result['text'];
                $found = $result['count'] . ' found. Check the list below, remove what does not fit, then create the mission.';
                break;
            case 'create': $model->create($_POST, currentAdminIdentifier()); break;
            case 'close': $model->close((int) ($_POST['id'] ?? 0)); break;
            case 'accept':
            case 'reject': $model->review((int) ($_POST['id'] ?? 0), $_POST['action'] === 'accept', currentAdminIdentifier()); break;
        }
        if ($found === '') { header('Location: /admin/missions'); exit; }
    } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
    catch (RuntimeException $e) { $error = 'The wiki could not be reached. Try again later.'; }
}
$old = fn($k) => $h($_POST[$k] ?? '');
$pick = function (array $options, string $name) use ($h) {
    foreach ($options as $value => $label) echo '<option value="' . $h($value) . '"' . (($_POST[$name] ?? '') === (string) $value ? ' selected' : '') . '>' . $h($label) . '</option>';
};
$form = fn(string $action, int $id) => CSRF::getInputField() . '<input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="id" value="' . $id . '">';
$waiting = $model->entries();

engage_header(['title' => 'Wiki missions', 'heading' => 'Wiki missions', 'lead' => 'Set small edits for members, then review what they did.']);
if ($error) echo '<div class="alert error">' . $h($error) . '</div>';
if ($found) echo '<div class="alert success">' . $h($found) . '</div>';
?>
<h2 class="sec-title">New mission</h2>
<form method="POST" class="qcard"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="create">
    <div class="field"><label for="title">Title</label><input id="title" name="title" required maxlength="200" value="<?= $old('title') ?>"></div>
    <div class="row">
        <div class="field"><label for="kind">Type</label><select id="kind" name="kind"><?php $pick(WikiMissionModel::KINDS, 'kind'); ?></select></div>
        <div class="field"><label for="lang">Language</label><select id="lang" name="lang"><?php $pick(WikiMissionModel::LANGS, 'lang'); ?></select></div>
        <div class="field"><label for="property">Property (statements only)</label><input id="property" name="property" placeholder="P106" value="<?= $old('property') ?>"></div>
    </div>
    <div class="row">
        <div class="field"><label for="points">Points per edit (1 to <?= WikiMissionModel::MAX_POINTS ?>)</label><input id="points" type="number" name="points" min="1" max="<?= WikiMissionModel::MAX_POINTS ?>" required value="<?= $old('points') ?>"></div>
        <div class="field"><label for="ends_on">Ends on</label><input id="ends_on" type="date" name="ends_on" required value="<?= $old('ends_on') ?>"></div>
    </div>
    <div class="row">
        <div class="field"><label for="theme">Find items by theme</label><select id="theme" name="theme"><?php $pick(['' => 'Use a category instead'] + WikiMissionModel::THEMES, 'theme'); ?></select></div>
        <div class="field"><label for="category">Or a category name</label><input id="category" name="category" placeholder="Scholars of hadith" value="<?= $old('category') ?>"></div>
        <div class="field"><label for="wiki">Category on Wikipedia in</label><select id="wiki" name="wiki"><?php $pick(WikiMissionModel::LANGS, 'wiki'); ?></select></div>
    </div>
    <p class="hint">Commons missions look for the category on Commons. Themes only find people whose religion Wikidata records, so categories find more.</p>
    <div class="qactions"><button class="btn-ghost" name="action" value="find" formnovalidate>Find items</button></div>
    <div class="field"><label for="items">Items</label><textarea id="items" name="items" rows="5" required placeholder="Q-ids (paste a Wikidata query result), or File: names for Commons"><?= $old('items') ?></textarea></div>
    <div class="qactions"><button class="btn-ok">Create mission</button></div>
</form>

<h2 class="sec-title">Edits to review (<?= count($waiting) ?>)</h2>
<?php if (!$waiting): ?><div class="empty-note">Nothing is waiting.</div><?php else: ?>
<div class="tbl-wrap"><table class="tbl"><tr><th>Mission</th><th>Member</th><th>Edit</th><th></th></tr>
<?php foreach ($waiting as $e): ?><tr><td><?= $h($e['title']) ?></td><td><?= $h($e['member_id']) ?></td>
    <td><a target="_blank" rel="noopener noreferrer" href="<?= $h(WikiMissionModel::diffUrl($e)) ?>"><?= $h($e['item']) ?></a><br><small><?= $h(date('j M Y', strtotime($e['edited_at']))) ?></small></td>
    <td><?php if (WikiMissionModel::ready($e)): ?><form method="POST"><?= $form('accept', (int) $e['id']) ?><button class="btn-ok">Accept</button></form><?php else: ?><small>Can be accepted after <?= WikiMissionModel::WAIT_DAYS ?> days</small><?php endif; ?>
        <form method="POST"><?= $form('reject', (int) $e['id']) ?><button class="btn-ghost sm">Reject</button></form></td></tr><?php endforeach; ?>
</table></div>
<?php endif; ?>

<h2 class="sec-title">Missions</h2>
<div class="tbl-wrap"><table class="tbl"><tr><th>Title</th><th>Ends</th><th class="num">Done</th><th></th></tr>
<?php foreach ($model->missions() as $m): ?><tr><td><?= $h($m['title']) ?></td><td><?= $h($m['ends_on']) ?></td><td class="num"><?= (int) $m['done'] ?> / <?= count(json_decode($m['items'], true)) ?></td>
    <td><?php if ($m['closed_at']): ?>Closed<?php else: ?><form method="POST"><?= $form('close', (int) $m['id']) ?><button class="btn-ghost sm">Close</button></form><?php endif; ?></td></tr><?php endforeach; ?>
</table></div>
<?php engage_footer();
