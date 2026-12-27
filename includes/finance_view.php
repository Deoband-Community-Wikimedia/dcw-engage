<?php
/** What the project ledger pages and the workspace share. Styles: assets/css/ledger.css. */

function finance_rupees(int $paise): string { return ($paise < 0 ? '−' : '') . '₹' . number_format(abs($paise) / 100, 2); }

function finance_day(string $date): string { return date('j M Y', (int) strtotime($date)); }

/** "4 days left", "Ends today" or "Ended 3 days ago". */
function finance_days_left(string $endsOn, ?string $today = null): string
{
    $days = (int) (new DateTimeImmutable($today ?? 'today'))->diff(new DateTimeImmutable($endsOn))->format('%r%a');
    if ($days === 0) return 'Ends today';
    $n = abs($days) . (abs($days) === 1 ? ' day' : ' days');
    return $days > 0 ? "$n left" : "Ended $n ago";
}

/**
 * The balance panel of one project: what is available, and one bar showing where the approved money is.
 * $t = FinanceLedger::totals(). $actions is trusted HTML (links) for the strip underneath.
 * $title is shown as a link to $url when both are given.
 */
function finance_panel(array $p, array $t, string $actions, string $title = '', string $url = ''): void
{
    $h = fn($v) => htmlspecialchars((string) $v);
    $over = $t['in_hand'] < 0;
    $parts = [
        'spent' => ['Spent', $t['spent']],
        'bank'  => ['In the bank', max(0, $t['in_hand'])],
        'tds'   => ['TDS deducted', $t['tds']],
        'due'   => ['Not yet released', max(0, $t['to_receive'])],
    ];
    $whole = array_sum(array_column($parts, 1));
    ?>
    <section class="lg-panel">
        <div class="lg-top">
            <div class="lg-head">
                <?php if ($title !== ''): ?><h3><a href="<?= $h($url) ?>"><?= $h($title) ?></a></h3><?php endif; ?>
                <p><?= $h(finance_day($p['starts_on']) . ' to ' . finance_day($p['ends_on'])) ?> <span class="lg-days"><?= $h(finance_days_left($p['ends_on'])) ?></span></p>
            </div>
            <div class="lg-balance<?= $over ? ' is-over' : '' ?>">
                <strong><?= finance_rupees(abs($t['in_hand'])) ?></strong>
                <span><?= $over ? 'spent more than received' : 'available now' ?></span>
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
