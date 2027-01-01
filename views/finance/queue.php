<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/app_log.php';
require_once __DIR__ . '/../../includes/mailer.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../includes/amount_helpers.php';
require_once __DIR__ . '/../../includes/internal_notes_ui.php';
require_once __DIR__ . '/../../models/ReimbursementModel.php';
require_once __DIR__ . '/../../models/InternetSupportModel.php';
require_once __DIR__ . '/../../models/InternalNoteModel.php';
require_once __DIR__ . '/../../models/PaidExpense.php';

// Combined finance queue: reimbursement payments + internet support recharges and receipt checks.
requireRole(['finance', 'owner']);

const FINANCE_TABS = ['reimbursement', 'internet'];

$reimbursementModel = new ReimbursementModel();
$internetModel      = new InternetSupportModel();
$noteModel          = new InternalNoteModel();
$paidExpense        = new PaidExpense();

$message = '';
$error = '';
$justPaidRequestId = null;   // reimbursement payment confirmation PDF
$justClosedId = null;        // internet support receipt PDF

/** Delete an uploaded internet-support receipt that is no longer wanted. */
function finance_discard_file($path) {
    if (is_string($path) && strpos($path, 'uploads/') === 0 && strpos($path, '..') === false) {
        $full = __DIR__ . '/../../' . $path;
        if (is_file($full)) {
            @unlink($full);
        }
    }
}

