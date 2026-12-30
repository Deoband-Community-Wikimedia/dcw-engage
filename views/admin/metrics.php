<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../includes/finance_view.php';
require_once __DIR__ . '/../../models/FinanceLedger.php';
require_once __DIR__ . '/../../models/ProjectMetricsModel.php';
requireRole(['organizer', 'owner']);

$projects = array_column((new FinanceLedger())->projects(), null, 'id');
$m = new ProjectMetricsModel();
$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
$id = (int) ($_POST['project'] ?? $_GET['project'] ?? 0);
if (!isset($projects[$id])) {
    // Open on the project that is running today, else the newest.
    $id = (int) array_key_first($projects);
    foreach ($projects as $pid => $p) if (finance_is_active($p, $today)) $id = (int) $pid;
}
$project = $projects[$id] ?? null;
$self = '/admin/metrics?project=' . $id;
$error = '';

if ($project && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'save') {
            $m->save($id, (string) ($_POST['participants'] ?? ''), (string) ($_POST['organisers'] ?? ''), (array) ($_POST['targets'] ?? []));
            $_SESSION['metricflash'] = 'Saved.';
        } elseif ($action === 'start' || $action === 'step') {
            set_time_limit(180);
            if ($action === 'start') $m->start($id);
            // Only the button starts a fetch; the follow-up requests carry on only while this is set.
            if ($action === 'start' || !empty($_SESSION['metricrun'][$id])) $_SESSION['metricrun'][$id] = $m->step($project) > 0;
        }
        header('Location: ' . $self);
        exit;
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    }
}

$h = fn($v) => htmlspecialchars((string) $v);
$report = $project ? $m->report($id) : null;

