<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../includes/finance_export.php';
require_once __DIR__ . '/../../includes/finance_view.php';
require_once __DIR__ . '/../../models/FileUploader.php';
require_once __DIR__ . '/../../includes/mail/FinanceMail.php';
// Metrics has its own gate: organisers and owners.
if (($_GET['view'] ?? '') === 'metrics') {
    require __DIR__ . '/project_metrics.php';
    exit;
}
requireRole(['finance', 'owner']);
require_once __DIR__ . '/../../models/ProjectApplicationModel.php';

$l = new FinanceLedger();
$closures = new ProjectClosureModel();
$id = (int) ($_GET['id'] ?? 0);
$p = $l->project($id);
if (!$p) engage_error('That project does not exist.', 404);

// A past project kept as totals has its own page; ?tab=totals turns an ended project with no expenses into one.
if (isset($p['past_spent_paise']) || ($_GET['tab'] ?? '') === 'totals') {
    require __DIR__ . '/past_project.php';
    exit;
}

// A subfolder of uploads/: not reachable over the web, and left alone by the orphan sweep in cron/scrub_pii.php.
$fileDir = __DIR__ . '/../../uploads/finance/';

// ---- downloads ---------------------------------------------------------------------------------------
if (isset($_GET['file'])) {
    $name = (string) $_GET['file'];
    if (!preg_match('/^application_[A-Za-z0-9_-]+\.(pdf|jpg|jpeg|png|docx)$/', $name) || !is_file($fileDir . $name)) engage_error('File not found.', 404);
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    readfile($fileDir . $name);
    exit;
}
if (($_GET['export'] ?? '') === 'wmf') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="project-' . $id . '-wmf-expenses.csv"');
    header('Cache-Control: private, no-store');
    echo finance_wmf_csv($l, $id);
    exit;
}
if (($_GET['export'] ?? '') === 'ca') {
    $tmp = (string) tempnam(sys_get_temp_dir(), 'ca');
    finance_ca_zip($l, $id, $fileDir, $tmp);
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="project-' . $id . '-ca-pack-' . date('Y-m-d') . '.zip"');
    header('Content-Length: ' . (string) filesize($tmp));
    header('Cache-Control: private, no-store');
    readfile($tmp);
    unlink($tmp);
    exit;
}

$tabs = ['overview' => 'Overview', 'expenses' => 'Expenses', 'releases' => 'Money in', 'reserved' => 'Reserved', 'budget' => 'Budget', 'import' => 'Import', 'settings' => 'Settings'];
$tab = isset($tabs[$_GET['tab'] ?? '']) ? $_GET['tab'] : 'overview';
$self = '/finance/projects/view?id=' . $id . '&tab=';
$error = ''; $preview = null;

// Stores the file sent in $field and returns its name, or '' when none was chosen.

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    $action = (string) ($_POST['action'] ?? '');
    $by = currentAdminIdentifier();
    // Changing what is already on record asks for the password unless recently confirmed.
    if (in_array($action, ['void', 'move', 'end_date'], true)) Auth::requireSensitiveAuth();
    // assets/js/ledger.js saves a receipt status without reloading, and wants JSON back.
    $script = $action === 'receipt' && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
    $reply = function (int $code, array $data): void {
        http_response_code($code);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($data);
        exit;
    };
    try {
        $once = fn() => CSRF::consumeSubmitToken($_POST['submit_token'] ?? '');
        $done = 'Saved.';
        switch ($action) {
            case 'close': $closures->close($id, 'financial', $_POST['closed_on'] ?? '', $_POST['drive_url'] ?? '', $by); break;
            case 'reopen':
                $closures->reopen($id, 'financial', $_POST['reason'] ?? '', $by);
                break;
            case 'details': $l->updateProject($id, $_POST, $by); break;
            case 'end_date': $l->changeEndDate($id, $_POST['new_end'] ?? '', $_POST['reason'] ?? '', '', $by); break;
            case 'add_category': $l->addCategory($id, $_POST['name'] ?? '', $by); break;
            case 'requestable_category': $l->setCategoryRequestable($id, (int) ($_POST['category_id'] ?? 0), !empty($_POST['requestable']), $by); break;
            case 'toggle_category': $l->setCategoryActive($id, (int) ($_POST['category_id'] ?? 0), !empty($_POST['active']), $by); break;
            case 'budgets': $l->saveBudgets($id, (array) ($_POST['budget'] ?? []), $by); break;
            case 'move':
                if ($once()) $l->move($id, (int) ($_POST['from_line'] ?? 0), (int) ($_POST['to_line'] ?? 0), $_POST['amount'] ?? '', $_POST['moved_on'] ?? '', $_POST['reason'] ?? '', '', $by);
                break;
            case 'reserve': if ($once()) $l->reserve($id, $_POST['name'] ?? '', $_POST['amount'] ?? '', $_POST['planned_on'] ?? '', $_POST['line'] ?? '', $by); break;
            case 'reservation_line': $l->setReservationLine($id, (int) ($_POST['entry_id'] ?? 0), $_POST['line'] ?? '', $by); break;
            case 'approve_request':
            case 'decline_request':
                $rid = (int) ($_POST['entry_id'] ?? 0);
                $r = $action === 'approve_request' ? $l->approveRequest($id, $rid, $_POST['amount'] ?? '', $_POST['note'] ?? '', $by, ['from' => $_POST['from'] ?? '', 'to' => $_POST['to'] ?? '', 'ahead' => !empty($_POST['ahead'])])
                                                   : $l->declineRequest($id, $rid, $_POST['note'] ?? '', $by);
                $r['category'] = array_column($l->categories(), 'name', 'id')[$r['category_id']] ?? '';
                $known = staff_name($r['requested_by']);
                $sent = FinanceMail::fundDecision($r['requested_by'], $known === $r['requested_by'] ? '' : $known, $p['name'], $r, $action === 'approve_request');
                $done = ($action === 'approve_request' ? 'Money reserved.' : 'Request declined.') . ($sent ? ' The organiser was emailed.' : ' The email could not be sent; please tell ' . $r['requested_by'] . '.');
                break;
            case 'move_request':
                $l->moveRequest($id, (int) ($_POST['entry_id'] ?? 0), (int) ($_POST['to_project'] ?? 0), $by);
                $done = 'Request moved.';
                break;
            case 'close_reservation': $l->closeReservation($id, (int) ($_POST['entry_id'] ?? 0), $by); break;
            case 'release': if ($once()) $l->addRelease($id, $_POST, '', $by); break;
            case 'interest': if ($once()) $l->addInterest($id, $_POST, '', $by); break;
            case 'expense':
                if ($once()) $l->addExpense($id, $_POST, '', $by);
                $free = $l->totals($id)['free'];
                $done = 'Expense added. ' . ($free < 0 ? 'The bank is now ₹' . number_format(-$free / 100, 2) . ' short of what is reserved or spent.' : 'Available now: ₹' . number_format($free / 100, 2) . '.');
                break;
            case 'receipt':
                $l->setReceiptStatus($id, (int) ($_POST['expense_id'] ?? 0), $_POST['status'] ?? '', $by);
                if ($script) $reply(200, ['ok' => true]);
                break;
            case 'void': $l->void((string) ($_POST['kind'] ?? ''), $id, (int) ($_POST['entry_id'] ?? 0), $_POST['reason'] ?? '', $by); break;
            case 'preview':
                $file = $_FILES['csv'] ?? null;
                if (!$file || $file['error'] !== UPLOAD_ERR_OK || $file['size'] > 1048576) throw new InvalidArgumentException('Choose a CSV file under 1 MB.');
                $_SESSION['fin_import'][$id] = ['csv' => (string) file_get_contents($file['tmp_name']), 'rate' => (string) ($_POST['rate'] ?? ''), 'component' => (string) ($_POST['component'] ?? '')];
                break;
            case 'import':
                $held = $_SESSION['fin_import'][$id] ?? null;
                if (!$held) throw new InvalidArgumentException('Upload the CSV again.');
                $done = $l->import($id, $held['csv'], $held['rate'], $held['component'], $by) . ' expense(s) imported.';
                unset($_SESSION['fin_import'][$id]);
                break;
        }
        if ($action === 'preview') {
            $held = $_SESSION['fin_import'][$id];
            $preview = $l->readCsv($id, $held['csv'], $held['rate'], $held['component']);
        } else {
            $_SESSION['finflash'] = $done;
            header('Location: ' . $self . $tab . (str_ends_with($action, '_category') ? '&categories=1' : ''));   // keep the list open
            exit;
        }
    } catch (InvalidArgumentException $e) {
        if ($script) $reply(422, ['ok' => false, 'error' => $e->getMessage()]);
        $error = $e->getMessage();
    }
}

