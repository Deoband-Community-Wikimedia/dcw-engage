<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/wikitext.php';
require_once __DIR__ . '/../../includes/app_log.php';
require_once __DIR__ . '/../../includes/member_session.php';
require_once __DIR__ . '/../../includes/member_requests.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../models/MemberAuthModel.php';
require_once __DIR__ . '/../../models/InternetSupportModel.php';
require_once __DIR__ . '/../../models/ReimbursementSettingsModel.php';
require_once __DIR__ . '/../../models/ReimbursementModel.php';
require_once __DIR__ . '/../../models/MemberProfileModel.php';
require_once __DIR__ . '/../../models/CommunityRecordsModel.php';

/**
 * DCW Engage - unified support entry point (/member/support).
 *
 * MEMBERS ONLY. A volunteer signs in with their Member ID and password (/member/login), and the
 * email on their membership is used for every request, so there is no email verification step:
 * the login already proves who they are. Old ?verify= links still in inboxes are simply ignored.
 *
 * One page, then the member picks what they need. Type is chosen with ?type=internet|reimbursement.
 * All validation, privacy rules and state machines stay in InternetSupportModel / ReimbursementModel;
 * this file only does routing, sign-in checks and rendering.
 *
 * Internet support also needs a Wikimedia username that a reviewer or coordinator has verified
 * (member_profile). The username on the request always comes from that profile, never from the form.
 *
 * REIMBURSEMENT: when the form comes back with an error, the expense rows (category, description,
 * amount) are put back from what was posted, and uploaded receipts are KEPT. A browser never lets a
 * page refill a file input, so a receipt that already reached the server is held as a "pending
 * receipt" in the member's session (token => file path) and the form carries only the random token.
 * A path is never accepted from the form, so one member cannot point a row at another member's file.
 * Pending files are deleted when they are replaced or removed, when the claim is saved (they then
 * belong to the request), and when they have sat unused for RECEIPT_PENDING_TTL.
 *
 * The old /support URL is kept as a redirect stub (support.php at the site root).
 */

/**
 * true  = only members whose membership is active (approved and not expired) can request support.
 * false = any signed-in member can.
 */
const SUPPORT_REQUIRES_ACTIVE_MEMBER = true;

/** Session key holding receipts that were uploaded but not yet attached to a saved claim. */
const RECEIPT_PENDING_KEY = 'reimbursement_pending_receipts';

/** A pending receipt nobody came back for is deleted after this many seconds. */
const RECEIPT_PENDING_TTL = 86400;

$internetModel      = new InternetSupportModel();
$reimbursementModel = new ReimbursementModel();
$internetSettings   = $internetModel->getSettings();
$reimbursementSettings = (new ReimbursementSettingsModel())->get();

// Which kinds of support are currently switched on.
$typeOpen = [
    'internet'      => $internetModel->isOpen(),
    'reimbursement' => (bool) ($reimbursementSettings && $reimbursementSettings['is_active']),
];

// Nothing open at all: behave like the old pages did when switched off.
if (!in_array(true, $typeOpen, true)) {
    http_response_code(404);
    require __DIR__ . '/../forms/not_found.php';
    die();
}

// ------------------------------------------------------------------
// Members only: not signed in means off to /member/login (and back here afterwards).
// ------------------------------------------------------------------
MemberSession::requireLogin();
$member = MemberSession::current();
// Any active membership under this Member ID counts (same rule as the dashboard tiles).
$memberActive = !SUPPORT_REQUIRES_ACTIVE_MEMBER || MemberSession::isActive();

// The member's own email is used for every request (it replaces the old email verification).
$verifiedEmail = $memberActive ? strtolower((string) $member['email']) : '';
$memberName = (string) ($member['full_name'] ?? '');

// The member's verified Wikimedia username ('' if none). Internet support needs one.
$verifiedUsername = '';
if ($memberActive) {
    try {
        $verifiedUsername = (new MemberProfileModel())->verifiedUsername((string) $member['member_id']);
    } catch (Throwable $e) {
        app_log('Engage support profile lookup failed: ' . $e->getMessage());
    }
}

// Conversation Hour attendance and the technical list are ALWAYS checked on the server. If the
// lookup fails, the form is not offered (fail closed): there is no self-declared fallback.
$elig = null;
$chError = false;
if ($memberActive && $verifiedUsername !== '') {
    try {
        $elig = (new CommunityRecordsModel())->eligibilityFor((string) $member['member_id'], $verifiedUsername);
    } catch (Throwable $e) {
        app_log('Engage support eligibility lookup failed: ' . $e->getMessage());
        $chError = true;
    }
}

$typeMeta = [
    'internet' => [
        'title' => 'Internet support',
        'blurb' => 'Financial assistance for a data pack so you can stay active in your contributions.',
    ],
    'reimbursement' => [
        'title' => 'Reimbursement',
        'blurb' => 'Claim reimbursement for expenses incurred towards a DCW-aligned event.',
    ],
];

// ------------------------------------------------------------------
// Which type is the person on? A submission decides for itself; otherwise ?type=.
// ------------------------------------------------------------------
$action = $_SERVER['REQUEST_METHOD'] === 'POST' ? (string) ($_POST['action'] ?? '') : '';
$requested = (string) ($_GET['type'] ?? '');
if ($action === 'submit_internet_request') {
    $requested = 'internet';
} elseif ($action === 'submit_reimbursement') {
    $requested = 'reimbursement';
}
$requestedClosed = isset($typeOpen[$requested]) && !$typeOpen[$requested];
$type = (isset($typeOpen[$requested]) && $typeOpen[$requested]) ? $requested : null;

$errors = [];
$success = null;
$successType = null;

