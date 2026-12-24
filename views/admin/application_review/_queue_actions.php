<?php
/**
 * Part of views/admin/application_review.php, moved out unchanged (#391): saved filters and bulk actions.
 * Required from there, so it shares that page's variables. Not a route of its own.
 */
// ---------------------------------------------------------------------------
// Bulk action from the queue. Every application is re-loaded and re-checked,
// so editing the request can never reach a form outside the allowed list, and
// anything not in the right state is skipped instead of failing the whole batch.
// ---------------------------------------------------------------------------
// Saved filters. What is saved comes from this page's own address, which the form posts back to.
if (!$id && $_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['save_filter', 'delete_filter'], true)) {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    $done = 'deleted';
    if ($_POST['action'] === 'save_filter') {
        $done = 'saved';
        $error = (string) $filterModel->save((int) Auth::id(), (string) ($_POST['filter_name'] ?? ''), $_GET);
    } else {
        $filterModel->delete((int) Auth::id(), (int) ($_POST['filter_id'] ?? 0));
    }
    if ($error === '') {
        $keep = ReviewFilterModel::queryFrom($_GET);
        header('Location: /admin/application-review?' . ($keep !== '' ? $keep . '&' : '') . 'filter=' . $done);
        exit;
    }
}

if (!$id && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'bulk') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);

    $bulkAct = (string) ($_POST['bulk_action'] ?? '');
    $isResend = $bulkAct === 'resend_letter';
    $isRemind = $bulkAct === 'remind_confirm';   // email the awardee's confirmation link again (or for the first time)
    $isDecl = $bulkAct === 'mark_declined';      // record a decline that arrived by email or phone (nothing is sent)
    $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])))));
    $note = trim((string) ($_POST['note'] ?? ''));

    if (!isset(APP_ACTIONS[$bulkAct]) && !$isResend && !$isRemind && !$isDecl) {
        $error = 'Choose an action to apply.';
    } elseif (!$ids) {
        $error = 'Tick at least one application first.';
    } elseif (count($ids) > BULK_MAX) {
        $error = 'Please act on at most ' . BULK_MAX . ' applications at a time.';
    } elseif ($bulkAct === 'info' && $note === '') {
        $error = 'Say what you need from the applicants.';
    } else {
        $by = currentAdminIdentifier();
        // 'links' now holds only the applicants whose send-back email could NOT be sent.
        // 'letters' counts scholarship letters emailed; 'letter_failed' lists the ones that could not be sent.
        // 'reminded' counts confirmation links emailed; 'remind_failed' lists the ones that could not be sent.
        $result = ['act' => $bulkAct, 'done' => 0, 'skipped' => [], 'links' => [], 'letters' => 0, 'letter_failed' => [],
                   'reminded' => 0, 'remind_failed' => [],
                   'message' => $bulkAct === 'info' ? $note : ''];

        // Enough time for a few dozen emails (each one opens its own SMTP connection).
        if (function_exists('set_time_limit')) @set_time_limit(180);

        foreach ($ids as $appId) {
            $row = $model->getApplicationById($appId);
            if (!$row || !isset($allowed[(int) $row['form_id']])) {
                $result['skipped'][] = "#$appId: not found, or not one you can review";
                continue;
            }
            $who = $row['applicant_name'] ?: $row['email'];

            // Send an unsent scholarship letter again (decision already saved, letter failed earlier).
            if ($isResend) {
                if (!$letterOn($row['form_id']) || !in_array($row['status'], ['Accepted', 'Rejected'], true) || empty($row['letter_failed'])) {
                    $result['skipped'][] = "$who: has no unsent letter";
                    continue;
                }
                if (!$srcReady) {
                    $result['skipped'][] = "$who: the committee address (mail.src_reply_to) is not set in config.php";
                    continue;
                }
                if (!$letterModel->claimResend((int) $row['id'])) {
                    $result['skipped'][] = "$who: letter is already being sent";
                    continue;
                }
                if ($sendLetter($row, $row['status'])) {
                    $result['letters']++;
                } else {
                    $result['letter_failed'][] = ['who' => $who, 'email' => $row['email']];
                }
                AuditLog::record('scholarship.letter_resent', Auth::id(), Auth::email(), 'Application #' . $row['id'], (string) $row['tracking_id']);
                $result['done']++;
                continue;
            }

            // Email the confirmation link: only for an awarded application on a program that uses confirmation,
            // and not to someone who has already answered.
            if ($isRemind) {
                $cs = $confState($row);
                if ($row['status'] !== 'Accepted' || !$confOn($row['form_id'])) {
                    $result['skipped'][] = "$who: not an accepted application on a program with confirmation turned on";
                } elseif (in_array($cs, ['confirmed', 'declined'], true)) {
                    $result['skipped'][] = "$who: has already " . $cs;
                } elseif (!$srcReady) {
                    $result['skipped'][] = "$who: the committee address (mail.src_reply_to) is not set in config.php";
                } else {
                    if ($sendConfirmLink($row)) {
                        $result['reminded']++;
                    } else {
                        $result['remind_failed'][] = ['who' => $who, 'email' => $row['email']];
                    }
                    AuditLog::record('award.reminder_sent', Auth::id(), Auth::email(), 'Application #' . $row['id'], (string) $row['tracking_id']);
                    $result['done']++;
                }
                continue;
            }

            // Record a decline that reached the committee some other way. Nothing is emailed and no place is
            // released. Only for an awarded application on a program that uses confirmation, and not twice.
            if ($isDecl) {
                if ($row['status'] !== 'Accepted' || !$confOn($row['form_id'])) {
                    $result['skipped'][] = "$who: not an accepted application on a program with confirmation turned on";
                } elseif ($confState($row) === 'declined') {
                    $result['skipped'][] = "$who: has already declined";
                } else {
                    try {
                        $confModel->recordReviewerDecline((int) $row['id'], $note, $by);
                        AuditLog::record('award.marked_declined', Auth::id(), Auth::email(), 'Application #' . $row['id'], $row['tracking_id'] . ' (bulk)');
                        $result['done']++;
                    } catch (Throwable $e) {
                        app_log("Mark declined failed for application #{$row['id']}: " . $e->getMessage());
                        $result['skipped'][] = "$who: could not be recorded";
                    }
                }
                continue;
            }

            // Restore only works on discarded applications; everything else only on open ones.
            $need = $bulkAct === 'restore' ? ['Discarded'] : APP_OPEN;
            if (!in_array($row['status'], $need, true)) {
                $result['skipped'][] = $bulkAct === 'restore'
                    ? "$who: is not discarded"
                    : "$who: already " . ($row['status'] === 'Draft' ? 'awaiting the applicant' : strtolower($row['status']));
                continue;
            }
            if ($bulkAct === 'review' && $row['status'] === 'Under Review') {
                $result['skipped'][] = "$who: already under review";
                continue;
            }
            // Accept / Reject on a scholarship program send the committee letter instead of the status email.
            $letterKind = in_array(APP_ACTIONS[$bulkAct], ['Accepted', 'Rejected'], true) && $letterOn($row['form_id']);
            if ($letterKind && !$srcReady) {
                $result['skipped'][] = "$who: the committee address (mail.src_reply_to) is not set in config.php, nothing was changed";
                continue;
            }
            try {
                if ($bulkAct === 'info') {
                    $token = $model->generateMagicLink((int) $row['id'], true);
                    $model->sendBack((int) $row['id']);
                    $model->recordHistory((int) $row['id'], 'info_requested', $note, $by);   // kept even if the email fails
                    if (!$emailSentBack($row, $note, $token)) {
                        // Email failed: keep the link so the organizer can pass it on by hand.
                        $result['links'][] = ['who' => $who, 'email' => $row['email'], 'url' => $resumeUrl($token)];
                    }
                } else {
                    $model->updateStatus((int) $row['id'], APP_ACTIONS[$bulkAct]);
                    $model->recordHistory((int) $row['id'], APP_HISTORY[$bulkAct],
                        (!$letterKind && in_array($bulkAct, APP_NOTE_ACTIONS, true)) ? $note : null, $by);
                    if ($letterKind) {
                        if ($sendLetter($row, APP_ACTIONS[$bulkAct])) {
                            $result['letters']++;
                        } else {
                            $result['letter_failed'][] = ['who' => $who, 'email' => $row['email']];
                        }
                    } else {
                        $notifyApplicant($row, APP_ACTIONS[$bulkAct], $note);
                    }
                }
                AuditLog::record('application.' . $bulkAct, Auth::id(), Auth::email(), 'Application #' . $row['id'], $row['tracking_id'] . ' (bulk)');
                $result['done']++;
            } catch (Throwable $e) {
                $result['skipped'][] = "$who: " . $e->getMessage();
            }
        }

        $_SESSION['application_bulk'] = $result;
        $keep = array_filter(['form' => $_GET['form'] ?? '', 'status' => $_GET['status'] ?? '', 'answer' => $_GET['answer'] ?? '', 'page' => $_GET['page'] ?? ''], 'strlen');
        header('Location: /admin/application-review' . ($keep ? '?' . http_build_query($keep) : ''));
        exit;
    }
}