$h = fn($v) => htmlspecialchars((string) $v);
$old = fn($k, $default = '') => $h($error !== '' ? ($_POST[$k] ?? $default) : $default);
$inr = fn($paise) => '₹' . number_format(((int) $paise) / 100, 2);
$comp = FinanceLedger::COMPONENTS;
$fileLink = fn($name, $label) => $name === '' ? '' : '<a href="/finance/projects/view?id=' . $id . '&amp;file=' . rawurlencode($name) . '">' . htmlspecialchars($label) . '</a>';
// The <option>s of a dropdown; the <select> itself is written in the page, so each label can name it.
$pick = function (array $options, $selected) use ($h): string {
    $out = '';
    foreach ($options as $value => $label) $out .= '<option value="' . $h($value) . '"' . ((string) $value === (string) $selected ? ' selected' : '') . '>' . $h($label) . '</option>';
    return $out;
};
$categories = array_column($l->categories(true, $id), 'name', 'id');
$voidForm = fn(string $kind, int $entry) => '<details><summary>Void</summary><form method="POST">' . CSRF::getInputField()
    . '<input type="hidden" name="action" value="void"><input type="hidden" name="kind" value="' . $kind . '"><input type="hidden" name="entry_id" value="' . $entry . '">'
    . '<input type="text" name="reason" required maxlength="500" placeholder="Reason" aria-label="Reason for voiding"><button class="btn-ghost sm">Void entry</button></form></details>';

$application = (new ProjectApplicationModel())->forProject($id);
engage_header(['page' => 'project-ledger', 'title' => $p['name'], 'wide' => true, 'back' => ['All projects', '/finance/projects']] + finance_report_head($application));
if ($error) echo '<div class="alert error">' . $h($error) . '</div>';
if (!empty($_SESSION['finflash'])) { echo '<div class="alert success">' . $h($_SESSION['finflash']) . '</div>'; unset($_SESSION['finflash']); }
echo finance_report_tabs($id, 'finance');
echo '<nav class="jfilter">';
foreach ($tabs as $k => $label) echo '<a class="' . ($k === $tab ? 'on' : '') . '" href="' . $h($self . $k) . '">' . $h($label) . '</a>';
echo '</nav>';

// The balance, on every tab.
$t = $l->totals($id);
$actions = '<a class="btn-ok" href="' . $h($self . 'expenses') . '">Add expense</a><a class="btn-ghost" href="' . $h($self . 'releases') . '">Add money received</a>'
    . (!empty($p['drive_url']) ? '<a class="btn-ghost" href="' . $h($p['drive_url']) . '" target="_blank" rel="noopener noreferrer">Open Drive folder</a>'
                               : '<a href="' . $h($self . 'settings') . '">Add the Google Drive folder link</a>')
    . ($t['missing_receipts'] ? '<span class="lg-flag">' . (int) $t['missing_receipts'] . ($t['missing_receipts'] === 1 ? ' receipt' : ' receipts') . ' pending</span>' : '');
