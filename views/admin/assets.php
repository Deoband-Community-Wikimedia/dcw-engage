<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/app_log.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../includes/member_support_helpers.php';   // ms_* helpers: CSRF, flash, double-click guard
require_once __DIR__ . '/../../models/AssetModel.php';

/**
 * DCW Engage - gadgets, staff side (/admin/assets).
 *   /admin/assets                 inventory (filter, add)
 *   /admin/assets?view=new        add a gadget
 *   /admin/assets?view=loans      loans (open, or all); tick members who have not accepted the agreement and remind them
 *   /admin/assets?id=N            one gadget: details, photos, issue, receive, recall (conversation with the holder,
 *                                 pickup by another member), remind to accept the agreement, status, history
 *
 * Role check: support_reviewer or owner (the same as Goodies and Email a member).
 * Serial numbers and costs are shown here only; the public register never gets them.
 * Staff names and emails are stored for the audit trail but a member only ever sees "the DCW team".
 */
requireRole(['support_reviewer', 'owner']);

$actor = strtolower(currentAdminIdentifier());
$model = new AssetModel();
$self  = '/admin/assets';

// ---------------------------------------------------------------- actions (POST, then redirect)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = (string) ($_POST['action'] ?? '');
    $id  = (int) ($_POST['id'] ?? 0);
    $back = $id > 0 ? $self . '?id=' . $id : $self;
    if ($act === 'bulk_remind') {   // comes from the Loans list: go back there, keeping its filters
        $back = $self . '?view=loans' . (!empty($_POST['all']) ? '&all=1' : '') . (!empty($_POST['waiting']) ? '&waiting=1' : '');
    }

    if (empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        ms_flash('error', 'That upload was too large for the server. Try fewer or smaller pictures.');
        header('Location: ' . $back); exit;
    }
    if (!ms_csrf_valid()) { ms_flash('error', 'Your session expired. Please try again.'); header('Location: ' . $back); exit; }
    if (!ms_submit_once()) { header('Location: ' . $back); exit; }   // double click: the first one already ran

    switch ($act) {
        case 'create':
            $r = $model->createAsset($_POST, $actor);
            if ($r['ok']) { ms_flash('ok', 'Added ' . $r['tag'] . '. Now add photos and, when it is ready, make it public.'); header('Location: ' . $self . '?id=' . $r['id']); exit; }
            $_SESSION['asset_form'] = array_intersect_key($_POST, array_flip(['type', 'make_model', 'serial_no', 'acquired_on', 'cost', 'funding', 'notes', 'condition_now', 'visibility', 'tag_override']));
            ms_flash('error', $r['error']);
            header('Location: ' . $self . '?view=new'); exit;

        case 'update':
            $r = $model->updateAsset($id, $_POST, $actor);
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Details saved.' : $r['error']);
            break;

        case 'photos':
            $asset = $model->get($id);
            if (!$asset) { ms_flash('error', 'That gadget no longer exists.'); header('Location: ' . $self); exit; }
            $res = AssetImages::process($asset['images'], $_POST, $_FILES['img_new'] ?? []);
            if ($res['ok']) {
                $model->setImages($id, $res['images'], $actor);
                AssetImages::remove($res['drop']);
                ms_flash('ok', 'Photos saved.');
            } else {
                ms_flash('error', $res['error']);
            }
            break;

        case 'status':
            $r = $model->setStatus($id, (string) ($_POST['to'] ?? ''), (string) ($_POST['note'] ?? ''), $actor);
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Status changed.' : $r['error']);
            break;

        case 'issue':
            $r = $model->issue($id, $_POST, $actor, !empty($_POST['override']));
            if ($r['ok']) {
                $msg = 'Handover recorded.';
                if (!empty($_POST['holder_member_id'])) {
                    $msg .= $r['emailed'] ? ' The member has been emailed to confirm and accept the agreement.'
                                          : ' The email could not be sent; ask the member to open My gadgets after signing in.';
                }
                ms_flash('ok', $msg);
            } else {
                ms_flash('error', $r['error']);
            }
            break;

        case 'remind_ack':   // one member who has not accepted the agreement yet
            $r = $model->remindToAcknowledge((int) ($_POST['loan_id'] ?? 0), $actor);
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Reminder sent. The member has been emailed.' : $r['error']);
            break;

        case 'bulk_remind':   // several members, ticked on the Loans list
            $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])))));
            if (!$ids) { ms_flash('error', 'Tick at least one loan first.'); break; }
            if (count($ids) > AssetModel::ACK_REMIND_BULK_MAX) {
                ms_flash('error', 'Please remind at most ' . AssetModel::ACK_REMIND_BULK_MAX . ' members at a time.');
                break;
            }
            @set_time_limit(300);   // each reminder sends an email
            $res = $model->remindManyToAcknowledge($ids, $actor);
            ms_flash($res['done'] ? 'ok' : 'error',
                $res['done'] . ' reminder' . ($res['done'] === 1 ? '' : 's') . ' sent.' . ($res['skipped'] ? ' ' . count($res['skipped']) . ' skipped.' : ''));
            if ($res['skipped']) $_SESSION['asset_bulk_skipped'] = $res['skipped'];
            break;

        case 'recall':
            $r = $model->recall((int) ($_POST['loan_id'] ?? 0), (string) ($_POST['reason'] ?? ''), (string) ($_POST['due_on'] ?? ''), (string) ($_POST['note'] ?? ''), $actor);
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Recall started.' . ($r['emailed'] ? ' The member has been emailed.' : '') : $r['error']);
            break;

        case 'recall_reply':
            $r = $model->staffRecallMessage((int) ($_POST['loan_id'] ?? 0), (string) ($_POST['body'] ?? ''), $actor);
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Reply sent.' . (!empty($r['emailed']) ? ' The members have been sent a generic "new message" email (no text, no name).' : '') : $r['error']);
            break;

        case 'recall_note':   // staff-only: never shown to the holder or the collector
            $r = $model->staffRecallNote((int) ($_POST['loan_id'] ?? 0), (string) ($_POST['body'] ?? ''), $actor);
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Internal note saved. Only the DCW team can see it.' : $r['error']);
            break;

        case 'hide_message':
            $r = $model->hideMessage((int) ($_POST['message_id'] ?? 0), $actor);
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Message hidden from the members.' : $r['error']);
            break;

        case 'pickup':
            $r = $model->assignPickup((int) ($_POST['loan_id'] ?? 0), (string) ($_POST['picker_member_id'] ?? ''), (string) ($_POST['note'] ?? ''), $actor, !empty($_POST['override']));
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Collector asked.' . (!empty($r['emailed']) ? ' They have been emailed.' : ' The email could not be sent; tell them directly.') : $r['error']);
            break;

        case 'remind_holder':
            $r = $model->remindHolder((int) ($_POST['loan_id'] ?? 0), $actor);
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'The holder has been sent a reminder.' : $r['error']);
            break;

        case 'default_confirm':
            $r = $model->confirmDefault((int) ($_POST['loan_id'] ?? 0), $actor, (string) ($_POST['reason'] ?? ''));
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Default recorded on the member\'s profile. New loans are on hold.' . (empty($r['emailed']) ? ' The email could not be sent; tell them directly.' : ' The member has been emailed.') : $r['error']);
            break;

        case 'default_dismiss':
            $r = $model->dismissDefault((int) ($_POST['loan_id'] ?? 0), $actor, (string) ($_POST['reason'] ?? ''));
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Flag dismissed. Nothing was recorded against the member.' : $r['error']);
            break;

        case 'default_clear':
            $r = $model->clearDefault((int) ($_POST['loan_id'] ?? 0), $actor, (string) ($_POST['reason'] ?? ''));
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Default lifted.' . (empty($r['emailed']) ? ' The email could not be sent; tell them directly.' : ' The member has been emailed.') : $r['error']);
            break;

        case 'reverse_collection':
            $r = $model->reverseCollection((int) ($_POST['loan_id'] ?? 0), $actor);
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Collection reversed. The gadget is shown as with the holder again.' : $r['error']);
            break;

        case 'pickup_clear':
            $r = $model->clearPickup((int) ($_POST['loan_id'] ?? 0), $actor);
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Pickup cleared.' : $r['error']);
            break;

        case 'cancel_recall':
            $r = $model->cancelRecall((int) ($_POST['loan_id'] ?? 0), $actor);
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Recall cancelled.' : $r['error']);
            break;

        case 'lost':
            $r = $model->markLost((int) ($_POST['loan_id'] ?? 0), (string) ($_POST['note'] ?? ''), $actor);
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Recorded as lost. The gadget is off the public register.' : $r['error']);
            break;

        case 'receive':
            $r = $model->receive((int) ($_POST['loan_id'] ?? 0), $_POST, $actor);
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Return recorded.' . ($r['emailed'] ? ' The member has been emailed.' : '') : $r['error']);
            break;
    }
    header('Location: ' . $back); exit;
}

