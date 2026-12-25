<?php
/** /finance/contest-prizes/receipt/{id}: PDF record of a paid contest prize, made on demand and never stored. */
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/contest_prize_receipt_template.php';
require_once __DIR__ . '/../../models/ContestRewardModel.php';
requireRole(['finance', 'owner']);

global $contestReceiptId;
$data = (new ContestRewardModel())->paid((int) $contestReceiptId)[0] ?? null;
if (!$data) engage_error('No paid prize found with that ID. A receipt exists only once a prize is marked sent.', 404);

require_once __DIR__ . '/../../vendor/autoload.php';

try {
    $mpdf = new \Mpdf\Mpdf(['format' => 'A4', 'margin_top' => 20, 'margin_bottom' => 15, 'margin_left' => 20, 'margin_right' => 20]);
    $mpdf->WriteHTML(contest_prize_receipt_html($data, reimbursement_receipt_logo_data_uri()));
    $mpdf->Output('DCW-Contest-Prize-CP-' . (int) $data['id'] . '.pdf', \Mpdf\Output\Destination::DOWNLOAD);
} catch (\Throwable $e) {
    app_log('Contest prize receipt failed for winner ' . (int) $data['id'] . ': ' . $e->getMessage());
    engage_error('Something went wrong generating the receipt. This has been logged.', 500);
}
