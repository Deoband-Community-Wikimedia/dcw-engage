<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../models/MemberModel.php';
require_once __DIR__ . '/../../models/MemberStrikeModel.php';
require_once __DIR__ . '/../../models/PointsModel.php';
require_once __DIR__ . '/../../models/GoodyImages.php';
require_once __DIR__ . '/../../models/PointClaimModel.php';
require_once __DIR__ . '/../../includes/goodies_claims_admin.php';
require_once __DIR__ . '/../../includes/goodies_orders_admin.php';

/**
 * DCW Engage - goodies, reviewer side (/admin/goodies).
 * support_reviewer and owner only (the same roles as internet_review.php).
 *
 * Six tabs, kept in the address as ?tab=:
 *   award        award points (one person, or several: pick > preview > confirm), approve large awards
 *                (one by one or in bulk), Conversation Hour, take points back
 *   claims       members' claims for points: approve, reject (with a reason the member reads) or ask for more
 *                information. Approving makes an ordinary award. See includes/goodies_claims_admin.php and
 *                models/PointClaimModel.php. ?status= filters it: open (default), Approved, Rejected, Withdrawn, all.
 *   guide        read-only "what earns points" view of every active activity and its points
 *   activities   what can earn points and how many; changing points revises awards already made (#208).
 *                "Members can claim it" switches an activity on for claiming and "Cooldown (days)" makes a claim
 *                repeatable (for example 100+ edits in 30 days).
 *                "Edit points in bulk" (?mode=bulk) edits many at once: review first, then one transaction.
 *   catalogue    add and edit goodies, their point costs, pictures, an optional "max per order" and (optionally) their stock
 *   redemptions  the order queue: Requested > Ordered > Shipped > Delivered (or Cancelled, which refunds
 *                the points and puts the items back in stock). An order is a cart of several goodies; part of it
 *                can be refunded ("order_refund") while the rest ships. "Mark shipped…" records HOW it is sent:
 *                courier + consignment (AWB) number, or by hand. The member is emailed and sees the same on My orders
 *                (includes/goodies_orders_admin.php; ?status= filters the queue by order status).
 *
 * Stock (catalogue tab): optional per goody. "Track stock" off = unlimited. On = one number, or one number
 * per size when the goody has sizes/options. Stored in goodies.stock_json; see PointsModel::decodeStock().
 *
 * Pictures (catalogue tab): up to GoodyImages::MAX_IMAGES per goody. The goody form is multipart; the pictures
 * already saved come back as img_file[] / img_alt[] in the order wanted (the first is the cover, a picture
 * left out is removed) and new ones arrive as img_new[]. The goody is saved first, then GoodyImages::process()
 * checks and stores the files and PointsModel::setGoodyImages() saves the list. Files that were removed are
 * deleted only after the list is saved. A picture problem never undoes the goody's other changes.
 *
 * Owner discretion (one rule, applied the same way everywhere on this page):
 *   - Awards made by an owner (to anyone) are approved when created and never wait for a second reviewer.
 *     An owner awarding their own Member ID is logged as goodies.award_self.
 *   - An owner may approve ANY award waiting for a second reviewer, one by one or in bulk, including one they
 *     created and one made to their own Member ID. The page passes $isOwner to PointsModel::approveAward() and
 *     approveAwards(); an owner approving an award they created is logged as goodies.approve_self.
 *   - A support_reviewer who is not an owner is approved at once under PointsModel::SECOND_APPROVAL_AT; a larger
 *     award waits for a different reviewer. A non-owner can never award, approve or take back points for their
 *     own Member ID, and can never approve an award they created.
 *   - The one exception: NOBODY decides a points claim made from their own Member ID, owners included
 *     (PointClaimModel::approve()). A claim is the member vouching for their own work.
 * Every state-changing action is a CSRF-checked POST and is written to audit_log.
 *
 * Bulk award flow (award tab, "Several people"):
 *   1. bulk_preview  - the typed/pasted people and one activity go to PointsModel::bulkPlan(). Nothing is saved.
 *                      The page re-renders with the plan and a one-time batch token.
 *   2. bulk_confirm  - the SAME text is planned again on the server (the browser never sends a ready-list we
 *                      would have to trust), then PointsModel::bulkAward() saves it under that token. The token
 *                      is the batch reference, so a double click or a replayed form cannot award anyone twice.
 *
 * Conversation Hour (award tab): attendance logged in Community records is awarded per session with
 * "Award now" (PointsModel::awardForSession), and hosts are set here. "Add other attendees" sends people who
 * attended but were not logged through the same bulk preview. Re-running Award now only adds what is new.
 *
 * Layout note: the activities and catalogue tabs list one compact row per item; "Edit" opens the form
 * for that row in place (<details>).
 */
