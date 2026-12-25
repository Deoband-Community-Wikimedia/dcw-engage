<?php
/** The HTML that views/finance/contest_prize_receipt.php hands to mPDF. */
require_once __DIR__ . '/dates.php';
require_once __DIR__ . '/reimbursement_receipt_template.php';   // the shared logo

/** $data is a row from ContestRewardModel::paid(). */
function contest_prize_receipt_html(array $data, ?string $logo): string
{
    $h = fn($v) => htmlspecialchars((string) $v);
    $voucher = $data['prize_type'] === 'voucher';
    $missing = 'Not recorded';   // prizes paid before these details were kept
    $member = strncmp($data['member_id'], 'wm-', 3) !== 0;
    $amount = 'Rs. ' . number_format($data['amount_paise'] / 100, 2);
    $rows = fn(array $list) => implode('', array_map(fn($r) => '<tr><td class="label">' . $h($r[0]) . '</td><td>' . $h($r[1]) . '</td></tr>', $list));

    $winner = [['Name', $data['full_name']], ['Wikimedia or Engage name', $data['username']]];
    if ($member) $winner[] = ['Member ID', $data['member_id']];
    $prize = [['Contest', $data['contest']], ['Place', $data['label']]];
    $payment = $voucher
        ? [['Method', 'Gift voucher'], ['Voucher', $data['voucher_brand'] ?: $missing], ['Sent to', $data['email'] ?: $missing], ['Order reference', $data['reference']]]
        : [['Method', 'UPI'], ['UPI ID (masked)', $data['upi_masked'] ?: $missing], ['Bank reference ID', $data['reference']]];
    $payment[] = ['Paid by', $data['paid_by']];
    $payment[] = ['Paid on', ist_format($data['paid_at'], 'j F Y, H:i', $missing) . ' IST'];

    return '<html><head><style>
        body { font-family: sans-serif; color: #1e293b; font-size: 12px; }
        .header { border-bottom: 3px solid #106b9a; padding-bottom: 16px; margin-bottom: 24px; text-align: center; }
        .title { font-size: 20px; font-weight: 700; color: #106b9a; margin: 8px 0 6px; }
        .amount { background: #f0fdf4; border: 1px solid #bbf7d0; padding: 14px; text-align: center; font-size: 22px; font-weight: 700; color: #166534; }
        h2 { font-size: 12px; color: #106b9a; border-bottom: 1px solid #e2e8f0; padding-bottom: 4px; margin: 18px 0 8px; }
        table { width: 100%; border-collapse: collapse; } td { padding: 4px 0; vertical-align: top; } td.label { width: 170px; color: #64748b; }
        .footer { margin-top: 30px; padding-top: 14px; border-top: 1px solid #e2e8f0; color: #64748b; }
        </style></head><body>
        <div class="header">' . ($logo ? '<img src="' . $h($logo) . '" style="height:80px;">' : '<strong>DCW Engage</strong>')
        . '<div class="title">DCW Contest Prize Receipt</div><div>Receipt no. CP-' . (int) $data['id'] . '</div></div>
        <div class="amount">' . $amount . ($voucher ? ' voucher' : '') . '</div>
        <h2>Winner</h2><table>' . $rows($winner) . '</table>
        <h2>Prize</h2><table>' . $rows($prize) . '</table>
        <h2>Payment</h2><table>' . $rows($payment) . '</table>
        <div class="footer">Deoband Community Wikimedia, DCW Engage<br>Generated on '
        . $h((new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('j F Y, H:i')) . ' IST.</div></body></html>';
}
