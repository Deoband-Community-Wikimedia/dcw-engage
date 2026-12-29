<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../models/FormModel.php';
require_once __DIR__ . '/../../models/FeedbackModel.php';
require_once __DIR__ . '/../../models/ApplicationModel.php';
require_once __DIR__ . '/../../models/MemberModel.php';
require_once __DIR__ . '/../../models/TechIssueModel.php';
require_once __DIR__ . '/../../models/PointsModel.php';
require_once __DIR__ . '/../../models/PointClaimModel.php';
require_once __DIR__ . '/../../models/ReimbursementModel.php';
require_once __DIR__ . '/../../models/InternetSupportModel.php';
require_once __DIR__ . '/../../models/MemberTicketModel.php';
require_once __DIR__ . '/../../models/AssetModel.php';
require_once __DIR__ . '/../../models/WikiActivityModel.php';
require_once __DIR__ . '/../../models/ContestRewardModel.php';
require_once __DIR__ . '/../../models/FinanceLedger.php';
require_once __DIR__ . '/../../includes/finance_view.php';

Auth::requireLogin();

// Each flag mirrors the exact requireRole() call on the page it links to, so
// a link only ever appears for someone who can actually get past its gate:
//   application_review.php   -> requireRole(['organizer', 'owner'])   (program, scholarship and swag forms; membership and feedback forms are left out)
//   feedback_review.php      -> requireRole(['owner', 'organizer'])   (responses to feedback forms; has its own Feedback tab here)
//   event_cards.php          -> requireRole(['organizer', 'owner'])   (event participation cards; has its own Events tab here)
//   reimbursement_review.php -> requireRole(['support_reviewer', 'owner'])
//   internet_review.php      -> requireRole(['support_reviewer', 'owner'])
//   email_member.php         -> requireRole(['support_reviewer', 'owner'])   (email a member, optional PDF; in the Volunteer support tab)
//   goodies.php              -> support_reviewer or owner (checked with Auth::hasAnyRole inside the view)
//   assets.php               -> requireRole(['support_reviewer', 'owner'])   (gadgets: inventory, loans; has its own Gadgets tab here)
//   finance/queue.php        -> requireRole(['finance', 'owner'])   (combined: reimbursements + internet support)
//   finance/closed.php       -> requireRole(['finance', 'owner'])
//   membership_review.php    -> requireRole(['membership_coordinator', 'membership_reviewer', 'owner'])   (organizers: forms only)
//                               Member card PDFs are reached from there (Members tab, or inside an application).
//   community_records.php    -> requireRole(['membership_reviewer', 'owner'])   (Conversation Hour attendance, technical contributors)
//   public_directory.php     -> requireRole(['membership_reviewer', 'organizer', 'owner'])   (who is on the public /members page)
//   team.php                 -> Auth::requireOwner()   (invites, roles and coordinator chapters)
//   member_support.php       -> requireRole(['member_support', 'owner'])   (shown as "DCW Support")
//   tech-issues.php, tech-diagnostics.php -> tech_require_staff()   (technical_manager, owner)
//   report-problem.php       -> any signed-in team account
// Auth::role() is only the PRIMARY role. An account can hold several, and
// requireRole() grants access when ANY matches, so use hasAnyRole() here too.
$canReviewApplications   = Auth::hasAnyRole(['organizer', 'owner']);
$canReadFeedback         = Auth::hasAnyRole(['organizer', 'owner']);   // mirrors feedback_review.php
$canManageEventCards     = Auth::hasAnyRole(['organizer', 'owner']);   // mirrors event_cards.php
$canReviewReimbursements = Auth::hasAnyRole(['support_reviewer', 'owner']);
$canReviewInternet       = Auth::hasAnyRole(['support_reviewer', 'owner']);
$canEmailMembers         = Auth::hasAnyRole(['support_reviewer', 'owner']);   // mirrors email_member.php
$canManageGoodies        = Auth::hasAnyRole(['support_reviewer', 'owner']);   // mirrors goodies.php
$canManageAssets         = Auth::hasAnyRole(['support_reviewer', 'owner']);   // mirrors assets.php
$canProcessFinance       = Auth::hasAnyRole(['finance', 'owner']);
$canReviewMembership     = Auth::hasAnyRole(['membership_coordinator', 'membership_reviewer', 'owner']);
$canManageTeam           = Auth::isOwner();
$canWorkMemberSupport    = Auth::hasAnyRole(['member_support', 'owner']);
$canWorkTech             = Auth::hasAnyRole(TechIssueModel::STAFF_ROLES);
$canManageRecords        = Auth::hasAnyRole(['membership_reviewer', 'owner']);   // mirrors community_records.php
$canManageDirectory      = Auth::hasAnyRole(['membership_reviewer', 'organizer', 'owner']);   // mirrors public_directory.php

/**
 * Runs one count. Returns null when it cannot be read (a table or migration is missing), so that badge is simply
 * left out instead of breaking the page. null = "no number shown"; 0 = "All clear".
 */
function dash_count(callable $f): ?int
{
    try {
        return (int) $f();
    } catch (Throwable $e) {
        app_log_ignored('dashboard.php:count', $e);
        return null;
    }
}

// Technical: open count for the queue tile, and this person's own reports that have a new reply.
$techOpen = 0; $techWaiting = [];
try {
    $techModel = new TechIssueModel();
    if ($canWorkTech) $techOpen = $techModel->openCount();
    $techWaiting = $techModel->awaitingReporter('team', strtolower((string) Auth::email()));
} catch (Throwable $e) { app_log_ignored('dashboard.php:47', $e); /* tables not created yet */ }

// Goodies: awards waiting for a second reviewer, new orders, and members' claims for points. Each one is a number on
// its own row, and together they are the badge on the Goodies tab. If the goodies tables (or the claims migration)
// have not been created yet, that number is simply left out (null).
$goodiesAwards = $goodiesOrders = $goodiesClaims = null;
if ($canManageGoodies) {
    try {
        $goodiesTotals = (new PointsModel())->totals();
        $goodiesAwards = (int) $goodiesTotals['awaiting_second'];
        $goodiesOrders = (int) $goodiesTotals['requested'];
    } catch (Throwable $e) { app_log_ignored('dashboard.php:goodies', $e); /* tables not created yet */ }
    $goodiesClaims = dash_count(fn() => (new PointClaimModel())->awaitingCount());   // migration not run yet: null
}
$goodiesWaiting = (int) $goodiesAwards + (int) $goodiesOrders + (int) $goodiesClaims;

