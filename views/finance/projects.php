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
engage_header(['page' => 'project-ledger', 'action_html' => Auth::hasAnyRole(['finance', 'organizer', 'owner']) ? '<a class="btn-ok" href="/finance/projects/applications/view">New application</a>' : '', 'title' => 'Projects', 'lead' => $money ? 'Budgets, money received and expenses, ready for audit.' : 'Targets and results for each project.',
    'wide' => true, 'back' => $money ? ['Finance queue', '/finance'] : ['Workspace', '/admin/dashboard']]);
echo finance_projects_nav('reports');
if ($error) echo '<div class="alert error">' . $h($error) . '</div>';

$projects = $l->projects();
$closures = new ProjectClosureModel();
$applications = new ProjectApplicationModel();
$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
// Running and upcoming projects are cards at the top; ended ones are folded below, coloured by what they still hold.
$current = array_filter($projects, fn($p) => $p['ends_on'] >= $today);
$ended = array_filter($projects, fn($p) => $p['ends_on'] < $today);
usort($ended, fn($a, $b) => strcmp($b['ends_on'], $a['ends_on']));
$link = fn($p) => '/finance/projects/view?id=' . (int) $p['id'] . ($money ? '' : '&amp;view=metrics');
$flag = fn($p) => !isset($p['past_spent_paise']) && !$applications->forProject((int) $p['id']) ? '<span class="lg-flag">No application</span>' : '';
if (!$projects): ?>
<div class="empty-note">No reports yet. One is created when an application is approved.</div>
<?php elseif (!$current): ?>
<div class="empty-note">No project is running or coming up.</div>
<?php else: ?>
<div class="lg-projects">
<?php foreach ($current as $p): $t = $l->totals((int) $p['id']);
    $state = $closures->state((int) $p['id']) ?: ($today < $p['starts_on'] ? 'Upcoming' : 'Running'); ?>
    <a class="lg-project" href="<?= $link($p) ?>">
        <span class="lg-state <?= strtolower($state) ?>"><?= $state ?></span>
        <strong class="lg-name"><?= $h($p['name']) ?></strong>
        <?= $flag($p) ?>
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
<?php endif; ?>

<?php if ($ended): ?>
<details class="lg-past-all">
<summary><h2 class="sec-title">Past projects (<?= count($ended) ?>)</h2></summary>
<?php foreach ($ended as $p): $tone = ''; $status = 'Ended';
    $t = $l->totals((int) $p['id']);
    if ($money) {
        $left = $past->balance($p, $t);
        if ($left > 0) [$tone, $status] = ['held', finance_rupees($left) . ' underspent, on hold'];
        elseif ($left < 0) [$tone, $status] = ['over', finance_rupees(-$left) . ' overspent'];
        elseif ($t['spent'] > 0) [$tone, $status] = ['clear', 'All accounted for'];
    } ?>
<details class="lg-past <?= $tone ?>">
    <summary><span class="lg-dot"></span><strong><?= $h($p['name']) ?></strong><span class="lg-status"><?= $status ?></span></summary>
    <div class="lg-past-body">
        <p class="lg-dates"><?= $h(finance_day($p['starts_on']) . ' to ' . finance_day($p['ends_on'])) ?><?php $closed = $closures->state((int) $p['id']); if ($closed) echo ' · ' . $h($closed); ?></p>
        <?= $flag($p) ?>
        <?php if ($money): ?>
        <div class="kv">
            <div><span>Approved</span><strong><?= finance_rupees($t['approved']) ?></strong></div>
            <?php if ($t['tds']): ?><div><span>TDS</span><strong><?= finance_rupees($t['tds']) ?></strong></div><?php endif; ?>
            <?php if ($t['interest']): ?><div><span>Interest</span><strong><?= finance_rupees($t['interest']) ?></strong></div><?php endif; ?>
            <div><span>Spent</span><strong><?= finance_rupees($t['spent']) ?></strong></div>
            <?php if (!empty($p['returned_paise'])): ?><div><span>Returned</span><strong><?= finance_rupees((int) $p['returned_paise']) ?></strong></div><?php endif; ?>
        </div>
        <?php endif; ?>
        <a class="btn-ghost sm" href="<?= $link($p) ?>">Open project</a>
    </div>
</details>
<?php endforeach; ?>
</details>
<?php endif; ?>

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
        <div class="field"><label for="tds">TDS deducted (₹)</label><input type="text" inputmode="decimal" id="tds" name="tds" value="<?= $field('tds') ?>"></div>
        <div class="field"><label for="interest">Bank interest (₹)</label><input type="text" inputmode="decimal" id="interest" name="interest" value="<?= $field('interest') ?>"></div>
        <div class="field"><label for="carried_in">Of the spent, from earlier underspend (₹)</label><input type="text" inputmode="decimal" id="carried_in" name="carried_in" value="<?= $field('carried_in') ?>"></div>
        <div class="field"><label for="later_year">Of the spent, in the later year (₹)</label><input type="text" inputmode="decimal" id="later_year" name="later_year" value="<?= $field('later_year') ?>"></div>
    </div>
    <p class="hint">Total approved is before TDS, and total spent leaves TDS out. Staff and communications paid on 1 January belong to the year before. Leave an amount empty if there is none. The later year is for a project that crosses New Year; if empty, spending is shared by days.</p>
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
<p class="hint">* Estimated: includes a totals-only project that crosses years, shared out by days. Staff and communications paid on 1 January count in the year before.</p>
<?php endif; ?>

<?php engage_footer(); ?>