// ------------------------------------------------------------------
// Submission: internet support
// ------------------------------------------------------------------
if ($action === 'submit_internet_request' && $type === 'internet') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) {
        engage_forbidden('This page expired. Go back, reload it and try again.', '/member/dashboard', 'Back to my dashboard');
    }

    if ($verifiedEmail === '') {
        $errors['system'] = "Support requests are exclusively for members with an active membership.";
    } elseif ($verifiedUsername === '') {
        $errors['system'] = "Please add and verify your Wikimedia username on your profile before requesting internet support.";
    } elseif ($chError || $elig === null) {
        $errors['system'] = "We are unable to verify your Conversation Hour attendance at the moment. Please try again shortly.";
    } else {
        try {
            $applicantName = trim($_POST['applicant_name'] ?? '');

            // Eligibility and narrative answers are validated inside the model,
            // so the rules live in one place.
            AuditLog::activity('internet.request_submitted', (string) $member['member_id'],
                'attended=' . var_export($elig['attended_ch'] ?? null, true) . ' tech=' . var_export($elig['tech'] ?? null, true), (string) $member['member_id']);
            $result = $internetModel->createRequest(
                $verifiedEmail,
                $applicantName,
                $_POST['phone'] ?? '',
                $_POST['operator'] ?? '',
                $_POST['package_name'] ?? '',
                $_POST['amount'] ?? '',
                $_POST['validity_days'] ?? '',
                $_POST['reason'] ?? '',
                [
                    'wikimedia_username' => $verifiedUsername,   // from the verified profile, not the form
                    'member_id'          => (string) $member['member_id'],   // the model re-checks attendance with this
                    'edits_80'           => $_POST['edits_80'] ?? '',   // the only self-declared answer; attendance and technical status come from staff records inside the model
                    'contributions'      => $_POST['contributions'] ?? '',
                    'plans'              => $_POST['plans'] ?? '',
                    'pack_ends_on'       => $_POST['pack_ends_on'] ?? '',
                ]
            );

            try {
                (new CommunityRecordsModel())->saveSnapshot($result['tracking_id'], (string) $member['member_id'], $elig, (string) ($_POST['edits_80'] ?? ''));
            } catch (Throwable $e) {
                app_log('Eligibility snapshot failed for ' . $result['tracking_id'] . ': ' . $e->getMessage());
            }

            require_once __DIR__ . '/../../includes/mailer.php';
            Mailer::sendInternetReceived($verifiedEmail, $applicantName, $result['tracking_id']);

            $success = $result;
            $successType = 'internet';
        } catch (\InvalidArgumentException $e) {
            $errors['system'] = $e->getMessage();
        } catch (Exception $e) {
            app_log("Internet support submission failed for <$verifiedEmail>: " . $e->getMessage());
            $errors['system'] = "An error occurred while submitting your request. Please try again.";
        }
    }
}

// ------------------------------------------------------------------
// Pending receipts (reimbursement): uploaded files held between a failed submit and the retry
// ------------------------------------------------------------------

/** Delete one stored upload. Only ever touches files under uploads/, whatever the string says. */
function reimbursementDeleteUpload($path) {
    if (is_string($path) && strpos($path, 'uploads/') === 0 && strpos($path, '..') === false) {
        $full = __DIR__ . '/../../' . $path;
        if (is_file($full)) {
            @unlink($full);
        }
    }
}

/** Pending receipts from the session, with the expired ones deleted. */
function reimbursementPendingLoad() {
    $all = $_SESSION[RECEIPT_PENDING_KEY] ?? [];
    if (!is_array($all)) {
        $all = [];
    }
    $now = time();
    foreach ($all as $token => $entry) {
        $valid = is_array($entry) && !empty($entry['path']);
        if (!$valid || ($now - (int) ($entry['at'] ?? 0)) > RECEIPT_PENDING_TTL) {
            if ($valid) {
                reimbursementDeleteUpload($entry['path']);
            }
            unset($all[$token]);
        }
    }
    $_SESSION[RECEIPT_PENDING_KEY] = $all;
    return $all;
}

// Rows to put back into the form after an error (category, description, amount, kept receipt).
// Payment details are deliberately not part of this: they are never echoed back.
$formRows = [];

if ($type === 'reimbursement' && $action !== 'submit_reimbursement') {
    reimbursementPendingLoad();   // housekeeping: drop expired leftovers whenever the page is opened
}

