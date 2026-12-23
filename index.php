<?php
/**
 * DCW Engage Portal - Main Router
 * 
 * Strict Vanilla PHP 8.x + PDO implementation.
 * Ensures clean architecture, separating routing from business logic.
 */

// Initialize application (Session, DB, CSRF, Configuration).
// The session is started inside init.php so that every entry point gets the
// same hardened cookie flags. Starting one here first would win and quietly
// drop them (HttpOnly, SameSite), which the admin login depends on.
require_once __DIR__ . '/includes/init.php';

$requestPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$basePath = '/'; // Update this depending on subdirectory hosting

$route = str_replace($basePath, '/', $requestPath);
$route = rtrim($route, '/');
if ($route === '') $route = '/';

// Modern Dynamic Routing Engine
if ($route === '/' || $route === '/index.php') {
    require __DIR__ . '/views/home.php';
} elseif ($route === '/admin/login') {
    require __DIR__ . '/views/admin/login.php';
} elseif ($route === '/unsubscribe') {
    require __DIR__ . '/views/unsubscribe.php';
} elseif ($route === '/csp-report') {
    require __DIR__ . '/views/csp_report.php';
} elseif ($route === '/admin/2fa') {
    require __DIR__ . '/views/admin/two_factor.php';
} elseif ($route === '/admin/security') {
    require __DIR__ . '/views/admin/security.php';
} elseif ($route === '/admin/logout') {
    require __DIR__ . '/views/admin/logout.php';
} elseif ($route === '/admin/forgot-password') {
    // Public: the whole point is that the visitor cannot sign in.
    require __DIR__ . '/views/admin/forgot_password.php';
} elseif ($route === '/admin/reset-password') {
    require __DIR__ . '/views/admin/reset_password.php';
} elseif ($route === '/admin/accept-invite') {
    // Public on purpose: the visitor has no account yet. The invite token in
    // the query string is what authorises this page.
    require __DIR__ . '/views/admin/accept_invite.php';
} elseif ($route === '/admin/team') {
    require __DIR__ . '/views/admin/team.php';
} elseif ($route === '/admin/stats') {
    require __DIR__ . '/views/admin/stats.php';
} elseif ($route === '/admin/audit') {
    require __DIR__ . '/views/admin/audit.php';
} elseif ($route === '/admin/dashboard') {
    require __DIR__ . '/views/admin/dashboard.php';

// Owner-only preview of chapter colors and logos. The owner check is inside the view (Auth::requireOwner()).
} elseif ($route === '/admin/chapter-themes') {
    require __DIR__ . '/views/admin/chapter-themes.php';
} elseif ($route === '/admin/form_manager') {
    require __DIR__ . '/views/admin/form_manager.php';

// Responses to feedback forms (forms whose schema has "kind": "feedback"). Feedback is not tracked and has
// no review queue: this page only lists responses. Role check is inside the view: requireRole(['owner',
// 'organizer']) plus FormModel::userCanOpen() for the form being viewed. Under /admin so
// Auth::isSafeNext() lets the login redirect bring people back.
} elseif ($route === '/admin/feedback-review') {
    require __DIR__ . '/views/admin/feedback_review.php';

// One queue for the responses to every ordinary (non-membership) form, the
// counterpart of /admin/membership-review. Role check is inside the view:
// requireRole(['organizer', 'owner']). Under /admin so Auth::isSafeNext()
// lets the login redirect bring people back.
} elseif ($route === '/admin/application-review') {
    require __DIR__ . '/views/admin/application_review.php';

} elseif ($route === '/admin/builder') {
    require __DIR__ . '/views/admin/builder.php';
} elseif ($route === '/admin/preview_form') {
    require __DIR__ . '/views/admin/preview_form.php';

// --- Diagnostic & Issue Reporting (Admin) ------------------------------
} elseif ($route === '/admin/report-problem') {
    require __DIR__ . '/views/admin/report-problem.php';
} elseif ($route === '/admin/tech-diagnostics') {
    require __DIR__ . '/views/admin/tech-diagnostics.php';
} elseif ($route === '/admin/tech-issues') {
    require __DIR__ . '/views/admin/tech-issues.php';

// --- Membership -------------------------------------------------------
// Public landing page: two dropdowns that send people to the right builder
// form (membership-generic, membership-amu, ... or the current renewal form).
// A literal route, so it must come before the catch-all dynamic form route
// below or 'membership' would be treated as a form slug of its own.
} elseif ($route === '/membership') {
    require __DIR__ . '/views/membership.php';

// Public directory of DCW members: Wikimedia usernames and clubs only, current members and alumni.
// No sign-in. Not indexed by search engines (the view sends X-Robots-Tag: noindex). Members can opt
// out from /member/profile. A literal route, so it must come before the catch-all dynamic form route
// below or 'members' would be treated as a form slug of its own.
} elseif ($route === '/members') {
    require __DIR__ . '/views/members.php';

    // Member activities
    } elseif ($route === '/members/activity') {
    require __DIR__ . '/views/member_activity.php';
// Organisers' view of the public members list: counts, and who opted out. Read-only. Role check is
// inside the view: requireRole(['membership_reviewer', 'organizer', 'owner']). Under /admin so
// Auth::isSafeNext() lets the login redirect bring people back.
} elseif ($route === '/admin/public-directory') {
    require __DIR__ . '/views/admin/public_directory.php';

// --- Member login (Member ID + password) -------------------------------
// Public pages for members: sign in, sign out, and set or reset a password
// from an emailed one-time link. Separate from /admin: members and organizers
// have their own sessions. Literal routes (and the token pattern), so they must
// come before the catch-all dynamic form route below.
} elseif ($route === '/member/login') {
    require __DIR__ . '/views/member/login.php';
} elseif ($route === '/member/logout') {
    require __DIR__ . '/views/member/logout.php';
} elseif ($route === '/member/forgot') {
    require __DIR__ . '/views/member/forgot.php';
} elseif ($route === '/member/forgot-id') {
    require __DIR__ . '/views/member/forgot_id.php';
} elseif ($route === '/member/dashboard') {
    // Signed-in members only: the view calls MemberSession::requireLogin() itself.
    require __DIR__ . '/views/member/dashboard.php';

// Signed-in members only. Wikimedia username (verified by a reviewer or coordinator).
} elseif ($route === '/member/profile') {
    require __DIR__ . '/views/member/profile.php';

// Signed-in members only. Points earned for contributing to DCW, and goodies redeemed with them.
// The view calls MemberSession::requireLogin() itself. Reviewers manage this at /admin/goodies.
} elseif ($route === '/member/goodies') {
    require __DIR__ . '/views/member/goodies.php';

// Signed-in members only. The member's own membership card (QR code), and the same card as a PDF
// that is built in memory and downloaded. The public page the QR code opens is /card/{token} below.
} elseif ($route === '/member/card') {
    require __DIR__ . '/views/member/card.php';
} elseif ($route === '/member/card/pdf') {
    require __DIR__ . '/views/member/card_pdf.php';

// Full list of the member's certificates, with search and paging. The dashboard
// shows only the latest few and links here. Signed-in members only.
} elseif ($route === '/member/certificates') {
    require __DIR__ . '/views/member/certificates.php';

// Full list of the member's applications, with search, status and year filters and paging. The dashboard
// shows only the latest few and links here. Signed-in members only: the view calls
// MemberSession::requireLogin() itself.
} elseif ($route === '/member/applications') {
    require __DIR__ . '/views/member/applications.php';

// --- Member support requests (signed-in members only) -------------------
// Internet support and reimbursement are members-only. The member signs in,
// starts a request at /member/support?type=internet|reimbursement, and then
// follows it (reply to a reviewer, upload a receipt) at /member/request?id=IS-... / RB-...
// Each view calls MemberSession::requireLogin() itself, and the login redirect
// brings the member back (see MemberSession::isSafeNext()).
} elseif ($route === '/member/support') {
    require __DIR__ . '/views/member/support.php';
} elseif ($route === '/member/request') {
    require __DIR__ . '/views/member/request.php';

// --- Diagnostic & Issue Reporting (Member) -----------------------------
} elseif ($route === '/member/report-problem') {
    require __DIR__ . '/views/member/report-problem.php';

// Member support conversations (complaints, suggestions, questions).
// Signed-in members only; each view calls MemberSession::requireLogin().
} elseif ($route === '/member/talk') {
    require __DIR__ . '/views/member/ticket_new.php';
} elseif ($route === '/member/talk/ticket') {
    require __DIR__ . '/views/member/ticket.php';

} elseif (preg_match('/^\/member\/set-password\/([a-f0-9]{64})$/', $route, $matches)) {
    global $memberSetToken;
    $memberSetToken = $matches[1];
    require __DIR__ . '/views/member/set_password.php';
// Wiki activities
    } elseif ($route === '/admin/activity') {
    require __DIR__ . '/views/admin/activity.php';

    // --- Gadgets ----------------------------------------------------------
// Public register: no sign-in. /gadgets/<tag> shows one gadget (tag like DCW-LAP-008). A hidden or retired
// gadget's page is a 404. Literal routes, so they come before the catch-all dynamic form route below.
} elseif ($route === '/asset_register') {
    require __DIR__ . '/views/asset_register.php';
} elseif (preg_match('/^\/asset_register\/(DCW-[A-Z]{3}-\d{3,5})$/', $route, $matches)) {
    global $gadgetTag;
    $gadgetTag = $matches[1];
    require __DIR__ . '/views/asset_register.php';

// Signed-in members: the gadget they hold, and the loan agreement. The view calls MemberSession::requireLogin().
} elseif ($route === '/member/gadgets') {
    require __DIR__ . '/views/member/gadgets.php';

// Staff: inventory, loans, handover and return. Role check is inside the view: requireRole(['support_reviewer', 'owner']).
} elseif ($route === '/admin/assets') {
    require __DIR__ . '/views/admin/assets.php';

    // Gadget borrow requests and quarterly reports (staff). Role check is inside each view: requireRole(['support_reviewer', 'owner']).
} elseif ($route === '/admin/asset-requests') {
    require __DIR__ . '/views/admin/asset_requests.php';
} elseif ($route === '/admin/asset-reports') {
    require __DIR__ . '/views/admin/asset_reports.php';

    // Gadget CSV export (staff). Role check is inside the view: requireRole(['support_reviewer', 'owner']).
} elseif ($route === '/admin/asset-export') {
    require __DIR__ . '/views/admin/asset_export.php';

// Public membership check, opened by scanning a member's QR code. No sign-in and no session needed: the
// 32-character token in the link is what identifies the card (see MemberCardModel). A literal pattern, so it
// must come before the catch-all dynamic form route below.
} elseif (preg_match('/^\/card\/([a-f0-9]{32})$/', $route, $matches)) {
    global $cardToken;
    $cardToken = $matches[1];
    require __DIR__ . '/views/card_check.php';

// Public event card check, opened by scanning the QR code on an event participation card (Train a Wikipedian
// and other events). Same idea as /card/{token} above: no sign-in, and the 32-character token is what
// identifies the card (see EventCardModel). Shows only first name and last initial, role and event.
// A literal pattern, so it must come before the catch-all dynamic form route below.
} elseif (preg_match('/^\/event-card\/([a-f0-9]{32})$/', $route, $matches)) {
    global $eventCardToken;
    $eventCardToken = $matches[1];
    require __DIR__ . '/views/event_card_check.php';

// Coordinator / reviewer queue for membership applications. Role check is
// inside the view: requireRole(['membership_coordinator', 'membership_reviewer',
// 'organizer', 'owner']); coordinators only ever see their assigned chapters.
// Under /admin so Auth::isSafeNext() lets the login redirect bring people back.
} elseif ($route === '/admin/membership-review') {
    require __DIR__ . '/views/admin/membership_review.php';

// Conversation Hour attendance + technical contributors. Role check is inside the view:
// requireRole(['membership_reviewer', 'owner']).
} elseif ($route === '/admin/community-records') {
    require __DIR__ . '/views/admin/community_records.php';

// Goodies: award points to members, manage the catalogue, fulfil orders. Role check is inside the view:
// support_reviewer or owner (a signed-in person without either role gets a 403 page). Under /admin so
// Auth::isSafeNext() lets the login redirect bring people back.
} elseif ($route === '/admin/goodies') {
    require __DIR__ . '/views/admin/goodies.php';

// Email a member: a support reviewer or owner finds a member, writes a message and optionally attaches one PDF
// (for example a support letter). The member's address is never shown, there is no Reply-To, and the PDF is
// sent straight from PHP's temporary upload and never stored. Role check is inside the view:
// requireRole(['support_reviewer', 'owner']). Under /admin so Auth::isSafeNext() lets the login redirect
// bring people back.
} elseif ($route === '/admin/email-member') {
    require __DIR__ . '/views/admin/email_member.php';

// Owners only: queue one message to a group of members, sent slowly by cron/send_member_bulk.php.
} elseif ($route === '/admin/email-bulk') {
    require __DIR__ . '/views/admin/email_bulk.php';

// Old address: coordinators' chapters are now managed on the Team page (the separate view was removed).
} elseif ($route === '/admin/membership-access') {
    header('Location: /admin/team', true, 302);
    exit;

// Admin view for membership card management.
} elseif ($route === '/admin/membership-card') {
    require __DIR__ . '/views/admin/membership_card.php';

// Event participation cards: create an event, add its people (confirmed scholarship mentees, organisers,
// facilitators) and download the print file. Role check is inside the view: requireRole(['organizer', 'owner']).
// Under /admin so Auth::isSafeNext() lets the login redirect bring people back.
} elseif ($route === '/admin/event-cards') {
    require __DIR__ . '/views/admin/event_cards.php';

// DCW Support queue for member complaints, suggestions and questions.
// Role check is inside the view: requireRole(['member_support', 'owner']).
} elseif ($route === '/admin/member-support') {
    require __DIR__ . '/views/admin/member_support.php';

// Contests. Public to read; adding entries needs "Log in with Wikimedia" (OAuth), not a member login.
// /contests/login, /contests/callback and /contests/logout are all handled by views/contests/auth.php, which
// reads the last part of $route. Staff create contests and judge under /admin/contests. Literal routes, so
// they come before the catch-all dynamic form route below.
} elseif ($route === '/contests') {
    require __DIR__ . '/views/contests.php';
} elseif ($route === '/contests/login' || $route === '/contests/callback' || $route === '/contests/logout') {
    require __DIR__ . '/views/contests/auth.php';
// Old address (and the dashboard tile): the view only redirects to /contests.
} elseif ($route === '/member/contests') {
    require __DIR__ . '/views/member/contests.php';
} elseif ($route === '/admin/photo-contests') {
    require __DIR__ . '/views/admin/photo_contests.php';
} elseif ($route === '/admin/contests') {
    require __DIR__ . '/views/admin/contests.php';

} elseif ($route === '/track') {
    // Public "check my application status" lookup (see #32) — a form's
    // slug is matched by the catch-all below, so this has to come before it.
    // Applications (DCW-) only. Reimbursement (RB-) and internet support (IS-)
    // IDs are sent on to /member/request by the view itself.
    require __DIR__ . '/views/track.php';
// Uploaded files (application answers, receipts). Direct /uploads/ requests are refused by .htaccess;
// the view checks who is asking before it sends anything.
} elseif ($route === '/file') {
    require __DIR__ . '/views/file.php';
// Scholarship award confirmation: the private link in an award letter (see AwardConfirmationModel). The 64-character
// token identifies one awarded application; no sign-in. Literal pattern, so it must come before the catch-all form route.
} elseif (preg_match('/^\/confirm\/([a-f0-9]{64})$/', $route, $matches)) {
    global $confirmToken;
    $confirmToken = $matches[1];
    require __DIR__ . '/views/forms/confirm.php';
} elseif (preg_match('/^\/resume\/([a-zA-Z0-9_-]+)$/', $route, $matches)) {
    $token = $matches[1];
    global $resumeToken;
    $resumeToken = $token;
    require __DIR__ . '/views/forms/resume.php';

// --- Legacy support URLs ----------------------------------------------
// Support moved to /member/support (members only, no email verification).
// These old public URLs just redirect, carrying the query string over (minus
// any old ?verify= token, which no longer does anything). /reimbursement and
// /internet-support preselect the matching type.
// Literal routes, so they must come before the catch-all dynamic form route
// below or they would be treated as form types of their own.
// 302 while rolling out; switch to 301 once everything has been confirmed.
// NOTE: a redirect turns a POST into a GET, so no form may post to these URLs.
} elseif ($route === '/support' || $route === '/reimbursement' || $route === '/internet-support') {
    $query = $_GET;
    unset($query['verify']);
    if ($route === '/internet-support') {
        $query['type'] = 'internet';
    } elseif ($route === '/reimbursement') {
        $query['type'] = 'reimbursement';
    }
    header('Location: /member/support' . ($query ? '?' . http_build_query($query) : ''), true, 302);
    exit;

// --- Reimbursements (staff) -------------------------------------------
// Admin/organizer substance review — global, not per event. Auth/role
// check happens inside the view itself (requireRole(['owner','organizer'])),
// same pattern as the rest of /admin.
} elseif ($route === '/admin/reimbursements/review') {
    require __DIR__ . '/views/admin/reimbursement_review.php';

// --- Finance (combined) -----------------------------------------------
// One queue for reimbursement payments AND internet support recharges /
// receipt checks, with a tab for each. Deliberately NOT under /admin — see
// the note in require_role.php about keeping this off any admin-facing
// navigation. Role check is inside the views: requireRole(['finance', 'owner']).
} elseif ($route === '/finance') {
    require __DIR__ . '/views/finance/queue.php';

// Combined index of closed requests (reimbursements paid + internet support
// closed), each linking to its own receipt PDF.
} elseif ($route === '/finance/closed') {
    require __DIR__ . '/views/finance/closed.php';

// Contest prizes
    } elseif ($route === '/finance/contest-prizes') {
    require __DIR__ . '/views/finance/contest_prizes.php';

// Legacy finance URLs. The view files behind these are now thin stubs that
// set $financeDefaultTab and include queue.php / closed.php, so old
// bookmarks and links keep landing on the right tab.
} elseif ($route === '/finance/reimbursements') {
    require __DIR__ . '/views/finance/reimbursement_queue.php';

} elseif ($route === '/finance/reimbursements/paid') {
    require __DIR__ . '/views/finance/reimbursement_paid.php';

// Payment-confirmation PDF for one Paid request, generated on demand and
// streamed straight to the browser — nothing is saved to the server. Auth/
// role check happens inside the view (requireRole(['finance', 'owner'])).
} elseif (preg_match('/^\/finance\/reimbursements\/receipt\/(\d+)$/', $route, $matches)) {
    global $reimbursementReceiptId;
    $reimbursementReceiptId = (int) $matches[1];
    require __DIR__ . '/views/finance/reimbursement_receipt.php';

// --- Internet support (staff) -----------------------------------------
// Support reviewers decide whether a request is reasonable. Auth/role check
// is inside the view: requireRole(['support_reviewer', 'owner']). Under
// /admin so Auth::isSafeNext() lets the login redirect bring people back.
} elseif ($route === '/admin/internet-review') {
    require __DIR__ . '/views/admin/internet_review.php';

// Legacy finance URL for internet support: now a stub that opens the
// combined queue on the Internet support tab.
} elseif ($route === '/finance/internet-support') {
    require __DIR__ . '/views/finance/internet_support.php';

// Legacy closed-requests URL: stub that opens /finance/closed on the
// Internet support tab.
} elseif ($route === '/finance/internet-support/closed') {
    require __DIR__ . '/views/finance/internet_closed.php';

// Receipt PDF for one Closed request, generated on demand and streamed to
// the browser; nothing is saved to the server. Role check is inside the view.
} elseif (preg_match('/^\/finance\/internet-support\/receipt\/(\d+)$/', $route, $matches)) {
    global $internetReceiptId;
    $internetReceiptId = (int) $matches[1];
    require __DIR__ . '/views/finance/internet_receipt.php';

} else {
    // Dynamic form routing
    // Extract the form type from the route (e.g., '/scholarship' -> 'scholarship')
    global $formType;
    $formType = trim($route, '/');
    
    // Pass control to the public form renderer
    // The renderer will handle checking the database for the schema and rendering it.
    require __DIR__ . '/views/forms/renderer.php';
}
