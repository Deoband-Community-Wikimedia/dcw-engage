<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../models/FinanceLedger.php';
requireRole(['finance', 'owner']);

$l = new FinanceLedger(); $error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    try {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'create' && CSRF::consumeSubmitToken($_POST['submit_token'] ?? '')) {
            header('Location: /finance/projects/view?id=' . $l->createProject($_POST, currentAdminIdentifier()));
            exit;
        }
        if ($action === 'add_category') $l->addCategory($_POST['name'] ?? '', currentAdminIdentifier());
        if ($action === 'requestable_category') $l->setCategoryRequestable((int) ($_POST['category_id'] ?? 0), !empty($_POST['requestable']), currentAdminIdentifier());
        if ($action === 'toggle_category') $l->setCategoryActive((int) ($_POST['category_id'] ?? 0), !empty($_POST['active']), currentAdminIdentifier());
        header('Location: /finance/projects' . (str_ends_with($action, '_category') ? '?categories=1' : ''));
        exit;
    } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
}
$h = fn($v) => htmlspecialchars((string) $v);
$old = fn($k) => $h($error !== '' ? ($_POST[$k] ?? '') : '');
engage_header(['page' => 'project-ledger', 'title' => 'Project ledger', 'lead' => 'Budgets, money received and expenses, ready for audit.', 'wide' => true, 'back' => ['Finance queue', '/finance']]);
if ($error) echo '<div class="alert error">' . $h($error) . '</div>';

$projects = $l->projects();
if (!$projects) echo '<div class="empty-note">No projects yet. Use “New project” to add one.</div>';
else { ?>
<div class="tbl-wrap"><table class="tbl"><tr><th>Project</th><th>Dates</th><th class="num">Approved</th><th class="num">Received after TDS</th><th class="num">Spent</th><th class="num">Available</th></tr>
<?php foreach ($projects as $p): $t = $l->totals((int) $p['id']); ?>
    <tr><td><a href="/finance/projects/view?id=<?= (int) $p['id'] ?>"><?= $h($p['name']) ?></a></td><td><?= $h($p['starts_on'] . ' to ' . $p['ends_on']) ?></td>
        <?php foreach (['approved', 'net', 'spent', 'free'] as $k): ?><td class="num">₹<?= number_format($t[$k] / 100, 2) ?></td><?php endforeach; ?></tr>
<?php endforeach; ?></table></div>
<?php } ?>

<details class="fold"<?= $error !== '' && ($_POST['action'] ?? '') === 'create' ? ' open' : '' ?>><summary class="btn-ok">New project</summary>
<form method="POST" class="qcard"><?= CSRF::getInputField() ?><?= CSRF::getSubmitField() ?><input type="hidden" name="action" value="create">
    <div class="field"><label for="name">Project name</label><input type="text" id="name" name="name" required maxlength="200" value="<?= $old('name') ?>"></div>
    <div class="row">
        <div class="field"><label for="wmf">WMF project ID</label><input type="text" id="wmf" name="wmf_ref" maxlength="100" value="<?= $old('wmf_ref') ?>"></div>
        <div class="field"><label for="drive_url">Google Drive folder link</label><input type="url" id="drive_url" name="drive_url" required value="<?= $old('drive_url') ?>"></div>
        <div class="field"><label for="iiith">IIIT-H reference</label><input type="text" id="iiith" name="iiith_ref" maxlength="100" value="<?= $old('iiith_ref') ?>"></div>
    </div>
    <div class="row">
        <div class="field"><label for="start">Start date</label><input id="start" type="date" name="starts_on" required value="<?= $old('starts_on') ?>"></div>
        <div class="field"><label for="end">End date</label><input id="end" type="date" name="ends_on" required value="<?= $old('ends_on') ?>"></div>
    </div>
    <div class="field"><label for="approved_total">Total approved by WMF (₹)</label><input type="text" id="approved_total" name="approved_total" inputmode="decimal" value="<?= $old('approved_total') ?>"></div>
    <p class="hint">Already received any money? Enter what reached the account, after TDS. You can add later releases under “Money in”.</p>
    <div class="row">
        <div class="field"><label for="received_project">Project: received after TDS (₹)</label><input type="text" id="received_project" name="received_project" inputmode="decimal" value="<?= $old('received_project') ?>"></div>
        <div class="field"><label for="received_staff">Staff: received after TDS (₹)</label><input type="text" id="received_staff" name="received_staff" inputmode="decimal" value="<?= $old('received_staff') ?>"></div>
        <div class="field"><label for="received_on">Date received</label><input id="received_on" type="date" name="received_on" value="<?= $old('received_on') ?>"></div>
    </div>
    <div class="qactions"><button class="btn-ok">Create project</button></div>
</form>
</details>

<details class="fold"<?= isset($_GET['categories']) || str_ends_with((string) ($_POST['action'] ?? ''), '_category') ? ' open' : '' ?>><summary class="btn-ghost">Manage categories</summary>
<div class="tbl-wrap"><table class="tbl"><tr><th>Category</th><th>Offered for new entries</th><th></th></tr>
<?php foreach ($l->categories() as $c): ?>
    <tr><td><?= $h($c['name']) ?></td><td><?= $c['active'] ? 'Yes' : 'Hidden' ?></td>
        <td class="act"><form method="POST"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="requestable_category"><input type="hidden" name="category_id" value="<?= (int) $c['id'] ?>"><input type="hidden" name="requestable" value="<?= $c['requestable'] ? '' : '1' ?>"><button class="btn-ghost sm"><?= $c['requestable'] ? 'Stop requests' : 'Allow requests' ?></button></form></td>
        <td class="act"><form method="POST"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="toggle_category"><input type="hidden" name="category_id" value="<?= (int) $c['id'] ?>"><input type="hidden" name="active" value="<?= $c['active'] ? '' : '1' ?>"><button class="btn-ghost sm"><?= $c['active'] ? 'Hide' : 'Show' ?></button></form></td></tr>
<?php endforeach; ?></table></div>
<form method="POST" class="qcard"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="add_category">
    <div class="field"><label for="cat">New category</label><input type="text" id="cat" name="name" required maxlength="100"></div>
    <div class="qactions"><button class="btn-ghost">Add category</button></div>
</form>
</details>
<?php engage_footer(); ?>
