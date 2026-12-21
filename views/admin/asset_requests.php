<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../includes/member_support_helpers.php';   // ms_* helpers: CSRF, flash, double-click guard
require_once __DIR__ . '/../../models/AssetModel.php';

/**
 * DCW Engage - gadget borrow requests, staff side (/admin/asset-requests, and ?id=N for one request).
 * A member asks for one available gadget; staff approve, reject or ask a question. Approving does not hand anything
 * over: it tells the member the handover will be arranged, and the gadget page then offers "Record the handover".
 * Nobody decides their own request (AssetModel::staffDecide). The email to the member never contains the staff note.
 * Role check: support_reviewer or owner.
 */
requireRole(['support_reviewer', 'owner']);

$actor = strtolower(currentAdminIdentifier());
$model = new AssetModel();
$self  = '/admin/asset-requests';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int) ($_POST['id'] ?? 0);
    $back = $id > 0 ? $self . '?id=' . $id : $self;
    if (!ms_csrf_valid()) { ms_flash('error', 'Your session expired. Please try again.'); header('Location: ' . $back); exit; }
    if (!ms_submit_once()) { header('Location: ' . $back); exit; }   // double click: the first one already ran

    $r = $model->staffDecide($id, (string) ($_POST['decision'] ?? ''), (string) ($_POST['note'] ?? ''), $actor, !empty($_POST['override']));
    if ($r['ok']) {
        $msg = ['approve' => 'Request approved.', 'reject' => 'Request rejected.', 'info' => 'Your question was sent.'][$_POST['decision']] ?? 'Done.';
        ms_flash('ok', $msg . ($r['emailed'] ? ' The member has been emailed.' : ' The email could not be sent; they will see it when they sign in.'));
    } else {
        ms_flash('error', $r['error']);
    }
    header('Location: ' . $back); exit;
}

$id  = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$req = $id > 0 ? $model->getRequest($id) : null;
if ($id > 0 && !$req) { ms_flash('error', 'Request not found.'); header('Location: ' . $self); exit; }

$tone = fn(string $s) => ['Pending' => 'var(--primary)', 'Needs info' => 'var(--amber)', 'Approved' => 'var(--leaf-dark)', 'Issued' => 'var(--leaf-dark)',
                          'Rejected' => 'var(--accent)', 'Cancelled' => 'var(--slate)', 'Expired' => 'var(--slate)'][$s] ?? 'var(--slate)';
$pill = fn(string $s) => '<span class="pill" data-css="--tone: ' . ms_e($tone($s)) . ';">' . ms_e($s) . '</span>';
$who  = fn(array $r) => ms_e(($r['member_name'] ?? '') !== '' ? $r['member_name'] . ' (' . $r['member_id'] . ')' : $r['member_id']);

engage_header([
    'page'    => 'admin-assets',
    'title'   => $req ? $req['tracking_id'] : 'Borrow requests',
    'heading' => $req ? $req['make_model'] : 'Borrow requests',
    'lead'    => $req ? $req['tracking_id'] . ' · ' . AssetModel::typeLabel($req['type']) : 'Members asking to borrow a gadget. Oldest waiting first.',
    'wide'    => true,
    'back'    => $req ? ['Borrow requests', $self] : ['Gadgets', '/admin/assets'],
]);
echo ms_flash_html();

