<?php
/**
 * Part of views/admin/application_review.php, moved out unchanged (#391): saving and previewing scholarship letters and award confirmation.
 * Required from there, so it shares that page's variables. Not a route of its own.
 */
// ---------------------------------------------------------------------------
// Scholarship letters and award confirmation: save, or preview (nothing is sent or saved by a preview).
// The program must be one this person may review, so editing the request cannot reach any other form.
// ---------------------------------------------------------------------------
if (!$id && $_SERVER['REQUEST_METHOD'] === 'POST'
    && in_array($_POST['action'] ?? '', ['save_letters', 'preview_award', 'preview_decline', 'save_confirm', 'preview_confirm'], true)) {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    $lf = (int) ($_POST['form_id'] ?? 0);
    if (!isset($allowed[$lf])) { engage_error('Program not found.', 404); }

    if ($_POST['action'] === 'save_letters') {
        try {
            if (!empty($_POST['enabled']) && !$srcReady) {
                throw new Exception('Add mail.src_reply_to (the committee email address) to config.php before turning scholarship letters on.');
            }
            // A program that uses confirmation must keep the link in its award letter, or awardees get no link.
            if (!empty($_POST['enabled']) && $confOn($lf)
                && strpos((string) ($_POST['award_body'] ?? ''), '{confirm_link}') === false) {
                throw new Exception('This program asks awardees to confirm, so the award letter must contain the link: write [{confirm_link} Confirm your place] where you want it.');
            }
            $letterModel->save($lf, !empty($_POST['enabled']),
                (string) ($_POST['award_subject'] ?? ''), (string) ($_POST['award_body'] ?? ''),
                (string) ($_POST['decline_subject'] ?? ''), (string) ($_POST['decline_body'] ?? ''),
                currentAdminIdentifier());
            AuditLog::record('scholarship.letters_saved', Auth::id(), Auth::email(), 'Form #' . $lf);
            $keep = array_filter(['form' => $_GET['form'] ?? '', 'status' => $_GET['status'] ?? '', 'answer' => $_GET['answer'] ?? ''], 'strlen');
            header('Location: /admin/application-review?' . http_build_query($keep + ['letters' => 'saved']));
            exit;
        } catch (Throwable $e) {
            $error = engage_user_message($e, 'Scholarship letters');
            $keepLetters = $_POST;
        }
    } elseif ($_POST['action'] === 'save_confirm') {
        try {
            $on = !empty($_POST['confirm_enabled']);
            if ($on && !$srcReady) {
                throw new Exception('Add mail.src_reply_to (the committee email address) to config.php before turning confirmation on.');
            }
            // The link has to be in the award letter, and the letter has to be on, or nobody would receive it.
            if ($on && !$letterOn($lf)) {
                throw new Exception('Turn the scholarship letters on first: the award letter is what carries the confirmation link.');
            }
            if ($on && strpos((string) (($letters[$lf]['award_body'] ?? '')), '{confirm_link}') === false) {
                throw new Exception('Add [{confirm_link} Confirm your place] to the award letter first, so awardees receive their link. Then turn confirmation on.');
            }
            $confModel->saveSettings($lf, $on, (string) ($_POST['confirm_deadline'] ?? ''),
                (string) ($_POST['confirm_fields'] ?? ''), (string) ($_POST['confirm_intro'] ?? ''), currentAdminIdentifier());
            AuditLog::record('award.settings_saved', Auth::id(), Auth::email(), 'Form #' . $lf);
            $keep = array_filter(['form' => $_GET['form'] ?? '', 'status' => $_GET['status'] ?? '', 'answer' => $_GET['answer'] ?? ''], 'strlen');
            header('Location: /admin/application-review?' . http_build_query($keep + ['confirm' => 'saved']));
            exit;
        } catch (Throwable $e) {
            $error = engage_user_message($e, 'Award confirmation settings');
            $keepConfirm = $_POST;
        }
    } elseif ($_POST['action'] === 'preview_confirm') {
        // The confirmation page as an awardee sees it, built from what is typed in the panel (saved or not).
        // Uses the real engage_header / engage_footer and the same MiniWikiText rendering as /confirm/<token>.
        // Nothing is saved or sent, and the form on the preview page does not submit.
        $ph = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');   // local: $h is defined further down
        $pform = $formModel->getFormById($lf);
        $ptitle = CoreMail::eventTitle((string) (($pform['schema']['title'] ?? '') ?: ($pform['form_type'] ?? '')));
        $pintro = trim(str_replace(["\r\n", "\r"], "\n", (string) ($_POST['confirm_intro'] ?? '')));

        // The deadline is typed in IST; show it the way the live page does (ist_label() expects a stored UTC value).
        $pdl = trim((string) ($_POST['confirm_deadline'] ?? ''));
        $pts = $pdl !== '' ? FormModel::istInputToTs($pdl) : null;
        $pdlLabel = $pts !== null ? ist_label(gmdate('Y-m-d H:i:s', $pts)) : '';

        try {
            $pfields = AwardConfirmationModel::parseFields((string) ($_POST['confirm_fields'] ?? ''));
            $pfieldsError = '';
        } catch (Throwable $ex) {
            $pfields = [];
            $pfieldsError = engage_user_message($ex, 'Award confirmation fields');
        }

        engage_header([
            'page'    => 'application-review',
            'title'   => 'Preview: confirm your scholarship - ' . $ptitle,
            'heading' => $ptitle,
            'kicker'  => 'Confirm your scholarship',
            'lead'    => $pdlLabel !== '' ? 'Please submit your response by ' . $pdlLabel . '.' : '',
            'crumbs'  => [['Home', '/'], ['Confirm your scholarship']],
            'noindex' => true,
        ]);
        ?>
      
<div class="fcard">
    <div class="action-banner"><strong>Preview only.</strong> Nothing was saved or sent, and this form does not submit. Your own settings are used, whether or not they are saved yet.</div>
    <?php if ($pfieldsError !== ''): ?><div class="alert error">The questions could not be read: <?= $ph($pfieldsError) ?></div><?php endif; ?>
    <?php if ($pdlLabel === ''): ?><div class="alert error">No deadline is set yet. Confirmation cannot be turned on without one.</div><?php endif; ?>

    <p class="confirm-intro">Dear <strong>Sample Applicant</strong>,</p>
    <?php if ($pintro !== ''): ?>
        <div class="confirm-intro"><?= MiniWikiText::render($pintro) ?></div>
    <?php endif; ?>
    <?php if ($pdlLabel !== ''): ?>
        <p class="confirm-intro">Please submit your response by <strong><?= $ph($pdlLabel) ?></strong>.</p>
    <?php endif; ?>

    <form id="previewForm" data-prevent>
        <fieldset class="group">
            <legend>Your scholarship</legend>
            <div class="field">
                <div class="choices stack">
                    <label>
                        <input type="radio" name="response" value="confirmed">
                        <span>Yes, I confirm that I will accept the scholarship for <?= $ph($ptitle) ?></span>
                    </label>
                    <label>
                        <input type="radio" name="response" value="declined">
                        <span>No, I am unable to accept the scholarship</span>
                    </label>
                </div>
            </div>
        </fieldset>

        <div class="when-confirming" id="whenConfirming" hidden>
            <?php if ($pfields): ?>
            <fieldset class="group">
                <legend>Your details</legend>
                <?php foreach ($pfields as $pf): $psf = $pf['showif'] ?? null; $pn = $pf['name']; ?>
                    <div class="field"<?= $psf ? ' data-showif-name="' . $ph($psf['name']) . '" data-showif-value="' . $ph($psf['value']) . '"' : '' ?><?= $psf ? ' hidden' : '' ?>>
                        <label for="<?= $ph($pn) ?>"><?= $ph($pf['label']) ?><?= $pf['required'] ? ' <span class="req-star">*</span>' : '' ?></label>
                        <?php if ($pf['type'] === 'select'): ?>
                            <select name="<?= $ph($pn) ?>" id="<?= $ph($pn) ?>">
                                <option value="">-- Please Select --</option>
                                <?php foreach ($pf['options'] as $opt): ?>
                                    <option value="<?= $ph($opt) ?>"><?= $ph($opt) ?></option>
                                <?php endforeach; ?>
                            </select>
                        <?php elseif ($pf['type'] === 'textarea'): ?>
                            <textarea name="<?= $ph($pn) ?>" id="<?= $ph($pn) ?>" rows="3"></textarea>
                        <?php else: ?>
                            <input type="<?= $ph($pf['type']) ?>" name="<?= $ph($pn) ?>" id="<?= $ph($pn) ?>">
                        <?php endif; ?>
                        <?php if ($psf): ?><p class="confirm-hint">Only shown when &ldquo;<?= $ph($psf['label']) ?>&rdquo; is &ldquo;<?= $ph($psf['value']) ?>&rdquo;.</p><?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </fieldset>
            <?php endif; ?>
        </div>

        <div class="when-declining" id="whenDeclining" hidden>
            <div class="field">
                <label for="reason">Reason (optional)</label>
                <textarea name="reason" id="reason" rows="3"></textarea>
                <p class="confirm-hint">Declining your scholarship is final on this page. If you change your mind later, please write to the committee.</p>
            </div>
        </div>

        <button type="button" disabled>Save my response</button>
    </form>
</div>
<script nonce="<?= Csp::nonce() ?>">
    (function () {
        var form = document.getElementById('previewForm');
        var yes = document.getElementById('whenConfirming');
        var no = document.getElementById('whenDeclining');

        // Same rule as the live page: a question shows when the select it depends on is shown and has that answer.
        function applyConditions() {
            yes.querySelectorAll('.field').forEach(function (w) {
                var n = w.getAttribute('data-showif-name');
                if (!n) return;
                var c = form.elements[n];
                var cw = c && c.closest ? c.closest('.field') : null;
                w.hidden = !(c && cw && !cw.hidden && c.value === w.getAttribute('data-showif-value'));
            });
        }
        function sync() {
            var r = form.querySelector('input[name=response]:checked');
            var v = r ? r.value : '';
            yes.hidden = v !== 'confirmed';
            no.hidden = v !== 'declined';
            applyConditions();
        }
        form.addEventListener('change', sync);
        sync();
    })();
</script>
        <?php
        engage_footer();
        exit;
    } else {
        $kind = $_POST['action'] === 'preview_award' ? 'award' : 'decline';
        $pf = $formModel->getFormById($lf);
        $title = (string) ($pf['schema']['title'] ?? $pf['form_type'] ?? '');
        header('Content-Type: text/html; charset=utf-8');
        Csp::allowInlineStyles();   // email HTML is styled inline
        echo ApplicationMail::decisionLetterPreview('Sample Applicant', $title,
            (string) ($_POST[$kind . '_subject'] ?? ''), (string) ($_POST[$kind . '_body'] ?? ''), $srcReplyTo, $srcName);
        exit;
    }
}
