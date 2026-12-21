<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/wikitext.php';
require_once __DIR__ . '/../../includes/app_log.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../includes/wiki_username.php';
require_once __DIR__ . '/../../models/MemberModel.php';
require_once __DIR__ . '/../../models/MemberProfileModel.php';
require_once __DIR__ . '/../../models/MemberStrikeModel.php';
require_once __DIR__ . '/../../includes/mail/membership_mailer.php';

// Organizers only work with application forms, so they are not in this list.
requireRole(['membership_coordinator', 'membership_reviewer', 'owner']);

$model = new MemberModel();
$profiles = new MemberProfileModel();
$strikes = new MemberStrikeModel();
// Pass the FULL role list: an account can hold several roles, and Auth::role() is only the primary one.
$scope = $model->scopeFor(Auth::roles(), (string) Auth::email());   // null = every chapter
// Changing which Member ID a club membership uses is a reviewer decision, not a coordinator one.
$canLinkIds = Auth::hasAnyRole(['membership_reviewer', 'owner']);
// Striking members off and reinstating them: reviewers and owners only.
$canStrike = $canLinkIds;

// Profile rights: reviewers and owners for everyone; a coordinator for a person who holds at least
// one membership in a chapter assigned to them. Every profile write goes through this check.
$mayEditProfile = function (string $memberId) use ($model, $scope, $canLinkIds): bool {
    if ($canLinkIds || $scope === null) return true;
    if (!$scope) return false;
    foreach ($model->membershipsFor($memberId) as $m) {
        if (in_array(trim((string) ($m['chapter'] ?? '')), $scope, true)) return true;
    }
    return false;
};

$notice = ''; $error = '';
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$app = $id ? $model->getApplication($id, $scope) : false;
if ($id && !$app) { engage_error('Application not found.', 404); }

// ---------------------------------------------------------------------------
// Bulk action from the queue: one action applied to every ticked application.
// Each application is re-loaded through getApplication($id, $scope), so a
// coordinator can never touch a chapter outside their scope by editing the
// request, and anything no longer open is skipped rather than failing the
// batch. Every item is handled on its own: one failure never stops the rest,
// and an email failure never undoes a decision that is already saved.
// A struck-off member is refused by MemberModel::approve(), so a bulk approve
// reports them under "Skipped".
// ---------------------------------------------------------------------------
const BULK_MAX = 100;

if (!$id && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'bulk') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);

    $bulkAct = (string) ($_POST['bulk_action'] ?? '');
    $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])))));
    // One note field serves both: it is the rejection reason or the "what we
    // need from you" message, depending on the action chosen.
    $note = trim((string) ($_POST['note'] ?? ''));
    $reason = $note;
    $message = $note;

    if (!in_array($bulkAct, ['review', 'approve', 'info', 'reject'], true)) {
        $error = 'Choose an action to apply.';
    } elseif (!$ids) {
        $error = 'Tick at least one application first.';
    } elseif (count($ids) > BULK_MAX) {
        $error = 'Please act on at most ' . BULK_MAX . ' applications at a time.';
    } elseif ($bulkAct === 'reject' && $reason === '') {
        $error = 'Give a reason so the applicants know what to do next.';
    } elseif ($bulkAct === 'info' && $message === '') {
        $error = 'Say what you need from the applicants.';
    } else {
        @set_time_limit(300);   // each approve/reject sends an email
        $by = currentAdminIdentifier();
        $result = ['act' => $bulkAct, 'done' => 0, 'skipped' => [], 'links' => []];

        foreach ($ids as $appId) {
            $row = $model->getApplication($appId, $scope);
            if (!$row) {
                $result['skipped'][] = "#$appId: not found, or outside your chapters";
                continue;
            }
            $who = $row['applicant_name'] ?: $row['email'];

            if (!in_array($row['status'], MemberModel::OPEN, true)) {
                $result['skipped'][] = "$who: already " . ($row['status'] === 'Draft' ? 'awaiting the applicant' : strtolower($row['status']));
                continue;
            }
            if ($bulkAct === 'review' && $row['status'] === 'Under Review') {
                $result['skipped'][] = "$who: already under review";
                continue;
            }

            try {
                $mail = null;
                if ($bulkAct === 'approve') {
                    [$memberId, $exp, $shared] = $model->approve($row, $by);
                    $mail = ['approved', $memberId, $exp, $shared];
                } elseif ($bulkAct === 'reject') {
                    $model->reject($row, $reason, $by);
                    $mail = ['rejected', null, $reason];
                } elseif ($bulkAct === 'review') {
                    $model->markUnderReview($row, $by);
                } else {   // info
                    $token = $model->requestInfo($row, $message, $by);
                    $sent = false;
                    try {
                        $sent = (bool) MembershipMailer::sendInfoRequestFor($row, $message, $token);
                    } catch (Throwable $e) {
                        app_log("Info-request email failed for application #{$row['id']}: " . $e->getMessage());
                    }
                    if (!$sent) {   // never strand the link
                        $config = require __DIR__ . '/../../includes/config.php';
                        $result['links'][] = [
                            'who' => $who,
                            'url' => rtrim($config['app']['url'], '/') . '/resume/' . $token,
                        ];
                    }
                }

                AuditLog::record('membership.' . $bulkAct, Auth::id(), Auth::email(), 'Application #' . $row['id'], $row['tracking_id'] . ' (bulk)');
                $result['done']++;

                if ($mail) {
                    try {
                        // Also emails the new member a "set your password" link on approval.
                        MembershipMailer::sendDecisionFor($row, $mail[0], $mail[1], $mail[2], $mail[3] ?? false);
                    } catch (Throwable $e) {
                        app_log("Membership email failed for application #{$row['id']}: " . $e->getMessage());
                    }
                }
            } catch (Throwable $e) {
                $result['skipped'][] = "$who: " . $e->getMessage();
            }
        }

        $_SESSION['membership_bulk'] = $result;
        $keep = array_filter(['form' => $_GET['form'] ?? '', 'status' => $_GET['status'] ?? '', 'q' => $_GET['q'] ?? '', 'page' => $_GET['page'] ?? ''], 'strlen');
        header('Location: /admin/membership-review' . ($keep ? '?' . http_build_query($keep) : ''));
        exit;
    }
}

// ---------------------------------------------------------------------------
// Quick verify / un-verify from the Members tab. The Member ID is posted, so the
// chapter scope is checked here, not assumed from what the table showed.
// ---------------------------------------------------------------------------
if (!$id && $_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['profile_verify', 'profile_unverify'], true)) {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    $verify = ($_POST['action'] === 'profile_verify');
    try {
        $mid = trim((string) ($_POST['member_id'] ?? ''));
        if ($mid === '' || !$mayEditProfile($mid)) throw new Exception('You cannot change this member\'s profile.');
        $profiles->setVerified($mid, currentAdminIdentifier(), $verify);
        $_SESSION['membership_flash'] = ['ok', $verify ? 'Wikimedia username verified.' : 'Verification removed.'];
    } catch (Throwable $e) {
        $_SESSION['membership_flash'] = ['error', engage_user_message($e, 'Membership action')];
    }
    $keep = array_filter(['tab' => 'members', 'form' => $_GET['form'] ?? '', 'q' => $_GET['q'] ?? '', 'page' => $_GET['page'] ?? ''], 'strlen');
    header('Location: /admin/membership-review?' . http_build_query($keep));
    exit;
}

// ---------------------------------------------------------------------------
// Reinstate from the "Struck off" tab. Reviewers and owners only; the check is
// made here, not assumed from the tab being hidden for coordinators.
// ---------------------------------------------------------------------------
if (!$id && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'strike_lift') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    try {
        if (!$canStrike) throw new Exception('Only reviewers can reinstate members.');
        $strikes->reinstate((string) ($_POST['member_id'] ?? ''), (string) ($_POST['reason'] ?? ''), currentAdminIdentifier());
        $_SESSION['membership_flash'] = ['ok', 'Member reinstated. They get a new card on their next visit.'];
    } catch (Throwable $e) {
        $_SESSION['membership_flash'] = ['error', engage_user_message($e, 'Membership action')];
    }
    header('Location: /admin/membership-review?tab=struck');
    exit;
}

