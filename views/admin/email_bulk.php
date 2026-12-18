<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/app_log.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../includes/member_support_helpers.php';
require_once __DIR__ . '/../../models/MemberBulkMailModel.php';
require_once __DIR__ . '/../../includes/mail/MemberMessageMail.php';

/**
 * DCW Engage - email many members (/admin/email-bulk). Owners only.
 *
 * The message is queued with its recipients and sent a few at a time by cron/send_member_bulk.php, so it
 * can take a while to finish. Active members only, one email per address, struck-off members left out.
 * Text only, no attachment. The audit log records who queued it, the audience and the subject, never the
 * text. A queued message can be cancelled; emails already sent cannot be taken back.
 */
requireRole(['owner']);

const EB_SUBJECT_MAX = 150;
const EB_BODY_MAX    = 5000;

$self  = '/admin/email-bulk';
$model = new MemberBulkMailModel();
$error = '';
$preview = null;
$keep = ['subject' => '', 'message' => '', 'audience' => 'all'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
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

    $subject  = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) ($_POST['subject'] ?? '')));
    $message  = trim(str_replace(["\r\n", "\r"], "\n", (string) ($_POST['message'] ?? '')));
    $audience = (string) ($_POST['audience'] ?? '');
    $keep = ['subject' => $subject, 'message' => $message, 'audience' => $audience];
    $people = $model->recipients($audience);

    if (!isset(MemberBulkMailModel::audiences()[$audience])) {
        $error = 'Choose who should receive it.';
    } elseif ($subject === '' || mb_strlen($subject) > EB_SUBJECT_MAX) {
        $error = 'Please enter a subject (maximum ' . EB_SUBJECT_MAX . ' characters).';
    } elseif ($message === '' || mb_strlen($message) > EB_BODY_MAX) {
        $error = 'Please write a message (maximum ' . number_format(EB_BODY_MAX) . ' characters).';
    } elseif (!$people) {
        $error = 'That audience has no one to email.';
    } elseif ($act === 'preview') {
        $p = MemberMessageMail::preview('Member Name', $subject, $message, null);
        $preview = ['html' => $p['html'], 'count' => count($people)];
    } elseif ($act === 'queue') {
        if (!ms_submit_once()) { header('Location: ' . $self); exit; }   // double click: only the first counts
        try {
            [$id, $n] = $model->queue($subject, $message, $audience, (string) Auth::email());
            AuditLog::record('member.bulk_email_queued', Auth::id(), (string) Auth::email(), 'bulk #' . $id,
                mb_strimwidth("Audience: $audience, $n recipients. Subject: $subject", 0, 500, '…'));
            ms_flash('ok', "Queued for $n members. They are sent a few at a time, so it may take a while to finish.");
            header('Location: ' . $self); exit;
        } catch (Throwable $e) {
            app_log('Bulk email queue failed: ' . $e->getMessage());
            $error = 'It could not be queued. Please try again.';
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
            <form method="post" action="<?= ms_e($self) ?>" class="ms-form" autocomplete="off">
                <?= ms_csrf_field() ?>
                <label for="eb-aud">Who receives it</label>
                <select id="eb-aud" name="audience">
<?php foreach (MemberBulkMailModel::audiences() as $k => $label): ?>
                    <option value="<?= ms_e($k) ?>"<?= $keep['audience'] === $k ? ' selected' : '' ?>><?= ms_e($label) ?></option>
<?php endforeach; ?>
                </select>
                <p class="ms-meta">Active members only, one email per address. Struck-off members are left out.</p>

                <label for="eb-subject">Subject</label>
                <input type="text" id="eb-subject" name="subject" maxlength="<?= (int) EB_SUBJECT_MAX ?>" required value="<?= ms_e($keep['subject']) ?>">

                <label for="eb-message">Message</label>
                <textarea id="eb-message" name="message" rows="9" maxlength="<?= (int) EB_BODY_MAX ?>" required><?= ms_e($keep['message']) ?></textarea>
                <p class="ms-meta">Plain text. Each email greets the member by name. No attachment.</p>

                <div class="ms-actions">
                    <button type="submit" name="act" value="preview" class="btn-neutral">Preview</button>
<?php if ($preview): ?>
                    <button type="submit" name="act" value="queue" class="btn-ok"
                            onclick="return confirm(<?= ms_e(json_encode('Queue this email for ' . $preview['count'] . ' members? Sent emails cannot be taken back.')) ?>);">Queue for <?= (int) $preview['count'] ?> members</button>
<?php endif; ?>
                </div>
            </form>
        </section>

<?php if ($preview): ?>
        <section class="ms-card">
            <div class="panel-head"><h2>Preview</h2><p>Sent to <?= (int) $preview['count'] ?> members. Each one sees their own name. Nothing is queued until you press the Queue button.</p></div>
            <iframe title="Email preview" sandbox="" srcdoc="<?= ms_e($preview['html']) ?>"
                    style="width:100%; height:640px; border:1px solid var(--line, #dde2ea); border-radius:8px; background:#fff;"></iframe>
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
                            <form method="post" action="<?= ms_e($self) ?>" style="display:inline">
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