// Gadgets: loans waiting for the member to accept the agreement, open loans, borrow requests nobody has decided yet,
// quarterly reports that are flagged or overdue, recalled gadgets past their return date, and recall replies waiting
// for an answer. A count that cannot be read (tables not created yet) stays null and is left out. Requests, reports,
// overdue recalls and recall replies are the reviewer's move, so those make up the tab badge; loans waiting for the
// member to accept the agreement are the member's move.
$assetsAwaiting = $assetsOpen = $assetRequests = $assetReports = $assetRecalls = $assetReplies = $assetPickups = $assetDefaults = null;
if ($canManageAssets) {
    $assetsAwaiting = dash_count(fn() => (new AssetModel())->awaitingAckCount());
    $assetsOpen     = dash_count(fn() => (new AssetModel())->openLoanCount());
    $assetRequests  = dash_count(fn() => (new AssetModel())->pendingRequestCount());     // asked, not decided
    $assetReports   = dash_count(fn() => (new AssetModel())->reportAttentionCount());    // flagged, or overdue
    $assetRecalls   = dash_count(fn() => (new AssetModel())->overdueRecallCount());      // recalls past their date
    $assetReplies   = dash_count(fn() => (new AssetModel())->recallRepliesWaitingCount());   // replies to answer
    $assetDefaults  = dash_count(fn() => (new AssetModel())->defaultsAwaitingStaffCount());   // overdue recalls flagged for a default: decide
    $assetPickups   = dash_count(fn() => (new AssetModel())->pickupsNeedingStaffCount());    // a collector declined or was struck off: reassign
}
$assetsWaiting = (int) $assetRequests + (int) $assetReports + (int) $assetRecalls + (int) $assetReplies + (int) $assetPickups + (int) $assetDefaults;

// Volunteer support, finance side: approved claims awaiting payment, recharges to do, receipts to check. The same
// lists the finance queue shows, so the numbers here always match it.
$financeReimb = $financeRecharge = $financeReceipts = null;
if ($canProcessFinance) {
    $financeReimb    = dash_count(fn() => count((new ReimbursementModel())->listForFinanceQueue()));
    $financeRecharge = dash_count(fn() => count((new InternetSupportModel())->listForRechargeQueue()));
    $financeReceipts = dash_count(fn() => count((new InternetSupportModel())->listForReceiptVerification()));
}
$financeKnown = array_filter([$financeReimb, $financeRecharge, $financeReceipts], fn($v) => $v !== null);
$financeTotal = $financeKnown ? (int) array_sum($financeKnown) : null;

// Contest prizes ready to pay: cash prizes with a UPI ID, and vouchers the winner has chosen (the same rule the
// /finance/contest-prizes page uses to show "Mark sent"). Winners still to add their details are not counted.
$contestPrizes = null;
if ($canProcessFinance) {
    $contestPrizes = dash_count(fn() => count(array_filter(
        (new ContestRewardModel())->financeQueue(),
        fn($w) => $w['status'] === 'ready' && ($w['prize_type'] === 'cash' || !empty($w['voucher_brand']))
    )));
}

// Volunteer support, reviewer side, and DCW Support conversations. Each number mirrors what the matching page lists
// as needing someone right now, so the badge here always matches that page:
//   reimbursements   Submitted, Under Review and Payment Failed (ReimbursementModel::countAwaitingReview). Claims sent
//                    back to the applicant are not counted: the next move is theirs.
//   internet support Submitted and Recharge Failed, the same split internet_review.php makes. Requests waiting on the
//                    applicant are not counted. This reads the review list and counts it; a countAwaitingReview() on
//                    InternetSupportModel would avoid loading the rows.
//   conversations    not closed and the member wrote last (MemberTicketModel::countAwaitingStaff). Conversations about
//                    staff are counted for owners only, as on the DCW Support page.
// A count that cannot be read stays null and is simply left out.
$reimbReview = $internetReview = $ticketsOpen = null;
if ($canReviewReimbursements) {
    $reimbReview = dash_count(fn() => (new ReimbursementModel())->countAwaitingReview());
}
if ($canReviewInternet) {
    $internetReview = dash_count(fn() => count(array_filter(
        (new InternetSupportModel())->listForReview(),
        fn($r) => in_array($r['status'], ['Submitted', 'Recharge Failed'], true)
    )));
}
if ($canWorkMemberSupport) {
    $ticketsOpen = dash_count(fn() => (new MemberTicketModel())->countAwaitingStaff(Auth::isOwner()));
}

$supportWaiting = (int) $financeTotal + (int) $reimbReview + (int) $internetReview + (int) $contestPrizes;
$techTabWaiting = (int) $techOpen + (int) $ticketsOpen;

// Who gets which forms. Mirrors FormModel::userCanOpen(), which form_manager.php enforces:
//   membership forms -> membership_reviewer, owner (all chapters);
//                       membership_coordinator (their own chapters only)
//   other forms      -> organizer, owner
// Hiding tiles is tidiness, not security.
$canManageForms        = Auth::hasAnyRole(['organizer', 'owner']);
$isCoordinator         = Auth::hasAnyRole(['membership_coordinator']);
$canSeeMembershipForms = Auth::hasAnyRole(['membership_reviewer', 'owner']) || $isCoordinator;
// "New membership form": mirrors FormModel::userCanEdit() for a membership slug (owner, or a coordinator for their own
// chapters; the builder limits the coordinator to those chapters). Reviewers and organizers cannot create them.
$canCreateMembershipForms = Auth::hasAnyRole(['owner']) || $isCoordinator;

// Only a pure coordinator is limited to chapters; a reviewer sees them all.
$chapterLimited = Auth::hasAnyRole(['membership_coordinator'])
    && !Auth::hasAnyRole(['membership_reviewer', 'owner']);

$canReviewAny  = $canReviewReimbursements || $canReviewInternet;
$canSeeSupport = $canReviewAny || $canEmailMembers || $canProcessFinance;

// Forms. Fetched after the role flags; each user only gets the forms
// they could actually open (FormModel::userCanOpen, same rule as form_manager.php).
$formModel = new FormModel();
$forms = array_filter($formModel->getAllForms(), fn($f) => FormModel::userCanOpen($f));