// Which tab to show. Legacy URLs can preset $financeDefaultTab before including this file.
$requestedTab = $_POST['tab'] ?? $_GET['tab'] ?? ($financeDefaultTab ?? null);
if ($requestedTab !== null && !in_array($requestedTab, FINANCE_TABS, true)) {
    $requestedTab = null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) {
        engage_error('This page expired. Go back, reload it and try again.', 403);
    }

    // Paying out is the one thing here that cannot be taken back.
    if (in_array((string) ($_POST['result'] ?? ''), ['paid', 'done'], true)) {
        Auth::requireSensitiveAuth();
    }

    // Double-submit guard (a double click on "Mark paid" / "Recharge done" must never fire twice).
    if (!CSRF::consumeSubmitToken($_POST['submit_token'] ?? '')) {
        header('Location: /finance' . ($requestedTab ? '?tab=' . urlencode($requestedTab) : ''));
        exit;
    }

    $queueName = $_POST['queue'] ?? '';
    $requestId = (int) ($_POST['request_id'] ?? 0);
    $notes     = trim($_POST['notes'] ?? '');
    $result    = $_POST['result'] ?? '';

    // Nobody pays, recharges or sends back their own request; another finance member has to.
    if ($result !== 'internal_note' && in_array($queueName, FINANCE_TABS, true)) {
        $owner = $queueName === 'reimbursement'
            ? $reimbursementModel->getForNotification($requestId)
            : $internetModel->getForNotification($requestId);
        if ($owner && Auth::isOwnEmail($owner['email'])) {
            $requestedTab = $queueName;
            $error = "This is your own request, so another finance member needs to handle it.";
            $queueName = '';
        }
    }

    // Internal notes (staff only; never shown to the applicant)
    if ($result === 'internal_note' && in_array($queueName, FINANCE_TABS, true)) {
        $requestedTab = $queueName;
        try {
            $noteModel->add($queueName, $requestId, Auth::email(), $_POST['internal_note'] ?? '');
            AuditLog::record($queueName . '.internal_note', Auth::id(), Auth::email(), null, "Request #$requestId");
            $message = 'Internal note added.';
        } catch (\InvalidArgumentException $ex) {
            $error = $ex->getMessage();
        }
        $queueName = ''; // nothing else to do for this POST
    }

    // Reimbursements
    if ($queueName === 'reimbursement') {
        $requestedTab = 'reimbursement';

        if ($result === 'paid') {
            $reference = trim($_POST['payment_reference'] ?? '');
            $receiptsDownloaded = !empty($_POST['receipts_downloaded']);

            // The amount actually paid.
            $paidPaise     = rupees_to_paise($_POST['paid_amount'] ?? '');
            $approvedPaise = $reimbursementModel->approvedAmountPaise($requestId);
            $claimedPaise  = $reimbursementModel->claimedAmountPaise($requestId);
            // A reviewer may have approved MORE than was claimed, so the typo guard is the larger of the two.
            $maxPayablePaise = max($claimedPaise, $approvedPaise);
            $amountNote    = trim($_POST['amount_note'] ?? '');
            $differs       = $paidPaise !== null && $paidPaise !== $approvedPaise;
            $paidNote      = $differs ? $amountNote : '';

            // Every payment is a UPI or bank transfer, so there is always a UTR / transaction ID.
            if ($reference === '') {
                $error = "Enter the UTR / transaction reference before marking this paid. It is emailed to the applicant so they can find the payment on their statement.";
            } elseif (mb_strlen($reference) > 255) {
                $error = "That transaction reference is too long (255 characters max).";
            } elseif ($paidPaise === null) {
                $error = "Enter the amount you are paying, in ₹ (for example 250 or 250.50).";
            } elseif ($paidPaise > $maxPayablePaise) {
                $error = "You can't pay more than " . rupees_label($maxPayablePaise) . " (the larger of the claimed and approved amounts).";
            } elseif ($differs && $amountNote === '') {
                $error = "This differs from the approved amount (" . rupees_label($approvedPaise) . "). Add a reason: the applicant will see it.";
            } elseif (mb_strlen($amountNote) > 500) {
                $error = "The reason is too long (500 characters max).";
            // Receipts attached: finance must confirm they've saved them.
            } elseif ($reimbursementModel->hasReceipts($requestId) && !$receiptsDownloaded) {
                $error = "This request has receipts attached. Download them and tick the confirmation box before marking it paid — they are deleted from the server afterwards.";
            } else {
                $info = $reimbursementModel->getForNotification($requestId);
                try {
                    $done = $paidExpense->payAndRecord(
                        fn() => $reimbursementModel->markPaid($requestId, Auth::email(), $reference, $receiptsDownloaded, $paidPaise, $paidNote),
                        (string) ($_POST['expense_to'] ?? ''), $_POST['inr_per_usd'] ?? '', [
                            'description' => 'Reimbursement ' . $info['tracking_id'] . ': ' . $info['event_name'],
                            'unit_price' => FinanceLedger::money((int) $paidPaise),
                            'payment_mode' => ($_POST['payment_method'] ?? '') === 'upi' ? 'UPI' : 'Bank transfer',
                            'txn_ref' => $reference, 'receipt_no' => $info['tracking_id'],
                            'receipt_status' => $reimbursementModel->hasReceipts($requestId) ? 'Pending' : 'Not available',
                        ], Auth::email());
                    if (!$done) {
                        $error = "That request was already handled by someone else.";
                    } else {
                        AuditLog::record(
                            'reimbursement.paid', Auth::id(), Auth::email(), $info['email'],
                            'Tracking: ' . $info['tracking_id'] . ' | Ref: ' . $reference
                            . ' | Paid ' . rupees_label($paidPaise)
                            . ($differs ? ' (approved ' . rupees_label($approvedPaise) . ' | Reason: ' . $paidNote . ')' : '')
                            . ($receiptsDownloaded ? ' | Receipts downloaded' : '')
                        );
                        Mailer::sendReimbursementStatusUpdate(
                            $info['email'], $info['applicant_name'], $info['tracking_id'],
                            $info['event_name'], 'Paid', '', $reference, $paidPaise, $paidNote
                        );
                        $message = "Request #$requestId marked paid (" . rupees_label($paidPaise) . ")."
                            . ($differs ? " This differs from the approved " . rupees_label($approvedPaise) . "; the applicant has been told why." : '')
                            . ($receiptsDownloaded ? " Its receipts will be removed from the server by the scheduled cleanup." : '');
                        $justPaidRequestId = $requestId;
                    }
                } catch (InvalidArgumentException $ex) {
                    $error = 'Not marked paid. ' . $ex->getMessage();
                }
            }
        } elseif ($result === 'failed') {
            if ($reimbursementModel->markPaymentFailed($requestId, Auth::email(), $notes)) {
                // Deliberately no applicant email: this is a finance-to-admin signal.
                $info = $reimbursementModel->getForNotification($requestId);
                AuditLog::record('reimbursement.payment_failed', Auth::id(), Auth::email(), $info['email'], 'Tracking: ' . $info['tracking_id'] . ($notes ? ' | ' . $notes : ''));
                app_log("Reimbursement payment failed: #{$info['tracking_id']} ({$info['event_name']}) by " . Auth::email() . " — $notes");
                $message = "Request #$requestId marked as payment failed — it now needs admin attention.";
            } else {
                $error = "That request was already handled by someone else.";
            }
        } elseif ($result === 'send_back') {
            // Back to the reviewers (e.g. an accidental approval). No applicant email.
            if ($notes === '') {
                $error = "Add a note saying why you are sending this back. The reviewers will see it.";
            } elseif ($reimbursementModel->sendBackToReview($requestId, Auth::email(), $notes)) {
                $info = $reimbursementModel->getForNotification($requestId);
                AuditLog::record('reimbursement.sent_back', Auth::id(), Auth::email(), $info['email'], 'Tracking: ' . $info['tracking_id'] . ' | ' . $notes);
                $noteModel->add('reimbursement', $requestId, Auth::email(), 'Sent back to review by finance: ' . mb_substr($notes, 0, 1500));
                $message = "Request #$requestId sent back to the reviewers. It is in their \"Awaiting review\" list again; the applicant was not emailed.";
            } else {
                $error = "That request was already handled by someone else.";
            }
        }

    // Internet support
    } elseif ($queueName === 'internet') {
        $requestedTab = 'internet';

        if ($result === 'done') {
            $reference = trim($_POST['recharge_reference'] ?? '');

            // The amount actually recharged.
            $paidPaise     = rupees_to_paise($_POST['paid_amount'] ?? '');
            $approvedPaise = $internetModel->approvedAmountPaise($requestId);
            $settings      = $internetModel->getSettings();
            $maxPaise      = $settings ? (int) $settings['max_amount_paise'] : 0;
            $amountNote    = trim($_POST['amount_note'] ?? '');
            $differs       = $paidPaise !== null && $paidPaise !== $approvedPaise;
            $paidNote      = $differs ? $amountNote : '';

            if ($reference === '') {
                $error = "Enter the operator's recharge reference or transaction ID before marking this done. It is emailed to the applicant.";
            } elseif (mb_strlen($reference) > 255) {
                $error = "That reference is too long (255 characters max).";
            } elseif ($paidPaise === null) {
                $error = "Enter the amount you recharged, in ₹ (for example 299 or 299.50).";
            } elseif ($maxPaise > 0 && $paidPaise > $maxPaise) {
                $error = "That is above the programme limit of " . rupees_label($maxPaise) . ". Check the amount.";
            } elseif ($differs && $amountNote === '') {
                $error = "This differs from the approved amount (" . rupees_label($approvedPaise) . "). Add a reason: the applicant will see it.";
            } elseif (mb_strlen($amountNote) > 500) {
                $error = "The reason is too long (500 characters max).";
            } else {
                $info = $internetModel->getForNotification($requestId);
                try {
                    $done = $info && $paidExpense->payAndRecord(
                        fn() => $internetModel->markRechargeDone($requestId, Auth::email(), $reference, $paidPaise, $paidNote),
                        (string) ($_POST['expense_to'] ?? ''), $_POST['inr_per_usd'] ?? '', [
                            'description' => 'Internet recharge ' . $info['tracking_id'],
                            'unit_price' => FinanceLedger::money((int) $paidPaise),
                            'vendor' => (string) ($_POST['operator'] ?? ''),
                            'txn_ref' => $reference, 'receipt_no' => $info['tracking_id'],
                        ], Auth::email());
                    if (!$done) {
                        $error = "That request was already handled by someone else.";
                    } else {
                        AuditLog::record(
                            'internet.recharge_done', Auth::id(), Auth::email(), $info['email'],
                            'Tracking: ' . $info['tracking_id'] . ' | Ref: ' . $reference
                            . ' | Recharged ' . rupees_label($paidPaise)
                            . ($differs ? ' (approved ' . rupees_label($approvedPaise) . ' | Reason: ' . $paidNote . ')' : '')
                        );
                        Mailer::sendInternetStatusUpdate($info['email'], $info['applicant_name'], $info['tracking_id'], 'Awaiting Receipt', '', $reference, $paidPaise, $paidNote);
                        $message = "Request {$info['tracking_id']} marked recharged (" . rupees_label($paidPaise) . "). The applicant has been asked for the receipt."
                            . ($differs ? " This differs from the approved " . rupees_label($approvedPaise) . "; the applicant has been told why." : '');
                    }
                } catch (InvalidArgumentException $ex) {
                    $error = 'Not marked recharged. ' . $ex->getMessage();
                }
            }

        } elseif ($result === 'failed') {
            if ($notes === '') {
                $error = "Add a note saying why the recharge failed. The reviewers will see it.";
            } elseif ($internetModel->markRechargeFailed($requestId, Auth::email(), $notes)) {
                // No applicant email: this goes back to the reviewers.
                $info = $internetModel->getForNotification($requestId);
                AuditLog::record('internet.recharge_failed', Auth::id(), Auth::email(), $info['email'], 'Tracking: ' . $info['tracking_id'] . ' | ' . $notes);
                app_log("Internet recharge failed: {$info['tracking_id']} by " . Auth::email() . " — $notes");
                $message = "Request {$info['tracking_id']} sent back to the support reviewers.";
            } else {
                $error = "That request was already handled by someone else.";
            }

        } elseif ($result === 'send_back') {
            // Back to the reviewers (e.g. an accidental approval). No applicant email.
            if ($notes === '') {
                $error = "Add a note saying why you are sending this back. The reviewers will see it.";
            } elseif ($internetModel->sendBackToReview($requestId, Auth::email(), $notes)) {
                $info = $internetModel->getForNotification($requestId);
                AuditLog::record('internet.sent_back', Auth::id(), Auth::email(), $info['email'], 'Tracking: ' . $info['tracking_id'] . ' | ' . $notes);
                $noteModel->add('internet', $requestId, Auth::email(), 'Sent back to review by finance: ' . mb_substr($notes, 0, 1500));
                $message = "Request {$info['tracking_id']} sent back to the reviewers. It is in their \"New requests\" list again; the applicant was not emailed.";
            } else {
                $error = "That request was already handled by someone else.";
            }

        } elseif ($result === 'close') {
            if (empty($_POST['receipt_downloaded'])) {
                $error = "Download the receipt and tick the confirmation box before closing. It is deleted from the server afterwards.";
            } elseif ($internetModel->close($requestId, Auth::email(), true)) {
                $info = $internetModel->getForNotification($requestId);
                AuditLog::record('internet.closed', Auth::id(), Auth::email(), $info['email'], 'Tracking: ' . $info['tracking_id'] . ' | Receipt downloaded');
                Mailer::sendInternetStatusUpdate($info['email'], $info['applicant_name'], $info['tracking_id'], 'Closed');
                $message = "Request {$info['tracking_id']} closed. Its receipt will be removed from the server by the scheduled cleanup.";
                $justClosedId = $requestId;
            } else {
                $error = "That request was already handled by someone else.";
            }

        } elseif ($result === 'no_receipt') {
            // The recharge was paid but the applicant never sent a receipt. Final, with a reason that stays internal.
            if ($notes === '') {
                $error = "Add a note saying why you are closing this without a receipt. Only staff see it.";
            } elseif (mb_strlen($notes) > InternetSupportModel::MAX_CLOSE_REASON_LENGTH) {
                $error = "That note is too long (" . InternetSupportModel::MAX_CLOSE_REASON_LENGTH . " characters max).";
            } elseif ($internetModel->closeWithoutReceipt($requestId, Auth::email())) {
                $info = $internetModel->getForNotification($requestId);
                AuditLog::record('internet.closed_no_receipt', Auth::id(), Auth::email(), $info['email'], 'Tracking: ' . $info['tracking_id'] . ' | ' . $notes);
                $paidExpense->noReceipt($info['tracking_id']);
                $noteModel->add('internet', $requestId, Auth::email(), 'Closed without a receipt by finance: ' . mb_substr($notes, 0, 1500));
                Mailer::sendInternetStatusUpdate($info['email'], $info['applicant_name'], $info['tracking_id'], InternetSupportModel::CLOSED_WITHOUT_RECEIPT);
                $message = "Request {$info['tracking_id']} closed without a receipt. The applicant has been told; your note is visible to staff only.";
            } else {
                $error = "That request was already handled by someone else.";
            }

        } elseif ($result === 'bounce') {
            if ($notes === '') {
                $error = "Add a note saying what is wrong with the receipt. The applicant will see it.";
            } else {
                $oldPath = $internetModel->sendBackForReceipt($requestId, Auth::email(), $notes);
                if ($oldPath === false) {
                    $error = "That request was already handled by someone else.";
                } else {
                    finance_discard_file($oldPath);
                    $info = $internetModel->getForNotification($requestId);
                    AuditLog::record('internet.receipt_bounced', Auth::id(), Auth::email(), $info['email'], 'Tracking: ' . $info['tracking_id'] . ' | ' . $notes);
                    Mailer::sendInternetStatusUpdate($info['email'], $info['applicant_name'], $info['tracking_id'], 'Receipt Rejected', $notes);
                    $message = "Receipt for {$info['tracking_id']} sent back to the applicant.";
                }
            }
        }
    }
}