$closed = $closures->get($id, 'financial');
if ($closed) $actions = empty($p['drive_url']) ? '' : '<a class="btn-ghost" href="' . $h($p['drive_url']) . '" target="_blank" rel="noopener noreferrer">Open Drive folder</a>';
if ($closures->state($id) === 'Completed') echo '<div class="alert success"><strong>Project completed.</strong></div>';
?>
<link rel="stylesheet" href="<?= htmlspecialchars(engage_asset('/assets/css/ledger.css')) ?>">
<?php finance_panel($p, $t, $actions);
if (!$application) echo finance_application_needed($id);
finance_closure('notice', $closed, 'Finances', 'CA report accepted');
// A closed ledger can be read and downloaded; its fields and buttons are switched off.
if ($closed) echo '<fieldset class="locked" disabled>';

if ($tab === 'overview'): ?>
<div class="kv">
    <?php foreach (['gross' => 'Released (before TDS)', 'tds' => 'TDS deducted', 'to_receive' => 'Approved, not yet released'] as $k => $label): ?>
    <div><span><?= $label ?></span><strong><?= $inr($t[$k]) ?></strong></div>
    <?php endforeach; ?>
    <div><span>Receipts pending</span><strong><?= (int) $t['missing_receipts'] ?></strong></div>
    <div><span>Spent in US$, each expense at its own rate</span><strong>$<?= number_format(array_sum(array_map(fn($e) => $e['voided_at'] ? 0 : $e['total_paise'] / 100 / (float) $e['inr_per_usd'], $l->expenses($id))), 2) ?></strong></div>
</div>
<p><a class="btn-ok" href="<?= $h($self . 'overview&export=ca') ?>">Download CA pack (ZIP)</a> <a class="btn-ghost" href="<?= $h($self . 'overview&export=wmf') ?>">WMF expense CSV</a></p>

<?php elseif ($tab === 'settings'): ?>
<?php if (!$l->expenses($id) && $p['ends_on'] < date('Y-m-d')): ?><p><a class="btn-ghost" href="<?= $h($self . 'totals') ?>">Record only the totals for this past project</a></p><?php endif; ?>
<?php $editing = fn(string $form) => $error !== '' && ($_POST['action'] ?? '') === $form; ?>
<?php $text = fn(string $v) => $v === '' ? '<span class="unset">Not set</span>' : $h($v); ?>
<div class="editwrap">
<div class="lg-card">
    <h2>Project details</h2>
    <dl class="lg-facts">
        <div class="wide"><dt>Project name</dt><dd><?= $h($p['name']) ?></dd></div>
        <div><dt>Total approved by WMF</dt><dd><?= $p['approved_total_paise'] === null ? $text('') : $inr($p['approved_total_paise']) ?></dd></div>
        <div><dt>WMF project ID</dt><dd><?= $text($p['wmf_ref']) ?></dd></div>
        <div><dt>IIIT-H reference</dt><dd><?= $text($p['iiith_ref']) ?></dd></div>
        <div class="wide"><dt>Google Drive folder</dt><dd><?php if ($p['drive_url'] !== ''): ?><a href="<?= $h($p['drive_url']) ?>" target="_blank" rel="noopener noreferrer"><?= $h($p['drive_url']) ?></a><?php else: echo $text(''); endif; ?></dd></div>
    </dl>
</div>
<details class="editbox"<?= $editing('details') ? ' open' : '' ?>><summary class="btn-ghost">Edit</summary>
<form method="POST" class="qcard"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="details">
    <div class="field"><label for="drive_url">Google Drive folder link</label><input type="url" id="drive_url" name="drive_url" required value="<?= $old('drive_url', $p['drive_url']) ?>"></div>
    <div class="field"><label for="name">Project name</label><input type="text" id="name" name="name" required maxlength="200" value="<?= $old('name', $p['name']) ?>"></div>
    <div class="field"><label for="approved_total">Total approved by WMF (₹)</label><input type="text" id="approved_total" name="approved_total" inputmode="decimal" value="<?= $old('approved_total', $p['approved_total_paise'] === null ? '' : FinanceLedger::money((int) $p['approved_total_paise'])) ?>"></div>
    <div class="row">
        <div class="field"><label for="wmf_ref">WMF project ID</label><input type="text" id="wmf_ref" name="wmf_ref" maxlength="100" value="<?= $old('wmf_ref', $p['wmf_ref']) ?>"></div>
        <div class="field"><label for="iiith_ref">IIIT-H reference</label><input type="text" id="iiith_ref" name="iiith_ref" maxlength="100" value="<?= $old('iiith_ref', $p['iiith_ref']) ?>"></div>
        <div class="field"><label for="starts_on">Start date</label><input id="starts_on" type="date" name="starts_on" required value="<?= $old('starts_on', $p['starts_on']) ?>"></div>
    </div>
    <div class="qactions"><button class="btn-ok">Save</button> <a class="btn-ghost" href="<?= $h($self . 'settings') ?>">Cancel</a></div>
</form>
</details>
</div>

<div class="editwrap">
<div class="lg-card">
    <h2>Project dates</h2>
    <dl class="lg-facts">
        <div><dt>Starts</dt><dd><?= $h(finance_day($p['starts_on'])) ?></dd></div>
        <div><dt>Ends</dt><dd><?= $h(finance_day($p['ends_on'])) ?></dd></div>
        <?php if ($p['ends_on'] !== $p['original_ends_on']): ?><div><dt>Originally ended</dt><dd><?= $h(finance_day($p['original_ends_on'])) ?></dd></div><?php endif; ?>
        <?php foreach ($l->dateChanges($id) as $d): ?><div class="wide"><dt>Changed by <?= $h(staff_name($d['created_by'])) ?></dt><dd><?= $h(finance_day($d['old_end']) . ' to ' . finance_day($d['new_end']) . ': ' . $d['reason']) ?> <?= $fileLink($d['attachment'], 'Approval') ?></dd></div><?php endforeach; ?>
    </dl>
