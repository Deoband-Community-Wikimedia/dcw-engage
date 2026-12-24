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

// The rest of the page is in application_review/, required in this order because later parts use earlier ones.
require __DIR__ . '/application_review/_emails.php';
require __DIR__ . '/application_review/_program_actions.php';
require __DIR__ . '/application_review/_queue_actions.php';
require __DIR__ . '/application_review/_single_actions.php';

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

require __DIR__ . '/application_review/_export_confirm.php';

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

<?php
require __DIR__ . '/application_review/_banners.php';

if ($app) {
    require __DIR__ . '/application_review/_application.php';
} else {
    require __DIR__ . '/application_review/_queue.php';
}

engage_footer();
