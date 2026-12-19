<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../models/MemberAuthModel.php';
require_once __DIR__ . '/../../includes/member_session.php';

// Where to land after a successful sign in. Members now land on their dashboard.
// MemberSession::isSafeNext() must allow /member/dashboard (and /support) as targets.
$next = $_GET['next'] ?? $_POST['next'] ?? '';
if (!MemberSession::isSafeNext($next)) {
    $next = '/member/dashboard';
}

// Already signed in (or remembered on this device), no reason to show the form.
if (MemberSession::check()) {
    header('Location: ' . $next);
    exit;
}

$error = '';
$memberId = '';

// One-shot message handed over by the set-password page (and by the Member ID reminder page).
$notice = $_SESSION['member_notice'] ?? '';
unset($_SESSION['member_notice']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $memberId = MemberAuthModel::normaliseId((string) ($_POST['member_id'] ?? ''));

    if (!CSRF::validate($_POST['csrf_token'] ?? '')) {
        $error = 'Your session expired. Please try again.';
    } else {
        $result = (new MemberAuthModel())->authenticate($memberId, (string) ($_POST['password'] ?? ''));

        if ($result['status'] === 'ok') {
            MemberSession::login($result['member'], !empty($_POST['remember']));
            header('Location: ' . $next);
            exit;
        }
        // One message for an unknown ID, no password yet, a wrong password and a locked account: only a real
        // member can be locked, so a separate "locked" message would tell a stranger that the ID exists.
        if ($result['status'] === 'struck') {
            $error = 'This membership has been struck off, so it can no longer be used to sign in. If you think this is a mistake, please contact DCW.';
        } else {
            $error = 'Member ID or password is incorrect, or sign-in is paused after too many attempts. '
                   . 'Wait ' . MemberAuthModel::LOCK_MINUTES . ' minutes or reset your password.';
        }
    }
}

header('Cache-Control: no-store');
engage_header([
    'title'    => 'Member sign in',
    'heading'  => 'Member sign in',
    'lead'     => 'Use the Member ID from your membership email and the password you chose.',
    'auth'     => true,
    'noindex'  => true,
    'referrer' => 'no-referrer',   // these URLs can carry one-time tokens
]);
?>
<div class="auth-card">
    <?php if (!empty($notice)): ?><div class="alert ok" role="status"><?= htmlspecialchars($notice) ?></div><?php endif; ?>
    <?php if (!empty($error)): ?><div class="alert error" role="alert"><?= htmlspecialchars($error) ?></div><?php endif; ?>

    <form method="POST" autocomplete="off">
        <?= CSRF::getInputField() ?>
        <input type="hidden" name="next" value="<?= htmlspecialchars($next, ENT_QUOTES) ?>">

        <label for="member_id">Member ID</label>
        <input type="text" name="member_id" id="member_id" class="mono" required autofocus
               maxlength="12" placeholder="e.g. A48213977" autocapitalize="characters" spellcheck="false"
               value="<?= htmlspecialchars($memberId, ENT_QUOTES) ?>">

        <label for="password">Password</label>
        <input type="password" name="password" id="password" required autocomplete="current-password">

        <label for="remember" style="display:flex;align-items:center;gap:8px;font-weight:400;margin:14px 0 4px;">
            <input type="checkbox" name="remember" id="remember" value="1" style="width:auto;margin:0;"
                   <?= !empty($_POST['remember']) ? 'checked' : '' ?>>
            Keep me signed in for 6 months
        </label>
        <p style="margin:0 0 12px;font-size:13px;opacity:.75;">Only on your own device. Do not tick this on a shared or public computer.</p>

        <button type="submit">Sign in</button>
    </form>

    <p class="links">
        <a href="/member/forgot">First time here, or forgot your password?</a><br>
        <a href="/member/forgot-id">Forgot your Member ID?</a><br>
        <a href="/membership">Not a member yet? Join DCW</a>
    </p>
</div>
<?php engage_footer(); ?>
