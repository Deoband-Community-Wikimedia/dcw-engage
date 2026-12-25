<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/wikitext.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../models/MemberAuthModel.php';
require_once __DIR__ . '/../../models/MemberModel.php';
require_once __DIR__ . '/../../models/FormModel.php';
require_once __DIR__ . '/../../models/FeedbackModel.php';
require_once __DIR__ . '/../../models/ApplicationModel.php';
require_once __DIR__ . '/../../models/InternetSupportModel.php';
require_once __DIR__ . '/../../models/ReimbursementSettingsModel.php';
require_once __DIR__ . '/../../models/ReimbursementModel.php';
require_once __DIR__ . '/../../models/MemberTicketModel.php';
require_once __DIR__ . '/../../models/TechIssueModel.php';
require_once __DIR__ . '/../../models/MemberCertificateModel.php';
require_once __DIR__ . '/../../models/MemberProfileModel.php';
require_once __DIR__ . '/../../models/PointsModel.php';
require_once __DIR__ . '/../../models/MemberStrikeModel.php';
require_once __DIR__ . '/../../models/PointClaimModel.php';
require_once __DIR__ . '/../../models/AssetModel.php';
require_once __DIR__ . '/../../includes/member_session.php';
require_once __DIR__ . '/../../includes/member_requests.php';
require_once __DIR__ . '/../../includes/cert_rows.php';
require_once __DIR__ . '/../../includes/points_ui.php';
require_once __DIR__ . '/../../includes/contest_teaser.php';

/**
 * DCW Engage - member dashboard (/member/dashboard).
 * Signed-in members only. Shows membership status, latest certificates, what they can request,
 * and their own requests. Everything is read with the member's own email or Member ID,
 * so nobody sees anyone else's data.
 *
 * One Member ID can cover several memberships (the DCW Generic Community plus any clubs).
 * The identity is shown once, with the greeting; each membership is a slim row under it.
 * An active, non-struck-off membership also gets a "WhatsApp group" button when its chapter has a
 * group link (MemberModel::whatsappLinkFor()). Expired members lose it until they renew.
 *
 * Certificates: only the latest few are shown here. The full list, with search and paging,
 * is /member/certificates.
 *
 * Goodies: a card under "Requires your attention" shows the points balance, the next goal, the last three
 * events and any order on its way, with buttons to redeem and to open the full history
 * (/member/goodies, /member/goodies?view=history). The points chip in the quick links jumps to the card.
 * The card only appears once the goodies tables exist.
 *
 * Gadgets: "Requires your attention" also lists a handover waiting for the member to confirm, a report that is
 * due on an active loan, and a borrow request on which the DCW team has asked a question.
 *
 * Link-only forms (schema "unlisted": true) are never listed. Feedback forms (schema "kind": "feedback")
 * are not applications, so they are kept out of "More from DCW" and get their own "Share your feedback"
 * panel instead. Signed-in members open a feedback form without email verification.
 * Applications the member has saved as a Draft (still to be finished, or sent back) are listed under
 * "Requires your attention", with a button that emails them a fresh resume link. Applications in any
 * other status reach the applicant by email, so they are not repeated there.
 *
 * "My applications" lists every application the member has made, in any status: drafts that can be
 * resumed come first (with the same "Email me the link" button), then the rest, newest first. Each
 * one links to /track?id=..., which opens the member's own application without retyping the email.
 * Only the latest few are shown here; the full list, with search, status and year filters and paging,
 * is /member/applications. A Discarded application is shown as "Under review", like the public
 * tracking lookup: applicants are never told it was discarded (see dash_app_status() in
 * includes/member_requests.php).
 *
 * "My requests" (internet support and reimbursement) shows only open requests. Finished ones
 * (Closed, Paid, Rejected: see DASH_REQ_DONE) fold away into a collapsed "Archive" inside the same
 * panel. A request that still needs the member is never archived.
 *
 * Profile: the identity card links to /member/profile and shows the Wikimedia username status. When
 * internet support is open, a member without a verified username is also nudged from "Requires your
 * attention". Everything else about who the member is lives on the profile page, not here.
 *
 * Header: the same slim top bar as the home page, with the shared member menu (engage_member_menu()).
 * It is rendered "bare" (top bar only); the greeting lives in the identity card below.
 *
 * Shared look comes from /assets/css/engage.css. Certificate rows, buttons and icons come from
 * includes/cert_rows.php. Points titles and dates come from includes/points_ui.php. The style block
 * below only adds what the dashboard needs, scoped under .dash.
 */
MemberSession::requireLogin();
$member = MemberSession::current();

const DASH_CERT_PREVIEW = 5;   // how many certificates the dashboard shows
const DASH_APP_PREVIEW  = 8;   // how many applications the dashboard shows
const DASH_REQ_DONE     = ['Closed', 'Closed Without Receipt', 'Paid', 'Rejected'];   // finished requests, moved to the archive (exact status strings, see dash_status())

$email        = strtolower((string) ($member['email'] ?? ''));
$fullName     = trim((string) ($member['full_name'] ?? ''));
$firstName    = $fullName !== '' ? explode(' ', $fullName)[0] : (string) $member['member_id'];

// ---- Draft applications waiting for the member -------------------------------------------------
// Drafts on forms that are still open. Read first so the "send resume link" POST below can only
// ever act on one of the member's own drafts. (/member/applications posts here too.)
$drafts = [];
try { $drafts = (new FormModel())->draftsForEmail($email); } catch (Throwable $e) { app_log_ignored('dashboard.php:72', $e); /* leave the list empty */ }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'send_draft_link') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) {
        engage_forbidden('This page expired. Go back, reload it and try again.', '/member/dashboard', 'Back to my dashboard');
    }
    $targetId = (int) ($_POST['application_id'] ?? 0);
    $sent = false;
    // One link per draft every two minutes, so repeated clicks do not send repeated emails.
    if (time() - (int) ($_SESSION['draft_link'][$targetId] ?? 0) < 120) {
        header('Location: /member/dashboard?draft=sent');
        exit;
    }
    foreach ($drafts as $d) {
        if ((int) $d['id'] !== $targetId) continue;
        try {
            require_once __DIR__ . '/../../models/ApplicationModel.php';
            require_once __DIR__ . '/../../includes/mailer.php';
            $token = (new ApplicationModel())->generateMagicLink($targetId, true);
            Mailer::sendMagicLink($email, $fullName !== '' ? $fullName : 'Member', $token);
            $sent = true;
            $_SESSION['draft_link'][$targetId] = time();
        } catch (Throwable $e) {
            app_log('Member dashboard: resume link failed: ' . $e->getMessage());
        }
        break;
    }
    header('Location: /member/dashboard?draft=' . ($sent ? 'sent' : 'failed'));
    exit;
}
$draftNotice = ($_GET['draft'] ?? '');