$reimbursementQueue = $reimbursementModel->listForFinanceQueue();
$rechargeQueue      = $internetModel->listForRechargeQueue();
$receiptQueue       = $internetModel->listForReceiptVerification();
$awaitingReceipt    = $internetModel->listAwaitingReceipt();
$overdueReceipts    = count(array_filter($awaitingReceipt, fn($r) => InternetSupportModel::isReceiptOverdue($r['recharged_at'])));

$reimbursementCount = count($reimbursementQueue);
$internetCount      = count($rechargeQueue) + count($receiptQueue);

// No explicit tab: land on the first one that has work waiting.
if ($requestedTab === null) {
    $requestedTab = ($reimbursementCount === 0 && $internetCount > 0) ? 'internet' : 'reimbursement';
}
$tab = $requestedTab;

$e = fn($s) => htmlspecialchars((string) $s);
$expenseChoices = $paidExpense->choices();
$lastRate       = $paidExpense->lastRate();

/** "Record in" and the exchange rate, for the pay and recharge forms. $category is preselected if only one project has it. */
function finance_expense_fields(array $choices, string $rate, string $category = ''): void
{
    $h = fn($v) => htmlspecialchars((string) $v);
    $match = array_keys(array_filter($choices, fn($c) => $c[1] === $category));
    $picked = count($match) === 1 ? $match[0] : '';
    $groups = [];
    foreach ($choices as $value => [$project, $name]) $groups[$project][$value] = $name;
    ?>
    <select name="expense_to" required aria-label="Record in project expenses">
        <option value="">Record in expenses: choose project and category</option>
        <?php foreach ($groups as $project => $options): ?><optgroup label="<?= $h($project) ?>">
            <?php foreach ($options as $value => $name): ?><option value="<?= $h($value) ?>"<?= $value === $picked ? ' selected' : '' ?>><?= $h($project . ': ' . $name) ?></option><?php endforeach; ?>
        </optgroup><?php endforeach; ?>
        <option value="<?= PaidExpense::NONE ?>">Not from a project (do not record)</option>
    </select>
    <input type="text" name="inr_per_usd" inputmode="decimal" value="<?= $h($rate) ?>" placeholder="Exchange rate, ₹ per US$ (needed to record the expense)" aria-label="Exchange rate, rupees per US dollar">
    <?php
}