</div>
<details class="editbox"<?= $editing('end_date') ? ' open' : '' ?>><summary class="btn-ghost">Change end date</summary>
<form method="POST" enctype="multipart/form-data" class="qcard"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="end_date">
    <div class="row">
        <div class="field"><label for="new_end">New end date</label><input id="new_end" type="date" name="new_end" required></div>
        <div class="field"><label for="reason">Reason</label><input type="text" id="reason" name="reason" required maxlength="500"></div>
    </div>
    <div class="qactions"><button class="btn-ok">Save</button> <a class="btn-ghost" href="<?= $h($self . 'settings') ?>">Cancel</a></div>
</form>
</details>
</div>

<?php elseif ($tab === 'expenses'):
    $all = $l->expenses($id);
    // What was left of the money received after each expense, oldest first.
    $left = []; $balance = $t['net'] + $t['interest'];
    foreach ($all as $e) if (!$e['voided_at']) $left[(int) $e['id']] = $balance -= (int) $e['total_paise'];
    $last = $all ? (float) end($all)['inr_per_usd'] : ''; ?>
<h2 class="sec-title">Add an expense</h2>
<form method="POST" enctype="multipart/form-data" class="qcard"><?= CSRF::getInputField() ?><?= CSRF::getSubmitField() ?><input type="hidden" name="action" value="expense">
    <div class="row">
        <div class="field"><label for="spent_on">Date</label><input id="spent_on" type="date" name="spent_on" required min="<?= $h($p['starts_on']) ?>" max="<?= $h($p['ends_on']) ?>" value="<?= $old('spent_on') ?>"></div>
        <div class="field"><label for="category_id">Category</label><select id="category_id" name="category_id"><?= $pick($categories, $_POST['category_id'] ?? '') ?></select></div>
        <div class="field"><label for="component">Component</label><select id="component" name="component"><?= $pick($comp, $_POST['component'] ?? 'project') ?></select></div>
    </div>
    <div class="field"><label for="description">Description</label><input type="text" id="description" name="description" required maxlength="500" value="<?= $old('description') ?>"></div>
    <div class="row">
        <div class="field"><label for="units">Number of units</label><input type="text" id="units" name="units" inputmode="decimal" required value="<?= $old('units', '1') ?>"></div>
        <div class="field"><label for="unit_price">Unit price (₹)</label><input type="text" id="unit_price" name="unit_price" inputmode="decimal" required value="<?= $old('unit_price') ?>"></div>
        <div class="field"><label for="inr_per_usd">Rupees per US dollar</label><input type="text" id="inr_per_usd" name="inr_per_usd" inputmode="decimal" required value="<?= $old('inr_per_usd', (string) $last) ?>"></div>
    </div>
    <div class="row">
        <div class="field"><label for="vendor">Vendor</label><input type="text" id="vendor" name="vendor" maxlength="200" value="<?= $old('vendor') ?>"></div>
        <div class="field"><label for="location">Location of purchase</label><input type="text" id="location" name="location" maxlength="200" value="<?= $old('location') ?>"></div>
        <div class="field"><label for="payment_mode">Paid by</label><select id="payment_mode" name="payment_mode"><?= $pick(array_combine(FinanceLedger::PAYMENT_MODES, array_map(fn($m) => $m ?: 'Not stated', FinanceLedger::PAYMENT_MODES)), $_POST['payment_mode'] ?? '') ?></select></div>
    </div>
    <div class="row">
        <div class="field"><label for="txn_ref">Transaction reference</label><input type="text" id="txn_ref" name="txn_ref" maxlength="100" value="<?= $old('txn_ref') ?>"></div>
        <div class="field"><label for="receipt_no">Receipt number</label><input type="text" id="receipt_no" name="receipt_no" maxlength="100" value="<?= $old('receipt_no') ?>"></div>
        <div class="field"><label for="receipt_status">Receipt status</label><select id="receipt_status" name="receipt_status"><?= $pick(array_combine(FinanceLedger::RECEIPT_STATUSES, FinanceLedger::RECEIPT_STATUSES), $_POST['receipt_status'] ?? '') ?></select></div>
    </div>
    <?php $open = [];
    $names = array_column($l->categories(), 'name', 'id');
    foreach ($l->reservations($id) as $r) if (!$r['closed_at']) $open[(int) $r['id']] = $r['name'] . ' (' . ($r['category_id'] ? $names[$r['category_id']] . ', ' : '') . $inr($r['left']) . ' left)';
    if ($open): ?>
    <div class="field"><label for="reservation_id">Paid from a reservation</label><select id="reservation_id" name="reservation_id"><?= $pick([0 => 'No, use free money'] + $open, $_POST['reservation_id'] ?? 0) ?></select></div>
    <?php if ($error !== '' && $t['reserved'] > 0): ?><p><label><input type="checkbox" name="use_reserved" value="1"> Use reserved money</label></p><?php endif; endif; ?>
    <div class="qactions"><button class="btn-ok">Add expense</button></div>