Auth::requireLogin();
// Signed in but not a support reviewer or owner: 403, the same way Auth::requireOwner() treats a non-owner.
if (!Auth::hasAnyRole(['support_reviewer', 'owner'])) {
    engage_forbidden('Goodies are managed by support reviewers. Ask an owner if you need access.');
}

$actor = strtolower((string) Auth::email());
$model = new PointsModel();
$claimModel = new PointClaimModel();
$isOwner = Auth::isOwner();

// The reviewer's own Member IDs. A non-owner leaves Conversation Hour awards for these to another reviewer
// and cannot approve awards made to them; an owner may do all of it (and every owner award skips second approval).
// Claims are different: nobody decides a claim from their own Member ID, so claims always get $ownIds.
$ownIds = [];
try { $ownIds = array_column((new MemberModel())->membershipsForEmail($actor), 'member_id'); } catch (Throwable $e) { app_log_ignored('goodies.php:own', $e); }
$planOwn = $isOwner ? [] : $ownIds;   // what chPlan() and approveAwards() should treat as "left for another reviewer"

const GOODIES_TABS = ['award' => 'Award points', 'claims' => 'Claims', 'guide' => 'Points guide', 'activities' => 'Activities and points', 'catalogue' => 'Catalogue', 'redemptions' => 'Orders'];
$tab = isset(GOODIES_TABS[$_GET['tab'] ?? '']) ? (string) $_GET['tab'] : 'award';

function goodies_flash(string $kind, string $text): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
    $_SESSION['goodies_flash'] = [$kind, $text];
}

/** What a finished bulk award shows on the next page load (the celebration panel). */
function goodies_bulk_result(array $result): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
    $_SESSION['goodies_bulk_result'] = $result;
}

function gd_h($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES);
}

/** The members rows for a Member ID, or [] when it is malformed or unknown. */
function goodies_find_member(string $raw): array
{
    $id = strtoupper(trim($raw));
    if (MemberModel::chapterFromMemberId($id) === null) return [];
    try { return (new MemberModel())->membershipsFor($id); } catch (Throwable $e) { app_log_ignored('goodies.php:member', $e); return []; }
}

/**
 * What a reviewer typed (a name, a verified Wikimedia username or a Member ID) as [memberships, error].
 * The error says why nobody was picked, listing the candidates when the name is shared or only partly matches.
 */
function goodies_lookup(PointsModel $model, string $typed): array
{
    $hit = $model->findMember($typed);
    if (!isset($hit['member_id'])) return [[], $hit['error']];
    $rows = goodies_find_member($hit['member_id']);
    return $rows ? [$rows, ''] : [[], 'No member was found for "' . trim($typed) . '".'];
}

/** "Full Name (A48213977)" for messages, so the reviewer can see who was picked. */
function goodies_who(array $memberships): string
{
    $m = $memberships[0];
    return trim((string) $m['full_name']) . ' (' . $m['member_id'] . ')';
}

/** True when the signed-in reviewer holds one of these memberships (any email on the rows is theirs). */
function goodies_is_own(array $memberships): bool
{
    foreach ($memberships as $m) if (Auth::isOwnEmail($m['email'] ?? '')) return true;
    return false;
}

/** The status of every award saved under a bulk batch token: [MEMBER ID => status]. */
function goodies_batch_outcome(string $token): array
{
    $ref = 'bulk-' . substr((string) preg_replace('/[^a-z0-9]/i', '', $token), 0, 24);
    $st = DB::getInstance()->getConnection()->prepare('SELECT member_id, status FROM point_awards WHERE source_ref = :r');
    $st->execute([':r' => $ref]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) $out[strtoupper((string) $row['member_id'])] = (string) $row['status'];
    return $out;
}

/** "AR" for "Asha Rao": first and last initial. */
function gd_initials(string $name): string
{
    $parts = array_values(array_filter(preg_split('/\s+/u', trim($name)) ?: []));
    if (!$parts) return '?';
    $first = mb_substr($parts[0], 0, 1);
    $last = count($parts) > 1 ? mb_substr($parts[count($parts) - 1], 0, 1) : '';
    return mb_strtoupper($first . $last);
}

