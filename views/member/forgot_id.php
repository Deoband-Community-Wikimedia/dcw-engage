<?php
/**
 * Forgot your Member ID?
 *
 * The member types their Wikimedia username and the email address they joined with.
 * If both match one member, the Member ID is EMAILED to the address on file. It is never
 * shown on this page, and the screen after submitting is identical whether or not anything
 * matched, so nobody can use this page to find out who is a member or to read out an ID.
 *
 * Route: /member/forgot-id  (add next to /member/forgot in index.php)
 */
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../includes/app_log.php';
require_once __DIR__ . '/../../includes/member_session.php';
require_once __DIR__ . '/../../models/MemberModel.php';
require_once __DIR__ . '/../../includes/mail/membership_mailer.php';

// Already signed in: the ID is on their dashboard, nothing to recover.
if (MemberSession::check()) {
    header('Location: /member/dashboard');
    exit;
}

/** Same rules MediaWiki applies: underscores are spaces, first letter capital. */
function normaliseWikiUsernameInput(string $u): string
{
    $u = trim((string) preg_replace('/[\s_]+/u', ' ', $u));
    if ($u === '') {
        return '';
    }
    return mb_strtoupper(mb_substr($u, 0, 1)) . mb_substr($u, 1);
}

$error = '';
$sent = false;
$username = '';
$email = '';

// Two layers. First, 5 attempts per 15 minutes per browser session (a script can drop its cookie, so this
// only slows casual use). Second, database limits that clearing cookies does not reset (includes/rate_limiter.php):
// per IP, and per email address so nobody can use this form to flood one person's inbox. Every attempt that
// passes validation counts, whether or not a member matched, so the limits never reveal who is a member.
const ID_RECOVERY_DB_MAX_PER_IP    = 10;   // per 15 minutes
const ID_RECOVERY_DB_MAX_PER_EMAIL = 3;    // per hour
$now = time();
$_SESSION['id_recovery_hits'] = array_values(array_filter(
    $_SESSION['id_recovery_hits'] ?? [],
    fn($t) => is_int($t) && $t > $now - 900
));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = normaliseWikiUsernameInput((string) ($_POST['wiki_username'] ?? ''));
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $dbRules = [
        RateLimiter::rule('ip:' . RateLimiter::ip(), ID_RECOVERY_DB_MAX_PER_IP, 900),
        RateLimiter::rule('email:' . $email, ID_RECOVERY_DB_MAX_PER_EMAIL, 3600),
    ];

    if (!CSRF::validate($_POST['csrf_token'] ?? '')) {
        $error = 'Your session expired. Please try again.';
    } elseif (count($_SESSION['id_recovery_hits']) >= 5) {
        $error = 'Too many attempts. Please wait a few minutes and try again.';
    } elseif ($username === '' || mb_strlen($username) > 85) {
        $error = 'Please enter your Wikimedia username.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif (($dbWait = RateLimiter::retryAfter('forgot_id', $dbRules)) > 0) {
        $error = 'Too many attempts. Please try again in ' . RateLimiter::minutes($dbWait) . '.';
    } else {
        $_SESSION['id_recovery_hits'][] = $now;
        RateLimiter::hit('forgot_id', $dbRules);

        try {
            $member = (new MemberModel())->findForIdReminder($username, $email);
            if ($member) {
                // Always to the address on file (which equals the typed one, since it had to match).
                // The lookup selects full_name, not "name".
                $ok = MembershipMailer::sendMemberIdReminder(
                    $member['email'],
                    $member['member_id'],
                    $member['full_name'] ?? ''
                );
                // Log only: the screen below must stay identical whatever happens.
                if (!$ok) {
                    app_log('Member ID reminder: mail was not sent for member ' . $member['member_id']
                        . ' (CoreMail returned false; expected in dev mode)');
                }
            }
        } catch (Throwable $e) {
            // Log it, but show the same screen: the page must not reveal the outcome.
            app_log('Member ID reminder failed: ' . get_class($e) . ': ' . $e->getMessage()
                . ' @ ' . $e->getFile() . ':' . $e->getLine());
        }
        $sent = true;
    }
}

// Hide the instructions once the form has been submitted.
$lead = $sent ? '' : 'Enter your Wikimedia username and the email address you joined with. We will email your Member ID to that address.';

header('Cache-Control: no-store');
engage_header([
    'title'    => 'Forgot your Member ID?',
    'heading'  => 'Forgot your Member ID?',
    'lead'     => $lead,
    'auth'     => true,
    'noindex'  => true,
    'referrer' => 'no-referrer',   // these URLs can carry one-time tokens
]);
?>
<div class="auth-card">
    <?php if (!empty($notice)): ?><div class="alert ok" role="status"><?= htmlspecialchars($notice) ?></div><?php endif; ?>
    <?php if (!empty($error)): ?><div class="alert error" role="alert"><?= htmlspecialchars($error) ?></div><?php endif; ?>

<?php if ($sent): ?>
    <div class="alert ok" role="status">
        <strong>Check your inbox.</strong>
        If that username and email address belong to a member, we have sent the Member ID to that address.
        It should arrive within a few minutes; please check your spam folder too.
    </div>
    <p class="links">
        <a href="/member/login">Back to sign in</a><br>
        <a href="/member/forgot">Forgot your password too?</a>
    </p>
<?php else: ?>
    <form method="POST" autocomplete="off">
        <?= CSRF::getInputField() ?>

        <label for="wiki_username">Wikimedia username</label>
        <input type="text" name="wiki_username" id="wiki_username" required autofocus maxlength="85"
               autocapitalize="sentences" spellcheck="false"
               value="<?= htmlspecialchars($username, ENT_QUOTES) ?>">

        <label for="email">Email address</label>
        <input type="email" name="email" id="email" required autocomplete="email"
               value="<?= htmlspecialchars($email, ENT_QUOTES) ?>">

        <button type="submit">Email me my Member ID</button>
    </form>

    <p class="links">
        <a href="/member/login">Back to sign in</a><br>
        <a href="/membership">Not a member yet? Join DCW</a>
    </p>
<?php endif; ?>
</div>
<?php engage_footer(); ?>