// Initials for the avatar.
$initials = '';
foreach (array_slice(preg_split('/\s+/', $fullName) ?: [], 0, 2) as $w) {
    if ($w !== '') $initials .= mb_strtoupper(mb_substr($w, 0, 1));
}
if ($initials === '') $initials = 'M';

// ---- Membership status (stored UTC, shown in IST) ----------------------------------------------
$utc = new DateTimeZone('UTC');
$ist = new DateTimeZone('Asia/Kolkata');

/** Tone, label and line for one membership row. */
function dash_member_state(array $m, DateTimeZone $utc, DateTimeZone $ist): array
{
    $active   = MemberAuthModel::isActive($m);
    $expires  = !empty($m['expires_at']) ? new DateTimeImmutable((string) $m['expires_at'], $utc) : null;
    $daysLeft = $expires ? (int) floor(($expires->getTimestamp() - time()) / 86400) : null;
    $text     = $expires ? $expires->setTimezone($ist)->format('j M Y') : '';

    if ($active && $daysLeft !== null && $daysLeft > 30) {
        return ['tone' => '#0f766e', 'label' => 'Active', 'line' => 'Valid until ' . $text, 'renew' => false, 'active' => true];
    }
    if ($active) {
        return ['tone' => '#b45309', 'label' => 'Expiring soon',
                'line' => 'Valid until ' . $text . ($daysLeft <= 0 ? ' (today)' : ' (' . $daysLeft . ' day' . ($daysLeft === 1 ? '' : 's') . ' left)'),
                'renew' => true, 'active' => true];
    }
    if (($m['status'] ?? '') === 'active') {
        return ['tone' => '#97161b', 'label' => 'Expired', 'line' => 'Ended on ' . $text, 'renew' => true, 'active' => false];
    }
    return ['tone' => '#97161b', 'label' => 'Inactive', 'line' => 'Currently inactive', 'renew' => true, 'active' => false];
}

// Every membership under this Member ID. Falls back to the signed-in row if the lookup fails.
$memberships = [];
try { $memberships = (new MemberModel())->membershipsFor((string) $member['member_id']); } catch (Throwable $e) { app_log_ignored('dashboard.php:133', $e); /* use the session row */ }
if (!$memberships) $memberships = [$member];

// A struck-off member loses the WhatsApp group link (same rule as redeeming goodies).
$dashStruck = false;
try { $dashStruck = (new MemberStrikeModel())->isStruck((string) $member['member_id']); } catch (Throwable $e) { app_log_ignored('dashboard.php:wa-strike', $e); }

$strips = [];
$memberActive = false;
foreach ($memberships as $m) {
    $state = dash_member_state($m, $utc, $ist);
    $key = trim((string) ($m['chapter'] ?? ''));
    $state['name'] = MemberModel::CHAPTER_NAMES[$key] ?? $key;
    $state['whatsapp'] = ($state['active'] && !$dashStruck) ? MemberModel::whatsappLinkFor($key) : null;
    $strips[] = $state;
    if ($state['active']) $memberActive = true;
}

// ---- The member's profile (Wikimedia username status), read once for the identity card and the nudge ----
$dashProfile = null;
try { $dashProfile = (new MemberProfileModel())->get((string) $member['member_id']); } catch (Throwable $e) { app_log_ignored('dashboard.php:148', $e); /* table not created yet: stay quiet */ }
$wmName = (string) ($dashProfile['wikimedia_username'] ?? '');
$wmOk   = $wmName !== '' && !empty($dashProfile['username_verified_at']);

// Running, upcoming and just-finished contests, with the ones this member has joined marked.
try {
    $contests = contest_teasers(DB::getInstance()->getConnection(), (string) $member['member_id'], $wmOk ? $wmName : '');
} catch (Throwable $e) {
    app_log_ignored('dashboard.php:contests', $e);
    $contests = [];
}

// ---- Goodies points balance (null until the goodies tables exist, so nothing shows before then) ----
$pointsBalance = null;
try { $pointsBalance = (new PointsModel())->balance((string) $member['member_id']); } catch (Throwable $e) { app_log_ignored('dashboard.php:points', $e); /* tables not created yet */ }

// ---- Goodies card: goal, recent activity, waiting awards, orders on their way (null = hide the card) ----
$gd = null;
if ($pointsBalance !== null) {
    try {
        $pm  = new PointsModel();
        $mid = (string) $member['member_id'];
        $gdCan = !$dashStruck;
        $gd = [
            'goal'    => PointsModel::nextGoal($pm->goodies(true), $pointsBalance, $gdCan),
            'recent'  => array_slice($pm->ledgerDetailed($mid, 50), 0, 3),
            'pending' => $pm->pendingForMember($mid),
            'orders'  => PointsModel::ordersInProgress($pm->redemptionsForMember($mid)),
        ];
        $gd['pendingSum'] = (int) array_sum(array_column($gd['pending'], 'points'));
        // Claims: null when the claim tables are not there yet (the button and alert are then left out).
        $gd['claims'] = null;
        try { $gd['claims'] = (new PointClaimModel())->forMember($mid); } catch (Throwable $e) { app_log_ignored('dashboard.php:gd-claims', $e); }
    } catch (Throwable $e) { app_log_ignored('dashboard.php:gd', $e); /* card stays hidden */ }
}

// ---- What is open (each guarded so the page never breaks) -------------------------------------
try { $internetOpen = (new InternetSupportModel())->isOpen(); } catch (Throwable $e) { $internetOpen = false; }
try {
    $rs = (new ReimbursementSettingsModel())->get();
    $reimbursementOpen = $rs && !empty($rs['is_active']);
} catch (Throwable $e) { $reimbursementOpen = false; }

