<?php
require_once __DIR__ . '/../../includes/init.php';
Csp::allowInlineStyles();   // the email preview frame is styled inline
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/app_log.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../includes/member_support_helpers.php';
require_once __DIR__ . '/../../models/MemberBulkMailModel.php';
require_once __DIR__ . '/../../includes/mail/MemberMessageMail.php';
require_once __DIR__ . '/../../includes/member_email_flow.php';   // the PDF checks and limits shared with /admin/email-member
require_once __DIR__ . '/../../includes/unsubscribe.php';         // every announcement ends with an unsubscribe link

/**
 * DCW Engage - email many members (/admin/email-bulk). Owners only.
 *
 * The message is queued with its recipients and sent a few at a time by cron/send_member_bulk.php, so it
 * can take a while to finish. Active members only, one email per address, struck-off members and members who
 * unsubscribed (includes/unsubscribe.php) left out. Every email ends with each member's own unsubscribe link.
 *
 * Audience: a chapter or everyone, optionally narrowed by hand ("Choose recipients": a list with a tick per
 * member, a filter and select all / none). The picked Member IDs are intersected with the audience on the
 * server, so a pick can only remove people, never add them.
 *
 * Optional PDF (up to 2 MB, content checked), named "<member name> - <document type>.pdf" for each member. It is
 * kept until the message is done or cancelled and then deleted. After Preview the PDF has to be chosen again,
 * as on /admin/email-member: a file input cannot be filled in by the page.
 *
 * The audit log records who queued it, the audience, how many people, the subject and the PDF's type, size and
 * short hash, never the text. A queued message can be cancelled; emails already sent cannot be taken back.
 */
requireRole(['owner']);

const EB_SUBJECT_MAX = EM_SUBJECT_MAX;
const EB_BODY_MAX    = EM_BODY_MAX;

