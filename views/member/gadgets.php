<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../includes/member_session.php';
require_once __DIR__ . '/../../includes/member_support_helpers.php';   // ms_* helpers: CSRF, flash, double-click guard
require_once __DIR__ . '/../../models/AssetModel.php';

/**
 * DCW Engage - My gadgets (/member/gadgets). Signed-in members only.
 *   - the gadget they hold, its condition at handover, and the loan agreement they accept before the loan starts
 *   - the quarterly usage report, when one is open
 *   - borrowing: ask for an available gadget (?borrow=TAG opens the request form), follow a request, answer a question
 *   - a recalled gadget: one message thread shared with the DCW team and, if DCW names one, the member collecting it
 *   - "Pickups for you": gadgets this member was asked to collect on DCW's behalf (accept or decline, chat, confirm collection)
 * Everything is read by the Member ID from the session, never from the address, and every action re-checks it.
 */
MemberSession::requireLogin();
$member = MemberSession::current();
$mid    = (string) $member['member_id'];
$model  = new AssetModel();
$self   = '/member/gadgets';

// ---------------------------------------------------------------- actions (POST, then redirect)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = (string) ($_POST['action'] ?? '');
    $back = $self . ($act === 'request_create' && !empty($_POST['tag']) ? '?borrow=' . rawurlencode((string) $_POST['tag']) : '');
    if (!ms_csrf_valid()) { ms_flash('error', 'Your session expired. Please try again.'); header('Location: ' . $back); exit; }
    if (!ms_submit_once()) { header('Location: ' . $self); exit; }   // double click: the first one already ran

    switch ($act) {
        case 'ack':
            if (empty($_POST['agree']) || empty($_POST['condition_ok'])) { ms_flash('error', 'Please tick both boxes to accept the agreement.'); break; }
            $r = $model->acknowledge((int) ($_POST['loan_id'] ?? 0), $mid);
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Thank you. Your loan has started.' : $r['error']);
            break;

        case 'agreement_update':
            if (empty($_POST['agree'])) { ms_flash('error', 'Please tick the box to accept the updated agreement.'); break; }
            $r = $model->reacceptAgreement((int) ($_POST['loan_id'] ?? 0), $mid);
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Thank you. The updated agreement now applies to this loan.' : $r['error']);
            break;

        case 'report':
            $r = $model->submitReport((int) ($_POST['report_id'] ?? 0), $mid, $_POST);
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Thank you. Your report was received.' . ($r['flagged'] ? ' The DCW team may get in touch about it.' : '') : $r['error']);
            if (!$r['ok']) { header('Location: ' . $self . '#report'); exit; }
            break;

        case 'request_create':
            $g = $model->borrowableByTag(strtoupper(trim((string) ($_POST['tag'] ?? ''))));
            if (!$g) { ms_flash('error', 'Sorry, this gadget is no longer available.'); header('Location: ' . $self); exit; }
            $r = $model->createRequest($mid, (int) $g['id'], $_POST);
            if ($r['ok']) { ms_flash('ok', 'Your request ' . $r['tracking_id'] . ' was sent. The DCW team will review it, and you will be emailed.'); break; }
            ms_flash('error', $r['error']);
            header('Location: ' . $back); exit;

        case 'recall_message':   // the holder writes in the shared thread
        case 'picker_message':   // the member collecting writes in the same thread
            $role = $act === 'picker_message' ? 'picker' : 'holder';
            $r = $model->postMessage((int) ($_POST['loan_id'] ?? 0), $role, $mid, (string) ($_POST['body'] ?? ''));
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Your message was sent.' : $r['error']);
            header('Location: ' . $self . '#' . ($role === 'picker' ? 'pickups' : 'recall')); exit;

        case 'picker_respond':
            $accept = ($_POST['decision'] ?? '') === 'accept';
            $r = $model->pickerRespond((int) ($_POST['loan_id'] ?? 0), $mid, $accept, (string) ($_POST['note'] ?? ''));
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? ($accept ? 'Thank you. Please agree a time with the holder in the thread.' : 'Thank you. The DCW team has been told and will make another arrangement.') : $r['error']);
            header('Location: ' . $self . '#pickups'); exit;

        case 'picker_collect':
            $r = $model->pickerCollect((int) ($_POST['loan_id'] ?? 0), $mid, (string) ($_POST['condition'] ?? ''), !empty($_POST['accept_ack']));
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Thank you. You now have the gadget on behalf of DCW. Please hand it to the DCW team by the date shown.' : $r['error']);
            header('Location: ' . $self . '#pickups'); exit;

        case 'holder_handed_over':
            $r = $model->holderHandedOver((int) ($_POST['loan_id'] ?? 0), $mid);
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Noted. The collector will confirm once they have it.' : $r['error']);
            header('Location: ' . $self . '#recall'); exit;

        case 'request_cancel':
            $r = $model->cancelRequest((int) ($_POST['request_id'] ?? 0), $mid);
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Your request was cancelled.' : $r['error']);
            break;

        case 'request_reply':
            $r = $model->memberReply((int) ($_POST['request_id'] ?? 0), $mid, (string) ($_POST['body'] ?? ''));
            ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Your answer was sent.' : $r['error']);
            break;
    }
    header('Location: ' . $self); exit;
}