if ($app && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    $act = $_POST['action'] ?? '';
    $by = currentAdminIdentifier();
    try {
        if ($act === 'approve') {
            [$memberId, $exp, $shared] = $model->approve($app, $by);
            $mail = ['approved', $memberId, $exp, $shared];
        } elseif ($act === 'reject') {
            $reason = trim($_POST['reason'] ?? '');
            if ($reason === '') throw new Exception('Give a reason so the applicant knows what to do next.');
            $model->reject($app, $reason, $by);
            $mail = ['rejected', null, $reason];
        } elseif ($act === 'info' || $act === 'resend') {
            if ($act === 'info') {
                $msg = trim($_POST['message'] ?? '');
                if ($msg === '') throw new Exception('Say what you need from the applicant.');
                $token = $model->requestInfo($app, $msg, $by);
            } else {
                $token = $model->resendLink($app);
                $msg = (string) $model->lastInfoMessage((int) $app['id']);
            }
            $sent = false;   // Mailer returns false when it only logged (dev mode) or failed
            try {
                $sent = (bool) MembershipMailer::sendInfoRequestFor($app, $msg, $token);
            } catch (Throwable $e) { app_log("Info-request email failed for application #{$app['id']}: " . $e->getMessage()); }
            if (!$sent) {   // same idea as the invite flow: never strand the link
                $config = require __DIR__ . '/../../includes/config.php';
                $_SESSION['membership_link'] = rtrim($config['app']['url'], '/') . '/resume/' . $token;
            }
            $mail = null;
        } elseif ($act === 'review') {
            $model->markUnderReview($app, $by);
            $mail = null;
        } elseif ($act === 'fix_username') {
            // Correct a Wikimedia username answer (capitalisation, underscores, a typo). Allowed for
            // every role on this page; $app is already scope-checked. Only username fields can be
            // edited here, and only while the application is open. No email is sent.
            $schemaFields = (json_decode($app['schema_json'], true) ?: [])['fields'] ?? [];
            $fieldName = (string) ($_POST['field'] ?? '');
            $match = null;
            foreach ($schemaFields as $f) {
                if (($f['name'] ?? '') === $fieldName && WikiUsername::isField($f)) { $match = $f; break; }
            }
            if (!$match) throw new Exception('That field cannot be edited here.');
            $new = WikiUsername::normalize((string) ($_POST['value'] ?? ''));
            if ($new === '') throw new Exception('The username cannot be empty.');
            $model->setAnswer($app, $fieldName, $new, $by);
            $mail = null;
        } elseif (in_array($act, ['profile_save', 'profile_save_verify', 'profile_verify', 'profile_unverify'], true)) {
            // The person's profile (Wikimedia username). The Member ID comes from the application's
            // email on the server, never from the request, and the chapter scope is checked.
            $held = $model->membershipsForEmail((string) $app['email']);
            $profileMemberId = $held ? (string) $held[0]['member_id'] : '';
            if ($profileMemberId === '') throw new Exception('This person has no Member ID yet. The username is saved to their profile once they are approved.');
            if (!$mayEditProfile($profileMemberId)) throw new Exception('You cannot change this member\'s profile.');
            if ($act === 'profile_save' || $act === 'profile_save_verify') {
                $profiles->saveByStaff($profileMemberId, (string) ($_POST['username'] ?? ''), $by, $act === 'profile_save_verify');
            } else {
                $profiles->setVerified($profileMemberId, $by, $act === 'profile_verify');
            }
            $mail = null;
        } elseif ($act === 'profile_title') {
            // The title printed on the card instead of the Member ID (for example a founder or chair).
            // Reviewers and owners only. The Member ID comes from the application's email, never from the request.
            if (!$canLinkIds) throw new Exception('Only reviewers can set a card title.');
            $titleHeld = $model->membershipsForEmail((string) $app['email']);
            $titleMid = $titleHeld ? (string) $titleHeld[0]['member_id'] : '';
            if ($titleMid === '') throw new Exception('This person has no Member ID yet.');
            $profiles->setCardTitle($titleMid, (string) ($_POST['card_title'] ?? ''), $by);
            $mail = null;
        } elseif (in_array($act, ['strike', 'strike_reinstate'], true)) {
            // Strike a person off, or lift it. Reviewers and owners only. The Member ID comes from
            // the application's email on the server, never from the request. No email is sent.
            if (!$canStrike) throw new Exception('Only reviewers can strike members off or reinstate them.');
            $strikeHeld = $model->membershipsForEmail((string) $app['email']);
            $strikeMid = $strikeHeld ? (string) $strikeHeld[0]['member_id'] : '';
            if ($strikeMid === '') throw new Exception('This person has no Member ID yet, so there is nothing to strike.');
            $why = (string) ($_POST['reason'] ?? '');
            if ($act === 'strike') {
                $strikes->strike($strikeMid, $why, $by);
            } else {
                $strikes->reinstate($strikeMid, $why, $by);
            }
            $mail = null;
        } elseif (in_array($act, ['link_id', 'unlink_id', 'relink_id'], true)) {
            // Share one Member ID between the Generic Community and a club. No email is sent.
            if (!$canLinkIds) throw new Exception('Only reviewers can change Member IDs.');
            $given = (string) ($_POST['link_member_id'] ?? '');
            $confirm = !empty($_POST['link_confirm']);
            if ($act === 'link_id') {
                $model->linkMemberId($app, $given, $by, $confirm);
            } elseif ($act === 'unlink_id') {
                $model->unlinkMemberId((int) $app['id']);
            } else {
                $old = $model->relinkApproved($app, $given, $by, $confirm);
                AuditLog::record('membership.id_changed', Auth::id(), Auth::email(), 'Application #' . $app['id'],
                    "$old -> " . strtoupper(trim($given)));
            }
            $mail = null;
        } else { throw new Exception('Unknown action.'); }

        AuditLog::record('membership.' . $act, Auth::id(), Auth::email(), 'Application #' . $app['id'], (string) $app['tracking_id']);
        // Email failure must never undo a decision that is already saved.
        if (!empty($mail)) {
            try {
                // Also emails the new member a "set your password" link on approval.
                MembershipMailer::sendDecisionFor($app, $mail[0], $mail[1], $mail[2], $mail[3] ?? false);
            } catch (Throwable $e) { app_log("Membership email failed for application #{$app['id']}: " . $e->getMessage()); }
        }
        $anchor = strpos($act, 'profile_') === 0 ? '#member'
            : (preg_match('/^(strike|link_id|unlink_id|relink_id)/', $act) ? '#advanced' : '');
        header('Location: /admin/membership-review?id=' . $app['id'] . '&done=' . urlencode($act) . $anchor);
        exit;
    } catch (Throwable $e) { $error = engage_user_message($e, 'Membership decision'); }
    $app = $model->getApplication($id, $scope);   // show fresh state after an error
}
$doneText = ['approve' => 'Approved.', 'reject' => 'Rejected.', 'review' => 'Marked under review.',
             'info' => 'Sent back to the applicant.', 'resend' => 'Link sent again.',
             'fix_username' => 'Wikimedia username corrected.',
             'profile_save' => 'Profile saved.',
             'profile_save_verify' => 'Username saved and verified.',
             'profile_verify' => 'Username verified.',
             'profile_unverify' => 'Verification removed.',
             'profile_title' => 'Card title saved.',
             'strike' => 'Member struck off. Their sessions, card and reset links no longer work.',
             'strike_reinstate' => 'Member reinstated. They get a new card on their next visit.',
             'link_id' => 'Linked. On approval this member keeps that ID and no new one is made.',
             'unlink_id' => 'Link removed.',
             'relink_id' => 'Member ID changed. The confirmation email they received shows the old ID, so let them know.'];
