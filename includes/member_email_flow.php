<?php
/** Shared rules for staff emails to members (/admin/email-member and /admin/email-bulk). */
require_once __DIR__ . '/mail/MemberMessageMail.php';
require_once __DIR__ . '/rate_limiter.php';

const EM_SUBJECT_MAX   = 150;
const EM_BODY_MAX      = 5000;
const EM_FILE_MAX      = 2097152;   // 2 MB
const EM_HOURLY_MAX    = 20;
const EM_DOC_OTHER_MAX = 60;
// Live preview requests per account: well above what typing with a 400 ms pause produces.
const EM_PREVIEW_MAX    = 120;
const EM_PREVIEW_WINDOW = 60;   // seconds

/** Subject as it is sent: control characters become spaces, so it cannot carry extra headers. */
function em_clean_subject(string $subject): string
{
    return trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $subject));
}

/** Message as it is sent: one kind of line break, no leading or trailing space. */
function em_clean_message(string $message): string
{
    return trim(str_replace(["\r\n", "\r"], "\n", $message));
}

/** The checks a send and a preview share. */
function em_compose_error(?array $recipient, string $subject, string $message, bool $needSubject = true): string
{
    if (!$recipient) return 'Choose a member first.';
    if (!empty($recipient['struck'])) return 'This member is struck off, so no email can be sent from here.';
    if (!filter_var((string) ($recipient['email'] ?? ''), FILTER_VALIDATE_EMAIL)) {
        return 'There is no valid email address on file for this member, so nothing can be sent.';
    }
    if (($needSubject || $subject !== '') && ($subject === '' || mb_strlen($subject) > EM_SUBJECT_MAX)) {
        return 'Please enter a subject (maximum ' . EM_SUBJECT_MAX . ' characters).';
    }
    if ($message === '' || mb_strlen($message) > EM_BODY_MAX) {
        return 'Please write a message (maximum ' . number_format(EM_BODY_MAX) . ' characters).';
    }
    return '';
}

/** Adds the document type to an attachment and checks it. */
function em_apply_doc_type(array &$att, string $type, string $other): string
{
    if (!array_key_exists($type, MemberMessageMail::documentTypes())) return 'Choose a valid document type.';
    $other = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $other));
    $att['doc_type']  = $type;
    $att['doc_other'] = mb_substr($other, 0, EM_DOC_OTHER_MAX);
    return '';
}

