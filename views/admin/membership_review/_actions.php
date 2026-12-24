<?php /* Every POST action. Part of views/admin/membership_review.php, moved out unchanged. */
// ---------------------------------------------------------------------------
// Bulk action from the queue: one action applied to every ticked application.
// Each application is re-loaded through getApplication($id, $scope), so a
// coordinator can never touch a chapter outside their scope by editing the
// request, and anything no longer open is skipped rather than failing the
// batch. Every item is handled on its own: one failure never stops the rest,
// and an email failure never undoes a decision that is already saved.
// A struck-off member is refused by MemberModel::approve(), so a bulk approve
// reports them under "Skipped".
// ---------------------------------------------------------------------------
const BULK_MAX = 100;

if (!$id && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'bulk') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);

    $bulkAct = (string) ($_POST['bulk_action'] ?? '');
    $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['ids'] ?? [])))));
    // One note field serves both: it is the rejection reason or the "what we
    // need from you" message, depending on the action chosen.
    $note = trim((string) ($_POST['note'] ?? ''));
    $reason = $note;
    $message = $note;

    if (!in_array($bulkAct, ['review', 'approve', 'info', 'reject'], true)) {
        $error = 'Choose an action to apply.';
    } elseif (!$ids) {
        $error = 'Tick at least one application first.';
    } elseif (count($ids) > BULK_MAX) {
        $error = 'Please act on at most ' . BULK_MAX . ' applications at a time.';
    } elseif ($bulkAct === 'reject' && $reason === '') {
        $error = 'Give a reason so the applicants know what to do next.';
    } elseif ($bulkAct === 'info' && $message === '') {
        $error = 'Say what you need from the applicants.';
    } else {
        @set_time_limit(300);   // each approve/reject sends an email
        $by = currentAdminIdentifier();
        $result = ['act' => $bulkAct, 'done' => 0, 'skipped' => [], 'links' => []];

        foreach ($ids as $appId) {
            $row = $model->getApplication($appId, $scope);
            if (!$row) {
                $result['skipped'][] = "#$appId: not found, or outside your chapters";
                continue;
            }
            $who = $row['applicant_name'] ?: $row['email'];

            if (!in_array($row['status'], MemberModel::OPEN, true)) {
                $result['skipped'][] = "$who: already " . ($row['status'] === 'Draft' ? 'awaiting the applicant' : strtolower($row['status']));
                continue;
            }
            if ($bulkAct === 'review' && $row['status'] === 'Under Review') {
                $result['skipped'][] = "$who: already under review";
                continue;
            }

            try {
                $mail = null;
                if ($bulkAct === 'approve') {
                    [$memberId, $exp, $shared] = $model->approve($row, $by);
                    $mail = ['approved', $memberId, $exp, $shared];
                } elseif ($bulkAct === 'reject') {
                    $model->reject($row, $reason, $by);
                    $mail = ['rejected', null, $reason];
                } elseif ($bulkAct === 'review') {
                    $model->markUnderReview($row, $by);
                } else {   // info
                    $token = $model->requestInfo($row, $message, $by);
                    $sent = false;
                    try {
                        $sent = (bool) MembershipMailer::sendInfoRequestFor($row, $message, $token);
                    } catch (Throwable $e) {
                        app_log("Info-request email failed for application #{$row['id']}: " . $e->getMessage());
                    }
                    if (!$sent) {   // never strand the link
                        $config = require __DIR__ . '/../../../includes/config.php';
                        $result['links'][] = [
                            'who' => $who,
                            'url' => rtrim($config['app']['url'], '/') . '/resume/' . $token,
                        ];
                    }
                }

                AuditLog::record('membership.' . $bulkAct, Auth::id(), Auth::email(), 'Application #' . $row['id'], $row['tracking_id'] . ' (bulk)');
                $result['done']++;

                if ($mail) {
                    try {
                        // Also emails the new member a "set your password" link on approval.
                        MembershipMailer::sendDecisionFor($row, $mail[0], $mail[1], $mail[2], $mail[3] ?? false);
                    } catch (Throwable $e) {
                        app_log("Membership email failed for application #{$row['id']}: " . $e->getMessage());
                    }
                }
            } catch (Throwable $e) {
                $result['skipped'][] = "$who: " . $e->getMessage();
            }
        }

        $_SESSION['membership_bulk'] = $result;
        $keep = array_filter(['form' => $_GET['form'] ?? '', 'status' => $_GET['status'] ?? '', 'q' => $_GET['q'] ?? '', 'page' => $_GET['page'] ?? ''], 'strlen');
        header('Location: /admin/membership-review' . ($keep ? '?' . http_build_query($keep) : ''));
        exit;
    }
}

