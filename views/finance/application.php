<?php
/** One project application: edited as a draft, then read-only, then WMF's decision is recorded on it. */
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../includes/finance_view.php';
require_once __DIR__ . '/../../models/ProjectApplicationModel.php';
requireRole(['finance', 'owner', 'organizer']);

$m = new ProjectApplicationModel();
$id = (int) ($_GET['id'] ?? 0);
$a = $id ? $m->get($id) : null;
if ($id && !$a) engage_error('That application does not exist.', 404);
$writes = Auth::hasAnyRole(['finance', 'organizer', 'owner']);
$decides = Auth::hasAnyRole(['finance', 'owner']);
$self = '/finance/projects/applications/view?id=';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    $action = (string) ($_POST['action'] ?? '');
    $allowed = in_array($action, ['approve', 'decline', 'approval_date'], true) ? $decides : $writes;
    if (!$allowed) engage_error('You cannot do that with this application.', 403);
    $by = currentAdminIdentifier();
    try {
        switch ($action) {
            case 'from_project': $id = $m->createForProject((int) ($_POST['project'] ?? 0), $by); break;
            case 'save':
            case 'submit':
                $id = $m->save($id, $_POST, $by);
                // The draft is saved even when it is not yet complete enough to submit.
                $a = $m->get($id);
                if ($action === 'submit') $m->submit($id, $by);
                break;
            case 'reopen': $m->reopen($id, $by); break;
            case 'decline': $m->decline($id, $by); break;
            case 'approval_date': $m->setApprovalDate($id, $_POST['approved_on'] ?? '', $by); break;
            case 'approve': $m->approve($id, $_POST, $by); break;
        }
        header('Location: ' . $self . $id);
        exit;
    } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
}

$h = fn($v) => htmlspecialchars((string) $v);
$status = $a['status'] ?? 'Draft';
$editing = $status === 'Draft' && $writes;
$items = $id ? $m->items($id) : [];
$targets = $id ? $m->targets($id) : [];
$rate = (float) ($a['inr_per_usd'] ?? 0);
$usd = fn(int $paise) => $rate > 0 ? '$' . number_format($paise / 100 / $rate, 2) : '—';
$asked = array_sum(array_map([ProjectApplicationModel::class, 'total'], $items)) + (int) ($a['ca_fee_paise'] ?? 0);
$form = fn(string $action = '') => CSRF::getInputField() . ($action === '' ? '' : '<input type="hidden" name="action" value="' . $action . '">');
$labels = ProjectMetricsModel::PEOPLE + ProjectMetricsModel::WIKIS;
// After an error the form shows what was typed, not what is stored.
$val = fn(string $posted, $stored) => $h($error !== '' && isset($_POST['name']) ? $posted : $stored);

engage_header(['page' => 'project-ledger', 'title' => $a['name'] ?? 'New application', 'lead' => 'Project application: ' . $status, 'wide' => true,
    'back' => ['Applications', '/finance/projects/applications']]);
if ($error) echo '<div class="alert error">' . $h($error) . '</div>';
$linked = !empty($a['project_id']);
if ($linked && $status !== 'Approved') echo '<div class="alert">This application is for a project that already has a report. Check it, add the details, then record the approval. The ledger stays as it is.</div>';
?>
<link rel="stylesheet" href="<?= $h(engage_asset('/assets/css/ledger.css')) ?>">
<?php if ($a && $a['project_id']): ?><p><a class="btn-ok" href="/finance/projects/view?id=<?= (int) $a['project_id'] ?><?= Auth::hasAnyRole(['finance', 'owner']) ? '' : '&amp;view=metrics' ?>">Open the project report</a></p><?php endif; ?>

