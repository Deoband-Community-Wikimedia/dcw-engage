<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../includes/member_session.php';
require_once __DIR__ . '/../../includes/member_support_helpers.php';   // ms_* helpers: CSRF, flash, double-click guard
require_once __DIR__ . '/../../models/AssetModel.php';

/**
 * DCW Engage - My gadgets (/member/gadgets). Signed-in members only.
 * Shows the gadget the member holds, its condition at handover, and the loan agreement they have to accept
 * before the loan starts. Everything is read by the Member ID from the session, never from the address.
 */
MemberSession::requireLogin();
$member = MemberSession::current();
$mid    = (string) $member['member_id'];
$model  = new AssetModel();
$self   = '/member/gadgets';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!ms_csrf_valid()) { ms_flash('error', 'Your session expired. Please try again.'); header('Location: ' . $self); exit; }
    if (!ms_submit_once()) { header('Location: ' . $self); exit; }
    if ((string) ($_POST['action'] ?? '') === 'ack') {
        if (empty($_POST['agree']) || empty($_POST['condition_ok'])) {
            ms_flash('error', 'Please tick both boxes to accept the agreement.');
        } else {
            $r = $model->acknowledge((int) ($_POST['loan_id'] ?? 0), $mid);
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Thank you. Your loan has started.' : $r['error']);
        }
    }
    header('Location: ' . $self); exit;
}

$loans = [];
try { $loans = $model->loansForMember($mid); } catch (Throwable $e) { app_log_ignored('member/gadgets.php', $e); }
$open = array_values(array_filter($loans, fn($l) => $l['status'] !== 'Returned'));
$past = array_values(array_filter($loans, fn($l) => $l['status'] === 'Returned'));

engage_header([
    'page'    => 'member-gadgets',
    'title'   => 'My gadgets',
    'heading' => 'My gadgets',
    'lead'    => 'Gadgets DCW has lent you, and their loan agreement.',
    'member'  => $member,
    'tools'   => engage_member_menu($member, ['current' => $self]),
    'back'    => ['My dashboard', '/member/dashboard'],
    'wide'    => true,
]);
echo ms_flash_html();
?>
<?php if (!$open && !$past): ?>
    <div class="empty-note">You do not hold a gadget. Gadgets are handed over by the DCW team; you will be emailed when one is recorded for you.</div>
<?php endif; ?>

<?php foreach ($open as $l): $waiting = $l['status'] === 'Awaiting acknowledgement'; ?>
    <section class="ms-card">
        <div class="panel-head">
            <h2><?= ms_e($l['make_model']) ?></h2>
            <p><?= ms_e($l['tag']) ?> · <?= ms_e(AssetModel::typeLabel($l['type'])) ?></p>
            <span class="pill" style="--tone: <?= $waiting ? 'var(--amber)' : 'var(--leaf-dark)' ?>;"><?= $waiting ? 'Waiting for your confirmation' : 'Active' ?></span>
        </div>
        <div class="pc-facts">
            <div><span>Handed over</span><?= ms_e(ms_date($l['issued_on'])) ?></div>
            <div><span>Due back</span><?= ms_e($l['due_back_on'] ? ms_date($l['due_back_on']) : '—') ?></div>
            <div><span>Condition at handover</span><?= ms_e($l['condition_at_issue']) ?></div>
            <div><span>Accessories</span><?= ms_e($l['accessories'] ?: '—') ?></div>
            <div class="pc-wide"><span>Purpose</span><?= ms_e($l['purpose'] ?: '—') ?></div>
        </div>

        <?php if ($waiting): ?>
            <h3>Loan agreement</h3>
            <div class="ga-agree-box"><?= asset_agreement_html() ?></div>
            <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
                <?= ms_csrf_field() ?>
                <input type="hidden" name="action" value="ack"><input type="hidden" name="loan_id" value="<?= (int) $l['id'] ?>">
                <label class="ms-check"><input type="checkbox" name="condition_ok" value="1" required><span>The condition and accessories above match what I received.</span></label>
                <label class="ms-check"><input type="checkbox" name="agree" value="1" required><span>I have read and accept the loan agreement.</span></label>
                <div class="ms-actions"><button type="submit" class="btn-ok">Accept and start my loan</button></div>
            </form>
        <?php else: ?>
            <p class="ms-meta">You accepted the agreement on <?= ms_e(ms_date($l['agreement_ack_at'], true)) ?>. DCW may ask you for a short usage report each quarter, and to hand the gadget back in person when it is recalled.</p>
        <?php endif; ?>
    </section>
<?php endforeach; ?>

<?php if ($past): ?>
    <section class="ms-card">
        <div class="panel-head"><h2>Earlier loans</h2></div>
        <div class="ms-scroll"><table class="ms-table"><thead><tr><th>Gadget</th><th>Handed over</th><th>Returned</th></tr></thead><tbody>
        <?php foreach ($past as $l): ?>
            <tr><td><?= ms_e($l['make_model']) ?><small class="ms-waiting"><?= ms_e($l['tag']) ?></small></td>
                <td><?= ms_e(ms_date($l['issued_on'])) ?></td><td><?= ms_e(ms_date($l['returned_at'])) ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
    </section>
<?php endif; ?>
<?php engage_footer(); ?>
