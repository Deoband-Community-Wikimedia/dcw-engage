<?php
/** A past project recorded by its totals. Included by project.php, which has checked the role and loaded $p. */
require_once __DIR__ . '/../../models/PastProjects.php';
require_once __DIR__ . '/../../includes/finance_view.php';

// Set by project.php; these notes are for PHPStan.
/** @var int $id */
/** @var FinanceLedger $l */
/** @var array<string, mixed> $p */

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    Auth::requireSensitiveAuth();
    try {
        (new PastProjects())->save($id, $_POST, currentAdminIdentifier());
        header('Location: /finance/projects/view?id=' . $id);
        exit;
    } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
}

$h = fn($v) => htmlspecialchars((string) $v);
$t = $l->totals($id);
$saved = isset($p['past_spent_paise']);
$value = fn(string $k, $paise) => $h($error !== '' ? ($_POST[$k] ?? '') : ($paise === null ? '' : FinanceLedger::money((int) $paise)));

engage_header(['page' => 'project-ledger', 'title' => $p['name'], 'lead' => 'Past project, totals only: ' . finance_day($p['starts_on']) . ' to ' . finance_day($p['ends_on']),
    'wide' => true, 'back' => ['All projects', '/finance/projects']]);
if ($error) echo '<div class="alert error">' . $h($error) . '</div>';
if ($saved): ?>
<div class="kv">
    <div><span>Total approved</span><strong><?= finance_rupees($t['approved']) ?></strong></div>
    <div><span>Total spent</span><strong><?= finance_rupees($t['spent']) ?></strong></div>
    <div><span>Returned to IIIT-H</span><strong><?= finance_rupees((int) $p['returned_paise']) ?></strong></div>
    <div><span>Approved, not spent or returned</span><strong><?= finance_rupees($t['approved'] - $t['spent'] - (int) $p['returned_paise']) ?></strong></div>
</div>
<?php endif; ?>
<form method="POST" class="qcard" action="/finance/projects/view?id=<?= $id ?>&amp;tab=totals"><?= CSRF::getInputField() ?>
    <h3><?= $saved ? 'Correct the totals' : 'Record the totals' ?></h3>
    <div class="row">
        <div class="field"><label for="approved">Total approved (₹)</label><input type="text" inputmode="decimal" id="approved" name="approved" required value="<?= $value('approved', $saved || $t['approved'] ? $t['approved'] : null) ?>"></div>
        <div class="field"><label for="spent">Total spent (₹)</label><input type="text" inputmode="decimal" id="spent" name="spent" required value="<?= $value('spent', $p['past_spent_paise'] ?? null) ?>"></div>
        <div class="field"><label for="returned">Returned to IIIT-H (₹)</label><input type="text" inputmode="decimal" id="returned" name="returned" required value="<?= $value('returned', $p['returned_paise'] ?? null) ?>"></div>
    </div>
    <div class="qactions"><button class="btn-ok">Save</button></div>
</form>
<?php engage_footer(); ?>