</form>
<h2 class="sec-title">Ledger</h2>
<?php if (!$all): ?><div class="empty-note">No expenses yet.</div><?php else: ?>
<details open><summary><strong>Expenses (<?= count($all) ?>)</strong></summary>
<div class="tbl-wrap"><table class="tbl"><tr><th>Serial no.</th><th>Date</th><th>Category</th><th>Description</th><th class="num">Total</th><th class="num">Available after</th><th class="num">USD</th><th>Receipt</th><th></th></tr>
<?php foreach (array_reverse($all) as $e): ?>
<tr><td><?= $h(FinanceLedger::voucher($e)) ?></td><td><?= $h($e['spent_on']) ?></td><td><?= $h($e['category']) ?><br><small><?= $h($comp[$e['component']]) ?></small></td>
    <td><bdi><?= $h($e['description']) ?></bdi><br><small><?= $h(trim($e['vendor'] . ' ' . $e['receipt_no'])) ?></small></td>
    <td class="num"><?= $inr($e['total_paise']) ?></td><td class="num"><?= isset($left[(int) $e['id']]) ? $inr($left[(int) $e['id']]) : '' ?></td><td class="num">$<?= number_format($e['total_paise'] / 100 / (float) $e['inr_per_usd'], 2) ?><span class="sub">at ₹<?= (float) $e['inr_per_usd'] ?></span></td>
    <td><?= $fileLink($e['receipt_file'], 'File') ?>
        <?php if ($e['voided_at']): ?><?= $h($e['receipt_status']) ?><?php else: $pending = $e['receipt_status'] === 'Pending'; ?>
        <div class="rcpt" data-status="<?= $h($e['receipt_status']) ?>">
            <span class="rbadge"><?= $h($e['receipt_status']) ?></span>
            <details<?= $pending ? ' open' : '' ?>><summary>Change</summary>
                <form method="POST" data-receipt><?= CSRF::getInputField() ?><input type="hidden" name="action" value="receipt"><input type="hidden" name="expense_id" value="<?= (int) $e['id'] ?>">
                    <select name="status" aria-label="Receipt status, <?= $h(FinanceLedger::voucher($e)) ?>"><?= $pick(array_combine(FinanceLedger::RECEIPT_STATUSES, FinanceLedger::RECEIPT_STATUSES), $e['receipt_status']) ?></select> <button class="btn-ghost sm">Save</button></form>
            </details>
            <small class="rerror" role="alert" hidden></small>
        </div><?php endif; ?></td>
    <td><?= $e['voided_at'] ? '<strong>Voided</strong><br><small>' . $h($e['void_reason']) . '</small>' : $voidForm('expense', (int) $e['id']) ?></td></tr>
<?php endforeach; ?></table></div></details>
<script src="<?= $h(engage_asset('/assets/js/ledger.js')) ?>" defer></script>
<?php endif; ?>

<?php elseif ($tab === 'releases'): ?>
<h2 class="sec-title">Record a release from IIIT-H</h2>
<form method="POST" enctype="multipart/form-data" class="qcard"><?= CSRF::getInputField() ?><?= CSRF::getSubmitField() ?><input type="hidden" name="action" value="release">
    <div class="row">
        <div class="field"><label for="released_on">Date received</label><input id="released_on" type="date" name="released_on" required value="<?= $old('released_on') ?>"></div>
        <div class="field"><label for="component">Component</label><select id="component" name="component"><?= $pick($comp, $_POST['component'] ?? 'project') ?></select></div>
        <div class="field"><label for="bank_ref">Bank reference</label><input type="text" id="bank_ref" name="bank_ref" maxlength="100" value="<?= $old('bank_ref') ?>"></div>
    </div>
    <div class="row">
        <div class="field"><label for="net">Amount received, after TDS (₹)</label><input type="text" id="net" name="net" inputmode="decimal" required value="<?= $old('net') ?>"></div>
        <div class="field"><label for="tds">TDS (₹)</label><input type="text" id="tds" name="tds" inputmode="decimal" value="<?= $old('tds') ?>"><p class="hint">Leave empty to work it out at 1% (project) or 10% (staff).</p></div>
    </div>
    <div class="qactions"><button class="btn-ok">Add release</button></div>
</form>
<h2 class="sec-title">Record bank interest</h2>
<form method="POST" enctype="multipart/form-data" class="qcard"><?= CSRF::getInputField() ?><?= CSRF::getSubmitField() ?><input type="hidden" name="action" value="interest">
    <div class="row">
        <div class="field"><label for="received_on">Date credited</label><input id="received_on" type="date" name="received_on" required value="<?= $old('received_on') ?>"></div>
        <div class="field"><label for="interest_amount">Amount credited (₹)</label><input type="text" id="interest_amount" name="amount" inputmode="decimal" required value="<?= $old('amount') ?>"></div>
        <div class="field"><label for="interest_ref">Bank reference</label><input type="text" id="interest_ref" name="bank_ref" maxlength="100"></div>
    </div>
    <div class="qactions"><button class="btn-ok">Add interest</button></div>
</form>
<div class="tbl-wrap"><table class="tbl"><tr><th>Date</th><th>Component</th><th class="num">Gross</th><th class="num">TDS</th><th class="num">Net</th><th>Reference</th><th></th></tr>
<?php foreach ($l->releases($id) as $r): ?>
<tr><td><?= $h($r['released_on']) ?></td><td><?= $h($comp[$r['component']] ?? 'Bank interest') ?></td><td class="num"><?= $inr($r['gross_paise']) ?></td><td class="num"><?= $inr($r['tds_paise']) ?></td><td class="num"><?= $inr($r['net_paise']) ?></td>
    <td><?= $h($r['bank_ref']) ?> <?= $fileLink($r['attachment'], 'File') ?></td>
    <td><?= $r['voided_at'] ? '<strong>Voided</strong><br><small>' . $h($r['void_reason']) . '</small>' : $voidForm('release', (int) $r['id']) ?></td></tr>
<?php endforeach; ?></table></div>