$self  = '/admin/email-bulk';
$model = new MemberBulkMailModel();
$error = '';
$preview = null;
$keep = ['subject' => '', 'message' => '', 'audience' => 'all', 'doc_type' => '', 'doc_other' => ''];
$pickMode = false; $picked = null; $audienceSize = 0; $notice = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // A file bigger than the server's post limit empties $_POST and $_FILES altogether.
    if (empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        ms_flash('error', 'That upload was too large for the server. Attach a PDF of 2 MB or less.');
        header('Location: ' . $self); exit;
    }
    if (!ms_csrf_valid()) {
        ms_flash('error', 'Your session expired. Please try again.');
        header('Location: ' . $self); exit;
    }
    $act = (string) ($_POST['act'] ?? '');

    if ($act === 'cancel') {
        $id = (int) ($_POST['id'] ?? 0);
        if ($model->cancel($id)) {
            AuditLog::record('member.bulk_email_cancelled', Auth::id(), (string) Auth::email(), 'bulk #' . $id, null);
            ms_flash('ok', 'Cancelled. Emails already sent stay sent.');
        } else {
            ms_flash('error', 'That message is no longer queued.');
        }
        header('Location: ' . $self); exit;
    }

    // Mailing many members needs a sign-in or password confirmation that is still recent (Auth::requireSensitiveAuth()). Asked at Preview, so a
    // PDF chosen there is only lost once (a chosen file cannot be carried through the confirm page), and again at Queue
    // if it is no longer recent. Cancel is not gated: it only stops mail. Choosing recipients changes nothing.
    if ($act === 'preview' || $act === 'queue') {
        Auth::requireSensitiveAuth();
    }

    $subject  = em_clean_subject((string) ($_POST['subject'] ?? ''));
    $message  = em_clean_message((string) ($_POST['message'] ?? ''));
    $audience = (string) ($_POST['audience'] ?? '');
    $docType  = (string) ($_POST['doc_type'] ?? '');
    $docOther = (string) ($_POST['doc_other'] ?? '');
    $keep = ['subject' => $subject, 'message' => $message, 'audience' => $audience, 'doc_type' => $docType, 'doc_other' => $docOther];

    // Recipients: everyone in the audience, or the ticked ones. The list is tied to the audience it was made for.
    $audienceOk = isset(MemberBulkMailModel::audiences()[$audience]);
    $wantsPick  = ($act === 'list') || (($_POST['mode'] ?? '') === 'picked' && $act !== 'everyone');
    if ($wantsPick && $act !== 'list' && (string) ($_POST['pick_audience'] ?? '') !== $audience) {
        $wantsPick = false;
        $notice = 'The audience changed, so the list of members was reset to everyone in it.';
    }
    $pickMode = $wantsPick && $audienceOk;
    $picked   = null;
    if ($pickMode) {
        $picked = $act === 'list'
            ? array_column($model->recipients($audience), 'member_id')
            : array_values(array_unique(array_filter(array_map('strval', (array) ($_POST['pick'] ?? [])), 'is_string')));
    }
    $audienceSize = $audienceOk ? count($model->recipients($audience)) : 0;
    $people = $audienceOk ? $model->recipients($audience, $picked) : [];

    if ($act === 'list' || $act === 'everyone') {
        // Only changes what the form shows. Nothing is validated or queued.
        if ($act === 'list' && !$audienceOk) { $error = 'Choose who should receive it.'; $pickMode = false; }
    } elseif (!$audienceOk) {
        $error = 'Choose who should receive it.';
    } elseif ($subject === '' || mb_strlen($subject) > EB_SUBJECT_MAX) {
        $error = 'Please enter a subject (maximum ' . EB_SUBJECT_MAX . ' characters).';
    } elseif ($message === '' || mb_strlen($message) > EB_BODY_MAX) {
        $error = 'Please write a message (maximum ' . number_format(EB_BODY_MAX) . ' characters).';
    } elseif (!$people) {
        $error = $pickMode ? 'Tick at least one member.' : 'That audience has no one to email.';
    } else {
        [$att, $fileError] = em_read_upload($_FILES['attachment'] ?? null);
        if ($fileError === '' && $att) $fileError = em_apply_doc_type($att, $docType, $docOther);
        if ($fileError !== '') {
            $error = $fileError;
        } elseif ($act === 'preview') {
            // The preview shows the footer as sent, with a sample link (a real one for a made-up Member ID).
            try { $sample = BulkUnsubscribe::url('A00000000'); }
            catch (Throwable $e) { $sample = CoreMail::appUrl() . '/unsubscribe?m=A00000000&t=sample'; }
            $p = MemberMessageMail::preview('Member Name', $subject, $message, $att, $sample);
            $preview = ['html' => $p['html'], 'count' => count($people), 'file' => $att ? $p['file'] : ''];
        } elseif ($act === 'queue') {
            if (!$model->optoutReady() || !BulkUnsubscribe::available()) {
                // Every announcement carries an unsubscribe link, so queueing without a working one is refused.
                $error = 'Announcements need an unsubscribe link. Run php bin/migrate.php up on the server, and check the encryption key on Technical diagnostics.';
            } elseif (!ms_submit_once()) { header('Location: ' . $self); exit; }   // double click: only the first counts
            else try {
                [$id, $n] = $model->queue($subject, $message, $audience, (string) Auth::email(), $att, $picked);
                AuditLog::record('member.bulk_email_queued', Auth::id(), (string) Auth::email(), 'bulk #' . $id,
                    mb_strimwidth("Audience: $audience, $n recipients" . ($pickMode ? " (picked from $audienceSize)" : '')
                        . ($att ? ', PDF: ' . MemberMessageMail::attachmentName('Member Name', $att) . ' (' . $att['size'] . ' bytes, sha256 ' . $att['sha'] . ')' : '')
                        . ". Subject: $subject", 0, 500, '…'));
                ms_flash('ok', "Queued for $n members. They are sent a few at a time, so it may take a while to finish.");
                header('Location: ' . $self); exit;
            } catch (Throwable $e) {
                app_log('Bulk email queue failed: ' . $e->getMessage());
                $error = 'It could not be queued. Please try again' . ($att ? ', and attach the PDF again.' : '.');
            }
        }
    }
}

