<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../includes/member_support_helpers.php';   // ms_* helpers: CSRF, flash, double-click guard
require_once __DIR__ . '/../../models/AssetModel.php';

/**
 * DCW Engage - quarterly gadget reports, staff side (/admin/asset-reports, and ?id=N for one report).
 * Tabs: Needs attention (flagged and not yet looked at, or overdue), Not submitted yet, All.
 * Reports are never "approved": staff mark a flagged one as reviewed once they have dealt with it.
 * Role check: support_reviewer or owner.
 */
requireRole(['support_reviewer', 'owner']);

$actor = strtolower(currentAdminIdentifier());
$model = new AssetModel();
$self  = '/admin/asset-reports';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int) ($_POST['id'] ?? 0);
    $back = $id > 0 ? $self . '?id=' . $id : $self;
    if (!ms_csrf_valid()) { ms_flash('error', 'Your session expired. Please try again.'); header('Location: ' . $back); exit; }
    if (!ms_submit_once()) { header('Location: ' . $back); exit; }
    $r = $model->reviewReport($id, $actor);
    ms_flash($r['ok'] ? 'ok' : 'error', $r['ok'] ? 'Marked as reviewed.' : $r['error']);
    header('Location: ' . $back); exit;
}

$id  = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$rep = $id > 0 ? $model->getReport($id) : null;
if ($id > 0 && !$rep) { ms_flash('error', 'Report not found.'); header('Location: ' . $self); exit; }

$tabs = ['attention' => 'Needs attention', 'open' => 'Not submitted yet', 'all' => 'All'];
$tab  = (string) ($_GET['tab'] ?? 'attention');
if (!isset($tabs[$tab])) $tab = 'attention';

engage_header([
    'page'    => 'admin-assets',
    'title'   => $rep ? 'Report ' . $rep['period'] : 'Quarterly reports',
    'heading' => $rep ? $rep['make_model'] : 'Quarterly reports',
    'lead'    => $rep ? $rep['tag'] . ' · ' . $rep['period'] : 'Where each gadget was used, and what condition it is in. Owner-held gadgets are not asked for reports.',
    'wide'    => true,
    'back'    => $rep ? ['Quarterly reports', $self] : ['Gadgets', '/admin/assets'],
]);
echo ms_flash_html();

$who = fn(array $r) => ms_e(($r['holder_name'] ?? '') !== '' ? $r['holder_name'] . ' (' . $r['holder_member_id'] . ')' : $r['holder_member_id']);

