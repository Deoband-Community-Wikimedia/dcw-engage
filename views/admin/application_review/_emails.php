<?php
/** Part of views/admin/application_review.php, moved out unchanged (#391): the emails a decision can send. */
// Same outcome email the form manager sends.
$notifyApplicant = function (array $row, string $status, string $note) {
    if (!in_array($status, ['Under Review', 'Accepted', 'Rejected'], true)) return;
    try {
        Mailer::sendStatusUpdate($row['email'], $row['applicant_name'], $status, $row['tracking_id'],
                                 $row['form_title'] ?: $row['form_type'], $note);
    } catch (Throwable $e) {
        app_log("Status email failed for application #{$row['id']}: " . $e->getMessage());
    }
};

// Scholarship letter for a decision: Accepted -> award letter, Rejected -> decline letter.
$sendLetter = function (array $row, string $status) use ($letters, $letterModel, $srcReplyTo, $srcName, $confModel, $confOn, $config): bool {
    $l = $letters[(int) $row['form_id']] ?? null;
    $kind = $status === 'Accepted' ? 'award' : 'decline';
    $ok = false;
    try {
        // The award letter carries the awardee's private confirmation link when the program uses confirmation.
        $confirmUrl = ($kind === 'award' && $confOn($row['form_id']))
            ? $confModel->urlFor((int) $row['id'], (string) $config['app']['url'])
            : '';
        $ok = $l && (bool) ApplicationMail::decisionLetter(
            $row['email'], $row['applicant_name'], $row['form_title'] ?: $row['form_type'],
            (string) $l[$kind . '_subject'], (string) $l[$kind . '_body'], $srcReplyTo, $srcName, $confirmUrl
        );
        if ($ok) $letterModel->markSent((int) $row['id']); else $letterModel->markFailed((int) $row['id']);
    } catch (Throwable $e) {
        app_log("Scholarship $kind letter failed for application #{$row['id']}: " . $e->getMessage());
        try { $letterModel->markFailed((int) $row['id']); } catch (Throwable $e2) { app_log_ignored('application_review.php:157', $e2);}
        $ok = false;
    }
    if ($ok) AuditLog::record('scholarship.letter_sent', Auth::id(), Auth::email(), 'Application #' . $row['id'],
        "$kind letter, letters v" . (int) ($l['version'] ?? 0));
    return $ok;
};

// Emails an awardee their private confirmation link (the first link, or a reminder).
$sendConfirmLink = function (array $row) use ($confModel, $confSettings, $srcReplyTo, $srcName, $config): bool {
    try {
        $s = $confSettings[(int) $row['form_id']] ?? [];
        $url = $confModel->urlFor((int) $row['id'], (string) $config['app']['url']);
        $ok = (bool) Mailer::sendConfirmReminder($row['email'], $row['applicant_name'], $row['form_title'] ?: $row['form_type'],
                                                 ist_label($s['deadline_at'] ?? null), $url, $srcReplyTo, $srcName);
        if ($ok) $confModel->markReminded((int) $row['id']);
        return $ok;
    } catch (Throwable $e) {
        app_log("Confirmation link email failed for application #{$row['id']}: " . $e->getMessage());
        return false;
    }
};

// "Needs information": emails the applicant what is needed plus their one-time link.
$emailSentBack = function (array $row, string $message, string $token): bool {
    try {
        return (bool) Mailer::sendSentBack($row['email'], $row['applicant_name'], $row['tracking_id'],
                                           $row['form_title'] ?: $row['form_type'], $message, $token);
    } catch (Throwable $e) {
        app_log("Send-back email failed for application #{$row['id']}: " . $e->getMessage());
        return false;
    }
};

// "Create a new link" on a Draft: emails the applicant the new one-time link, plus an optional note.
$emailResumeLink = function (array $row, string $message, string $token, string $original = ''): bool {
    try {
        return (bool) Mailer::sendResumeLink($row['email'], $row['applicant_name'], $row['tracking_id'],
                                             $row['form_title'] ?: $row['form_type'], $message, $token, $original);
    } catch (Throwable $e) {
        app_log("Resume-link email failed for application #{$row['id']}: " . $e->getMessage());
        return false;
    }
};
