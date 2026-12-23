<?php
/** Aggregate application counts per program. Counts only: no names, emails or answers. */
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../models/FormModel.php';
require_once __DIR__ . '/../../models/FeedbackModel.php';
require_once __DIR__ . '/../../models/ApplicationStatsModel.php';

Auth::requireLogin();
if (!Auth::hasAnyRole(['organizer', 'owner'])) {
    engage_forbidden('Application stats are limited to organizers and owners.');
}

// The same programs as Application review: no membership or feedback forms, and only ones this person may open.
$forms = array_filter(
    (new FormModel())->getAllForms(),
    fn($f) => !FormModel::isMembershipType($f['form_type'])
           && !FeedbackModel::isFeedbackRow($f)
           && FormModel::userCanOpen($f)
);
$counts = (new ApplicationStatsModel(DB::getInstance()->getConnection()))->countsByForm();

$columns = ['applied' => 'Applied', 'waiting' => 'Waiting', 'awaiting' => 'Awaiting applicant', 'accepted' => 'Accepted',
            'rejected' => 'Rejected', 'discarded' => 'Discarded', 'unsubmitted' => 'Never submitted'];
$totals = array_fill_keys(array_keys($columns), 0);
$rows = [];
foreach ($forms as $f) {
    $c = $counts[(int) $f['id']] ?? null;
    if ($c === null) continue;
    $schema = $f['schema_json'] ?? [];
    if (is_string($schema)) $schema = json_decode($schema, true) ?: [];
    $rows[] = ['title' => ($schema['title'] ?? '') ?: $f['form_type'], 'counts' => $c];
    foreach ($totals as $key => $n) $totals[$key] = $n + $c[$key];
}
usort($rows, fn($a, $b) => $b['counts']['applied'] <=> $a['counts']['applied']);
$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

engage_header([
    'page'    => 'stats',
    'title'   => 'Application stats',
    'heading' => 'Application stats',
    'kicker'  => 'Organizer workspace',
    'lead'    => 'Totals for each program. They stay after personal data is scrubbed.',
    'wide'    => true,
    'crumbs'  => [['Workspace', '/admin/dashboard'], ['Application stats']],
]);
?>
<section class="fcard wide">
    <h2 class="ctitle">By program</h2>
    <p class="intro">Applied leaves out drafts that were never submitted. Deleting a form removes its numbers.</p>
    <?php if (!$rows): ?>
        <div class="empty-note">No applications yet.</div>
    <?php else: ?>
        <div class="tbl-wrap">
            <table class="tbl">
                <thead><tr><th>Program</th>
                    <?php foreach ($columns as $label): ?><th><?= $h($label) ?></th><?php endforeach; ?></tr></thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr><td><?= $h($row['title']) ?></td>
                        <?php foreach (array_keys($columns) as $key): ?><td><?= (int) $row['counts'][$key] ?></td><?php endforeach; ?></tr>
                <?php endforeach; ?>
                    <tr><td><strong>All programs</strong></td>
                        <?php foreach ($totals as $n): ?><td><strong><?= (int) $n ?></strong></td><?php endforeach; ?></tr>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
<?php engage_footer(); ?>