if (!empty($_GET['done'])) $notice = $doneText[$_GET['done']] ?? 'Saved.';
$manualLink = $_SESSION['membership_link'] ?? '';
unset($_SESSION['membership_link']);

// Result of the last bulk action, shown once on the queue.
$bulk = $_SESSION['membership_bulk'] ?? null;
unset($_SESSION['membership_bulk']);
$bulkVerb = ['approve' => 'approved', 'reject' => 'rejected', 'review' => 'marked under review', 'info' => 'sent back for more information'];

// One-line result of a quick verify / reinstate from the lists.
$flash = $_SESSION['membership_flash'] ?? null;
unset($_SESSION['membership_flash']);

// ---- Filters and tabs -------------------------------------------------------------------
$fSlug = (string) ($_GET['form'] ?? '');
$fStatus = (string) ($_GET['status'] ?? '');
$search = trim((string) ($_GET['q'] ?? ''));
if (mb_strlen($search) > 100) $search = mb_substr($search, 0, 100);
if (!in_array($fStatus, ['todo', 'Under Review', 'Draft', 'Rejected'], true)) $fStatus = '';
$tab = (string) ($_GET['tab'] ?? 'apps');
if ($tab === 'struck' && !$canStrike) $tab = 'apps';        // coordinators never see this tab
if (!in_array($tab, ['apps', 'members', 'struck'], true)) $tab = 'apps';
$page = max(1, (int) ($_GET['page'] ?? 1));

$h = fn($v) => htmlspecialchars((string) $v);
$label = fn($s) => $s === 'Draft' ? 'Awaiting applicant' : $s;
// Colour class for a status pill.
$tone = fn($s) => ['New' => 'st-new', 'Submitted' => 'st-new', 'Under Review' => 'st-review',
                   'Draft' => 'st-wait', 'Accepted' => 'st-ok', 'Rejected' => 'st-bad'][$s] ?? 'st-new';

// Chapter colours: the main colour of each chapter's membership card (includes/member_card.php).
$chapColor = ['generic' => '#2d6499', 'amu' => '#2c3e7e', 'jamia' => '#1f7a5a', 'photographers' => '#b45309'];
$chapChip = function (?string $key, string $text) use ($h, $chapColor): string {
    return '<span class="chap" style="--c:' . $h($chapColor[$key ?? ''] ?? '#5B6B7C') . '">' . $h($text) . '</span>';
};

// Whole days since a timestamp.
$daysSince = fn($ts) => max(0, (int) floor((time() - (int) strtotime((string) $ts)) / 86400));

// Queue URL that keeps the active filters, with some of them overridden. Paging is NOT kept unless passed
// ('page' => '3'), so changing a filter always goes back to page 1.
$qUrl = function (array $over) use ($fSlug, $fStatus, $tab, $search): string {
    $q = array_filter(array_merge(
        ['form' => $fSlug, 'status' => $fStatus, 'tab' => $tab === 'apps' ? '' : $tab, 'q' => $search], $over), 'strlen');
    return '/admin/membership-review' . ($q ? '?' . http_build_query($q) : '');
};

// Previous / next links for a paged list ($res has 'page', 'pages', 'total').
$pager = function (array $res) use ($qUrl, $h): string {
    if ($res['pages'] <= 1) return '';
    $p = $res['page'];
    $prev = $p > 1 ? '<a class="btn-ghost sm" style="text-decoration:none" href="' . $h($qUrl(['page' => $p - 1 > 1 ? (string) ($p - 1) : ''])) . '">Previous</a>'
                   : '<a class="btn-ghost sm off" aria-disabled="true" tabindex="-1">Previous</a>';
    $next = $p < $res['pages'] ? '<a class="btn-ghost sm" style="text-decoration:none" href="' . $h($qUrl(['page' => (string) ($p + 1)])) . '">Next</a>'
                               : '<a class="btn-ghost sm off" aria-disabled="true" tabindex="-1">Next</a>';
    return '<nav class="rv-pager" aria-label="Pages">' . $prev . '<span>Page ' . (int) $p . ' of ' . (int) $res['pages'] . ' &middot; ' . (int) $res['total'] . ' in total</span>' . $next . '</nav>';
};

// Wikimedia links for a username: global account page and contributions.
$wmLinks = fn(string $u) => '<a class="dl" href="' . $h(MemberProfileModel::globalUrl($u)) . '" target="_blank" rel="noopener">Global account</a>'
    . ' &middot; <a class="dl" href="' . $h(MemberProfileModel::contribsUrl($u)) . '" target="_blank" rel="noopener">Contributions</a>';

// Chapter name for a queue row: from the slug, or from the answer on renewals
// (MemberModel::chapterOf handles both). Falls back to the raw slug if unknown.
$chapterLabel = function (array $r): string {
    $key = MemberModel::chapterOf($r);
    return ($key !== null ? (MemberModel::CHAPTER_NAMES[$key] ?? null) : null) ?? (string) $r['form_type'];
};
// Display name for a form slug in the filter dropdown. The submitted value stays the slug.
$slugLabel = function (string $slug): string {
    if (str_starts_with($slug, 'membership-renewal')) return 'Renewals';
    $key = substr($slug, strlen('membership-'));
    return MemberModel::CHAPTER_NAMES[$key] ?? $slug;
};

// Member IDs a person already holds: member rows grouped by ID, e.g. ['D48213977' => ['DCW Generic Community', 'Wiki Club AMU']].
$idGroups = function (array $mems): array {
    $g = [];
    foreach ($mems as $m) $g[$m['member_id']][] = MemberModel::CHAPTER_NAMES[$m['chapter']] ?? $m['chapter'];
    return $g;
};

$scopeLine = $scope !== null
    ? ($scope ? 'Your chapters: ' . implode(', ', array_map(fn($c) => MemberModel::CHAPTER_NAMES[$c] ?? $c, $scope)) : 'No chapters are assigned to you yet. Ask an owner.')
    : '';

engage_header([
    'page'    => 'membership-review',
    'title'   => 'Membership review',
    'heading' => 'Membership review',
    'lead'    => $scopeLine,
    'tools'   => '',
    'wide'    => true,
    'slim'    => true,
    'crumbs'  => [],
    'back'    => $app ? null : ['Workspace', '/admin/dashboard'],
]);
?>

<?php if ($notice): ?><div class="alert ok"><?= $h($notice) ?></div><?php endif; ?>
<?php if ($flash): ?><div class="alert <?= $flash[0] === 'ok' ? 'ok' : 'error' ?>"><?= $h($flash[1]) ?></div><?php endif; ?>
<?php if ($manualLink): ?>
    <div class="action-banner">
        <span>The email was not sent automatically. Give the applicant this one-time link:</span>
        <code class="flash-link"><?= $h($manualLink) ?></code>
    </div>
<?php endif; ?>
<?php if ($bulk): ?>
    <div class="alert <?= $bulk['done'] ? 'ok' : 'error' ?>">
        <?= (int) $bulk['done'] ?> application<?= $bulk['done'] === 1 ? '' : 's' ?> <?= $h($bulkVerb[$bulk['act']] ?? 'updated') ?>.
        <?= $bulk['skipped'] ? count($bulk['skipped']) . ' skipped.' : '' ?>
    </div>
    <?php if ($bulk['skipped']): ?>
        <div class="action-banner"><strong>Skipped</strong><ul><?php foreach ($bulk['skipped'] as $s): ?><li><?= $h($s) ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>
    <?php if ($bulk['links']): ?>
        <div class="action-banner"><strong>These emails were not sent automatically.</strong> Give each applicant their one-time link:
            <ul><?php foreach ($bulk['links'] as $l): ?><li><?= $h($l['who']) ?>: <code><?= $h($l['url']) ?></code></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>