// Feedback forms keep their responses in feedback_responses, not applications, so getAllForms()'s
// applicant_count is always 0 for them. Fetch the real counts here: form id => response count.
// If the feedback table has not been created yet, the counts are simply left empty.
$feedbackCounts = [];
try {
    foreach ((new FeedbackModel())->feedbackForms() as $fbForm) {
        $feedbackCounts[(int) $fbForm['id']] = (int) $fbForm['response_count'];
    }
} catch (Throwable $e) { app_log_ignored('dashboard.php:81', $e); /* migration not run yet */ }

// Group the forms by kind. FormModel::kindOf() is the one place a form's kind is decided: membership from the
// slug, everything else from the schema's "kind", no kind = 'application' (a program form).
// $formsByKind: kind => forms. Every kind in FormModel::KINDS has an entry, empty or not.
$formsByKind = FormModel::groupByKind($forms);

// Each kind keeps the same active/closed split. Open forms show by default; closed ones sit behind a toggle.
// "Open" means switched on AND not past its deadline (FormModel::isOpen), so a form that closed by deadline
// moves to the closed group on its own.
$openByKind = []; $closedByKind = [];
foreach ($formsByKind as $kind => $rows) {
    [$openByKind[$kind], $closedByKind[$kind]] = FormModel::splitByOpen($rows);
}

$fbTotal = 0;
foreach ($formsByKind['feedback'] as $f) $fbTotal += (int) ($feedbackCounts[(int) $f['id']] ?? 0);

// One tab per kind of form, in this order. The tab ids are kept ('forms', 'feedback') so old #forms and
// #feedback links still open the same tab.
//   see     who may open forms of this kind (same rule as FormModel::userCanOpen)
//   always  true: the tab shows even with no forms yet (so the "New form" button is reachable);
//           false: the tab only appears once there is a form of that kind
//   new     "+ New ..." button target, or '' when this person cannot create forms of this kind
$kindTabs = [
    'application' => [
        'id' => 'forms', 'label' => 'Forms', 'icon' => 'doc',
        'see' => $canManageForms, 'always' => true,
        'intro' => 'Program forms: open, close and edit them. Decide on the responses in Application review.',
        'new' => $canManageForms ? '/admin/builder' : '', 'newLabel' => '+ New form',
        'none' => 'No forms yet. Create one with the button above.', 'noneOpen' => 'No forms are open right now.',
        'closedLabel' => 'Closed forms',
    ],
    'scholarship' => [
        'id' => 'scholarships', 'label' => 'Scholarships', 'icon' => 'badge',
        'see' => $canManageForms, 'always' => false,
        'intro' => 'Scholarship and fellowship forms. Letters and award confirmation are set up for each program in Application review.',
        'new' => $canManageForms ? '/admin/builder?kind=scholarship' : '', 'newLabel' => '+ New scholarship form',
        'none' => 'No scholarship forms yet.', 'noneOpen' => 'No scholarship forms are open right now.',
        'closedLabel' => 'Closed scholarship forms',
    ],
    'swag' => [
        'id' => 'swag', 'label' => 'Swag', 'icon' => 'archive',
        'see' => $canManageForms, 'always' => false,
        'intro' => 'Swag forms. Accepted applications are marked as dispatched in Application review.',
        'new' => $canManageForms ? '/admin/builder?kind=swag' : '', 'newLabel' => '+ New swag form',
        'none' => 'No swag forms yet.', 'noneOpen' => 'No swag forms are open right now.',
        'closedLabel' => 'Closed swag forms',
    ],
    'membership' => [
        'id' => 'membership', 'label' => 'Membership forms', 'icon' => 'people',
        'see' => $canSeeMembershipForms, 'always' => true,
        'intro' => ($chapterLimited ? 'Membership forms for your chapters' : 'Membership forms for every chapter')
                 . '. Open, close and extend them here; decide on the responses in Membership review.',
        'new' => $canCreateMembershipForms ? '/admin/builder' : '', 'newLabel' => '+ New membership form',
        'none' => 'No membership forms to show.', 'noneOpen' => 'No membership forms are open right now.',
        'closedLabel' => 'Closed membership forms',
    ],
    'feedback' => [
        'id' => 'feedback', 'label' => 'Feedback', 'icon' => 'smile',
        'see' => $canReadFeedback, 'always' => true,
        'intro' => 'Read what people told us, email a respondent, or delete a response. '
                 . $fbTotal . ' response' . ($fbTotal === 1 ? '' : 's') . ' across '
                 . count($formsByKind['feedback']) . ' form' . (count($formsByKind['feedback']) === 1 ? '' : 's') . '.',
        'new' => $canReadFeedback ? '/admin/builder?kind=feedback' : '', 'newLabel' => '+ New feedback form',
        'none' => 'No feedback forms yet. Create one with the button above.', 'noneOpen' => 'No feedback forms are open right now.',
        'closedLabel' => 'Closed feedback forms',
    ],
];
foreach ($kindTabs as $k => $t) {
    $kindTabs[$k]['show'] = $t['see'] && ($t['always'] || !empty($formsByKind[$k]));
}

// Applications waiting for a first decision (New or Submitted), across the program, scholarship and swag forms this
// person can open (membership and feedback forms are left out). Shown as a count on the "Application review" row.
// Closed and test programs ARE counted: the review queue lists them as soon as they have an open application, so the
// number here always matches what the queue shows. Uses ApplicationModel::countAwaitingByForm() (one GROUP BY
// query); if the query fails, the count is simply left out.
$appsWaiting = 0;
if ($canReviewApplications) {
    try {
        $reviewable = [];
        foreach ($forms as $f) {
            // Membership forms are reviewed in Membership review, feedback forms are read in the Feedback tab.
            if (!FormModel::reviewedInApplicationReview($f)) continue;
            $reviewable[(int) $f['id']] = true;
        }
        foreach ((new ApplicationModel())->countAwaitingByForm() as $formId => $n) {
            if (isset($reviewable[(int) $formId])) $appsWaiting += (int) $n;
        }
    } catch (Throwable $e) { $appsWaiting = null; }
}

// Membership applications waiting for a first decision (New or Submitted), limited to the chapters this person
// may see (a coordinator sees only their own). One COUNT query; left out if the query fails.
$membershipWaiting = 0;
if ($canReviewMembership) {
    try {
        $memberModel = new MemberModel();
        $memberScope = $memberModel->scopeFor(Auth::roles(), (string) Auth::email());   // null = every chapter
        $membershipWaiting = $memberModel->countAwaiting($memberScope);
    } catch (Throwable $e) { $membershipWaiting = null; }
}

