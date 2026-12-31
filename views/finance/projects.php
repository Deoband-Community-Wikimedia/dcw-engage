<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../models/FinanceLedger.php';
require_once __DIR__ . '/../../includes/finance_view.php';
requireRole(['finance', 'owner', 'organizer']);
// Organisers open a project's metrics from here; money figures and new projects are for finance and owners.
$money = Auth::hasAnyRole(['finance', 'owner']);

$l = new FinanceLedger(); $error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$money) engage_error('Only finance and owners can add a project.', 403);
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    try {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'create' && CSRF::consumeSubmitToken($_POST['submit_token'] ?? '')) {
            header('Location: /finance/projects/view?id=' . $l->createProject($_POST, currentAdminIdentifier()));
            exit;
        }
        header('Location: /finance/projects');
        exit;
    } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
}
$h = fn($v) => htmlspecialchars((string) $v);
$old = fn($k) => $h($error !== '' ? ($_POST[$k] ?? '') : '');
engage_header(['page' => 'project-ledger', 'title' => 'Project reports', 'lead' => $money ? 'Budgets, money received and expenses, ready for audit.' : 'Targets and results for each project.',
    'wide' => true, 'back' => $money ? ['Finance queue', '/finance'] : ['Workspace', '/admin/dashboard']]);
if ($error) echo '<div class="alert error">' . $h($error) . '</div>';

echo '<p><a class="btn-ghost" href="/finance/projects/applications">Project applications</a></p>';

$projects = $l->projects();
$closures = new ProjectClosureModel();
$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
if (!$projects) echo '<div class="empty-note">No projects yet.' . ($money ? ' Use “New project” to add one.' : '') . '</div>';
else { ?>
<div class="lg-projects">
<?php foreach ($projects as $p): $t = $money ? $l->totals((int) $p['id']) : null;
    $state = finance_is_active($p, $today) ? 'Running' : ($today < $p['starts_on'] ? 'Upcoming' : 'Ended');
    $state = $closures->state((int) $p['id']) ?: $state; ?>
    <a class="lg-project" href="/finance/projects/view?id=<?= (int) $p['id'] ?><?= $money ? '' : '&amp;view=metrics' ?>">
        <span class="lg-state <?= strtolower($state) ?>"><?= $state ?></span>
        <strong class="lg-name"><?= $h($p['name']) ?></strong>
        <span class="lg-dates"><?= $h(finance_day($p['starts_on']) . ' to ' . finance_day($p['ends_on'])) ?></span>
        <?php if ($money): ?>
        <span class="lg-free"><b><?= finance_rupees($t['free']) ?></b> available</span>
        <span class="lg-figs">
            <?php foreach (['approved' => 'Approved', 'net' => 'Received', 'spent' => 'Spent'] as $k => $label): ?>
            <span><small><?= $label ?></small><?= finance_rupees($t[$k]) ?></span>
            <?php endforeach; ?>
        </span>
        <?php endif; ?>
    </a>
<?php endforeach; ?>
</div>
<?php } ?>

<?php if ($money): ?>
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
<?php endif; ?>

<?php engage_footer(); ?>
