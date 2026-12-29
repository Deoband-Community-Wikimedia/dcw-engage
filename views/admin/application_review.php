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

/** /admin/application-review: one queue for the responses to every ordinary form. */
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

// Ordinary forms this person may review.
$allForms = array_values(array_filter(
    $formModel->getAllForms(),
    fn($f) => !FormModel::isMembershipType($f['form_type'])
           && !FeedbackModel::isFeedbackRow($f)
           && FormModel::userCanOpen($f)
));
$allowed = [];   // form id => true
foreach ($allForms as $f) $allowed[(int) $f['id']] = true;

// Swag forms (schema "kind": "swag").
$swagForms = [];   // form id => true
foreach ($allForms as $f) {
    $sj = $f['schema_json'] ?? ($f['schema'] ?? []);
    if (is_string($sj)) $sj = json_decode($sj, true) ?: [];
    if (($sj['kind'] ?? '') === 'swag') $swagForms[(int) $f['id']] = true;
}


// Closed forms and test forms are "hidden" programs.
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

// One-time link to give the applicant when the email could not be sent.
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