// "Waiting for you": everything above with a number greater than zero, as one line of links at the top of the page,
// so nothing waiting is out of sight in a section that is not open. [label, count, link].
// Gadget loans waiting for the member to accept the agreement are the member's move, so they are not listed here.
$attention = [];
$addAttention = function (string $one, string $many, ?int $n, string $href, bool $late = false) use (&$attention): void {
    if ($n !== null && $n > 0) $attention[] = [$n === 1 ? $one : $many, $n, $href, $late];
};
if ($canReviewApplications)   $addAttention('application to review', 'applications to review', $appsWaiting, '/admin/application-review');
if ($canReviewMembership)     $addAttention('membership request', 'membership requests', $membershipWaiting, '/admin/membership-review');
if ($canReviewReimbursements) $addAttention('reimbursement to review', 'reimbursements to review', $reimbReview, '/admin/reimbursements/review');
if ($canReviewInternet)       $addAttention('internet request to review', 'internet requests to review', $internetReview, '/admin/internet-review');
if ($canProcessFinance)       $addAttention('payment or receipt in finance', 'payments and receipts in finance', $financeTotal, '/finance');
if ($canProcessFinance) {
    // Links to the project of the oldest request still waiting.
    try {
        $asked = array_values(array_filter((new FinanceLedger())->fundRequests(), fn($r) => $r['status'] === 'Pending'));
        if ($asked) $addAttention('fund request to decide', 'fund requests to decide', count($asked), '/finance/projects/view?id=' . (int) end($asked)['project_id'] . '&tab=reserved');
    } catch (Throwable $e) { app_log_ignored('dashboard:fund-requests', $e); }
}
if ($canProcessFinance)       $addAttention('contest prize to pay', 'contest prizes to pay', $contestPrizes, '/finance/contest-prizes');
if ($canManageGoodies) {
    $addAttention('award needs a second reviewer', 'awards need a second reviewer', $goodiesAwards, '/admin/goodies?tab=award');
    $addAttention('points claim', 'points claims', $goodiesClaims, '/admin/goodies?tab=claims');
    $addAttention('new goodies order', 'new goodies orders', $goodiesOrders, '/admin/goodies?tab=redemptions');
}
if ($canManageAssets) {
    $addAttention('gadget request to decide', 'gadget requests to decide', $assetRequests, '/admin/asset-requests');
    $addAttention('gadget report needs attention', 'gadget reports need attention', $assetReports, '/admin/asset-reports');
    $addAttention('recalled gadget not returned', 'recalled gadgets not returned', $assetRecalls, '/admin/assets?view=loans', true);
    $addAttention('recall reply to answer', 'recall replies to answer', $assetReplies, '/admin/assets?view=loans');
    $addAttention('gadget flagged for a default', 'gadgets flagged for a default', $assetDefaults, '/admin/assets?view=loans#defaults', true);
    $addAttention('recalled gadget needs a new collector', 'recalled gadgets need a new collector', $assetPickups, '/admin/assets?view=loans');
}
if ($canWorkMemberSupport)    $addAttention('member conversation', 'member conversations', $ticketsOpen, '/admin/member-support');
if ($canWorkTech)             $addAttention('open problem report', 'open problem reports', $techOpen, '/admin/tech-issues');

// The "Review" tab holds the application and membership queues; records and lists are under "Members and records".
// Feedback is read, not decided on, so it has its own tab. Everything else is its own tab too.
$showReviewPanel = $canReviewApplications || $canReviewMembership;
$showPeoplePanel = $canManageRecords || $canManageDirectory;
$canRunContests  = Auth::hasAnyRole(['organizer', 'owner']);
$reviewIntro = ($canReviewApplications && $canReviewMembership)
    ? 'Decide on applications to our programs and on membership requests' . ($chapterLimited ? ' for your chapters' : '') . '.'
    : ($canReviewApplications
        ? 'Decide on applications to our programs, across every form in one list.'
        : 'Review new applications and renewals' . ($chapterLimited ? ' for your chapters' : '') . '.');

// One tab for member conversations and the technical tools.
$showSupportTech = $canWorkMemberSupport || $canWorkTech;

// Inner SVG markup for the card icons (24x24 viewBox, stroke icons).
$icons = [
    'trophy' => '<path d="M8 21h8M12 17v4M7 4h10v5a5 5 0 0 1-10 0z"/><path d="M7 6H3a4 4 0 0 0 4 5M17 6h4a4 4 0 0 1-4 5"/>',
    'gift'   => '<rect x="3" y="8" width="18" height="4"/><path d="M5 12v9h14v-9M12 8v13M12 8C9 8 7 3 10 3s2 5 2 5 -1-5 2-5 1 5-2 5"/>',
    'smile'  => '<circle cx="12" cy="12" r="10"/><path d="M8 14s1.5 2 4 2 4-2 4-2M9 9h.01M15 9h.01"/>',
    'calendar' => '<rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/>',
    'doc'    => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/>',
    'people' => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
    'check'  => '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/>',
    'inbox'  => '<polyline points="22 12 16 12 14 15 10 15 8 12 2 12"/><path d="M5.45 5.11L2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/>',
    'wifi'   => '<path d="M5 12.55a11 11 0 0 1 14.08 0"/><path d="M1.42 9a16 16 0 0 1 21.16 0"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/>',
    'card'   => '<rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/>',
    'archive'=> '<polyline points="21 8 21 21 3 21 3 8"/><rect x="1" y="3" width="22" height="5"/><line x1="10" y1="12" x2="14" y2="12"/>',
    'chat'   => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
    'alert'  => '<circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>',
    'pulse'  => '<polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>',
    'star'   => '<polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>',
    'badge'  => '<rect x="5" y="2" width="14" height="20" rx="2"/><line x1="9" y1="6" x2="15" y2="6"/><circle cx="12" cy="12" r="2.5"/><line x1="8.5" y1="18" x2="15.5" y2="18"/>',
    'laptop' => '<rect x="3" y="4" width="18" height="12" rx="2"/><line x1="2" y1="20" x2="22" y2="20"/>',
];

