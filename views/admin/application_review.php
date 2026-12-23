<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/wikitext.php';
require_once __DIR__ . '/../../includes/app_log.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../models/FormModel.php';
require_once __DIR__ . '/../../models/FeedbackModel.php';
require_once __DIR__ . '/../../models/ApplicationModel.php';
require_once __DIR__ . '/../../models/ScholarshipLetterModel.php';
require_once __DIR__ . '/../../models/AwardConfirmationModel.php';   // award confirmation: link, response, settings
require_once __DIR__ . '/../../models/ReviewFilterModel.php';
require_once __DIR__ . '/../../includes/mailer.php';   // Mailer::sendStatusUpdate(), Mailer::sendSentBack() and Mailer::sendResumeLink()
require_once __DIR__ . '/../../includes/mail/ApplicationMail.php';   // ApplicationMail::decisionLetter()

/**
 * /admin/application-review: one queue for the responses to every ordinary form.
 * Membership forms are deliberately left out: they are handled in Membership review.
 * Feedback forms (schema "kind": "feedback") are left out too: their responses are not applications and
 * are read in the Feedback tab (/admin/feedback-review).
 *
 * SCALE. The queue never loads every application. Counts per program come from ONE GROUP BY query
 * (ApplicationModel::statusCountsByForm()); rows are read per program without form_data
 * (ApplicationModel::reviewRows()). With "All programs" each program shows its first GROUP_PREVIEW rows and a
 * "View all" link; with one program chosen (?form=) rows are paged, REVIEW_PER_PAGE per page.
 * Award-confirmation rows are read only for the rows on screen.
 *
 * WHAT IS LISTED.
 *   - Rejected and Discarded applications are hidden unless that status is chosen in the filter.
 *   - A closed or "test" program is hidden only while it has nothing open (New, Submitted, Under Review).
 *     As soon as it has an open application it is listed (with a "closed" / "test" tag), so nothing waiting is
 *     ever out of sight. All hidden programs are still in the dropdown, and ?form= always shows its program.
 *
 * Status rules (same ones ApplicationModel::saveApplication() enforces):
 *   open       New, Submitted, Under Review   -> can be decided here
 *   waiting    Draft                          -> the applicant is editing (or was sent back); nothing to decide
 *   decided    Accepted, Rejected             -> locked
 *   discarded  Discarded                      -> spam, hidden from the queue; can be restored
 * Accept / Reject / Under Review email the applicant exactly as the form manager does (Mailer::sendStatusUpdate),
 * with the optional note added to that email.
 *
 * SCHOLARSHIP LETTERS. A program can have committee-written letters switched on (see ScholarshipLetterModel;
 * the letters are written in the "Scholarship letters" box under the program, stored in the database).
 * On such a program Accept emails the award letter and Reject emails the decline letter INSTEAD of the standard
 * status email: exactly one email per decision, never the "status updated to Accepted" one. The letter is the
 * committee's text between the automatic greeting and signature, and is sent with the committee Reply-To
 * (config mail.src_reply_to). Mark under review still sends the standard status email.
 * If a letter cannot be sent the decision stays saved, the application is flagged, and "Resend letter" appears.
 *
 * AWARD CONFIRMATION (see AwardConfirmationModel; the public page is /confirm/<token>). A program can ask its
 * awardees to confirm or decline and share travel and stay details. The award letter carries the awardee's private
 * link wherever the committee writes [{confirm_link} Confirm your place]. Each awarded row shows Confirmed /
 * Declined / Awaiting / Overdue (no answer after the deadline). Nothing changes automatically: a decline or an
 * overdue row is only FLAGGED, and a reviewer accepts whoever they choose from the applications still open.
 * "Send confirmation link / reminder" emails the private link again (it is also how people accepted before
 * confirmation was switched on get their first link). Responses download as a CSV from the program panel.
 * The introduction supports the same wiki formatting as the letters (the public page renders it with
 * MiniWikiText), and "Preview confirmation page" shows the page as an awardee sees it without saving or sending.
 *
 * "Mark as declined" records a decline that reached the committee some other way (email, phone) so it shows as
 * Declined like one made on the confirmation page. It sends NOTHING, releases no place, and works on any awarded
 * row of a program with confirmation on (also one that had already confirmed: their travel answers are removed).
 * The optional note is kept as the reason, prefixed "[Recorded by a reviewer: <who>]" (AwardConfirmationModel::
 * recordReviewerDecline()).
 *
 * "Needs information" sets the application back to Draft, makes a one-time link (/resume/<token>) and EMAILS
 * the applicant your message plus that link (Mailer::sendSentBack). If the email cannot be sent, the link and
 * message are shown on screen instead so you can pass them on yourself. The status change is kept either way.
 * "Create a new link" (Draft applications) makes a new one-time link and EMAILS it to the applicant with an
 * optional note (Mailer::sendResumeLink). The email also carries what was asked when the application was sent back
 * (the newest "Needs information" message, ApplicationModel::lastInfoMessage()), below the typed note.
 * The status does not change. If the email cannot be sent, the link
 * (and note) are shown on screen instead so you can pass them on yourself. It is not offered in the bulk bar
 * or on queue rows: only on the single-application page.
 * HISTORY. Every decision made here (under review, accepted, rejected, needs information, new link, discard,
 * restore) is recorded with who, when and the note or message (ApplicationModel::recordHistory(), table
 * application_history) and listed under "History" on the application page, for every status. Bulk actions write one
 * entry per application they really change; skipped ones write nothing. A note is kept only where one was typed and
 * emailed: not on a scholarship decision (the committee letter is sent instead), not on discard or restore.
 * "Discard" sets Discarded and sends NOTHING (that is what $notifyApplicant already does for any status
 * other than Under Review / Accepted / Rejected). "Restore" puts a discarded application back to New.
 *
 * SWAG DISPATCH. On a swag form an Accepted application is marked Dispatched with ApplicationModel::dispatch(),
 * which needs the application id AND the form id (it only changes a row that really belongs to that form).
 * Two methods: "By courier" (a courier from ApplicationModel::COURIERS, its AWB number, optional https tracking
 * link) or "Delivered by hand" (nothing else is needed: no AWB, no link). The model does all the validation.
 */
requireRole(['organizer', 'owner']);

const APP_OPEN = ['New', 'Submitted', 'Under Review'];
// action name -> status it sets ('info' sets Draft and issues a link; 'restore' only works on Discarded)
const APP_ACTIONS = ['review' => 'Under Review', 'approve' => 'Accepted', 'reject' => 'Rejected', 'info' => 'Draft',
                     'discard' => 'Discarded', 'restore' => 'New'];
// action name -> history entry it records (see ApplicationModel::HISTORY_DECISIONS)
const APP_HISTORY = ['review' => 'under_review', 'approve' => 'approved', 'reject' => 'rejected', 'info' => 'info_requested',
                     'discard' => 'discarded', 'restore' => 'restored'];
// Only these send the typed note to the applicant, so only these keep it in the history.
const APP_NOTE_ACTIONS = ['review', 'approve', 'reject'];
const BULK_MAX = 100;
const REVIEW_PER_PAGE = 50;   // rows per page when one program is chosen
const GROUP_PREVIEW = 10;     // rows per program in the "All programs" view

$model = new ApplicationModel();
$formModel = new FormModel();
$letterModel = new ScholarshipLetterModel();
$letters = $letterModel->allByForm();   // form id => letters row; [] until the migration has been run
$letterOn = fn($formId) => ScholarshipLetterModel::isActive($letters[(int) $formId] ?? null);

$filterModel = new ReviewFilterModel(DB::getInstance()->getConnection());
$confModel = new AwardConfirmationModel();
$confSettings = $confModel->allSettings();        // form id => settings row; [] until the migration has been run
$confOn = fn($formId) => AwardConfirmationModel::isOn($confSettings[(int) $formId] ?? null);
// Confirmation rows are read only for the applications a page really shows: application id => row|null.
$confCache = [];
$confFor = function (int $appId) use ($confModel, &$confCache) {
    if (!array_key_exists($appId, $confCache)) $confCache[$appId] = $confModel->oneByApplication($appId);
    return $confCache[$appId];
};
// confirmed | declined | awaiting | overdue | none
$confState = function (array $r) use ($confFor, $confSettings): string {
    if ((string) $r['status'] !== 'Accepted') return 'none';
    return AwardConfirmationModel::stateOf($confFor((int) $r['id']), $confSettings[(int) $r['form_id']] ?? null, (string) $r['status']);
};

