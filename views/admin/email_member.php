<?php
require_once __DIR__ . '/../../includes/init.php';
Csp::allowInlineStyles();   // the email preview frame is styled inline
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/app_log.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../includes/member_support_helpers.php';   // ms_* helpers: CSRF, flash, double-click guard
require_once __DIR__ . '/../../models/MemberModel.php';                // MemberModel::CHAPTER_NAMES only
require_once __DIR__ . '/../../models/MemberMessageModel.php';
require_once __DIR__ . '/../../includes/mail/MemberMessageMail.php';
require_once __DIR__ . '/../../includes/member_email_flow.php';        // EM_* limits and the compose, upload and preview rules

/**
 * DCW Engage - email a member (/admin/email-member).
 *
 * A support reviewer or owner finds a member by name, Member ID or Wikimedia username, writes a subject and a
 * message, optionally attaches ONE PDF (for example a support letter), and the email goes to the member's inbox.
 *
 * Rules:
 *   - The member's address is never shown or typed: it is looked up on the server from the Member ID.
 *   - No Reply-To. The email tells the member to sign in and write to DCW Support instead.
 *   - The PDF is read from PHP's temporary upload file while the email is sent. It is never moved, copied or
 *     stored; PHP deletes it when the request ends. Only a PDF up to 2 MB is accepted: its real content is
 *     checked, not just the file name. (It is not virus-scanned, so keep this page to people you trust.)
 *   - A struck-off member is shown in the search but cannot be emailed.
 *   - At most EM_HOURLY_MAX emails per person per hour (counted from the audit log).
 *   - A send is only reported as done when the mailer says it really went out. On a failure the typed text is
 *     kept, but the file is not (nothing is stored), so the PDF has to be attached again.
 *   - The attachment is named "<Member name> - <Document type>.pdf" from the Document type dropdown (or the typed
 *     name for "Other"); the uploaded file's own name is ignored. doc_type is checked against
 *     MemberMessageMail::documentTypes() and doc_other is trimmed to EM_DOC_OTHER_MAX characters.
 *   - The audit log records who, which Member ID, the subject, and the PDF's final sent name (the name the member
 *     received), size and a short hash. It never records the message text or the file.
 *
 * Live preview: the page's script posts the typed text to /admin/email-member?preview=1 (a pause after typing),
 *   and shows the answer in a sandboxed frame. It uses the same builder as the send, writes no audit row, logs no
 *   message text and does not count towards EM_HOURLY_MAX. A chosen PDF is not uploaded for it. The Preview
 *   button below still works without JavaScript.
 *
 * Role check: support_reviewer or owner (the same as Goodies).
 */
// The live preview answers JSON (401/403 instead of a redirect), so it runs before the page's own sign-in check.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['preview'] ?? '') === '1') {
    em_live_preview_endpoint();   // sends its answer and stops
}
requireRole(['support_reviewer', 'owner']);

$self  = '/admin/email-member';
$model = new MemberMessageModel();
$preview = null;   // set by the Preview button: ['subject', 'html', 'file']

$error = '';
$keep  = ['subject' => '', 'message' => ''];
$selectedId = strtoupper(trim((string) ($_GET['member'] ?? $_POST['member_id'] ?? '')));
$q = trim((string) ($_GET['q'] ?? $_POST['q'] ?? ''));
if (mb_strlen($q) > 100) $q = mb_substr($q, 0, 100);
$back = $self . ($selectedId !== '' ? '?member=' . rawurlencode($selectedId) . ($q !== '' ? '&q=' . rawurlencode($q) : '') : '');