// ---------------------------------------------------------------- helpers
$view  = (string) ($_GET['view'] ?? '');
$id    = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$tone  = fn(string $s) => ['In stock' => 'var(--leaf-dark)', 'Reserved' => 'var(--amber)', 'Issued' => 'var(--primary)',
                           'Return requested' => 'var(--amber)', 'Under repair' => 'var(--amber)', 'Retired' => 'var(--slate)', 'Lost' => 'var(--accent)'][$s] ?? 'var(--slate)';
$pill  = fn(string $s) => '<span class="pill" style="--tone: ' . ms_e($tone($s)) . ';">' . ms_e($s) . '</span>';
$opts  = function (array $list, string $sel) { $o = ''; foreach ($list as $v) $o .= '<option value="' . ms_e($v) . '"' . ($v === $sel ? ' selected' : '') . '>' . ms_e($v) . '</option>'; return $o; };
$rupees = fn($p) => $p === null || $p === '' ? '' : rtrim(rtrim(number_format(((int) $p) / 100, 2, '.', ''), '0'), '.');
$holder = function (array $r): string {
    if (($r['holder_type'] ?? '') === 'member') {
        $h = ms_e(($r['holder_name'] ?? '') !== '' ? $r['holder_name'] . ' (' . $r['holder_member_id'] . ')' : $r['holder_member_id']);
        $ds = $r['default_status'] ?? ($r['default']['status'] ?? null);
        if ($ds === 'Defaulted') $h .= '<small class="ms-waiting"><span class="tag bad">In default</span></small>';
        elseif ($ds === 'Flagged') $h .= '<small class="ms-waiting"><span class="tag bad">Default flagged: decide</span></small>';
        if (!empty($r['custodian_member_id']) && ($r['status'] ?? '') !== 'Returned') {
            $h .= '<small class="ms-waiting">Now with the collector: ' . ms_e(($r['custodian_name'] ?? '') !== '' ? $r['custodian_name'] . ' (' . $r['custodian_member_id'] . ')' : $r['custodian_member_id']) . '</small>';
        }
        return $h;
    }
    if (($r['holder_type'] ?? '') === 'team') return ms_e($r['holder_email']) . ' <span class="ms-tag">Team</span>';
    return '—';
};

$asset = ($id > 0) ? $model->get($id) : null;
if ($id > 0 && !$asset) { ms_flash('error', 'Gadget not found.'); header('Location: ' . $self); exit; }

$title = $asset ? $asset['tag'] : ($view === 'new' ? 'Add a gadget' : ($view === 'loans' ? 'Loans' : 'Gadgets'));
engage_header([
    'page'    => 'admin-assets',
    'title'   => $title,
    'heading' => $asset ? $asset['make_model'] : $title,
    'lead'    => $asset ? $asset['tag'] . ' · ' . AssetModel::typeLabel($asset['type'])
                        : 'Everything DCW holds: who has it, in what condition, and what is on the public register.',
    'wide'    => true,
    'back'    => $asset || $view !== '' ? ['Gadgets', $self] : ['Workspace', '/admin/dashboard'],
]);
echo ms_flash_html();

// Members skipped by the last bulk reminder, shown once.
$bulkSkipped = $_SESSION['asset_bulk_skipped'] ?? null;
unset($_SESSION['asset_bulk_skipped']);
if ($bulkSkipped): ?>
    <div class="pc-banner wait"><strong>Skipped</strong><ul><?php foreach ($bulkSkipped as $s): ?><li><?= ms_e($s) ?></li><?php endforeach; ?></ul></div>
<?php endif;

