<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/member_support_helpers.php';
require_once __DIR__ . '/../../models/AssetModel.php';

/**
 * DCW Engage - gadget CSV export (/admin/asset-export?kind=reports|loans|inventory&period=2027-Q1).
 * Staff only (support_reviewer or owner). The file holds member names, serial numbers and costs, so every
 * download is written to the audit log. Nothing is stored on the server: the CSV is built and streamed.
 * Cells that start with = + - or @ get a leading apostrophe, so a spreadsheet never runs them as a formula.
 */
requireRole(['support_reviewer', 'owner']);

$kind   = (string) ($_GET['kind'] ?? '');
$period = (string) ($_GET['period'] ?? '');
$data   = (new AssetModel())->exportRows($kind, $period);
if ($data === null) {
    ms_flash('error', 'Choose what to export, and a quarter for reports.');
    header('Location: /admin/asset-reports'); exit;
}

AuditLog::record('assets.export', Auth::id(), (string) Auth::email(), $kind . ($kind === 'reports' ? ' ' . $period : ''), count($data['rows']) . ' row(s)');

if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $data['filename'] . '"');
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');

$safe = function ($v): string {
    $v = (string) $v;
    return ($v !== '' && strpos("=+-@\t\r", $v[0]) !== false) ? "'" . $v : $v;
};
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");   // UTF-8 byte order mark, so Excel reads names correctly
fputcsv($out, $data['headers']);
foreach ($data['rows'] as $row) fputcsv($out, array_map($safe, $row));
fclose($out);
exit;