// ---------------------------------------------------------------- send (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // A file bigger than the server's post limit empties $_POST and $_FILES altogether.
    if (empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        ms_flash('error', 'That upload was too large for the server. Attach a PDF of 2 MB or less.');
        header('Location: ' . $self); exit;
    }
    if (!ms_csrf_valid()) {
        ms_flash('error', 'Your session expired. Please try again.');
        header('Location: ' . $back); exit;
    }
    // A double click fires two valid requests. Only the first gets through: an email cannot be taken back.
    if (!isset($_POST['preview']) && !ms_submit_once()) {
        header('Location: ' . $back); exit;
    }

    $subject = em_clean_subject((string) ($_POST['subject'] ?? ''));
    $message = em_clean_message((string) ($_POST['message'] ?? ''));
    $keep = ['subject' => $subject, 'message' => $message];

    $recipient = MemberMessageModel::isMemberId($selectedId) ? $model->recipientFor($selectedId) : null;
    $me = (string) Auth::email();

    $docType  = (string) ($_POST['doc_type'] ?? '');
    $docOther = (string) ($_POST['doc_other'] ?? '');

    if (($composeError = em_compose_error($recipient, $subject, $message)) !== '') {
        $error = $composeError;
    } elseif (isset($_POST['preview'])) {
        // Preview only: nothing is sent or stored, and the PDF has to be chosen again before sending.
        [$att, $fileError] = em_read_upload($_FILES['attachment'] ?? null);
        if ($fileError === '' && $att) $fileError = em_apply_doc_type($att, $docType, $docOther);
        if ($fileError !== '') {
            $error = $fileError;
        } else {
            $p = MemberMessageMail::preview($recipient['name'], $subject, $message, $att);
            $preview = ['subject' => $subject, 'html' => $p['html'], 'file' => $p['file']];
        }
    } elseif ($model->recentSendCount($me) >= EM_HOURLY_MAX) {
        $error = 'You have already sent ' . EM_HOURLY_MAX . ' emails in the last hour. Please try again a little later.';
    } else {
        [$att, $fileError] = em_read_upload($_FILES['attachment'] ?? null);
        if ($fileError === '' && $att) $fileError = em_apply_doc_type($att, $docType, $docOther);
        if ($fileError !== '') {
            $error = $fileError;
        } else {
            try {
                $sent = MemberMessageMail::send($recipient['email'], $recipient['name'], $subject, $message, $att);
            } catch (Throwable $e) {
                app_log("Member email failed for {$recipient['member_id']}: " . $e->getMessage());
                $sent = false;
            }

            if ($sent) {
                AuditLog::record(MemberMessageModel::AUDIT_ACTION, Auth::id(), $me, $recipient['member_id'], em_audit_detail($recipient['name'], $subject, $att));
                ms_flash('ok', 'Email sent to ' . ($recipient['name'] !== '' ? $recipient['name'] . ' ' : '') . '(' . $recipient['member_id'] . ').'
                    . ($att ? ' The PDF was attached and has not been stored.' : ''));
                header('Location: ' . $self); exit;
            }
            $error = 'The email could not be sent. Please try again in a moment' . ($att ? ', and attach the PDF again.' : '.');
        }
    }
}

// ---------------------------------------------------------------- page
$results = mb_strlen($q) >= 2 ? $model->search($q) : [];
$selected = (MemberMessageModel::isMemberId($selectedId)) ? $model->recipientFor($selectedId) : null;
$chapterLabel = fn(array $keys) => implode(', ', array_map(fn($k) => MemberModel::CHAPTER_NAMES[$k] ?? $k, $keys));

engage_header([
    'title'   => 'Email a member',
    'heading' => 'Email a member',
    'lead'    => 'Send a message to a member, with an optional PDF such as a support letter. Their address is never shown.',
    'slim'    => true,
    'wide'    => true,
    'crumbs'  => [['Workspace', '/admin/dashboard'], ['Email a member']],
]);
echo ms_flash_html();
?>
        <section class="ms-card">
            <div class="panel-head">
                <h2>Find a member</h2>
<?php if (Auth::isOwner()): ?>
                <p><a href="/admin/email-bulk">Email many members at once &rarr;</a></p>
