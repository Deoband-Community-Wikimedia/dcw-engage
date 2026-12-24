<?php
/**
 * Part of views/admin/application_review.php, moved out unchanged (#391): an action on one application.
 * Required from there, so it shares that page's variables. Not a route of its own.
 */
// ---------------------------------------------------------------------------
// Single-application action
// ---------------------------------------------------------------------------
if ($app && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    $act = (string) ($_POST['action'] ?? '');
    $by = currentAdminIdentifier();
    $doneKey = $act;   // which confirmation message to show after the redirect
    try {
        if ($act === 'resend') {
            // "Create a new link": emails the applicant the new one-time link, with an optional note.
            if ($app['status'] !== 'Draft') throw new Exception('Only an application waiting on the applicant can be sent a new link.');
            $msg = trim((string) ($_POST['message'] ?? ''));
            // The earlier request goes out with the link, so the applicant is reminded what is outstanding even when
            // no note is typed. An application sent back before history existed has none: only the typed note then.
            $original = (string) $model->lastInfoMessage((int) $app['id']);
            $token = $model->generateMagicLink((int) $app['id'], true);
            $emailed = $emailResumeLink($app, $msg, $token, $original);
            $model->recordHistory((int) $app['id'], 'link_resent', $msg, $by);   // kept even if the email fails
            if (!$emailed) {
                // Email failed: show the link, the note and the earlier request so the organizer can pass it on by hand.
                $shown = $msg;
                if ($original !== '') $shown .= ($shown !== '' ? "\n\n" : '') . "Required information:\n" . $original;
                $_SESSION['application_link'] = ['who' => $app['applicant_name'] ?: $app['email'], 'email' => $app['email'],
                                                 'message' => $shown, 'url' => $resumeUrl($token), 'emailFailed' => true];
                $doneKey = 'resend_manual';
            }
        } elseif ($act === 'resend_letter') {
            if (!$letterOn($app['form_id']) || !in_array($app['status'], ['Accepted', 'Rejected'], true) || empty($app['letter_failed'])) {
                throw new Exception('There is no unsent letter for this application.');
            }
            if (!$srcReady) throw new Exception('The committee address (mail.src_reply_to) is not set in config.php, so the letter cannot be sent.');
            if (!$letterModel->claimResend((int) $app['id'])) throw new Exception('This letter is already being sent.');
            if (!$sendLetter($app, $app['status'])) throw new Exception('The letter could not be sent. Please try again in a moment.');
        } elseif ($act === 'remind_confirm') {
            if ($app['status'] !== 'Accepted' || !$confOn($app['form_id'])) {
                throw new Exception('Confirmation is not turned on for this application\'s program, or it is not an accepted application.');
            }
            if (in_array($confState($app), ['confirmed', 'declined'], true)) throw new Exception('This awardee has already answered.');
            if (!$srcReady) throw new Exception('The committee address (mail.src_reply_to) is not set in config.php, so the email cannot be sent.');
            if (!$sendConfirmLink($app)) throw new Exception('The email could not be sent. Please try again in a moment.');
        } elseif ($act === 'mark_declined') {
            // A decline that reached the committee some other way. Nothing is emailed and no place is released.
            if ($app['status'] !== 'Accepted' || !$confOn($app['form_id'])) {
                throw new Exception('Confirmation is not turned on for this application\'s program, or it is not an accepted application.');
            }
            if ($confState($app) === 'declined') throw new Exception('This awardee has already declined.');
            $confModel->recordReviewerDecline((int) $app['id'], trim((string) ($_POST['reason'] ?? '')), $by);
        } elseif ($act === 'dispatch') {
            // Swag only: Accepted -> Dispatched. Either by courier (courier + AWB, optional https tracking link)
            // or by hand (nothing else needed). ApplicationModel::dispatch() validates the details; it needs the
            // form id as well as the application id, and returns false when the application is no longer Accepted.
            if (!isset($swagForms[(int) $app['form_id']])) throw new Exception('Only swag applications can be marked as dispatched.');
            if ($app['status'] !== 'Accepted') throw new Exception('Only an accepted application can be marked as dispatched.');
            if (($_POST['method'] ?? 'courier') === 'hand') {
                $courier = ApplicationModel::HAND_DELIVERY;
                $awb = '';
                $trackUrl = '';
            } else {
                $courier  = trim((string) ($_POST['courier'] ?? ''));
                $awb      = trim((string) ($_POST['awb'] ?? ''));
                $trackUrl = trim((string) ($_POST['tracking_url'] ?? ''));
            }
            if (!$model->dispatch((int) $app['id'], (int) $app['form_id'], $courier, $awb, $trackUrl, $by)) {
                throw new Exception('This application was already dispatched, or is no longer accepted.');
            }
        } elseif (isset(APP_ACTIONS[$act])) {
            // Restore only works on discarded applications; everything else only on open ones.
            $need = $act === 'restore' ? ['Discarded'] : APP_OPEN;
            if (!in_array($app['status'], $need, true)) {
                throw new Exception($act === 'restore'
                    ? 'This application is not discarded.'
                    : 'This application is no longer open for a decision.');
            }
            if ($act === 'info') {
                $msg = trim((string) ($_POST['message'] ?? ''));
                if ($msg === '') throw new Exception('Say what you need from the applicant.');
                $token = $model->generateMagicLink((int) $app['id'], true);
                $model->sendBack((int) $app['id']);
                $model->recordHistory((int) $app['id'], 'info_requested', $msg, $by);   // kept even if the email fails
                if (!$emailSentBack($app, $msg, $token)) {
                    // Email failed: show the link and message so the decision is not wasted.
                    $_SESSION['application_link'] = ['who' => $app['applicant_name'] ?: $app['email'], 'email' => $app['email'],
                                                     'message' => $msg, 'url' => $resumeUrl($token), 'emailFailed' => true];
                    $doneKey = 'info_manual';
                }
            } else {
                $newStatus = APP_ACTIONS[$act];
                // Accept / Reject on a scholarship program send the committee letter instead of the status email.
                $letterKind = in_array($newStatus, ['Accepted', 'Rejected'], true) && $letterOn($app['form_id']);
                if ($letterKind && !$srcReady) {
                    throw new Exception('The committee address (mail.src_reply_to) is not set in config.php, so the letter cannot be sent. Nothing was changed.');
                }
                $model->updateStatus((int) $app['id'], $newStatus);
                $model->recordHistory((int) $app['id'], APP_HISTORY[$act],
                    (!$letterKind && in_array($act, APP_NOTE_ACTIONS, true)) ? trim((string) ($_POST['note'] ?? '')) : null, $by);
                if ($letterKind) {
                    $doneKey = $sendLetter($app, $newStatus) ? $act . '_letter' : $act . '_unsent';
                } else {
                    $notifyApplicant($app, $newStatus, trim((string) ($_POST['note'] ?? '')));
                }
            }
        } else {
            throw new Exception('Unknown action.');
        }
        AuditLog::record('application.' . $act, Auth::id(), Auth::email(), 'Application #' . $app['id'], (string) $app['tracking_id']);
        header('Location: /admin/application-review?id=' . $app['id'] . '&done=' . urlencode($doneKey));
        exit;
    } catch (Throwable $e) { $error = engage_user_message($e, 'Application decision'); }
    $app = $model->getApplicationById($id);   // fresh state after an error
    unset($confCache[$id]);                   // and a fresh confirmation row
}