// ---------------------------------------------------------------------------
// Quick verify / un-verify from the Members tab. The Member ID is posted, so the
// chapter scope is checked here, not assumed from what the table showed.
// ---------------------------------------------------------------------------
if (!$id && $_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['profile_verify', 'profile_unverify'], true)) {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    $verify = ($_POST['action'] === 'profile_verify');
    try {
        $mid = trim((string) ($_POST['member_id'] ?? ''));
        if ($mid === '' || !$mayEditProfile($mid)) throw new Exception('You cannot change this member\'s profile.');
        $profiles->setVerified($mid, currentAdminIdentifier(), $verify);
        $_SESSION['membership_flash'] = ['ok', $verify ? 'Wikimedia username verified.' : 'Verification removed.'];
    } catch (Throwable $e) {
        $_SESSION['membership_flash'] = ['error', engage_user_message($e, 'Membership action')];
    }
    $keep = array_filter(['tab' => 'members', 'form' => $_GET['form'] ?? '', 'q' => $_GET['q'] ?? '', 'page' => $_GET['page'] ?? ''], 'strlen');
    header('Location: /admin/membership-review?' . http_build_query($keep));
    exit;
}

// ---------------------------------------------------------------------------
// Reinstate from the "Struck off" tab. Reviewers and owners only; the check is
// made here, not assumed from the tab being hidden for coordinators.
// ---------------------------------------------------------------------------
if (!$id && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'strike_lift') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    try {
        if (!$canStrike) throw new Exception('Only reviewers can reinstate members.');
        $strikes->reinstate((string) ($_POST['member_id'] ?? ''), (string) ($_POST['reason'] ?? ''), currentAdminIdentifier());
        $_SESSION['membership_flash'] = ['ok', 'Member reinstated. They get a new card on their next visit.'];
    } catch (Throwable $e) {
        $_SESSION['membership_flash'] = ['error', engage_user_message($e, 'Membership action')];
    }
    header('Location: /admin/membership-review?tab=struck');
    exit;
}