<?php endif; ?>
                <p>Search by name, Member ID or Wikimedia username.</p>
            </div>
            <form method="get" action="<?= ms_e($self) ?>" class="ms-form ms-filters" role="search">
                <input type="search" name="q" value="<?= ms_e($q) ?>" maxlength="100" autocomplete="off"
                       placeholder="Name, Member ID or username" aria-label="Search members">
                <button type="submit" class="btn-neutral">Search</button>
            </form>

            <?php if ($q !== '' && mb_strlen($q) < 2): ?>
                <p class="ms-meta">Type at least 2 characters.</p>
            <?php elseif ($q !== '' && !$results): ?>
                <div class="empty-note">No member matches &ldquo;<?= ms_e($q) ?>&rdquo;.</div>
            <?php elseif ($results): ?>
                <div class="ms-scroll">
                <table class="ms-table">
                    <thead><tr><th>Name</th><th>Member ID</th><th>Chapters</th><th>Membership</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($results as $p): ?>
                        <tr>
                            <td><?= ms_e($p['name'] !== '' ? $p['name'] : '—') ?><?= $p['username'] !== '' ? '<small class="ms-waiting">' . ms_e($p['username']) . '</small>' : '' ?></td>
                            <td><?= ms_e($p['member_id']) ?></td>
                            <td><?= ms_e($chapterLabel($p['chapters'])) ?></td>
                            <td>
                                <?php if ($p['struck']): ?>
                                    <span class="pill u-tone-var-accent-b91c1c">Struck off</span>
                                <?php else: ?>
                                    <span class="pill" data-css="--tone: <?= $p['active'] ? 'var(--leaf-dark, #15803d)' : 'var(--slate, #6b7280)' ?>;"><?= $p['active'] ? 'Active' : 'Expired' ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($p['struck']): ?>
                                    <span class="ms-meta">Cannot be emailed</span>
                                <?php else: ?>
                                    <a href="<?= ms_e($self . '?member=' . rawurlencode($p['member_id']) . '&q=' . rawurlencode($q)) ?>">Write &rarr;</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            <?php endif; ?>
        </section>

<?php if ($selectedId !== '' && !$selected): ?>
        <section class="ms-card"><div class="empty-note">No member has that Member ID.</div></section>

<?php elseif ($selected && $selected['struck']): ?>
        <section class="ms-card"><div class="empty-note"><?= ms_e($selected['name'] !== '' ? $selected['name'] : $selected['member_id']) ?> is struck off, so no email can be sent from here.</div></section>