/** One emoji per activity: a few built-ins by code, otherwise by category. */
function gd_emoji(array $t): string
{
    $byCode = ['ch_attend' => '🎙️', 'ch_host' => '🎤', 'taw_graduate' => '🎓'];
    $byCat = ['learn' => '📚', 'contribute' => '✍️', 'community' => '🤝', 'organisation' => '🗂️'];
    return $byCode[(string) ($t['code'] ?? '')] ?? $byCat[(string) ($t['category'] ?? '')] ?? '🎯';
}

/** A titled group of items in the bulk preview. Items are already-escaped HTML. Prints nothing when empty. */
function gd_group(string $title, int $hue, array $items, string $hint = ''): void
{
    if (!$items) return;
    echo '<div class="bk-group" data-css="--h:' . $hue . '"><h4>' . gd_h($title) . ' <span>' . count($items) . '</span></h4>';
    if ($hint !== '') echo '<p class="gd-note u-margin-0-0-8px">' . gd_h($hint) . '</p>';
    echo '<ul>';
    foreach ($items as $li) echo '<li>' . $li . '</li>';
    echo '</ul></div>';
}

require __DIR__ . '/goodies/_actions.php';

$flash = null;
$bulkResult = null;
if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
if (!empty($_SESSION['goodies_flash'])) { $flash = $_SESSION['goodies_flash']; unset($_SESSION['goodies_flash']); }
if (!empty($_SESSION['goodies_bulk_result'])) { $bulkResult = $_SESSION['goodies_bulk_result']; unset($_SESSION['goodies_bulk_result']); }
if ($bulkResult !== null && $flash !== null && $flash[0] === 'ok') $flash = null;   // the celebration panel replaces "Saved."

// ---- Data for the page ---------------------------------------------------------------------------
$totals = ['outstanding' => 0, 'awarded' => 0, 'spent' => 0, 'awaiting_second' => 0, 'requested' => 0];
$types = $awaiting = $goodies = $orders = [];
$statusFilter = (string) ($_GET['status'] ?? '');
try {
    $totals   = $model->totals();
    $types    = $model->activityTypes();
    $awaiting = $model->awardsAwaitingSecond();
    $goodies  = $model->goodies(false);
    $orders   = $tab === 'redemptions' ? $model->redemptionQueue($statusFilter) : [];
} catch (Throwable $e) {
    app_log('Goodies admin: load failed: ' . $e->getMessage());
    $flash = ['error', 'The goodies tables are not set up yet. Run database_goodies.sql first.'];
}

// Claims waiting for a reviewer (the badge and the stat). Left at 0 until the claims migration has been run.
$claimsWaiting = 0;
try { $claimsWaiting = $claimModel->awaitingCount(); } catch (Throwable $e) { app_log_ignored('goodies.php:claims', $e); /* migration not run yet */ }

// Every activity, switched on or off, with how often each has been awarded (activities tab).
$allTypes = $usage = [];
$bulkMode = $tab === 'activities' && (($_GET['mode'] ?? '') === 'bulk' || $pointsPreview !== null);
if ($tab === 'activities') {
    try {
        $allTypes = $model->activityTypes(false);
        $usage    = $model->activityUsage();
    } catch (Throwable $e) { app_log_ignored('goodies.php:activities', $e); }
}

// Type-ahead for the member fields (award tab): every member's name, verified username and Member ID.
// The fields also accept any of the three typed by hand; see goodies_lookup().
$directory = [];
if ($tab === 'award') {
    try { $directory = $model->memberDirectory(); } catch (Throwable $e) { app_log_ignored('goodies.php:directory', $e); }
}

// Conversation Hour sessions with what "Award now" would do for each (award tab only).
$chRows = [];
$chError = '';
if ($tab === 'award') {
    try {
        foreach ($model->chSessions(12) as $sess) {
            $chRows[] = ['session' => $sess, 'plan' => $model->chPlan((int) $sess['id'], $planOwn)];
        }
    } catch (Throwable $e) {
        app_log_ignored('goodies.php:ch', $e);
        $chError = 'Conversation Hour awards need the migration 2026_10_27_goodies_ch_awards.sql.';
    }
}
// The activity "Add other attendees" awards: the Conversation Hour attend activity, when it is switched on.
$chAttendId = 0;
foreach ($types as $t) if ((string) $t['code'] === 'ch_attend') $chAttendId = (int) $t['id'];

