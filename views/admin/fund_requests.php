<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../includes/finance_view.php';
require_once __DIR__ . '/../../models/FinanceLedger.php';
requireRole(['finance', 'organizer', 'owner']);

// Organisers ask for money here and see only their own requests, never the ledger or bank balance.
$l = new FinanceLedger();
$by = currentAdminIdentifier();
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    try {
        if (CSRF::consumeSubmitToken($_POST['submit_token'] ?? '')) $l->requestFunds($_POST, $by);
        $_SESSION['fundflash'] = 'Request sent. You will get an email when finance decides.';
        header('Location: /admin/fund-requests');
        exit;
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    }
}

$h = fn($v) => htmlspecialchars((string) $v);
$old = fn($k) => $h($error !== '' ? ($_POST[$k] ?? '') : '');
$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
$projects = array_column(array_filter($l->projects(), fn($p) => $p['ends_on'] >= $today), 'name', 'id');
$mine = $l->fundRequests(null, $by);
// The budget lines depend on the project, so choosing another one reloads the page.
$project = (int) ($_POST['project_id'] ?? $_GET['project'] ?? 0);
if (isset($projects[$project])) {
    $lines = $l->requestableCategories($project);
} else {
    // Open on a project that still has something to ask for.
    $lines = [];
    $project = (int) array_key_first($projects);
    foreach (array_keys($projects) as $pid) {
        if ($lines = $l->requestableCategories((int) $pid)) { $project = (int) $pid; break; }
    }
}

engage_header(['title' => 'Fund requests', 'heading' => 'Fund requests', 'lead' => 'Ask for money to be set aside for an activity you are planning.']);
if ($error) echo '<div class="alert error">' . $h($error) . '</div>';
if (!empty($_SESSION['fundflash'])) { echo '<div class="alert success">' . $h($_SESSION['fundflash']) . '</div>'; unset($_SESSION['fundflash']); }
?>
<?php if (!$projects): ?><div class="empty-note">No project is running or coming up, so money cannot be requested.</div><?php else: ?>
<?php if (count($projects) > 1): ?>
<p class="fund-projects">Project: <?php foreach ($projects as $pid => $label): ?>
    <a href="/admin/fund-requests?project=<?= (int) $pid ?>"<?= $pid === $project ? ' aria-current="true"' : '' ?>><?= $h($label) ?></a>
<?php endforeach; ?></p>
<?php endif; ?>
<?php if (!$lines): ?><div class="empty-note">No category is open to requests in <?= $h($projects[$project]) ?>.</div><?php else: ?>
<form method="POST" class="qcard"><?= CSRF::getInputField() ?><?= CSRF::getSubmitField() ?><input type="hidden" name="project_id" value="<?= $project ?>">
    <div class="field"><label for="name">Activity</label><input type="text" id="name" name="name" required maxlength="200" value="<?= $old('name') ?>"></div>
    <fieldset class="fund-lines">
        <legend>Amount needed (₹)</legend>
        <p class="hint">Fill in every budget line this activity needs and leave the others blank.</p>
        <div class="fund-grid">
            <?php foreach ($lines as $cid => $label): ?>
            <div class="field"><label for="amount<?= (int) $cid ?>"><?= $h($label) ?></label><input type="text" id="amount<?= (int) $cid ?>" name="amounts[<?= (int) $cid ?>]" inputmode="decimal" value="<?= $h($error !== '' ? ($_POST['amounts'][$cid] ?? '') : '') ?>"></div>
            <?php endforeach; ?>
        </div>
    </fieldset>
    <div class="row">
        <div class="field"><label for="planned_on">Activity from</label><input id="planned_on" type="date" name="planned_on" required min="<?= $h($today) ?>" value="<?= $old('planned_on') ?>"></div>
        <div class="field"><label for="planned_to">Activity to</label><input id="planned_to" type="date" name="planned_to" required min="<?= $h($today) ?>" value="<?= $old('planned_to') ?>"></div>
    </div>
    <div class="field"><label for="details">Reason for the request</label><textarea id="details" name="details" required maxlength="1000" rows="3" placeholder="What the money is for"><?= $old('details') ?></textarea></div>
    <div class="qactions"><button class="btn-ok">Send request</button></div>
</form>
<?php endif; ?><?php endif; ?>

<h2 class="sec-title">Your requests</h2>
<?php if (!$mine): ?><div class="empty-note">You have not asked for anything yet.</div><?php else: ?>
<div class="tbl-wrap"><table class="tbl"><tr><th>Activity</th><th>Dates</th><th class="num">Asked</th><th>Status</th></tr>
<?php foreach ($mine as $r): ?>
<tr><td><bdi><?= $h($r['name']) ?></bdi><br><small><?= $h($r['category'] . ', ' . $r['project']) ?></small></td><td><?= $h(finance_span($r['planned_on'], $r['planned_to'])) ?><?= $r['approved_from'] ? '<br><small>Approved: ' . $h(finance_span($r['approved_from'], $r['approved_to'])) . '</small>' : '' ?></td>
    <td class="num"><?= finance_rupees((int) $r['amount_paise']) ?></td>
    <td><strong><?= $h($r['status']) ?></strong><?= $r['reserved_paise'] !== null ? '<br><small>' . finance_rupees((int) $r['reserved_paise']) . '</small>' : '' ?><?= $r['decision_note'] !== '' ? '<br><small>' . $h($r['decision_note']) . '</small>' : '' ?></td></tr>
<?php endforeach; ?></table></div>
<?php endif;
engage_footer(); ?>