// The sections, in order: [id, label, icon, number waiting (0 = none)].
$vtabs = [];
if ($showReviewPanel) $vtabs[] = ['review',   'Review',               'inbox', (int) $appsWaiting + (int) $membershipWaiting];
if ($canSeeSupport)   $vtabs[] = ['support',  'Volunteer support',    'card',  $supportWaiting];
if ($canManageGoodies) $vtabs[] = ['goodies', 'Goodies',              'gift',  $goodiesWaiting];
if ($canManageAssets)  $vtabs[] = ['assets',  'Gadgets',              'laptop', $assetsWaiting];
// One tab for each kind of form, then Events, then Feedback (no badge on any of them: forms have nothing "waiting").
$formKindOrder = ['application', 'scholarship', 'swag', 'membership'];
foreach ($formKindOrder as $k) {
    if ($kindTabs[$k]['show']) $vtabs[] = [$kindTabs[$k]['id'], $kindTabs[$k]['label'], $kindTabs[$k]['icon'], 0];
}
if ($canManageEventCards) $vtabs[] = ['events', 'Events',             'calendar', 0];
if ($kindTabs['feedback']['show']) $vtabs[] = [$kindTabs['feedback']['id'], $kindTabs['feedback']['label'], $kindTabs['feedback']['icon'], 0];
if ($showSupportTech) $vtabs[] = ['tech',     'Support & technical',  'chat',  $techTabWaiting];

// Entries that open their own page instead of a panel.
$links = ['contests' => '/admin/contests', 'events' => '/admin/event-cards', 'funds' => '/admin/fund-requests'];

// Card groups, in order. Each entry of $vtabs lands in one of them.
if ($showPeoplePanel) $vtabs[] = ['people', 'Members and records', 'people', 0];
if ($canRunContests)  $vtabs[] = ['contests', 'Contests', 'trophy', 0];
if (Auth::hasAnyRole(['organizer', 'owner'])) $vtabs[] = ['funds', 'Fund requests', 'card', 0];
$groups = [
    'People'    => ['review', 'people', 'membership'],
    'Programs'  => ['forms', 'scholarships', 'contests', 'events'],
    'Resources' => ['support', 'funds', 'assets', 'goodies', 'swag'],
    'Support'   => ['tech', 'feedback'],
];
// Which groups sit in which column of the workspace home.
$columns = [['People', 'Support'], ['Programs'], ['Resources']];
// The short line under each section's name.
$about = [
    'review' => 'Applications and membership requests', 'people' => 'Member list and history', 'membership' => 'Joining and renewal forms',
    'forms' => 'Program application forms', 'scholarships' => 'Scholarship forms', 'contests' => 'Wiki contests', 'events' => 'Event cards',
    'support' => 'Reimbursements and internet', 'assets' => 'Inventory and loans', 'goodies' => 'Goodies for members', 'funds' => 'Ask for activity money', 'swag' => 'Swag forms',
    'tech' => 'Member and technical queries', 'feedback' => 'Feedback forms and responses',
];
$byId = array_column($vtabs, null, 0); $vtabs = []; $grouped = [];
foreach ($groups as $name => $ids) {
    foreach ($ids as $gid) {
        if (isset($byId[$gid])) { $grouped[$name][] = $byId[$gid]; $vtabs[] = $byId[$gid]; }
    }
}

/**
 * Renders one list row (one per line). $count: a number > 0 shows an amber "7 waiting" chip, 0 shows a green
 * "All clear" chip, null shows nothing. $badge (optional text, e.g. "5 open") shows an amber chip instead.
 */
function lrow(array $icons, string $tone, string $icon, string $title, string $desc, string $href, ?int $count = null, string $badge = ''): void
{
    ?>
    <a class="lrow" href="<?= htmlspecialchars($href) ?>" data-css="--tone: <?= htmlspecialchars($tone) ?>;">
        <span class="tick"><svg viewBox="0 0 24 24" aria-hidden="true"><?= $icons[$icon] ?></svg></span>
        <span>
            <h3><?= htmlspecialchars($title) ?></h3>
            <p><?= htmlspecialchars($desc) ?></p>
        </span>
        <span class="lside">
            <?php if ($badge !== ''): ?>
                <span class="chip attn"><?= htmlspecialchars($badge) ?></span>
            <?php elseif ($count !== null && $count > 0): ?>
                <span class="chip attn"><?= (int) $count ?> waiting</span>
            <?php elseif ($count === 0): ?>
                <span class="chip clear">&#10003; All clear</span>
            <?php endif; ?>
            <span class="arrow" aria-hidden="true">&rarr;</span>
        </span>
    </a>
    <?php
}

/**
 * Renders one form tile (open or closed). Shows when an open form closes, and
 * "Closed (deadline)" for a form that has run past its deadline.
 *
 * The kind comes from FormModel::kindOf(). Feedback forms differ in two ways: the response count comes from
 * $feedbackCounts (their responses are not in `applications`), and the tile opens the feedback page
 * (/admin/feedback-review), which is also where they are edited, closed and reopened . Every other kind
 * opens the form manager. The tile does not name the kind: each kind has its own tab.
 */
function form_tile(array $icons, array $form, array $feedbackCounts = []): void
{
    $open       = FormModel::isOpen($form);
    $byDeadline = FormModel::closedByDeadline($form);
    $hasDeadline = !empty($form['deadline_at']);
    $kind       = FormModel::kindOf($form);
    $isFeedback = $kind === 'feedback';
    $count      = $isFeedback ? (int) ($feedbackCounts[(int) $form['id']] ?? 0) : (int) $form['applicant_count'];
    $tone       = $open ? 'var(--leaf-dark)' : 'var(--slate)';
    $icon       = ['feedback' => 'smile', 'membership' => 'people', 'scholarship' => 'badge', 'swag' => 'archive'][$kind] ?? 'doc';

    $pill = $open ? 'Active' : ($byDeadline ? 'Closed (deadline)' : 'Closed');

    $sub = '/' . $form['form_type'] . ' · ' . $count . ' response' . ($count !== 1 ? 's' : '');
    if ($open && $hasDeadline) {
        $sub .= ' · closes ' . ist_label($form['deadline_at']);
    } elseif ($byDeadline) {
        $sub .= ' · closed ' . ist_label($form['deadline_at']);
    }

    $href = $isFeedback
        ? '/admin/feedback-review?form=' . (int) $form['id']
        : '/admin/form_manager?id=' . (int) $form['id'];
    ?>
    <a class="tile" href="<?= htmlspecialchars($href) ?>" data-css="--tone: <?= $tone ?>;">
        <span class="tick"><svg viewBox="0 0 24 24" aria-hidden="true"><?= $icons[$icon] ?></svg></span>
        <span>
            <h3><?= htmlspecialchars($form['title']) ?></h3>
            <p><?= htmlspecialchars($sub) ?></p>
        </span>
        <span class="pill"><?= htmlspecialchars($pill) ?></span>
    </a>
    <?php
}