<?php if ($editing):
    $categories = $m->categories((int) ($a['project_id'] ?? 0));
    $posted = $error !== '' && isset($_POST['name']);
    $rows = $posted ? array_values((array) ($_POST['items'] ?? [])) : array_map(fn($i) => ['category_id' => $i['category_id'], 'details' => $i['details'],
        'units' => (float) $i['units'], 'unit_price' => FinanceLedger::money((int) $i['unit_paise'])], $items);
    $open = $posted ? array_values((array) ($_POST['open'] ?? [])) : array_values(array_filter($targets, fn($t) => $t['metric'] === ''));
    $numbers = $posted ? (array) ($_POST['targets'] ?? []) : array_column(array_filter($targets, fn($t) => $t['metric'] !== ''), 'target', 'metric');
    // One group for each expense type, with a blank line where nothing is entered yet.
    $groups = array_fill_keys(array_keys($categories), []);
    // Everything else is an extra line, whose name can be edited.
    $extra = [];
    $names = array_column($items, 'category', 'category_id');
    foreach ($rows as $r) {
        $cid = (int) ($r['category_id'] ?? 0);
        if (isset($groups[$cid])) $groups[$cid][] = $r;
        else $extra[] = $r + ['name' => $names[$cid] ?? ''];
    }
    $number = fn($v) => (float) str_replace([',', ' ', '₹'], '', (string) $v);
    $typedRate = $number($posted ? ($_POST['inr_per_usd'] ?? '') : $rate);
    $dollars = fn(float $rupees) => $typedRate > 0 && $rupees > 0 ? '$' . number_format($rupees / $typedRate, 2) : '—';
    $rupees = fn(float $v) => $v > 0 ? '₹' . number_format($v, 2) : '—';
    $costs = array_sum(array_map(fn($r) => $number($r['units'] ?? '') * $number($r['unit_price'] ?? ''), $rows));
    $caFee = $number($posted ? ($_POST['ca_fee'] ?? '') : (int) ($a['ca_fee_paise'] ?? 0) / 100);
    for ($n = 0; $n < 3; $n++) $open[] = [];