<?php endif; ?>
<?php if ($error): ?><div class="alert error"><?= $h($error) ?></div><?php endif; ?>

<?php if ($app):
    $schema = json_decode($app['schema_json'], true) ?: [];
    $data = json_decode($app['form_data'] ?? '', true) ?: [];
    $open = in_array($app['status'], MemberModel::OPEN, true);
    $chapterKey = MemberModel::chapterOf($app);

    // Existing memberships of this one email, so "joining another chapter" can be told apart from "renewal" and "new".
    $held = $model->heldPairsFor([(string) $app['email']]);

    // Member IDs this person already has, for every reviewer and coordinator (not only those who can change IDs).
    $mine = $model->membershipsForEmail((string) $app['email']);
    $mineIds = $idGroups($mine);
    $statedId = MemberModel::statedMemberId($app);
    $outcome = $open ? $model->idOutcome($app) : null;

    // Wikimedia profile of this person (by Member ID) and the username they gave on the application.
    $pMid = $mine ? (string) $mine[0]['member_id'] : '';
    $prof = $pMid !== '' ? $profiles->get($pMid) : null;
    $profName = (string) ($prof['wikimedia_username'] ?? '');
    $profVerified = $profName !== '' && !empty($prof['username_verified_at']);
    $canProfile = $pMid !== '' && $mayEditProfile($pMid);

    // Strike in force for this person (covers every chapter they hold), or null.
    $struck = ($pMid !== '') ? $strikes->activeFor($pMid) : null;

    $appUser = '';
    foreach ($schema['fields'] ?? [] as $f) {
        if (!WikiUsername::isField($f)) continue;
        $val = $data[$f['name']] ?? '';
        if (is_string($val) && trim($val) !== '') { $appUser = WikiUsername::normalize($val); break; }
    }

    // Advanced controls (Change Member ID, Strike off): reviewers and owners only.
    $linkRow = null; $memberRow = null; $showLink = false;
    if ($canLinkIds && $chapterKey !== null && $chapterKey !== 'generic') {
        $linkRow = $model->linkFor((int) $app['id']);
        $memberRow = $app['status'] === 'Accepted' ? $model->memberRowFor($app) : null;
        $showLink = $open || $memberRow;
    }
    $showStrike = $canStrike && $pMid !== '';
    $showAdvanced = $showLink || $showStrike;
    $advOpen = !empty($_GET['done']) && preg_match('/^(strike|link_id|unlink_id|relink_id)/', (string) $_GET['done']);
    $hist = $model->history((int) $app['id']);
    $histTone = ['approved' => '#357A4C', 'rejected' => '#D4452B', 'info_requested' => '#b45309', 'under_review' => '#6d28d9'];
    $histName = ['approved' => 'Approved', 'rejected' => 'Rejected', 'info_requested' => 'Asked for more information', 'under_review' => 'Marked under review'];
    ?>
    <a class="rv-back" href="<?= $h($qUrl([])) ?>">&larr; Back to the queue</a>
    <div class="rv-head">
        <h2><?= $h($app['applicant_name'] ?: $app['email']) ?></h2>
        <span class="pill <?= $tone($app['status']) ?>"><?= $h($label($app['status'])) ?></span>
        <?php if ($struck): ?><span class="pill st-bad">Struck off</span><?php endif; ?>
    </div>
    <p class="rv-meta">
        <?= $h($app['email']) ?> &middot;
        <?= $h(MemberModel::kindLabel($app, $held)) ?> &middot;
        <?= $h($chapterLabel($app)) ?> &middot;
        <?= $h($app['tracking_id']) ?>
    </p>
    <?php if ($struck): ?>
        <div class="idbad"><strong>Struck off</strong> by <?= $h($struck['struck_by']) ?> on
            <?= $h(MemberAuthModel::formatIst((string) $struck['struck_at'], 'j M Y')) ?>. This applies to every chapter they hold.
            <br><em><?= nl2br($h($struck['reason'])) ?></em></div>
    <?php endif; ?>

    <div class="rv-grid">
    <div class="rv-main">
        <section class="sect">
            <h3>Application</h3>
            <dl class="answers">
            <?php foreach ($schema['fields'] ?? [] as $f): $v = $data[$f['name']] ?? ''; if (is_array($v)) $v = implode(', ', $v); ?>
                <dt><?= MiniWikiText::inline($h($f['label'] ?? $f['name'])) ?></dt>
                <?php if ($v !== '' && WikiUsername::isField($f)):
                    $fixed = WikiUsername::normalize((string) $v); ?>
                <dd class="u"><?= $h($v) ?><br><?= $wmLinks((string) $fixed) ?>
                <?php if ($open): ?>
                    <form method="POST" class="idform userfix"><?= CSRF::getInputField() ?>
                        <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                        <input type="hidden" name="field" value="<?= $h($f['name']) ?>">
                        <input type="text" name="value" value="<?= $h($fixed) ?>" maxlength="255" autocomplete="off" required
                               aria-label="Corrected Wikimedia username">
                        <button name="action" value="fix_username" class="btn-ghost sm"><?= $fixed !== (string) $v ? 'Fix capitalisation' : 'Save' ?></button>
                    </form>
                <?php endif; ?></dd>
                <?php else: ?>
                <dd><?= $v === '' ? '&mdash;' : (($f['type'] ?? '') === 'file' ? 'File uploaded: ' . $h($v) : $h($v)) ?></dd>
                <?php endif; ?>
            <?php endforeach; ?>
            </dl>
        </section>
    </div>

    <aside class="rv-side">
        <?php /* ---- 1. Decision ---- */ ?>
        <?php if ($open): ?>
        <section class="sect rv-decision" id="decision">
            <h3>Decision</h3>
            <form method="POST" class="actrow"><?= CSRF::getInputField() ?>
                <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                <?php if (!$struck): ?><button name="action" value="approve" class="btn-ok">Approve</button><?php endif; ?>
                <button name="action" value="review" class="btn-ghost">Mark under review</button>
            </form>
            <?php if ($struck): ?>
                <p class="wm-sub" style="margin-top:10px;">Approval is blocked while this person is struck off. Reinstate them first.</p>
            <?php endif; ?>
            <details class="rv-fold">
                <summary>Ask for more information</summary>
                <form method="POST"><?= CSRF::getInputField() ?>
                    <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                    <div class="field">
                        <label for="membersh-message">Sent to the applicant with a link to edit and resubmit</label>
                        <textarea id="membersh-message" name="message" rows="3" placeholder="e.g. Please upload a clearer photo of your student ID."></textarea>
                    </div>
                    <button name="action" value="info" class="btn-ghost">Send back</button>
                </form>
            </details>
            <details class="rv-fold" id="rejectFold">
                <summary>Reject</summary>
                <form method="POST"><?= CSRF::getInputField() ?>
                    <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                    <div class="field">
                        <label for="membersh-reason">Reason (sent to the applicant)</label>
                        <textarea id="membersh-reason" name="reason" rows="3"></textarea>
                    </div>
                    <button name="action" value="reject" class="btn-bad">Reject</button>
                </form>
            </details>
        </section>
        <?php elseif ($model->awaitingApplicant($app)): ?>
        <section class="sect rv-decision">
            <h3>Waiting for the applicant</h3>
            <p style="margin:0 0 12px;">They need to update and resubmit. It returns to the queue when they do.</p>
            <form method="POST"><?= CSRF::getInputField() ?>
                <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                <button name="action" value="resend" class="btn-ghost">Send the link again</button>
            </form>
        </section>
        <?php else: ?>
            <div class="empty-note" style="margin-bottom:18px;">This application has been decided and is locked.</div>
        <?php endif; ?>

        <?php /* ---- 2. Member: username, Member ID, card title, card download ---- */ ?>
        <section class="sect" id="member">
            <h3>Member</h3>

            <div class="mem-sec">
                <h4>Wikimedia username</h4>
                <?php if ($pMid === ''): ?>
                    <p class="idline" style="margin-top:0;">No Member ID yet. Once approved, this person gets a profile and the username can be verified here.</p>
                    <?php if ($appUser !== ''): ?>
                        <p class="idline">Given on the application: <strong><?= $h($appUser) ?></strong></p>
                        <p class="wm-links"><?= $wmLinks($appUser) ?></p>
                    <?php endif; ?>
                <?php else: ?>
                    <?php if ($profName !== ''): ?>
                        <p class="wm-name"><?= $h($profName) ?>
                            <?php if ($profVerified): ?><span class="pill" style="--tone:#357A4C;">Verified</span>
                            <?php else: ?><span class="pill" style="--tone:#b45309;">Not verified</span><?php endif; ?></p>
                        <?php if ($profVerified): ?>
                            <p class="wm-sub">By <?= $h($prof['username_verified_by']) ?> on <?= $h(MemberAuthModel::formatIst((string) $prof['username_verified_at'], 'j M Y')) ?></p>
                        <?php endif; ?>
                        <p class="wm-links"><?= $wmLinks($profName) ?></p>
                    <?php else: ?>
                        <p class="idline" style="margin-top:0;">No username on the profile yet.<?= $appUser !== '' ? ' The one from the application is filled in below.' : '' ?></p>
                        <?php if ($appUser !== ''): ?><p class="wm-links"><?= $wmLinks($appUser) ?></p><?php endif; ?>
                    <?php endif; ?>

                    <?php if ($canProfile): ?>
                    <form method="POST" class="idform"><?= CSRF::getInputField() ?>
                        <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                        <input type="text" name="username" maxlength="255" autocomplete="off" required
                               value="<?= $h($profName !== '' ? $profName : $appUser) ?>" aria-label="Wikimedia username">
                        <button name="action" value="profile_save" class="btn-ghost">Save</button>
                        <button name="action" value="profile_save_verify" class="btn-ok"><?= $profVerified ? 'Save &amp; re-verify' : 'Save &amp; verify' ?></button>
                        <?php if ($profVerified): ?>
                            <button name="action" value="profile_unverify" class="btn-ghost" formnovalidate>Remove verification</button>
                        <?php endif; ?>
                    </form>
                    <p class="wm-sub" style="margin-top:10px;">Check the account on the links above before verifying. Changing to a different account clears verification.
                        This profile is shared across all of this person's memberships.</p>
                    <?php else: ?>
                        <p class="wm-sub" style="margin-top:10px;">You can view this profile, but only a reviewer or a coordinator of one of this person's chapters can change it.</p>
                    <?php endif; ?>
                <?php endif; ?>
            </div>

            <div class="mem-sec">
                <h4>Member ID</h4>
                <?php if ($mineIds): ?>
                    <p class="idline" style="margin-top:0;">Already holds, under <?= $h($app['email']) ?>:</p>
                    <ul class="idlist">
                    <?php foreach ($mine as $m): ?>
                        <li><code><?= $h($m['member_id']) ?></code> &middot; <?= $chapChip($m['chapter'], MemberModel::CHAPTER_NAMES[$m['chapter']] ?? $m['chapter']) ?>
                            <?= $h($m['status']) ?>, valid until <?= $h(MemberAuthModel::formatIst($m['expires_at'], 'j M Y')) ?></li>
                    <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="idline" style="margin-top:0;">No membership is held under this email yet.</p>
                <?php endif; ?>

                <?php if ($statedId !== null): ?>
                    <p class="idline">Member ID given on this application: <code><?= $h($statedId) ?></code>
                        <?= isset($mineIds[$statedId]) ? '(matches their email)' : '(does not match any membership under this email)' ?></p>
                <?php endif; ?>

                <?php if (count($mineIds) > 1): ?>
                    <div class="idwarn"><strong>More than one Member ID.</strong> This person holds <?= count($mineIds) ?> different IDs
                        (<?= $h(implode(', ', array_keys($mineIds))) ?>). They are meant to have just one.</div>
                <?php endif; ?>

                <?php if ($outcome !== null): ?>
                    <?php if ($outcome['error']): ?>
                        <div class="idbad"><strong>Approval would fail:</strong> <?= $h($outcome['error']) ?></div>
                    <?php elseif ($outcome['id'] !== null): ?>
                        <p class="idline"><strong>On approval:</strong> keeps <code><?= $h($outcome['id']) ?></code>. No new ID is made.</p>
                    <?php else: ?>
                        <p class="idline"><strong>On approval:</strong> a new Member ID is generated.</p>
                    <?php endif; ?>
                    <?php
                    // A pure renewal (already holds this chapter) gets no invite; everyone else does.
                    $pureRenewal = MemberModel::isRenewal($app) && $chapterKey !== null && isset($held[strtolower((string) $app['email']) . '|' . $chapterKey]);
                    if (!$pureRenewal && !$outcome['error']): ?>
                        <p class="idline"><strong>WhatsApp:</strong> <?= MemberModel::whatsappLinkFor($chapterKey) !== null
                            ? 'the group invite for ' . $h($chapterLabel($app)) . ' will be included in the email.'
                            : 'no valid invite link is set for ' . $h($chapterLabel($app)) . ', so none will be sent.' ?></p>
                    <?php endif; ?>
                <?php endif; ?>
            </div>

            <?php if ($canLinkIds && $pMid !== ''): ?>
            <div class="mem-sec">
                <h4>Card</h4>
                <form method="POST" class="idform" style="margin-top:0;"><?= CSRF::getInputField() ?>
                    <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                    <input type="text" name="card_title" maxlength="120" autocomplete="off"
                           value="<?= $h($prof['card_title'] ?? '') ?>"
                           placeholder="Card title, e.g. Founder and Chair" aria-label="Card title">
                    <button name="action" value="profile_title" class="btn-ghost">Save title</button>
                </form>
                <p class="wm-sub">When set, the card shows this instead of the Member ID. Leave it empty to show the ID.</p>
                <?php if (!$struck): ?>
                    <p class="idline"><a class="btn-ok" style="padding:8px 18px;font-size:13.5px;" href="/admin/membership-card?id=<?= (int) $app['id'] ?>">Download card (PDF)</a></p>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </section>

        <?php /* ---- Advanced: reviewers and owners only ---- */ ?>
        <?php if ($showAdvanced): ?>
        <details class="sect rv-adv" id="advanced"<?= $advOpen ? ' open' : '' ?>>
            <summary>Advanced</summary>

            <?php if ($showLink): ?>
            <div class="adv-block">
                <h4>Change Member ID</h4>
                <?php if ($memberRow): ?>
                    <p class="idline" style="margin-top:0;">Current Member ID for this club: <code><?= $h($memberRow['member_id']) ?></code>.
                        To put this member on their DCW Generic Community ID instead, enter it below.</p>
                <?php elseif ($linkRow): ?>
                    <p class="idline" style="margin-top:0;">Linked to <code><?= $h($linkRow['member_id']) ?></code> by <?= $h($linkRow['linked_by']) ?>.
                        On approval this member keeps that ID and no new one is made.</p>
                <?php else: ?>
                    <p class="idline" style="margin-top:0;">If this person already holds a membership under this email, that ID is reused automatically.
                        If they used a different email, enter their DCW Generic Community Member ID here.</p>
                <?php endif; ?>

                <form method="POST" class="idform"><?= CSRF::getInputField() ?>
                    <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                    <input type="text" name="link_member_id" maxlength="<?= MemberModel::MEMBER_ID_DIGITS + 1 ?>" autocomplete="off"
                           placeholder="e.g. D48213977" value="<?= $h($linkRow['member_id'] ?? '') ?>" required>
                    <label class="chk"><input type="checkbox" name="link_confirm" value="1"> Link even if the email differs</label>
                    <?php if ($memberRow): ?>
                        <button name="action" value="relink_id" class="btn-ghost"
                                data-confirm="Change this member's ID? The email they already received shows the old one.">Change Member ID</button>
                    <?php else: ?>
                        <button name="action" value="link_id" class="btn-ghost"><?= $linkRow ? 'Update link' : 'Link Member ID' ?></button>
                        <?php if ($linkRow): ?><button name="action" value="unlink_id" class="btn-ghost" formnovalidate>Remove link</button><?php endif; ?>
                    <?php endif; ?>
                </form>
            </div>
            <?php endif; ?>

            <?php if ($showStrike): ?>
            <div class="adv-block" id="strike">
                <h4 class="danger">Strike off</h4>
                <?php if ($struck): ?>
                    <p class="idline" style="margin-top:0;">Currently struck off. Reinstating lifts it for all chapters; the old card stays dead.</p>
                    <form method="POST"><?= CSRF::getInputField() ?>
                        <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                        <div class="field" style="margin-top:12px;">
                            <label for="membersh-reason-2">Reason for reinstating (kept in the record)</label>
                            <textarea id="membersh-reason-2" name="reason" rows="3" required maxlength="2000"></textarea>
                        </div>
                        <button name="action" value="strike_reinstate" class="btn-ok"
                                data-confirm="Reinstate this member?">Reinstate</button>
                    </form>
                <?php else: ?>
                    <p class="idline" style="margin-top:0;">Covers every chapter under <code><?= $h($pMid) ?></code>. Ends their session,
                        retires their card, cancels reset links and blocks new approvals.</p>
                    <form method="POST"><?= CSRF::getInputField() ?>
                        <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                        <div class="field" style="margin-top:12px;">
                            <label for="membersh-reason-3">Reason (kept in the record, not emailed)</label>
                            <textarea id="membersh-reason-3" name="reason" rows="3" required maxlength="2000"></textarea>
                        </div>
                        <button name="action" value="strike" class="btn-bad"
                                data-confirm="Strike this member off? It applies to all their chapters and takes effect immediately.">Strike off</button>
                    </form>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </details>
        <?php endif; ?>

        <?php /* ---- History timeline ---- */ ?>
        <?php if ($hist): ?>
        <section class="sect">
            <h3>History</h3>
            <ol class="tl">
            <?php foreach ($hist as $e): ?>
                <li style="--c: <?= $h($histTone[$e['decision']] ?? '#1F7A74') ?>">
                    <b><?= $h($histName[$e['decision']] ?? ucfirst(str_replace('_', ' ', $e['decision']))) ?></b>
                    <span class="who"><?= $h($e['decided_by']) ?> &middot; <?= $h(MemberAuthModel::formatIst((string) $e['decided_at'], 'j M Y, g:i a')) ?></span>
                    <?php if ($e['reason']): ?><div class="why"><?= nl2br($h($e['reason'])) ?></div><?php endif; ?>
                </li>
            <?php endforeach; ?>
            </ol>
        </section>
        <?php endif; ?>
    </aside>
    </div>

    <?php if ($open): ?>
    <?php /* Phones: Approve and Reject stay in reach at the bottom of the screen. */ ?>
    <div class="mbar" role="group" aria-label="Decision">
        <?php if (!$struck): ?>
        <form method="POST"><?= CSRF::getInputField() ?>
            <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
            <button name="action" value="approve" class="btn-ok">Approve</button>
        </form>
        <?php endif; ?>
        <button type="button" class="btn-bad" id="mbarReject">Reject</button>
    </div>
    <script nonce="<?= Csp::nonce() ?>">
    (function () {
        document.body.classList.add('has-mbar');
        var b = document.getElementById('mbarReject'), f = document.getElementById('rejectFold');
        if (!b || !f) return;
        b.addEventListener('click', function () {
            f.open = true;
            f.scrollIntoView({ behavior: 'smooth', block: 'center' });
            var t = f.querySelector('textarea'); if (t) t.focus({ preventScroll: true });
        });
    })();
    </script>
    <?php endif; ?>