if ($app && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    $act = $_POST['action'] ?? '';
    $by = currentAdminIdentifier();
    try {
        if ($act === 'approve') {
            [$memberId, $exp, $shared] = $model->approve($app, $by);
            $mail = ['approved', $memberId, $exp, $shared];
        } elseif ($act === 'reject') {
            $reason = trim($_POST['reason'] ?? '');
            if ($reason === '') throw new Exception('Give a reason so the applicant knows what to do next.');
            $model->reject($app, $reason, $by);
            $mail = ['rejected', null, $reason];
        } elseif ($act === 'info' || $act === 'resend') {
            if ($act === 'info') {
                $msg = trim($_POST['message'] ?? '');
                if ($msg === '') throw new Exception('Say what you need from the applicant.');
                $token = $model->requestInfo($app, $msg, $by);
            } else {
                $token = $model->resendLink($app);
                $msg = (string) $model->lastInfoMessage((int) $app['id']);
            }
            $sent = false;   // Mailer returns false when it only logged (dev mode) or failed
            try {
                $sent = (bool) MembershipMailer::sendInfoRequestFor($app, $msg, $token);
            } catch (Throwable $e) { app_log("Info-request email failed for application #{$app['id']}: " . $e->getMessage()); }
            if (!$sent) {   // same idea as the invite flow: never strand the link
                $config = require __DIR__ . '/../../../includes/config.php';
                $_SESSION['membership_link'] = rtrim($config['app']['url'], '/') . '/resume/' . $token;
            }
            $mail = null;
        } elseif ($act === 'review') {
            $model->markUnderReview($app, $by);
            $mail = null;
        } elseif ($act === 'fix_username') {
            // Correct a Wikimedia username answer (capitalisation, underscores, a typo). Allowed for
            // every role on this page; $app is already scope-checked. Only username fields can be
            // edited here, and only while the application is open. No email is sent.
            $schemaFields = (json_decode($app['schema_json'], true) ?: [])['fields'] ?? [];
            $fieldName = (string) ($_POST['field'] ?? '');
            $match = null;
            foreach ($schemaFields as $f) {
                if (($f['name'] ?? '') === $fieldName && WikiUsername::isField($f)) { $match = $f; break; }
            }
            if (!$match) throw new Exception('That field cannot be edited here.');
            $new = WikiUsername::normalize((string) ($_POST['value'] ?? ''));
            if ($new === '') throw new Exception('The username cannot be empty.');
            $model->setAnswer($app, $fieldName, $new, $by);
            $mail = null;
        } elseif (in_array($act, ['profile_save', 'profile_save_verify', 'profile_verify', 'profile_unverify'], true)) {
            // The person's profile (Wikimedia username). The Member ID comes from the application's
            // email on the server, never from the request, and the chapter scope is checked.
            $held = $model->membershipsForEmail((string) $app['email']);
            $profileMemberId = $held ? (string) $held[0]['member_id'] : '';
            if ($profileMemberId === '') throw new Exception('This person has no Member ID yet. The username is saved to their profile once they are approved.');
            if (!$mayEditProfile($profileMemberId)) throw new Exception('You cannot change this member\'s profile.');
            if ($act === 'profile_save' || $act === 'profile_save_verify') {
                $profiles->saveByStaff($profileMemberId, (string) ($_POST['username'] ?? ''), $by, $act === 'profile_save_verify');
            } else {
                $profiles->setVerified($profileMemberId, $by, $act === 'profile_verify');
            }
            $mail = null;
        } elseif ($act === 'profile_title') {
            // The title printed on the card instead of the Member ID (for example a founder or chair).
            // Reviewers and owners only. The Member ID comes from the application's email, never from the request.
            if (!$canLinkIds) throw new Exception('Only reviewers can set a card title.');
            $titleHeld = $model->membershipsForEmail((string) $app['email']);
            $titleMid = $titleHeld ? (string) $titleHeld[0]['member_id'] : '';
            if ($titleMid === '') throw new Exception('This person has no Member ID yet.');
            $profiles->setCardTitle($titleMid, (string) ($_POST['card_title'] ?? ''), $by);
            $mail = null;
        } elseif (in_array($act, ['strike', 'strike_reinstate'], true)) {
            // Strike a person off, or lift it. Reviewers and owners only. The Member ID comes from
            // the application's email on the server, never from the request. No email is sent.
            if (!$canStrike) throw new Exception('Only reviewers can strike members off or reinstate them.');
            $strikeHeld = $model->membershipsForEmail((string) $app['email']);
            $strikeMid = $strikeHeld ? (string) $strikeHeld[0]['member_id'] : '';
            if ($strikeMid === '') throw new Exception('This person has no Member ID yet, so there is nothing to strike.');
            $why = (string) ($_POST['reason'] ?? '');
            if ($act === 'strike') {
                $strikes->strike($strikeMid, $why, $by);
            } else {
                $strikes->reinstate($strikeMid, $why, $by);
            }
            $mail = null;
        } elseif (in_array($act, ['link_id', 'unlink_id', 'relink_id'], true)) {
            // Share one Member ID between the Generic Community and a club. No email is sent.
            if (!$canLinkIds) throw new Exception('Only reviewers can change Member IDs.');
            $given = (string) ($_POST['link_member_id'] ?? '');
            $confirm = !empty($_POST['link_confirm']);
            if ($act === 'link_id') {
                $model->linkMemberId($app, $given, $by, $confirm);
            } elseif ($act === 'unlink_id') {
                $model->unlinkMemberId((int) $app['id']);
            } else {
                $old = $model->relinkApproved($app, $given, $by, $confirm);
                AuditLog::record('membership.id_changed', Auth::id(), Auth::email(), 'Application #' . $app['id'],
                    "$old -> " . strtoupper(trim($given)));
            }
            $mail = null;
        } else { throw new Exception('Unknown action.'); }

        AuditLog::record('membership.' . $act, Auth::id(), Auth::email(), 'Application #' . $app['id'], (string) $app['tracking_id']);
        // Email failure must never undo a decision that is already saved.
        if (!empty($mail)) {
            try {
                // Also emails the new member a "set your password" link on approval.
                MembershipMailer::sendDecisionFor($app, $mail[0], $mail[1], $mail[2], $mail[3] ?? false);
            } catch (Throwable $e) { app_log("Membership email failed for application #{$app['id']}: " . $e->getMessage()); }
        }
        $anchor = strpos($act, 'profile_') === 0 ? '#member'
            : (preg_match('/^(strike|link_id|unlink_id|relink_id)/', $act) ? '#advanced' : '');
        header('Location: /admin/membership-review?id=' . $app['id'] . '&done=' . urlencode($act) . $anchor);
        exit;
    } catch (Throwable $e) { $error = engage_user_message($e, 'Membership decision'); }
    $app = $model->getApplication($id, $scope);   // show fresh state after an error
}