?>
<form method="POST" class="qcard" action="<?= $h($self . $id) ?>"><?= $form() ?>
    <div class="field"><label for="name">Project name</label><input type="text" id="name" name="name" required maxlength="200" value="<?= $val($_POST['name'] ?? '', $a['name'] ?? '') ?>"></div>
    <div class="row">
        <div class="field"><label for="starts_on">Start date</label><input type="date" id="starts_on" name="starts_on" required value="<?= $val($_POST['starts_on'] ?? '', $a['starts_on'] ?? '') ?>"></div>
        <div class="field"><label for="ends_on">End date</label><input type="date" id="ends_on" name="ends_on" required value="<?= $val($_POST['ends_on'] ?? '', $a['ends_on'] ?? '') ?>"></div>
        <div class="field"><label for="inr_per_usd">Exchange rate (₹ for $1)</label><input type="text" inputmode="decimal" id="inr_per_usd" name="inr_per_usd" value="<?= $val($_POST['inr_per_usd'] ?? '', $rate ?: '') ?>"></div>
    </div>
    <h3>Budget</h3>
    <p class="hint">Fill in the types you need and leave the rest empty. For a second item of the same type, press “Add item”. For anything not listed, name your own line at the bottom.</p>
    <div class="bud" id="budget">
        <div class="bud-line bud-head" aria-hidden="true"><span>Expense type</span><span>Details</span><span>Units</span><span>Unit cost (₹)</span><span>Unit cost ($)</span><span>Total (₹)</span><span>Total ($)</span></div>
        <?php $n = 0; foreach ($categories as $cid => $cname): ?>
        <div class="bud-group">
            <?php foreach ($groups[$cid] ?: [[]] as $k => $r): $units = $number($r['units'] ?? ''); $price = $number($r['unit_price'] ?? ''); ?>
            <div class="bud-line bud-item<?= $price > 0 ? '' : ' is-empty' ?>">
                <span class="bud-type"><?= $k ? '' : $h($cname) ?></span>
                <input type="hidden" name="items[<?= $n ?>][category_id]" value="<?= (int) $cid ?>">
                <label class="bud-details"><span>Details</span><input type="text" name="items[<?= $n ?>][details]" maxlength="500" value="<?= $h($r['details'] ?? '') ?>" aria-label="<?= $h($cname) ?>: details"></label>
                <label><span>Units</span><input type="text" inputmode="decimal" name="items[<?= $n ?>][units]" data-units value="<?= $h($r['units'] ?? '') ?>" aria-label="<?= $h($cname) ?>: units"></label>
                <label><span>Unit cost (₹)</span><input type="text" inputmode="decimal" name="items[<?= $n ?>][unit_price]" data-price value="<?= $h($r['unit_price'] ?? '') ?>" aria-label="<?= $h($cname) ?>: unit cost in rupees"></label>
                <span class="bud-out"><span>Unit cost ($)</span><output data-unit-usd><?= $dollars($price) ?></output></span>
                <span class="bud-out"><span>Total (₹)</span><output data-total><?= $rupees($units * $price) ?></output></span>
                <span class="bud-out"><span>Total ($)</span><output data-total-usd><?= $dollars($units * $price) ?></output></span>
            </div>
            <?php $n++; endforeach; ?>
            <button type="button" class="bud-add" hidden>Add item<span class="sr-only"> under <?= $h($cname) ?></span></button>
        </div>
        <?php endforeach; ?>
        <div class="bud-group">
            <?php foreach (array_merge($extra, [[]]) as $r): $units = $number($r['units'] ?? ''); $price = $number($r['unit_price'] ?? ''); ?>
            <div class="bud-line bud-item<?= $price > 0 ? '' : ' is-empty' ?>">
                <label class="bud-name"><span>Extra budget line</span><input type="text" name="items[<?= $n ?>][name]" maxlength="100" placeholder="Extra line name" value="<?= $h($r['name'] ?? '') ?>" aria-label="Extra budget line name"></label>
                <label class="bud-details"><span>Details</span><input type="text" name="items[<?= $n ?>][details]" maxlength="500" value="<?= $h($r['details'] ?? '') ?>" aria-label="Extra line: details"></label>
                <label><span>Units</span><input type="text" inputmode="decimal" name="items[<?= $n ?>][units]" data-units value="<?= $h($r['units'] ?? '') ?>" aria-label="Extra line: units"></label>
                <label><span>Unit cost (₹)</span><input type="text" inputmode="decimal" name="items[<?= $n ?>][unit_price]" data-price value="<?= $h($r['unit_price'] ?? '') ?>" aria-label="Extra line: unit cost in rupees"></label>
                <span class="bud-out"><span>Unit cost ($)</span><output data-unit-usd><?= $dollars($price) ?></output></span>
                <span class="bud-out"><span>Total (₹)</span><output data-total><?= $rupees($units * $price) ?></output></span>
                <span class="bud-out"><span>Total ($)</span><output data-total-usd><?= $dollars($units * $price) ?></output></span>
            </div>
            <?php $n++; endforeach; ?>
            <button type="button" class="bud-add" hidden>Add extra budget line</button>
        </div>
    </div>
    <div class="field bud-ca"><label for="ca_fee">CA fee (₹)</label><input type="text" inputmode="decimal" id="ca_fee" name="ca_fee" value="<?= $val($_POST['ca_fee'] ?? '', empty($a['ca_fee_paise']) ? '' : FinanceLedger::money((int) $a['ca_fee_paise'])) ?>"></div>
    <table class="bud-sum">
        <tr><th scope="row">Project costs</th><td id="sum-costs"><?= $rupees($costs) ?></td><td id="sum-costs-usd"><?= $dollars($costs) ?></td></tr>
        <tr><th scope="row">CA fee</th><td id="sum-ca"><?= $rupees($caFee) ?></td><td id="sum-ca-usd"><?= $dollars($caFee) ?></td></tr>
        <tr class="bud-total"><th scope="row">Project total</th><td id="sum-all"><?= $rupees($costs + $caFee) ?></td><td id="sum-all-usd"><?= $dollars($costs + $caFee) ?></td></tr>
    </table>
    <script src="<?= $h(engage_asset('/assets/js/application.js')) ?>" defer></script>
    <h3>Targets</h3>
    <div class="pm-targets">
        <?php foreach ($labels as $key => $label): ?><label><?= $h($label) ?><input type="text" inputmode="numeric" name="targets[<?= $key ?>]" value="<?= $h($numbers[$key] ?? '') ?>"></label><?php endforeach; ?>
    </div>
    <h3>Other targets</h3>
    <p class="hint">A number or a written answer.</p>
    <?php foreach ($open as $n => $r): ?>
    <div class="row">
        <div class="field"><label>Field<input type="text" name="open[<?= $n ?>][label]" maxlength="150" placeholder="<?= $n ? '' : 'For example, Partnerships' ?>" value="<?= $h($r['label'] ?? '') ?>"></label></div>
        <div class="field"><label>Target<textarea name="open[<?= $n ?>][target]" rows="2" maxlength="1000"><?= $h($r['target'] ?? '') ?></textarea></label></div>
    </div>
    <?php endforeach; ?>
    <div class="qactions"><button class="btn-ok" name="action" value="save">Save draft</button> <button class="btn-ghost" name="action" value="submit">Save and mark as submitted to WMF</button></div>
</form>

<?php else:
    $deciding = $status === 'Submitted' && $decides;
?>
<div class="lg-card">
    <dl class="lg-facts">
        <div><dt>Dates</dt><dd><?= $h(finance_day($a['starts_on']) . ' to ' . finance_day($a['ends_on'])) ?></dd></div>
        <div><dt>Exchange rate</dt><dd><?= $rate ? '₹' . $h($rate) . ' for $1' : 'Not set' ?></dd></div>
        <?php if ($status === 'Approved'): ?><div><dt>Approved on</dt><dd><?= $a['approved_on'] ? $h(finance_day($a['approved_on'])) : 'Not recorded' ?></dd></div><?php endif; ?>
        <div><dt>Asked</dt><dd><?= finance_rupees($asked) ?> (<?= $usd($asked) ?>)</dd></div>
    </dl>