// Open forms, split into programs ("More from DCW") and feedback forms ("Share your feedback").
// Membership forms have their own tile and link-only forms (schema "unlisted": true) are shared by
// link only, so neither is listed here. Feedback forms (schema "kind": "feedback") are not
// applications, so they never appear under programs. FormModel::getActiveForms() returns each row's
// `kind`, which FeedbackModel::isFeedbackRow() reads.
$programs = [];
$feedbackPrograms = [];
try {
    $listedForms = array_values(array_filter(
        (new FormModel())->getActiveForms(),
        fn($f) => !str_starts_with((string) $f['form_type'], 'membership-')
               && empty($f['unlisted'])
    ));
    $feedbackPrograms = array_values(array_filter($listedForms, fn($f) => FeedbackModel::isFeedbackRow($f)));
    $programs         = array_values(array_filter($listedForms, fn($f) => !FeedbackModel::isFeedbackRow($f)));
} catch (Throwable $e) { app_log_ignored('dashboard.php:174', $e); /* leave both lists empty */ }

// ---- The member's own requests -----------------------------------------------------------------
// Needs InternetSupportModel::listForMember() and ReimbursementModel::listForMember().
// dash_status() / dash_money() live in includes/member_requests.php (shared with /member/request).
// Applicants never see internal states: "Recharge Failed" and "Payment Failed" show as "In review".
//
// Each row carries these figures:
//   status   the raw status string (used to decide whether the request is finished)
//   amount   what the member requested
//   approved what the reviewer approved (same as amount unless modified)
//   paid     what finance actually disbursed / paid, or null until funds are transferred
$requests = [];
try {
    foreach ((new InternetSupportModel())->listForMember($email) as $r) {
        [$label, $tone, $act] = dash_status('internet', (string) $r['status']);
        $requests[] = ['type' => 'Internet support', 'icon' => 'wifi', 'title' => $r['package_name'],
            'status' => (string) $r['status'],
            'amount' => (int) $r['package_price_paise'],
            'approved' => (int) $r['approved_paise'],
            'paid' => $r['paid_paise'] !== null ? (int) $r['paid_paise'] : null,
            'paid_label' => 'Recharged',
            'tracking' => $r['tracking_id'], 'created' => $r['created_at'],
            'label' => $label, 'tone' => $tone, 'act' => $act];
    }
} catch (Throwable $e) { app_log_ignored('dashboard.php:197', $e); /* method not added yet, or table missing: show nothing rather than break */ }
try {
    foreach ((new ReimbursementModel())->listForMember($email) as $r) {
        [$label, $tone, $act] = dash_status('reimbursement', (string) $r['status']);
        $requests[] = ['type' => 'Reimbursement', 'icon' => 'card', 'title' => $r['event_name'],
            'status' => (string) $r['status'],
            'amount' => (int) $r['total_amount_paise'],
            'approved' => (int) $r['approved_paise'],
            'paid' => $r['paid_paise'] !== null ? (int) $r['paid_paise'] : null,
            'paid_label' => 'Paid',
            'tracking' => $r['tracking_id'], 'created' => $r['created_at'],
            'label' => $label, 'tone' => $tone, 'act' => $act];
    }
} catch (Throwable $e) { app_log_ignored('dashboard.php:209', $e); }
usort($requests, fn($a, $b) => strcmp((string) $b['created'], (string) $a['created']));
$needsAction = array_values(array_filter($requests, fn($r) => $r['act']));

// Finished requests (Closed, Paid, Rejected) go to the archive. Anything that still needs the
// member is never archived. Completion depends on the status alone: for internet support the money
// is recharged before the receipt is checked, so "paid" does not mean "finished".
$isDone = fn($r) => !$r['act'] && in_array($r['status'], DASH_REQ_DONE, true);
$archivedRequests = array_values(array_filter($requests, $isDone));
$requests         = array_values(array_filter($requests, fn($r) => !$isDone($r)));
$totalRequests    = count($requests);          // open ones only
$totalArchived    = count($archivedRequests);
$requests         = array_slice($requests, 0, 8);

// ---- The member's applications (any status): drafts that can be resumed first, then newest first ----
// Needs ApplicationModel::listForMember(). A draft is "resumable" only when it is in $drafts (its form is
// still open), so the "Email me the link" button can only ever act on a draft the POST above accepts.
// Applicants never see "Discarded": it shows as "Under review", like the public tracking lookup.
// dash_app_status() lives in includes/member_requests.php (shared with /member/applications).
$applications = [];
try {
    $resumable = array_map('intval', array_column($drafts, 'id'));
    foreach ((new ApplicationModel())->listForMember($email) as $a) {
        $id = (int) $a['id'];
        [$label, $tone, $act] = dash_app_status((string) $a['status'], in_array($id, $resumable, true));
        $title = trim((string) ($a['form_title'] ?? ''));
        if ($title === '') $title = ucwords(str_replace(['-', '_'], ' ', (string) $a['form_type']));
        $applications[] = ['id' => $id, 'title' => $title, 'tracking' => (string) $a['tracking_id'],
            'created' => $a['created_at'], 'label' => $label, 'tone' => $tone, 'act' => $act];
    }
} catch (Throwable $e) { app_log('Member dashboard: applications lookup failed: ' . $e->getMessage()); }
// Needs the member first, then newest first.
usort($applications, fn($a, $b) => [(int) $b['act'], (string) $b['created']] <=> [(int) $a['act'], (string) $a['created']]);
$totalApplications = count($applications);
$applications      = array_slice($applications, 0, DASH_APP_PREVIEW);

// ---- The member's conversations with DCW Support (looked up by Member ID from the session) ------
$tickets = [];
try { $tickets = (new MemberTicketModel())->listForMember((string) $member['member_id']); } catch (Throwable $e) { app_log_ignored('dashboard.php:239', $e); /* table not created yet */ }
$ticketsWaiting = array_values(array_filter($tickets,
    fn($t) => $t['last_sender'] === 'staff' && !MemberTicketModel::isClosed((string) $t['status'])));

// ---- Technical reports where the technical team answered last ----------------------------------
$techWaiting = [];
try { $techWaiting = (new TechIssueModel())->awaitingReporter('member', (string) $member['member_id']); } catch (Throwable $e) { app_log_ignored('dashboard.php:245', $e); /* table not created yet */ }

// ---- Certificates issued on certificates.dcwwiki.org, matched by the member's verified email -----
// Only the total and the latest few are read here; the full list is /member/certificates.
// Read from the view member_certificates_v. If the certificates database is unreachable or
// includes/certs_db.php is missing, the panel just shows the empty state; the dashboard never breaks.
$certCount  = 0;
$certLatest = [];
try {
    $certModel  = new MemberCertificateModel();
    $certCount  = $certModel->countForMember($email);
    $certLatest = $certCount > 0 ? $certModel->latestForMember($email, DASH_CERT_PREVIEW) : [];
} catch (Throwable $e) { app_log('Member dashboard: certificates lookup failed: ' . $e->getMessage()); }
$certBase = 'https://certificates.dcwwiki.org';

