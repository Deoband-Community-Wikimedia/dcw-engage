<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/engage_page.php';

// Where to land after a successful sign in.
$next = $_GET['next'] ?? $_POST['next'] ?? '';
if (!Auth::isSafeNext($next)) {
    $next = '/admin/dashboard';
}

// Already signed in (or remembered on this device), no reason to show the form.
if (Auth::check()) {
    header('Location: ' . $next);
    exit;
}

// One-shot confirmation handed over by the reset page.
$notice = $_SESSION['login_notice'] ?? '';
unset($_SESSION['login_notice']);
// One-shot problem handed over by the two-factor page (too many wrong codes, or the sign-in timed out).
$error = $_SESSION['login_error'] ?? '';
unset($_SESSION['login_error']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) {
        $error = "Your session expired. Please try again.";
    } else {
        $error = Auth::attempt(
            trim($_POST['email'] ?? ''),
            $_POST['password'] ?? '',
            !empty($_POST['remember'])
        );

        if ($error === null) {
            // A correct password for an account with two-factor (or that must set it up) is not a sign-in yet:
            // the second step finishes it. Everyone else is signed in now.
            header('Location: ' . (Auth::pending() ? '/admin/2fa?next=' . urlencode($next) : $next));
            exit;
        }
    }
}

engage_header([
    'title'   => 'Organizer sign in',
    'heading' => 'Organizer sign in',
    'lead'    => 'Use the email and password for your organizer account.',
    'auth'    => true,
    'noindex' => true,
]);
?>
<div class="auth-card">
    <?php if ($notice): ?>
        <div class="alert ok" role="status"><?= htmlspecialchars($notice) ?></div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert error" role="alert"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <form method="POST" autocomplete="off">
        <?= CSRF::getInputField() ?>
        <input type="hidden" name="next" value="<?= htmlspecialchars($next, ENT_QUOTES) ?>">

        <label for="email">Email</label>
        <input type="email" name="email" id="email" required autofocus
               value="<?= htmlspecialchars($_POST['email'] ?? '', ENT_QUOTES) ?>">

        <label for="password">Password</label>
        <input type="password" name="password" id="password" required>

        <label for="remember" style="display:flex;align-items:center;gap:8px;font-weight:400;margin:14px 0 4px;">
            <input type="checkbox" name="remember" id="remember" value="1" style="width:auto;margin:0;"
                   <?= !empty($_POST['remember']) ? 'checked' : '' ?>>
            Keep me signed in
        </label>
        <p class="hint" style="margin-top:0;">Only on your own device. Do not tick this on a shared or public computer. Stays signed in for up to 6 months, or 7 days for owners and finance.</p>

        <button type="submit" class="btn-primary">Sign in</button>
    </form>

    <p class="alt"><a href="/admin/forgot-password">Forgot your password?</a></p>
</div>
<?php engage_footer(); ?>