$recent = $model->recent();
engage_header([
    'title'   => 'Email many members',
    'heading' => 'Email many members',
    'lead'    => 'Queue one message to a group of members. It is sent slowly in the background.',
    'wide'    => true,
    'back'    => ['Email a member', '/admin/email-member'],
]);
echo ms_flash_html();
?>
        <section class="ms-card">
            <?php if ($error !== ''): ?><div class="ms-error" role="alert"><?= ms_e($error) ?></div><?php endif; ?>
            <?php if ($notice !== ''): ?><div class="ms-ok" role="status"><?= ms_e($notice) ?></div><?php endif; ?>
            <form method="post" action="<?= ms_e($self) ?>" enctype="multipart/form-data" class="ms-form" autocomplete="off" id="eb-form">
                <?= ms_csrf_field() ?>
                <label for="eb-aud">Who receives it</label>
                <select id="eb-aud" name="audience">
<?php foreach (MemberBulkMailModel::audiences() as $k => $label): ?>
                    <option value="<?= ms_e($k) ?>"<?= $keep['audience'] === $k ? ' selected' : '' ?>><?= ms_e($label) ?></option>
<?php endforeach; ?>
                </select>
                <p class="ms-meta">Active members only, one email per address. Struck-off members and members who unsubscribed (<?= count($model->optedOutIds()) ?> so far) are left out. Each email ends with an unsubscribe link. You can narrow the group to chosen members below.</p>

                <label for="eb-subject">Subject</label>
                <input type="text" id="eb-subject" name="subject" maxlength="<?= (int) EB_SUBJECT_MAX ?>" required value="<?= ms_e($keep['subject']) ?>">

                <label for="eb-message">Message</label>
                <textarea id="eb-message" name="message" rows="9" maxlength="<?= (int) EB_BODY_MAX ?>" required><?= ms_e($keep['message']) ?></textarea>
                <p class="ms-meta">Plain text with a few marks: <code>**bold**</code>, <code>*italic*</code>, lines starting with <code>- </code> or <code>1. </code> for lists, and <code>[text](https://example.org)</code> for a link. Each email greets the member by name.</p>

                <label for="eb-file">PDF (optional)</label>
                <input type="file" id="eb-file" name="attachment" accept="application/pdf,.pdf">
                <p class="ms-meta">One PDF, up to 2 MB, sent to everyone and named with each member's name. It is kept only until the message is finished or cancelled. Choose it again after a preview.</p>

                <label for="eb-doc">Document type (names the attachment)</label>
                <select id="eb-doc" name="doc_type">
<?php foreach (MemberMessageMail::documentTypes() as $k => $label): ?>
                    <option value="<?= ms_e($k) ?>"<?= $keep['doc_type'] === $k ? ' selected' : '' ?>><?= ms_e($label) ?></option>
<?php endforeach; ?>
                </select>
                <label for="eb-other">Document name (only for “Other”)</label>
                <input type="text" id="eb-other" name="doc_other" maxlength="<?= (int) EM_DOC_OTHER_MAX ?>" value="<?= ms_e($keep['doc_other']) ?>">

<?php if ($pickMode):
    $everyone = $model->recipients($keep['audience']);
    $ticked = array_flip((array) $picked); ?>
                <input type="hidden" name="mode" value="picked">
                <input type="hidden" name="pick_audience" value="<?= ms_e($keep['audience']) ?>">
                <fieldset class="eb-pick">
                    <legend>Choose recipients</legend>
                    <div class="eb-tools" id="eb-tools" hidden>
                        <label for="eb-filter">Filter by name or Member ID</label>
                        <input type="search" id="eb-filter" autocomplete="off">
                        <button type="button" class="btn-neutral" id="eb-all">Select all shown</button>
                        <button type="button" class="btn-neutral" id="eb-none">Clear all shown</button>
                    </div>
                    <p class="ms-meta" id="eb-count" role="status"><?= count($picked) ?> of <?= count($everyone) ?> selected</p>
                    <div class="ms-scroll eb-list">
                    <table class="ms-table">
                        <thead><tr><th>Send</th><th>Name</th><th>Member ID</th></tr></thead>
                        <tbody>
<?php foreach ($everyone as $i => $p): ?>
                            <tr data-search="<?= ms_e(mb_strtolower($p['name'] . ' ' . $p['member_id'])) ?>">
                                <td><input type="checkbox" name="pick[]" id="pk-<?= (int) $i ?>" value="<?= ms_e($p['member_id']) ?>"<?= isset($ticked[$p['member_id']]) ? ' checked' : '' ?>></td>
                                <td><label for="pk-<?= (int) $i ?>"><?= ms_e($p['name'] !== '' ? $p['name'] : '—') ?></label></td>
                                <td><?= ms_e($p['member_id']) ?></td>
                            </tr>
<?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                </fieldset>
<?php endif; ?>

                <div class="ms-actions">
                    <button type="submit" name="act" value="preview" class="btn-neutral">Preview</button>
<?php if ($preview): ?>
                    <button type="submit" name="act" value="queue" class="btn-ok"
                            data-confirm="<?= ms_e('Queue this email for ' . $preview['count'] . ' members? Sent emails cannot be taken back.') ?>">Queue for <?= (int) $preview['count'] ?> members</button>
<?php endif; ?>
<?php if ($pickMode): ?>
                    <button type="submit" name="act" value="everyone" class="btn-neutral">Use everyone in the audience</button>
<?php else: ?>
                    <button type="submit" name="act" value="list" class="btn-neutral">Choose recipients</button>
<?php endif; ?>
                </div>
            </form>
        </section>
        <script src="<?= ms_e(engage_asset('/assets/js/email-bulk.js')) ?>" defer></script>

<?php if ($preview): ?>
        <section class="ms-card">
            <div class="panel-head"><h2>Preview</h2><p>Sent to <?= (int) $preview['count'] ?> members. Each one sees their own name. Nothing is queued until you press the Queue button<?= $preview['file'] !== '' ? '. Choose the PDF again before queueing; each member gets it named like &ldquo;' . ms_e($preview['file']) . '&rdquo;' : '' ?>.</p></div>
            <iframe class="em-frame" title="Email preview" sandbox="" srcdoc="<?= ms_e($preview['html']) ?>"></iframe>
        </section>
<?php endif; ?>

        <section class="ms-card">
            <div class="panel-head"><h2>Recent</h2></div>
<?php if (!$recent): ?>
            <div class="empty-note">Nothing has been queued yet.</div>
<?php else: ?>
            <div class="ms-scroll">
            <table class="ms-table">
                <thead><tr><th>Subject</th><th>Audience</th><th>Queued by</th><th>Progress</th><th></th></tr></thead>
                <tbody>
<?php foreach ($recent as $b): ?>
                    <tr>
                        <td><?= ms_e($b['subject']) ?><small class="ms-waiting"><?= ms_e($b['created_at']) ?></small></td>
                        <td><?= ms_e(MemberBulkMailModel::audiences()[$b['audience']] ?? $b['audience']) ?></td>
                        <td><?= ms_e($b['created_by']) ?></td>
                        <td>
                            <?= ms_e(ucfirst($b['status'])) ?>: <?= (int) $b['sent'] ?> of <?= (int) $b['total'] ?> sent
                            <?php if ((int) $b['failed'] > 0): ?>, <?= (int) $b['failed'] ?> failed<?php endif; ?>
                            <?php if ((int) $b['skipped'] > 0): ?>, <?= (int) $b['skipped'] ?> skipped<?php endif; ?>
                        </td>
                        <td>
<?php if ($b['status'] === 'queued'): ?>
                            <form method="post" action="<?= ms_e($self) ?>" class="u-display-inline">
                                <?= ms_csrf_field() ?>
                                <input type="hidden" name="act" value="cancel">
                                <input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
                                <button type="submit" class="btn-neutral">Cancel</button>
                            </form>
<?php endif; ?>
                        </td>
                    </tr>
<?php endforeach; ?>
                </tbody>
            </table>
            </div>
<?php endif; ?>
        </section>
<?php engage_footer(); ?>