<?php elseif ($tab === 'reserved'):
    $held = $l->reservations($id);
    $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    // Every budget line, with what it has left, to choose from.
    $lineLabels = [];
    foreach ($l->budgetSheet($id) as $key => $b) {
        $lineLabels[$key] = $b['category'] . ' (' . $comp[$b['component']] . ')'
            . ($b['value'] === null && !$b['moved'] ? '' : ', ' . ($b['remaining'] < 0 ? 'over by ' . $inr(-$b['remaining']) : $inr($b['remaining']) . ' left'));
    } ?>
<?php $asked = array_filter($l->fundRequests($id), fn($r) => $r['status'] === 'Pending');
if ($asked): ?>
<h2 class="sec-title">Requests from organisers</h2>
<?php foreach ($asked as $r): ?>
<div class="qcard">
    <p><strong><bdi><?= $h($r['name']) ?></bdi></strong>: <?= $inr($r['amount_paise']) ?>, <?= $h($r['category']) ?>, planned <?= $h(finance_span($r['planned_on'], $r['planned_to'])) ?>, asked by <?= $h(staff_name($r['requested_by'])) ?></p>
    <?php if ($r['details'] !== ''): ?><p><bdi><?= nl2br($h($r['details'])) ?></bdi></p><?php endif; ?>
    <form method="POST"><?= CSRF::getInputField() ?><input type="hidden" name="entry_id" value="<?= (int) $r['id'] ?>">
        <div class="row">
            <div class="field"><label for="amount<?= (int) $r['id'] ?>">Amount to reserve (₹)</label><input type="text" id="amount<?= (int) $r['id'] ?>" name="amount" inputmode="decimal" value="<?= $h(FinanceLedger::money((int) $r['amount_paise'])) ?>"></div>
            <div class="field"><label for="note<?= (int) $r['id'] ?>">Note to the organiser (needed to decline)</label><input type="text" id="note<?= (int) $r['id'] ?>" name="note" maxlength="500"></div>
        </div>
        <?php $within = fn(string $d) => $h(max($p['starts_on'], min($p['ends_on'], $d))); ?>
        <div class="row">
            <div class="field"><label for="from<?= (int) $r['id'] ?>">Approved from</label><input type="date" id="from<?= (int) $r['id'] ?>" name="from" min="<?= $h($p['starts_on']) ?>" max="<?= $h($p['ends_on']) ?>" value="<?= $within($r['planned_on']) ?>"></div>
            <div class="field"><label for="to<?= (int) $r['id'] ?>">Approved to</label><input type="date" id="to<?= (int) $r['id'] ?>" name="to" min="<?= $h($p['starts_on']) ?>" max="<?= $h($p['ends_on']) ?>" value="<?= $within($r['planned_to'] ?? $r['planned_on']) ?>"></div>
        </div>
        <label><input type="checkbox" name="ahead" value="1"> Approve even if the bank does not have this much yet</label>
        <div class="qactions"><button class="btn-ok" name="action" value="approve_request">Reserve</button> <button class="btn-ghost" name="action" value="decline_request">Decline</button></div>
    </form>
    <?php $others = array_column(array_filter($l->projects(), fn($o) => (int) $o['id'] !== $id && $o['ends_on'] >= $today && !$closures->get((int) $o['id'], 'financial')), 'name', 'id');
    if ($others): ?>
    <details><summary>Move to another project</summary>
        <form method="POST"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="move_request"><input type="hidden" name="entry_id" value="<?= (int) $r['id'] ?>">
            <select name="to_project" aria-label="Project to move the request to"><?= $pick($others, '') ?></select> <button class="btn-ghost sm">Move</button></form></details>
    <?php endif; ?>
</div>
<?php endforeach; endif; ?>
<h2 class="sec-title">Reserve money for an activity</h2>
<p class="hint">Only money in the bank can be reserved. <?= $inr(max(0, $t['free'])) ?> is free.</p>
<form method="POST" class="qcard"><?= CSRF::getInputField() ?><?= CSRF::getSubmitField() ?><input type="hidden" name="action" value="reserve">
    <div class="row">
        <div class="field"><label for="name">Activity</label><input type="text" id="name" name="name" required maxlength="200" value="<?= $old('name') ?>"></div>
        <div class="field"><label for="line">Budget category</label><select id="line" name="line" required><?= $pick(['' => 'Choose a category'] + $lineLabels, $_POST['line'] ?? '') ?></select></div>
    </div>
    <div class="row">
        <div class="field"><label for="amount">Amount (₹)</label><input type="text" id="amount" name="amount" inputmode="decimal" required value="<?= $old('amount') ?>"></div>
        <div class="field"><label for="planned_on">Planned date</label><input id="planned_on" type="date" name="planned_on" required value="<?= $old('planned_on') ?>"></div>
    </div>
    <div class="qactions"><button class="btn-ok">Reserve</button></div>
</form>
<?php if (!$held): ?><div class="empty-note">Nothing is reserved.</div><?php else: ?>
<div class="tbl-wrap"><table class="tbl"><tr><th>Activity</th><th>Budget category</th><th>Planned date</th><th class="num">Reserved</th><th class="num">Spent</th><th class="num">Still held</th><th></th></tr>
<?php foreach ($held as $r): ?>
<?php $key = $r['category_id'] ? $r['category_id'] . '/' . $r['component'] : ''; ?>
<tr><td><bdi><?= $h($r['name']) ?></bdi></td>
    <td><?= $key === '' ? '<strong>Not chosen</strong>' : $h(preg_replace('/, (over by )?₹.*$/u', '', $lineLabels[$key] ?? '')) ?>
        <?php if (!$r['closed_at']): ?><details<?= $key === '' ? ' open' : '' ?>><summary><?= $key === '' ? 'Choose' : 'Change' ?></summary>
            <form method="POST"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="reservation_line"><input type="hidden" name="entry_id" value="<?= (int) $r['id'] ?>">
                <select name="line" required aria-label="<?= $h('Budget category for ' . $r['name']) ?>"><?= $pick(['' => 'Choose a category'] + $lineLabels, $key) ?></select> <button class="btn-ghost sm">Save</button></form></details><?php endif; ?></td>
    <td><?= $h(finance_day($r['planned_on'])) ?><?= !$r['closed_at'] && $r['planned_on'] < $today ? '<br><strong>Date passed</strong>' : '' ?></td>
    <td class="num"><?= $inr($r['amount_paise']) ?></td><td class="num"><?= $inr($r['used']) ?></td><td class="num"><?= $inr($r['left']) ?></td>
    <td><?php if ($r['closed_at']): ?>Closed<?php else: ?><form method="POST"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="close_reservation"><input type="hidden" name="entry_id" value="<?= (int) $r['id'] ?>"><button class="btn-ghost sm">Close</button></form><?php endif; ?></td></tr>
