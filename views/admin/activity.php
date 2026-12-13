<?php
/** Member Wikimedia activity for organisers (/admin/activity). Read-only, with CSV export. */
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../models/WikiActivityModel.php';

// Coordinators are left out until this page filters by their chapters.
requireRole(['membership_reviewer', 'organizer', 'owner']);

$rows   = (new WikiActivityModel())->overview();
$active = count(array_filter($rows, fn($r) => (int) $r['recent'] > 0));

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="member-activity-' . gmdate('Y-m-d') . '.csv"');
    // Stops spreadsheet programs running a cell that starts like a formula.
    $safe = fn($v) => preg_match('/^[=+\-@\t\r]/', (string) $v) ? "'" . $v : (string) $v;
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Member ID', 'Name', 'Username', 'Global edits', 'Last 30 days', 'Complete', 'Fetched (UTC)'], ',', '"', '');
    foreach ($rows as $r) {
        fputcsv($out, array_map($safe, [$r['member_id'], $r['full_name'], $r['username'], $r['global_edits'],
            $r['recent'], $r['complete'] ? 'yes' : 'no', $r['fetched_at']]), ',', '"', '');
    }
    exit;
}

engage_header(['page' => 'admin-activity', 'title' => 'Member activity', 'heading' => 'Member activity', 'wide' => true]);
?>
<section class="panel">
    <div class="panel-head">
        <h2><?= $active ?> of <?= count($rows) ?> members edited in the last 30 days</h2>
        <p>Active members with a verified Wikimedia username, updated nightly. Edit counts do not measure the value of someone's work.</p>
    </div>
    <p><a href="/admin/activity?export=csv">Download CSV</a></p>
    <div style="overflow-x:auto">
        <table style="width:100%">
            <thead><tr><th align="left">Member</th><th align="left">Username</th><th align="right">Global edits</th><th align="right">Last 30 days</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): ?>
                <tr>
                    <td><?= htmlspecialchars((string) $r['full_name']) ?></td>
                    <td><?= htmlspecialchars($r['username']) ?></td>
                    <td align="right"><?= number_format((int) $r['global_edits']) ?></td>
                    <td align="right"><?= number_format((int) $r['recent']) ?><?= $r['complete'] ? '' : ' (partial)' ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="4">Nothing fetched yet. Run cron/fetch_wiki_activity.php once.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
<?php engage_footer(); ?>
