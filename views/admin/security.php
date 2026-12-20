<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/qr.php';
require_once __DIR__ . '/../../includes/engage_page.php';

/**
 * DCW Engage - account security (/admin/security): two-factor sign-in for the signed-in person's own account.
 *
 * Everyone may turn two-factor on. Owners and finance must have it (they cannot turn it off, and cannot hold a session
 * without it: Auth::check()). Every change here asks for the password again, and for a current code when two-factor is
 * already on, so a borrowed or hijacked session cannot lock the person out or weaken the account.
 *
 * Recovery codes are shown once, right after they are made (kept in the session for exactly one page view).
 * The secret being set up lives in the session until a correct code proves the app has it; it is saved, encrypted,
 * only then (TwoFactorModel::enroll()).
 *
 * Another person's two-factor is reset from /admin/team (owner only), not from here.
 */
Auth::requireLogin();

$me       = (int) Auth::id();
$email    = (string) Auth::email();
$model    = new TwoFactorModel();
$active   = TwoFactorModel::active();
$required = TwoFactorModel::rolesRequire(Auth::roles());
$enrolled = $active && $model->isEnrolled($me);
$left     = $enrolled ? $model->remainingCodes($me) : 0;   // unused recovery codes

$error = '';
$ok    = '';

// One-shot values left by the sign-in step or an action on this page.
$codesOnce = $_SESSION['twofa_codes_once'] ?? null;
$continue  = $_SESSION['twofa_next'] ?? null;
unset($_SESSION['twofa_codes_once'], $_SESSION['twofa_next']);
$notice = $_SESSION['security_notice'] ?? '';
unset($_SESSION['security_notice']);

if ($active && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) {
        $error = 'Your session expired. Please try again.';
    } elseif (!CSRF::consumeSubmitToken($_POST['submit_token'] ?? '')) {
        header('Location: /admin/security');   // a double click: only the first counts
        exit;
    } else {
        $password = (string) ($_POST['password'] ?? '');
        $code     = (string) ($_POST['code'] ?? '');

        if ($action === 'enable' && !$enrolled) {
            $secret = $_SESSION['twofa_setup_secret'] ?? '';
            $err = Auth::verifyReauth($password);
            if ($err !== null) {
                $error = $err;
            } elseif ($secret === '' || ($step = TwoFactorModel::verifyAgainst($secret, $code)) === null) {
                $error = 'That code is not right. Make sure the app shows the DCW Engage entry, then type the 6 digits it shows now.';
            } else {
                $_SESSION['twofa_codes_once'] = $model->enroll($me, $secret, $step);
                unset($_SESSION['twofa_setup_secret']);
                AuditLog::record('2fa.enabled', $me, $email, $email, 'Turned on from account security');
                header('Location: /admin/security');
                exit;
            }
        } elseif ($action === 'regenerate' && $enrolled) {
            $err = Auth::verifyReauth($password, $code);
            if ($err !== null) {
                $error = $err;
            } else {
                $_SESSION['twofa_codes_once'] = $model->regenerateCodes($me);
                AuditLog::record('2fa.recovery_regenerated', $me, $email, $email, 'New set of recovery codes; the old ones stopped working');
                header('Location: /admin/security');
                exit;
            }
        } elseif ($action === 'disable' && $enrolled) {
            if ($required) {
                $error = 'Your role needs two-factor sign-in, so it cannot be turned off.';
            } else {
                $err = Auth::verifyReauth($password, $code);
                if ($err !== null) {
                    $error = $err;
                } else {
                    $model->remove($me);
                    AuditLog::record('2fa.disabled', $me, $email, $email, 'Turned off from account security');
                    $_SESSION['security_notice'] = 'disabled';
                    header('Location: /admin/security');
                    exit;
                }
            }
        }
    }
    // Anything that fell through is shown again below with its error.
    $enrolled = $model->isEnrolled($me);
}

// A set-up in progress: the secret waits in the session until a correct code arrives.
$secret = '';
if ($active && !$enrolled) {
    if (empty($_SESSION['twofa_setup_secret'])) {
        $_SESSION['twofa_setup_secret'] = Totp::generateSecret();
    }
    $secret   = (string) $_SESSION['twofa_setup_secret'];
    $qr       = QrCode::svg(Totp::compactUri($secret, $email), 'QR code for adding DCW Engage to your authenticator app');
    $keyShown = trim(chunk_split($secret, 4, ' '));
}
$left = $enrolled ? $model->remainingCodes($me) : 0;

engage_header([
    'title'   => 'Account security',
    'heading' => 'Account security',
    'lead'    => 'Two-factor sign-in asks for a code from your phone as well as your password.',
    'page'    => 'admin-security',
]);
?>
<section class="panel tf-panel">
    <?php if ($notice === 'recovery'): ?>
        <div class="alert ok" role="status">You signed in with a recovery code. It cannot be used again.
            <?= $left <= 3 ? 'You have only ' . (int) $left . ' left, so make a new set below.' : 'You have ' . (int) $left . ' left.' ?></div>
    <?php elseif ($notice === 'disabled'): ?>
        <div class="alert ok" role="status">Two-factor sign-in is turned off for your account.</div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert error" role="alert"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