/**
 * Renders the panel for one kind of form: heading, optional "New" button, the open forms as tiles, and the
 * closed ones behind a toggle. $tab is one entry of $kindTabs; $open and $closed are that kind's forms.
 * Every kind uses this, so they all look and behave the same.
 */
function forms_panel(array $icons, array $tab, array $open, array $closed, array $feedbackCounts): void
{
    ?>
                <section class="vpanel" id="p-<?= htmlspecialchars($tab['id']) ?>" aria-labelledby="t-<?= htmlspecialchars($tab['id']) ?>" hidden>
                    <div class="panel-head">
                        <h2><?= htmlspecialchars($tab['label']) ?></h2>
                        <p><?= htmlspecialchars($tab['intro']) ?></p>
                        <?php if ($tab['new'] !== ''): ?>
                            <a class="btn-ghost head-act" href="<?= htmlspecialchars($tab['new']) ?>"><?= htmlspecialchars($tab['newLabel']) ?></a>
                        <?php endif; ?>
                    </div>
                    <?php if ($open): ?>
                        <div class="tiles">
                            <?php foreach ($open as $form) form_tile($icons, $form, $feedbackCounts); ?>
                        </div>
                    <?php else: ?>
                        <div class="empty-note"><?= htmlspecialchars($closed ? $tab['noneOpen'] : $tab['none']) ?></div>
                    <?php endif; ?>

                    <?php if ($closed): ?>
                        <details class="closed-forms">
                            <summary><?= htmlspecialchars($tab['closedLabel']) ?> (<?= count($closed) ?>)</summary>
                            <div class="tiles">
                                <?php foreach ($closed as $form) form_tile($icons, $form, $feedbackCounts); ?>
                            </div>
                        </details>
                    <?php endif; ?>
                </section>
    <?php
}

// The top bar (the menu with the email, Team, Audit log, Chapter themes and Sign out) is added by engage_header() on
// every staff page. The Workspace is the top level, so it has no back link.
engage_header([
    'title'   => 'Organizer workspace',
    'heading' => 'Workspace',
    'lead'    => 'Everything you can review, approve and manage, in one place.',
    'wide'    => true,
    'back'    => null,
]);
?>

        <div id="ws-ledger">
        <?php if ($canProcessFinance):
            // Money of the projects running today. Upcoming and ended ones stay on the ledger page.
            // Left out quietly if the ledger tables are not there yet.
            $ledger = null; $projects = [];
            try {
                $fin = new FinanceLedger();
                $projects = $fin->projects();
                $ledger = array_map(fn($p) => $p + $fin->totals((int) $p['id']), array_values(array_filter($projects, 'finance_is_active')));
            } catch (Throwable $e) { app_log_ignored('dashboard:ledger', $e); }
            if ($ledger !== null): ?>
            <section aria-labelledby="ledger-h">
                <h2 class="sec-title" id="ledger-h">Project ledger</h2>
                <link rel="stylesheet" href="<?= htmlspecialchars(engage_asset('/assets/css/ledger.css')) ?>">
                <?php if (!$projects): ?><p><a class="btn-ok" href="/finance/projects">Set up your first project</a></p>
                <?php elseif (!$ledger): ?><p>No project is running today. <a href="/finance/projects">See all projects</a></p>
                <?php endif;
                foreach ($ledger as $p) {
                    $url = '/finance/projects/view?id=' . (int) $p['id'];
                    $actions = '<a class="btn-ok" href="' . $url . '&amp;tab=expenses">Add expense</a><a class="btn-ghost" href="' . $url . '&amp;tab=releases">Add money received</a><a class="btn-ghost" href="' . $url . '">Open ledger</a>'
                        . ($p['missing_receipts'] ? '<span class="lg-flag">' . (int) $p['missing_receipts'] . ($p['missing_receipts'] === 1 ? ' receipt' : ' receipts') . ' pending</span>' : '');
                    finance_panel($p, $p, $actions, $p['name'], $url);
                } ?>
            </section>
        <?php endif; endif; ?>

        </div>

        <?php if ($attention): ?>
            <section class="needs"><h2>Needs action</h2><ul>
                <?php foreach ($attention as [$label, $n, $href, $late]): ?>
                    <li<?= $late ? ' class="late"' : '' ?>><a href="<?= htmlspecialchars($href) ?>"><b><?= (int) $n ?></b> <?= htmlspecialchars($label) ?></a></li>
                <?php endforeach; ?>
            </ul></section>
        <?php endif; ?>

        <?php foreach ($techWaiting as $t): ?>
            <div class="action-banner" role="status">
                <strong>Technical team:</strong>
                <span>New reply on &ldquo;<?= htmlspecialchars($t['title']) ?>&rdquo;.</span>
                <a href="/admin/report-problem?id=<?= htmlspecialchars(rawurlencode($t['tracking_id'])) ?>">Read it</a>
            </div>
        <?php endforeach; ?>

        <?php if (!$vtabs): ?>
            <div class="empty-note">Nothing is assigned to your account yet. Ask an owner to give you a role.</div>
        <?php else: ?>
        <nav class="ws-home" id="ws-home" aria-label="Workspace sections">
            <?php foreach ($columns as $column):
                $column = array_intersect($column, array_keys($grouped));
                if (!$column) continue; ?>
                <div class="ws-col">
                    <?php foreach ($column as $name): ?>
                        <section class="ws-group">
                            <h2><?= htmlspecialchars($name) ?></h2>
                            <?php foreach ($grouped[$name] as [$id, $label, $icon, $num]): ?>
                                <a class="ws-row" id="t-<?= $id ?>" href="<?= htmlspecialchars($links[$id] ?? '#' . $id) ?>">
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><?= $icons[$icon] ?></svg>
                                    <span><b><?= htmlspecialchars($label) ?></b><small><?= htmlspecialchars($about[$id] ?? '') ?></small></span>
                                    <?php if ($num > 0): ?><span class="chip attn"><?= (int) $num ?> waiting</span><?php endif; ?>
                                </a>
                            <?php endforeach; ?>
                        </section>
                    <?php endforeach; ?>
                </div>
            <?php endforeach; ?>
        </nav>

        <div class="adm-main ws-open" id="ws-open" hidden>
                <a class="ws-back" id="ws-back" href="/admin/dashboard">&larr; All sections</a>
                <noscript><link rel="stylesheet" href="<?= htmlspecialchars(engage_asset('/assets/css/noscript.css')) ?>"></noscript>

                <?php if ($showReviewPanel): ?>
                <section class="vpanel" id="p-review" aria-labelledby="t-review" hidden>
                    <div class="panel-head">
                        <h2>Review</h2>
                        <p><?= htmlspecialchars($reviewIntro) ?></p>
                    </div>
                    <div class="lrows">
                        <?php
                        if ($canReviewApplications) {
                            lrow($icons, 'var(--primary)', 'inbox', 'Application review',
                                'Responses to every program form, grouped by program. Accept, reject or send back.',
                                '/admin/application-review', $appsWaiting);
                        }
                        if ($canReviewMembership) {
                            lrow($icons, 'var(--accent)', 'people', 'Membership review',
                                'New applications and renewals, the member list and membership cards.',
                                '/admin/membership-review', $membershipWaiting);
                        }
                        ?>
                    </div>