// ---------------------------------------------------------------- data
$loans = $requests = $reports = $pickups = $inDefault = [];
try {
    $loans    = $model->loansForMember($mid);
    $requests = $model->requestsForMember($mid);
    $reports  = $model->reportsForMember($mid);
    $pickups  = $model->pickupsForPicker($mid);
    $inDefault = $model->memberDefaultState($mid);
} catch (Throwable $e) { app_log_ignored('member/gadgets.php', $e); }

$openLoans = array_values(array_filter($loans, fn($l) => $l['status'] !== 'Returned'));
$pastLoans = array_values(array_filter($loans, fn($l) => $l['status'] === 'Returned'));
$openReq   = null;
foreach ($requests as $r) if (in_array($r['status'], AssetModel::REQUEST_OPEN, true)) { $openReq = $r; break; }
$pastReqs  = array_values(array_filter($requests, fn($r) => !in_array($r['status'], AssetModel::REQUEST_OPEN, true) && $r['status'] !== 'Issued'));
$doneReports = array_values(array_filter($reports, fn($r) => $r['submitted_at'] !== null));

// A gadget already collected by someone on DCW's behalf no longer counts against the one-gadget rule.
$holding   = array_values(array_filter($openLoans, fn($l) => empty($l['with_picker'])));
$canBorrow = !$holding && !$openReq && !$inDefault;   // a default blocks new loans until the DCW team lifts it
$el = null; $borrowable = []; $pick = null;
if ($canBorrow) {
    try {
        $el = $model->memberEligibility($mid);
        if ($el['basis'] !== null && !$el['struck']) {
            $borrowable = $model->borrowable();
            $want = strtoupper(trim((string) ($_GET['borrow'] ?? '')));
            if ($want !== '') foreach ($borrowable as $g) if ($g['tag'] === $want) { $pick = $g; break; }
        }
    } catch (Throwable $e) { app_log_ignored('member/gadgets.php:borrow', $e); }
}

