<?php
/** Files for the CA and for WMF, built from FinanceLedger. */
require_once __DIR__ . '/../models/FinanceLedger.php';

/** CSV text. A cell a spreadsheet would run as a formula is prefixed with an apostrophe. */
function finance_csv(array $rows): string
{
    $h = fopen('php://temp', 'r+');
    fwrite($h, "\xEF\xBB\xBF");   // so Excel reads ₹ and Urdu correctly
    foreach ($rows as $row) {
        fputcsv($h, array_map(function ($v) {
            $v = (string) $v;
            return preg_match('/^[=+\-@\t\r]/', $v) && !is_numeric($v) ? "'" . $v : $v;
        }, $row), ',', '"', '');
    }
    rewind($h);
    return (string) stream_get_contents($h);
}

/** The columns of the WMF Rapid Fund expense sheet. Voided entries are left out. */
function finance_wmf_csv(FinanceLedger $l, int $project): string
{
    $m = fn($p) => FinanceLedger::money((int) $p);
    $rows = [['Date', 'Expense type', 'Description', 'Location of purchase', 'Number of Units', 'Unit Price (Local)', 'Unit Price (USD)',
        'Expense Total (Local)', 'Expense Total (USD)', 'Vendor', 'Receipt number', 'Receipt status']];
    foreach ($l->expenses($project) as $e) {
        if ($e['voided_at']) continue;
        $rate = (float) $e['inr_per_usd'];
        $rows[] = [date('n/j/Y', strtotime($e['spent_on'])), $e['category'], $e['description'], $e['location'], (float) $e['units'], $m($e['unit_paise']),
            $m(round($e['unit_paise'] / $rate)), $m($e['total_paise']), $m(round($e['total_paise'] / $rate)), $e['vendor'], $e['receipt_no'], $e['receipt_status']];
    }
    return finance_csv($rows);
}