<?php
    $waiting = []; $formNames = [];
    if ($canReviewApplications) {
        foreach ($forms as $f) {
            if (!FormModel::reviewedInApplicationReview($f)) continue;
            $schema = $f['schema'] ?? (json_decode((string) ($f['schema_json'] ?? ''), true) ?: []);
            $formNames[(int) $f['id']] = (string) ($schema['title'] ?? $f['form_type'] ?? 'Form');
        }
        try { $waiting = (new ApplicationModel())->oldestAwaiting(array_keys($formNames)); }
        catch (Throwable $e) { app_log_ignored('dashboard.php:waiting', $e); }
    }
?>
<?php if ($waiting): ?>
                    <div class="card waiting">
                        <h3>Waiting longest</h3>
                        <table>
                            <thead><tr><th>Applicant</th><th>Program</th><th>Waiting</th></tr></thead>
                            <tbody>
<?php foreach ($waiting as $w): $days = max(0, (int) floor((time() - strtotime((string) $w['created_at'])) / 86400)); ?>
                                <tr>
                                    <td><a href="/admin/application-review?id=<?= (int) $w['id'] ?>"><?= htmlspecialchars((string) ($w['applicant_name'] ?: $w['email'])) ?></a></td>
                                    <td><?= htmlspecialchars($formNames[(int) $w['form_id']] ?? '') ?></td>
                                    <td><?= $days === 0 ? 'Today' : $days . ($days === 1 ? ' day' : ' days') ?></td>
                                </tr>
