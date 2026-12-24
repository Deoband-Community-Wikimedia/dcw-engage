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

require __DIR__ . '/membership_review/_actions.php';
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
    return '<span class="chap" data-css="--c:' . $h($chapColor[$key ?? ''] ?? '#5B6B7C') . '">' . $h($text) . '</span>';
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
    $prev = $p > 1 ? '<a class="btn-ghost sm u-text-decoration-none" href="' . $h($qUrl(['page' => $p - 1 > 1 ? (string) ($p - 1) : ''])) . '">Previous</a>'
                   : '<a class="btn-ghost sm off" aria-disabled="true" tabindex="-1">Previous</a>';
    $next = $p < $res['pages'] ? '<a class="btn-ghost sm u-text-decoration-none" href="' . $h($qUrl(['page' => (string) ($p + 1)])) . '">Next</a>'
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

<?php require __DIR__ . '/membership_review/' . ($app ? '_detail.php' : '_list.php'); ?>
<?php engage_footer(); ?>