if ($project && isset($_GET['csv'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="project-' . $id . '-pages.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Wikimedia project', 'Site', 'Page', 'Created or improved'], ',', '"', '\\');
    foreach ($report['pages'] as [$family, $key, $created]) {
        [$host, $title] = explode('|', $key, 2);
        // A leading = + - @ would run as a formula in a spreadsheet.
        if (preg_match('/^[=+\-@]/', $title)) $title = "'" . $title;
        fputcsv($out, [ProjectMetricsModel::WIKIS[$family], $host, $title, $created ? 'Created' : 'Improved'], ',', '"', '\\');
    }
    exit;
}

engage_header(['title' => 'Project metrics', 'heading' => 'Project metrics', 'lead' => 'Targets and results for each project, read from the wikis when you ask.']);
if ($error) echo '<div class="alert error">' . $h($error) . '</div>';
if (!empty($_SESSION['metricflash'])) { echo '<div class="alert success">' . $h($_SESSION['metricflash']) . '</div>'; unset($_SESSION['metricflash']); }
if (!$project) { echo '<div class="empty-note">There is no project yet. Add one in the project ledger.</div>'; engage_footer(); exit; }

$people = $m->people($id);
$targets = $m->targets($id);
$pending = $m->pending($id);
$fetched = array_filter(array_column($people, 'fetched_at'));
$names = fn(int $organiser) => implode("\n", array_column(array_filter($people, fn($p) => (int) $p['is_organiser'] === $organiser), 'username'));
$running = $pending > 0 && !empty($_SESSION['metricrun'][$id]);
$form = fn(string $action) => CSRF::getInputField() . '<input type="hidden" name="project" value="' . $id . '"><input type="hidden" name="action" value="' . $action . '">';
?>
<p class="fund-projects">Project: <?php foreach ($projects as $pid => $p): ?>
    <a href="/admin/metrics?project=<?= (int) $pid ?>"<?= (int) $pid === $id ? ' aria-current="true"' : '' ?>><?= $h($p['name']) ?></a>
<?php endforeach; ?></p>

<?php if ($running): ?>
<div class="alert" role="status">Reading the wikis: <?= count($people) - $pending ?> of <?= count($people) ?> people done. Keep this page open.</div>
<form method="POST" id="metric-step"><?= $form('step') ?><div class="qactions"><button class="btn-ok">Continue</button></div></form>
<script nonce="<?= Csp::nonce() ?>">setTimeout(function () { document.getElementById('metric-step').submit(); }, 800);</script>
<?php elseif ($people): ?>
<form method="POST"><?= $form('start') ?><div class="qactions">
    <button class="btn-ok">Fetch from the wikis</button>
    <?php if ($report['pages']): ?><a class="btn-ghost" href="<?= $h($self) ?>&amp;csv=1">Download page list (CSV)</a><?php endif; ?>
</div></form>
<?php if ($fetched && $pending): ?><p class="hint"><strong><?= $pending ?> not fetched yet.</strong> Fetch again to include them.</p><?php endif; ?>
<p class="hint"><?= $fetched ? 'Last fetched ' . $h(finance_day(substr(max($fetched), 0, 10))) . '.' : 'Nothing fetched yet.' ?> Counts edits from <?= $h(finance_day($project['starts_on'])) ?> to <?= $h(finance_day($project['ends_on'])) ?>. A long list can take some minutes.</p>
<?php endif; ?>

<?php $bad = array_filter($people, fn($p) => $p['error'] !== ''); if ($bad): ?>
<div class="alert error">The figures are incomplete for:<?php foreach ($bad as $p) echo '<br>' . $h($p['username'] . ': ' . $p['error']); ?></div>
<?php endif; ?>

<h2 class="sec-title">Results</h2>
<div class="tbl-wrap"><table class="tbl"><tr><th>Metric</th><th class="num">Target</th><th class="num">Result</th><th class="num">Created</th><th class="num">Improved</th></tr>
<?php foreach (ProjectMetricsModel::PEOPLE + ProjectMetricsModel::WIKIS as $key => $label):
    $wiki = $report['wikis'][$key] ?? null;
    if ($wiki && !isset($targets[$key]) && !array_sum($wiki)) continue;   // nothing aimed at, nothing done ?>
<tr><td><?= $h($label) ?></td><td class="num"><?= isset($targets[$key]) ? number_format($targets[$key]) : '–' ?></td><td class="num"><strong><?= number_format($report['metrics'][$key]) ?></strong></td>
    <td class="num"><?= $wiki ? number_format($wiki[0]) : '' ?></td><td class="num"><?= $wiki ? number_format($wiki[1]) : '' ?></td></tr>
<?php endforeach; ?></table></div>

<details class="fold"<?= !$people || $error ? ' open' : '' ?>><summary class="btn-ghost">People and targets</summary>
<form method="POST" class="qcard"><?= $form('save') ?>
    <div class="row">
        <div class="field"><label for="organisers">Organisers’ usernames, one a line</label><textarea id="organisers" name="organisers" rows="8"><?= $h($error ? ($_POST['organisers'] ?? '') : $names(1)) ?></textarea></div>
        <div class="field"><label for="participants">Other participants’ usernames, one a line</label><textarea id="participants" name="participants" rows="8"><?= $h($error ? ($_POST['participants'] ?? '') : $names(0)) ?></textarea></div>
    </div>
    <p class="hint">Organisers count as participants too. Leave a target blank if the plan has none.</p>
    <div class="fund-grid">
        <?php foreach (ProjectMetricsModel::PEOPLE + ['extra_participants' => 'Participants without a username'] + ProjectMetricsModel::WIKIS as $key => $label): ?>
        <div class="field"><label for="t-<?= $key ?>"><?= $h($key === 'extra_participants' ? $label : $label . ' target') ?></label><input type="text" inputmode="numeric" id="t-<?= $key ?>" name="targets[<?= $key ?>]" value="<?= $h($error ? ($_POST['targets'][$key] ?? '') : ($targets[$key] ?? '')) ?>"></div>
        <?php endforeach; ?>
    </div>
    <div class="qactions"><button class="btn-ok">Save</button></div>
</form></details>
<?php engage_footer(); ?>