<?php else:
    // Sidebar numbers come from SQL (grouped counts), never from loading the queue.
    $cnt = $model->statusCounts($fSlug, $scope);
    $peopleCount = $model->peopleCount($fSlug, $scope);

    // Strikes in force: [member_id => row] for the "Struck off" pills, and the full list for reviewers.
    $strikeMap = $strikes->activeMap();
    $struckList = $canStrike ? $strikes->activeList() : [];

    $openCount = $cnt['New'] + $cnt['Submitted'] + $cnt['Under Review'] + $cnt['Draft'];

    // Sidebar filters under Applications. Clicking the active one clears it.
    $subs = [
        ['todo',         'To review',          $cnt['New'] + $cnt['Submitted']],
        ['Under Review', 'Under review',       $cnt['Under Review']],
        ['Draft',        'Awaiting applicant', $cnt['Draft']],
        ['Rejected',     'Rejected',           $cnt['Rejected']],
    ];
    $svg = [
        'inbox'  => '<polyline points="22 12 16 12 14 15 10 15 8 12 2 12"/><path d="M5.45 5.11L2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/>',
        'people' => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'alert'  => '<circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>',
    ];
    ?>
    <div class="adm-shell">

    <nav class="vtabs" aria-label="Membership review sections">
        <a class="vtab<?= $tab === 'apps' ? ' on' : '' ?>" href="<?= $h($qUrl(['tab' => '', 'status' => ''])) ?>"<?= $tab === 'apps' ? ' aria-current="page"' : '' ?>>
            <svg viewBox="0 0 24 24" aria-hidden="true"><?= $svg['inbox'] ?></svg><span>Applications</span>
            <span class="vcount<?= $openCount === 0 ? ' zero' : '' ?>"><?= $openCount ?></span>
        </a>
        <?php if ($tab === 'apps'): foreach ($subs as [$val, $text, $n]): $on = $fStatus === $val; ?>
            <a class="vsub<?= $on ? ' on' : '' ?>" href="<?= $h($qUrl(['status' => $on ? '' : $val])) ?>"<?= $on ? ' aria-current="true" title="Click to clear this filter"' : '' ?>>
                <span><?= $h($text) ?></span><span><?= (int) $n ?></span></a>
        <?php endforeach; endif; ?>
        <a class="vtab<?= $tab === 'members' ? ' on' : '' ?>" href="<?= $h($qUrl(['tab' => 'members', 'status' => ''])) ?>"<?= $tab === 'members' ? ' aria-current="page"' : '' ?>>
            <svg viewBox="0 0 24 24" aria-hidden="true"><?= $svg['people'] ?></svg><span>Members</span>
            <span class="vcount zero"><?= $peopleCount ?></span>
        </a>
        <?php if ($canStrike): ?>
        <a class="vtab<?= $tab === 'struck' ? ' on' : '' ?>" href="<?= $h($qUrl(['tab' => 'struck', 'status' => '', 'q' => ''])) ?>"<?= $tab === 'struck' ? ' aria-current="page"' : '' ?>>
            <svg viewBox="0 0 24 24" aria-hidden="true"><?= $svg['alert'] ?></svg><span>Struck off</span>
            <span class="vcount<?= count($struckList) === 0 ? ' zero' : '' ?>"><?= count($struckList) ?></span>
        </a>
        <?php endif; ?>
    </nav>

    <div class="adm-main">

    <?php if ($tab !== 'struck'): ?>
    <form method="GET" class="rv-search" role="search">
        <?php if ($tab !== 'apps'): ?><input type="hidden" name="tab" value="<?= $h($tab) ?>"><?php endif; ?>
        <?php if ($fStatus !== ''): ?><input type="hidden" name="status" value="<?= $h($fStatus) ?>"><?php endif; ?>
        <input type="search" name="q" value="<?= $h($search) ?>" maxlength="100" autocomplete="off"
               placeholder="Search name, email, Wikimedia username or Member ID" aria-label="Search">
        <select name="form" aria-label="Membership" data-autosubmit><option value="">All memberships</option>
            <?php foreach ($model->formSlugs() as $s): ?>
                <option value="<?= $h($s) ?>" <?= $s === $fSlug ? 'selected' : '' ?>><?= $h($slugLabel($s)) ?></option>
            <?php endforeach; ?></select>
        <button class="btn-solid sm">Search</button>
        <?php if ($search !== '' || $fSlug !== '' || $fStatus !== ''): ?>
            <a class="clear" href="<?= $h($qUrl(['q' => '', 'form' => '', 'status' => ''])) ?>">Clear all</a>
        <?php endif; ?>
    </form>
    <?php endif; ?>

    <?php if ($tab === 'apps'):
        // One page of the queue, filtered and counted in SQL. Accepted people live in the Members tab.
        $res = $model->applicationsPage($fSlug, $fStatus, $scope, $search, $page, true);
        $queue = $res['rows'];
        $page = $res['page'];

        // Lookups for the rows on this page only.
        $rowEmails = array_column($queue, 'email');
        $held = $model->heldPairsFor($rowEmails);
        $byEmail = $model->membershipsForEmails($rowEmails);
        ?>
    <?php if ($search !== ''): ?><p class="rv-result"><?= (int) $res['total'] ?> application<?= $res['total'] === 1 ? '' : 's' ?> match &ldquo;<?= $h($search) ?>&rdquo;.</p><?php endif; ?>

    <section class="sect">
        <?php /* Posts back to this same URL, so the active filters and the page are kept. */ ?>
        <form method="POST" id="bulkForm" class="bulkbar" style="display:none"><?= CSRF::getInputField() ?>
            <input type="hidden" name="action" value="bulk">
            <div id="bulkIdsContainer"></div>
            <span class="count" id="bulkCount"></span>
            <select name="bulk_action" id="bulkAction" required>
                <option value="">Set status to&hellip;</option>
                <option value="review">Under Review</option>
                <option value="approve">Accepted</option>
                <option value="info">Needs information</option>
                <option value="reject">Rejected</option>
            </select>
            <input type="text" name="note" id="bulkNote"
                placeholder="Note to applicants (required for Needs information / Rejected)">
            <button type="submit" id="bulkApply" class="btn-solid sm">Apply to selected</button>
        </form>

        <div class="tbl-wrap">
        <table class="tbl"><thead><tr>
            <th class="pick"><input type="checkbox" id="pickAll" aria-label="Select all"></th>
            <th>Applicant</th><th>Membership</th><th>Status</th><th></th></tr></thead><tbody>
        <?php foreach ($queue as $r):
            $rowOpen = in_array($r['status'], MemberModel::OPEN, true);
            $kind = MemberModel::kindLabel($r, $held);
            $kindCls = $kind === 'Renewal' ? 'k-renew' : ($kind === 'New applicant' ? 'k-new' : 'k-join');
            $kindTxt = $kind === 'Renewal' ? 'Renewal' : ($kind === 'New applicant' ? 'New' : 'Joining another');
            $ck = MemberModel::chapterOf($r);
            $rowIds = $idGroups($byEmail[strtolower((string) $r['email'])] ?? []);
            $rowStated = MemberModel::statedMemberId($r);
            $age = $daysSince($r['created_at']);
            $waiting = in_array($r['status'], ['New', 'Submitted', 'Under Review', 'Draft'], true);
            $isStruck = false;
            foreach ($rowIds as $mid => $_) { if (isset($strikeMap[strtoupper(trim((string) $mid))])) $isStruck = true; } ?>
            <tr>
                <td class="pick"><input type="checkbox" class="pick-row" value="<?= (int) $r['id'] ?>"
                    <?= $rowOpen ? '' : 'disabled title="Already decided or waiting on the applicant"' ?>></td>
                <td><a class="dl" href="?id=<?= (int) $r['id'] ?>"><?= $h($r['applicant_name'] ?: $r['email']) ?></a>
                    <span class="sub"><?= $h($r['email']) ?></span>
                    <?php /* Member ID only shows when something needs attention. */ ?>
                    <?php if ($isStruck): ?><span class="warn bad">Struck off</span><?php endif; ?>
                    <?php if ($rowStated !== null && !isset($rowIds[$rowStated])): ?><span class="warn">Member ID <?= $h($rowStated) ?>: no match</span><?php endif; ?>
                    <?php if (count($rowIds) > 1): ?><span class="warn">More than one Member ID</span><?php endif; ?></td>
                <td><span class="kind <?= $kindCls ?>"><?= $h($kindTxt) ?></span><br>
                    <?= $chapChip($ck, $chapterLabel($r)) ?></td>
                <td><span class="pill <?= $tone($r['status']) ?>"><?= $h($label($r['status'])) ?></span>
                    <?php if ($waiting): ?>
                        <span class="age<?= $age >= 7 ? ' late' : '' ?>"><?= $age === 0 ? 'Today' : 'Waiting ' . $age . ' day' . ($age === 1 ? '' : 's') ?></span>
                    <?php else: ?>
                        <span class="age"><?= $h(date('j M Y', (int) strtotime((string) $r['created_at']))) ?></span>
                    <?php endif; ?></td>
                <td class="act"><a class="<?= $rowOpen ? 'btn-ghost' : 'dl' ?>" href="?id=<?= (int) $r['id'] ?>"><?= $rowOpen ? 'Review' : 'View' ?> &rarr;</a></td>
            </tr>
        <?php endforeach; if (!$queue): ?><tr><td colspan="5"><?= $search !== '' || $fStatus !== '' ? 'Nothing matches these filters.' : 'Nothing to review here.' ?></td></tr><?php endif; ?>
        </tbody></table>
        </div>
        <?= $pager($res) ?>
    </section>

    <?php elseif ($tab === 'members'):
        // One page of people (one entry per Member ID), straight from the members table.
        $res = $model->membersPage($fSlug, $scope, $search, $page);
        $acceptedGroups = $res['groups'];
        $page = $res['page'];

        // Wikimedia usernames for the people on this page, in one query.
        $profMap = [];
        try { $profMap = $profiles->mapFor(array_column($acceptedGroups, 'mid')); } catch (Throwable $e) { app_log('Profile lookup failed: ' . $e->getMessage()); }
        ?>
    <p class="rv-result"><?= (int) $res['total'] ?> <?= $res['total'] === 1 ? 'person' : 'people' ?><?= $search !== '' ? ' match &ldquo;' . $h($search) . '&rdquo;' : '' ?>.
        One row per person, counted by Member ID, newest member first. Valid until is the latest expiry across their memberships.</p>
    <section class="sect">
        <?php if (!$acceptedGroups): ?>
            <div class="empty-note"><?= $search !== '' || $fSlug !== '' ? 'Nobody matches these filters.' : 'No accepted memberships yet.' ?></div>
        <?php else: ?>
        <div class="tbl-wrap">
        <table class="tbl"><thead><tr>
            <th>Member</th><th>Chapters</th><th>Member ID</th><th>Valid until</th><th></th></tr></thead><tbody>
        <?php foreach ($acceptedGroups as $g):
            $mships = $g['memberships'];
            $pr = $g['mid'] !== '' ? ($profMap[$g['mid']] ?? null) : null;
            $prName = (string) ($pr['wikimedia_username'] ?? '');
            $prOk = $prName !== '' && !empty($pr['username_verified_at']);
            $isStruck = $g['mid'] !== '' && isset($strikeMap[strtoupper(trim($g['mid']))]);
            $expTitle = [];
            foreach ($mships as $m) {
                $expTitle[] = $m['label'] . ': ' . ($m['expires'] ? MemberAuthModel::formatIst($m['expires'], 'j M Y') : 'no date'); }
            $left = $g['expires'] ? (int) floor(((int) strtotime($g['expires']) - time()) / 86400) : null;
            $vuCls = $left === null ? '' : ($left < 0 ? ' gone' : ($left <= 30 ? ' soon' : '')); ?>
            <tr>
                <td><?php if ($g['open_id']): ?><a class="dl" href="?id=<?= (int) $g['open_id'] ?>"><?= $h($g['name'] ?: $g['email']) ?></a>
                    <?php else: ?><strong><?= $h($g['name'] ?: $g['email']) ?></strong><?php endif; ?>
                    <span class="sub"><?= $h($g['email']) ?></span>
                    <?php if ($prName !== ''): ?>
                        <span class="vbadge<?= $prOk ? '' : ' no' ?>" title="<?= $prOk ? 'Verified' : 'Not verified' ?>"><?= $prOk ? '&#10003;' : '&#9888;' ?> <?= $h($prName) ?></span>
                    <?php endif; ?></td>
                <td><?php foreach ($mships as $m): ?><?php if ($m['id']): ?><a href="?id=<?= (int) $m['id'] ?>" style="text-decoration:none"><?= $chapChip($m['key'], $m['label']) ?></a><?php else: ?><?= $chapChip($m['key'], $m['label']) ?><?php endif; ?><?php endforeach; ?></td>
                <td><?= $g['mid'] !== '' ? '<code>' . $h($g['mid']) . '</code>' : '<span class="muted">&mdash;</span>' ?>
                    <?php if ($isStruck): ?><span class="pill st-bad">Struck off</span><?php endif; ?></td>
                <td title="<?= $h(implode('; ', $expTitle)) ?>">
                    <?php if ($g['expires']): ?>
                        <span class="vu<?= $vuCls ?>"><?= $h(MemberAuthModel::formatIst($g['expires'], 'j M Y')) ?></span>
                        <span class="age<?= $vuCls !== '' ? ' late' : '' ?>"<?= $vuCls === ' gone' ? ' style="color:#A82F18"' : '' ?>><?=
                            $left < 0 ? 'Expired' : ($left <= 30 ? 'Expires in ' . $left . ' day' . ($left === 1 ? '' : 's') : '') ?></span>
                        <?php if (count($mships) > 1): ?><span class="sub">latest of <?= count($mships) ?></span><?php endif; ?>
                    <?php else: ?><span class="muted">&mdash;</span><?php endif; ?></td>
                <td class="act wm-cell">
                    <?php if ($g['open_id']): ?><a class="btn-ghost" href="?id=<?= (int) $g['open_id'] ?>">Open</a><?php endif; ?>
                    <?php if ($g['mid'] !== '' && $prName !== '' && !$prOk && $mayEditProfile($g['mid'])): ?>
                    <form method="POST"><?= CSRF::getInputField() ?>
                        <input type="hidden" name="member_id" value="<?= $h($g['mid']) ?>">
                        <button name="action" value="profile_verify" class="btn-ok">Verify</button>
                    </form>
                    <?php endif; ?>
                    <?php if ($canLinkIds && $g['mid'] !== '' && $g['open_id'] && !$isStruck): ?>
                        <a class="btn-ghost" href="/admin/membership-card?id=<?= (int) $g['open_id'] ?>">Card PDF</a>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody></table>
        </div>
        <?= $pager($res) ?>
        <?php endif; ?>
    </section>

    <?php else: /* struck */ ?>
    <p class="rv-result">A strike covers every chapter a person holds. It ends their session, retires their card and blocks new approvals.
        To strike someone off, open their application and use Advanced.</p>
    <section class="sect">
        <?php if (!$struckList): ?>
            <div class="empty-note">Nobody is struck off.</div>
        <?php else: ?>
        <div class="tbl-wrap">
        <table class="tbl"><thead><tr>
            <th>Member</th><th>Member ID</th><th>Reason</th><th>Struck by</th><th>When</th><th>Reinstate</th></tr></thead><tbody>
        <?php foreach ($struckList as $s): ?>
            <tr>
                <td><?= $h($s['full_name'] ?: ($s['email'] ?: '—')) ?><span class="sub"><?= $h($s['email']) ?></span></td>
                <td><code><?= $h($s['member_id']) ?></code></td>
                <td style="white-space:pre-wrap"><?= $h($s['reason']) ?></td>
                <td><?= $h($s['struck_by']) ?></td>
                <td><?= $h(MemberAuthModel::formatIst((string) $s['struck_at'], 'j M Y')) ?></td>
                <td>
                    <form method="POST" class="idform" style="margin:0"><?= CSRF::getInputField() ?>
                        <input type="hidden" name="member_id" value="<?= $h($s['member_id']) ?>">
                        <input type="text" name="reason" placeholder="Reason" required maxlength="2000" aria-label="Reason for reinstating">
                        <button name="action" value="strike_lift" class="btn-ghost"
                                data-confirm="Reinstate this member?">Reinstate</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody></table>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    </div><!-- /.adm-main -->
    </div><!-- /.adm-shell -->

    <?php if ($tab === 'apps'): ?>
    <script nonce="<?= Csp::nonce() ?>">
    (function () {
        var bulkForm = document.getElementById('bulkForm');
        var all = document.getElementById('pickAll') || { addEventListener: function () {}, style: {} };
        var rows = Array.prototype.slice.call(document.querySelectorAll('.pick-row:not(:disabled)'));
        var count = document.getElementById('bulkCount');
        var action = document.getElementById('bulkAction');
        var note = document.getElementById('bulkNote');
        var ids = document.getElementById('bulkIdsContainer');

        function picked() { return rows.filter(function (r) { return r.checked; }); }

        // The bar only appears once something is ticked.
        function sync() {
            var n = picked().length;
            bulkForm.style.display = n > 0 ? 'flex' : 'none';
            count.textContent = n + ' selected';
            all.checked = rows.length > 0 && n === rows.length;
            all.indeterminate = n > 0 && n < rows.length;
            all.disabled = rows.length === 0;
        }

        // Select all only ticks rows that can actually be acted on (the rows on this page).
        all.addEventListener('change', function () {
            rows.forEach(function (r) { r.checked = all.checked; });
            sync();
        });
        rows.forEach(function (r) { r.addEventListener('change', sync); });

        // Returns false (and says why) if the action needs a note and has none.
        function ok(act, text) {
            if ((act === 'info' || act === 'reject') && text.trim() === '') {
                alert(act === 'reject'
                    ? 'Give a reason so the applicants know what to do next.'
                    : 'Say what you need from the applicants.');
                return false;
            }
            return true;
        }

        function confirmText(act, n) {
            var plural = n + ' application' + (n === 1 ? '' : 's');
            return {
                approve: 'Accept ' + plural + '? Each applicant is emailed and this cannot be undone.',
                reject: 'Reject ' + plural + '? Each applicant is emailed the reason and this cannot be undone.',
                info: 'Send ' + plural + ' back for more information? Each applicant is emailed.'
            }[act];
        }

        bulkForm.addEventListener('submit', function (e) {
            var chosen = picked();
            if (chosen.length === 0) { e.preventDefault(); return; }
            if (!action.value) { e.preventDefault(); alert('Choose a status first.'); return; }
            if (!ok(action.value, note.value)) { e.preventDefault(); return; }
            var warn = confirmText(action.value, chosen.length);
            if (warn && !confirm(warn)) { e.preventDefault(); return; }

            ids.innerHTML = '';
            chosen.forEach(function (cb) {
                var input = document.createElement('input');
                input.type = 'hidden'; input.name = 'ids[]'; input.value = cb.value;
                ids.appendChild(input);
            });
            var apply = document.getElementById('bulkApply');
            apply.disabled = true; apply.textContent = 'Working…';
        });

        sync();
    })();
    </script>
    <?php endif; ?>
<?php endif; ?>
<?php engage_footer(); ?>