// Forms this person may review: ordinary forms only (no membership, no feedback), and only ones FormModel
// says they can open. getAllForms() returns schema_json, which FeedbackModel::isFeedbackRow() reads.
$allForms = array_values(array_filter(
    $formModel->getAllForms(),
    fn($f) => !FormModel::isMembershipType($f['form_type'])
           && !FeedbackModel::isFeedbackRow($f)
           && FormModel::userCanOpen($f)
));
$allowed = [];   // form id => true
foreach ($allForms as $f) $allowed[(int) $f['id']] = true;

// Swag forms (schema "kind": "swag"). An Accepted application on one of these can be marked Dispatched.
// schema_json may come back as a JSON string or an already-decoded array, so handle both.
$swagForms = [];   // form id => true
foreach ($allForms as $f) {
    $sj = $f['schema_json'] ?? ($f['schema'] ?? []);
    if (is_string($sj)) $sj = json_decode($sj, true) ?: [];
    if (($sj['kind'] ?? '') === 'swag') $swagForms[(int) $f['id']] = true;
}


// Closed forms and test forms are "hidden" programs. A form counts as a test form when "test"/"testing"/"dummy"
// is a whole word in its title or URL slug (so "Test form" and "scholarship-test" match, "Contest 2026" does not).
// Add exact slugs to $extra to hide others.
// A hidden program is only left out of the queue while it has no open application: see the queue below.
if (!function_exists('review_hidden_form')) {
    function review_hidden_form(array $form, array $extra = []): bool {
        if (empty($form['is_active'])) return true;
        if (in_array((string) $form['form_type'], $extra, true)) return true;
        return (bool) preg_match('/(^|[^a-z])(test|testing|dummy)([^a-z]|$)/i',
            (string) ($form['title'] ?? '') . ' ' . (string) $form['form_type']);
    }
}

$notice = ''; $error = '';
$keepLetters = null;   // posted letter text, kept in the editor when a save is refused
$keepConfirm = null;   // posted confirmation settings, kept in the panel when a save is refused
$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$app = false;
if ($id) {
    $app = $model->getApplicationById($id);
    if ($app && FormModel::isMembershipType($app['form_type'])) {
        engage_error('Membership applications are reviewed in Membership review.', 404);
    }
    // A response to a feedback form is not in $allowed, so it lands here as "not found".
    if (!$app || !isset($allowed[(int) $app['form_id']])) { engage_error('Application not found.', 404); }
}

$config = require __DIR__ . '/../../includes/config.php';
$resumeUrl = fn($token) => rtrim($config['app']['url'], '/') . '/resume/' . $token;

// The committee address scholarship letters are sent from / replied to (config.php: mail.src_reply_to).
$srcReplyTo = trim((string) ($config['mail']['src_reply_to'] ?? ''));
$srcName    = trim((string) ($config['mail']['src_name'] ?? '')) ?: 'DCW Scholarship Review Committee';
$srcReady   = $srcReplyTo !== '' && filter_var($srcReplyTo, FILTER_VALIDATE_EMAIL) !== false;

