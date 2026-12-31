<?php
/** The Metrics tab of a project report, included by project.php. */
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../includes/finance_view.php';
require_once __DIR__ . '/../../models/FinanceLedger.php';
require_once __DIR__ . '/../../models/ProjectMetricsModel.php';
requireRole(['organizer', 'owner']);
require_once __DIR__ . '/../../models/ProjectApplicationModel.php';

$ledger = new FinanceLedger();
$m = new ProjectMetricsModel();
$applications = new ProjectApplicationModel();
$closures = new ProjectClosureModel();
$id = (int) ($_GET['id'] ?? 0);
$project = $ledger->project($id);
if (!$project) engage_error('That project does not exist.', 404);
$self = '/finance/projects/view?id=' . $id . '&view=metrics';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'close') {
            $closures->close($id, 'procedural', $_POST['closed_on'] ?? '', $_POST['drive_url'] ?? '', currentAdminIdentifier());
        } elseif ($action === 'reopen') {
            if (!Auth::hasAnyRole(['owner'])) engage_error('Only an owner can reopen a project.', 403);
            $closures->reopen($id, 'procedural', $_POST['reason'] ?? '', currentAdminIdentifier());
        } elseif ($action === 'results') {
            $applications->saveResults($id, (array) ($_POST['results'] ?? []));
            $_SESSION['metricflash'] = 'Saved.';
        } elseif ($action === 'save') {
            $m->save($id, (string) ($_POST['participants'] ?? ''), (string) ($_POST['organisers'] ?? ''), (array) ($_POST['targets'] ?? []), (string) ($_POST['leave_out'] ?? ''));
            $_SESSION['metricflash'] = 'Saved.';
        } elseif (in_array($action, ['start', 'resume', 'step'], true)) {
            set_time_limit(180);
            ignore_user_abort(true);
            if ($action === 'start') {
                $m->setPeriod($project, (string) ($_POST['from'] ?? ''), (string) ($_POST['to'] ?? ''));
                $m->start($project);
            }
            // Only the button starts a fetch; the follow-up requests carry on only while this is set.
            if ($action !== 'step' || !empty($_SESSION['metricrun'][$id])) {
                // Set before reading: if this request is cut off, opening the page again carries on.
                $_SESSION['metricrun'][$id] = true;
                $_SESSION['metricrun'][$id] = $m->step($project, 15) > 0;
            }
        }
        header('Location: ' . $self);
        exit;
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
    }
}

$h = fn($v) => htmlspecialchars((string) $v);
$report = $m->report($project);