$when = fn($ts) => ist_datetime($ts);

// One hue per category, in the order PointsModel::CATEGORIES lists them. Drives the colour bar and the points pill.
$gdHues = [205, 165, 28, 275, 340, 48, 190];
$gdCatKeys = array_keys(PointsModel::CATEGORIES);
$gdHue = function (string $cat) use ($gdCatKeys, $gdHues): int {
    $i = array_search($cat, $gdCatKeys, true);
    return $gdHues[($i === false ? count($gdCatKeys) : $i) % count($gdHues)];
};

/**
 * Activity tiles (a radio group): colour-coded by category, with an emoji and a points pill.
 * $prefix keeps the ids unique when the picker appears twice on the page.
 */
$gdTiles = function (array $list, string $prefix, int $selected = 0) use ($gdHue, $gdCatKeys, $isOwner): void {
    $by = [];
    foreach ($list as $t) $by[(string) $t['category']][] = $t;
    $order = array_values(array_unique(array_merge(array_intersect($gdCatKeys, array_keys($by)), array_keys($by))));
    if (!$by) { echo '<div class="gd-empty">No activities are switched on yet.</div>'; return; }
    echo '<div class="tl-wrap" role="radiogroup" aria-label="Activity">';
    foreach ($order as $cat) {
        echo '<div class="tl-cat" data-css="--h:' . $gdHue($cat) . '"><div class="tl-head">' . gd_h(PointsModel::CATEGORIES[$cat] ?? $cat) . '</div><div class="tl-grid">';
        foreach ($by[$cat] as $t) {
            $id = (int) $t['id']; $pts = (int) $t['points'];
            $second = !$isOwner && $pts >= PointsModel::SECOND_APPROVAL_AT;
            echo '<label class="tl"><input type="radio" name="activity_type_id" value="' . $id . '" data-points="' . $pts . '" data-second="' . ($second ? 1 : 0) . '"'
               . ($selected === $id ? ' checked' : '') . ' required id="' . gd_h($prefix . '-' . $id) . '">'
               . '<span class="tl-emoji" aria-hidden="true">' . gd_emoji($t) . '</span>'
               . '<span class="tl-body"><span class="tl-name">' . gd_h($t['name']) . '</span><span class="tl-tags">'
               . ($second ? '<span class="ac-tag warn">2nd approval</span>' : '')
               . ((int) $t['needs_evidence'] ? '<span class="ac-tag">Link needed</span>' : '')
               . ((int) ($t['one_time'] ?? 0) ? '<span class="ac-tag">Once</span>' : '')
               . '</span></span><span class="tl-pts">+' . number_format($pts) . '</span></label>';
        }
        echo '</div></div>';
    }
    echo '</div>';
};

/** The "Track stock" toggle and one number per size (or one number when there are no sizes). */
$gdStock = function (?array $g): void {
    $stock = $g['stock'] ?? null;
    $variants = $g['variants'] ?? [];
    $rows = $variants ?: [''];
    echo '<div class="wide gd-stock"><label class="gd-tg"><input type="checkbox" name="track_stock" value="1" class="st-track"' . ($stock !== null ? ' checked' : '') . '> Track stock</label>'
       . '<div class="st-rows"' . ($stock === null ? ' hidden' : '') . '>';
    foreach ($rows as $v) {
        $key = $v === '' ? PointsModel::STOCK_ALL : $v;
        echo '<label class="st-row"><span>' . gd_h($v === '' ? 'In stock' : $v) . '</span>'
           . '<input type="hidden" name="stock_name[]" value="' . gd_h($v) . '">'
           . '<input type="number" name="stock_qty[]" min="0" max="1000000" value="' . (int) ($stock[$key] ?? 0) . '"></label>';
    }
    echo '</div><p class="gd-note st-help u-margin-6px-0-0">Members see sold-out goodies and sizes as out of stock and cannot order them. Leave this off for unlimited.</p></div>';
};

/**
 * Pictures: the ones already saved (move, describe, remove) and a picker for new ones. The first one is the
 * cover members see on the card. The form that holds this must be multipart/form-data.
 */
