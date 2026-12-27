<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/engage_page.php';

/** The team confidentiality agreement. Needs a sign-in, but not an earlier acceptance. */
$next = $_GET['next'] ?? $_POST['next'] ?? '';
if (!Auth::isSafeNext($next)) $next = '/admin/dashboard';

if (!Auth::signedIn()) {
    header('Location: /admin/login');
    exit;
}

$agreements = new TeamAgreementModel();
$pending = $agreements->needsAcceptance((int) Auth::id());
$error = '';

if ($pending && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) {
        $error = 'Your session expired. Please try again.';
    } elseif (empty($_POST['agree'])) {
        $error = 'Please tick the box to accept the agreement.';
    } else {
        $agreements->accept((int) Auth::id(), (string) Auth::email());
        AuditLog::record('agreement.accepted', Auth::id(), Auth::email(), Auth::email(), 'Confidentiality agreement v' . TEAM_AGREEMENT_VERSION);
        header('Location: ' . $next);
        exit;
    }
}

engage_header([
    'title'   => 'Confidentiality agreement',
    'heading' => 'Confidentiality agreement',
    'lead'    => $pending ? 'Please read and accept this to use the team workspace.' : 'The agreement for the team workspace.',
    'auth'    => true,
    'noindex' => true,
    'page'    => 'admin-agreement',
]);
?>
<div class="auth-card">
    <?php if ($error): ?>
        <div class="alert error" role="alert"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <div class="agree-doc"><?= team_agreement_html() ?></div>

<?php if ($pending): ?>
    <form method="POST">
        <?= CSRF::getInputField() ?>
        <input type="hidden" name="next" value="<?= htmlspecialchars($next, ENT_QUOTES) ?>">
        <label class="agree-check"><input type="checkbox" name="agree" value="1" required> I have read and accept this agreement.</label>
        <button type="submit" class="btn-primary">Accept and continue</button>
    </form>
<?php else: ?>
    <p class="alt"><a href="<?= htmlspecialchars($next, ENT_QUOTES) ?>">Continue</a></p>
<?php endif; ?>
</div>
<?php engage_footer(); ?>