</div>
<?php if ($deciding): ?><form method="POST" class="qcard"><?= $form('approve') ?><h3>Record the approval</h3><p class="hint">Leave an approved amount empty when it is the same as asked.</p><?php endif; ?>
<h2 class="sec-title">Budget</h2>
<div class="tbl-wrap"><table class="tbl"><tr><th>Expense type</th><th>Details</th><th class="num">Units</th><th class="num">Unit price</th><th class="num">Asked</th><th class="num">USD</th><th class="num">Approved (₹)</th></tr>
<?php foreach ($items as $i): $total = ProjectApplicationModel::total($i); ?>
<tr><td><?= $h($i['category']) ?></td><td><?= $h($i['details']) ?></td><td class="num"><?= $h((float) $i['units']) ?></td><td class="num"><?= finance_rupees((int) $i['unit_paise']) ?></td>
    <td class="num"><?= finance_rupees($total) ?></td><td class="num"><?= $usd($total) ?></td>
    <td class="num"><?php if ($deciding): ?><input type="text" inputmode="decimal" name="approved[<?= (int) $i['id'] ?>]" value="<?= $h($_POST['approved'][$i['id']] ?? '') ?>" aria-label="Approved amount for <?= $h($i['details'] ?: $i['category']) ?>"><?php
        else: echo $i['approved_paise'] === null ? '—' : finance_rupees((int) $i['approved_paise']); endif; ?></td></tr>
<?php endforeach; $ca = (int) $a['ca_fee_paise']; ?>
<tr><td>CA fee</td><td></td><td></td><td></td><td class="num"><?= finance_rupees($ca) ?></td><td class="num"><?= $usd($ca) ?></td>
    <td class="num"><?php if ($deciding): ?><input type="text" inputmode="decimal" name="ca_fee_approved" value="<?= $h($_POST['ca_fee_approved'] ?? '') ?>" aria-label="Approved CA fee"><?php
        else: echo $a['ca_fee_approved_paise'] === null ? '—' : finance_rupees((int) $a['ca_fee_approved_paise']); endif; ?></td></tr>
</table></div>
<?php if ($targets): ?>
<h2 class="sec-title">Targets</h2>
<div class="lg-card"><dl class="lg-facts">
    <?php foreach ($targets as $t): ?><div<?= $t['metric'] === '' ? ' class="wide"' : '' ?>><dt><?= $h($t['metric'] === '' ? $t['label'] : $labels[$t['metric']]) ?></dt><dd><?= $h($t['target']) ?></dd></div><?php endforeach; ?>
</dl></div>
<?php endif; ?>
<?php if ($deciding): ?>
    <div class="field"><label for="approved_on">Approved on</label><input type="date" id="approved_on" name="approved_on" required value="<?= $h($_POST['approved_on'] ?? '') ?>"></div>
    <?php if (!$linked): ?>
    <div class="row">
        <div class="field"><label for="wmf_ref">WMF project ID</label><input type="text" id="wmf_ref" name="wmf_ref" maxlength="100" value="<?= $h($_POST['wmf_ref'] ?? '') ?>"></div>
        <div class="field"><label for="iiith_ref">IIIT-H reference</label><input type="text" id="iiith_ref" name="iiith_ref" maxlength="100" value="<?= $h($_POST['iiith_ref'] ?? '') ?>"></div>
        <div class="field"><label for="drive_url">Google Drive folder link</label><input type="url" id="drive_url" name="drive_url" required value="<?= $h($_POST['drive_url'] ?? '') ?>"></div>
    </div>
    <?php endif; ?>
    <div class="qactions"><button class="btn-ok"><?= $linked ? 'Record approval' : 'Record approval and create the project' ?></button></div>
</form>
<?php if (!$linked): ?><form method="POST"><?= $form('decline') ?><button class="btn-ghost">Mark as not funded</button></form><?php endif; ?>
<?php endif; ?>
<?php if ($status === 'Approved' && $decides): ?>
<details class="fold"<?= !$a['approved_on'] || $error !== '' ? ' open' : '' ?>><summary class="btn-ghost"><?= $a['approved_on'] ? 'Change the approval date' : 'Add the approval date' ?></summary>
<form method="POST" class="qcard"><?= $form('approval_date') ?>
    <div class="field"><label for="approved_on">Approved on</label><input type="date" id="approved_on" name="approved_on" required value="<?= $h($a['approved_on'] ?? '') ?>"></div>
    <button class="btn-ok">Save date</button></form></details>
<?php endif; ?>
<?php if ($status === 'Submitted' && $writes): ?>
<form method="POST"><?= $form('reopen') ?><button class="btn-ghost">WMF asked for changes: back to draft</button></form>
<?php endif; ?>
<?php endif; ?>
<?php engage_footer(); ?>