<?php endforeach; ?></table></div>
<?php endif; ?>

<?php elseif ($tab === 'budget'):
    $lines = $l->budget($id);
    $options = [];
    foreach ($lines as $b) if ($b['id']) $options[(int) $b['id']] = $b['category'] . ' (' . $comp[$b['component']] . ')';
    $sum = ['pre' => 0, 'post' => 0, 'spent' => 0, 'reserved' => 0];
    $unsorted = array_sum(array_map(fn($r) => $r['category_id'] ? 0 : $r['left'], $l->reservations($id)));
    $signed = fn($v) => ($v < 0 ? '−' : '') . $inr(abs($v)); ?>
<?php if ($t['interest']) echo '<p class="hint">' . $h($inr($t['interest'])) . ' of bank interest can also be spent. It is not part of these budgets.</p>'; ?>
<?php $editing = isset($_GET['edit']) || isset($_POST['budget']); ?>
<p class="hint">Budgets are entered before TDS. TDS (1% project, 10% staff) is taken off for you. Reallocations move money after TDS. Remaining is what is neither spent nor reserved.</p>
<?php if ($unsorted) echo '<p class="hint"><strong>' . $h($inr($unsorted)) . ' is reserved without a category.</strong> <a href="' . $h($self . 'reserved') . '">Choose one</a> so it shows here.</p>'; ?>
<form method="POST"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="budgets">
<div class="tbl-wrap"><table class="tbl"><tr><th>Category</th><th class="num">Budget before TDS (₹)</th><th class="num">After TDS</th><th class="num">Spent</th><th class="num">Reserved</th><th class="num">Remaining</th></tr>
<?php foreach ($l->budgetSheet($id) as $key => $b):
    $post = $b['value'] === null && !$b['moved'] ? null : $b['revised'];
    $left = (int) $post - $b['spent'] - $b['reserved'];
    $sum['pre'] += (int) $b['value']; $sum['post'] += (int) $post; $sum['spent'] += $b['spent']; $sum['reserved'] += $b['reserved']; ?>
<tr><td><?= $h($b['category']) ?><br><small><?= $h($comp[$b['component']]) ?></small></td>
    <td class="num"><?php if ($editing): ?><input type="text" inputmode="decimal" name="budget[<?= $h($key) ?>]" aria-label="<?= $h('Budget for ' . $b['category']) ?>" value="<?= $h($_POST['budget'][$key] ?? ($b['value'] === null ? '' : FinanceLedger::money($b['value']))) ?>"><?php else: ?><?= $b['value'] === null ? '' : $inr($b['value']) ?><?php endif; ?></td>
    <td class="num"><?= $post === null ? '' : $inr($post) ?><?php if ($b['moved']): ?><br><span class="lg-moved<?= $b['moved'] < 0 ? ' out' : '' ?>"><?= $inr(abs($b['moved'])) . ($b['moved'] > 0 ? ' moved in' : ' moved out') ?></span><?php endif; ?></td><td class="num"><?= $inr($b['spent']) ?></td>
    <td class="num"><?= $b['reserved'] ? $inr($b['reserved']) : '' ?></td>
    <td class="num"><?= $left < 0 ? '<strong>Over by ' . $inr(-$left) . '</strong>' : $inr($left) ?></td></tr>
<?php endforeach; ?>
<tr><th>Total</th><th class="num"><?= $inr($sum['pre']) ?></th><th class="num"><?= $inr($sum['post']) ?></th><th class="num"><?= $inr($sum['spent']) ?></th><th class="num"><?= $inr($sum['reserved']) ?></th><th class="num"><?= $signed($sum['post'] - $sum['spent'] - $sum['reserved']) ?></th></tr></table></div>
<div class="qactions"><?php if ($editing): ?><button class="btn-ok">Save budgets</button> <a class="btn-ghost" href="<?= $h($self . 'budget') ?>">Cancel</a><?php else: ?><a class="btn-ghost" href="<?= $h($self . 'budget&edit=1') ?>">Edit budgets</a><?php endif; ?></div>
</form>
<?php if ($t['approved'] !== $sum['pre']) echo '<p class="hint">Category budgets are ' . $h($inr(abs($t['approved'] - $sum['pre']))) . ($t['approved'] > $sum['pre'] ? ' less' : ' more') . ' than the approved total.</p>'; ?>

<?php if (count($options) > 1): ?>
<h2 class="sec-title">Reallocate</h2>
<form method="POST" enctype="multipart/form-data" class="qcard"><?= CSRF::getInputField() ?><?= CSRF::getSubmitField() ?><input type="hidden" name="action" value="move">
    <div class="row">
        <div class="field"><label for="from_line">From</label><select id="from_line" name="from_line"><?= $pick($options, $_POST['from_line'] ?? '') ?></select></div>
        <div class="field"><label for="to_line">To</label><select id="to_line" name="to_line"><?= $pick($options, $_POST['to_line'] ?? '') ?></select></div>
        <div class="field"><label for="amount">Amount after TDS (₹)</label><input type="text" id="amount" name="amount" inputmode="decimal" required value="<?= $old('amount') ?>"></div>
    </div>
    <div class="row">
        <div class="field"><label for="moved_on">Date</label><input id="moved_on" type="date" name="moved_on" required value="<?= $old('moved_on') ?>"></div>
        <div class="field"><label for="reason">Reason</label><input type="text" id="reason" name="reason" required maxlength="500" value="<?= $old('reason') ?>"></div>
    </div>
    <div class="qactions"><button class="btn-ok">Move amount</button></div>