// ---------------------------------------------------------------- one report
if ($rep):
    $overdue = $rep['submitted_at'] === null && (string) $rep['due_on'] < (new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    ?>
    <section class="sect">
        <div class="head-row"><p class="meta">
            <?php if ($rep['submitted_at'] === null): ?><span class="pill" style="--tone: <?= $overdue ? 'var(--accent)' : 'var(--amber)' ?>;"><?= $overdue ? 'Overdue' : 'Not submitted yet' ?></span>
            <?php else: ?><span class="pill" style="--tone: var(--leaf-dark);">Submitted</span><?= $rep['flagged'] ? ' <span class="tag warn">Flagged</span>' : '' ?>
                <?= $rep['reviewed_at'] ? ' <span class="tag ok">Reviewed by ' . ms_e($rep['reviewed_by']) . '</span>' : '' ?><?php endif; ?>
            <a href="/admin/assets?id=<?= (int) $rep['asset_id'] ?>">Open the gadget</a></p></div>
        <div class="fields">
            <div><span class="lab">Member</span><?= $who($rep) ?></div>
            <div><span class="lab">Due</span><?= ms_e(ms_date($rep['due_on'])) ?></div>
            <div><span class="lab">Submitted</span><?= $rep['submitted_at'] ? ms_e(ms_date($rep['submitted_at'], true)) : '—' ?></div>
            <div><span class="lab">Condition at handover</span><?= ms_e($rep['condition_at_issue']) ?></div>
        </div>
        <?php if ($rep['submitted_at'] !== null): ?>
            <div class="fields">
                <div><span class="lab">How often used</span><?= ms_e($rep['usage_level']) ?></div>
                <div><span class="lab">Condition now</span><?= ms_e($rep['condition_now']) ?></div>
                <div><span class="lab">Still needed</span><?= $rep['still_needed'] ? 'Yes' : 'No' ?></div>
                <div><span class="lab">Evidence</span><?= $rep['evidence_url'] ? '<a href="' . ms_e($rep['evidence_url']) . '" target="_blank" rel="noopener nofollow">' . ms_e(mb_strimwidth($rep['evidence_url'], 0, 60, '…')) . '</a>' : '—' ?></div>
            </div>
            <h3>Where and how it was used</h3>
            <p class="qtext"><?= nl2br(ms_e($rep['used_where'])) ?></p>
            <?php if (!empty($rep['notes'])): ?><h3>Notes</h3><p class="qtext"><?= nl2br(ms_e($rep['notes'])) ?></p><?php endif; ?>
            <?php if (!$rep['reviewed_at']): ?>
                <form method="post" action="<?= ms_e($self) ?>" class="ms-form">
                    <?= ms_csrf_field() ?><input type="hidden" name="id" value="<?= (int) $id ?>">
                    <p class="ms-meta">If it needs action (a repair, or taking the gadget back), do that on the gadget page, then mark this as reviewed.</p>
                    <div class="ms-actions"><button type="submit" class="btn-ok">Mark as reviewed</button></div>
                </form>
            <?php endif; ?>
        <?php else: ?>
            <p class="ms-meta">The member has been sent reminders. At 14 days overdue, support reviewers and owners get one alert. Follow up with the member, or take the gadget back when recalls are available.</p>
        <?php endif; ?>
    </section>
    <?php
    engage_footer();
    exit;
endif;

// ---------------------------------------------------------------- the list
$rows = $model->reportsList($tab);
?>
    <nav class="tabs" aria-label="Reports">
        <?php foreach ($tabs as $k => $label): ?><a class="tab<?= $tab === $k ? ' on' : '' ?>" href="<?= ms_e($self . '?tab=' . $k) ?>"><?= ms_e($label) ?></a><?php endforeach; ?>
    </nav>
    <section class="sect">
        <?php if (!$rows): ?><div class="empty-note"><?= $tab === 'attention' ? 'Nothing needs attention.' : 'No reports here.' ?></div><?php else: ?>
        <div class="ms-scroll"><table class="ms-table"><thead><tr><th>Gadget</th><th>Member</th><th>Quarter</th><th>Due</th><th>Status</th><th>Condition</th></tr></thead><tbody>
        <?php foreach ($rows as $r): ?>
            <tr class="<?= $r['overdue'] || ($r['flagged'] && !$r['reviewed_at']) ? 'wait' : '' ?>">
                <td><a href="<?= ms_e($self . '?id=' . (int) $r['id']) ?>"><?= ms_e($r['tag']) ?></a><small class="ms-waiting"><?= ms_e($r['make_model']) ?></small></td>
                <td><?= $who($r) ?></td>
                <td><?= ms_e($r['period']) ?></td>
                <td><?= ms_e(ms_date($r['due_on'])) ?></td>
                <td><?php if ($r['submitted_at'] === null): ?><?= $r['overdue'] ? '<span class="tag bad">Overdue</span>' : 'Not yet' ?>
                    <?php else: ?>Submitted<?= $r['flagged'] ? ' <span class="tag warn">Flagged</span>' : '' ?><?= $r['reviewed_at'] ? ' <span class="tag ok">Reviewed</span>' : '' ?><?php endif; ?></td>
                <td><?= ms_e($r['condition_now'] ?: '—') ?></td>
            </tr>
        <?php endforeach; ?></tbody></table></div>
        <?php endif; ?>
    </section>
    <section class="sect">
        <h3>Export to CSV</h3>
        <form method="get" action="/admin/asset-export" class="ms-form ms-filters">
            <select name="kind" aria-label="What to export">
                <option value="reports">Quarterly reports</option>
                <option value="loans">All loans</option>
                <option value="inventory">Inventory</option>
            </select>
            <select name="period" aria-label="Quarter (for reports)"><?php foreach (AssetModel::recentQuarters(8) as $qp): ?><option value="<?= ms_e($qp) ?>"><?= ms_e($qp) ?></option><?php endforeach; ?></select>
            <button type="submit" class="btn-neutral">Download</button>
        </form>
        <p class="ms-meta">For grant or affiliate reporting. It contains member names, serial numbers and costs, so keep the file private. Every download is recorded in the audit log.</p>
    </section>
<?php engage_footer(); ?>