<?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
<?php endif; ?>
                </section>
                <?php endif; ?>

                <?php if ($showPeoplePanel): ?>
                <section class="vpanel" id="p-people" aria-labelledby="t-people" hidden>
                    <div class="panel-head"><h2>Members and records</h2><p>Community records, the public list and member activity.</p></div>
                    <div class="lrows">
                        <?php
                        if ($canReviewMembership) {   // same roles as membership_review.php
                            $membersDesc = 'Everyone accepted through membership review.';
                            try {
                                $peopleModel = new MemberModel();
                                $n = $peopleModel->peopleCount('', $peopleModel->scopeFor(Auth::roles(), (string) Auth::email()));
                                $membersDesc = $n . ($n === 1 ? ' member' : ' members') . ', accepted through membership review.';
                            } catch (Throwable $e) {
                                app_log_ignored('dashboard.php:members', $e);
                            }
                            lrow($icons, 'var(--leaf-dark)', 'people', 'Members', $membersDesc, '/admin/membership-review?tab=members');
                        }
                        if ($canManageRecords) {
                            lrow($icons, 'var(--leaf-dark)', 'check', 'Community records',
                                'Log Conversation Hour attendance and keep the technical contributors list. Internet support reads from these.',
                                '/admin/community-records');
                        }
                        if ($canManageDirectory) {
                            lrow($icons, 'var(--leaf-dark)', 'people', 'Public members list',
                                'Who appears on the public members page: current members, alumni and earlier-list names. See opt-outs and remove entries.',
                                '/admin/public-directory');
                        }
                        if ($canManageDirectory) {   // same roles as activity.php
                            $activityDesc = 'Global edits and edits in the last 30 days for members with a verified username.';
                            try {
                                $activity = (new WikiActivityModel())->overview();
                                if ($activity) {
                                    $editing = count(array_filter($activity, fn($r) => (int) $r['recent'] > 0));
                                    $activityDesc = $editing . ' of ' . count($activity) . ' members edited in the last 30 days.';
                                }
                            } catch (Throwable $e) {
                                app_log_ignored('dashboard.php:activity', $e);   // migration not run yet
                            }
                            lrow($icons, 'var(--leaf-dark)', 'pulse', 'Member activity', $activityDesc, '/admin/activity');
                        }
                        ?>
                    </div>
                </section>
                <?php endif; ?>

                <?php if ($canSeeSupport): ?>
                <section class="vpanel" id="p-support" aria-labelledby="t-support" hidden>
                    <div class="panel-head">
                        <h2>Volunteer support</h2>
                        <p>Reimbursements and internet support, from review to payment.</p>
                        <div class="legend">
                            <?php if ($canReviewAny): ?><span class="u-tone-var-leaf-dark"><i></i>Review</span><?php endif; ?>
                            <?php if ($canProcessFinance): ?><span class="u-tone-var-amber"><i></i>Finance</span><?php endif; ?>
                        </div>
                    </div>
                    <div class="lrows">
                        <?php
                        if ($canReviewReimbursements) {
                            lrow($icons, 'var(--leaf-dark)', 'check', 'Reimbursement review',
                                'Approve or reject claims. Line items and receipts only, no payment details.', '/admin/reimbursements/review', $reimbReview);
                        }
                        if ($canReviewInternet) {
                            lrow($icons, 'var(--leaf-dark)', 'wifi', 'Internet support review',
                                'Judge reasons and packages. No phone numbers shown.', '/admin/internet-review', $internetReview);
                        }
                        if ($canEmailMembers) {
                            lrow($icons, 'var(--leaf-dark)', 'chat', 'Email a member',
                                'Send a message to a member, with an optional PDF such as a support letter. Their address is never shown.',
                                '/admin/email-member');
                        }
                        if ($canManageTeam) {
                            lrow($icons, 'var(--leaf-dark)', 'chat', 'Email many members',
                                'Queue one message to a chapter or to every active member. It is sent slowly in the background.',
                                '/admin/email-bulk');
                        }
                        if ($canProcessFinance) {
                            lrow($icons, 'var(--amber)', 'card', 'Finance queue',
                                'Pay claims, recharge numbers and check receipts, one tab for each.', '/finance', $financeTotal);
                            lrow($icons, 'var(--amber)', 'archive', 'Closed requests',
                                'Paid and closed requests, with a receipt PDF for each.', '/finance/closed');
                            lrow($icons, 'var(--amber)', 'trophy', 'Contest prizes',
                                'Pay cash prizes by UPI and send vouchers to contest winners.', '/finance/contest-prizes', $contestPrizes);
                        }
                        ?>
                    </div>
                </section>
                <?php endif; ?>

                <?php if ($canManageGoodies): ?>
                <section class="vpanel" id="p-goodies" aria-labelledby="t-goodies" hidden>
                    <div class="panel-head">
                        <h2>Goodies</h2>
                        <p>Award points to members, manage the catalogue and fulfil orders.</p>
                    </div>
                    <div class="lrows">
                        <?php
                        lrow($icons, 'var(--primary)', 'star', 'Award points',
                            'Award points for activities, approve large awards, or take points back.', '/admin/goodies?tab=award', $goodiesAwards);
                        lrow($icons, 'var(--primary)', 'inbox', 'Claims',
                            'Points members have claimed for activities DCW did not log: approve, reject or ask for more information.', '/admin/goodies?tab=claims', $goodiesClaims);
                        lrow($icons, 'var(--primary)', 'check', 'Activities and points',
                            'What members can earn points for, and how many. Changing points revises past awards.', '/admin/goodies?tab=activities');
                        lrow($icons, 'var(--primary)', 'doc', 'Catalogue',
                            'The goodies members can redeem, and what each costs in points.', '/admin/goodies?tab=catalogue');
                        lrow($icons, 'var(--leaf-dark)', 'inbox', 'Orders',
                            'Order, ship and deliver what members have redeemed.', '/admin/goodies?tab=redemptions', $goodiesOrders);
                        ?>
                    </div>
                </section>
                <?php endif; ?>

                <?php if ($canManageAssets): ?>
                <section class="vpanel" id="p-assets" aria-labelledby="t-assets" hidden>
                    <div class="panel-head">
                        <h2>Gadgets</h2>
                        <p>What DCW holds, who has it, and what is on the public register.</p>
                    </div>
                    <div class="lrows">
                        <?php
                        lrow($icons, 'var(--primary)', 'laptop', 'Inventory',
                            'Add gadgets and photos, set what is public, issue a gadget and record its return.', '/admin/assets');
                        lrow($icons, 'var(--primary)', 'inbox', 'Borrow requests',
                            'Members asking to borrow a gadget: approve, ask a question or reject.', '/admin/asset-requests', $assetRequests);
                        lrow($icons, 'var(--leaf-dark)', 'check', 'Quarterly reports',
                            'Where each gadget was used. Flagged and overdue reports come first.', '/admin/asset-reports', $assetReports);
                        lrow($icons, 'var(--leaf-dark)', 'card', 'Loans',
                            'Who holds what, loans waiting for the member to accept the agreement, recall messages, collectors to reassign, and recalled gadgets not yet returned.', '/admin/assets?view=loans', (int) $assetRecalls + (int) $assetReplies + (int) $assetPickups + (int) $assetDefaults);
                        lrow($icons, 'var(--leaf-dark)', 'people', 'Public register',
                            'The page everyone can see: only gadgets you have made public, with no serial numbers or holders.', '/asset_register');
                        ?>
                    </div>
                </section>
                <?php endif; ?>

                <?php
                // One panel per kind of form: program forms ('forms'), scholarships, swag and membership.
                foreach ($formKindOrder as $k) {
                    if ($kindTabs[$k]['show']) {
                        forms_panel($icons, $kindTabs[$k], $openByKind[$k], $closedByKind[$k], $feedbackCounts);
                    }
                }
                ?>

                <?php if ($kindTabs['feedback']['show']) forms_panel($icons, $kindTabs['feedback'], $openByKind['feedback'], $closedByKind['feedback'], $feedbackCounts); ?>

                <?php if ($showSupportTech): ?>
                <section class="vpanel" id="p-tech" aria-labelledby="t-tech" hidden>
                    <div class="panel-head">
                        <h2>Member support &amp; technical</h2>
                        <p>Conversations from members, reported problems and health checks.</p>
                    </div>
                    <div class="lrows">
                        <?php
                        if ($canWorkMemberSupport) {
                            lrow($icons, 'var(--primary)', 'chat', 'DCW Support',
                                'Read and answer member conversations. Replies are emailed as a notification only.', '/admin/member-support', $ticketsOpen);
                        }
                        if ($canWorkTech) {
                            lrow($icons, 'var(--primary-dark)', 'alert', 'Reported problems',
                                'Problems from members and the team. Reporters show only as "Member" or by team email.',
                                '/admin/tech-issues', null, $techOpen > 0 ? $techOpen . ' open' : '');
                            lrow($icons, 'var(--primary-dark)', 'pulse', 'Diagnostics',
                                'Read-only health checks: server, database, security and storage.', '/admin/tech-diagnostics');
                        }
                        ?>
                    </div>
                </section>
                <?php endif; ?>

        </div>
        <?php endif; ?>

<script nonce="<?= Csp::nonce() ?>">
// The page opens on the section cards. A card sets the address (#forms) and shows that section alone, so Back,
// refresh and old links work. A plain /admin/dashboard is left as it is.
(function () {
    var home = document.getElementById('ws-home');
    if (!home) return;
    var open = document.getElementById('ws-open');
    var ledger = document.getElementById('ws-ledger');
    var panels = [].slice.call(open.querySelectorAll('.vpanel'));
    var current = '';
    function sync(moveFocus) {
        var id = location.hash.slice(1);
        var panel = document.getElementById('p-' + id);
        if (id && !panel) return;   // some other anchor, such as a skip link
        panels.forEach(function (p) { p.hidden = p !== panel; });
        home.hidden = ledger.hidden = !!panel;
        open.hidden = !panel;
        if (moveFocus) {
            var target = panel ? panel.querySelector('h2') : document.getElementById('t-' + current);
            if (target) {
                if (panel) target.tabIndex = -1;
                target.focus();
            }
        }
        current = panel ? id : '';
    }
    document.getElementById('ws-back').addEventListener('click', function (e) {
        e.preventDefault();
        history.pushState(null, '', location.pathname + location.search);
        sync(true);
    });
    window.addEventListener('popstate', function () { sync(true); });
    sync(false);
})();
</script>
<?php engage_footer(); ?>