// Same outcome email the form manager sends. A mail failure never undoes a decision that is already saved.
// Only Under Review / Accepted / Rejected are emailed, so Discard and Restore are always silent.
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
// Returns true only when the email really went out, and records that on the application either way
// (sent -> letter_sent_at, failed -> letter_failed so "Resend letter" appears).
// A failure never undoes the decision that is already saved.
$sendLetter = function (array $row, string $status) use ($letters, $letterModel, $srcReplyTo, $srcName, $confModel, $confOn, $config): bool {
    $l = $letters[(int) $row['form_id']] ?? null;
    $kind = $status === 'Accepted' ? 'award' : 'decline';
    $ok = false;
    try {
        // The award letter carries the awardee's private confirmation link when the program uses confirmation.
        // If the link cannot be made the letter is NOT sent without it: it is flagged for "Resend letter" instead.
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

// Emails an awardee their private confirmation link (the first link, or a reminder). Returns true only when the
// email really went out, and records the reminder. Callers have already checked the application is Accepted and
// that confirmation is on for its program.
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
// Returns true only when the email really went out; on false the caller shows the link on screen instead.
// A mail failure never undoes the status change that is already saved.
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
// Returns true only when the email really went out; on false the caller shows the link on screen instead.
// $original is what was asked when the application was sent back ('' when nothing is stored).
$emailResumeLink = function (array $row, string $message, string $token, string $original = ''): bool {
    try {
        return (bool) Mailer::sendResumeLink($row['email'], $row['applicant_name'], $row['tracking_id'],
                                             $row['form_title'] ?: $row['form_type'], $message, $token, $original);
    } catch (Throwable $e) {
        app_log("Resume-link email failed for application #{$row['id']}: " . $e->getMessage());
        return false;
    }
};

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

$doneText = ['approve' => 'Accepted.', 'reject' => 'Rejected.', 'review' => 'Marked under review.',
             'approve_letter' => 'Accepted. The award letter was emailed to the applicant.',
             'reject_letter' => 'Rejected. The decline letter was emailed to the applicant.',
             'approve_unsent' => 'Accepted, but the award letter could not be sent. Use "Send letter again" below.',
             'reject_unsent' => 'Rejected, but the decline letter could not be sent. Use "Send letter again" below.',
             'resend_letter' => 'Letter sent.',
             'remind_confirm' => 'Confirmation link emailed to the awardee.',
             'mark_declined' => 'Marked as declined. Nothing was emailed, and no place was released automatically.',
             'info' => 'Sent back to the applicant. They were emailed your message and a link to update their application.',
             'info_manual' => 'Sent back to the applicant, but the email could not be sent. See below.',
             'resend' => 'New link emailed to the applicant.',
             'resend_manual' => 'New link created, but the email could not be sent. See below.',
             'dispatch' => 'Marked as dispatched.',
             'discard' => 'Discarded. The applicant was not notified.', 'restore' => 'Restored to the queue.'];
if (!empty($_GET['done'])) $notice = $doneText[$_GET['done']] ?? 'Saved.';
if (($_GET['letters'] ?? '') === 'saved') $notice = 'Scholarship letters saved.';
if (($_GET['confirm'] ?? '') === 'saved') $notice = 'Award confirmation settings saved.';
if (($_GET['filter'] ?? '') === 'saved') $notice = 'Filter saved.';
if (($_GET['filter'] ?? '') === 'deleted') $notice = 'Filter deleted.';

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

// One-time link(s) to hand to the applicant: the link from a send-back or "Create a new link" whose email
// could not be sent.
$manual = $_SESSION['application_link'] ?? null;
unset($_SESSION['application_link']);
$bulk = $_SESSION['application_bulk'] ?? null;
unset($_SESSION['application_bulk']);
$bulkVerb = ['approve' => 'accepted', 'reject' => 'rejected', 'review' => 'marked under review',
             'info' => 'sent back for more information', 'discard' => 'discarded (no one was notified)',
             'restore' => 'restored to the queue', 'resend_letter' => 'had their letter sent again',
             'remind_confirm' => 'sent their confirmation link',
             'mark_declined' => 'marked as declined (no email sent)'];
// Pill for an awarded row: Confirmed / Declined / Awaiting / Overdue. Overdue and Declined are the two to act on.
$confLabel = ['confirmed' => 'Confirmed', 'declined' => 'Declined', 'awaiting' => 'Awaiting confirmation', 'overdue' => 'Overdue'];
$confTone  = ['confirmed' => 'st-ok', 'declined' => 'st-off', 'awaiting' => 'st-wait', 'overdue' => 'st-bad'];

$statusChoices = ['New', 'Submitted', 'Under Review', 'Draft', 'Accepted', 'Rejected', 'Dispatched', 'Discarded'];
$fForm = (string) ($_GET['form'] ?? '');
$fStatus = (string) ($_GET['status'] ?? '');
if (!in_array($fStatus, $statusChoices, true)) $fStatus = '';
$h = fn($v) => htmlspecialchars((string) $v);
$label = fn($s) => $s === 'Draft' ? 'Awaiting applicant' : $s;
$tone = fn($s) => ['New' => 'st-new', 'Submitted' => 'st-new', 'Under Review' => 'st-review',
                   'Draft' => 'st-wait', 'Accepted' => 'st-ok', 'Rejected' => 'st-bad',
                   'Discarded' => 'st-off', 'Dispatched' => 'st-ok'][$s] ?? 'st-new';

$crumbs = $app
    ? [['Workspace', '/admin/dashboard'], ['Application review', '/admin/application-review'], [$app['applicant_name'] ?: $app['email']]]
    : [['Workspace', '/admin/dashboard'], ['Application review']];

engage_header([
    'page'    => 'application-review',
    'title'   => 'Application review',
    'heading' => 'Application review',
    'kicker'  => 'Organizer workspace',
    'lead'    => 'Responses to program forms. Membership forms are handled in Membership review, feedback in the Feedback tab.',
    'tools'   => '',
    'wide'    => true,
    'crumbs'  => $crumbs,
]);
?>

<?php if ($notice): ?><div class="alert ok"><?= $h($notice) ?></div><?php endif; ?>
<?php if ($manual): ?>
    <div class="action-banner">
        <?php if (!empty($manual['emailFailed'])): ?>
            <span><strong>The email could not be sent.</strong> Send <?= $h($manual['who']) ?> (<?= $h($manual['email']) ?>) this one-time link<?= $manual['message'] !== '' ? ' with your message' : '' ?>:</span>
        <?php else: ?>
            <span><strong>Nothing was emailed.</strong> Send <?= $h($manual['who']) ?> (<?= $h($manual['email']) ?>) this one-time link<?= $manual['message'] !== '' ? ' with your message' : '' ?>:</span>
        <?php endif; ?>
        <?php if ($manual['message'] !== ''): ?><code class="flash-link"><?= nl2br($h($manual['message'])) ?></code><?php endif; ?>
        <code class="flash-link"><?= $h($manual['url']) ?></code>
    </div>
<?php endif; ?>
<?php if ($bulk): ?>
    <div class="alert <?= $bulk['done'] ? 'ok' : 'error' ?>">
        <?= (int) $bulk['done'] ?> application<?= $bulk['done'] === 1 ? '' : 's' ?> <?= $h($bulkVerb[$bulk['act']] ?? 'updated') ?>.
        <?= $bulk['skipped'] ? count($bulk['skipped']) . ' skipped.' : '' ?>
        <?php if ($bulk['act'] === 'info' && $bulk['done'] > count($bulk['links'])): ?>
            <?= (int) ($bulk['done'] - count($bulk['links'])) ?> emailed.
        <?php endif; ?>
        <?php if (!empty($bulk['letters'])): ?>
            <?= (int) $bulk['letters'] ?> letter<?= $bulk['letters'] === 1 ? '' : 's' ?> emailed.
        <?php endif; ?>
        <?php if (!empty($bulk['reminded'])): ?>
            <?= (int) $bulk['reminded'] ?> confirmation link<?= $bulk['reminded'] === 1 ? '' : 's' ?> emailed.
        <?php endif; ?>
    </div>
    <?php if (!empty($bulk['remind_failed'])): ?>
        <div class="action-banner"><strong>These confirmation emails could not be sent.</strong> Tick them and try again, or write to them yourself:
            <ul><?php foreach ($bulk['remind_failed'] as $l): ?><li><?= $h($l['who']) ?> (<?= $h($l['email']) ?>)</li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>
    <?php if ($bulk['skipped']): ?>
        <div class="action-banner"><strong>Skipped</strong><ul><?php foreach ($bulk['skipped'] as $s): ?><li><?= $h($s) ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>
    <?php if (!empty($bulk['letter_failed'])): ?>
        <div class="action-banner"><strong>These letters could not be sent.</strong> The decisions are saved. Tick them and choose &ldquo;Resend unsent letter&rdquo; to try again, or write to them yourself:
            <ul><?php foreach ($bulk['letter_failed'] as $l): ?><li><?= $h($l['who']) ?> (<?= $h($l['email']) ?>)</li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>
    <?php if ($bulk['links']): ?>
        <div class="action-banner"><strong>These emails could not be sent.</strong> Send each of these applicants your message and their one-time link:
            <?php if ($bulk['message'] !== ''): ?><code class="flash-link"><?= nl2br($h($bulk['message'])) ?></code><?php endif; ?>
            <ul><?php foreach ($bulk['links'] as $l): ?><li><?= $h($l['who']) ?> (<?= $h($l['email']) ?>): <code><?= $h($l['url']) ?></code></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>
<?php endif; ?>
<?php if ($error): ?><div class="alert error"><?= $h($error) ?></div><?php endif; ?>

<?php if ($app):
    $form = $formModel->getFormById((int) $app['form_id']);
    $schema = $form['schema'] ?? [];
    $data = json_decode($app['form_data'] ?? '', true) ?: [];
    $open = in_array($app['status'], APP_OPEN, true);
    $lettersOn = $letterOn($app['form_id']); ?>
    <section class="sect">
        <div class="qhead">
            <h3><?= $h($app['applicant_name'] ?: $app['email']) ?></h3>
            <span class="pill <?= $tone($app['status']) ?>"><?= $h($label($app['status'])) ?></span>
        </div>
        <p class="qmeta">
            <?= $h($app['email']) ?> &middot;
            <?= $h($app['form_title'] ?: $app['form_type']) ?> &middot;
            <?= $h($app['tracking_id']) ?> &middot;
            Submitted <?= $h($app['created_at']) ?>
            <?php if (!empty($app['letter_sent_at'])): ?> &middot; Letter emailed <?= $h($app['letter_sent_at']) ?><?php endif; ?>
        </p>
        <dl class="answers">
        <?php foreach ($schema['fields'] ?? [] as $f):
            if (empty($f['name'])) continue;
            $v = $data[$f['name']] ?? ''; if (is_array($v)) $v = implode(', ', $v); ?>
            <dt><?= MiniWikiText::inline($h($f['label'] ?? $f['name'])) ?></dt>
            <dd><?= $v === '' ? '&mdash;' : (($f['type'] ?? '') === 'file' ? 'File uploaded: ' . $h($v) : $h($v)) ?></dd>
        <?php endforeach; ?>
        </dl>
        <p class="qmeta u-margin-top-16px"><a href="/admin/form_manager?id=<?= (int) $app['form_id'] ?>">Open in form manager</a>
            for internal notes and CSV export.</p>
    </section>

    <?php if ($open): ?>
    <section class="sect">
        <form method="POST"><?= CSRF::getInputField() ?>
            <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
            <?php if ($lettersOn): ?>
                <p class="qmeta u-margin-0-0-14px">Scholarship letters are on for this program. <strong>Accept</strong> emails the committee&rsquo;s award letter and <strong>Reject</strong> emails its decline letter, instead of the standard status email.</p>
            <?php else: ?>
            <div class="field">
                <label for="applicat-note">Note to include in the email to the applicant (optional)</label>
                <input id="applicat-note" type="text" name="note" class="u-width-100pct">
            </div>
            <?php endif; ?>
            <div class="actrow">
            <button name="action" value="approve" class="btn-ok"
                    data-confirm="Accept this application? <?= $lettersOn ? 'The award letter is emailed right now. ' : '' ?>It will be locked.">Accept</button>
            <?php if ($app['status'] !== 'Under Review'): ?>
                <button name="action" value="review" class="btn-ghost">Mark under review</button>
            <?php endif; ?>
            <button name="action" value="reject" class="btn-bad"
                    data-confirm="Reject this application? <?= $lettersOn ? 'The decline letter is emailed right now. ' : '' ?>It will be locked.">Reject</button>
            <button name="action" value="discard" class="btn-ghost"
                    data-confirm="Discard this application? The applicant will NOT be notified. You can restore it later.">Discard</button>
            </div>
        </form>
        <form method="POST" class="actform"><?= CSRF::getInputField() ?>
            <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
            <div class="field">
                <label for="applicat-message">Ask for more information (emails the applicant your message and a one-time link to edit and resubmit)</label>
                <textarea id="applicat-message" name="message" rows="3" placeholder="e.g. Please upload a clearer copy of your ID."></textarea>
            </div>
            <button name="action" value="info" class="btn-ghost">Send back for more information</button>
        </form>
    </section>
    <?php elseif ($app['status'] === 'Draft'): ?>
    <section class="sect">
        <p class="u-margin-0-0-12px">Waiting for the applicant to finish or update. It returns to the queue when they submit.</p>
        <form method="POST" class="actform u-margin-top-0-padding-top-0-border-top-0"><?= CSRF::getInputField() ?>
            <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
            <?php $lastAsk = $model->lastInfoMessage((int) $app['id']); ?>
            <div class="field">
                <label for="applicat-message-2"><?= $lastAsk !== null ? 'Add a note (optional). The original request is included automatically.' : 'Note to include in the email (optional)' ?></label>
                <input id="applicat-message-2" type="text" name="message" class="u-width-100pct">
            </div>
            <?php if ($lastAsk !== null): ?>
                <p class="qmeta u-margin-0-0-4px">The email will also say what was asked earlier:</p>
                <div class="hist-quote"><?= nl2br($h($lastAsk)) ?></div>
            <?php endif; ?>
            <button name="action" value="resend" class="btn-ghost"
                    data-confirm="Email this applicant a new link to their application?">Email a new link</button>
        </form>
    </section>
    <?php elseif ($app['status'] === 'Discarded'): ?>
    <section class="sect">
        <p class="u-margin-0-0-12px">Discarded. The applicant was not notified, and this application is hidden from the queue.</p>
        <form method="POST"><?= CSRF::getInputField() ?>
            <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
            <button name="action" value="restore" class="btn-ghost">Restore to queue</button>
        </form>
    </section>
    <?php else: ?>
        <div class="empty-note">This application has been decided and is locked.</div>
        <?php if (isset($swagForms[(int) $app['form_id']]) && $app['status'] === 'Accepted'): ?>
        <section class="sect">
            <div class="qhead"><h3>Dispatch</h3></div>
            <p class="qmeta">Record how the swag was sent. Choose a courier and its consignment (AWB) number, or &ldquo;Delivered by hand&rdquo; when it was handed over in person (no AWB needed). The status changes to Dispatched.</p>
            <form method="POST" class="actform" id="dispatchForm"><?= CSRF::getInputField() ?>
                <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                <div class="field"><label for="dm">How was it sent?</label>
                    <select id="dm" name="method">
                        <option value="courier">By courier</option>
                        <option value="hand">Delivered by hand</option>
                    </select></div>
                <div class="field" data-courier-only><label for="dc">Courier</label>
                    <select id="dc" name="courier">
                        <option value="">-- Choose a courier --</option>
                        <?php foreach (ApplicationModel::COURIERS as $c): ?>
                            <option value="<?= $h($c) ?>"><?= $h($c) ?></option>
                        <?php endforeach; ?>
                    </select></div>
                <div class="field" data-courier-only><label for="dawb">Consignment (AWB) number</label>
                    <input type="text" id="dawb" name="awb" maxlength="80" class="u-width-100pct"></div>
                <div class="field" data-courier-only><label for="dtu">Tracking link (optional, must start with https://)</label>
                    <input type="text" id="dtu" name="tracking_url" maxlength="500" placeholder="https://" class="u-width-100pct"></div>
                <button name="action" value="dispatch" class="btn-ok"
                        data-confirm="Mark this application as dispatched?">Mark as dispatched</button>
            </form>
            <script nonce="<?= Csp::nonce() ?>">
            (function () {
                var m = document.getElementById('dm');
                var awb = document.getElementById('dawb');
                var courier = document.getElementById('dc');
                function sync() {
                    var hand = m.value === 'hand';
                    document.querySelectorAll('#dispatchForm [data-courier-only]').forEach(function (e) { e.hidden = hand; });
                    awb.required = !hand;
                    courier.required = !hand;
                }
                m.addEventListener('change', sync);
                sync();
            })();
            </script>
        </section>
        <?php elseif ($app['status'] === 'Dispatched'):
            $dsp = $model->dispatchFor((int) $app['id']); ?>
        <div class="empty-note">This swag has been dispatched.</div>
        <?php if ($dsp): ?>
        <section class="sect">
            <div class="qhead"><h3>Dispatch details</h3></div>
            <?php if (ApplicationModel::isHandDelivery($dsp)): ?>
                <p class="qmeta">Delivered by hand. No courier or consignment number.</p>
            <?php else: ?>
                <dl class="answers">
                    <dt>Courier</dt><dd><?= $h($dsp['courier']) ?></dd>
                    <dt>Consignment (AWB) number</dt><dd><?= (string) ($dsp['awb'] ?? '') === '' ? '&mdash;' : $h($dsp['awb']) ?></dd>
                    <?php if (!empty($dsp['tracking_url'])): ?>
                        <dt>Tracking link</dt><dd><a href="<?= $h($dsp['tracking_url']) ?>" target="_blank" rel="noopener noreferrer"><?= $h($dsp['tracking_url']) ?></a></dd>
                    <?php endif; ?>
                </dl>
            <?php endif; ?>
            <?php if (!empty($dsp['dispatched_at'])): ?><p class="qmeta u-margin-top-12px">Dispatched <?= $h($dsp['dispatched_at']) ?> (UTC)<?= !empty($dsp['dispatched_by']) ? ' by ' . $h($dsp['dispatched_by']) : '' ?></p><?php endif; ?>
        </section>
        <?php endif; ?>
        <?php endif; ?>
        <?php if ($lettersOn && !empty($app['letter_failed']) && in_array($app['status'], ['Accepted', 'Rejected'], true)): ?>
        <section class="sect">
            <p class="u-margin-0-0-12px"><strong>The <?= $app['status'] === 'Accepted' ? 'award' : 'decline' ?> letter has not been sent.</strong> The decision is saved.</p>
            <form method="POST"><?= CSRF::getInputField() ?>
                <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                <button name="action" value="resend_letter" class="btn-ghost">Send letter again</button>
            </form>
        </section>
        <?php endif; ?>

        <?php
        // Award confirmation: what the awardee answered, a button to email their link again, and a way to record
        // a decline that arrived by email or phone.
        $cState = $confState($app);
        $cRow = $confFor((int) $app['id']);
        if ($app['status'] === 'Accepted' && ($cState !== 'none' || $confOn($app['form_id']))):
            $cBlob = AwardConfirmationModel::decrypt($cRow['answers_enc'] ?? ''); ?>
        <section class="sect">
            <div class="qhead">
                <h3>Award confirmation</h3>
                <?php if ($cState !== 'none'): ?><span class="pill <?= $confTone[$cState] ?>"><?= $h($confLabel[$cState]) ?></span><?php endif; ?>
            </div>
            <p class="qmeta">
                <?php if ($cState === 'confirmed' || $cState === 'declined'): ?>
                    <?= $cState === 'confirmed' ? 'Confirmed' : 'Declined' ?> on <?= $h(ist_label($cRow['responded_at'] ?? null)) ?>
                <?php elseif ($cState === 'overdue'): ?>
                    No answer, and the deadline (<?= $h(ist_label($confSettings[(int) $app['form_id']]['deadline_at'] ?? null)) ?>) has passed. Nothing has been changed: the place is yours to keep or offer to someone else.
                <?php elseif ($cState === 'awaiting'): ?>
                    Waiting for an answer. Deadline <?= $h(ist_label($confSettings[(int) $app['form_id']]['deadline_at'] ?? null)) ?>.
                <?php else: ?>
                    This awardee has not been sent a confirmation link yet.
                <?php endif; ?>
                <?php if (!empty($cRow['reminder_count'])): ?> &middot; Link emailed <?= (int) $cRow['reminder_count'] ?> time<?= (int) $cRow['reminder_count'] === 1 ? '' : 's' ?> as a reminder<?php endif; ?>
            </p>
            <?php if ($cBlob['answers']): ?>
                <dl class="answers">
                <?php foreach ($cBlob['answers'] as $a): ?>
                    <dt><?= $h($a['label'] ?? '') ?></dt>
                    <dd><?= (string) ($a['value'] ?? '') === '' ? '&mdash;' : $h($a['value']) ?></dd>
                <?php endforeach; ?>
                </dl>
            <?php endif; ?>
            <?php if ($cBlob['reason'] !== ''): ?>
                <dl class="answers"><dt>Reason given for declining</dt><dd><?= $h($cBlob['reason']) ?></dd></dl>
            <?php endif; ?>
            <?php if ($confOn($app['form_id']) && !in_array($cState, ['confirmed', 'declined'], true)): ?>
                <form method="POST" class="u-margin-top-16px"><?= CSRF::getInputField() ?>
                    <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                    <button name="action" value="remind_confirm" class="btn-ghost"
                            data-confirm="Email this awardee their confirmation link?"><?= $cState === 'none' ? 'Send confirmation link' : 'Send reminder' ?></button>
                </form>
            <?php endif; ?>
            <?php if ($confOn($app['form_id']) && $cState !== 'declined'): ?>
                <form method="POST" class="actform"><?= CSRF::getInputField() ?>
                    <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                    <div class="field">
                        <label for="applicat-reason">Declined by email or phone? Record it here (reason optional, nothing is emailed)</label>
                        <input id="applicat-reason" type="text" name="reason" class="u-width-100pct">
                    </div>
                    <button name="action" value="mark_declined" class="btn-bad"
                            data-confirm="Mark this awardee as declined? Nothing is emailed and no place is released automatically. If they had confirmed, their travel and stay answers are removed.">Mark as declined</button>
                </form>
            <?php endif; ?>
        </section>
        <?php endif; ?>
    <?php endif; ?>

    <?php
    // ---- History: every decision on this application, newest first. Shown for every status, locked ones too.
    $hist = $model->history((int) $app['id']);
    $histTone = ['approved' => '#357A4C', 'rejected' => '#D4452B', 'info_requested' => '#b45309', 'under_review' => '#6d28d9',
                 'link_resent' => '#106b9a', 'discarded' => '#64748b', 'restored' => '#1F7A74'];
    $histName = ['approved' => 'Accepted', 'rejected' => 'Rejected', 'info_requested' => 'Asked for more information',
                 'under_review' => 'Marked under review', 'link_resent' => 'New link emailed', 'discarded' => 'Discarded',
                 'restored' => 'Restored to the queue'];
    if ($hist): ?>
    <section class="sect">
        <h3>History</h3>
        <ol class="tl">
        <?php foreach ($hist as $item): ?>
            <li data-css="--c: <?= $h($histTone[$item['decision']] ?? '#1F7A74') ?>">
                <b><?= $h($histName[$item['decision']] ?? ucfirst(str_replace('_', ' ', $item['decision']))) ?></b>
                <span class="who"><?= $h($item['decided_by']) ?> &middot; <?= $h(ist_label((string) $item['decided_at'])) ?></span>
                <?php if ($item['reason']): ?><div class="why"><?= nl2br($h($item['reason'])) ?></div><?php endif; ?>
            </li>
        <?php endforeach; ?>
        </ol>
    </section>
    <?php endif; ?>

<?php else:
    // ---- The queue -------------------------------------------------------------------------------------------
    // One query gives every program's count per status. Rows are then read per program, a few at a time.
    $counts = $model->statusCountsByForm();                       // form id => [status => n]
    // A closed or test program is listed once it has an open application; the program named in ?form= is always listed.
    $listedForms = []; $hiddenForms = [];
    foreach ($allForms as $f) {
        $fid = (int) $f['id'];
        $open = ($counts[$fid]['New'] ?? 0) + ($counts[$fid]['Submitted'] ?? 0) + ($counts[$fid]['Under Review'] ?? 0);
        if (!review_hidden_form($f) || $open > 0 || $f['form_type'] === $fForm) $listedForms[] = $f; else $hiddenForms[] = $f;
    }

    $single = $fForm !== '';

    // Filtering by an answer needs one program, because each program has its own questions.
    $answerFilters = [];
    foreach ($listedForms as $f) {
        if ($single && $f['form_type'] === $fForm) $answerFilters = FormModel::answerFilters($f['schema_json'] ?? null);
    }
    $answer = FormModel::parseAnswerFilter($answerFilters, (string) ($_GET['answer'] ?? ''));
    $fAnswer = $answer === null ? '' : $answer[0] . '=' . $answer[1];
    if ($answer !== null) {
        foreach ($listedForms as $f) {
            if ($f['form_type'] === $fForm) $counts[(int) $f['id']] = $model->statusCountsForAnswer((int) $f['id'], $answer);
        }
    }
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $cnt = fn(int $fid, string $s): int => (int) ($counts[$fid][$s] ?? 0);
    $openN = fn(int $fid): int => $cnt($fid, 'New') + $cnt($fid, 'Submitted') + $cnt($fid, 'Under Review');
    // What the current filter shows for a program: one status, or everything except Rejected and Discarded.
    $visibleN = function (int $fid) use ($counts, $fStatus): int {
        $c = $counts[$fid] ?? [];
        if ($fStatus !== '') return (int) ($c[$fStatus] ?? 0);
        return (int) array_sum($c) - (int) ($c['Discarded'] ?? 0) - (int) ($c['Rejected'] ?? 0);
    };

    $groups = [];
    foreach ($listedForms as $f) {
        if ($single && $f['form_type'] !== $fForm) continue;
        $fid = (int) $f['id'];
        $n = $visibleN($fid);
        if ($n === 0) continue;
        $groups[$fid] = ['form' => $f, 'n' => $n, 'counts' => $counts[$fid] ?? [], 'rows' => [],
                         'waiting' => $cnt($fid, 'New') + $cnt($fid, 'Submitted')];
    }
    // Programs with applications waiting come first, then the busiest.
    uasort($groups, fn($a, $b) => ($b['waiting'] <=> $a['waiting']) ?: ($b['n'] <=> $a['n']));

    $pages = 1;
    $allIds = [];
    foreach ($groups as $fid => &$g) {
        if ($single) {
            $pages = max(1, (int) ceil($g['n'] / REVIEW_PER_PAGE));
            $page = min($page, $pages);
            $g['rows'] = $model->reviewRows($fid, $fStatus, REVIEW_PER_PAGE, ($page - 1) * REVIEW_PER_PAGE, $answer);
        } else {
            $g['rows'] = $model->reviewRows($fid, $fStatus, GROUP_PREVIEW, 0);
        }
        foreach ($g['rows'] as $r) $allIds[] = (int) $r['id'];
    }
    unset($g);

    // Confirmation rows for the applications on screen only, and the per-program counts for the headers.
    $resp = $confModel->responsesFor($allIds);
    foreach ($allIds as $aid) $confCache[$aid] = $resp[$aid] ?? null;
    $confCounts = $confModel->countsByForm($confSettings);

    $filtering = $fForm !== '' || $fStatus !== '';
    $totalRows = array_sum(array_column($groups, 'n'));
    $totalWaiting = array_sum(array_column($groups, 'waiting'));
    $pageUrl = function (int $p) use ($fForm, $fStatus, $fAnswer): string {
        $q = array_filter(['form' => $fForm, 'status' => $fStatus, 'answer' => $fAnswer, 'page' => $p > 1 ? (string) $p : ''], 'strlen');
        return '/admin/application-review' . ($q ? '?' . http_build_query($q) : '');
    };
    $optionFor = fn($f) => '<option value="' . $h($f['form_type']) . '"' . ($f['form_type'] === $fForm ? ' selected' : '') . '>' . $h($f['title'] ?: $f['form_type']) . '</option>'; ?>
    <section class="sect">
        <form method="GET" class="filters">
            <select name="form"><option value="">All programs</option>
                <?php foreach ($listedForms as $f) echo $optionFor($f); ?>
                <?php if ($hiddenForms): ?>
                    <optgroup label="Closed or test programs">
                        <?php foreach ($hiddenForms as $f) echo $optionFor($f); ?>
                    </optgroup>
                <?php endif; ?></select>
            <select name="status"><option value="">All statuses</option>
                <?php foreach ($statusChoices as $s): ?>
                    <option value="<?= $h($s) ?>" <?= $s === $fStatus ? 'selected' : '' ?>><?= $h($label($s)) ?></option>
                <?php endforeach; ?></select>
            <?php if ($answerFilters): ?>
                <select name="answer" aria-label="Answer"><option value="">All answers</option>
                    <?php foreach ($answerFilters as $name => $q): ?>
                        <optgroup label="<?= $h($q['label']) ?>">
                            <?php foreach ($q['options'] as $opt): ?>
                                <option value="<?= $h($name . '=' . $opt) ?>" <?= $fAnswer === $name . '=' . $opt ? 'selected' : '' ?>><?= $h($opt) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?></select>
            <?php endif; ?>
            <button class="btn-ghost sm">Filter</button>
            <?php if ($filtering): ?><a href="/admin/application-review" class="btn-ghost sm u-text-decoration-none">Clear</a><?php endif; ?>
            <span class="toolbar-right">
                <span class="total"><?= (int) $totalRows ?> application<?= $totalRows === 1 ? '' : 's' ?>
                    in <?= count($groups) ?> program<?= count($groups) === 1 ? '' : 's' ?><?= $totalWaiting ? ' &middot; ' . (int) $totalWaiting . ' waiting' : '' ?><?= $fStatus === '' ? ' &middot; Rejected and discarded are hidden' : '' ?></span>
                <?php if (count($groups) > 1): ?>
                    <button type="button" class="btn-ghost sm" id="expandAll">Expand all</button>
                    <button type="button" class="btn-ghost sm" id="collapseAll">Collapse all</button>
                <?php endif; ?>
            </span>
        </form>

        <?php $saved = $filterModel->forAdmin((int) Auth::id());
        $current = ReviewFilterModel::queryFrom($_GET); ?>
        <?php if ($saved !== null && ($saved || $current !== '')): ?>
            <div class="saved-filters">
                <?php if ($saved): ?><span class="total">Saved filters</span><?php endif; ?>
                <?php foreach ($saved as $sf): ?>
                    <form method="POST"><?= CSRF::getInputField() ?>
                        <input type="hidden" name="action" value="delete_filter">
                        <input type="hidden" name="filter_id" value="<?= (int) $sf['id'] ?>">
                        <a class="btn-ghost sm u-text-decoration-none" href="/admin/application-review?<?= $h($sf['query']) ?>"
                            <?= $sf['query'] === $current ? 'aria-current="page"' : '' ?>><?= $h($sf['name']) ?></a>
                        <button type="submit" class="btn-ghost sm" data-confirm="Delete this saved filter?" aria-label="Delete saved filter <?= $h($sf['name']) ?>">&times;</button>
                    </form>
                <?php endforeach; ?>
                <?php if ($current !== ''): ?>
                    <form method="POST"><?= CSRF::getInputField() ?>
                        <input type="hidden" name="action" value="save_filter">
                        <input type="text" name="filter_name" required maxlength="<?= ReviewFilterModel::NAME_MAX ?>"
                            aria-label="Filter name" placeholder="Name this filter">
                        <button type="submit" class="btn-ghost sm">Save filter</button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php /* Posts back to this same URL, so the active filters are kept. Ticks from every program count together. */ ?>
        <form method="POST" id="bulkForm" class="bulkbar u-display-none"><?= CSRF::getInputField() ?>
            <input type="hidden" name="action" value="bulk">
            <div id="bulkIdsContainer"></div>
            <span class="count" id="bulkCount"></span>
            <select name="bulk_action" id="bulkAction" required>
                <option value="">Set status to&hellip;</option>
                <option value="review">Under Review</option>
                <option value="approve">Accepted</option>
                <option value="info">Needs information</option>
                <option value="reject">Rejected</option>
                <option value="discard">Discard (no email)</option>
                <option value="restore">Restore discarded</option>
                <option value="resend_letter">Resend unsent letter</option>
                <option value="remind_confirm">Email confirmation link / reminder</option>
                <option value="mark_declined">Mark awardees as declined (no email)</option>
            </select>
            <input type="text" name="note" id="bulkNote"
                placeholder="Note emailed with the decision (optional) / what you need (required for Needs information) / reason for a recorded decline">
            <button type="submit" id="bulkApply" class="btn-solid sm">Apply to selected</button>
        </form>

        <?php if (!$groups): ?>
            <div class="empty-note">Nothing to review here.</div>
        <?php endif; ?>
    </section>

    <?php foreach ($groups as $g):
        $f = $g['form']; $c = $g['counts']; $n = (int) $g['n'];
        $isOpen = $filtering || $g['waiting'] > 0 || $keepLetters !== null || $keepConfirm !== null;
        $cc = $confCounts[(int) $f['id']] ?? [];
        $hiddenWhy = review_hidden_form($f) ? (empty($f['is_active']) ? 'closed' : 'test') : '';
        $CS = $confSettings[(int) $f['id']] ?? null;
        $keepC = ($keepConfirm !== null && (int) ($keepConfirm['form_id'] ?? 0) === (int) $f['id']) ? $keepConfirm : null;
        // Confirmation panel values: what was just posted (if a save was refused), else what is stored, else a default.
        $cv = function (string $postKey, string $col, string $default = '') use ($keepC, $CS): string {
            if ($keepC !== null) return (string) ($keepC[$postKey] ?? '');
            $v = (string) ($CS[$col] ?? '');
            return $v !== '' ? $v : $default;
        };
        $cChecked = $keepC !== null ? !empty($keepC['confirm_enabled']) : !empty($CS['enabled']);
        $cDeadline = $keepC !== null ? (string) ($keepC['confirm_deadline'] ?? '') : FormModel::utcToIstInput($CS['deadline_at'] ?? null);
        $cMin = (new DateTimeImmutable('now', new DateTimeZone(FormModel::DISPLAY_TZ)))->format('Y-m-d\TH:i');
        $L = $letters[(int) $f['id']] ?? null;
        $keepL = ($keepLetters !== null && (int) ($keepLetters['form_id'] ?? 0) === (int) $f['id']) ? $keepLetters : null;
        // Value for a letter field: what was just posted (if a save was refused), else what is stored, else a default.
        $lv = function (string $key, string $default = '') use ($keepL, $L): string {
            if ($keepL !== null) return (string) ($keepL[$key] ?? '');
            $v = (string) ($L[$key] ?? '');
            return $v !== '' ? $v : $default;
        };
        $lChecked = $keepL !== null ? !empty($keepL['enabled']) : !empty($L['enabled']);
        $lActive = ScholarshipLetterModel::isActive($L);
        $shown = count($g['rows']); ?>
    <details class="sect prog-group"<?= $isOpen ? ' open' : '' ?>>
        <summary>
            <span class="pg-title"><?= $h($f['title'] ?: $f['form_type']) ?></span>
            <span class="pg-slug">/<?= $h($f['form_type']) ?></span>
            <span class="pg-stats">
                <?php if ($hiddenWhy !== ''): ?><span class="pill st-off"><?= $h($hiddenWhy) ?></span><?php endif; ?>
                <?php if ($lActive): ?><span class="pill st-ok">letters on</span><?php endif; ?>
                <?php if (!empty($cc['overdue'])): ?><span class="pill badge-attn"><?= (int) $cc['overdue'] ?> overdue</span><?php endif; ?>
                <?php if (!empty($cc['declined'])): ?><span class="pill st-off"><?= (int) $cc['declined'] ?> declined</span><?php endif; ?>
                <?php if (!empty($cc['confirmed']) || !empty($cc['awaiting'])): ?><span class="pill st-wait"><?= (int) ($cc['confirmed'] ?? 0) ?> confirmed &middot; <?= (int) ($cc['awaiting'] ?? 0) ?> awaiting</span><?php endif; ?>
                <?php if ($g['waiting']): ?><span class="pill badge-attn"><?= (int) $g['waiting'] ?> waiting</span><?php endif; ?>
                <?php if (!empty($c['Under Review'])): ?><span class="pill st-review"><?= (int) $c['Under Review'] ?> under review</span><?php endif; ?>
                <?php if (!empty($c['Draft'])): ?><span class="pill st-wait"><?= (int) $c['Draft'] ?> awaiting applicant</span><?php endif; ?>
                <?php if (!empty($c['Discarded'])): ?><span class="pill st-off"><?= (int) $c['Discarded'] ?> discarded</span><?php endif; ?>
                <span><?= (int) ($c['Accepted'] ?? 0) ?> accepted &middot; <?= (int) ($c['Rejected'] ?? 0) ?> rejected &middot; <?= (int) array_sum($c) ?> total</span>
            </span>
        </summary>
        <div class="pg-body">
        <div class="tbl-wrap">
        <table class="tbl"><thead><tr>
            <th class="pick"><input type="checkbox" class="pick-all" aria-label="Select all in <?= $h($f['title'] ?: $f['form_type']) ?>"></th>
            <th>Applicant</th><th>Tracking ID</th><th>Status</th><th>Submitted</th><th>Update</th></tr></thead><tbody>
        <?php foreach ($g['rows'] as $r):
            $rowOpen = in_array($r['status'], APP_OPEN, true);
            $rowDiscarded = $r['status'] === 'Discarded';
            $rowLetter = $letterOn($r['form_id']);   // Accept / Reject send the committee letter on this program
            $rowResend = $rowLetter && !empty($r['letter_failed']) && in_array($r['status'], ['Accepted', 'Rejected'], true);
            $rowConf = $confState($r);   // confirmed | declined | awaiting | overdue | none
            $rowRemind = $r['status'] === 'Accepted' && $confOn($r['form_id']) && in_array($rowConf, ['awaiting', 'overdue'], true);
            // An awardee who has not already declined can be recorded as declined (also one who had confirmed).
            $rowDecl = $r['status'] === 'Accepted' && $confOn($r['form_id']) && $rowConf !== 'declined';
            $rowPick = $rowOpen || $rowDiscarded || $rowResend || $rowRemind || $rowDecl; ?>
            <tr>
                <td class="pick"><input type="checkbox" class="pick-row" value="<?= (int) $r['id'] ?>" data-letters="<?= $rowLetter ? '1' : '0' ?>"
                    <?= $rowPick ? '' : 'disabled title="Already decided or waiting on the applicant"' ?>></td>
                <td><a class="dl" href="?id=<?= (int) $r['id'] ?>"><?= $h($r['applicant_name'] ?: $r['email']) ?></a>
                    <span class="sub"><?= $h($r['email']) ?></span></td>
                <td><code><?= $h($r['tracking_id']) ?></code></td>
                <td><span class="pill <?= $tone($r['status']) ?>"><?= $h($label($r['status'])) ?></span>
                    <?php if ($rowConf !== 'none'): ?><span class="pill <?= $confTone[$rowConf] ?>"><?= $h($confLabel[$rowConf]) ?></span><?php endif; ?></td>
                <td><?= $h($r['created_at']) ?></td>
                <td>
                <?php if ($rowOpen): ?>
                    <form method="POST" class="rowform" data-letters="<?= $rowLetter ? '1' : '0' ?>"><?= CSRF::getInputField() ?>
                        <input type="hidden" name="action" value="bulk">
                        <input type="hidden" name="ids[]" value="<?= (int) $r['id'] ?>">
                        <select name="bulk_action" aria-label="Set status">
                            <option value="review">Under Review</option>
                            <option value="approve">Accepted</option>
                            <option value="info">Needs information</option>
                            <option value="reject">Rejected</option>
                            <option value="discard">Discard (no email)</option>
                        </select>
                        <input type="text" name="note" placeholder="<?= $rowLetter ? 'Only for Needs information' : 'Note (optional)' ?>">
                        <button type="submit" class="btn-ghost sm">Apply</button>
                    </form>
                <?php elseif ($rowDiscarded): ?>
                    <form method="POST" class="rowform"><?= CSRF::getInputField() ?>
                        <input type="hidden" name="action" value="bulk">
                        <input type="hidden" name="bulk_action" value="restore">
                        <input type="hidden" name="ids[]" value="<?= (int) $r['id'] ?>">
                        <button type="submit" class="btn-ghost sm">Restore</button>
                    </form>
                <?php elseif ($rowResend): ?>
                    <form method="POST" class="rowform"><?= CSRF::getInputField() ?>
                        <input type="hidden" name="action" value="bulk">
                        <input type="hidden" name="bulk_action" value="resend_letter">
                        <input type="hidden" name="ids[]" value="<?= (int) $r['id'] ?>">
                        <span class="unsent">Letter not sent</span>
                        <button type="submit" class="btn-ghost sm">Resend letter</button>
                    </form>
                <?php elseif ($rowRemind || $rowDecl): ?>
                    <?php if ($rowRemind): ?>
                    <form method="POST" class="rowform"><?= CSRF::getInputField() ?>
                        <input type="hidden" name="action" value="bulk">
                        <input type="hidden" name="bulk_action" value="remind_confirm">
                        <input type="hidden" name="ids[]" value="<?= (int) $r['id'] ?>">
                        <button type="submit" class="btn-ghost sm">Send reminder</button>
                    </form>
                    <?php endif; ?>
                    <?php if ($rowDecl): ?>
                    <form method="POST" class="rowform"
                          data-confirm="Mark this awardee as declined? Nothing is emailed and no place is released automatically. If they had confirmed, their travel and stay answers are removed."><?= CSRF::getInputField() ?>
                        <input type="hidden" name="action" value="bulk">
                        <input type="hidden" name="bulk_action" value="mark_declined">
                        <input type="hidden" name="ids[]" value="<?= (int) $r['id'] ?>">
                        <input type="text" name="note" placeholder="Reason (optional)" aria-label="Reason for the decline">
                        <button type="submit" class="btn-ghost sm">Mark declined</button>
                    </form>
                    <?php endif; ?>
                <?php elseif ($r['status'] === 'Accepted' && isset($swagForms[(int) $r['form_id']])): ?>
                    <a class="btn-ghost sm u-text-decoration-none" href="?id=<?= (int) $r['id'] ?>">Dispatch&hellip;</a>
                <?php else: ?><span class="dash">&mdash;</span><?php endif; ?>
                </td></tr>
        <?php endforeach; ?>
        </tbody></table>
        </div>

        <?php if (!$single && $n > $shown): ?>
            <p class="rv-more">Showing the first <?= (int) $shown ?> of <?= $n ?>. Open applications come first.
                <a href="<?= $h('/admin/application-review?' . http_build_query(array_filter(['form' => $f['form_type'], 'status' => $fStatus], 'strlen'))) ?>">View all <?= $n ?> &rarr;</a></p>
        <?php elseif ($single && $pages > 1): ?>
            <nav class="rv-pager" aria-label="Pages">
                <a class="btn-ghost sm<?= $page <= 1 ? ' off' : '' ?> u-text-decoration-none" href="<?= $h($pageUrl($page - 1)) ?>"<?= $page <= 1 ? ' aria-disabled="true" tabindex="-1"' : '' ?>>Previous</a>
                <span>Page <?= $page ?> of <?= $pages ?> &middot; <?= $n ?> applications</span>
                <a class="btn-ghost sm<?= $page >= $pages ? ' off' : '' ?> u-text-decoration-none" href="<?= $h($pageUrl($page + 1)) ?>"<?= $page >= $pages ? ' aria-disabled="true" tabindex="-1"' : '' ?>>Next</a>
            </nav>
        <?php endif; ?>

        <details class="letters"<?= $keepC !== null ? ' open' : '' ?>>
            <summary>Award confirmation <?= AwardConfirmationModel::isOn($CS) ? '<span class="pill st-ok">on</span>' : '<span class="pill st-off">off</span>' ?></summary>
            <form method="POST" class="letterform"><?= CSRF::getInputField() ?>
                <input type="hidden" name="form_id" value="<?= (int) $f['id'] ?>">
                <label class="chk"><input type="checkbox" name="confirm_enabled" value="1" <?= $cChecked ? 'checked' : '' ?>>
                    <span>Turn on for this program: the award letter carries each awardee&rsquo;s private link, where they accept or decline the place and share their travel and stay details.</span></label>

                <div class="field">
                    <label for="cd-<?= (int) $f['id'] ?>">Respond by (IST)</label>
                    <input type="datetime-local" id="cd-<?= (int) $f['id'] ?>" name="confirm_deadline" value="<?= $h($cDeadline) ?>" min="<?= $h($cMin) ?>">
                </div>
                <div class="field">
                    <label for="ci-<?= (int) $f['id'] ?>">Introduction shown on the confirmation page (optional)</label>
                    <textarea id="ci-<?= (int) $f['id'] ?>" name="confirm_intro" rows="3" maxlength="<?= (int) AwardConfirmationModel::INTRO_MAX ?>"><?= $h($cv('confirm_intro', 'intro_text')) ?></textarea>
                </div>
                <div class="field">
                    <label for="cf-<?= (int) $f['id'] ?>">Questions, one per line</label>
                    <textarea id="cf-<?= (int) $f['id'] ?>" name="confirm_fields" rows="9" maxlength="<?= (int) AwardConfirmationModel::FIELDS_MAX_CHARS ?>"><?= $h($cv('confirm_fields', 'fields_text', AwardConfirmationModel::DEFAULT_FIELDS)) ?></textarea>
                </div>

                <p class="hint">Introduction formatting: <code>'''bold'''</code> <code>''italic''</code> <code>[https://example.org link text]</code> <code>* bullet</code> <code># numbered</code> <code>== heading ==</code>. Use &ldquo;Preview confirmation page&rdquo; to see it as an awardee will.<br>
                    Question format: <code>Question | type | required or optional | choices</code>. Types: text, textarea, date, tel, number, email, select (a select needs its choices, separated by commas). To ask a question only for some answers, add a fifth part: <code>Do you need accommodation? | select | required | Yes, No | if Are you local? = No</code> (the earlier question must be a select; leave the choices part empty for other types).
                    The award letter must contain <code>[{confirm_link} Confirm your place]</code> where the link should appear; confirmation can only be turned on once it does, and letters are on.
                    Answers are stored encrypted. Declining only flags the place as free: nothing is released automatically, and you accept whoever you choose.
                    If someone declines by email or phone, use &ldquo;Mark declined&rdquo; on their row to record it.
                    <?php if (!empty($CS['saved_at'])): ?>Last saved <?= $h($CS['saved_at']) ?> by <?= $h($CS['saved_by']) ?>.<?php endif; ?></p>
                <?php if (!$srcReady): ?><p class="hint u-color-var-accent">Add <code>mail.src_reply_to</code> to config.php before turning confirmation on.</p><?php endif; ?>

                <div class="actrow">
                    <button type="submit" name="action" value="save_confirm" class="btn-solid sm">Save confirmation settings</button>
                    <button type="submit" name="action" value="preview_confirm" formtarget="_blank" class="btn-ghost sm">Preview confirmation page</button>
                    <a class="btn-ghost sm u-text-decoration-none" href="?export_confirm=<?= (int) $f['id'] ?>">Download responses (CSV)</a>
                </div>
            </form>
        </details>

        <details class="letters"<?= $keepL !== null ? ' open' : '' ?>>
            <summary>Scholarship letters <?= $lActive ? '<span class="pill st-ok">on</span>' : '<span class="pill st-off">off</span>' ?></summary>
            <form method="POST" class="letterform"><?= CSRF::getInputField() ?>
                <input type="hidden" name="form_id" value="<?= (int) $f['id'] ?>">
                <label class="chk"><input type="checkbox" name="enabled" value="1" <?= $lChecked ? 'checked' : '' ?>>
                    <span>Turn on for this program: Accept emails the award letter and Reject emails the decline letter, instead of the standard status email. One email per decision.</span></label>

                <div class="field">
                    <label for="as-<?= (int) $f['id'] ?>">Award letter: subject</label>
                    <input type="text" id="as-<?= (int) $f['id'] ?>" name="award_subject" maxlength="<?= (int) ScholarshipLetterModel::SUBJECT_MAX ?>"
                           value="<?= $h($lv('award_subject', 'Scholarship award: {event}')) ?>">
                </div>
                <div class="field">
                    <label for="ab-<?= (int) $f['id'] ?>">Award letter: message (what the scholarship covers, next steps)</label>
                    <textarea id="ab-<?= (int) $f['id'] ?>" name="award_body" rows="10" maxlength="<?= (int) ScholarshipLetterModel::BODY_MAX ?>"><?= $h($lv('award_body')) ?></textarea>
                </div>
                <div class="field">
                    <label for="ds-<?= (int) $f['id'] ?>">Decline letter: subject</label>
                    <input type="text" id="ds-<?= (int) $f['id'] ?>" name="decline_subject" maxlength="<?= (int) ScholarshipLetterModel::SUBJECT_MAX ?>"
                           value="<?= $h($lv('decline_subject', 'Your application for {event}')) ?>">
                </div>
                <div class="field">
                    <label for="db-<?= (int) $f['id'] ?>">Decline letter: message (say what happens next, and whether they may apply again)</label>
                    <textarea id="db-<?= (int) $f['id'] ?>" name="decline_body" rows="8" maxlength="<?= (int) ScholarshipLetterModel::BODY_MAX ?>"><?= $h($lv('decline_body')) ?></textarea>
                </div>

                <p class="hint">Each email starts with &ldquo;Dear &lt;applicant name&gt;,&rdquo; and ends with &ldquo;Scholarship Review Committee, Deoband Community Wikimedia&rdquo;; write only what goes between.
                    Replies go to the committee address. Use <code>{event}</code> for the event name.
                    Formatting: <code>'''bold'''</code> <code>''italic''</code> <code>[https://example.org link text]</code> <code>* bullet</code> <code># numbered</code> <code>== heading ==</code>.
                    <?php if (!empty($L['saved_at'])): ?>Last saved <?= $h($L['saved_at']) ?> by <?= $h($L['saved_by']) ?> (version <?= (int) $L['version'] ?>).<?php endif; ?></p>
                <?php if (!$srcReady): ?><p class="hint u-color-var-accent">Add <code>mail.src_reply_to</code> to config.php before turning letters on.</p><?php endif; ?>

                <div class="actrow">
                    <button type="submit" name="action" value="save_letters" class="btn-solid sm">Save letters</button>
                    <button type="submit" name="action" value="preview_award" formtarget="_blank" class="btn-ghost sm">Preview award letter</button>
                    <button type="submit" name="action" value="preview_decline" formtarget="_blank" class="btn-ghost sm">Preview decline letter</button>
                </div>
            </form>
        </details>
        </div>
    </details>
    <?php endforeach; ?>

    <script nonce="<?= Csp::nonce() ?>">
    (function () {
        var bulkForm = document.getElementById('bulkForm');
        var rows = Array.prototype.slice.call(document.querySelectorAll('.pick-row:not(:disabled)'));
        var alls = Array.prototype.slice.call(document.querySelectorAll('.pick-all'));
        var count = document.getElementById('bulkCount');
        var action = document.getElementById('bulkAction');
        var note = document.getElementById('bulkNote');
        var ids = document.getElementById('bulkIdsContainer');

        function picked() { return rows.filter(function (r) { return r.checked; }); }
        function actionable(table) { return Array.prototype.slice.call(table.querySelectorAll('.pick-row:not(:disabled)')); }

        // The bar only appears once something is ticked, in any program.
        function sync() {
            var n = picked().length;
            bulkForm.style.display = n > 0 ? 'flex' : 'none';
            count.textContent = n + ' selected';
            alls.forEach(function (a) {
                var rs = actionable(a.closest('table'));
                var c = rs.filter(function (r) { return r.checked; }).length;
                a.checked = rs.length > 0 && c === rs.length;
                a.indeterminate = c > 0 && c < rs.length;
                a.disabled = rs.length === 0;
            });
        }

        // "Select all" ticks only the rows of its own program that can actually be acted on.
        alls.forEach(function (a) {
            a.addEventListener('change', function () {
                actionable(a.closest('table')).forEach(function (r) { r.checked = a.checked; });
                sync();
            });
        });
        rows.forEach(function (r) { r.addEventListener('change', sync); });

        var ex = document.getElementById('expandAll'), co = document.getElementById('collapseAll');
        if (ex) ex.addEventListener('click', function () {
            document.querySelectorAll('details.prog-group').forEach(function (d) { d.open = true; });
        });
        if (co) co.addEventListener('click', function () {
            document.querySelectorAll('details.prog-group').forEach(function (d) { d.open = false; });
        });

        // Returns false (and says why) if the action needs a message and has none.
        function ok(act, text) {
            if (act === 'info' && text.trim() === '') {
                alert('Say what you need from the applicants.');
                return false;
            }
            return true;
        }

        // n = how many applications, nl = how many of them are on a program with scholarship letters
        // (those get the committee letter right now instead of the standard status email).
        function confirmText(act, n, nl) {
            var plural = n + ' application' + (n === 1 ? '' : 's');
            var mail = nl === 0 ? 'Each applicant is emailed'
                : (nl === n ? 'Each applicant is emailed the committee letter right now (not the status email)'
                            : nl + ' of them are emailed the committee letter right now (the rest get the status email)');
            return {
                approve: 'Accept ' + plural + '? ' + mail + ', they are locked and this cannot be undone.',
                reject: 'Reject ' + plural + '? ' + mail + ', they are locked and this cannot be undone.',
                info: 'Send ' + plural + ' back for more information? Each applicant is emailed your message and a link to update their application.',
                discard: 'Discard ' + plural + '? The applicants are NOT notified. You can restore them later from the Discarded status filter.',
                resend_letter: 'Send the committee letter again to ' + plural + '?',
                remind_confirm: 'Email the confirmation link to ' + plural + '? Anyone who has already answered is skipped.',
                mark_declined: 'Mark ' + plural + ' as declined? Nothing is emailed and no place is released automatically. Any answers from awardees who had confirmed are removed.'
            }[act];
        }

        bulkForm.addEventListener('submit', function (e) {
            var chosen = picked();
            if (chosen.length === 0) { e.preventDefault(); return; }
            if (!action.value) { e.preventDefault(); alert('Choose a status first.'); return; }
            if (!ok(action.value, note.value)) { e.preventDefault(); return; }
            var nl = chosen.filter(function (c) { return c.getAttribute('data-letters') === '1'; }).length;
            var warn = confirmText(action.value, chosen.length, nl);
            if (warn && !confirm(warn)) { e.preventDefault(); return; }

            ids.innerHTML = '';
            chosen.forEach(function (cb) {
                var input = document.createElement('input');
                input.type = 'hidden'; input.name = 'ids[]'; input.value = cb.value;
                ids.appendChild(input);
            });
            var apply = document.getElementById('bulkApply');
            apply.disabled = true; apply.textContent = 'Working…';
        });

        // Per-row Apply uses the same checks. (Restore, Resend, Reminder and Mark declined rows have no dropdown:
        // they submit straight away, and Mark declined asks for its own confirmation.)
        document.querySelectorAll('.rowform').forEach(function (f) {
            f.addEventListener('submit', function (e) {
                var sel = f.querySelector('select');
                if (!sel) return;
                var act = sel.value;
                var t = f.querySelector('input[type=text]');
                if (!ok(act, t ? t.value : '')) { e.preventDefault(); return; }
                var warn = confirmText(act, 1, f.getAttribute('data-letters') === '1' ? 1 : 0);
                if (warn && !confirm(warn)) { e.preventDefault(); }
            });
        });

        sync();
    })();
    </script>
<?php endif; ?>
<?php engage_footer(); ?>