$gdImages = function (?array $g): void {
    $mb = (int) (GoodyImages::MAX_BYTES / 1048576);
    echo '<div class="wide gd-imgs" data-max="' . GoodyImages::MAX_IMAGES . '" data-mb="' . $mb . '">'
       . '<span class="bk-lab">Pictures</span><input type="hidden" name="img_form" value="1"><div class="im-list">';
    foreach (($g['images'] ?? []) as $im) {
        echo '<div class="im-row"><img src="' . gd_h(GoodyImages::url($im['file'])) . '" alt="" loading="lazy">'
           . '<input type="hidden" name="img_file[]" value="' . gd_h($im['file']) . '">'
           . '<input type="text" name="img_alt[]" value="' . gd_h($im['alt']) . '" maxlength="' . GoodyImages::ALT_MAX . '" placeholder="Describe the picture (optional)" aria-label="Picture description">'
           . '<span class="im-btns"><button type="button" class="im-up" aria-label="Move earlier" title="Move earlier">↑</button>'
           . '<button type="button" class="im-dn" aria-label="Move later" title="Move later">↓</button>'
           . '<button type="button" class="im-rm" aria-label="Remove picture" title="Remove">×</button></span></div>';
    }
    echo '</div><input type="file" name="img_new[]" class="im-pick" accept="image/jpeg,image/png,image/webp" multiple aria-label="Add pictures">'
       . '<div class="im-new"></div>'
       . '<p class="gd-note u-margin-6px-0-0">JPG, PNG or WebP, up to ' . $mb . ' MB each, up to ' . GoodyImages::MAX_IMAGES
       . ' pictures. The first is the cover members see on the card. New pictures are added at the end; use ↑ ↓ after saving to reorder. '
       . 'A short description helps screen-reader users; if left empty the goody’s name is used.</p></div>';
};

engage_header([
    'page'    => 'admin-goodies',
    'title'   => 'Goodies',
    'heading' => 'Goodies',
    'lead'    => 'Award points, manage the catalogue and fulfil orders.',
    'slim'    => true,
    'wide'    => true,
    'crumbs'  => [],
    'tools'   => '',
]);
?>

<?php if ($flash): ?>
    <div class="alert <?= $flash[0] === 'ok' ? 'ok' : 'error' ?>"><?= htmlspecialchars((string) $flash[1]) ?></div>
<?php endif; ?>

<div class="gd-stats">
    <div class="gd-stat u-h-205"><b><?= number_format($totals['outstanding']) ?></b><span>Points outstanding (≈ ₹ liability)</span></div>
    <div class="gd-stat u-h-165"><b><?= number_format($totals['awarded']) ?></b><span>Points awarded, ever</span></div>
    <div class="gd-stat u-h-28"><b><?= number_format($totals['spent']) ?></b><span>Points spent, net of refunds</span></div>
    <div class="gd-stat u-h-340"><b><?= (int) $totals['awaiting_second'] ?></b><span>Awards awaiting a second reviewer</span></div>
    <div class="gd-stat u-h-275"><b><?= (int) $totals['requested'] ?></b><span>New orders</span></div>
    <div class="gd-stat u-h-48"><b><?= (int) $claimsWaiting ?></b><span>Claims waiting</span></div>
</div>

<nav class="gd-nav" aria-label="Goodies sections">
    <?php foreach (GOODIES_TABS as $key => $label):
        $badge = $key === 'award' ? (int) $totals['awaiting_second']
            : ($key === 'redemptions' ? (int) $totals['requested']
            : ($key === 'claims' ? (int) $claimsWaiting : 0)); ?>
        <a href="/admin/goodies?tab=<?= $key ?>"<?= $tab === $key ? ' class="on" aria-current="page"' : '' ?>><?= htmlspecialchars($label) ?><?php if ($badge > 0): ?><span class="gd-badge"><?= $badge ?></span><?php endif; ?></a>
    <?php endforeach; ?>
</nav>

<?php if ($tab === 'award'): ?>
<?php require __DIR__ . '/goodies/_tab_award.php'; ?>
<?php elseif ($tab === 'claims'): ?>

    <?php goodies_claims_render($claimModel, (string) ($_GET['status'] ?? 'open'), $ownIds, $isOwner); ?>

<?php elseif ($tab === 'guide'): ?>
<?php require __DIR__ . '/goodies/_tab_guide.php'; ?>
<?php elseif ($tab === 'activities'): ?>
<?php require __DIR__ . '/goodies/_tab_activities.php'; ?>
<?php elseif ($tab === 'catalogue'): ?>
<?php require __DIR__ . '/goodies/_tab_catalogue.php'; ?>
<?php else: ?>
<?php require __DIR__ . '/goodies/_tab_orders.php'; ?>
<?php endif; ?>

<?php engage_footer(); ?>
