<?php
/** A past project recorded by its totals. Included by project.php, which has checked the role and loaded $p. */
require_once __DIR__ . '/../../models/PastProjects.php';
require_once __DIR__ . '/../../includes/finance_view.php';

// Set by project.php; these notes are for PHPStan.
/** @var int $id */
/** @var FinanceLedger $l */
/** @var array<string, mixed> $p */

$error = '';
$action = (string) ($_POST['action'] ?? '');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    Auth::requireSensitiveAuth();
    try {
        $past = new PastProjects();
        if ($action === 'use') $past->addUse($id, $_POST, currentAdminIdentifier());
        elseif ($action === 'void_use') $past->voidUse($id, (int) ($_POST['use_id'] ?? 0), currentAdminIdentifier());
        else $past->save($id, $_POST, currentAdminIdentifier());
        header('Location: /finance/projects/view?id=' . $id);
        exit;
    } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
}

$h = fn($v) => htmlspecialchars((string) $v);
$t = $l->totals($id);
$saved = isset($p['past_spent_paise']);
$value = fn(string $k, $paise) => $h($error !== '' && $action === '' ? ($_POST[$k] ?? '') : ($paise === null ? '' : FinanceLedger::money((int) $paise)));

engage_header(['page' => 'project-ledger', 'title' => $p['name'], 'lead' => 'Past project, totals only: ' . finance_day($p['starts_on']) . ' to ' . finance_day($p['ends_on']),
    'wide' => true, 'back' => ['All projects', '/finance/projects']]);
if ($error) echo '<div class="alert error">' . $h($error) . '</div>';
$crosses = (int) substr($p['ends_on'], 0, 4) === (int) substr($p['starts_on'], 0, 4) + 1;
if ($saved):
    $kept = $t['approved'] - $t['tds'] + $t['interest'] + (int) $p['past_carried_in_paise'] - $t['spent'] - (int) $p['returned_paise']; ?>
<div class="kv">
    <div><span>Total approved</span><strong><?= finance_rupees($t['approved']) ?></strong></div>
    <div><span>TDS deducted</span><strong><?= finance_rupees($t['tds']) ?></strong></div>
    <div><span>Bank interest</span><strong><?= finance_rupees($t['interest']) ?></strong></div>
    <div><span>From earlier underspend</span><strong><?= finance_rupees((int) $p['past_carried_in_paise']) ?></strong></div>
    <div><span>Total spent</span><strong><?= finance_rupees($t['spent']) ?></strong></div>
    <div><span>Returned to IIIT-H</span><strong><?= finance_rupees((int) $p['returned_paise']) ?></strong></div>
    <div><span><?= $kept < 0 ? 'Overspent' : 'Underspent and kept' ?></span><strong><?= finance_rupees(abs($kept)) ?></strong></div>
    <?php if (isset($p['past_later_year_paise'])): ?>
    <div><span>Of the spent, in <?= $h(substr($p['ends_on'], 0, 4)) ?></span><strong><?= finance_rupees((int) $p['past_later_year_paise']) ?></strong></div>
    <?php endif; ?>
</div>
<?php
    $past = new PastProjects();
    $uses = $past->uses($id);
    $onHold = $kept - $past->used($id);
    $old = fn(string $k) => $h($action === 'use' && $error !== '' ? ($_POST[$k] ?? '') : '');
    if ($kept > 0): ?>
<h2 class="sec-title">Underspend: <?= finance_rupees($onHold) ?> on hold</h2>
<?php if ($uses): ?>
<div class="tbl-wrap"><table class="tbl"><tr><th>Date</th><th>Activity</th><th>Approved by</th><th class="num">Amount</th><th></th></tr>
<?php foreach ($uses as $u): ?><tr>
    <td><?= finance_day($u['spent_on']) ?></td>
    <td><?= $u['dismissed'] ? '<b>Dismissed:</b> ' : '' ?><?= $h($u['activity']) ?><?php if ($u['reported_name']): ?><br><small>In the spending of <?= $h($u['reported_name']) ?></small><?php endif; ?></td>
    <td><?= $h($u['approved_by']) ?></td>
    <td class="num"><?= finance_rupees((int) $u['amount_paise']) ?></td>
    <td><form method="POST" action="/finance/projects/view?id=<?= $id ?>"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="void_use"><input type="hidden" name="use_id" value="<?= (int) $u['id'] ?>"><button class="btn-ghost sm">Remove</button></form></td>
