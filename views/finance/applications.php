<?php
/** Project applications to WMF. */
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../includes/finance_view.php';
require_once __DIR__ . '/../../models/ProjectApplicationModel.php';
requireRole(['finance', 'owner', 'organizer']);

$h = fn($v) => htmlspecialchars((string) $v);
$applications = (new ProjectApplicationModel())->all();
engage_header(['page' => 'project-ledger', 'action_html' => Auth::hasAnyRole(['finance', 'organizer', 'owner']) ? '<a class="btn-ok" href="/finance/projects/applications/view">New application</a>' : '', 'title' => 'Projects', 'lead' => 'What DCW asks WMF to fund, and what was approved.', 'wide' => true, 'back' => ['Workspace', '/admin/dashboard']]);
echo finance_projects_nav('applications');
?>
<link rel="stylesheet" href="<?= $h(engage_asset('/assets/css/ledger.css')) ?>">
<?php if (!$applications): ?><div class="empty-note">No applications yet.</div><?php else: ?>
<div class="lg-projects">
<?php foreach ($applications as $a): ?>
    <a class="lg-project" href="/finance/projects/applications/view?id=<?= (int) $a['id'] ?>">
        <span class="lg-state"><?= $h($a['status']) ?></span>
        <strong class="lg-name"><?= $h($a['name']) ?></strong>
        <span class="lg-dates"><?= $h(finance_day($a['starts_on']) . ' to ' . finance_day($a['ends_on'])) ?></span>
        <?php if ($a['approved_on']): ?><span class="lg-dates">Approved on <?= $h(finance_day($a['approved_on'])) ?></span><?php endif; ?>
    </a>
<?php endforeach; ?>
</div>
<?php endif; ?>
<?php engage_footer(); ?>
