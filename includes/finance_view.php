<?php
/** What the project ledger pages and the workspace share. Styles: assets/css/ledger.css. */

function finance_rupees(int $paise): string { return ($paise < 0 ? '−' : '') . '₹' . number_format(abs($paise) / 100, 2); }

function finance_day(string $date): string { return date('j M Y', (int) strtotime($date)); }

/** Today in India, where project dates are meant. The app itself runs on UTC. */
function finance_today(): string { return (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d'); }

/** Running today: started, and not past its end date. */
function finance_is_active(array $p, ?string $today = null): bool
{
    $today = $today ?? finance_today();
    return $p['starts_on'] <= $today && $today <= $p['ends_on'];
}

/** "Starts in 34 days", "4 days left", "Ends today" or "Ended 3 days ago". */
function finance_days_left(string $endsOn, ?string $today = null, ?string $startsOn = null): string
{
    $today = $today ?? finance_today();
    $to = fn(string $date) => (int) (new DateTimeImmutable($today))->diff(new DateTimeImmutable($date))->format('%r%a');
    $count = fn(int $n) => abs($n) . (abs($n) === 1 ? ' day' : ' days');
    if ($startsOn !== null && $startsOn > $today) return 'Starts in ' . $count($to($startsOn));
    $days = $to($endsOn);
    if ($days === 0) return 'Ends today';
    return $days > 0 ? $count($days) . ' left' : 'Ended ' . $count($days) . ' ago';
}

/** The balance panel of one project: what is available, and one bar showing where the approved money is. */
function finance_panel(array $p, array $t, string $actions, string $title = '', string $url = ''): void
{
    $h = fn($v) => htmlspecialchars((string) $v);
    $reserved = $t['reserved'] ?? 0;
    $free = $t['in_hand'] - $reserved;
    $over = $free < 0;
    $parts = [
        'spent' => ['Spent', $t['spent']],
        'held'  => ['Reserved', min($reserved, max(0, $t['in_hand']))],
        'bank'  => [$reserved ? 'Free in the bank' : 'In the bank', max(0, $free)],
        'tds'   => ['TDS deducted', $t['tds']],
        'due'   => ['Not yet released', max(0, $t['to_receive'])],
    ];
    $whole = array_sum(array_column($parts, 1));
    ?>
    <section class="lg-panel">
        <div class="lg-top">
            <div class="lg-head">
                <?php if ($title !== ''): ?><h3><a href="<?= $h($url) ?>"><?= $h($title) ?></a></h3><?php endif; ?>
                <p><?= $h(finance_day($p['starts_on']) . ' to ' . finance_day($p['ends_on'])) ?> <span class="lg-days"><?= $h(finance_days_left($p['ends_on'], null, $p['starts_on'])) ?></span></p>
            </div>
            <div class="lg-balance<?= $over ? ' is-over' : '' ?>">
                <strong><?= finance_rupees(abs($free)) ?></strong>
                <span><?= !$over ? 'available now' : ($t['in_hand'] < 0 ? 'spent more than received' : 'short of what is reserved') ?></span>
            </div>
            <?php if ($whole > 0): $x = 0; ?>
            <svg class="lg-bar" viewBox="0 0 1000 10" preserveAspectRatio="none" role="img" aria-label="Where the approved money is, listed below">
                <?php foreach ($parts as $key => [, $value]): $w = $value * 1000 / $whole; ?>
                <rect class="lg-<?= $key ?>" x="<?= round($x, 2) ?>" y="0" width="<?= round($w, 2) ?>" height="10"/>
                <?php $x += $w; endforeach; ?>
            </svg>
            <?php endif; ?>
            <dl class="lg-legend">
                <?php foreach ($parts as $key => [$label, $value]): ?>
                <div class="lg-<?= $key ?>"><dt><?= $label ?></dt><dd><?= finance_rupees($value) ?></dd></div>
                <?php endforeach; ?>
            </dl>
            <p class="lg-note">Approved <?= finance_rupees($t['approved']) ?>. Received after TDS <?= finance_rupees($t['net']) ?><?= $t['interest'] ? ', plus bank interest ' . finance_rupees($t['interest']) : '' ?>.</p>
        </div>
        <div class="lg-actions"><?= $actions ?></div>
    </section>
    <?php
}

/** The Finance and Metrics switch on a project report. Only someone who may open both sees it. */
function finance_report_tabs(int $id, string $current): string
{
    if (!Auth::hasAnyRole(['finance', 'owner']) || !Auth::hasAnyRole(['organizer', 'owner'])) return '';
    $out = '<nav class="tabs" aria-label="Report">';
    foreach (['finance' => 'Finance', 'metrics' => 'Metrics'] as $view => $label) {
        $out .= '<a class="tab' . ($view === $current ? ' on" aria-current="page' : '') . '" href="/finance/projects/view?id=' . $id . ($view === 'metrics' ? '&amp;view=metrics' : '') . '">' . $label . '</a>';
    }
    return $out . '</nav>';
}

/** The page head of a report: when it was approved, and the way to its application. */
function finance_report_head(?array $application): array
{
    if (!$application || $application['status'] !== 'Approved') return [];
    return [
        'lead' => $application['approved_on'] ? 'Approved on ' . finance_day($application['approved_on']) : 'Approval date not recorded',
        'action_html' => '<a class="btn-ghost" href="/finance/projects/applications/view?id=' . (int) $application['id'] . '">View application</a>',
    ];
}

/** One side of closing a project: its state, and the form to close it or (owners) reopen it. */
function finance_closure(string $part, ?array $closed, string $title, string $event, string $error = ''): void
{
    $h = fn($v) => htmlspecialchars((string) $v);
    if ($part === 'notice'): if (!$closed) return; ?>
<div class="alert success"><strong><?= $h($title) ?> closed.</strong> <?= $h($event . ' on ' . finance_day($closed['closed_on'])) ?>.
    <?php if ($closed['drive_url'] !== ''): ?><a href="<?= $h($closed['drive_url']) ?>" target="_blank" rel="noopener noreferrer">Open the document</a><?php endif; ?></div>
<?php else:
    // Finance may reopen the ledger; reopening the activity side stays with owners.
    $reopens = Auth::hasAnyRole($title === 'Finances' ? ['finance', 'owner'] : ['owner']); ?>
<section class="closing">
    <div class="closing-what"><strong><?= $h($title) ?> <?= $closed ? 'closed' : 'open' ?></strong>
        <small><?= $closed ? $h($event . ' on ' . finance_day($closed['closed_on'])) : $h('Close once ' . lcfirst($event) . '. This locks the tab.') ?></small></div>
    <?php if (!$closed): ?>
    <details<?= $error !== '' ? ' open' : '' ?>><summary class="btn-ghost sm">Close <?= $h(strtolower($title)) ?></summary>
    <form method="POST"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="close">
        <div class="row">
            <div class="field"><label><?= $h($event) ?> on<input type="date" name="closed_on" required></label></div>
            <div class="field"><label>Google Drive link (optional)<input type="url" name="drive_url"></label></div>
        </div>
        <button class="btn-ok">Close <?= $h(strtolower($title)) ?></button></form></details>
    <?php elseif ($reopens): ?>
    <details<?= $error !== '' ? ' open' : '' ?>><summary class="btn-ghost sm">Reopen</summary>
    <form method="POST"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="reopen">
        <div class="field"><label>Reason<input type="text" name="reason" required maxlength="500"></label></div>
        <button class="btn-ok">Reopen</button></form></details>
    <?php endif; ?>
</section>
<?php endif;
}

/** The two lists under Projects. */
function finance_projects_nav(string $current): string
{
    $out = '<nav class="jfilter" aria-label="Projects">';
    foreach (['reports' => ['Reports', '/finance/projects'], 'applications' => ['Applications', '/finance/projects/applications']] as $key => [$label, $href]) {
        $out .= '<a' . ($key === $current ? ' class="on" aria-current="page"' : '') . ' href="' . $href . '">' . $label . '</a>';
    }
    return $out . '</nav>';
}

/** Asks for the application of a report that has none: every report belongs to one. */
function finance_application_needed(int $project): string
{
    if (!Auth::hasAnyRole(['finance', 'organizer', 'owner'])) {
        return '<div class="alert">This project has no application yet. Ask an organiser or owner to create it.</div>';
    }
    return '<form method="POST" class="alert" action="/finance/projects/applications/view">' . CSRF::getInputField()
        . '<input type="hidden" name="action" value="from_project"><input type="hidden" name="project" value="' . $project . '">'
        . '<strong>This project has no application.</strong> It is filled in from the report for you to check. '
        . '<button class="btn-ok">Create the application</button></form>';
}

/** "3 Mar 2027", or "3 Mar 2027 to 5 Mar 2027" for an activity of several days. */
function finance_span(string $from, ?string $to): string
{
    return finance_day($from) . ($to !== null && $to !== $from ? ' to ' . finance_day($to) : '');
}