// ------------------------------------------------------------------
// Submission: reimbursement
// ------------------------------------------------------------------
if ($action === 'submit_reimbursement' && $type === 'reimbursement') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) {
        engage_forbidden('This page expired. Go back, reload it and try again.', '/member/dashboard', 'Back to my dashboard');
    }

    $eventName = ReimbursementModel::normalizeEventName($_POST['event_name'] ?? '');
    $eventDate = trim($_POST['event_date'] ?? '');
    $dcwEvent  = $_POST['dcw_event'] ?? '';

    if ($verifiedEmail === '') {
        $errors['system'] = "Support requests are exclusively for members with an active membership.";
    } else {
        // Checks that do not depend on the expenses. They are only REPORTED after the expense rows and
        // receipts have been handled, so a member who trips one still keeps what they entered.
        $preError = null;
        if ($dcwEvent === '') {
            $preError = "Please indicate whether this was a DCW-aligned, DCW-organised, or DCW-associated event.";
        } elseif ($dcwEvent !== 'yes') {
            $preError = "Reimbursements are only permissible for events that are DCW-aligned, DCW-organised, or DCW-associated.";
        } elseif ($eventName === '') {
            $preError = "Please enter the event name.";
        } elseif ($reimbursementModel->hasOpenOrPaidRequest($verifiedEmail, $eventName)) {
            $preError = "You already have a reimbursement request registered for \"" . $eventName . "\".";
        }

        require_once __DIR__ . '/../../models/FileUploader.php';

        $memberId     = (string) $member['member_id'];
        $categories   = is_array($_POST['line_item_category'] ?? null) ? $_POST['line_item_category'] : [];
        $descriptions = is_array($_POST['line_item_description'] ?? null) ? $_POST['line_item_description'] : [];
        $amounts      = is_array($_POST['line_item_amount'] ?? null) ? $_POST['line_item_amount'] : [];
        $tokens       = is_array($_POST['line_item_receipt_token'] ?? null) ? $_POST['line_item_receipt_token'] : [];

        $pending    = reimbursementPendingLoad();
        $usedTokens = [];     // pending receipts that a row still points at
        $lineItems  = [];
        $rowError   = null;

        // One ID per claim, used in its receipt file names. Receipts kept from a failed attempt remember it,
        // so a retry uses the same one. It comes from the session only, never from the form.
        $claimId = '';
        foreach ($pending as $entry) {
            if (($entry['member_id'] ?? '') === $memberId && !empty($entry['ref'])) {
                $claimId = (string) $entry['ref'];
                break;
            }
        }

        try {
            $fileUploader = new FileUploader();
            $rowCount = count($categories);

            for ($i = 0; $i < $rowCount; $i++) {
                $category     = trim((string) ($categories[$i] ?? ''));
                $description  = trim((string) ($descriptions[$i] ?? ''));
                $amountRupees = trim((string) ($amounts[$i] ?? ''));

                // A receipt this row already holds from an earlier attempt. Only a token that is in
                // THIS member's own pending list counts; anything else is ignored.
                $token = is_string($tokens[$i] ?? null) ? $tokens[$i] : '';
                if ($token === '' || !preg_match('/^[a-f0-9]{32}$/', $token)
                    || !isset($pending[$token]) || ($pending[$token]['member_id'] ?? '') !== $memberId) {
                    $token = '';
                }

                $fileKey = "line_item_receipt_$i";
                $hasNewFile = !empty($_FILES[$fileKey]['name']);

                // Skip a fully-empty trailing row (no fields, no receipt).
                if ($category === '' && $description === '' && $amountRupees === '' && !$hasNewFile && $token === '') {
                    continue;
                }

                // Receipts are optional. A new file replaces the one kept from before.
                // The file name carries the claim's tracking ID, never a name, email or Member ID.
                if ($hasNewFile) {
                    try {
                        if ($claimId === '') {
                            $claimId = $reimbursementModel->reserveTrackingId();
                        }
                        $path = $fileUploader->handleUpload($_FILES[$fileKey], $fileKey, $claimId) ?: '';
                        if ($path !== '') {
                            if ($token !== '') {
                                reimbursementDeleteUpload($pending[$token]['path']);
                                unset($pending[$token]);
                            }
                            $token = bin2hex(random_bytes(16));
                            $pending[$token] = [
                                'member_id' => $memberId,
                                'path'      => $path,
                                'name'      => mb_substr(basename((string) $_FILES[$fileKey]['name']), 0, 120),
                                'at'        => time(),
                                'ref'       => $claimId,
                            ];
                        }
                    } catch (Exception $e) {
                        // Bad type, too big, etc. The row keeps whatever receipt it had before.
                        app_log("Reimbursement receipt upload failed for member $memberId (row " . ($i + 1) . '): ' . $e->getMessage());
                        if ($rowError === null) {
                            $rowError = "Row " . ($i + 1) . " receipt: " . $e->getMessage();
                        }
                    }
                }

                $receiptPath = '';
                $receiptName = '';
                if ($token !== '') {
                    $usedTokens[$token] = true;
                    $receiptPath = $pending[$token]['path'];
                    $receiptName = (string) ($pending[$token]['name'] ?? '');
                }

                $formRows[] = [
                    'category'      => $category,
                    'description'   => $description,
                    'amount'        => $amountRupees,
                    'receipt_token' => $token,
                    'receipt_name'  => $receiptName,
                ];

                // Same parser as the resubmit flow, so an amount can't pass here and fail there.
                $paise = ReimbursementModel::rupeesToPaise($amountRupees);
                if ($category === '' || $description === '' || $paise === null || $paise <= 0) {
                    if ($rowError === null) {
                        $rowError = "Row " . ($i + 1) . ": category, description, and a positive amount are mandatory fields.";
                    }
                    continue;
                }

                $lineItems[] = [
                    'category'     => $category,
                    'description'  => $description,
                    'amount_paise' => $paise,
                    'receipt_path' => $receiptPath,
                ];
            }

            // Pending receipts no row points at any more (replaced, removed, or row deleted) go now.
            foreach ($pending as $t => $entry) {
                if (($entry['member_id'] ?? '') === $memberId && !isset($usedTokens[$t])) {
                    reimbursementDeleteUpload($entry['path']);
                    unset($pending[$t]);
                }
            }
            $_SESSION[RECEIPT_PENDING_KEY] = $pending;

            if ($preError !== null) {
                throw new \InvalidArgumentException($preError);
            }
            if ($rowError !== null) {
                throw new \InvalidArgumentException($rowError);
            }

            $payment = [
                'method'                      => $_POST['payment_method'] ?? '',
                'upi_id'                      => $_POST['upi_id'] ?? '',
                'bank_account_name'           => $_POST['bank_account_name'] ?? '',
                'bank_account_number'         => $_POST['bank_account_number'] ?? '',
                'bank_account_number_confirm' => $_POST['bank_account_number_confirm'] ?? '',
                'bank_ifsc'                   => $_POST['bank_ifsc'] ?? '',
            ];

            $applicantName = trim($_POST['applicant_name'] ?? '');

            $result = $reimbursementModel->createRequest(
                $reimbursementSettings, $verifiedEmail, $applicantName, $eventName, $eventDate, $payment, $lineItems, $claimId
            );

            // Saved. The files now belong to the request, so they leave the pending list WITHOUT being deleted.
            foreach (array_keys($usedTokens) as $t) {
                unset($_SESSION[RECEIPT_PENDING_KEY][$t]);
            }
            $formRows = [];
            $success = $result;
            $successType = 'reimbursement';

            // The claim exists at this point, so a mail problem must not turn into a "please try again".
            try {
                require_once __DIR__ . '/../../includes/mailer.php';
                Mailer::sendReimbursementReceived($verifiedEmail, $applicantName, $result['tracking_id'], $eventName);
            } catch (Throwable $e) {
                app_log("Reimbursement confirmation email failed for {$result['tracking_id']}: " . $e->getMessage());
            }
        } catch (\InvalidArgumentException $e) {
            // Rows and receipts stay: they are put back into the form below.
            $errors['system'] = $e->getMessage();
        } catch (Exception $e) {
            app_log("Reimbursement submission failed for <$verifiedEmail> (event: $eventName): " . $e->getMessage());
            $errors['system'] = "An error occurred while submitting your request. Please try again.";
        }
    }
}