$tone = fn(string $s) => ['Pending' => 'var(--primary)', 'Needs info' => 'var(--amber)', 'Approved' => 'var(--leaf-dark)', 'Rejected' => 'var(--accent)'][$s] ?? 'var(--slate)';
$today = (new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
$renderThread = function (array $thread, string $empty) {
    if (!$thread) { echo '<p class="ms-meta">' . ms_e($empty) . '</p>'; return; }
    echo '<div class="ga-thread" role="log" aria-label="Messages">';
    foreach ($thread as $m) {
        $cls = $m['sender'] === 'system' ? ' sys' : ($m['mine'] ? ' mine' : ($m['sender'] === 'staff' ? ' staff' : ''));
        echo '<div class="pc-msg' . $cls . '"><small>' . ms_e($m['mine'] ? 'You' : $m['name']) . ' · ' . ms_e(ms_date($m['created_at'], true)) . '</small>' . ms_e($m['body']) . '</div>';
    }
    echo '</div>';
};
$opts = function (array $list, string $sel = '') { $o = ''; foreach ($list as $v) $o .= '<option value="' . ms_e($v) . '"' . ($v === $sel ? ' selected' : '') . '>' . ms_e($v) . '</option>'; return $o; };

engage_header([
    'page'    => 'member-gadgets',
    'title'   => 'My gadgets',
    'heading' => 'My gadgets',
    'lead'    => 'Gadgets DCW lends to contributors: yours, your reports, and how to ask for one.',
    'member'  => $member,
    'tools'   => engage_member_menu($member, ['current' => $self]),
    'back'    => ['My dashboard', '/member/dashboard'],
    'wide'    => true,
]);
echo ms_flash_html();
?>

<?php if ($inDefault): ?>
    <div class="pc-banner bad" role="alert">
        <strong>A gadget loan is recorded as in default.</strong>
        <?= ms_e(implode(', ', array_map(fn($d) => $d['tag'], $inDefault))) ?> was not handed over in time after DCW asked for it back, so you cannot request or collect gadgets for now.
        It does not lapse by itself: please <a href="/member/talk">write to DCW Support</a>, explain what happened, and hand the gadget over if you still have it. The DCW team will lift it once they have heard from you.
    </div>
<?php endif; ?>

<?php foreach ($openLoans as $l): $waiting = $l['status'] === 'Awaiting acknowledgement'; ?>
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

        <?php if (!$waiting && !empty($l['recall_requested_at'])): $rl = $l['recall_due_on'] && $l['recall_due_on'] < $today;
            $thread = $model->thread((int) $l['id'], 'holder', $mid); $model->markRead((int) $l['id'], 'holder', $mid); $pk = $l['pickup']; ?>
            <div class="pc-banner <?= $rl && !$l['with_picker'] ? 'bad' : 'wait' ?>" id="recall">
                <strong>DCW has asked for this gadget back.</strong> Please hand it over, with all accessories, by <?= ms_e(ms_date($l['recall_due_on'])) ?><?= $rl && !$l['with_picker'] ? ' (overdue)' : '' ?>.
                Reason: <?= ms_e(AssetModel::RECALL_REASONS[$l['recall_reason']] ?? '') ?>.
            </div>
            <?php if ($l['with_picker']): ?>
                <div class="pc-banner ok"><strong>Collected.</strong> <?= ms_e($pk ? $pk['picker_name'] : 'A DCW member') ?> confirmed they collected it<?= !empty($l['custody_since']) ? ' on ' . ms_e(ms_date($l['custody_since'])) : '' ?>.
                    They will hand it to DCW, and you do not need to do anything else. Quarterly reports have stopped for this gadget.</div>
            <?php elseif ($pk && in_array($pk['status'], ['Assigned', 'Accepted'], true)): ?>
                <div class="pc-banner ok"><strong>Collection arranged.</strong> <?= ms_e($pk['picker_name']) ?> has been asked to collect it on behalf of DCW<?= $pk['status'] === 'Assigned' ? ' and has not replied yet' : '' ?>. <?= ms_e($pk['note']) ?>
                    Agree a time in the messages below. You stay responsible for the gadget until they confirm in the portal that they have it.</div>
                <?php if (!$pk['handed_over']): ?>
                    <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
                        <?= ms_csrf_field() ?>
                        <input type="hidden" name="action" value="holder_handed_over"><input type="hidden" name="loan_id" value="<?= (int) $l['id'] ?>">
                        <div class="ms-actions"><button type="submit" class="btn-neutral" onclick="return confirm('Only tap this once you have physically handed the gadget over.');">I handed it over</button></div>
                    </form>
                <?php else: ?><p class="ms-meta">You said you handed it over. Waiting for <?= ms_e($pk['picker_name']) ?> to confirm.</p><?php endif; ?>
            <?php endif; ?>
            <h3>Messages</h3>
            <p class="ms-meta">Visible to you, the DCW team<?= $pk && in_array($pk['status'], ['Assigned', 'Accepted', 'Collected'], true) ? ' and ' . ms_e($pk['picker_name']) : '' ?>. Email addresses are never shared.</p>
            <?php $renderThread($thread, 'Tell us when and where you can hand it over. The handover happens in person, for example at a Mehfil-e-Wiki.'); ?>
            <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
                <?= ms_csrf_field() ?>
                <input type="hidden" name="action" value="recall_message"><input type="hidden" name="loan_id" value="<?= (int) $l['id'] ?>">
                <label for="rm<?= (int) $l['id'] ?>">Your message</label>
                <textarea id="rm<?= (int) $l['id'] ?>" name="body" rows="3" maxlength="1000" required placeholder="For example: I can hand it over at the next Mehfil-e-Wiki"></textarea>
                <p class="ms-meta">Conversation Hours are online, so they cannot be used for a handover. DCW does not cover courier costs. Messages are deleted 30 days after the return is closed.</p>
                <div class="ms-actions"><button type="submit" class="btn-ok">Send message</button></div>
            </form>
        <?php endif; ?>

        <?php if (!$waiting && empty($l['recall_requested_at']) && (int) ($l['agreement_version'] ?? 0) < ASSET_AGREEMENT_VERSION): ?>
            <div class="pc-banner wait" id="agreement-update">
                <strong>The loan agreement has been updated.</strong> The main change is a new clause on overdue recalls and default (clause 11). Clauses 1, 8 and 10 were also clarified for handovers through another member and for what is shown publicly.
                Please read it and accept. Until you do, the new clause does not apply to your loan, and nothing else about your loan changes.
            </div>
            <details class="ga-agree-more"><summary>Read the updated agreement</summary><div class="ga-agree-box"><?= asset_agreement_html() ?></div></details>
            <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
                <?= ms_csrf_field() ?>
                <input type="hidden" name="action" value="agreement_update"><input type="hidden" name="loan_id" value="<?= (int) $l['id'] ?>">
                <label class="ms-check"><input type="checkbox" name="agree" value="1" required><span>I have read and accept the updated loan agreement.</span></label>
                <div class="ms-actions"><button type="submit" class="btn-ok">Accept the updated agreement</button></div>
            </form>
        <?php endif; ?>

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
        <?php else:
            $rep = $model->openReportForLoan((int) $l['id']); ?>
            <p class="ms-meta">You accepted the agreement on <?= ms_e(ms_date($l['agreement_ack_at'], true)) ?>. DCW asks for a short usage report each quarter, and may ask you to hand the gadget back in person.</p>
            <?php if ($rep): $late = (string) $rep['due_on'] < $today; ?>
                <div id="report" class="pc-banner <?= $late ? 'bad' : 'wait' ?>">
                    <strong>Your <?= ms_e($rep['period']) ?> report is <?= $late ? 'overdue' : 'open' ?>.</strong> It was due on <?= ms_e(ms_date($rep['due_on'])) ?>.
                </div>
                <form method="post" action="<?= ms_e($self) ?>" class="ms-form" autocomplete="off">
                    <?= ms_csrf_field() ?>
                    <input type="hidden" name="action" value="report"><input type="hidden" name="report_id" value="<?= (int) $rep['id'] ?>">
                    <label for="uw">Where and how did you use it?</label>
                    <textarea id="uw" name="used_where" rows="4" maxlength="1000" required placeholder="Events, edit-a-thons, Commons uploads, training, projects"></textarea>
                    <div class="fields">
                        <div><label for="ul">How often?</label><select id="ul" name="usage_level" required><option value="">Choose…</option><?= $opts(AssetModel::USAGE_LEVELS) ?></select></div>
                        <div><label for="cn">Condition now</label><select id="cn" name="condition_now"><?= $opts(AssetModel::CONDITIONS, $l['condition_at_issue']) ?></select></div>
                    </div>
                    <label for="ev">A link that shows it (optional)</label>
                    <input type="text" id="ev" name="evidence_url" maxlength="500" placeholder="https://commons.wikimedia.org/… or an event page">
                    <p class="ms-meta" style="margin-bottom:0">Do you still need it?</p>
                    <label class="ms-check"><input type="radio" name="still_needed" value="yes" required><span>Yes, I still need it</span></label>
                    <label class="ms-check"><input type="radio" name="still_needed" value="no"><span>No, DCW can give it to someone else</span></label>
                    <label for="no">Anything else? (optional)</label>
                    <textarea id="no" name="notes" rows="3" maxlength="1000"></textarea>
                    <div class="ms-actions"><button type="submit" class="btn-ok">Send my report</button></div>
                </form>
            <?php endif; ?>
        <?php endif; ?>
    </section>
<?php endforeach; ?>

<?php if ($pickups): ?>
    <section class="ms-card" id="pickups">
        <div class="panel-head"><h2>Pickups for you</h2><p>DCW asked you to collect a gadget from another member on its behalf.</p></div>
        <?php foreach ($pickups as $p): $pst = $p['pickup_status']; $model->markRead((int) $p['loan_id'], 'picker', $mid); ?>
            <div class="ga-pickup">
            <div class="pc-facts">
                <div><span>Gadget</span><?= ms_e($p['make_model']) ?> · <?= ms_e($p['tag']) ?></div>
                <div><span>Collect from</span><?= ms_e($p['holder_name']) ?></div>
                <div><span>Hand to DCW by</span><?= ms_e($p['due_on'] ? ms_date($p['due_on']) : '—') ?></div>
                <div><span>Accessories</span><?= ms_e($p['accessories'] ?: '—') ?></div>
                <div><span>Condition at handover</span><?= ms_e($p['condition_at_issue']) ?></div>
                <?php if ($p['pickup_note'] !== ''): ?><div class="pc-wide"><span>Note from DCW</span><?= ms_e($p['pickup_note']) ?></div><?php endif; ?>
            </div>
            <?php if ($pst === 'Assigned'): ?>
                <div class="pc-banner wait"><strong>Can you collect it?</strong> Please answer within 3 days. If you cannot, say so and DCW will ask someone else.</div>
                <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
                    <?= ms_csrf_field() ?>
                    <input type="hidden" name="action" value="picker_respond"><input type="hidden" name="loan_id" value="<?= (int) $p['loan_id'] ?>">
                    <label for="pn<?= (int) $p['pickup_id'] ?>">Note for the DCW team (optional)</label>
                    <input type="text" id="pn<?= (int) $p['pickup_id'] ?>" name="note" maxlength="300">
                    <div class="ms-actions">
                        <button type="submit" name="decision" value="accept" class="btn-ok">Yes, I will collect it</button>
                        <button type="submit" name="decision" value="decline" class="btn-neutral">I cannot</button>
                    </div>
                </form>
            <?php else: ?>
                <h3>Messages</h3>
                <p class="ms-meta">Visible to you, <?= ms_e($p['holder_name']) ?> and the DCW team. Email addresses are never shared.</p>
                <?php $renderThread($p['thread'], 'Say hello and agree a time and place with ' . $p['holder_name'] . '.'); ?>
                <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
                    <?= ms_csrf_field() ?>
                    <input type="hidden" name="action" value="picker_message"><input type="hidden" name="loan_id" value="<?= (int) $p['loan_id'] ?>">
                    <label for="pm<?= (int) $p['pickup_id'] ?>">Your message</label>
                    <textarea id="pm<?= (int) $p['pickup_id'] ?>" name="body" rows="3" maxlength="1000" required></textarea>
                    <div class="ms-actions"><button type="submit" class="btn-ok">Send message</button></div>
                </form>
                <?php if ($pst === 'Accepted'): ?>
                    <h3>When you have the gadget</h3>
                    <div class="ga-agree-box"><?= asset_picker_ack_html() ?></div>
                    <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
                        <?= ms_csrf_field() ?>
                        <input type="hidden" name="action" value="picker_collect"><input type="hidden" name="loan_id" value="<?= (int) $p['loan_id'] ?>">
                        <label for="pc<?= (int) $p['pickup_id'] ?>">Condition you found it in</label>
                        <select id="pc<?= (int) $p['pickup_id'] ?>" name="condition" required><option value="">Choose…</option><?= $opts(AssetModel::CONDITIONS) ?></select>
                        <label class="ms-check"><input type="checkbox" name="accept_ack" value="1" required><span>I have the gadget and its accessories, and I accept responsibility for it until DCW receives it.</span></label>
                        <div class="ms-actions"><button type="submit" class="btn-ok">I have collected it</button></div>
                    </form>
                <?php else: ?>
                    <div class="pc-banner ok"><strong>You have it.</strong> Please hand it to the DCW team by <?= ms_e($p['due_on'] ? ms_date($p['due_on']) : 'the date DCW gives you') ?>. DCW will record it as received.</div>
                <?php endif; ?>
            <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </section>
<?php endif; ?>

<?php if ($openReq): $msgs = $model->requestMessages((int) $openReq['id'], true); ?>
    <section class="ms-card">
        <div class="panel-head">
            <h2>Your request: <?= ms_e($openReq['make_model']) ?></h2>
            <p><?= ms_e($openReq['tracking_id']) ?> · <?= ms_e($openReq['tag']) ?></p>
            <span class="pill" style="--tone: <?= ms_e($tone($openReq['status'])) ?>;"><?= ms_e($openReq['status']) ?></span>
        </div>
        <div class="pc-facts">
            <div><span>Needed from</span><?= ms_e(ms_date($openReq['needed_from'])) ?></div>
            <div><span>Return by</span><?= ms_e(ms_date($openReq['expected_return'])) ?></div>
            <div class="pc-wide"><span>What it is for</span><?= ms_e($openReq['purpose']) ?></div>
        </div>
        <?php if ($openReq['status'] === 'Approved'): ?>
            <div class="pc-banner ok">Approved. The DCW team will arrange the handover with you. You will be emailed when it is recorded.</div>
        <?php elseif ($openReq['status'] === 'Pending'): ?>
            <p class="ms-meta">Waiting for the DCW team to review it. The gadget is held for you meanwhile.</p>
        <?php endif; ?>
        <?php foreach ($msgs as $m): ?>
            <div class="pc-msg<?= $m['sender'] === 'member' ? ' mine' : '' ?>"><small><?= $m['sender'] === 'member' ? 'You' : 'DCW team' ?> · <?= ms_e(ms_date($m['created_at'], true)) ?></small><?= ms_e($m['body']) ?></div>
        <?php endforeach; ?>
        <?php if ($openReq['status'] === 'Needs info'): ?>
            <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
                <?= ms_csrf_field() ?>
                <input type="hidden" name="action" value="request_reply"><input type="hidden" name="request_id" value="<?= (int) $openReq['id'] ?>">
                <label for="rb">Your answer</label>
                <textarea id="rb" name="body" rows="3" maxlength="1000" required></textarea>
                <div class="ms-actions"><button type="submit" class="btn-ok">Send answer</button></div>
            </form>
        <?php endif; ?>
        <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
            <?= ms_csrf_field() ?>
            <input type="hidden" name="action" value="request_cancel"><input type="hidden" name="request_id" value="<?= (int) $openReq['id'] ?>">
            <div class="ms-actions"><button type="submit" class="btn-neutral" onclick="return confirm('Cancel this request? The gadget will be available to others.');">Cancel this request</button></div>
        </form>
    </section>
<?php endif; ?>

<?php if ($canBorrow): ?>
    <section class="ms-card" id="borrow">
        <div class="panel-head">
            <h2>Borrow a gadget</h2>
            <p>One gadget at a time, for members who contribute to Wikimedia projects.</p>
        </div>
        <?php if ($el === null): ?>
            <div class="empty-note">This could not be checked right now. Please try again in a moment.</div>
        <?php elseif ($el['struck'] || $el['basis'] === null): ?>
            <div class="empty-note">You can borrow a gadget if you attended the last Conversation Hour sessions, are on the technical contributors list, or are shown as a current member on the public members list (which needs a verified Wikimedia username in <a href="/member/profile">your profile</a>). <?= $el['struck'] ? 'Your account cannot borrow gadgets right now. Please talk to DCW Support.' : '' ?></div>
        <?php elseif ($pick): ?>
            <p><strong><?= ms_e($pick['name']) ?></strong> · <?= ms_e($pick['tag']) ?> · <a href="/asset_register/<?= ms_e(rawurlencode($pick['tag'])) ?>">see the photos</a> · <a href="<?= ms_e($self) ?>#borrow">choose a different one</a></p>
            <form method="post" action="<?= ms_e($self) ?>" class="ms-form" autocomplete="off">
                <?= ms_csrf_field() ?>
                <input type="hidden" name="action" value="request_create"><input type="hidden" name="tag" value="<?= ms_e($pick['tag']) ?>">
                <label for="pu">What will you use it for?</label>
                <textarea id="pu" name="purpose" rows="4" maxlength="1000" required placeholder="The project, event or work, and how a gadget will help"></textarea>
                <div class="fields">
                    <div><label for="nf">Needed from</label><input type="date" id="nf" name="needed_from" min="<?= ms_e($today) ?>" value="<?= ms_e($today) ?>" required></div>
                    <div><label for="er">Return by</label><input type="date" id="er" name="expected_return" min="<?= ms_e($today) ?>" required><span class="hint">At most 12 months. It can be renewed.</span></div>
                </div>
                <p class="ms-meta">If it is approved, the DCW team arranges a handover in person. You then confirm the condition and accept the loan agreement, and write a short report each quarter.</p>
                <div class="ms-actions"><button type="submit" class="btn-ok">Send request</button></div>
            </form>
        <?php elseif (!$borrowable): ?>
            <div class="empty-note">No gadgets are available right now. Please check back later.</div>
        <?php else: ?>
            <ul class="ga-grid">
            <?php foreach ($borrowable as $g): ?>
                <li><a class="ga-card" href="<?= ms_e($self . '?borrow=' . rawurlencode($g['tag'])) ?>#borrow">
                    <span class="ga-ph"><?php if ($g['cover'] !== ''): ?><img src="<?= ms_e(AssetImages::url($g['cover'])) ?>" alt="" loading="lazy"><?php else: ?><i aria-hidden="true"><?= ms_e(mb_substr($g['type_label'], 0, 1)) ?></i><?php endif; ?></span>
                    <span class="ga-body"><b><?= ms_e($g['name']) ?></b><small><?= ms_e($g['type_label']) ?> · <?= ms_e($g['tag']) ?></small><span class="pill" style="--tone: var(--leaf-dark);">Request this</span></span>
                </a></li>
            <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
<?php endif; ?>

<?php if ($pastReqs): ?>
    <section class="ms-card">
        <div class="panel-head"><h2>Earlier requests</h2></div>
        <div class="ms-scroll"><table class="ms-table"><thead><tr><th>Request</th><th>Gadget</th><th>Outcome</th></tr></thead><tbody>
        <?php foreach ($pastReqs as $r): ?>
            <tr><td><?= ms_e($r['tracking_id']) ?><small class="ms-waiting"><?= ms_e(ms_date($r['created_at'])) ?></small></td>
                <td><?= ms_e($r['make_model']) ?></td>
                <td><span class="pill" style="--tone: <?= ms_e($tone($r['status'])) ?>;"><?= ms_e($r['status']) ?></span><?= !empty($r['decision_note']) ? '<small class="ms-waiting">' . ms_e($r['decision_note']) . '</small>' : '' ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
    </section>
<?php endif; ?>

<?php if ($doneReports): ?>
    <section class="ms-card">
        <div class="panel-head"><h2>My reports</h2></div>
        <div class="ms-scroll"><table class="ms-table"><thead><tr><th>Quarter</th><th>Gadget</th><th>Sent</th></tr></thead><tbody>
        <?php foreach ($doneReports as $r): ?>
            <tr><td><?= ms_e($r['period']) ?></td><td><?= ms_e($r['make_model']) ?></td><td><?= ms_e(ms_date($r['submitted_at'])) ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
    </section>
<?php endif; ?>

<?php if ($pastLoans): ?>
    <section class="ms-card">
        <div class="panel-head"><h2>Earlier loans</h2></div>
        <div class="ms-scroll"><table class="ms-table"><thead><tr><th>Gadget</th><th>Handed over</th><th>Returned</th></tr></thead><tbody>
        <?php foreach ($pastLoans as $l): ?>
            <tr><td><?= ms_e($l['make_model']) ?><small class="ms-waiting"><?= ms_e($l['tag']) ?></small></td>
                <td><?= ms_e(ms_date($l['issued_on'])) ?></td><td><?= ms_e(ms_date($l['returned_at'])) ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
    </section>
<?php endif; ?>
<?php engage_footer(); ?>