<?php elseif ($selected):
    $toLabel = ($selected['name'] !== '' ? $selected['name'] : 'this member') . ' (' . $selected['member_id'] . ')'; ?>
        <section class="ms-card">
            <div class="panel-head">
                <h2>Write to <?= ms_e($toLabel) ?></h2>
                <p>The email says it comes from the DCW team and tells the member to sign in and write to DCW Support for further help. Replies are not collected.</p>
            </div>
            <?php if ($error !== ''): ?><div class="ms-error" role="alert"><?= ms_e($error) ?></div><?php endif; ?>
            <form method="post" action="<?= ms_e($self) ?>" enctype="multipart/form-data" class="ms-form" autocomplete="off"
                  id="em-form" data-preview-url="<?= ms_e($self . '?preview=1') ?>">
                <?= ms_csrf_field() ?>
                <input type="hidden" name="member_id" value="<?= ms_e($selected['member_id']) ?>">
                <input type="hidden" name="q" value="<?= ms_e($q) ?>">

                <label for="em-subject">Subject</label>
                <input type="text" id="em-subject" name="subject" maxlength="<?= (int) EM_SUBJECT_MAX ?>" required
                       value="<?= ms_e($keep['subject']) ?>">

                <label for="em-message">Message</label>
                <div class="em-toolbar" id="em-toolbar" role="toolbar" aria-label="Formatting" aria-controls="em-message" hidden>
                    <button type="button" data-em="bold" aria-label="Bold" title="Bold"><strong>B</strong></button>
                    <button type="button" data-em="italic" aria-label="Italic" title="Italic"><em>I</em></button>
                    <button type="button" data-em="bullets" aria-label="Bulleted list" title="Bulleted list">&bull; List</button>
                    <button type="button" data-em="numbers" aria-label="Numbered list" title="Numbered list">1. List</button>
                    <button type="button" data-em="link" aria-label="Link" title="Link">Link</button>
                </div>
                <textarea id="em-message" name="message" rows="9" maxlength="<?= (int) EM_BODY_MAX ?>" required aria-describedby="em-message-help"><?= ms_e($keep['message']) ?></textarea>
                <p class="ms-meta" id="em-message-help">Plain text with a few marks: <code>**bold**</code>, <code>*italic*</code>, lines starting with <code>- </code> or <code>1. </code> for lists, and <code>[text](https://example.org)</code> for a link (https: or mailto: only). The email greets the member by name. The preview below updates as you type.</p>

                <label for="em-file">PDF (optional)</label>
                <input type="file" id="em-file" name="attachment" accept="application/pdf,.pdf">
                <p class="ms-meta">One PDF, up to 2 MB. It is sent with the email and is not saved on the server.</p>

                <label for="em-doc">Document type (names the attachment)</label>
                <select id="em-doc" name="doc_type">
<?php foreach (MemberMessageMail::documentTypes() as $k => $label): ?>
                    <option value="<?= ms_e($k) ?>"<?= ($_POST['doc_type'] ?? '') === $k ? ' selected' : '' ?>><?= ms_e($label) ?></option>
<?php endforeach; ?>
                </select>
                <div id="em-other-wrap">
                    <label for="em-other">Document name (only for “Other”)</label>
                    <input type="text" id="em-other" name="doc_other" maxlength="<?= (int) EM_DOC_OTHER_MAX ?>" value="<?= ms_e((string) ($_POST['doc_other'] ?? '')) ?>">
                </div>

                <div class="ms-actions">
                    <button type="submit" name="preview" value="1" class="btn-neutral">Preview</button>
                    <button type="submit" class="btn-ok"
                            data-confirm="<?= ms_e('Send this email to ' . $toLabel . ' now? It cannot be taken back.') ?>">Send email</button>
                </div>
            </form>
        </section>

        <section class="ms-card" id="em-live" aria-labelledby="em-live-h" hidden>
            <div class="panel-head">
                <h2 id="em-live-h">Preview</h2>
                <p class="ms-meta" id="em-live-note">Updates as you type. Nothing is sent. A chosen PDF shows here as its attachment name only.</p>
            </div>
            <div class="ms-error" id="em-live-error" role="alert" hidden></div>
            <p class="ms-meta" id="em-live-subject-row" hidden><strong>Subject:</strong> <span id="em-live-subject"></span></p>
            <p class="ms-meta" id="em-live-file-row" hidden><strong>Attachment name:</strong> <span id="em-live-file"></span></p>
            <iframe id="em-live-frame" class="em-frame" title="Email preview" sandbox=""></iframe>
        </section>
        <script src="<?= ms_e(engage_asset('/assets/js/email-member.js')) ?>" defer></script>

<?php if ($preview): ?>
        <section class="ms-card">
            <div class="panel-head">
                <h2>Preview</h2>
                <p>This is how the email will look. Nothing has been sent<?= $preview['file'] !== '' ? '. Choose the PDF again before sending; it is not kept' : '' ?>.</p>
            </div>
            <p class="ms-meta"><strong>Subject:</strong> <?= ms_e($preview['subject']) ?></p>
<?php if ($preview['file'] !== ''): ?>
            <p class="ms-meta"><strong>Attachment name:</strong> <?= ms_e($preview['file']) ?></p>
<?php endif; ?>
            <iframe class="em-frame" title="Email preview" sandbox="" srcdoc="<?= ms_e($preview['html']) ?>"></iframe>
        </section>
<?php endif; ?>
<?php endif; ?>
<?php engage_footer(); ?>