/** Checks the uploaded file and returns [attachment|null, error]. */
function em_read_upload($f): array
{
    if (!is_array($f) || (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return [null, ''];

    $err = (int) $f['error'];
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) return [null, 'That PDF is too large. The limit is 2 MB.'];
    if ($err !== UPLOAD_ERR_OK) return [null, 'The file could not be uploaded. Please try again.'];

    $tmp = (string) ($f['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) return [null, 'The file could not be read. Please try again.'];

    $size = (int) filesize($tmp);
    if ($size <= 0) return [null, 'That file is empty.'];
    if ($size > EM_FILE_MAX) return [null, 'That PDF is too large. The limit is 2 MB.'];

    // The real content must be a PDF, whatever the file is called.
    $fh = fopen($tmp, 'rb');
    $head = $fh ? (string) fread($fh, 5) : '';
    if ($fh) fclose($fh);
    $mime = class_exists('finfo') ? (string) (new finfo(FILEINFO_MIME_TYPE))->file($tmp) : 'application/pdf';
    if ($head !== '%PDF-' || $mime !== 'application/pdf') return [null, 'Only a PDF can be attached.'];

    // The upload's own name, cleaned.
    $orig = basename(str_replace('\\', '/', (string) ($f['name'] ?? '')));
    $base = trim((string) preg_replace('/[^A-Za-z0-9._ -]+/', '_', (string) preg_replace('/\.pdf$/i', '', $orig)), " ._-");
    if ($base === '') $base = 'document';
    $name = mb_substr($base, 0, 70) . '.pdf';

    return [[
        'path' => $tmp,
        'name' => $name,
        'type' => 'application/pdf',
        'size' => $size,
        'sha'  => substr((string) hash_file('sha256', $tmp), 0, 12),
    ], ''];
}

/** The audit text for an email that really went out: the subject, and the PDF's final name, size and a short hash. */
function em_audit_detail(string $recipientName, string $subject, ?array $att): string
{
    $detail = 'Subject: ' . mb_strimwidth($subject, 0, 120, '…')
            . ($att
                ? ' | PDF: ' . MemberMessageMail::attachmentName($recipientName, $att) . ', ' . $att['size'] . ' bytes, sha256 ' . $att['sha']
                : ' | no attachment');
    return mb_strimwidth($detail, 0, 500, '…');
}

/** What the live preview answers: [http status, payload]. */
function em_preview_payload(?array $recipient, string $subjectRaw, string $messageRaw, string $docType, string $docOther, bool $hasFile): array
{
    // Stop before any work on a body that cannot be valid (4 bytes is the most one character takes).
    if (strlen($messageRaw) > EM_BODY_MAX * 4) {
        return [422, ['ok' => false, 'error' => 'Please write a message (maximum ' . number_format(EM_BODY_MAX) . ' characters).']];
    }
    $subject = em_clean_subject($subjectRaw);
    $message = em_clean_message($messageRaw);

    $error = em_compose_error($recipient, $subject, $message, false);
    if ($error !== '') return [422, ['ok' => false, 'error' => $error]];

    $att = null;
    if ($hasFile) {
        $att = [];
        $error = em_apply_doc_type($att, $docType, $docOther);
        if ($error !== '') return [422, ['ok' => false, 'error' => $error]];
    }

    $p = MemberMessageMail::preview((string) $recipient['name'], $subject, $message, $att);
    return [200, ['ok' => true, 'subject' => $subject, 'file' => $p['file'], 'html' => $p['html']]];
}

/** Sends a JSON answer and stops. Never cached. */
function em_json(int $status, array $payload): void
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** Who may use the live preview. */
function em_live_preview_gate(bool $signedIn, bool $roleOk, bool $csrfOk): ?array
{
    if (!$signedIn) return [401, ['ok' => false, 'error' => 'You are signed out. Reload the page and sign in again.']];
    if (!$roleOk)   return [403, ['ok' => false, 'error' => 'You do not have access to this.']];
    if (!$csrfOk)   return [403, ['ok' => false, 'error' => 'Your session expired. Reload the page.']];
    return null;
}

/** Counts one live preview against the account. */
function em_live_preview_throttle(int $adminId): ?array
{
    $rules = [RateLimiter::rule('acct:' . $adminId, EM_PREVIEW_MAX, EM_PREVIEW_WINDOW)];
    $wait = RateLimiter::retryAfter('email_preview', $rules);
    if ($wait > 0) {
        return [429, ['ok' => false, 'error' => 'Too many previews. The preview will update again shortly.', 'retry_after' => $wait]];
    }
    RateLimiter::hit('email_preview', $rules);
    return null;
}

/** POST /admin/email-member?preview=1. */
function em_live_preview_endpoint(): void
{
    require_once __DIR__ . '/auth.php';
    require_once __DIR__ . '/app_log.php';
    require_once __DIR__ . '/../models/MemberMessageModel.php';

    $signedIn = Auth::check();
    $refusal = em_live_preview_gate(
        $signedIn,
        $signedIn && Auth::hasAnyRole(['support_reviewer', 'owner']),
        CSRF::validate($_POST['csrf_token'] ?? '')
    );
    if ($refusal !== null) em_json($refusal[0], $refusal[1]);

    $limited = em_live_preview_throttle((int) ($_SESSION['admin_id'] ?? 0));
    if ($limited !== null) {
        header('Retry-After: ' . $limited[1]['retry_after']);
        em_json($limited[0], $limited[1]);
    }

    try {
        $id = strtoupper(trim((string) ($_POST['member_id'] ?? '')));
        $recipient = MemberMessageModel::isMemberId($id) ? (new MemberMessageModel())->recipientFor($id) : null;
        [$status, $payload] = em_preview_payload(
            $recipient,
            (string) ($_POST['subject'] ?? ''),
            (string) ($_POST['message'] ?? ''),
            (string) ($_POST['doc_type'] ?? ''),
            (string) ($_POST['doc_other'] ?? ''),
            !empty($_POST['has_file'])
        );
    } catch (Throwable $e) {
        // The class only: an exception's own text could carry what was typed.
        app_log('Email preview failed: ' . get_class($e));
        [$status, $payload] = [500, ['ok' => false, 'error' => 'The preview could not be made. Use the Preview button below instead.']];
    }
    em_json($status, $payload);
}