// ------------------------------------------------------------------
// View state
// ------------------------------------------------------------------
$old = function ($key) {
    return htmlspecialchars((string) ($_POST[$key] ?? ''));
};
// The name field starts with the member's name from their membership.
$oldName = function () use ($memberName) {
    return htmlspecialchars((string) ($_POST['applicant_name'] ?? $memberName));
};
$checked = function ($key, $value) {
    return (($_POST[$key] ?? '') === $value) ? 'checked' : '';
};
// Reimbursement: keep the non-sensitive answers after a validation error. Bank/UPI details are
// deliberately not echoed back; the expense rows and kept receipts are (see $formRows).
$postedDcw    = (string) ($_POST['dcw_event'] ?? '');
$postedMethod = (string) ($_POST['payment_method'] ?? 'upi');
if (!in_array($postedMethod, ['upi', 'bank'], true)) $postedMethod = 'upi';

// Why a signed-in member who is not active cannot continue.
$inactiveReason = '';
if (!$memberActive) {
    $inactiveReason = (($member['status'] ?? '') === 'active')
        ? 'Your membership expired on ' . MemberAuthModel::formatIst((string) $member['expires_at'], 'j M Y') . '.'
        : 'Your membership is currently not active.';
}

// Internet support
$maxAmountRupees = $internetSettings ? (int) ($internetSettings['max_amount_paise'] / 100) : 0;
// Members only answer the edits question. Conversation Hours and technical status come from staff records.
$askQuestions = [
    'edits_80' => 'Have you made 80 or more edits to Wikimedia projects in the past month, excluding automated tools such as Depictor?',
];
// They can't qualify by either route (not on the technical list, and not at all of the last 3
// sessions): ask nothing and block the form straight away. The server still re-checks.
$chBlocked = $elig !== null && empty($elig['tech']) && empty($elig['attended_ch']);
if ($chBlocked) $askQuestions = [];

// Internet support: the date picker for "when does your current pack end" uses the same window the
// model enforces (InternetSupportModel::cleanPackEndDate), in India time.
$_tz = new DateTimeZone('Asia/Kolkata');
$_today = new DateTimeImmutable('today', $_tz);
$packEndMin = $_today->modify('-' . InternetSupportModel::PACK_END_MAX_PAST_DAYS . ' days')->format('Y-m-d');
$packEndMax = $_today->modify('+' . InternetSupportModel::PACK_END_MAX_AHEAD_DAYS . ' days')->format('Y-m-d');
$packNoticeDays = (int) InternetSupportModel::PREFERRED_NOTICE_DAYS;

// Reimbursement: same India-time window the model enforces, used only to bound the date picker.
$maxEventDate = $_today->format('Y-m-d');
$minEventDate = $_today->modify('-' . ReimbursementModel::CLAIM_WINDOW_DAYS . ' days')->format('Y-m-d');
$upiMaxRupees = ReimbursementModel::UPI_MAX_PAISE / 100;

$pageHeading = $type ? $typeMeta[$type]['title'] . ' request' : 'Request support';

// Icons and accent colours for the type cards.
$icons = [
    'wifi' => '<path d="M5 12.55a11 11 0 0 1 14.08 0"/><path d="M1.42 9a16 16 0 0 1 21.16 0"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/>',
    'card' => '<rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/>',
];
$typeStyle = [
    'internet'      => ['tone' => '#0f766e', 'icon' => 'wifi'],
    'reimbursement' => ['tone' => '#106b9a', 'icon' => 'card'],
];

engage_header([
    'title'   => $pageHeading,
    'heading' => $pageHeading,
    'kicker'  => 'Member support',
    'lead'    => $type ? $typeMeta[$type]['blurb'] : 'Select the type of support you require.',
    'member'  => $member,
    'tools'   => engage_member_menu($member, ['current' => '/member/support']),
    'crumbs'  => $type
        ? [['Home', '/'], ['My dashboard', '/member/dashboard'], ['Support', '/member/support'], [$typeMeta[$type]['title']]]
        : [['Home', '/'], ['My dashboard', '/member/dashboard'], ['Support']],
]);
?>

<?php if (!$memberActive): ?>
    <div class="fcard">
        <div class="alert error" style="margin:0;">
            <?= htmlspecialchars($inactiveReason) ?>
            Support requests are exclusively for members with an active membership.
            <a href="/membership" style="color:#991b1b;">Renew your membership</a> to proceed.
        </div>
    </div>

<?php elseif ($success): ?>
    <div class="fcard">
        <div class="result">
            <h3>Request submitted successfully</h3>
            Your tracking ID is <code><?= htmlspecialchars($success['tracking_id']) ?></code>.<br>
            A confirmation has been emailed to you. You can track this request at any time from
            <a href="<?= htmlspecialchars(member_request_url($success['tracking_id'])) ?>">your dashboard</a><?= $successType === 'reimbursement' ? " (we will also email you once it has been reviewed)." : '.' ?>
            <?= engage_next_steps($successType === 'reimbursement'
                ? [
                    'A reviewer will check your claim. They may approve it, reject it or send it back to you with a question.',
                    'If it is sent back, reply within 7 days, or it is closed.',
                    'Once approved, finance pays it and you will see the status change on your dashboard.',
                ]
                : [
                    'A reviewer will check your request. They may approve it, reject it or ask you for more information.',
                    'Once it is approved, finance recharges the connection.',
                    'You will then be asked to upload the recharge receipt; the request is not finished until finance accepts it.',
                ]) ?>
        </div>
        <a class="back-link" href="/member/dashboard">&larr; Return to my dashboard</a>
    </div>

