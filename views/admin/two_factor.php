<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/qr.php';
require_once __DIR__ . '/../../includes/engage_page.php';

/**
 * DCW Engage - the second step of an organizer sign-in (/admin/2fa).
 *
 * Reached after a correct password, for an account that has two-factor (type the code) or must set it up (owners and
 * finance, the first time). Until this page finishes the sign-in there is NO session: the password step only leaves a
 * short "pending" note (Auth::pending()), which nothing else in the app accepts as signed in.
 *
 *   mode 'verify'  type the 6-digit code from the authenticator app, or one recovery code.
 *   mode 'setup'   scan the QR code (or type the key), then type the first code to prove it works. The secret is
 *                  saved only then, together with ten recovery codes, shown once on /admin/security.
 *
 * Wrong codes are limited per account in the database and per sign-in (Auth::verifySecondFactor()).
 */

$next = $_GET['next'] ?? $_POST['next'] ?? '';
if (!Auth::isSafeNext($next)) {
    $next = '/admin/dashboard';
}

$pending = Auth::pending();
if (!$pending) {
    // Nothing waiting: either already signed in, or the sign-in timed out.
    header('Location: ' . (Auth::signedIn() ? $next : '/admin/login' . ($next !== '/admin/dashboard' ? '?next=' . urlencode($next) : '')));
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) {
        $error = 'Your session expired. Please try again.';
    } elseif (($_POST['action'] ?? '') === 'restart') {
        Auth::cancelPending();
        header('Location: /admin/login');
        exit;
    } elseif ($pending['mode'] === 'verify') {
        $r = Auth::verifySecondFactor((string) ($_POST['code'] ?? ''));
        if ($r['ok']) {
            if ($r['kind'] === 'recovery') {
                AuditLog::record('2fa.recovery_used', $r['admin_id'], $r['email'], $r['email'], $r['codes_left'] . ' recovery codes left');
                $_SESSION['security_notice'] = 'recovery';
                header('Location: /admin/security');
                exit;
            }
            header('Location: ' . $next);
            exit;
        }
        $error = (string) $r['error'];
    } else {
        $r = Auth::confirmPendingSetup((string) ($_POST['code'] ?? ''));
        if ($r['ok']) {
            AuditLog::record('2fa.enabled', $r['admin_id'], $r['email'], $r['email'], 'Set up at sign-in');
            $_SESSION['twofa_codes_once'] = $r['codes'];   // shown once, on the next page
            $_SESSION['twofa_next'] = $next;
            header('Location: /admin/security');
            exit;
        }
        $error = (string) $r['error'];
    }

    // The sign-in may have ended with that attempt (too many wrong codes): go back to the password step.
    if (!Auth::pending()) {
        $_SESSION['login_error'] = $error !== '' ? $error : 'Your sign-in timed out. Please sign in again.';
        header('Location: /admin/login');
        exit;
    }
    $pending = Auth::pending();
}

$setup = $pending['mode'] === 'setup';

if ($setup) {
    $secret = (string) Auth::pendingSecret();
    $account = (string) Auth::pendingEmail();
    $qr = QrCode::svg(Totp::compactUri($secret, $account), 'QR code for adding DCW Engage to your authenticator app');
    $keyShown = trim(chunk_split($secret, 4, ' '));
}

engage_header([
    'title'   => $setup ? 'Set up two-factor sign-in' : 'Two-factor sign-in',
    'heading' => $setup ? 'Set up two-factor sign-in' : 'Two-factor sign-in',
    'lead'    => $setup
        ? 'Your role needs an authenticator app as well as your password. It takes about a minute.'
        : 'Enter the 6-digit code from your authenticator app.',
    'auth'    => true,
    'noindex' => true,
    'page'    => 'admin-2fa',
]);
?>
<div class="auth-card">
    <?php if ($error): ?>
        <div class="alert error" role="alert"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

<?php if ($setup): ?>
    <ol class="tf-steps">
        <li>Install an authenticator app on your phone, for example Google Authenticator, Microsoft Authenticator, Authy or 1Password.</li>
        <li>In the app, add an account and scan this code.
            <div class="tf-qr"><?= $qr ?></div>
            <p class="hint">Cannot scan it? Choose &ldquo;enter a setup key&rdquo; in the app and type this key for <?= htmlspecialchars($account) ?>:</p>
            <p><code class="tf-key"><?= htmlspecialchars($keyShown) ?></code></p>
        </li>
        <li>Type the 6 digits the app shows now.</li>
    </ol>
<?php endif; ?>

    <form method="POST" autocomplete="off">
        <?= CSRF::getInputField() ?>
        <input type="hidden" name="next" value="<?= htmlspecialchars($next, ENT_QUOTES) ?>">

        <label for="code"><?= $setup ? 'Code from the app' : 'Authentication code or recovery code' ?></label>
        <input type="text" name="code" id="code" required autofocus autocomplete="one-time-code"
               inputmode="<?= $setup ? 'numeric' : 'text' ?>" spellcheck="false" autocapitalize="characters" maxlength="24">
<?php if (!$setup): ?>
        <p class="hint">Lost your phone? Type one of your recovery codes instead. Each works once.</p>
<?php endif; ?>

        <button type="submit" class="btn-primary"><?= $setup ? 'Turn on and continue' : 'Verify and continue' ?></button>
    </form>

    <form method="POST" class="tf-restart">
        <?= CSRF::getInputField() ?>
        <input type="hidden" name="action" value="restart">
        <button type="submit" class="btn-link">Start again</button>
    </form>
</div>
<?php engage_footer(); ?>