// ---------------------------------------------------------------- one request
if ($req):
    $msgs = $model->requestMessages($id);
    $el   = $model->memberEligibility((string) $req['member_id']);
    $open = in_array($req['status'], ['Pending', 'Needs info'], true);
    ?>
    <section class="sect">
        <div class="head-row"><p class="meta"><?= $pill($req['status']) ?> <a href="/admin/assets?id=<?= (int) $req['asset_id'] ?>">Open the gadget</a></p></div>
        <div class="fields">
            <div><span class="lab">Member</span><?= $who($req) ?></div>
            <div><span class="lab">Qualified as</span><?= ms_e($req['eligibility_basis']) ?></div>
            <div><span class="lab">Needed from</span><?= ms_e(ist_format($req['needed_from'])) ?></div>
            <div><span class="lab">Return by</span><?= ms_e(ist_format($req['expected_return'])) ?></div>
            <div><span class="lab">Asked on</span><?= ms_e(ist_datetime($req['created_at'])) ?></div>
            <div><span class="lab">Rules right now</span>
                <?php if ($el['basis']): ?><span class="tag ok">Meets: <?= ms_e($el['basis']) ?></span>
                <?php else: ?><span class="tag warn">Meets no borrowing rule</span><?php endif; ?>
                <?php foreach ($el['reasons'] as $why): ?><br><small><?= ms_e($why) ?></small><?php endforeach; ?></div>
        </div>
        <h3>What it is for</h3>
        <p class="qtext"><?= ms_e($req['purpose']) ?></p>

        <?php if ($msgs): ?>
            <h3>Conversation</h3>
            <div class="ms-thread">
            <?php foreach ($msgs as $m): ?>
                <div class="ms-msg<?= $m['sender'] === 'reviewer' ? ' mine' : '' ?>"><small><?= $m['sender'] === 'reviewer' ? 'Reviewer · ' . ms_e($m['author']) : 'Member' ?> · <?= ms_e(ist_datetime($m['created_at'])) ?></small><?= ms_e($m['body']) ?></div>
            <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if (!empty($req['decision_note'])): ?><p class="ms-meta">Decision note: <?= ms_e($req['decision_note']) ?><?= $req['decided_by'] ? ' (' . ms_e($req['decided_by']) . ')' : '' ?></p><?php endif; ?>
    </section>

    <?php if ($open): ?>
    <section class="sect">
        <h3>Decide</h3>
        <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
            <?= ms_csrf_field() ?>
            <input type="hidden" name="id" value="<?= (int) $id ?>">
            <label for="note">Note or question</label>
            <textarea id="note" name="note" rows="3" maxlength="1000"></textarea>
            <p class="ms-meta">Needed for Reject (the reason) and Ask a question. The member reads it when they sign in; the email does not repeat it.</p>
            <?php if ($el['basis'] === null && !$el['struck']): ?>
                <label class="ms-check"><input type="checkbox" name="override" value="1"><span>Approve anyway. I have checked this with the team.</span></label>
            <?php endif; ?>
            <div class="ms-actions">
                <button type="submit" name="decision" value="approve" class="btn-ok" data-confirm="Approve this request? The gadget stays reserved for the member until you record the handover.">Approve</button>
                <button type="submit" name="decision" value="info" class="btn-neutral">Ask a question</button>
                <button type="submit" name="decision" value="reject" class="btn-bad" data-confirm="Reject this request and free the gadget?">Reject</button>
            </div>
        </form>
    </section>
    <?php elseif ($req['status'] === 'Approved'): ?>
    <section class="sect">
        <h3>Next step</h3>
        <p>Arrange the handover with the member, then <a href="/admin/assets?id=<?= (int) $req['asset_id'] ?>">record it on the gadget page</a>. The member then confirms and accepts the agreement. An approved request expires after <?= (int) AssetModel::APPROVED_HANDOVER_DAYS ?> days without a handover.</p>
    </section>
    <?php endif; ?>
    <?php
    engage_footer();
    exit;
endif;

// ---------------------------------------------------------------- the list
$all  = !empty($_GET['all']);
$rows = $model->requestsList($all ? 'all' : 'open');
?>
    <section class="sect">
        <p class="ms-meta"><?= $all ? 'All requests.' : 'Open requests.' ?> <a href="<?= ms_e($self . ($all ? '' : '?all=1')) ?>"><?= $all ? 'Show open only' : 'Show all' ?></a></p>
        <?php if (!$rows): ?><div class="empty-note"><?= $all ? 'No requests yet.' : 'Nothing is waiting.' ?></div><?php else: ?>
        <div class="ms-scroll"><table class="ms-table"><thead><tr><th>Request</th><th>Gadget</th><th>Member</th><th>Needed from</th><th>Qualified as</th><th>Status</th></tr></thead><tbody>
        <?php foreach ($rows as $r): ?>
            <tr class="<?= $r['status'] === 'Pending' ? 'wait' : '' ?>">
                <td><a href="<?= ms_e($self . '?id=' . (int) $r['id']) ?>"><?= ms_e($r['tracking_id']) ?></a><small class="ms-waiting"><?= ms_e(ist_format($r['created_at'])) ?></small></td>
                <td><?= ms_e($r['make_model']) ?><small class="ms-waiting"><?= ms_e($r['tag']) ?></small></td>
                <td><?= $who($r) ?></td>
                <td><?= ms_e(ist_format($r['needed_from'])) ?></td>
                <td><?= ms_e($r['eligibility_basis']) ?></td>
                <td><?= $pill($r['status']) ?></td>
            </tr>
        <?php endforeach; ?></tbody></table></div>
        <?php endif; ?>
    </section>
<?php engage_footer(); ?>