<?php elseif ($type === null): ?>
    <?php if ($requestedClosed): ?>
        <div class="fcard" style="max-width:none; padding:18px 22px;">
            <div class="alert error" style="margin:0;">
                <?= htmlspecialchars($typeMeta[$requested]['title']) ?> requests are currently closed.
            </div>
        </div>
    <?php endif; ?>
    <div class="grid">
        <?php foreach ($typeMeta as $key => $meta): $open = $typeOpen[$key]; $st = $typeStyle[$key]; ?>
            <<?= $open ? 'a href="/member/support?type=' . urlencode($key) . '"' : 'div' ?>
                class="prog<?= $open ? '' : ' off' ?>" style="--tone: <?= $st['tone'] ?>;">
                <span class="tag"><?= $open ? 'Open' : 'Closed' ?></span>
                <span class="tick"><svg viewBox="0 0 24 24" aria-hidden="true"><?= $icons[$st['icon']] ?></svg></span>
                <h3><?= htmlspecialchars($meta['title']) ?></h3>
                <p><?= htmlspecialchars($meta['blurb']) ?></p>
                <?php if ($open): ?><span class="go">Start request <span aria-hidden="true">→</span></span><?php endif; ?>
            </<?= $open ? 'a' : 'div' ?>>
        <?php endforeach; ?>
    </div>
    <p style="text-align:center; margin-top:22px; font-size:14px; color:var(--muted);">
        You can monitor your requests from your <a href="/member/dashboard" style="color:var(--primary); font-weight:600;">dashboard</a>.
    </p>