$todayIst = (new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');

// Sidebar icons (24x24 stroke icons, same set as the workspace).
$ico = [
    'card'    => '<rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/>',
    'wifi'    => '<path d="M5 12.55a11 11 0 0 1 14.08 0"/><path d="M1.42 9a16 16 0 0 1 21.16 0"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/>',
    'archive' => '<polyline points="21 8 21 21 3 21 3 8"/><rect x="1" y="3" width="22" height="5"/><line x1="10" y1="12" x2="14" y2="12"/>',
];

engage_header([
    'title'   => 'Finance queue',
    'heading' => 'Finance queue',
    'lead'    => 'Pay approved claims, recharge approved packs and check receipts.',
    'wide'    => true,
    'slim'    => true,
    'crumbs'  => [],
    'back'    => ['Workspace', '/admin/dashboard'],
]);
?>
<div class="adm-shell">

    <nav class="vtabs" aria-label="Queue">
        <a class="vtab<?= $tab === 'reimbursement' ? ' on' : '' ?>" href="/finance?tab=reimbursement"<?= $tab === 'reimbursement' ? ' aria-current="page"' : '' ?>>
            <svg viewBox="0 0 24 24" aria-hidden="true"><?= $ico['card'] ?></svg>
            <span>Reimbursements</span>
            <span class="vcount<?= $reimbursementCount === 0 ? ' zero' : '' ?>"><?= $reimbursementCount ?></span>
        </a>
        <a class="vtab<?= $tab === 'internet' ? ' on' : '' ?>" href="/finance?tab=internet"<?= $tab === 'internet' ? ' aria-current="page"' : '' ?>>
            <svg viewBox="0 0 24 24" aria-hidden="true"><?= $ico['wifi'] ?></svg>
            <span>Internet support</span>
            <span class="vcount<?= $internetCount === 0 ? ' zero' : '' ?>"><?= $internetCount ?></span>
        </a>
        <?php if ($tab === 'internet'): ?>
            <a class="vsub" href="#recharge"><span>To recharge</span><span><?= count($rechargeQueue) ?></span></a>
            <a class="vsub" href="#receipts"><span>Receipts to check</span><span><?= count($receiptQueue) ?></span></a>
            <a class="vsub" href="#awaiting"><span>Awaiting receipt</span><span><?= count($awaitingReceipt) ?></span></a>
        <?php endif; ?>
        <a class="vtab" href="/finance/contest-prizes"><svg viewBox="0 0 24 24" aria-hidden="true"><?= $ico['card'] ?></svg><span>Contest prizes</span></a>
        <div class="vsep"></div>
        <a class="vtab" href="/finance/closed?tab=<?= $e($tab) ?>">
            <svg viewBox="0 0 24 24" aria-hidden="true"><?= $ico['archive'] ?></svg>
            <span>Closed requests</span>
        </a>
    </nav>

    <div class="adm-main">

    <?php if ($message): ?>
        <div class="alert ok">
            <?= $e($message) ?>
            <?php if ($justPaidRequestId): ?>
                <br><a href="/finance/reimbursements/receipt/<?= (int) $justPaidRequestId ?>" target="_blank" class="u-font-weight-700">⬇ Download payment confirmation (PDF)</a>
            <?php endif; ?>
            <?php if ($justClosedId): ?>
                <br><a href="/finance/internet-support/receipt/<?= (int) $justClosedId ?>" target="_blank" class="u-font-weight-700">⬇ Download receipt (PDF)</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ($error): ?><div class="alert error"><?= $e($error) ?></div><?php endif; ?>

<?php if ($tab === 'reimbursement'): ?>
    <div class="panel-head">
        <h2>Reimbursements</h2>
        <p>Approved claims awaiting payment.</p>
    </div>
    <p class="note">
        Expense details aren't shown here; that review already happened.
        If receipts were attached, download them before marking a request paid, as they are deleted from the server afterwards.
        The amount shown is what the reviewer approved. If you pay a different amount, change it in the form and give a reason: the applicant is told.
    </p>

    <?php if (empty($reimbursementQueue)): ?><div class="empty-note">Nothing awaiting payment.</div><?php endif; ?>

    <?php foreach ($reimbursementQueue as $req): ?>
        <?php $approved = (int) $req['approved_paise']; $claimed = (int) $req['total_amount_paise']; ?>
        <div class="qcard pay">
            <div class="qhead">
                <h3><?= $e($req['applicant_name']) ?> <code>#<?= $e($req['tracking_id']) ?></code></h3>
                <span class="qamount" title="Approved amount"><?= $e(rupees_label($approved)) ?></span>
            </div>

            <div class="kv">
                <div><span>Event</span><strong><?= $e($req['event_name']) ?></strong></div>
                <?php if ($approved !== $claimed): ?>
                    <div><span>Applicant claimed</span><strong><?= $e(rupees_label($claimed)) ?></strong></div>
                <?php endif; ?>
                <?php if ($req['payment_method'] === 'upi'): ?>
                    <div><span>UPI ID</span><strong><?= $e($req['upi_id']) ?></strong></div>
                <?php elseif ($req['payment_method'] === 'bank'): ?>
                    <div><span>Account name</span><strong><?= $e($req['bank_account_name']) ?></strong></div>
                    <div><span>Account number</span><strong><?= $e($req['bank_account_number'] ?? '') ?></strong></div>
                    <div><span>IFSC</span><strong><?= $e($req['bank_ifsc']) ?></strong></div>
                <?php endif; ?>
            </div>

            <?php if (!empty($req['receipts'])): ?>
                <div class="qlinks">
                    <strong>Receipts:</strong>
                    <?php foreach ($req['receipts'] as $n => $path): ?>
                        <a href="<?= $e(engage_upload_url($path)) ?>" target="_blank" download>⬇ Receipt <?= $n + 1 ?></a>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p class="qmeta">No receipts attached.</p>
            <?php endif; ?>

            <p class="qmeta">Approved by <?= $e($req['decided_by']) ?> on <?= $e($req['decided_at']) ?></p>

            <?php internal_notes_block('reimbursement', (int) $req['id'], $noteModel->forRequest('reimbursement', (int) $req['id']), 'result', 'reimbursement'); ?>

            <form method="POST" class="qform">
                <?= CSRF::getInputField() ?>
                <?= CSRF::getSubmitField() ?>
                <input type="hidden" name="queue" value="reimbursement">
                <input type="hidden" name="tab" value="reimbursement">
                <input type="hidden" name="request_id" value="<?= (int) $req['id'] ?>">
                <!-- Required for "Mark paid". "Payment failed" has formnovalidate. -->
                <input type="text" name="payment_reference" required maxlength="255" placeholder="UTR / transaction reference (required to mark paid)">
                <input type="text" name="paid_amount" required inputmode="decimal" value="<?= $e(paise_to_rupees($approved)) ?>" placeholder="Amount you are paying (₹)" title="Amount you are paying (₹). Starts as the approved amount.">
                <input type="text" name="amount_note" maxlength="500" placeholder="Reason, only if this differs from the approved amount (the applicant sees it)">
                <input type="hidden" name="payment_method" value="<?= $e($req['payment_method']) ?>">
                <?php finance_expense_fields($expenseChoices, $lastRate); ?>
                <textarea name="notes" placeholder="Notes (required if marking failed or sending back to review; the reviewers see them)"></textarea>
                <?php if (!empty($req['receipts'])): ?>
                    <label class="confirm">
                        <input type="checkbox" name="receipts_downloaded" value="1">
                        I have downloaded the receipts; OK to delete them from the server
                    </label>
                <?php endif; ?>
                <div class="qactions">
                    <button type="submit" name="result" value="paid" class="btn-ok">Mark paid</button>
                    <button type="submit" name="result" value="failed" formnovalidate class="btn-bad">Payment failed</button>
                    <button type="submit" name="result" value="send_back" formnovalidate class="btn-neutral"
                            data-confirm="Send this request back to the reviewers? It leaves the finance queue until they approve it again. The applicant will NOT be emailed.">Send back to review</button>
                </div>
            </form>
        </div>
    <?php endforeach; ?>

<?php else: ?>
    <div class="panel-head">
        <h2>Internet support</h2>
        <p>Recharges, then receipts to check.</p>
    </div>
    <p class="note">
        Approved requests waiting for a recharge, then receipts waiting to be checked.
        Recharges are listed by the date the applicant's current pack ends, soonest first; older requests with no date come last.
        The reason for a request isn't shown here; the review already happened.
        The amount shown is what the reviewer approved. If the operator's real price is different, enter what you actually recharged and give a reason: the applicant is told.
        Recharged requests still waiting for the applicant's receipt are listed last.
    </p>

    <h2 class="sec-title" id="recharge">To recharge <span class="pill"><?= count($rechargeQueue) ?></span></h2>
    <?php if (empty($rechargeQueue)): ?><div class="empty-note">Nothing awaiting recharge.</div><?php endif; ?>

    <?php foreach ($rechargeQueue as $req): ?>
        <?php $approved = (int) $req['approved_paise']; $requested = (int) $req['package_price_paise']; ?>
        <div class="qcard pay">
            <div class="qhead">
                <h3><?= $e($req['applicant_name']) ?> <code>#<?= $e($req['tracking_id']) ?></code></h3>
                <span class="qamount" title="Approved amount"><?= $e(rupees_label($approved)) ?></span>
            </div>

            <?php if ($req['phone_error']): ?>
                <div class="alert error">
                    <strong>The phone number on this request can't be read</strong> (it was stored damaged),
                    so it can't be recharged. Mark it as failed with a note. A reviewer can then reject it,
                    and the volunteer can submit a new request straight away.
                </div>
            <?php else: ?>
                <div class="kv">
                    <div><span>Mobile number</span><strong class="big"><?= $e($req['phone']) ?></strong></div>
                    <div><span>Operator</span><strong><?= $e($req['operator']) ?></strong></div>
                    <div><span>Pack</span><strong><?= $e($req['package_name']) ?><?= $req['package_validity_days'] ? ' · ' . (int) $req['package_validity_days'] . ' days' : '' ?></strong></div>
                    <div>
                        <span>Current pack ends</span>
                        <?php if (empty($req['current_pack_ends_on'])): ?>
                            <strong class="u-color-var-muted">Not given</strong>
                        <?php else: ?>
                            <strong<?= $req['current_pack_ends_on'] <= $todayIst ? ' class="u-text-accent"' : '' ?>>
                                <?= $e(date('j M Y', strtotime((string) $req['current_pack_ends_on']))) ?>
                                <?= $req['current_pack_ends_on'] < $todayIst ? ' (already ended)' : ($req['current_pack_ends_on'] === $todayIst ? ' (ends today)' : '') ?>
                            </strong>
                        <?php endif; ?>
                    </div>
                    <?php if ($approved !== $requested): ?>
                        <div><span>Applicant stated</span><strong><?= $e(rupees_label($requested)) ?></strong></div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <p class="qmeta">
                The applicant stated this pack and price<?= $approved !== $requested ? '; the reviewer approved a different amount' : '' ?>.
                Confirm the operator's actual price before recharging. If you recharge a different amount than approved,
                enter it below and give a reason.<br>
                Approved by <?= $e($req['decided_by']) ?> on <?= $e($req['decided_at']) ?> UTC
            </p>

            <?php internal_notes_block('internet', (int) $req['id'], $noteModel->forRequest('internet', (int) $req['id']), 'result', 'internet'); ?>

            <form method="POST" class="qform">
                <?= CSRF::getInputField() ?>
                <?= CSRF::getSubmitField() ?>
                <input type="hidden" name="queue" value="internet">
                <input type="hidden" name="tab" value="internet">
                <input type="hidden" name="request_id" value="<?= (int) $req['id'] ?>">
                <?php if (!$req['phone_error']): ?>
                    <!-- Required for "Recharge done"; "Recharge failed" has formnovalidate. -->
                    <input type="text" name="recharge_reference" required maxlength="255" placeholder="Operator reference / transaction ID (required when done)">
                    <input type="text" name="paid_amount" required inputmode="decimal" value="<?= $e(paise_to_rupees($approved)) ?>" placeholder="Amount you recharged (₹)" title="Amount you recharged (₹). Starts as the approved amount.">
                    <input type="text" name="amount_note" maxlength="500" placeholder="Reason, only if this differs from the approved amount (the applicant sees it)">
                    <input type="hidden" name="operator" value="<?= $e($req['operator']) ?>">
                    <?php finance_expense_fields($expenseChoices, $lastRate, PaidExpense::INTERNET_CATEGORY); ?>
                <?php endif; ?>
                <textarea name="notes" placeholder="Notes (required if recharge failed or sending back to review; the reviewers see them)"></textarea>
                <div class="qactions">
                    <?php if (!$req['phone_error']): ?>
                        <button type="submit" name="result" value="done" class="btn-ok">Recharge done</button>
                    <?php endif; ?>
                    <button type="submit" name="result" value="failed" formnovalidate class="btn-bad">Recharge failed</button>
                    <button type="submit" name="result" value="send_back" formnovalidate class="btn-neutral"
                            data-confirm="Send this request back to the reviewers? It leaves the finance queue until they approve it again. The applicant will NOT be emailed.">Send back to review</button>
                </div>
            </form>
        </div>
    <?php endforeach; ?>

    <h2 class="sec-title" id="receipts">Receipts to check <span class="pill u-tone-c2410c"><?= count($receiptQueue) ?></span></h2>
    <?php if (empty($receiptQueue)): ?><div class="empty-note">No receipts waiting.</div><?php endif; ?>

    <?php foreach ($receiptQueue as $req): ?>
        <?php $paid = (int) $req['paid_paise']; $approved = (int) $req['approved_paise']; ?>
        <div class="qcard check">
            <div class="qhead">
                <h3><?= $e($req['applicant_name']) ?> <code>#<?= $e($req['tracking_id']) ?></code></h3>
                <span class="qamount" title="Amount recharged"><?= $e(rupees_label($paid)) ?></span>
            </div>

            <div class="kv">
                <div><span>Mobile number</span><strong><?= $req['phone_error'] ? '(phone unreadable)' : $e($req['phone']) ?></strong></div>
                <div><span>Operator / pack</span><strong><?= $e($req['operator']) ?> — <?= $e($req['package_name']) ?></strong></div>
                <div><span>Recharge reference</span><strong><?= $e((string) $req['recharge_reference']) ?></strong></div>
                <?php if ($paid !== $approved): ?>
                    <div><span>Approved amount</span><strong><?= $e(rupees_label($approved)) ?></strong></div>
                <?php endif; ?>
            </div>

            <div class="qlinks">
                <?php if ($req['receipt_path'] !== ''): ?>
                    <a href="<?= $e(engage_upload_url($req['receipt_path'])) ?>" target="_blank" download>⬇ Download receipt</a>
                <?php else: ?>
                    <span class="u-color-var-muted">Receipt file is missing.</span>
                <?php endif; ?>
                <span class="u-color-var-muted">Uploaded <?= $e((string) $req['receipt_submitted_at']) ?> UTC</span>
            </div>

            <?php internal_notes_block('internet', (int) $req['id'], $noteModel->forRequest('internet', (int) $req['id']), 'result', 'internet'); ?>

            <form method="POST" class="qform">
                <?= CSRF::getInputField() ?>
                <?= CSRF::getSubmitField() ?>
                <input type="hidden" name="queue" value="internet">
                <input type="hidden" name="tab" value="internet">
                <input type="hidden" name="request_id" value="<?= (int) $req['id'] ?>">
                <textarea name="notes" placeholder="Notes (required to send the receipt back; the applicant sees them)"></textarea>
                <label class="confirm">
                    <input type="checkbox" name="receipt_downloaded" value="1">
                    I have downloaded the receipt; OK to delete it from the server
                </label>
                <div class="qactions">
                    <button type="submit" name="result" value="close" class="btn-ok">Verify &amp; close</button>
                    <button type="submit" name="result" value="bounce" class="btn-bad">Send receipt back</button>
                </div>
            </form>
        </div>
    <?php endforeach; ?>

    <h2 class="sec-title" id="awaiting">Awaiting receipt
        <span class="pill"><?= count($awaitingReceipt) ?></span>
        <?php if ($overdueReceipts > 0): ?><span class="pill u-tone-c2410c"><?= (int) $overdueReceipts ?> overdue</span><?php endif; ?>
    </h2>
    <p class="note">
        Recharged, and the applicant has not uploaded a receipt yet. Requests waiting <?= (int) InternetSupportModel::RECEIPT_OVERDUE_DAYS ?> days or more are marked overdue.
        If a receipt is not coming, close the request without one: the applicant is told and can make a new request.
        Your note is kept for staff only.
    </p>
    <?php if (empty($awaitingReceipt)): ?><div class="empty-note">No recharged requests are waiting for a receipt.</div><?php endif; ?>

    <?php foreach ($awaitingReceipt as $req):
        $waited  = InternetSupportModel::daysWaiting($req['recharged_at']);
        $overdue = InternetSupportModel::isReceiptOverdue($req['recharged_at']);
        ?>
        <div class="qcard check">
            <div class="qhead">
                <h3><?= $e($req['applicant_name']) ?> <code>#<?= $e($req['tracking_id']) ?></code></h3>
                <span class="qamount" title="Amount recharged"><?= $e(rupees_label((int) $req['paid_paise'])) ?></span>
            </div>

            <div class="kv">
                <div><span>Operator / pack</span><strong><?= $e($req['operator']) ?> — <?= $e($req['package_name']) ?></strong></div>
                <div><span>Recharge reference</span><strong><?= $e((string) $req['recharge_reference']) ?></strong></div>
                <div><span>Waiting</span><strong<?= $overdue ? ' class="u-text-overdue"' : '' ?>><?= $waited === null ? 'Unknown' : (int) $waited . ($waited === 1 ? ' day' : ' days') ?><?= $overdue ? ' (overdue)' : '' ?></strong></div>
                <?php if (!empty($req['finance_notes'])): ?>
                    <div><span>Last receipt was sent back</span><strong><?= $e($req['finance_notes']) ?></strong></div>
                <?php endif; ?>
            </div>

            <?php internal_notes_block('internet', (int) $req['id'], $noteModel->forRequest('internet', (int) $req['id']), 'result', 'internet'); ?>

            <form method="POST" class="qform" data-confirm="Close this request without a receipt? The applicant will be told and can make a new request.">
                <?= CSRF::getInputField() ?>
                <?= CSRF::getSubmitField() ?>
                <input type="hidden" name="queue" value="internet">
                <input type="hidden" name="tab" value="internet">
                <input type="hidden" name="request_id" value="<?= (int) $req['id'] ?>">
                <textarea name="notes" required maxlength="<?= (int) InternetSupportModel::MAX_CLOSE_REASON_LENGTH ?>" placeholder="Why close without a receipt? (required; staff only, the applicant does not see it)"></textarea>
                <div class="qactions">
                    <button type="submit" name="result" value="no_receipt" class="btn-neutral">Close without receipt</button>
                </div>
            </form>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

    </div><!-- /.adm-main -->
</div><!-- /.adm-shell -->
<?php engage_footer(); ?>
