<?php
/**
 * Part of views/admin/application_review.php, moved out unchanged (#391): the award confirmation CSV.
 * Required from there, so it shares that page's variables. Not a route of its own.
 */
// ---------------------------------------------------------------------------
// CSV of one program's awardees and their confirmation answers (organizers and owners only, like this page).
// Must run before any output. Only accepted applications are listed. Names and answers are typed by people, so
// a cell that starts with = + - @ is prefixed with an apostrophe to stop a spreadsheet running it as a formula.
// ---------------------------------------------------------------------------
if (!$id && isset($_GET['export_confirm'])) {
    $ef = (int) $_GET['export_confirm'];
    if (!isset($allowed[$ef])) { engage_error('Program not found.', 404); }

    $safe = function ($v) {
        $v = (string) $v;
        return ($v !== '' && strpos("=+-@\t\r", $v[0]) !== false) ? "'" . $v : $v;
    };
    $awardees = $model->getAcceptedForForm($ef);            // already in name order, no form_data
    $confRows = $confModel->forForm($ef);                   // this program's confirmation rows, answers included
    foreach ($awardees as $r) $confCache[(int) $r['id']] = $confRows[(int) $r['id']] ?? null;

    // Columns: the fixed ones, then every question asked (current questions first, then any older ones answered).
    $labels = [];
    try {
        foreach (AwardConfirmationModel::parseFields((string) ($confSettings[$ef]['fields_text'] ?? '')) as $f) $labels[$f['label']] = true;
    } catch (Throwable $e) { app_log_ignored('application_review.php:644', $e);}
    $perApp = [];
    foreach ($awardees as $r) {
        $blob = AwardConfirmationModel::decrypt($confRows[(int) $r['id']]['answers_enc'] ?? '');
        $map = [];
        foreach ($blob['answers'] as $a) {
            $map[(string) ($a['label'] ?? '')] = (string) ($a['value'] ?? '');
            $labels[(string) ($a['label'] ?? '')] = true;
        }
        $perApp[(int) $r['id']] = ['map' => $map, 'reason' => $blob['reason']];
    }
    $labels = array_keys($labels);

    $slug = preg_replace('/[^a-zA-Z0-9]+/', '_', (string) ($allForms[array_search($ef, array_column($allForms, 'id'))]['form_type'] ?? 'program'));
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $slug . '_award_confirmations.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");   // so Excel reads the UTF-8 names correctly
    fputcsv($out, array_merge(['Name', 'Email', 'Tracking ID', 'Response', 'Responded (IST)', 'Reminders sent', 'Reason for declining'], array_map($safe, $labels)));
    foreach ($awardees as $r) {
        $c = $confRows[(int) $r['id']] ?? null;
        $state = $confState($r);
        $row = [$safe($r['applicant_name']), $safe($r['email']), $safe($r['tracking_id']),
                ['confirmed' => 'Confirmed', 'declined' => 'Declined', 'awaiting' => 'Awaiting', 'overdue' => 'Overdue', 'none' => 'Not asked yet'][$state],
                $c && !empty($c['responded_at']) ? ist_label($c['responded_at']) : '',
                (int) ($c['reminder_count'] ?? 0), $safe($perApp[(int) $r['id']]['reason'])];
        foreach ($labels as $label) $row[] = $safe($perApp[(int) $r['id']]['map'][$label] ?? '');
        fputcsv($out, $row);
    }
    fclose($out);
    AuditLog::record('award.confirmations_exported', Auth::id(), Auth::email(), 'Form #' . $ef);
    exit;
}