/** Everything an auditor needs, as name => CSV text. */
function finance_ca_sheets(FinanceLedger $l, int $project): array
{
    $m = fn($p) => FinanceLedger::money((int) $p);
    $p = $l->project($project);
    $comp = FinanceLedger::COMPONENTS;
    $categories = array_column($l->categories(), 'name', 'id');

    $ledger = [['Serial number', 'Date', 'Category', 'Component', 'Description', 'Location', 'Units', 'Unit price INR', 'Total INR', 'INR per USD', 'Total USD',
        'Vendor', 'Payment mode', 'Transaction ref', 'Receipt number', 'Receipt status', 'Receipt file', 'Entered by', 'Entered at', 'Voided at', 'Voided by', 'Void reason']];
    foreach ($l->expenses($project) as $e) {
        $ledger[] = [FinanceLedger::voucher($e), $e['spent_on'], $e['category'], $comp[$e['component']], $e['description'], $e['location'], (float) $e['units'],
            $m($e['unit_paise']), $m($e['total_paise']), (float) $e['inr_per_usd'], $m(round($e['total_paise'] / (float) $e['inr_per_usd'])), $e['vendor'],
            $e['payment_mode'], $e['txn_ref'], $e['receipt_no'], $e['receipt_status'],
            $e['receipt_file'] === '' ? '' : 'receipts/' . FinanceLedger::voucher($e) . '.' . pathinfo($e['receipt_file'], PATHINFO_EXTENSION),
            $e['created_by'], $e['created_at'], $e['voided_at'], $e['voided_by'], $e['void_reason']];
    }

    $summary = [['Category', 'Component', 'Approved before TDS', 'TDS', 'Reallocated', 'Budget after TDS', 'Spent', 'Reserved', 'Remaining']];
    $sum = [0, 0, 0, 0, 0, 0, 0];
    $names = [];
    foreach ($l->budget($project) as $b) {
        $values = [(int) $b['value'], FinanceLedger::budgetTds((int) $b['value'], $b['component']), $b['moved'], $b['revised'], $b['spent'], $b['reserved'], $b['remaining']];
        $summary[] = [$b['category'], $comp[$b['component']], ...array_map($m, $values)];
        foreach ($values as $i => $v) $sum[$i] += $v;
        $names[(int) $b['id']] = $b['category'] . ' (' . $comp[$b['component']] . ')';
    }
    $summary[] = ['Total', '', ...array_map($m, $sum)];

    $tds = [['Date', 'Component', 'Gross', 'TDS', 'Net received', 'Bank ref', 'Attachment', 'Voided at', 'Void reason']];
    $moves = [];
    foreach ($l->releases($project) as $r) {
        $file = $r['attachment'] === '' ? '' : 'attachments/release-' . $r['id'] . '.' . pathinfo($r['attachment'], PATHINFO_EXTENSION);
        $interest = $r['component'] === 'interest';
        if (!$interest) $tds[] = [$r['released_on'], $comp[$r['component']], $m($r['gross_paise']), $m($r['tds_paise']), $m($r['net_paise']), $r['bank_ref'], $file, $r['voided_at'], $r['void_reason']];
        if (!$r['voided_at']) $moves[] = [$r['released_on'], 0, ($interest ? 'Bank interest ' : 'Release ') . $r['bank_ref'], (int) $r['net_paise']];
    }
    foreach ($l->expenses($project) as $e) {
        if (!$e['voided_at']) $moves[] = [$e['spent_on'], 1, FinanceLedger::voucher($e) . ' ' . $e['description'], -(int) $e['total_paise']];
    }
    usort($moves, fn($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
    $statement = [['Date', 'Entry', 'Money in', 'Money out', 'Balance']];
    $balance = 0;
    foreach ($moves as [$date, , $label, $amount]) {
        $balance += $amount;
        $statement[] = [$date, $label, $amount > 0 ? $m($amount) : '', $amount < 0 ? $m(-$amount) : '', $m($balance)];
    }

    $history = [['Type', 'When', 'From', 'To', 'Amount', 'Reason', 'By', 'Attachment']];
    $file = fn($kind, $x) => $x['attachment'] === '' ? '' : "attachments/$kind-{$x['id']}." . pathinfo($x['attachment'], PATHINFO_EXTENSION);
    foreach ($l->dateChanges($project) as $d) {
        $history[] = ['End date changed', $d['created_at'], $d['old_end'], $d['new_end'], '', $d['reason'], $d['created_by'], $file('extension', $d)];
    }
    foreach ($l->moves($project) as $x) {
        $history[] = ['Budget reallocated', $x['moved_on'], $names[(int) $x['from_line']] ?? '', $names[(int) $x['to_line']] ?? '', $m($x['amount_paise']),
            $x['reason'], $x['created_by'], $file('reallocation', $x)];
    }

    $about = [['Project', $p['name']], ['WMF project ID', $p['wmf_ref']], ['IIIT-H reference', $p['iiith_ref']], ['Start', $p['starts_on']],
        ['Original end', $p['original_ends_on']], ['Current end', $p['ends_on']], ['Drive folder', $l->project($project)['drive_url']], ['Total approved', $m($l->totals($project)['approved'])], ['Bank interest', $m($l->totals($project)['interest'])]];

    return ['project.csv' => finance_csv($about), 'expense-ledger.csv' => finance_csv($ledger), 'category-summary.csv' => finance_csv($summary),
        'tds-register.csv' => finance_csv($tds), 'fund-statement.csv' => finance_csv($statement), 'budget-and-date-history.csv' => finance_csv($history),
        'categories.csv' => finance_csv(array_merge([['Category']], array_map(fn($n) => [$n], array_values($categories))))];
}

/** Writes the CA pack to $zipPath. A file that is missing from disk is listed in missing-files.txt. */
function finance_ca_zip(FinanceLedger $l, int $project, string $fileDir, string $zipPath): void
{
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Could not create the ZIP file.');
    foreach (finance_ca_sheets($l, $project) as $name => $text) $zip->addFromString($name, $text);

    $missing = [];
    $add = function (string $stored, string $as) use ($zip, $fileDir, &$missing) {
        if ($stored === '') return;
        $full = $fileDir . basename($stored);
        $as .= '.' . pathinfo($stored, PATHINFO_EXTENSION);
        if (is_file($full)) $zip->addFile($full, $as); else $missing[] = $as;
    };
    foreach ($l->expenses($project) as $e) $add($e['receipt_file'], 'receipts/' . FinanceLedger::voucher($e));
    foreach ($l->releases($project) as $r) $add($r['attachment'], 'attachments/release-' . $r['id']);
    foreach ($l->dateChanges($project) as $d) $add($d['attachment'], 'attachments/extension-' . $d['id']);
    foreach ($l->moves($project) as $x) $add($x['attachment'], 'attachments/reallocation-' . $x['id']);
    if ($missing) $zip->addFromString('missing-files.txt', implode("\n", $missing) . "\n");
    $zip->close();
}