// ---- One combined "requires your attention" list ---------------------------------------------------
$alerts = [];
// Drafts first: an application the member has started but not finished.
foreach ($drafts as $d) {
    $dTitle = trim((string) ($d['title'] ?? '')) !== '' ? (string) $d['title'] : ucwords(str_replace(['-', '_'], ' ', (string) $d['form_type']));
    $alerts[] = ['who' => 'Application', 'text' => $dTitle . ': draft waiting for you to finish',
                 'draft_id' => (int) $d['id'], 'cta' => 'Email me the link'];
}
foreach ($needsAction as $r) {
    $alerts[] = ['who' => $r['type'], 'text' => $r['title'] . ': ' . strtolower($r['label']),
                 'href' => member_request_url($r['tracking']), 'cta' => 'Open request'];
}
foreach ($ticketsWaiting as $t) {
    $alerts[] = ['who' => MemberTicketModel::SUPPORT_LABEL, 'text' => 'New reply on “' . $t['subject'] . '”',
                 'href' => '/member/talk/ticket?id=' . rawurlencode($t['tracking_id']), 'cta' => 'Read reply'];
}
foreach ($techWaiting as $t) {
    $alerts[] = ['who' => 'Technical team', 'text' => 'New reply on “' . $t['title'] . '”',
                 'href' => '/member/report-problem?id=' . rawurlencode($t['tracking_id']), 'cta' => 'Read reply'];
}
// A reviewer replied on a points claim: the member has to answer.
foreach (($gd['claims'] ?? []) as $gc) {
    if ($gc['status'] === 'Needs info') {
        $alerts[] = ['who' => 'Goodies', 'text' => 'A reviewer needs more information on your claim for ' . $gc['activity_name'],
                     'href' => '/member/goodies?claim=' . rawurlencode((string) $gc['tracking_id']), 'cta' => 'Reply'];
    }
}
// Gadgets: a handover to confirm, a question on a request, an approved request, a report to write, recall messages and pickups.
// The due date is formatted with ist_format(), so this page
// does not need includes/member_support_helpers.php.
try {
    $am = new AssetModel();
    foreach ($am->loansForMember((string) $member['member_id']) as $gl) {
        if ($gl['status'] === 'Awaiting acknowledgement') {
            $alerts[] = ['who' => 'Gadgets', 'text' => 'Please confirm ' . $gl['make_model'] . ' and accept the loan agreement', 'href' => '/member/gadgets', 'cta' => 'Open'];
        } elseif ($gl['status'] === 'Active' && ($rep = $am->openReportForLoan((int) $gl['id']))) {
            $alerts[] = ['who' => 'Gadgets', 'text' => 'Your ' . $rep['period'] . ' report on ' . $gl['make_model'] . ' is due ' . ist_format($rep['due_on']), 'href' => '/member/gadgets#report', 'cta' => 'Write report'];
        }
    }
    // An older loan agreement the member has not accepted the update to yet.
    foreach ($am->agreementUpdateDue((string) $member['member_id']) as $au) {
        $alerts[] = ['who' => 'Gadgets', 'text' => 'The loan agreement for ' . $au['tag'] . ' has been updated. Please review and accept it.', 'href' => '/member/gadgets#agreement-update', 'cta' => 'Review'];
    }
    // A confirmed default blocks new gadget loans; the member's way out is to write to DCW Support.
    foreach ($am->memberDefaultState((string) $member['member_id']) as $df) {
        $alerts[] = ['who' => 'Gadgets', 'text' => $df['tag'] . ' is recorded as in default, so you cannot request gadgets. Please write to DCW Support and explain what happened.', 'href' => '/member/talk', 'cta' => 'Write to Support'];
    }
    // Recall chat: a pickup waiting for this member's answer, or messages they have not read.
    foreach ($am->memberChatAlerts((string) $member['member_id']) as $ca) {
        $alerts[] = $ca['kind'] === 'respond'
            ? ['who' => 'Gadgets', 'text' => 'DCW asked you to collect ' . $ca['make_model'] . ' on its behalf. Can you?', 'href' => '/member/gadgets#pickups', 'cta' => 'Answer']
            : ['who' => 'Gadgets', 'text' => 'You have ' . $ca['count'] . ' new message' . ($ca['count'] === 1 ? '' : 's') . ' about ' . $ca['make_model'], 'href' => '/member/gadgets#recall', 'cta' => 'Read'];
    }
    foreach ($am->requestsForMember((string) $member['member_id']) as $gr) {
        if ($gr['status'] === 'Needs info') {
            $alerts[] = ['who' => 'Gadgets', 'text' => 'The DCW team has a question about your request for ' . $gr['make_model'], 'href' => '/member/gadgets', 'cta' => 'Answer'];
        }
    }
} catch (Throwable $e) { app_log_ignored('dashboard.php:gadgets', $e); /* tables not created yet */ }
// Internet support needs a verified Wikimedia username: nudge only when it is open and the member is active.
if ($memberActive && $internetOpen) {
    $profileState = '';
    if ($wmName === '') {
        $profileState = 'Add your Wikimedia username to request internet support';
    } elseif (!$wmOk) {
        $profileState = 'Your Wikimedia username is waiting to be verified';
    }
    if ($profileState !== '') {
        $alerts[] = ['who' => 'Profile', 'text' => $profileState,
                     'href' => '/member/profile', 'cta' => 'Open profile'];
    }
}

// A contest prize on its way: asks for the UPI ID, or says where the voucher goes.
try {
    require_once __DIR__ . '/../../models/ContestRewardModel.php';
    foreach ((new ContestRewardModel())->financeQueue() as $w) {
        if ($w['member_id'] !== $member['member_id']) continue;
        $cash = $w['prize_type'] === 'cash';
        if ($cash && $w['status'] !== 'awaiting_details') continue;
        $choose = !$cash && empty($w['voucher_brand']);
        $alerts[] = ['who' => 'Contest', 'href' => '/contests?c=' . rawurlencode((string) $w['contest_slug']),
                     'text' => 'Congratulations, you won a prize in ' . $w['contest'] . '. '
                         . ($cash ? 'Add your UPI ID.' : ($choose ? 'Choose your voucher.' : 'Your ' . $w['voucher_brand'] . ' voucher is on its way.')),
                     'cta' => $cash ? 'Add UPI ID' : ($choose ? 'Choose voucher' : 'See details')];
    }
} catch (Throwable $e) { app_log_ignored('dashboard.php:contest', $e); }