<?php if (!$active): ?>
    <h2>Two-factor sign-in</h2>
    <p>Two-factor sign-in is not available on this server yet<?= $required ? ', so your role is not asked for it' : '' ?>.
       <?php if (Auth::hasRole('owner') || Auth::hasRole('technical_manager')): ?>
       <a href="/admin/tech-diagnostics">Technical diagnostics</a> shows what is missing.
       <?php else: ?>Ask the technical manager to check it.<?php endif; ?></p>

<?php else: ?>

<?php if (is_array($codesOnce)): ?>
    <h2>Save your recovery codes</h2>
    <div class="alert ok" role="status">Two-factor sign-in is on. These codes are shown <strong>once</strong>.</div>
    <p>If you lose your phone, each code lets you sign in one time. Keep them somewhere safe and separate from your phone, such as a password manager or a printed copy.</p>
    <ol class="tf-codes">
<?php foreach ($codesOnce as $c): ?>
        <li><code><?= htmlspecialchars($c) ?></code></li>
<?php endforeach; ?>
    </ol>
    <p><a class="btn-primary" href="<?= htmlspecialchars($continue && Auth::isSafeNext($continue) ? $continue : '/admin/dashboard') ?>">I have saved them, continue</a></p>

<?php else: ?>
    <h2>Two-factor sign-in</h2>
    <p>Status:
        <strong><?= $enrolled ? 'On' : 'Off' ?></strong>.
        <?= $required ? 'Your role needs it, so it cannot be turned off.' : 'It is optional for your role.' ?>
        Staying signed in on a device lasts <?= $required ? '7 days at most' : 'up to 6 months' ?>.
        Payments, role changes and bulk email ask for your password again if you have not signed in within the last 15 minutes.</p>

<?php if (!$enrolled): ?>
    <ol class="tf-steps">
        <li>Install an authenticator app on your phone, for example Google Authenticator, Microsoft Authenticator, Authy or 1Password.</li>
        <li>In the app, add an account and scan this code.
            <div class="tf-qr"><?= $qr ?></div>
            <p class="hint">Cannot scan it? Choose &ldquo;enter a setup key&rdquo; in the app and type this key for <?= htmlspecialchars($email) ?>:</p>
            <p><code class="tf-key"><?= htmlspecialchars($keyShown) ?></code></p>
        </li>
        <li>Enter your password and the 6 digits the app shows now.</li>
    </ol>
    <form method="POST" autocomplete="off" class="tf-form">
        <?= CSRF::getInputField() ?><?= CSRF::getSubmitField() ?>
        <input type="hidden" name="action" value="enable">
        <label for="en-password">Password</label>
        <input type="password" name="password" id="en-password" required autocomplete="current-password">
        <label for="en-code">Code from the app</label>
        <input type="text" name="code" id="en-code" required autocomplete="one-time-code" inputmode="numeric" spellcheck="false" maxlength="10">
        <button type="submit" class="btn-primary">Turn on two-factor sign-in</button>
    </form>

<?php else: ?>
    <h2>Recovery codes</h2>
    <p>You have <strong><?= (int) $left ?></strong> unused recovery code<?= $left === 1 ? '' : 's' ?>.
       <?= $left <= 3 ? 'That is getting low, so make a new set.' : '' ?>
       Making a new set stops every older code from working.</p>
    <form method="POST" autocomplete="off" class="tf-form">
        <?= CSRF::getInputField() ?><?= CSRF::getSubmitField() ?>
        <input type="hidden" name="action" value="regenerate">
        <label for="rg-password">Password</label>
        <input type="password" name="password" id="rg-password" required autocomplete="current-password">
        <label for="rg-code">Authentication code</label>
        <input type="text" name="code" id="rg-code" required autocomplete="one-time-code" spellcheck="false" maxlength="24">
        <button type="submit" class="btn-primary">Make new recovery codes</button>
    </form>

<?php if (!$required): ?>
    <h2>Turn off</h2>
    <p>This removes the authenticator and every recovery code from your account.</p>
    <form method="POST" autocomplete="off" class="tf-form">
        <?= CSRF::getInputField() ?><?= CSRF::getSubmitField() ?>
        <input type="hidden" name="action" value="disable">
        <label for="ds-password">Password</label>
        <input type="password" name="password" id="ds-password" required autocomplete="current-password">
        <label for="ds-code">Authentication code</label>
        <input type="text" name="code" id="ds-code" required autocomplete="one-time-code" spellcheck="false" maxlength="24">
        <button type="submit" class="btn-danger">Turn off two-factor sign-in</button>
    </form>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>
<?php endif; ?>
</section>
<?php engage_footer(); ?>
