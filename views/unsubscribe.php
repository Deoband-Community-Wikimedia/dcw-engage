<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/rate_limiter.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/unsubscribe.php';
require_once __DIR__ . '/../models/MemberBulkMailModel.php';
require_once __DIR__ . '/../includes/engage_page.php';

/**
 * DCW Engage - unsubscribe from bulk announcements (/unsubscribe?m=<Member ID>&t=<token>).
 *
 * Public: the link in an announcement email is the only way in. The signed token (includes/unsubscribe.php) is the
 * proof, so there is no sign-in and no CSRF field: a request without the right token for that Member ID changes nothing.
 *
 *   GET   shows the choice. It never changes anything, so a mail scanner that opens the link does not unsubscribe anyone.
 *   POST  action=unsubscribe | resubscribe, from the buttons on this page.
 *   POST  List-Unsubscribe=One-Click, which Gmail, Yahoo and others send for their own "Unsubscribe" button (RFC 8058).
 *
 * Only announcements are affected. Emails about the member's own account (sign-in codes, reminders, membership and
 * reimbursement mail) and one-to-one messages from staff keep coming, and the page says so.
 *
 * A bad or missing token gets one plain "not valid" page (400), the same for every reason, so it cannot be used to
 * find out which Member IDs exist. Requests per IP are limited.
 */
$memberId = BulkUnsubscribe::cleanId((string) ($_GET['m'] ?? $_POST['m'] ?? ''));
$token    = (string) ($_GET['t'] ?? $_POST['t'] ?? '');

function unsub_page(string $title, string $lead, string $body, int $status = 200): void {
    http_response_code($status);
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');   // the address holds the token: never pass it on
    engage_header(['title' => $title, 'heading' => $title, 'lead' => $lead, 'auth' => true, 'noindex' => true, 'page' => 'unsubscribe']);
    echo '<div class="auth-card">' . $body . '</div>';
    engage_footer();
    exit;
}

if (!RateLimiter::allow('unsubscribe', 'ip:' . RateLimiter::ip(), 60, 3600)) {
    unsub_page('Try again later', 'Too many requests from this address.', '<p>Please wait a while and open the link in your email again.</p>', 429);
}
if (!BulkUnsubscribe::verify($memberId, $token)) {
    unsub_page('This link is not valid', 'It may be incomplete. Open the link in your email again.',
        '<p>If you still get announcements you do not want, reply to one of them or write to DCW Support.</p>', 400);
}

$model = new MemberBulkMailModel();
if (!$model->optoutReady()) {
    app_log('Unsubscribe page opened but member_bulk_optout does not exist: run php bin/migrate.php up');
    unsub_page('Not available right now', 'Please try again later.', '<p>Your request was not saved.</p>', 503);
}

$done = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $oneClick = isset($_POST['List-Unsubscribe']);
    try {
        if ($action === 'resubscribe') {
            $model->optIn($memberId);
            AuditLog::record('member.bulk_resubscribed', null, 'member', $memberId, 'Back on the announcement list');
            $done = 'resubscribed';
        } elseif ($action === 'unsubscribe' || $oneClick) {
            $model->optOut($memberId, $oneClick ? 'one-click' : 'link');
            AuditLog::record('member.bulk_unsubscribed', null, 'member', $memberId, $oneClick ? 'One-click from a mail app' : 'From the link in an email');
            $done = 'unsubscribed';
        }
    } catch (Throwable $e) {
        app_log('Unsubscribe failed for ' . $memberId . ': ' . get_class($e));
        unsub_page('Not saved', 'Something went wrong.', '<p>Please try again in a moment.</p>', 500);
    }
}

$out = $model->isOptedOut($memberId);
$hidden = '<input type="hidden" name="m" value="' . htmlspecialchars($memberId, ENT_QUOTES) . '">'
        . '<input type="hidden" name="t" value="' . htmlspecialchars($token, ENT_QUOTES) . '">';
$notice = $done === 'unsubscribed' ? '<div class="alert ok" role="status">You are unsubscribed.</div>'
        : ($done === 'resubscribed' ? '<div class="alert ok" role="status">You will get announcements again.</div>' : '');
$still = '<p class="hint">You will still get emails about your own account, such as sign-in codes and reminders, and messages that DCW staff write to you directly.</p>';

if ($out) {
    unsub_page('You are unsubscribed', 'You will not get announcements from DCW.',
        $notice . $still . '<form method="POST" action="/unsubscribe">' . $hidden
        . '<input type="hidden" name="action" value="resubscribe"><button type="submit" class="btn-primary">Subscribe again</button></form>');
}
unsub_page('Unsubscribe from announcements', 'Stop the announcement emails that DCW sends to all members.',
    $notice . $still . '<form method="POST" action="/unsubscribe">' . $hidden
    . '<input type="hidden" name="action" value="unsubscribe"><button type="submit" class="btn-primary">Unsubscribe</button></form>');