$icons = [
    'doc'      => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/>',
    'wifi'     => '<path d="M5 12.55a11 11 0 0 1 14.08 0"/><path d="M1.42 9a16 16 0 0 1 21.16 0"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/>',
    'card'     => '<rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/>',
    'search'   => '<circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/>',
    'people'   => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
    'chat'     => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
    'alert'    => '<circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>',
    'bell'     => '<path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/>',
    'user'     => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
    'gift'     => '<rect x="3" y="8" width="18" height="4"/><path d="M5 12v9h14v-9M12 8v13M12 8C9 8 7 3 10 3s2 5 2 5 -1-5 2-5 1 5-2 5"/>',
    'trophy'   => '<path d="M8 21h8M12 17v4M7 4h10v5a5 5 0 0 1-10 0z"/><path d="M7 6H3a4 4 0 0 0 4 5M17 6h4a4 4 0 0 1-4 5"/>',
    'star'     => '<polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>',
];

/** Small inline icon for the dashboard blocks. */
function dash_svg(array $icons, string $key): string
{
    return '<svg class="i" viewBox="0 0 24 24" aria-hidden="true">' . ($icons[$key] ?? '') . '</svg>';
}

/** One tile (engage.css .tile). $href = null renders a disabled tile with a brief reason in the pill. */
function dash_tile(array $icons, string $tone, string $icon, string $title, string $desc, ?string $href, string $pill = ''): void
{
    $tag = $href === null ? 'div' : 'a';
    ?>
    <<?= $tag ?> class="tile<?= $href === null ? ' off' : '' ?>"<?= $href !== null ? ' href="' . htmlspecialchars($href) . '"' : '' ?> data-css="--tone: <?= htmlspecialchars($tone) ?>;">
        <span class="tick"><svg viewBox="0 0 24 24" aria-hidden="true"><?= $icons[$icon] ?></svg></span>
        <span><h3><?= htmlspecialchars($title) ?></h3><p><?= htmlspecialchars($desc) ?></p></span>
        <?php if ($pill !== ''): ?><span class="pill"><?= htmlspecialchars($pill) ?></span>
        <?php else: ?><span class="arrow" aria-hidden="true">&rarr;</span><?php endif; ?>
    </<?= $tag ?>>
    <?php
}

/** One request row, used for both the open list and the archive. */
function dash_request_row(array $r, array $icons): void
{
    ?>
    <div class="req<?= $r['act'] ? ' act' : '' ?>" data-css="--tone: <?= htmlspecialchars($r['tone']) ?>;">
        <span class="tick"><svg viewBox="0 0 24 24" aria-hidden="true"><?= $icons[$r['icon']] ?></svg></span>
        <div>
            <h3><?= htmlspecialchars($r['title']) ?></h3>
            <p class="meta">
                <?= htmlspecialchars($r['type']) ?> &middot; Requested &#8377;<?= dash_money($r['amount']) ?>
                <?php if ($r['paid'] === null && $r['approved'] !== $r['amount']): ?>
                    &middot; Approved &#8377;<?= dash_money($r['approved']) ?>
                <?php endif; ?>
                <?php if ($r['paid'] !== null): ?>
                    &middot; <strong><?= htmlspecialchars($r['paid_label']) ?> &#8377;<?= dash_money($r['paid']) ?></strong>
                <?php endif; ?>
                &middot; <?= htmlspecialchars(ist_format($r['created'])) ?>
                &middot; <code><?= htmlspecialchars($r['tracking']) ?></code><button type="button" class="copy" data-copy="<?= htmlspecialchars($r['tracking']) ?>">Copy</button>
            </p>
        </div>
        <div class="side">
            <span class="pill"><?= htmlspecialchars($r['label']) ?></span>
            <a href="<?= htmlspecialchars(member_request_url($r['tracking'])) ?>"><?= $r['act'] ? 'Take action' : 'View' ?> &rarr;</a>
        </div>
    </div>
    <?php
}

// Why a support tile is locked, if applicable.
$lock = fn(bool $open) => !$memberActive ? 'Renew membership' : (!$open ? 'Currently closed' : '');