// ---------------------------------------------------------------- one gadget
if ($asset):
    $loan    = $model->openLoan($id);
    $history = $model->events($id);
    $pickId  = strtoupper(trim((string) ($_GET['member'] ?? '')));
    $q       = trim((string) ($_GET['q'] ?? ''));
    $results = ($asset['status'] === 'In stock' && mb_strlen($q) >= 2) ? (new MemberMessageModel())->search($q) : [];
    $pick    = null; $pickElig = null;
    if ($asset['status'] === 'In stock' && MemberMessageModel::isMemberId($pickId)) {
        $pick = (new MemberMessageModel())->recipientFor($pickId);
        if ($pick) $pickElig = $model->memberEligibility($pickId);
    }
    $visLabel = $asset['visibility'] === 'public' ? 'Public' : 'Hidden';
    ?>
    <section class="sect">
        <div class="head-row">
            <p class="meta"><?= $pill($asset['status']) ?> <span class="ms-tag"><?= ms_e($asset['condition_now']) ?></span>
                <span class="ms-tag"><?= ms_e($visLabel) ?> on the public register</span>
                <?php if ($asset['visibility'] === 'public' && in_array($asset['status'], ['Retired', 'Lost'], true) === false): ?>
                    <a href="/asset_register/<?= ms_e(rawurlencode($asset['tag'])) ?>" target="_blank" rel="noopener">View public page</a><?php endif; ?></p>
        </div>
    </section>

    <?php if ($loan): ?>
    <section class="sect">
        <h3>On loan</h3>
        <div class="fields">
            <div><label>Holder</label><?= $holder($loan) ?><?= !empty($loan['exempt']) ? ' <span class="tag ok">Owner: exempt from reports</span>' : '' ?></div>
            <div><label>Status</label><?= ms_e($loan['status']) ?></div>
            <div><label>Handed over</label><?= ms_e(ms_date($loan['issued_on'])) ?> by <?= ms_e($loan['handover_by']) ?></div>
            <div><label>Due back</label><?= ms_e($loan['due_back_on'] ? ms_date($loan['due_back_on']) : '—') ?></div>
            <div><label>Condition at handover</label><?= ms_e($loan['condition_at_issue']) ?></div>
            <div><label>Accessories</label><?= ms_e($loan['accessories'] ?: '—') ?></div>
            <div><label>Agreement</label><?= $loan['agreement_ack_at'] ? 'Accepted ' . ms_e(ms_date($loan['agreement_ack_at'], true)) . ' (v' . (int) $loan['agreement_version'] . ')' : ($loan['holder_type'] === 'team' ? 'Not needed (team account)' : 'Waiting for the member') ?></div>
            <div><label>Purpose</label><?= ms_e($loan['purpose'] ?: '—') ?></div>
        </div>
        <?php if ($loan['status'] === 'Awaiting acknowledgement' && $loan['holder_type'] === 'member'):
            $lastRem = $model->lastAckReminders([(int) $loan['id']])[(int) $loan['id']] ?? null; ?>
            <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
                <?= ms_csrf_field() ?>
                <input type="hidden" name="action" value="remind_ack"><input type="hidden" name="id" value="<?= (int) $id ?>"><input type="hidden" name="loan_id" value="<?= (int) $loan['id'] ?>">
                <p class="ms-meta">The member has not accepted the loan agreement yet, so the loan has not started.
                    <?= $lastRem ? 'Last reminded ' . ms_e(ms_date($lastRem, true)) . '.' : 'No reminder sent yet.' ?></p>
                <div class="ms-actions"><button type="submit" class="btn-neutral" onclick="return confirm('Email the member a reminder to accept the agreement?');">Send a reminder</button></div>
            </form>
        <?php endif; ?>
        <?php $todayIst = (new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d'); ?>
        <?php if (!empty($loan['default'])): $df = $loan['default']; ?>
            <h3 id="default">Default</h3>
            <?php if ($df['status'] === 'Flagged'): ?>
                <div class="pc-banner bad"><strong>Flagged for a default.</strong> The recall is more than <?= (int) AssetModel::DEFAULT_AFTER_DAYS ?> days past its date and the gadget is still with the holder. Check the messages below (has the holder replied? is a handover arranged?), then decide. Nothing is recorded until you confirm.</div>
                <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
                    <?= ms_csrf_field() ?>
                    <input type="hidden" name="id" value="<?= (int) $id ?>"><input type="hidden" name="loan_id" value="<?= (int) $loan['id'] ?>">
                    <label for="dfr">Reason (kept on the member&rsquo;s profile, not shown to them)</label>
                    <textarea id="dfr" name="reason" rows="2" maxlength="500" required></textarea>
                    <div class="ms-actions">
                        <button type="submit" name="action" value="default_confirm" class="btn-ok" onclick="return confirm('Record this default? The member is emailed, cannot borrow other gadgets, and it stays until you lift it.');">Confirm default</button>
                        <button type="submit" name="action" value="default_dismiss" class="btn-neutral" onclick="return confirm('Dismiss the flag? Nothing is recorded against the member.');">Dismiss</button>
                    </div>
                </form>
            <?php elseif ($df['status'] === 'Defaulted'): ?>
                <div class="pc-banner bad"><strong>In default</strong> since <?= ms_e(ms_date($df['decided_at'], true)) ?>, confirmed by <?= ms_e($df['decided_by']) ?>. Reason: <?= ms_e($df['reason']) ?>.
                    The member cannot request, be issued or collect a gadget. Returning the gadget does not lift it<?= $loan['status'] === 'Returned' ? ' (it has been returned)' : ' (it is still out)' ?>.</div>
                <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
                    <?= ms_csrf_field() ?>
                    <input type="hidden" name="action" value="default_clear"><input type="hidden" name="id" value="<?= (int) $id ?>"><input type="hidden" name="loan_id" value="<?= (int) $loan['id'] ?>">
                    <label for="dfc">Lift the default: what did the member tell DCW Support?</label>
                    <textarea id="dfc" name="reason" rows="2" maxlength="500" required></textarea>
                    <div class="ms-actions"><button type="submit" class="btn-neutral" onclick="return confirm('Lift this default? The member is emailed and can borrow gadgets again.');">Lift the default</button></div>
                </form>
            <?php else: ?>
                <p class="ms-meta"><?= $df['status'] === 'Cleared'
                    ? 'A default was recorded and lifted ' . ms_e(ms_date($df['cleared_at'], true)) . ' by ' . ms_e($df['cleared_by']) . '. ' . ms_e($df['clear_note'])
                    : 'A flag was dismissed ' . ms_e(ms_date($df['decided_at'], true)) . ' by ' . ms_e($df['decided_by']) . '. ' . ms_e($df['reason']) ?></p>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($loan['recall_requested_at']): $rlate = $loan['recall_due_on'] && $loan['recall_due_on'] < $todayIst; ?>
            <div class="pc-banner <?= $rlate ? 'bad' : 'wait' ?>">
                <strong>Recall requested</strong> on <?= ms_e(ms_date($loan['recall_requested_at'])) ?> by <?= ms_e($loan['recall_requested_by']) ?>.
                Reason: <?= ms_e(AssetModel::RECALL_REASONS[$loan['recall_reason']] ?? $loan['recall_reason']) ?>.
                Due back <?= ms_e(ms_date($loan['recall_due_on'])) ?><?= $rlate ? ' (overdue)' : '' ?>.

            </div>
            <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
                <?= ms_csrf_field() ?>
                <input type="hidden" name="action" value="cancel_recall"><input type="hidden" name="id" value="<?= (int) $id ?>"><input type="hidden" name="loan_id" value="<?= (int) $loan['id'] ?>">
                <div class="ms-actions"><button type="submit" class="btn-neutral" onclick="return confirm('Cancel this recall? The gadget goes back to Issued.');">Cancel the recall</button></div>
            </form>
            <?php if ($rlate && $loan['holder_type'] === 'member' && empty($loan['custodian_member_id'])): ?>
                <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
                    <?= ms_csrf_field() ?>
                    <input type="hidden" name="action" value="remind_holder"><input type="hidden" name="id" value="<?= (int) $id ?>"><input type="hidden" name="loan_id" value="<?= (int) $loan['id'] ?>">
                    <p class="ms-meta">The recall is overdue. A reminder is emailed to the holder (no more than one every 24 hours) and noted in the thread.<?= (int) $loan['agreement_version'] >= AssetModel::DEFAULT_MIN_AGREEMENT ? ' It includes the default warning.' : ' This loan is under an older agreement, so it carries no default warning and cannot be flagged as a default.' ?></p>
                    <div class="ms-actions"><button type="submit" class="btn-ok" onclick="return confirm('Email the holder a reminder now?');">Remind the holder</button></div>
                </form>
            <?php endif; ?>
            <?php if ($loan['holder_type'] === 'member'):
                $thread = $model->thread((int) $loan['id'], 'staff');
                $pk = $loan['pickup']; $lp = $loan['last_pickup'];
                $pq = trim((string) ($_GET['pq'] ?? '')); $pickId = strtoupper(trim((string) ($_GET['picker'] ?? '')));
                $presults = mb_strlen($pq) >= 2 ? (new MemberMessageModel())->search($pq) : []; ?>
                <h3 id="pickup">Messages</h3>
                <p class="ms-meta">One thread for the holder<?= $pk ? ', the collector' : '' ?> and the DCW team. Members see every staff message as &ldquo;DCW team&rdquo;; your name is kept for the audit trail only. Internal notes are never shown to them. Chats are deleted 30 days after the recall closes.</p>
                <?php if (!$thread): ?><p class="ms-meta">No messages yet.</p><?php endif; ?>
                <?php foreach ($thread as $m): ?>
                    <div class="ms-msg<?= $m['sender'] === 'staff' ? ($m['internal'] ? ' note' : ' mine') : ($m['sender'] === 'system' ? ' sys' : ($m['sender'] === 'picker' ? ' picker' : '')) ?><?= $m['hidden'] ? ' hidden' : '' ?>"><small>
                        <?php if ($m['sender'] === 'staff'): ?>DCW team · <?= ms_e($m['author']) ?> <?= $m['internal'] ? '<span class="ms-tag note">Internal note</span>' : '(you and colleagues only)' ?>
                        <?php elseif ($m['sender'] === 'system'): ?>System
                        <?php else: ?><?= $m['sender'] === 'picker' ? 'Collector' : 'Holder' ?>: <?= ms_e($m['name']) ?> (<?= ms_e($m['author']) ?>)<?php endif; ?>
                        · <?= ms_e(ms_date($m['created_at'], true)) ?><?= $m['hidden'] ? ' <span class="ms-tag mute">Hidden from members</span>' : '' ?></small><?= ms_e($m['body']) ?>
                        <?php if (!$m['hidden'] && in_array($m['sender'], ['holder', 'picker'], true)): ?>
                            <form method="post" action="<?= ms_e($self) ?>" style="display:inline">
                                <?= ms_csrf_field() ?>
                                <input type="hidden" name="action" value="hide_message"><input type="hidden" name="id" value="<?= (int) $id ?>"><input type="hidden" name="message_id" value="<?= (int) $m['id'] ?>">
                                <button type="submit" class="btn-neutral" onclick="return confirm('Hide this message from the members? You will still see it.');">Hide</button>
                            </form>
                        <?php endif; ?></div>
                <?php endforeach; ?>
                <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
                    <?= ms_csrf_field() ?>
                    <input type="hidden" name="action" value="recall_reply"><input type="hidden" name="id" value="<?= (int) $id ?>"><input type="hidden" name="loan_id" value="<?= (int) $loan['id'] ?>">
                    <label for="rrb">Reply to the members</label>
                    <textarea id="rrb" name="body" rows="3" maxlength="1000" required></textarea>
                    <div class="ms-actions"><button type="submit" class="btn-ok">Send reply</button></div>
                </form>
                <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
                    <?= ms_csrf_field() ?>
                    <input type="hidden" name="action" value="recall_note"><input type="hidden" name="id" value="<?= (int) $id ?>"><input type="hidden" name="loan_id" value="<?= (int) $loan['id'] ?>">
                    <label for="rnb">Internal note (staff only)</label>
                    <textarea id="rnb" name="body" rows="2" maxlength="1000" required></textarea>
                    <div class="ms-actions"><button type="submit" class="btn-neutral">Save internal note</button></div>
                </form>

                <h3>Pickup</h3>
                <?php if ($pk): $col = $pk['status'] === 'Collected'; ?>
                    <p>Collector: <strong><?= ms_e($loan['picker_name'] !== '' ? $loan['picker_name'] : $loan['picker_member_id']) ?></strong> (<?= ms_e($loan['picker_member_id']) ?>)
                        <span class="pill" style="--tone: <?= $col ? 'var(--leaf-dark)' : 'var(--amber)' ?>;"><?= ms_e($pk['status']) ?></span>.
                        <?= ms_e($loan['pickup_note']) ?>
                        <?= !empty($pk['handed_over_at']) ? '<br>The holder says they handed it over.' : '' ?></p>
                    <?php if ($col): ?>
                        <p class="ms-meta">The collector has the gadget. Use &ldquo;Record the return&rdquo; below when they hand it to DCW. If they tapped &ldquo;collected&rdquo; by mistake, you can reverse it until DCW receives it.</p>
                        <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
                            <?= ms_csrf_field() ?>
                            <input type="hidden" name="action" value="reverse_collection"><input type="hidden" name="id" value="<?= (int) $id ?>"><input type="hidden" name="loan_id" value="<?= (int) $loan['id'] ?>">
                            <div class="ms-actions"><button type="submit" class="btn-neutral" onclick="return confirm('Reverse the collection? The gadget will be shown as still with the holder.');">Reverse the collection</button></div>
                        </form>
                    <?php else: ?>
                        <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
                            <?= ms_csrf_field() ?>
                            <input type="hidden" name="action" value="pickup_clear"><input type="hidden" name="id" value="<?= (int) $id ?>"><input type="hidden" name="loan_id" value="<?= (int) $loan['id'] ?>">
                            <div class="ms-actions"><button type="submit" class="btn-neutral" onclick="return confirm('Clear the pickup? The collector will be told, and a new collector will not see these messages.');">Clear the pickup</button></div>
                        </form>
                    <?php endif; ?>
                <?php else: ?>
                    <?php if ($lp && $lp['status'] === 'Declined'): ?>
                        <div class="pc-banner bad"><strong>Collector declined.</strong> <?= ms_e($loan['last_pickup_name'] !== '' ? $loan['last_pickup_name'] : $lp['picker_member_id']) ?> said no<?= !empty($lp['decline_note']) ? ': ' . ms_e($lp['decline_note']) : '' ?>. Please choose someone else. A new collector will not see the earlier messages.</div>
                    <?php endif; ?>
                    <p class="ms-meta">Ask another member to collect it. They see the holder&rsquo;s display name, the gadget, the due date and your note, never an email address or the purpose of the loan. The holder and collector coordinate in the thread above.</p>
                    <form method="get" action="<?= ms_e($self) ?>#pickup" class="ms-form ms-filters" role="search">
                        <input type="hidden" name="id" value="<?= (int) $id ?>">
                        <input type="search" name="pq" value="<?= ms_e($pq) ?>" maxlength="100" placeholder="Find the collector by name, Member ID or username" aria-label="Find a member">
                        <button type="submit" class="btn-neutral">Search</button>
                    </form>
                    <?php if ($presults): ?>
                        <div class="ms-scroll"><table class="ms-table"><thead><tr><th>Name</th><th>Member ID</th><th></th></tr></thead><tbody>
                        <?php foreach ($presults as $pr): ?>
                            <tr><td><?= ms_e($pr['name']) ?></td><td><?= ms_e($pr['member_id']) ?></td>
                                <td><?= $pr['struck'] ? '<span class="pill" style="--tone: var(--accent);">Struck off</span>' : '<a href="' . ms_e($self . '?id=' . $id . '&picker=' . rawurlencode($pr['member_id']) . '&pq=' . rawurlencode($pq)) . '#pickup">Use &rarr;</a>' ?></td></tr>
                        <?php endforeach; ?></tbody></table></div>
                    <?php endif; ?>
                    <form method="post" action="<?= ms_e($self) ?>" class="ms-form" autocomplete="off">
                        <?= ms_csrf_field() ?>
                        <input type="hidden" name="action" value="pickup"><input type="hidden" name="id" value="<?= (int) $id ?>"><input type="hidden" name="loan_id" value="<?= (int) $loan['id'] ?>">
                        <div class="fields"><div><label for="pkm">Collector&rsquo;s Member ID</label><input type="text" id="pkm" name="picker_member_id" value="<?= ms_e($pickId) ?>" maxlength="9" placeholder="A48213977" required></div></div>
                        <label for="pkn">When and where</label>
                        <textarea id="pkn" name="note" rows="2" maxlength="300" required placeholder="For example: at the next Mehfil-e-Wiki"></textarea>
                        <label class="ms-check"><input type="checkbox" name="override" value="1"><span>Assign anyway if this member already has another pickup in progress.</span></label>
                        <div class="ms-actions"><button type="submit" class="btn-ok" onclick="return confirm('Ask this member to collect it?');">Ask this member</button></div>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        <?php elseif ($loan['status'] === 'Active'): ?>
            <details class="edit">
                <summary>Recall this gadget</summary>
                <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
                    <?= ms_csrf_field() ?>
                    <input type="hidden" name="action" value="recall"><input type="hidden" name="id" value="<?= (int) $id ?>"><input type="hidden" name="loan_id" value="<?= (int) $loan['id'] ?>">
                    <div class="fields">
                        <div><label for="rr">Reason</label><select id="rr" name="reason" required><option value="">Choose…</option><?php foreach (AssetModel::RECALL_REASONS as $k => $lab): ?><option value="<?= ms_e($k) ?>"><?= ms_e($lab) ?></option><?php endforeach; ?></select></div>
                        <div><label for="rd">Return by</label><input type="date" id="rd" name="due_on" min="<?= ms_e($todayIst) ?>"><span class="hint">Blank = <?= (int) AssetModel::RECALL_DEFAULT_DAYS ?> days from today.</span></div>
                    </div>
                    <label for="rno">Note for the record (optional)</label>
                    <textarea id="rno" name="note" rows="2" maxlength="500"></textarea>
                    <p class="ms-meta">The member is emailed and sees a notice in My gadgets. They are reminded 2 days before, 1 day after and 7 days after the date; at 7 days the owners are told too.</p>
                    <div class="ms-actions"><button type="submit" class="btn-bad" onclick="return confirm('Ask for this gadget back?');">Start the recall</button></div>
                </form>
            </details>
        <?php endif; ?>

        <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
            <?= ms_csrf_field() ?>
            <input type="hidden" name="action" value="receive"><input type="hidden" name="id" value="<?= (int) $id ?>"><input type="hidden" name="loan_id" value="<?= (int) $loan['id'] ?>">
            <h3>Record the return</h3>
            <p class="ms-meta">Laptops and other gadgets are returned in person. Record what you received, and compare it with the condition at handover above.<?= !empty($loan['custodian_member_id']) ? ' This is received from the collector (' . ms_e($loan['custodian_name'] !== '' ? $loan['custodian_name'] : $loan['custodian_member_id']) . '), not the holder.' : '' ?></p>
            <div class="fields">
                <div><label for="cr">Condition on return</label><select id="cr" name="condition_at_return"><?= $opts(AssetModel::CONDITIONS, $loan['condition_at_issue']) ?></select></div>
                <div><label for="oc">Then</label><select id="oc" name="outcome"><?= $opts(['In stock', 'Under repair', 'Retired'], 'In stock') ?></select></div>
            </div>
            <label for="rn">Note (optional)</label>
            <textarea id="rn" name="note" rows="3" maxlength="1000"></textarea>
            <div class="ms-actions"><button type="submit" class="btn-ok" onclick="return confirm('Record this gadget as received?');">Record return</button></div>
        </form>
        <details class="edit">
            <summary>Lost or not returned</summary>
            <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
                <?= ms_csrf_field() ?>
                <input type="hidden" name="action" value="lost"><input type="hidden" name="id" value="<?= (int) $id ?>"><input type="hidden" name="loan_id" value="<?= (int) $loan['id'] ?>">
                <label for="ln">What happened?</label>
                <textarea id="ln" name="note" rows="3" maxlength="1000" required></textarea>
                <p class="ms-meta">This closes the loan and marks the gadget Lost. It leaves the public register.</p>
                <div class="ms-actions"><button type="submit" class="btn-bad" onclick="return confirm('Mark this gadget as lost and close the loan?');">Mark as lost</button></div>
            </form>
        </details>
    </section>
    <?php endif; ?>

    <?php $resv = $asset['status'] === 'Reserved' ? $model->requestForAsset($id) : null; ?>
    <?php if ($resv): ?>
    <section class="sect">
        <h3>Reserved for a borrow request</h3>
        <p><?= ms_e($resv['member_name'] !== '' ? $resv['member_name'] . ' (' . $resv['member_id'] . ')' : $resv['member_id']) ?> ·
            <a href="/admin/asset-requests?id=<?= (int) $resv['id'] ?>"><?= ms_e($resv['tracking_id']) ?></a> · <?= ms_e($resv['status']) ?></p>
        <?php if ($resv['status'] !== 'Approved'): ?>
            <p class="ms-meta">Decide the request first (approve, ask a question or reject). A rejected request frees the gadget.</p>
        <?php else: ?>
            <p class="ms-meta">Approved. Hand the gadget over in person, then record it here. The member then confirms and accepts the loan agreement.</p>
            <form method="post" action="<?= ms_e($self) ?>" class="ms-form" autocomplete="off">
                <?= ms_csrf_field() ?>
                <input type="hidden" name="action" value="issue"><input type="hidden" name="id" value="<?= (int) $id ?>">
                <input type="hidden" name="request_id" value="<?= (int) $resv['id'] ?>"><input type="hidden" name="holder_member_id" value="<?= ms_e($resv['member_id']) ?>">
                <div class="fields">
                    <div><label for="rci">Condition at handover</label><select id="rci" name="condition_at_issue"><?= $opts(AssetModel::CONDITIONS, $asset['condition_now']) ?></select></div>
                    <div><label for="rdb">Due back</label><input type="date" id="rdb" name="due_back_on" value="<?= ms_e($resv['expected_return']) ?>"></div>
                </div>
                <label for="rpu">What is it for?</label>
                <textarea id="rpu" name="purpose" rows="2" maxlength="1000" required><?= ms_e($resv['purpose']) ?></textarea>
                <label for="rac">Accessories handed over (optional)</label>
                <input type="text" id="rac" name="accessories" maxlength="500" placeholder="Charger, bag, mouse">
                <div class="ms-actions"><button type="submit" class="btn-ok" onclick="return confirm('Record this handover now?');">Record handover</button></div>
            </form>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($asset['status'] === 'In stock'): ?>
    <section class="sect">
        <h3>Issue to a holder</h3>
        <p class="ms-meta">Record the handover. A member then signs in, confirms the condition and accepts the loan agreement, and the loan starts. A team account is active straight away.</p>
        <form method="get" action="<?= ms_e($self) ?>" class="ms-form ms-filters" role="search">
            <input type="hidden" name="id" value="<?= (int) $id ?>">
            <input type="search" name="q" value="<?= ms_e($q) ?>" maxlength="100" placeholder="Find a member by name, Member ID or username" aria-label="Find a member">
            <button type="submit" class="btn-neutral">Search</button>
        </form>
        <?php if ($results): ?>
            <div class="ms-scroll"><table class="ms-table"><thead><tr><th>Name</th><th>Member ID</th><th>Membership</th><th></th></tr></thead><tbody>
            <?php foreach ($results as $p): ?>
                <tr><td><?= ms_e($p['name']) ?></td><td><?= ms_e($p['member_id']) ?></td>
                    <td><?= $p['struck'] ? '<span class="pill" style="--tone: var(--accent);">Struck off</span>' : ($p['active'] ? 'Active' : 'Expired') ?></td>
                    <td><?= $p['struck'] ? '' : '<a href="' . ms_e($self . '?id=' . $id . '&member=' . rawurlencode($p['member_id']) . '&q=' . rawurlencode($q)) . '">Use &rarr;</a>' ?></td></tr>
            <?php endforeach; ?></tbody></table></div>
        <?php elseif ($q !== '' && mb_strlen($q) >= 2): ?><div class="empty-note">No member matches &ldquo;<?= ms_e($q) ?>&rdquo;.</div><?php endif; ?>

        <?php if ($pick && $pickElig): ?>
            <p class="ms-meta"><strong><?= ms_e($pick['name']) ?></strong> (<?= ms_e($pick['member_id']) ?>):
                <?php if ($pickElig['basis']): ?><span class="tag ok">Meets a borrowing rule: <?= ms_e($pickElig['basis']) ?></span>
                <?php else: ?><span class="tag warn">Meets no borrowing rule</span><?php endif; ?>
                <?php foreach ($pickElig['reasons'] as $why): ?><br><?= ms_e($why) ?><?php endforeach; ?></p>
        <?php endif; ?>

        <form method="post" action="<?= ms_e($self) ?>" class="ms-form" autocomplete="off">
            <?= ms_csrf_field() ?>
            <input type="hidden" name="action" value="issue"><input type="hidden" name="id" value="<?= (int) $id ?>">
            <div class="fields">
                <div><label for="hm">Member ID</label><input type="text" id="hm" name="holder_member_id" value="<?= ms_e($pick ? $pick['member_id'] : '') ?>" maxlength="9" placeholder="A48213977"></div>
                <div><label for="he">or a team account</label>
                    <select id="he" name="holder_email"><option value="">—</option><?php foreach ($model->teamEmails() as $em): ?><option value="<?= ms_e($em) ?>"><?= ms_e($em) ?></option><?php endforeach; ?></select></div>
                <div><label for="ci">Condition at handover</label><select id="ci" name="condition_at_issue"><?= $opts(AssetModel::CONDITIONS, $asset['condition_now']) ?></select></div>
                <div><label for="db">Due back (optional)</label><input type="date" id="db" name="due_back_on"><span class="hint">Blank = 12 months from today.</span></div>
            </div>
            <label for="pu">What is it for?</label>
            <textarea id="pu" name="purpose" rows="2" maxlength="1000" required></textarea>
            <label for="ac">Accessories handed over (optional)</label>
            <input type="text" id="ac" name="accessories" maxlength="500" placeholder="Charger, bag, mouse">
            <?php if ($pickElig && $pickElig['basis'] === null && !$pickElig['struck'] && !$pickElig['holds']): ?>
                <label class="ms-check"><input type="checkbox" name="override" value="1"><span>Issue anyway. I have checked this with the team.</span></label>
            <?php endif; ?>
            <div class="ms-actions"><button type="submit" class="btn-ok" onclick="return confirm('Record this handover now?');">Record handover</button></div>
        </form>
    </section>
    <?php endif; ?>

    <section class="sect">
        <h3>Details</h3>
        <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
            <?= ms_csrf_field() ?>
            <input type="hidden" name="action" value="update"><input type="hidden" name="id" value="<?= (int) $id ?>">
            <div class="fields">
                <div><label for="mm">Make and model</label><input type="text" id="mm" name="make_model" value="<?= ms_e($asset['make_model']) ?>" maxlength="160" required></div>
                <div><label for="sn">Serial number <small>(staff only)</small></label><input type="text" id="sn" name="serial_no" value="<?= ms_e($asset['serial_no']) ?>" maxlength="120"></div>
                <div><label for="ao">Date acquired</label><input type="date" id="ao" name="acquired_on" value="<?= ms_e($asset['acquired_on']) ?>"></div>
                <div><label for="co">Cost in rupees <small>(staff only)</small></label><input type="text" id="co" name="cost" value="<?= ms_e($rupees($asset['cost_paise'])) ?>" inputmode="decimal"></div>
                <div><label for="fu">Funding or grant <small>(staff only)</small></label><input type="text" id="fu" name="funding" value="<?= ms_e($asset['funding']) ?>" maxlength="160"></div>
                <div><label for="cn">Condition now</label><select id="cn" name="condition_now"><?= $opts(AssetModel::CONDITIONS, $asset['condition_now']) ?></select></div>
                <div><label for="vi">On the public register</label>
                    <select id="vi" name="visibility"><option value="hidden"<?= $asset['visibility'] === 'hidden' ? ' selected' : '' ?>>Hidden</option><option value="public"<?= $asset['visibility'] === 'public' ? ' selected' : '' ?>>Public</option></select>
                    <span class="hint">The public page shows the photo, type, make/model, tag and whether it is available. Nothing else.</span></div>
            </div>
            <label for="nt">Notes <small>(staff only)</small></label>
            <textarea id="nt" name="notes" rows="3" maxlength="1000"><?= ms_e($asset['notes']) ?></textarea>
            <div class="ms-actions"><button type="submit" class="btn-ok">Save details</button></div>
        </form>
    </section>

    <section class="sect">
        <h3>Photos</h3>
        <form method="post" action="<?= ms_e($self) ?>" enctype="multipart/form-data" class="ms-form">
            <?= ms_csrf_field() ?>
            <input type="hidden" name="action" value="photos"><input type="hidden" name="id" value="<?= (int) $id ?>">
            <?php if ($asset['images']): ?>
                <div class="ga-imgs">
                <?php foreach ($asset['images'] as $i => $im): ?>
                    <div class="ga-img">
                        <img src="<?= ms_e(AssetImages::url($im['file'])) ?>" alt="<?= ms_e(AssetImages::alt($asset['make_model'], $im)) ?>">
                        <?php if ($i === 0): ?><span class="ms-tag">Cover</span><?php endif; ?>
                        <label class="ms-check"><input type="checkbox" name="img_file[]" value="<?= ms_e($im['file']) ?>" checked><span>Keep</span></label>
                        <input type="text" name="img_alt[<?= ms_e($im['file']) ?>]" value="<?= ms_e($im['alt']) ?>" maxlength="<?= (int) AssetImages::ALT_MAX ?>" placeholder="Describe the picture">
                    </div>
                <?php endforeach; ?>
                </div>
            <?php else: ?><p class="ms-meta">No photos yet.</p><?php endif; ?>
            <label for="im">Add pictures</label>
            <input type="file" id="im" name="img_new[]" multiple accept="image/jpeg,image/png,image/webp">
            <p class="ms-meta">JPG, PNG or WebP, up to 5 MB each, at most <?= (int) AssetImages::MAX_IMAGES ?> in all. The first one is the cover. Location data is removed on upload. Untick &ldquo;Keep&rdquo; to remove a picture.</p>
            <div class="ms-actions"><button type="submit" class="btn-ok">Save photos</button></div>
        </form>
    </section>

    <?php $moves = ['In stock' => ['Under repair', 'Retired', 'Lost'], 'Under repair' => ['In stock', 'Retired', 'Lost'], 'Retired' => ['In stock'], 'Lost' => ['In stock']][$asset['status']] ?? []; ?>
    <?php if ($moves): ?>
    <section class="sect">
        <h3>Change status</h3>
        <form method="post" action="<?= ms_e($self) ?>" class="ms-form ms-filters">
            <?= ms_csrf_field() ?>
            <input type="hidden" name="action" value="status"><input type="hidden" name="id" value="<?= (int) $id ?>">
            <select name="to" aria-label="New status"><?= $opts($moves, $moves[0]) ?></select>
            <input type="text" name="note" maxlength="300" placeholder="Note (optional)" aria-label="Note">
            <button type="submit" class="btn-neutral" onclick="return confirm('Change the status of this gadget? Retired and Lost gadgets are taken off the public register.');">Change</button>
        </form>
    </section>
    <?php endif; ?>

    <section class="sect">
        <h3>History</h3>
        <?php if (!$history): ?><div class="empty-note">Nothing yet.</div><?php else: ?>
        <div class="ms-scroll"><table class="ms-table"><thead><tr><th>When</th><th>What</th><th>Detail</th><th>By</th></tr></thead><tbody>
        <?php foreach ($history as $h): ?>
            <tr><td><?= ms_e(ms_date($h['created_at'], true)) ?></td><td><?= ms_e($h['event']) ?></td><td><?= ms_e($h['detail']) ?></td><td><?= ms_e($h['actor']) ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
        <?php endif; ?>
    </section>
    <?php
    engage_footer();
    exit;
endif;

// ---------------------------------------------------------------- add a gadget
if ($view === 'new'):
    $keep = $_SESSION['asset_form'] ?? []; unset($_SESSION['asset_form']);
    $v = fn(string $k, string $d = '') => ms_e((string) ($keep[$k] ?? $d));
    ?>
    <section class="sect">
        <form method="post" action="<?= ms_e($self) ?>" class="ms-form" autocomplete="off">
            <?= ms_csrf_field() ?>
            <input type="hidden" name="action" value="create">
            <div class="fields">
                <div><label for="ty">Type</label><select id="ty" name="type" required>
                    <option value="">Choose…</option>
                    <?php foreach (AssetModel::TYPES as $k => $t): ?><option value="<?= ms_e($k) ?>"<?= ($keep['type'] ?? '') === $k ? ' selected' : '' ?>><?= ms_e($t['label']) ?></option><?php endforeach; ?></select></div>
                <div><label for="mm">Make and model</label><input type="text" id="mm" name="make_model" value="<?= $v('make_model') ?>" maxlength="160" required></div>
                <div><label for="sn">Serial number <small>(staff only)</small></label><input type="text" id="sn" name="serial_no" value="<?= $v('serial_no') ?>" maxlength="120"></div>
                <div><label for="ao">Date acquired</label><input type="date" id="ao" name="acquired_on" value="<?= $v('acquired_on') ?>"></div>
                <div><label for="co">Cost in rupees <small>(staff only)</small></label><input type="text" id="co" name="cost" value="<?= $v('cost') ?>" inputmode="decimal"></div>
                <div><label for="fu">Funding or grant <small>(staff only)</small></label><input type="text" id="fu" name="funding" value="<?= $v('funding') ?>" maxlength="160"></div>
                <div><label for="cn">Condition</label><select id="cn" name="condition_now"><?= $opts(AssetModel::CONDITIONS, (string) ($keep['condition_now'] ?? 'Good')) ?></select></div>
                <div><label for="vi">On the public register</label><select id="vi" name="visibility"><option value="hidden">Hidden (add photos first)</option><option value="public"<?= ($keep['visibility'] ?? '') === 'public' ? ' selected' : '' ?>>Public</option></select></div>
                <div><label for="tg">Tag (optional)</label><input type="text" id="tg" name="tag_override" value="<?= $v('tag_override') ?>" maxlength="14" placeholder="Made for you, e.g. DCW-LAP-008"></div>
            </div>
            <label for="nt">Notes <small>(staff only)</small></label>
            <textarea id="nt" name="notes" rows="3" maxlength="1000"><?= $v('notes') ?></textarea>
            <div class="ms-actions"><button type="submit" class="btn-ok">Add gadget</button><a href="<?= ms_e($self) ?>">Cancel</a></div>
        </form>
    </section>
    <?php
    engage_footer();
    exit;
endif;

// ---------------------------------------------------------------- loans
if ($view === 'loans'):
    $all      = !empty($_GET['all']);
    $waitOnly = !$all && !empty($_GET['waiting']);
    $loans    = $model->loansList(!$all);
    $todayIst = (new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');

    // A member who was handed a gadget but has not accepted the agreement yet can be sent a reminder.
    $waits = fn(array $l): bool => $l['status'] === 'Awaiting acknowledgement' && ($l['holder_type'] ?? '') === 'member';
    $waitingCount = count(array_filter($loans, $waits));
    if ($waitOnly) $loans = array_values(array_filter($loans, $waits));
    $canRemind = $waitingCount > 0 && (bool) array_filter($loans, $waits);
    $lastRem   = $canRemind ? $model->lastAckReminders(array_column(array_filter($loans, $waits), 'id')) : [];
    ?>
    <?php $oldAg = $model->agreementUpdateDue(); if ($oldAg): ?>
        <p class="ms-meta"><?= count($oldAg) ?> active loan<?= count($oldAg) === 1 ? ' is' : 's are' ?> still on an older agreement (<?= ms_e(implode(', ', array_map(fn($x) => $x['tag'], array_slice($oldAg, 0, 12)))) ?><?= count($oldAg) > 12 ? ' and more' : '' ?>). Those members have been emailed once and see a banner. Until they accept version <?= (int) ASSET_AGREEMENT_VERSION ?>, a late recall on their loan cannot be flagged as a default.</p>
    <?php endif; ?>
    <?php $defs = $model->defaultsToAct(); if ($defs): ?>
    <section class="sect" id="defaults">
        <h3>Defaults (<?= count($defs) ?>)</h3>
        <p class="ms-meta">Flagged: a recalled gadget is still with the holder more than <?= (int) AssetModel::DEFAULT_AFTER_DAYS ?> days after its date. Nothing is recorded until a staff member confirms. A confirmed default blocks new loans and stays until you lift it, after the member has written to DCW Support.</p>
        <?php foreach ($defs as $d): $flag = $d['status'] === 'Flagged'; ?>
            <div class="pc-banner <?= $flag ? 'wait' : 'bad' ?>">
                <strong><?= $flag ? 'Decide' : 'In default' ?>:</strong> <?= ms_e($d['member_name'] !== '' ? $d['member_name'] . ' (' . $d['member_id'] . ')' : $d['member_id']) ?>,
                <a href="<?= ms_e($self . '?id=' . (int) $d['asset_id']) ?>"><?= ms_e($d['tag']) ?></a> <?= ms_e($d['make_model']) ?>.
                Loan <?= ms_e(strtolower($d['loan_status'])) ?>.
                <?= $flag ? 'Flagged ' . ms_e(ms_date($d['flagged_at'], true)) . '.' : 'Confirmed ' . ms_e(ms_date($d['decided_at'], true)) . ' by ' . ms_e($d['decided_by']) . '. Reason: ' . ms_e($d['reason']) . '.' ?>
            </div>
            <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
                <?= ms_csrf_field() ?>
                <input type="hidden" name="id" value="<?= (int) $d['asset_id'] ?>"><input type="hidden" name="loan_id" value="<?= (int) $d['loan_id'] ?>">
                <label for="dr<?= (int) $d['id'] ?>"><?= $flag ? 'Reason (kept on the member&rsquo;s profile, not shown to them)' : 'Lift it: what did the member tell DCW Support?' ?></label>
                <textarea id="dr<?= (int) $d['id'] ?>" name="reason" rows="2" maxlength="500" required></textarea>
                <div class="ms-actions">
                    <?php if ($flag): ?>
                        <button type="submit" name="action" value="default_confirm" class="btn-ok" onclick="return confirm('Record this default? The member is emailed and cannot borrow other gadgets until you lift it.');">Confirm default</button>
                        <button type="submit" name="action" value="default_dismiss" class="btn-neutral">Dismiss</button>
                    <?php else: ?>
                        <button type="submit" name="action" value="default_clear" class="btn-neutral" onclick="return confirm('Lift this default? The member is emailed and can borrow gadgets again.');">Lift the default</button>
                    <?php endif; ?>
                </div>
            </form>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>
    <section class="sect">
        <p class="ms-meta"><?= $all ? 'All loans.' : ($waitOnly ? 'Loans waiting for the member to accept the agreement.' : 'Open loans.') ?>
            <a href="<?= ms_e($self . '?view=loans' . ($all ? '' : '&all=1')) ?>"><?= $all ? 'Show open only' : 'Show all, including returned' ?></a>
            <?php if (!$all && $waitingCount > 0): ?>
                &middot; <?php if ($waitOnly): ?><a href="<?= ms_e($self . '?view=loans') ?>">Show all open loans</a>
                <?php else: ?><a href="<?= ms_e($self . '?view=loans&waiting=1') ?>">Only those waiting for the member (<?= (int) $waitingCount ?>)</a><?php endif; ?>
            <?php endif; ?></p>

        <?php if ($canRemind): ?>
        <?php /* One bar for the whole list. The ticked rows belong to it through their form="bulkRemind" attribute. */ ?>
        <form method="post" action="<?= ms_e($self) ?>" id="bulkRemind" class="ms-form ms-filters" style="display:none">
            <?= ms_csrf_field() ?>
            <input type="hidden" name="action" value="bulk_remind">
            <?php if ($all): ?><input type="hidden" name="all" value="1"><?php endif; ?>
            <?php if ($waitOnly): ?><input type="hidden" name="waiting" value="1"><?php endif; ?>
            <span class="ms-meta" id="bulkCount"></span>
            <button type="submit" class="btn-neutral" id="bulkApply">Remind to accept the agreement</button>
        </form>
        <?php endif; ?>

        <?php if (!$loans): ?><div class="empty-note"><?= $waitOnly ? 'Nobody is waiting to accept an agreement.' : 'No loans yet.' ?></div><?php else: ?>
        <div class="ms-scroll"><table class="ms-table"><thead><tr>
            <?php if ($canRemind): ?><th class="pick"><input type="checkbox" id="pickAll" aria-label="Select everyone waiting to accept"></th><?php endif; ?>
            <th>Gadget</th><th>Holder</th><th>Status</th><th>Handed over</th><th>Due back</th><th>Reports</th><th>Recall</th></tr></thead><tbody>
        <?php foreach ($loans as $l): $wait = $waits($l); ?>
            <tr class="<?= $l['status'] === 'Awaiting acknowledgement' ? 'wait' : '' ?>">
                <?php if ($canRemind): ?>
                <td class="pick"><?php if ($wait): ?><input type="checkbox" class="pick-row" form="bulkRemind" name="ids[]" value="<?= (int) $l['id'] ?>" aria-label="Remind <?= ms_e($l['tag']) ?>"><?php endif; ?></td>
                <?php endif; ?>
                <td><a href="<?= ms_e($self . '?id=' . (int) $l['asset_id']) ?>"><?= ms_e($l['tag']) ?></a><small class="ms-waiting"><?= ms_e($l['make_model']) ?></small></td>
                <td><?= $holder($l) ?></td>
                <td><?= ms_e($l['status']) ?><?php if ($l['status'] === 'Awaiting acknowledgement'): ?><small class="ms-waiting">Waiting for the member<?= isset($lastRem[(int) $l['id']]) ? '. Reminded ' . ms_e(ms_date($lastRem[(int) $l['id']])) : '' ?></small><?php endif; ?></td>
                <td><?= ms_e(ms_date($l['issued_on'])) ?></td>
                <td><?= ms_e($l['due_back_on'] ? ms_date($l['due_back_on']) : '—') ?></td>
                <td><?= $l['status'] === 'Returned' ? '—' : (!empty($l['exempt']) ? 'Exempt (owner)' : (!empty($l['recall_requested_at']) ? 'Stopped (recalled)' : 'Required')) ?></td>
                <td><?php if ($l['status'] !== 'Returned' && $l['recall_requested_at']): $late = $l['recall_due_on'] && $l['recall_due_on'] < $todayIst; ?>
                    <?= $late ? '<span class="tag bad">Overdue</span> ' : '' ?>due <?= ms_e(ms_date($l['recall_due_on'])) ?><?php else: ?>—<?php endif; ?></td>
            </tr>
        <?php endforeach; ?></tbody></table></div>
        <?php endif; ?>
    </section>

    <?php if ($canRemind): ?>
    <script>
    (function () {
        var bar = document.getElementById('bulkRemind');
        var all = document.getElementById('pickAll');
        var rows = Array.prototype.slice.call(document.querySelectorAll('.pick-row'));
        var count = document.getElementById('bulkCount');
        var max = <?= (int) AssetModel::ACK_REMIND_BULK_MAX ?>;
        if (!bar || !all || !rows.length) return;

        function picked() { return rows.filter(function (r) { return r.checked; }); }

        // The bar only appears once something is ticked.
        function sync() {
            var n = picked().length;
            bar.style.display = n > 0 ? 'flex' : 'none';
            count.textContent = n + ' selected';
            all.checked = n === rows.length;
            all.indeterminate = n > 0 && n < rows.length;
        }

        all.addEventListener('change', function () {
            rows.forEach(function (r) { r.checked = all.checked; });
            sync();
        });
        rows.forEach(function (r) { r.addEventListener('change', sync); });

        bar.addEventListener('submit', function (e) {
            var n = picked().length;
            if (n === 0) { e.preventDefault(); return; }
            if (n > max) { e.preventDefault(); alert('Please remind at most ' + max + ' members at a time.'); return; }
            if (!confirm('Email a reminder to ' + n + ' member' + (n === 1 ? '' : 's') + ' to accept the loan agreement?')) { e.preventDefault(); return; }
            var apply = document.getElementById('bulkApply');
            apply.disabled = true; apply.textContent = 'Sending…';
        });

        sync();
    })();
    </script>
    <?php endif; ?>
    <?php
    engage_footer();
    exit;
endif;

// ---------------------------------------------------------------- inventory
$fStatus = (string) ($_GET['status'] ?? '');
$fType   = (string) ($_GET['type'] ?? '');
$fQ      = trim((string) ($_GET['q'] ?? ''));
$rows    = $model->listAssets(['status' => $fStatus, 'type' => $fType, 'q' => $fQ]);
$counts  = $model->statusCounts();
?>
    <section class="sect">
        <div class="head-row">
            <p class="meta">
                <?php foreach (['In stock', 'Issued', 'Under repair'] as $s): ?><span class="ms-tag"><?= ms_e($s) ?>: <?= (int) $counts[$s] ?></span> <?php endforeach; ?>
                <a href="<?= ms_e($self . '?view=loans') ?>">Loans</a>
            </p>
            <a class="btn-ghost" href="<?= ms_e($self . '?view=new') ?>">+ Add gadget</a>
        </div>
        <form method="get" action="<?= ms_e($self) ?>" class="ms-form ms-filters" role="search">
            <input type="search" name="q" value="<?= ms_e($fQ) ?>" maxlength="100" placeholder="Tag, make/model or serial" aria-label="Search">
            <select name="type" aria-label="Type"><option value="">All types</option><?php foreach (AssetModel::TYPES as $k => $t): ?><option value="<?= ms_e($k) ?>"<?= $fType === $k ? ' selected' : '' ?>><?= ms_e($t['label']) ?></option><?php endforeach; ?></select>
            <select name="status" aria-label="Status"><option value="">Any status</option><?= $opts(AssetModel::STATUSES, $fStatus) ?></select>
            <button type="submit" class="btn-neutral">Filter</button>
        </form>
        <?php if (!$rows): ?>
            <div class="empty-note"><?= ($fQ !== '' || $fType !== '' || $fStatus !== '') ? 'No gadget matches. Try a different filter.' : 'No gadgets yet. Add the first one with the button above.' ?></div>
        <?php else: ?>
        <div class="ms-scroll"><table class="ms-table"><thead><tr><th>Tag</th><th>Gadget</th><th>Condition</th><th>Status</th><th>Holder</th><th>Public</th></tr></thead><tbody>
        <?php foreach ($rows as $r): ?>
            <tr class="<?= ($r['loan_status'] ?? '') === 'Awaiting acknowledgement' ? 'wait' : '' ?>">
                <td><a href="<?= ms_e($self . '?id=' . (int) $r['id']) ?>"><?= ms_e($r['tag']) ?></a></td>
                <td><?= ms_e($r['make_model']) ?><small class="ms-waiting"><?= ms_e(AssetModel::typeLabel($r['type'])) ?></small></td>
                <td><?= ms_e($r['condition_now']) ?></td>
                <td><?= $pill($r['status']) ?></td>
                <td><?= $holder($r) ?><?= ($r['loan_status'] ?? '') === 'Awaiting acknowledgement' ? '<small class="ms-waiting">Waiting for the member</small>' : '' ?></td>
                <td><?= $r['visibility'] === 'public' ? 'Yes' : '—' ?></td>
            </tr>
        <?php endforeach; ?></tbody></table></div>
        <?php if (count($rows) >= 500): ?><p class="ms-meta">Showing the first 500. Narrow the filter to see more.</p><?php endif; ?>
        <?php endif; ?>
    </section>
<?php engage_footer(); ?>