<?php else: ?>
    <div class="fcard">
        <a class="back-link" href="/member/support">&larr; Select a different type of support</a>

        <?php if (!empty($errors['system'])): ?>
            <div class="alert error"><?= htmlspecialchars($errors['system']) ?></div>
        <?php endif; ?>

        <?php if ($type === 'internet'): ?>
            <p class="intro">
                A reviewer will verify the request, our finance team will process the recharge, and you will then need to upload the
                operator receipt to complete the process. You may submit one request every
                <?= (int) InternetSupportModel::MIN_DAYS_BETWEEN_REQUESTS ?> days.
                Please apply at least <?= $packNoticeDays ?> days prior to the expiration of your current data pack.
            </p>

            <?php if ($verifiedUsername === ''): ?>
                <div class="alert error" style="margin:0;">
                    <strong>Please verify your Wikimedia username first.</strong>
                    Reviewers cross-check your contributions against it. Add your username on your
                    <a href="/member/profile" style="color:#991b1b;">profile page</a>; once verified by a reviewer or coordinator,
                    this form will automatically open.
                </div>
            <?php elseif ($chError || $elig === null): ?>
                <div class="alert error" style="margin:0;">
                    <strong>We are unable to verify your Conversation Hour attendance at the moment.</strong>
                    Please try again shortly.
                </div>
            <?php else: ?>
            <form method="POST" action="/member/support?type=internet">
                <?= CSRF::getInputField() ?>
                <input type="hidden" name="action" value="submit_internet_request">

                <fieldset class="group">
                    <legend>Eligibility</legend>
                    <?php foreach ($askQuestions as $name => $label): ?>
                        <div class="field">
                            <span class="lbl" id="ask-<?= htmlspecialchars($name) ?>"><?= htmlspecialchars($label) ?> <span class="req-star">*</span></span>
                            <div class="choices" role="radiogroup" aria-labelledby="ask-<?= htmlspecialchars($name) ?>">
                                <label><input type="radio" name="<?= $name ?>" value="yes" required <?= $checked($name, 'yes') ?>> Yes</label>
                                <label><input type="radio" name="<?= $name ?>" value="no" <?= $checked($name, 'no') ?>> No</label>
                            </div>
                        </div>
                    <?php endforeach; ?>
                        <div class="field">
                            <span class="lbl">Conversation Hours (verified by us)</span>
                            <ul style="list-style:none; margin:6px 0 0; padding:0;">
                            <?php foreach ($elig['sessions'] as $s): ?>
                                <li style="margin:4px 0;">
                                    <?= $s['status'] === 'present' ? '&#10003;' : ($s['status'] === 'excused' ? '&#9675;' : '&#10007;') ?>
                                    <strong><?= htmlspecialchars($s['title']) ?></strong>
                                    <span style="color:var(--muted);">(<?= htmlspecialchars(date('j M Y', strtotime($s['held_on']))) ?>)
                                        <?= $s['status'] === 'present' ? '' : ($s['status'] === 'excused' ? ' Excused' : ' Not recorded') ?></span>
                                </li>
                            <?php endforeach; ?>
                            </ul>
                            <span class="hint">Based on the 3 most recent Conversation Hours, matched with your Member ID and verified username.
                                If you believe this is incorrect, please request a reviewer to verify your attendance records.
                                <?= count($elig['sessions']) < CommunityRecordsModel::WINDOW ? ' Fewer than ' . CommunityRecordsModel::WINDOW . ' Conversation Hours have been recorded so far, so attendance cannot be factored in yet.' : '' ?></span>
                        </div>
                        <div class="field">
                            <span class="lbl">Technical contributor status (verified by us)</span>
                            <span><?= $elig['tech'] ? '&#10003; You are listed as a technical contributor.' : 'You are not listed as a technical contributor.' ?></span>
                        </div>
                    <div id="ineligible-note" class="alert error" style="display:<?= $chBlocked ? 'block' : 'none' ?>;">
                        Based on your responses, you are not eligible for support at this time. You require 80+ manual edits
                        in the past month along with attendance at the last 3 Conversation Hours, or active contributions
                        to DCW technical projects.
                    </div>
                </fieldset>

                <div class="row">
                    <div class="field">
                        <label for="support-applicant-name">Your full name <span class="req-star">*</span></label>
                        <input id="support-applicant-name" type="text" name="applicant_name" required maxlength="255" value="<?= $oldName() ?>">
                    </div>
                    <div class="field">
                        <label for="is-wikimedia-username">Wikimedia username</label>
                        <input type="text" id="is-wikimedia-username" value="<?= htmlspecialchars($verifiedUsername) ?>" readonly>
                        <span class="hint">Verified via your profile. <a href="/member/profile">Modify username</a> (new accounts require re-verification).</span>
                    </div>
                </div>

                <div class="row">
                    <div class="field">
                        <label for="support-phone">Mobile number to be recharged <span class="req-star">*</span></label>
                        <input id="support-phone" type="tel" name="phone" required maxlength="20" placeholder="10-digit mobile number" value="<?= $old('phone') ?>">
                        <span class="hint">This number is strictly visible only to the finance team.</span>
                    </div>
                    <div class="field">
                        <label for="support-operator">Mobile operator <span class="req-star">*</span></label>
                        <input id="support-operator" type="text" name="operator" required maxlength="50" list="operator-list" placeholder="e.g. Jio" value="<?= $old('operator') ?>">
                        <datalist id="operator-list">
                            <option value="Jio">
                            <option value="Airtel">
                            <option value="Vi">
                            <option value="BSNL">
                        </datalist>
                    </div>
                </div>

                <div class="field">
                    <label for="support-package-name">Data pack required <span class="req-star">*</span></label>
                    <input id="support-package-name" type="text" name="package_name" required minlength="3" maxlength="120" placeholder="e.g. 1.5 GB/day recharge" value="<?= $old('package_name') ?>">
                    <span class="hint">Specify the plan exactly as listed by your operator.</span>
                </div>

                <div class="row">
                    <div class="field">
                        <label for="support-amount">Pack price (₹) <span class="req-star">*</span></label>
                        <input id="support-amount" type="number" name="amount" required min="1" max="<?= (int) $maxAmountRupees ?>" step="0.01" value="<?= $old('amount') ?>">
                        <span class="hint">Maximum limit is ₹<?= number_format($maxAmountRupees) ?>.</span>
                    </div>
                    <div class="field">
                        <label for="support-validity-days">Validity (days)</label>
                        <input id="support-validity-days" type="number" name="validity_days" min="1" max="365" step="1" placeholder="optional" value="<?= $old('validity_days') ?>">
                    </div>
                </div>

                <div class="field">
                    <label for="pack-ends-on">When does your current pack expire? <span class="req-star">*</span></label>
                    <input type="date" name="pack_ends_on" id="pack-ends-on" required
                           min="<?= htmlspecialchars($packEndMin) ?>" max="<?= htmlspecialchars($packEndMax) ?>" value="<?= $old('pack_ends_on') ?>">
                    <span class="hint">We aim to complete the recharge by this date. Please submit your application at least <?= $packNoticeDays ?> days in advance.</span>
                    <div id="short-notice-note" class="alert error" style="display:none; margin:10px 0 0;">
                        This date is less than <?= $packNoticeDays ?> days away. You may still proceed with the submission, but please note that we typically require around
                        <?= $packNoticeDays ?> days for review and processing, so the recharge may not be completed in time.
                    </div>
                </div>

                <h3>Request details</h3>
                <div class="field">
                    <label for="support-reason">Why do you require internet support? <span class="req-star">*</span></label>
                    <textarea id="support-reason" name="reason" required minlength="<?= (int) InternetSupportModel::MIN_REASON_LENGTH ?>" maxlength="<?= (int) InternetSupportModel::MAX_REASON_LENGTH ?>" rows="5"><?= $old('reason') ?></textarea>
                    <span class="hint">Please describe the specific motivation behind your request. For instance, how this support will assist you in your contributions.</span>
                </div>
                <div class="field">
                    <label for="support-contributions">Your contributions over the past three months relevant to DCW growth <span class="req-star">*</span></label>
                    <textarea id="support-contributions" name="contributions" required minlength="<?= (int) InternetSupportModel::MIN_NARRATIVE_LENGTH ?>" maxlength="<?= (int) InternetSupportModel::MAX_NARRATIVE_LENGTH ?>" rows="5"><?= $old('contributions') ?></textarea>
                </div>
                <div class="field">
                    <label for="support-plans">Your plans for the period for which you are seeking internet support <span class="req-star">*</span></label>
                    <textarea id="support-plans" name="plans" required minlength="<?= (int) InternetSupportModel::MIN_NARRATIVE_LENGTH ?>" maxlength="<?= (int) InternetSupportModel::MAX_NARRATIVE_LENGTH ?>" rows="5"><?= $old('plans') ?></textarea>
                </div>

                <button type="submit"<?= $chBlocked ? ' disabled' : '' ?>>Submit request</button>
            </form>

            <script nonce="<?= Csp::nonce() ?>">
                // Convenience only: the server (InternetSupportModel::createRequest) is the real gate.
                (function () {
                    var first = document.querySelector('input[name="edits_80"]');
                    if (!first) return;   // no edits question on the page (blocked by the staff-record check)
                    var form = first.form;
                    var note = document.getElementById('ineligible-note');
                    var submit = form.querySelector('button[type="submit"]');
                    function val(n) { var el = form.querySelector('input[name="' + n + '"]:checked'); return el ? el.value : ''; }
                    var CH = <?= json_encode(['attended' => (bool) ($elig['attended_ch'] ?? false), 'tech' => (bool) ($elig['tech'] ?? false)]) ?>;
                    function update() {
                        var e = val('edits_80');
                        var a = CH.attended ? 'yes' : 'no';
                        var t = CH.tech ? 'yes' : 'no';
                        var blocked = e && a && t && !(t === 'yes' || (e === 'yes' && a === 'yes'));
                        note.style.display = blocked ? 'block' : 'none';
                        submit.disabled = !!blocked;
                    }
                    form.addEventListener('change', update);
                    update();
                })();

                // Short-notice warning for the pack end date. It never blocks the form.
                (function () {
                    var input = document.getElementById('pack-ends-on');
                    var note = document.getElementById('short-notice-note');
                    if (!input || !note) return;
                    var PREFERRED_DAYS = <?= json_encode($packNoticeDays) ?>;
                    var todayIst = <?= json_encode($_today->format('Y-m-d')) ?>;
                    function daysUntil(iso) {
                        var a = Date.parse(todayIst + 'T00:00:00Z'), b = Date.parse(iso + 'T00:00:00Z');
                        return Math.round((b - a) / 86400000);
                    }
                    function update() {
                        note.style.display = (input.value && daysUntil(input.value) < PREFERRED_DAYS) ? 'block' : 'none';
                    }
                    input.addEventListener('input', update);
                    input.addEventListener('change', update);
                    update();
                })();
            </script>
            <?php endif; /* verified username */ ?>

        <?php else: /* reimbursement */ ?>
            <?php if (!empty($reimbursementSettings['instructions'])): ?>
                <div class="intro"><?= MiniWikiText::render($reimbursementSettings['instructions']) ?></div>
            <?php endif; ?>

            <form method="POST" action="/member/support?type=reimbursement" enctype="multipart/form-data" id="reimbursement-form">
                <?= CSRF::getInputField() ?>
                <input type="hidden" name="action" value="submit_reimbursement">

                <div class="field">
                    <label for="support-applicant-name-2">Your full name <span class="req-star">*</span></label>
                    <input id="support-applicant-name-2" type="text" name="applicant_name" required value="<?= $oldName() ?>">
                </div>

                <div class="field">
                    <label for="dcw-event">Was this a DCW-aligned, DCW-organised, or DCW-associated event? <span class="req-star">*</span></label>
                    <select name="dcw_event" id="dcw-event" required>
                        <option value="">Select option…</option>
                        <option value="yes"<?= $postedDcw === 'yes' ? ' selected' : '' ?>>Yes</option>
                        <option value="no"<?= $postedDcw === 'no' ? ' selected' : '' ?>>No</option>
                    </select>
                    <div id="dcw-no-notice" class="alert error" style="display:none; margin:10px 0 0;">
                        Reimbursements are only applicable for DCW-aligned, DCW-organised, or DCW-associated events.
                    </div>
                </div>

                <div class="row">
                    <div class="field">
                        <label for="support-event-name">Event name <span class="req-star">*</span></label>
                        <input id="support-event-name" type="text" name="event_name" required maxlength="255" placeholder="e.g. Wiki Loves Monuments 2026 Workshop" value="<?= $old('event_name') ?>">
                    </div>
                    <div class="field">
                        <label for="support-event-date">Event date <span class="req-star">*</span></label>
                        <input id="support-event-date" type="date" name="event_date" required
                               min="<?= htmlspecialchars($minEventDate) ?>" max="<?= htmlspecialchars($maxEventDate) ?>" value="<?= $old('event_date') ?>">
                        <span class="hint">Claims must be submitted within <?= (int) ReimbursementModel::CLAIM_WINDOW_DAYS ?> days of the event.</span>
                    </div>
                </div>

                <h3>Expenses</h3>
                <div id="line-items"></div>
                <button type="button" id="add-line-item" class="btn-ghost" style="margin-bottom:16px;">+ Add expense item</button>
                <div class="total-bar"><span>Running total</span><strong>₹<span id="running-total">0.00</span></strong></div>

                <h3>Payment details</h3>
                <p style="font-size:13.5px; color:var(--muted); margin-top:0;">
                    UPI transfers are available for claims up to ₹<?= number_format($upiMaxRupees) ?>. Higher amounts will be processed via bank transfer.
                </p>
                <div class="field choices stack">
                    <label><input type="radio" name="payment_method" value="upi" id="method-upi"<?= $postedMethod === 'upi' ? ' checked' : '' ?>> UPI</label>
                    <label><input type="radio" name="payment_method" value="bank" id="method-bank"<?= $postedMethod === 'bank' ? ' checked' : '' ?>> Bank transfer</label>
                </div>

                <div id="upi-fields" style="display:none;">
                    <div class="field"><label for="support-upi-id">UPI ID</label><input id="support-upi-id" type="text" name="upi_id" placeholder="name@bank" value="<?= $old('upi_id') ?>"></div>
                </div>
                <div id="bank-fields" style="display:none;">
                    <div class="field"><label for="support-bank-account-name">Account holder name</label><input id="support-bank-account-name" type="text" name="bank_account_name" value="<?= $old('bank_account_name') ?>"></div>
                    <div class="row">
                        <div class="field"><label for="support-bank-account-number">Account number</label><input id="support-bank-account-number" type="text" name="bank_account_number" autocomplete="off"></div>
                        <div class="field"><label for="support-bank-account-number-confirm">Confirm account number</label><input id="support-bank-account-number-confirm" type="text" name="bank_account_number_confirm" autocomplete="off"></div>
                    </div>
                    <div class="field"><label for="support-bank-ifsc">IFSC code</label><input id="support-bank-ifsc" type="text" name="bank_ifsc" style="text-transform:uppercase;" value="<?= $old('bank_ifsc') ?>"></div>
                </div>

                <button type="submit" id="submit-btn" style="margin-top:6px;">Submit reimbursement request</button>
            </form>

            <template id="line-item-template">
                <div class="li line-item">
                    <div class="row">
                        <div class="field">
                            <label>Category</label>
                            <select name="line_item_category[]" class="li-category">
                                <?php foreach ($reimbursementSettings['expense_categories'] as $cat): ?>
                                    <option value="<?= htmlspecialchars($cat) ?>"><?= htmlspecialchars($cat) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label>Amount (₹)</label>
                            <input type="number" step="0.01" min="0.01" name="line_item_amount[]" class="li-amount">
                        </div>
                    </div>
                    <div class="field">
                        <label>Description</label>
                        <input type="text" name="line_item_description[]" class="li-description">
                    </div>
                    <div class="field">
                        <label>Receipt <span style="font-weight:400; color:var(--muted);">(optional, but highly recommended)</span></label>
                        <!-- Set when a receipt from an earlier attempt is still held on the server for this row. -->
                        <input type="hidden" name="line_item_receipt_token[]" class="li-token" value="">
                        <div class="li-kept" style="display:none; margin:0 0 8px; font-size:13.5px;">
                            &#10003; <strong class="li-kept-name"></strong> is attached.
                            <button type="button" class="li-kept-remove btn-danger-ghost" style="margin-left:8px;">Remove</button>
                            <span style="display:block; color:var(--muted);">Choose a file below only if you want to replace it.</span>
                        </div>
                        <input type="file" name="__RECEIPT_NAME__" accept=".pdf,.jpg,.jpeg,.png">
                    </div>
                    <button type="button" class="remove-line-item btn-danger-ghost">Remove</button>
                </div>
            </template>

            <script nonce="<?= Csp::nonce() ?>">
                const UPI_MAX_RUPEES = <?= json_encode($upiMaxRupees) ?>;
                // Rows to restore after a validation error (empty on a fresh page). Receipt files themselves
                // cannot be refilled by a browser, so a kept receipt is represented by a server-side token.
                const INITIAL_ROWS = <?= json_encode($formRows, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

                // A cloned row cannot carry fixed ids, so each label is tied to its field here.
                let lineItemSeq = 0;
                function linkRowLabels(row, prefix) {
                    let n = 0;
                    row.querySelectorAll('.field').forEach(function (f) {
                        const label = f.querySelector('label');
                        const control = f.querySelector('input:not([type=hidden]):not([type=checkbox]), select, textarea');
                        if (!label || !control) return;
                        n += 1;
                        control.id = prefix + '-' + n;
                        label.setAttribute('for', control.id);
                    });
                }

                function addLineItem(data) {
                    const template = document.getElementById('line-item-template');
                    const clone = template.content.cloneNode(true);
                    const row = clone.querySelector('.line-item');
                    linkRowLabels(row, 'li' + (++lineItemSeq));

                    row.querySelector('.remove-line-item').addEventListener('click', function (e) {
                        e.target.closest('.line-item').remove();
                        renumberReceipts();
                        recomputeTotal();
                    });
                    row.querySelector('.li-amount').addEventListener('input', recomputeTotal);
                    row.querySelector('.li-kept-remove').addEventListener('click', function () {
                        // Forget the kept receipt; the server deletes it on the next submit.
                        row.querySelector('.li-token').value = '';
                        row.querySelector('.li-kept').style.display = 'none';
                    });

                    if (data) {
                        const select = row.querySelector('.li-category');
                        if (Array.prototype.some.call(select.options, function (o) { return o.value === data.category; })) {
                            select.value = data.category;
                        }
                        row.querySelector('.li-amount').value = data.amount || '';
                        row.querySelector('.li-description').value = data.description || '';
                        if (data.receipt_token) {
                            row.querySelector('.li-token').value = data.receipt_token;
                            row.querySelector('.li-kept-name').textContent = data.receipt_name || 'Receipt';
                            row.querySelector('.li-kept').style.display = 'block';
                        }
                    }

                    document.getElementById('line-items').appendChild(clone);
                    renumberReceipts();
                }

                // The server pairs row N with the file field line_item_receipt_N, so the
                // file inputs must always be numbered by their current position.
                function renumberReceipts() {
                    document.querySelectorAll('#line-items .line-item input[type="file"]').forEach(function (el, i) {
                        el.name = 'line_item_receipt_' + i;
                    });
                }

                function recomputeTotal() {
                    let total = 0;
                    document.querySelectorAll('.li-amount').forEach(input => {
                        const val = parseFloat(input.value);
                        if (!isNaN(val)) total += val;
                    });
                    document.getElementById('running-total').textContent = total.toFixed(2);

                    // Client-side convenience only; the server re-checks the real total.
                    const upiRadio = document.getElementById('method-upi');
                    const bankRadio = document.getElementById('method-bank');
                    if (total > UPI_MAX_RUPEES) {
                        upiRadio.disabled = true;
                        if (upiRadio.checked) {
                            bankRadio.checked = true;
                            togglePaymentFields();
                        }
                    } else {
                        upiRadio.disabled = false;
                    }
                }

                function togglePaymentFields() {
                    const method = document.querySelector('input[name="payment_method"]:checked')?.value;
                    document.getElementById('upi-fields').style.display = method === 'upi' ? 'block' : 'none';
                    document.getElementById('bank-fields').style.display = method === 'bank' ? 'block' : 'none';
                }

                function toggleDcwNotice() {
                    const answer = document.getElementById('dcw-event').value;
                    document.getElementById('dcw-no-notice').style.display = answer === 'no' ? 'block' : 'none';
                    document.getElementById('submit-btn').disabled = (answer === 'no');
                }

                document.getElementById('add-line-item').addEventListener('click', function () { addLineItem(); });
                document.querySelectorAll('input[name="payment_method"]').forEach(el => el.addEventListener('change', togglePaymentFields));
                document.getElementById('dcw-event').addEventListener('change', toggleDcwNotice);
                document.getElementById('reimbursement-form').addEventListener('submit', renumberReceipts);

                // One click, one request: a second click or Enter press while the first is in flight would
                // file the claim twice. The page reloads on any answer; pageshow re-arms it for the back button.
                var reimbursementForm = document.getElementById('reimbursement-form');
                var reimbursementSending = false;
                reimbursementForm.addEventListener('submit', function (ev) {
                    if (reimbursementSending) { ev.preventDefault(); return; }
                    reimbursementSending = true;
                    var btn = document.getElementById('submit-btn');
                    btn.textContent = 'Submitting\u2026';
                    setTimeout(function () { btn.disabled = true; }, 0);   // after the browser has read the button
                });
                window.addEventListener('pageshow', function (ev) {
                    if (ev.persisted) {
                        reimbursementSending = false;
                        var btn = document.getElementById('submit-btn');
                        btn.textContent = 'Submit reimbursement request';
                        toggleDcwNotice();
                    }
                });

                // Restore the rows from the failed attempt, or start with one empty row.
                if (INITIAL_ROWS.length) {
                    INITIAL_ROWS.forEach(function (r) { addLineItem(r); });
                } else {
                    addLineItem();
                }
                recomputeTotal();
                togglePaymentFields();
                toggleDcwNotice();
            </script>
        <?php endif; ?>
    </div>
<?php endif; ?>

<?php engage_footer(); ?>
