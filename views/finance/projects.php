<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../models/FinanceLedger.php';
require_once __DIR__ . '/../../models/ProjectApplicationModel.php';
require_once __DIR__ . '/../../includes/finance_view.php';
requireRole(['finance', 'owner', 'organizer']);
// Organisers open a project's metrics from here; money figures are for finance and owners.
$money = Auth::hasAnyRole(['finance', 'owner']);

$l = new FinanceLedger();
$h = fn($v) => htmlspecialchars((string) $v);
engage_header(['page' => 'project-ledger', 'action_html' => Auth::hasAnyRole(['organizer', 'owner']) ? '<a class="btn-ok" href="/finance/projects/applications/view">New application</a>' : '', 'title' => 'Projects', 'lead' => $money ? 'Budgets, money received and expenses, ready for audit.' : 'Targets and results for each project.',
    'wide' => true, 'back' => $money ? ['Finance queue', '/finance'] : ['Workspace', '/admin/dashboard']]);
echo finance_projects_nav('reports');

$projects = $l->projects();
$closures = new ProjectClosureModel();
$applications = new ProjectApplicationModel();
$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
if (!$projects) echo '<div class="empty-note">No reports yet. One is created when an application is approved.</div>';
else { ?>
<div class="lg-projects">
<?php foreach ($projects as $p): $t = $money ? $l->totals((int) $p['id']) : null;
    $state = finance_is_active($p, $today) ? 'Running' : ($today < $p['starts_on'] ? 'Upcoming' : 'Ended');
    $state = $closures->state((int) $p['id']) ?: $state; ?>
    <a class="lg-project" href="/finance/projects/view?id=<?= (int) $p['id'] ?><?= $money ? '' : '&amp;view=metrics' ?>">
        <span class="lg-state <?= strtolower($state) ?>"><?= $state ?></span>
        <strong class="lg-name"><?= $h($p['name']) ?></strong>
        <?php if (!$applications->forProject((int) $p['id'])): ?><span class="lg-flag">No application</span><?php endif; ?>
        <span class="lg-dates"><?= $h(finance_day($p['starts_on']) . ' to ' . finance_day($p['ends_on'])) ?></span>
        <?php if ($money): ?>
        <span class="lg-free"><b><?= finance_rupees($t['free']) ?></b> available</span>
        <span class="lg-figs">
            <?php foreach (['approved' => 'Approved', 'net' => 'Received', 'spent' => 'Spent'] as $k => $label): ?>
            <span><small><?= $label ?></small><?= finance_rupees($t[$k]) ?></span>
            <?php endforeach; ?>
        </span>
        <?php endif; ?>
    </a>
<?php endforeach; ?>
</div>
<?php } ?>

<?php engage_footer(); ?>
