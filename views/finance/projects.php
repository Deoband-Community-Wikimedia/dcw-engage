<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../models/FinanceLedger.php';
require_once __DIR__ . '/../../models/ProjectApplicationModel.php';
require_once __DIR__ . '/../../includes/finance_view.php';
require_once __DIR__ . '/../../models/PastProjects.php';
requireRole(['finance', 'owner', 'organizer']);
// Organisers open a project's metrics from here; money figures are for finance and owners.
$money = Auth::hasAnyRole(['finance', 'owner']);

$l = new FinanceLedger();
$h = fn($v) => htmlspecialchars((string) $v);
$past = new PastProjects();
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    if (!$money) engage_error('Only finance and owners can add a past project.', 403);
    try {
        if (CSRF::consumeSubmitToken($_POST['submit_token'] ?? '')) $past->save(0, $_POST, currentAdminIdentifier());
        header('Location: /finance/projects');
        exit;
    } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
}
engage_header(['page' => 'project-ledger', 'action_html' => Auth::hasAnyRole(['organizer', 'owner']) ? '<a class="btn-ok" href="/finance/projects/applications/view">New application</a>' : '', 'title' => 'Projects', 'lead' => $money ? 'Budgets, money received and expenses, ready for audit.' : 'Targets and results for each project.',
    'wide' => true, 'back' => $money ? ['Finance queue', '/finance'] : ['Workspace', '/admin/dashboard']]);
echo finance_projects_nav('reports');
if ($error) echo '<div class="alert error">' . $h($error) . '</div>';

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
        <?php $isPast = isset($p['past_spent_paise']); ?>
        <?php if (!$isPast && !$applications->forProject((int) $p['id'])): ?><span class="lg-flag">No application</span><?php endif; ?>
        <span class="lg-dates"><?= $h(finance_day($p['starts_on']) . ' to ' . finance_day($p['ends_on'])) ?></span>
        <?php if ($money && $isPast): ?>
        <span class="lg-figs">
            <span><small>Approved</small><?= finance_rupees($t['approved']) ?></span>
            <?php if ($t['interest']): ?><span><small>Interest</small><?= finance_rupees($t['interest']) ?></span><?php endif; ?>
            <span><small>Spent</small><?= finance_rupees($t['spent']) ?></span>
            <span><small>Returned</small><?= finance_rupees((int) $p['returned_paise']) ?></span>
        </span>
        <?php elseif ($money): ?>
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

<?php if ($money):
    $field = fn(string $k) => $h($error !== '' ? ($_POST[$k] ?? '') : ''); ?>
<details class="fold"<?= $error !== '' ? ' open' : '' ?>><summary class="btn-ghost">Add a past project (totals only)</summary>
<form method="POST" class="qcard"><?= CSRF::getInputField() ?><?= CSRF::getSubmitField() ?>
    <div class="field"><label for="name">Project name</label><input type="text" id="name" name="name" required maxlength="200" value="<?= $field('name') ?>"></div>
    <div class="row">
        <div class="field"><label for="starts_on">Start date</label><input type="date" id="starts_on" name="starts_on" required value="<?= $field('starts_on') ?>"></div>
        <div class="field"><label for="ends_on">End date</label><input type="date" id="ends_on" name="ends_on" required value="<?= $field('ends_on') ?>"></div>
    </div>
    <div class="row">
        <div class="field"><label for="approved">Total approved (₹)</label><input type="text" inputmode="decimal" id="approved" name="approved" required value="<?= $field('approved') ?>"></div>
        <div class="field"><label for="spent">Total spent (₹)</label><input type="text" inputmode="decimal" id="spent" name="spent" required value="<?= $field('spent') ?>"></div>
        <div class="field"><label for="returned">Returned to IIIT-H (₹)</label><input type="text" inputmode="decimal" id="returned" name="returned" value="<?= $field('returned') ?>"></div>
    </div>
    <div class="row">
        <div class="field"><label for="interest">Bank interest (₹)</label><input type="text" inputmode="decimal" id="interest" name="interest" value="<?= $field('interest') ?>"></div>
        <div class="field"><label for="carried_in">Of the spent, from earlier underspend (₹)</label><input type="text" inputmode="decimal" id="carried_in" name="carried_in" value="<?= $field('carried_in') ?>"></div>
        <div class="field"><label for="later_year">Of the spent, in the later year (₹)</label><input type="text" inputmode="decimal" id="later_year" name="later_year" value="<?= $field('later_year') ?>"></div>
    </div>
    <p class="hint">Leave an amount empty if there is none. The later year is for a project that crosses New Year; if empty, spending is shared by days.</p>
    <div class="qactions"><button class="btn-ok">Add past project</button></div>
</form></details>

<?php if ($held = $past->underspendHeld($l)): ?>
<div class="kv"><div><span>Underspend from past projects not yet used</span><strong><?= finance_rupees($held) ?></strong></div></div>
<?php endif; ?>

<h2 class="sec-title">Spending by year</h2>
<?php $years = $past->spendingByYear(); ?>
<?php if (!$years): ?><div class="empty-note">Nothing spent yet.</div><?php else: ?>
<div class="tbl-wrap"><table class="tbl"><tr><th>Year (January to December)</th><th class="num">Spent</th></tr>
<?php foreach ($years as $year => $y): ?><tr><td><?= $h($year) . ($y['estimated'] ? ' *' : '') ?></td><td class="num"><?= finance_rupees($y['spent']) ?></td></tr><?php endforeach; ?>
</table></div>
<?php endif; ?>
<p class="hint">* Estimated: includes a totals-only project that crosses years, shared out by days.</p>
<?php endif; ?>

<?php engage_footer(); ?>