</form>
<?php endif;
    $moves = $l->moves($id);
    if ($moves): ?>
<h2 class="sec-title">Reallocation history</h2>
<ul class="lg-moves">
<?php foreach (array_reverse($moves) as $m): ?>
    <li>
        <strong><?= $inr($m['amount_paise']) ?></strong>
        <div>
            <p class="lg-route"><span><?= $h($options[(int) $m['from_line']] ?? '') ?></span> <b aria-label="to">&rarr;</b> <span><?= $h($options[(int) $m['to_line']] ?? '') ?></span></p>
            <p class="lg-why"><?= $h($m['reason']) ?> <?= $fileLink($m['attachment'], 'Approval') ?></p>
            <p class="lg-who"><?= $h(finance_day($m['moved_on'])) ?>, by <?= $h(staff_name($m['created_by'])) ?></p>
        </div>
    </li>
<?php endforeach; ?>
</ul>
<?php endif; ?>

<?php $catForm = fn(string $action, int $cid, string $field, bool $on, string $label, string $aria) => '<form method="POST">' . CSRF::getInputField()
    . '<input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="category_id" value="' . $cid . '"><input type="hidden" name="' . $field . '" value="' . ($on ? '' : '1') . '">'
    . '<button class="lg-switch' . ($on ? ' on' : '') . '" aria-label="' . $h($aria) . '">' . $label . '</button></form>'; ?>
<details class="fold"<?= str_ends_with((string) ($_POST['action'] ?? ''), '_category') || isset($_GET['categories']) ? ' open' : '' ?>><summary class="btn-ghost">Categories of this project</summary>
<p class="hint">Changes here apply to this project only. Press a setting to change it.</p>
<ul class="lg-cats">
<?php foreach ($l->categories(false, $id) as $c): ?>
    <li><span><?= $h($c['name']) ?></span>
        <?= $catForm('requestable_category', (int) $c['id'], 'requestable', (bool) $c['requestable'], $c['requestable'] ? 'Organisers can request' : 'No requests', 'Requests for ' . $c['name']) ?>
        <?= $catForm('toggle_category', (int) $c['id'], 'active', (bool) $c['active'], $c['active'] ? 'In use' : 'Hidden', 'Use of ' . $c['name']) ?></li>
<?php endforeach; ?>
</ul>
<form method="POST" class="lg-addcat"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="add_category">
    <input type="text" name="name" required maxlength="100" placeholder="New category" aria-label="New category"><button class="btn-ghost">Add</button></form>
</details>

<?php else: ?>
<h2 class="sec-title">Import the expense sheet</h2>
<p class="hint">In Google Sheets, open the expense tab and choose File, Download, CSV. You will see a preview before anything is saved.</p>
<form method="POST" enctype="multipart/form-data" class="qcard"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="preview">
    <div class="row">
        <div class="field"><label for="csv">CSV file</label><input id="csv" type="file" name="csv" required accept=".csv,text/csv"></div>
        <div class="field"><label for="rate">Rupees per US dollar, for rows without a USD price</label><input type="text" id="rate" name="rate" inputmode="decimal" value="<?= $old('rate') ?>"></div>
        <div class="field"><label for="component">Component for rows other than staff expenses</label><select id="component" name="component"><?= $pick($comp, $_POST['component'] ?? 'project') ?></select></div>
    </div>
    <div class="qactions"><button class="btn-ok">Preview</button></div>
</form>
<?php if ($preview):
    $ready = array_filter($preview['rows'], fn($r) => $r['data'] && !$r['duplicate']);
    $sum = array_sum(array_map(fn($r) => $r['data']['total_paise'], $ready));
    $usd = array_sum(array_map(fn($r) => $r['data']['total_paise'] / 100 / (float) $r['data']['inr_per_usd'], $ready)); ?>
<p><strong><?= count($ready) ?> row(s) ready: <?= $inr($sum) ?> ($<?= number_format($usd, 2) ?>).</strong>
   <?= count(array_filter($preview['rows'], fn($r) => $r['error'] !== '')) ?> with errors, <?= count(array_filter($preview['rows'], fn($r) => $r['duplicate'])) ?> already imported.</p>
<div class="tbl-wrap"><table class="tbl"><tr><th class="num">Row</th><th>Entry</th><th class="num">Total</th><th>Result</th></tr>
<?php foreach ($preview['rows'] as $r): ?>
<tr><td class="num"><?= (int) $r['line'] ?></td><td><bdi><?= $h($r['label']) ?></bdi></td><td class="num"><?= $r['data'] ? $inr($r['data']['total_paise']) : '' ?></td>
    <td><?= $r['error'] !== '' ? '<strong>' . $h($r['error']) . '</strong>' : ($r['duplicate'] ? 'Already imported' : 'Ready') ?><?php foreach ($r['warnings'] as $w) echo '<br><small>' . $h($w) . '</small>'; ?></td></tr>
<?php endforeach; ?></table></div>
<?php if ($ready): ?><form method="POST"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="import"><button class="btn-ok">Import <?= count($ready) ?> row(s)</button></form><?php endif; ?>
<?php endif; endif;
if ($closed) echo '</fieldset>';
if ($tab === 'settings') finance_closure('controls', $closed, 'Finances', 'CA report accepted', $error);
engage_footer(); ?>