// Same page frame as the rest of Engage: the slim top bar with the shared member menu.
// "bare" renders the top bar only (no heading, lead or trail); the greeting is in the identity card.
engage_header([
     'page'    => 'member-dashboard',
    'title'   => 'My dashboard',
    'heading' => 'Hello, ' . $firstName,      // used for the page title and share text only
    'head' => false,                         // top bar only: no heading, lead or trail
    'member'  => $member,
    'tools'   => engage_member_menu($member, ['current' => '/member/dashboard']),
    'wide'    => true,
]);
cert_rows_css();   // icons, buttons and certificate rows shared with /member/certificates
?>
<div class="dash">

    <!-- Greeting and identity (once), then memberships (one slim row each) -->
    <section class="d-id" aria-label="Membership">
        <div class="d-id-top">
            <a class="d-id-link" href="/member/profile" aria-label="Open my profile">
                <span class="d-avatar" aria-hidden="true"><?= htmlspecialchars($initials) ?></span>
                <div class="d-id-who">
                    <h1>Hello, <?= htmlspecialchars($firstName) ?></h1>
                    <p><?= htmlspecialchars($fullName !== '' ? $fullName . ' · ' : '') ?>Member ID <?= htmlspecialchars((string) $member['member_id']) ?></p>
                </div>
            </a>
            <a class="d-btn line d-prof" href="/member/profile">My profile</a>
        </div>

        <ul class="d-ms">
            <?php foreach ($strips as $s): ?>
                <li data-css="--tone: <?= htmlspecialchars($s['tone']) ?>;">
                    <span class="dot" aria-hidden="true"></span>
                    <span class="n"><?= htmlspecialchars($s['name'] !== '' ? $s['name'] : 'DCW membership') ?></span>
                    <span class="st"><?= htmlspecialchars($s['label']) ?></span>
                    <span class="v"><?= htmlspecialchars($s['line']) ?></span>
                    <?php if ($s['renew']): ?><a class="d-btn line" href="/membership">Renew</a><?php endif; ?>
                    <?php if (!empty($s['whatsapp'])): ?><a class="d-btn line" href="<?= htmlspecialchars($s['whatsapp']) ?>" target="_blank" rel="noopener noreferrer">WhatsApp group</a><?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>

        <nav class="d-glance" aria-label="Jump to a section">
            <?php if ($certCount): ?>
            <a class="d-chip u-tone-var-leaf-dark" href="#certificates"><?= cert_icon('award') ?><b><?= (int) $certCount ?></b> certificate<?= $certCount === 1 ? '' : 's' ?></a>
            <?php endif; ?>
            <?php if ($totalApplications): ?>
            <a class="d-chip u-tone-var-primary" href="/member/applications"><?= dash_svg($icons, 'doc') ?><b><?= (int) $totalApplications ?></b> application<?= $totalApplications === 1 ? '' : 's' ?></a>
            <?php endif; ?>
            <?php if ($totalRequests): ?>
            <a class="d-chip u-tone-var-primary" href="#requests"><?= dash_svg($icons, 'card') ?><b><?= (int) $totalRequests ?></b> request<?= $totalRequests === 1 ? '' : 's' ?></a>
            <?php endif; ?>
            <?php if ($pointsBalance !== null): ?>
                <a class="d-chip u-tone-var-accent" href="<?= $gd !== null ? '#goodies' : '/member/goodies' ?>"><?= dash_svg($icons, 'gift') ?><b><?= number_format($pointsBalance) ?></b> point<?= $pointsBalance === 1 ? '' : 's' ?></a>
            <?php endif; ?>
            <a class="d-chip" data-css="--tone: <?= $wmName === '' ? 'var(--muted)' : ($wmOk ? 'var(--leaf-dark)' : '#b45309') ?>;" href="/member/profile#wikimedia"><?= dash_svg($icons, 'user') ?><?php if ($wmName === ''): ?>Add Wikimedia username<?php else: ?><b><?= htmlspecialchars($wmName) ?></b> <?= $wmOk ? 'Verified' : 'Not verified' ?><?php endif; ?></a>
            <?php if (count($tickets)): ?>
            <a class="d-chip u-tone-var-accent" href="#conversations"><?= dash_svg($icons, 'chat') ?><b><?= count($tickets) ?></b> conversation<?= count($tickets) === 1 ? '' : 's' ?></a>
            <?php endif; ?>
        </nav>
    </section>

    <!-- Result of "Email me the link" -->
    <?php if ($draftNotice === 'sent'): ?>
        <div class="alert ok d-note">We have emailed a secure link to <strong><?= htmlspecialchars($email) ?></strong>. Open it to finish your application.</div>
    <?php elseif ($draftNotice === 'failed'): ?>
        <div class="alert error d-note">We could not send the link just now. Please try again in a moment.</div>
    <?php endif; ?>

    <!-- Requires your attention -->
    <?php if (!empty($alerts)): ?>
        <section class="d-attn" role="status" aria-label="Requires your attention">
            <div class="d-attn-head">
                <?= dash_svg($icons, 'bell') ?>
                <span>Requires your attention</span>
                <span class="num"><?= count($alerts) ?></span>
            </div>
            <?php foreach ($alerts as $a): ?>
                <div class="d-attn-item">
                    <p><strong><?= htmlspecialchars((string) $a['who']) ?>:</strong><?= htmlspecialchars((string) $a['text']) ?></p>
                    <?php if (isset($a['draft_id'])): ?>
                        <form method="POST" action="/member/dashboard">
                            <?= CSRF::getInputField() ?>
                            <input type="hidden" name="action" value="send_draft_link">
                            <input type="hidden" name="application_id" value="<?= (int) $a['draft_id'] ?>">
                            <button type="submit" class="d-btn amber"><?= htmlspecialchars((string) $a['cta']) ?></button>
                        </form>
                    <?php else: ?>
                        <a class="d-btn amber" href="<?= htmlspecialchars((string) $a['href']) ?>"><?= htmlspecialchars((string) $a['cta']) ?></a>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        </section>
    <?php endif; ?>

    <!-- Contests: near the top while there is something to show -->
    <?php if (!empty($contests)): ?>
    <section class="panel" id="contests">
        <div class="panel-head">
            <h2>Contests</h2>
            <p><a href="/contests">All contests</a></p>
        </div>
        <div class="tiles">
            <?php foreach ($contests as $x) {
                dash_tile($icons, '#97161b', 'trophy', $x['name'], $x['kind'] . ' · ' . $x['dates'] . ' · ' . $x['when'], $x['url'],
                    $x['joined'] ? 'Joined' : ['open' => 'Open', 'upcoming' => 'Upcoming', 'results' => 'Results'][$x['state']]);
            } ?>
        </div>
    </section>
    <?php endif; ?>

    <!-- My applications: the latest few. Drafts to finish come first. Everything else is on /member/applications -->
    <section class="panel" id="applications">
        <div class="panel-head">
            <div class="c-head">
                <h2>My applications<?php if ($totalApplications > 0): ?><span class="c-count"><?= (int) $totalApplications ?></span><?php endif; ?></h2>
                <?php if ($totalApplications > count($applications)): ?>
                    <a class="c-all" href="/member/applications">View all <?= (int) $totalApplications ?> &rarr;</a>
                <?php endif; ?>
            </div>
            <p>Applications you have started or submitted. Finish a draft, or open one to check its status.</p>
        </div>
        <?php if (empty($applications)): ?>
            <div class="d-empty">
                <strong>No applications yet</strong>
                <p>Programs you apply to will be listed here, including drafts you have not finished.</p>
                <a class="d-btn line" href="/">Browse programs</a>
            </div>
        <?php else: ?>
            <div class="reqs">
                <?php foreach ($applications as $a): ?>
                    <div class="req<?= $a['act'] ? ' act' : '' ?>" data-css="--tone: <?= htmlspecialchars($a['tone']) ?>;">
                        <span class="tick"><svg viewBox="0 0 24 24" aria-hidden="true"><?= $icons['doc'] ?></svg></span>
                        <div>
                            <h3><?= htmlspecialchars($a['title']) ?></h3>
                            <p class="meta">
                                Application &middot; <?= htmlspecialchars(ist_format($a['created'])) ?>
                                &middot; <code><?= htmlspecialchars($a['tracking']) ?></code><button type="button" class="copy" data-copy="<?= htmlspecialchars($a['tracking']) ?>">Copy</button>
                            </p>
                        </div>
                        <div class="side">
                            <span class="pill"><?= htmlspecialchars($a['label']) ?></span>
                            <?php if ($a['act']): ?>
                                <form method="POST" action="/member/dashboard">
                                    <?= CSRF::getInputField() ?>
                                    <input type="hidden" name="action" value="send_draft_link">
                                    <input type="hidden" name="application_id" value="<?= (int) $a['id'] ?>">
                                    <button type="submit" class="d-btn amber">Email me the link</button>
                                </form>
                            <?php else: ?>
                                <a href="/track?id=<?= htmlspecialchars(rawurlencode($a['tracking'])) ?>">View &rarr;</a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
            <?php if ($totalApplications > count($applications)): ?>
                <p class="d-more">Showing the latest <?= count($applications) ?> of <?= $totalApplications ?> applications. <a href="/member/applications">View all</a></p>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <!-- Requests and conversations -->
    <div class="d-two">
        <section class="panel" id="requests">
            <div class="panel-head">
                <h2>My requests</h2>
                <p>Open a request to reply to a reviewer or upload a receipt. Finished requests are kept in the archive.</p>
            </div>
            <?php if (empty($requests) && $totalArchived === 0): ?>
                <div class="d-empty">
                    <strong>No requests submitted yet</strong>
                    <p>Internet support and reimbursement requests submitted by you will be tracked here alongside their status updates.</p>
                    <a class="d-btn line" href="#support">View support options</a>
                </div>
            <?php else: ?>
                <?php if (empty($requests)): ?>
                    <div class="d-empty">
                        <strong>No open requests</strong>
                        <p>Everything you have submitted is complete. Finished requests are in the archive below.</p>
                        <a class="d-btn line" href="#support">View support options</a>
                    </div>
                <?php else: ?>
                    <div class="reqs">
                        <?php foreach ($requests as $r) dash_request_row($r, $icons); ?>
                    </div>
                    <?php if ($totalRequests > count($requests)): ?>
                        <p class="d-more">Showing the latest <?= count($requests) ?> of <?= $totalRequests ?> open requests.</p>
                    <?php endif; ?>
                <?php endif; ?>

                <?php if ($totalArchived > 0): ?>
                    <details class="d-archive">
                        <summary>Archive <span class="c-count"><?= $totalArchived ?></span></summary>
                        <div class="reqs">
                            <?php foreach (array_slice($archivedRequests, 0, 50) as $r) dash_request_row($r, $icons); ?>
                        </div>
                        <?php if ($totalArchived > 50): ?>
                            <p class="d-more">Showing the latest 50 of <?= $totalArchived ?> archived requests.</p>
                        <?php endif; ?>
                    </details>
                <?php endif; ?>
            <?php endif; ?>
        </section>

        <section class="panel" id="conversations">
            <div class="panel-head">
                <h2>My conversations</h2>
                <p>Queries, grievances, and suggestions submitted to <?= htmlspecialchars(MemberTicketModel::SUPPORT_LABEL) ?>.</p>
            </div>
            <?php if (empty($tickets)): ?>
                <div class="d-empty">
                    <strong>No conversations initiated</strong>
                    <p>Have a query or a proposal? Start a conversation, and responses will appear here.</p>
                    <a class="d-btn line" href="/member/talk">Start a conversation</a>
                </div>
            <?php else: ?>
                <div class="reqs">
                    <?php foreach (array_slice($tickets, 0, 8) as $t): ?>
                        <div class="req<?= ($t['last_sender'] === 'staff' && !MemberTicketModel::isClosed((string) $t['status'])) ? ' act' : '' ?> u-tone-106b9a">
                            <span class="tick"><svg viewBox="0 0 24 24" aria-hidden="true"><?= $icons['chat'] ?></svg></span>
                            <div>
                                <h3><?= htmlspecialchars($t['subject']) ?></h3>
                                <p class="meta"><?= htmlspecialchars(MemberTicketModel::LABELS[$t['type']] ?? '') ?> &middot; <?= htmlspecialchars(ist_format($t['updated_at'])) ?> &middot; <code><?= htmlspecialchars($t['tracking_id']) ?></code></p>
                            </div>
                            <div class="side">
                                <span class="pill"><?= htmlspecialchars($t['status']) ?></span>
                                <a href="/member/talk/ticket?id=<?= htmlspecialchars(rawurlencode($t['tracking_id'])) ?>">Open &rarr;</a>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?php if (count($tickets) > 8): ?>
                    <p class="d-more">Showing the latest 8 of <?= count($tickets) ?> conversations.</p>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    </div>

    <!-- Get support -->
    <section class="panel" id="support">
        <div class="panel-head">
            <h2>Get support</h2>
            <p>Request data pack assistance, claim event expenses, reach out to <?= htmlspecialchars(MemberTicketModel::SUPPORT_LABEL) ?>, or report a technical issue.</p>
        </div>
        <div class="tiles">
            <?php
            $l = $lock($internetOpen);
            dash_tile($icons, '#0f766e', 'wifi', 'Internet support', 'Financial assistance for a data pack to facilitate your continued contributions.',
                $l === '' ? '/member/support?type=internet' : null, $l);
            $l = $lock($reimbursementOpen);
            dash_tile($icons, '#0f766e', 'card', 'Reimbursement', 'Claim reimbursement for expenses incurred toward a DCW-aligned event.',
                $l === '' ? '/member/support?type=reimbursement' : null, $l);
            // Open to every signed-in member, including expired ones: someone may need to state the reason.
            dash_tile($icons, '#106b9a', 'chat', 'Talk to ' . MemberTicketModel::SUPPORT_LABEL,
                'Raise a query, lodge a grievance, or share a suggestion.', '/member/talk');
            // Also open to every signed-in member, including expired ones.
            dash_tile($icons, '#0e7490', 'alert', 'Report a problem',
                'Encountered an issue on this portal? Notify the technical team.', '/member/report-problem');
            ?>
        </div>
    </section>

    <!-- Goodies: balance, next goal, latest activity -->
    <?php if ($gd !== null): $gdNext = $gd['goal']['next']; $gdAff = (int) $gd['goal']['affordable']; ?>
    <section class="d-gd" id="goodies" aria-label="My goodies">
        <div>
            <p class="d-gd-k">My goodies</p>
            <div class="d-gd-big"><b><?= number_format($pointsBalance) ?></b><span>points</span>
                <?php if ($gd['pendingSum'] > 0): ?><em>+<?= number_format($gd['pendingSum']) ?> waiting for approval</em><?php endif; ?></div>
            <?php if ($gdNext): $gdCost = (int) $gdNext['points_cost']; $gdPct = max(3, min(100, (int) floor($pointsBalance / $gdCost * 100))); ?>
                <p class="d-gd-goal"><strong><?= number_format($gdCost - $pointsBalance) ?> more points</strong> to get <?= htmlspecialchars((string) $gdNext['name']) ?></p>
                <div class="d-gd-bar" role="progressbar" aria-valuemin="0" aria-valuemax="<?= $gdCost ?>" aria-valuenow="<?= max(0, $pointsBalance) ?>"><i data-css="width:<?= $gdPct ?>%"></i></div>
            <?php elseif ($gdAff > 0): ?>
                <p class="d-gd-goal">You have enough points for every goody on offer.</p>
            <?php endif; ?>
            <div class="d-gd-acts">
                <a class="d-btn fill" href="/member/goodies#catalogue"><?= $gdAff > 0 ? 'Redeem (' . $gdAff . ' available)' : 'See goodies' ?></a>
                <?php if ($gd['claims'] !== null): $gdOpen = count(array_filter($gd['claims'], fn($c) => in_array($c['status'], PointClaimModel::OPEN, true))); ?>
                    <a class="d-btn line" href="/member/goodies?view=claim">Claim points<?= $gdOpen ? ' (' . $gdOpen . ' open)' : '' ?></a>
                <?php endif; ?>
                <a class="d-btn line" href="/member/goodies?view=history">Points history</a>
            </div>
        </div>
        <div class="d-gd-side">
            <h3>Recent activity</h3>
            <?php if (empty($gd['recent'])): ?>
                <p class="d-more u-text-align-left-margin-0">No points yet. They are awarded for attending sessions, mentoring and contributing.</p>
            <?php else: ?>
                <ul>
                    <?php foreach ($gd['recent'] as $gr): $gv = points_entry_view($gr); ?>
                        <li class="<?= $gv['kind'] ?>">
                            <span><?= points_h($gv['title']) ?></span>
                            <small><?= points_h($gv['sub'] !== '' ? $gv['sub'] . ' · ' : '') ?><?= points_h(ist_format((string) $gr['created_at'], 'j M')) ?></small>
                            <strong><?= $gv['points'] >= 0 ? '+' : '−' ?><?= number_format(abs($gv['points'])) ?></strong>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
            <?php foreach ($gd['orders'] as $go): ?>
                <p class="d-gd-ord"><?= points_h($go['status'] === 'Shipped' ? 'Shipped' : 'Order placed') ?>: <?= points_h($go['goody_name']) ?> &middot; <a href="/member/goodies#orders"><?= points_h($go['tracking_id']) ?></a></p>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endif; ?>

    <?php require __DIR__ . '/wiki_activity.php'; ?>

    <!-- My certificates: the latest few. Everything else is on /member/certificates -->
    <section class="panel" id="certificates">
        <div class="panel-head">
            <div class="c-head">
                <h2>My certificates<?php if ($certCount > 0): ?><span class="c-count"><?= (int) $certCount ?></span><?php endif; ?></h2>
                <?php if ($certCount > count($certLatest)): ?>
                    <a class="c-all" href="/member/certificates">View all <?= (int) $certCount ?> &rarr;</a>
                <?php endif; ?>
            </div>
            <p>Issued to you for DCW events. Download the PDF, or open the menu to verify or copy a link.</p>
        </div>
        <?php if (empty($certLatest)): ?>
            <div class="d-empty">
                <strong>No certificates issued yet</strong>
                <p>Certificates appear here after an event team issues them against <?= htmlspecialchars($email) ?>. If you attended an event and cannot find your certificate, please inform DCW Support regarding the email address used.</p>
                <a class="d-btn line" href="/member/talk">Contact DCW Support</a>
            </div>
        <?php else: ?>
            <div class="c-list">
                <?php foreach ($certLatest as $c) cert_row($c, $certBase); ?>
            </div>
        <?php endif; ?>
    </section>

    <!-- More from DCW -->
    <section class="panel">
        <div class="panel-head">
            <h2>More from DCW</h2>
            <p>Active programs and quick links.</p>
        </div>
        <div class="tiles">
            <?php
            dash_tile($icons, '#106b9a', 'search', 'Track an application', 'Check the status of a public application (ID begins with DCW-).', '/track');
            dash_tile($icons, '#97161b', 'people', $memberActive ? 'Membership' : 'Renew membership', 'Join a club or renew your membership.', '/membership');
            if (empty($contests)) dash_tile($icons, '#106b9a', 'trophy', 'Contests', 'Join a contest and track your entries.', '/contests');
            foreach ($programs as $p) {
                $title = $p['title'] ?: ucwords(str_replace(['-', '_'], ' ', $p['form_type']));
                $desc = !empty($p['description']) ? MiniWikiText::stripToPlainText($p['description']) : 'Currently open for applications.';
                dash_tile($icons, '#106b9a', 'doc', $title, mb_strimwidth($desc, 0, 90, '…'), '/' . $p['form_type'], 'Open');
            }
            ?>
        </div>
    </section>

    <!-- Share your feedback: feedback forms are not applications. Members open them without email verification. -->
    <?php if (!empty($feedbackPrograms)): ?>
    <section class="panel" id="feedback">
        <div class="panel-head">
            <h2>Share your feedback</h2>
            <p>Tell us what you think. Signed-in members skip email verification.</p>
        </div>
        <div class="tiles">
            <?php
            foreach ($feedbackPrograms as $p) {
                $title = $p['title'] ?: ucwords(str_replace(['-', '_'], ' ', $p['form_type']));
                $desc = !empty($p['description']) ? MiniWikiText::stripToPlainText($p['description']) : 'Tell us what you think.';
                dash_tile($icons, '#97161b', 'chat', $title, mb_strimwidth($desc, 0, 90, '…'), '/' . $p['form_type'], 'Give feedback');
            }
            ?>
        </div>
    </section>
    <?php endif; ?>

</div>

<?php cert_rows_js(); /* copy buttons (tracking IDs, certificate IDs, links) and the certificate "more" menus */ ?>
<?php engage_footer(); ?>