if (isset($_GET['csv'])) {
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

$application = $applications->forProject($id);
engage_header(['title' => $project['name'], 'back' => ['All projects', '/finance/projects']] + finance_report_head($application));
if ($error) echo '<div class="alert error">' . $h($error) . '</div>';
if (!empty($_SESSION['metricflash'])) { echo '<div class="alert success">' . $h($_SESSION['metricflash']) . '</div>'; unset($_SESSION['metricflash']); }
echo finance_report_tabs($id, 'metrics');
if (!$application) echo finance_application_needed($id);
$closed = $closures->get($id, 'procedural');
if ($closures->state($id) === 'Completed') echo '<div class="alert success"><strong>Project completed.</strong></div>';
finance_closure('notice', $closed, 'Activity', 'Activity report approved');

$people = $m->people($id);
$targets = $m->targets($id);
$pending = $m->pending($id);
$fetched = array_filter(array_column($people, 'fetched_at'));
[$from, $to] = $m->period($project);
$unchecked = $m->unchecked($project);
$leftOut = ProjectMetricsModel::LEFT_OUT;
$list = fn(callable $in) => implode("\n", array_column(array_filter($people, fn($p) => $in((int) $p['is_organiser'])), 'username'));
$names = fn(int $role) => $list(fn($r) => $r % $leftOut === $role);
$read = array_filter($people, fn($p) => (int) $p['is_organiser'] < $leftOut);   // whose edits are fetched
$running = !$closed && $pending > 0 && !empty($_SESSION['metricrun'][$id]);
$form = fn(string $action) => CSRF::getInputField() . '<input type="hidden" name="action" value="' . $action . '">';
$card = function (string $key, string $label, string $note = '') use ($h, $report, $targets): string {
    $result = $report['metrics'][$key];
    $target = $targets[$key] ?? 0;
    return '<li class="pm-card"><span>' . $h($label) . '</span><p><b>' . number_format($result) . '</b>' . ($target ? ' of ' . number_format($target) : '') . '</p>'
        . ($target ? '<progress max="' . $target . '" value="' . min($result, $target) . '" aria-label="' . $h($label) . '"></progress>' : '')
        . ($note !== '' ? '<small>' . $h($note) . '</small>' : '') . '</li>';
};
$shown = array_filter(array_keys(ProjectMetricsModel::WIKIS), fn($k) => isset($targets[$k]) || $report['metrics'][$k]);
$field = fn(string $key, string $label) => '<label>' . $h($label) . '<input type="text" inputmode="numeric" name="targets[' . $key . ']" value="'
    . $h($error ? ($_POST['targets'][$key] ?? '') : ($targets[$key] ?? '')) . '"></label>';
?>
<?php if ($closed) echo '<fieldset class="locked" disabled>'; ?>
<?php if ($running): ?>
<div class="alert" role="status">Reading the wikis: <?= count($read) - $pending ?> of <?= count($read) ?> people done. Keep this page open.</div>
<form method="POST" id="metric-step"><?= $form('step') ?><div class="qactions"><button class="btn-ok">Continue</button></div></form>
<script nonce="<?= Csp::nonce() ?>">setTimeout(function () { document.getElementById('metric-step').submit(); }, 800);</script>
<?php else: ?>
<form method="POST" class="pm-bar"><?= $form('start') ?>
    <label>Count from<input type="date" name="from" required value="<?= $h($error ? ($_POST['from'] ?? $from) : $from) ?>"></label>
    <label>to<input type="date" name="to" required value="<?= $h($error ? ($_POST['to'] ?? $to) : $to) ?>"></label>
    <button class="btn-ok">Fetch from the wikis</button>
    <?php if ($report['pages']): ?><a class="btn-ghost" href="<?= $h($self) ?>&amp;csv=1">Page list (CSV)</a><?php endif; ?>
</form>
<p class="hint"><?= $fetched ? 'Last fetched ' . $h(finance_day(substr(max($fetched), 0, 10))) . '.' : ($people ? 'Nothing fetched yet.' : 'No usernames to look up yet: they come from members with a verified username, or from the names listed below.') ?> Members’ edits are checked automatically and contest entries are included. Reads English, Arabic, Hindi, Urdu and Kashmiri Wikipedia, Commons, Wikidata, and English and Urdu Wikiquote.<?= $unchecked ? ' ' . $unchecked . ($unchecked === 1 ? ' member has' : ' members have') . ' no verified username, so edits cannot be checked.' : '' ?></p>
<?php if ($fetched && $pending): ?>
<form method="POST" class="alert"><?= $form('resume') ?><strong><?= $pending ?> of <?= count($read) ?> people have not been read, so the figures below are too low.</strong>
    <button class="btn-ok">Read the remaining <?= $pending ?></button></form>
<?php endif; ?>
<?php endif; ?>

<?php $bad = array_filter($read, fn($p) => $p['error'] !== ''); if ($bad): ?>
<div class="alert error">The figures are incomplete for:<?php foreach ($bad as $p) echo '<br>' . $h($p['username'] . ': ' . $p['error']); ?></div>
<?php endif; ?>

<h2 class="sec-title">People</h2>
<ul class="pm-grid">
    <?= $card('participants', 'Participants', 'Editors, listed and left-out names, and attendees') ?>
    <?= $card('editors', 'Editors', $report['contestants'] ? $report['contestants'] . ' through contests' : '') ?>
    <?= $card('organisers', 'Organisers') ?>
</ul>
<?php if ($shown): ?>
<h2 class="sec-title">Content</h2>
<ul class="pm-grid">
    <?php foreach ($shown as $key) echo $card($key, ProjectMetricsModel::WIKIS[$key], match ($key) {
        'commons' => 'Files uploaded', 'translatewiki' => 'Entered by hand',
        default => number_format($report['wikis'][$key][0]) . ' created, ' . number_format($report['wikis'][$key][1]) . ' improved',
    }); ?>
</ul>
<?php endif; ?>

<?php if ($openTargets = $applications->openTargets($id)): ?>
<h2 class="sec-title">Other targets</h2>
<form method="POST" class="qcard"><?= $form('results') ?>
    <?php foreach ($openTargets as $t): ?>
    <div class="field"><label><?= $h($t['label']) ?> (target: <?= $h($t['target']) ?>)<textarea name="results[<?= (int) $t['id'] ?>]" rows="2" maxlength="1000"><?= $h($error ? ($_POST['results'][$t['id']] ?? $t['result']) : $t['result']) ?></textarea></label></div>
    <?php endforeach; ?>
    <div class="qactions"><button class="btn-ok">Save results</button></div>
</form>
<?php endif; ?>

<details class="fold"<?= $error ? ' open' : '' ?>><summary class="btn-ghost">Edit names and targets</summary>
<form method="POST" class="qcard"><?= $form('save') ?>
    <h3>Names</h3>
    <p class="hint">One username a line. Members who edit are counted already. List organisers and anyone else who took part.</p>
    <div class="row">
        <div class="field"><label for="organisers">Organisers</label><textarea id="organisers" name="organisers" rows="5"><?= $h($error ? ($_POST['organisers'] ?? '') : $names(1)) ?></textarea></div>
        <div class="field"><label for="participants">Other participants</label><textarea id="participants" name="participants" rows="5"><?= $h($error ? ($_POST['participants'] ?? '') : $names(0)) ?></textarea></div>
    </div>
    <div class="field"><label for="leave_out">Leave out of wiki reading</label><textarea id="leave_out" name="leave_out" rows="4"><?= $h($error ? ($_POST['leave_out'] ?? '') : $list(fn($r) => $r >= $leftOut)) ?></textarea>
        <span class="hint">Usernames whose edits are mostly unrelated to this project, one a line. They still count as participants, and their contest entries count. Fetch again after taking a name off.</span></div>
    <h3>Targets</h3>
    <div class="pm-targets">
        <?php foreach (ProjectMetricsModel::PEOPLE + ProjectMetricsModel::WIKIS as $key => $label) echo $field($key, $label); ?>
    </div>
    <h3>Counted by hand</h3>
    <div class="pm-targets">
        <?= $field('extra_participants', 'Attendees with no username') ?>
        <?= $field('manual_translatewiki', 'Translatewiki messages') ?>
    </div>
    <div class="qactions"><button class="btn-ok">Save</button></div>
</form></details>
<?php if ($closed) echo '</fieldset>';
finance_closure('controls', $closed, 'Activity', 'Activity report approved', $error); ?>
<?php engage_footer(); ?>