</tr><?php endforeach; ?>
</table></div>
<?php endif; ?>
<?php if ($onHold > 0): ?>
<form method="POST" class="qcard" action="/finance/projects/view?id=<?= $id ?>"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="use">
    <h3>Record spending or dismiss a leftover</h3>
    <div class="row">
        <div class="field"><label for="spent_on">Date</label><input type="date" id="spent_on" name="spent_on" required value="<?= $old('spent_on') ?>"></div>
        <div class="field"><label for="amount">Amount (₹)</label><input type="text" inputmode="decimal" id="amount" name="amount" required value="<?= $old('amount') ?>"></div>
    </div>
    <div class="row">
        <div class="field"><label for="activity">Activity or reason</label><input type="text" id="activity" name="activity" required maxlength="255" value="<?= $old('activity') ?>"></div>
        <div class="field"><label for="approved_by">Approved by (program officer)</label><input type="text" id="approved_by" name="approved_by" required maxlength="150" value="<?= $old('approved_by') ?>"></div>
    </div>
    <div class="field"><label for="reported_project_id">Already counted in a project's spending?</label><select id="reported_project_id" name="reported_project_id">
        <option value="">No, count it in the year it was spent</option>
        <?php foreach ($past->otherProjects($id) as $o): ?><option value="<?= (int) $o['id'] ?>"<?= $old('reported_project_id') === (string) $o['id'] ? ' selected' : '' ?>>Yes, in <?= $h($o['name']) ?></option><?php endforeach; ?>
    </select></div>
    <label><input type="checkbox" name="dismissed" value="1"<?= $old('dismissed') ? ' checked' : '' ?>> Dismiss this amount: it was not spent on an activity. It clears the project and is not counted as spending.</label>
    <div class="qactions"><button class="btn-ok">Record</button></div>
</form>
<?php endif; endif; ?>
<?php endif; ?>
<form method="POST" class="qcard" action="/finance/projects/view?id=<?= $id ?>&amp;tab=totals"><?= CSRF::getInputField() ?>
    <h3><?= $saved ? 'Correct the totals' : 'Record the totals' ?></h3>
    <div class="row">
        <div class="field"><label for="approved">Total approved (₹)</label><input type="text" inputmode="decimal" id="approved" name="approved" required value="<?= $value('approved', $saved || $t['approved'] ? $t['approved'] : null) ?>"></div>
        <div class="field"><label for="tds">TDS deducted (₹)</label><input type="text" inputmode="decimal" id="tds" name="tds" value="<?= $value('tds', $p['past_tds_paise'] ?? null) ?>"></div>
        <div class="field"><label for="interest">Bank interest (₹)</label><input type="text" inputmode="decimal" id="interest" name="interest" value="<?= $value('interest', $p['past_interest_paise'] ?? ($t['interest'] ?: null)) ?>"></div>
        <div class="field"><label for="spent">Total spent (₹)</label><input type="text" inputmode="decimal" id="spent" name="spent" required value="<?= $value('spent', $p['past_spent_paise'] ?? null) ?>"></div>
    </div>
    <div class="row">
        <div class="field"><label for="carried_in">Of the spent, from earlier underspend (₹)</label><input type="text" inputmode="decimal" id="carried_in" name="carried_in" value="<?= $value('carried_in', $p['past_carried_in_paise'] ?? null) ?>"></div>
        <div class="field"><label for="returned">Returned to IIIT-H (₹)</label><input type="text" inputmode="decimal" id="returned" name="returned" value="<?= $value('returned', $p['returned_paise'] ?? null) ?>"></div>
        <?php if ($crosses): ?>
        <div class="field"><label for="later_year">Of the spent, in <?= $h(substr($p['ends_on'], 0, 4)) ?> (₹)</label><input type="text" inputmode="decimal" id="later_year" name="later_year" value="<?= $value('later_year', $p['past_later_year_paise'] ?? null) ?>"></div>
        <?php endif; ?>
    </div>
    <p class="hint">Total approved is before TDS, and total spent leaves TDS out. Staff and communications paid on 1 January belong to the year before. Leave an amount empty if there is none.<?= $crosses ? ' If the later year is empty, spending is shared between the years by days.' : '' ?></p>
    <div class="qactions"><button class="btn-ok">Save</button></div>
</form>
<?php engage_footer(); ?>
