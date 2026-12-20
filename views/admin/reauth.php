<?php
/**
 * DCW Engage - "confirm your password" page, shown by Auth::requireRecentAuth() (not a route of its own).
 *
 * Variables from Auth::requireRecentAuth():
 *   $replay       hidden inputs that repeat the form the person just sent (already escaped)
 *   $needCode     true when the account has two-factor, so a code is asked for too
 *   $error        what was wrong with the last try, or ''
 *   $droppedFile  true when the form held a chosen file, which cannot be repeated
 *
 * Posting this form sends the SAME request again, plus the two reauth_ fields; the handler's own checks all run
 * again (CSRF, one-time submit token, roles). Nothing has been saved before this page.
 */
$action = (string) ($_SERVER['REQUEST_URI'] ?? '/admin/dashboard');
if ($action === '' || $action[0] !== '/' || strpos($action, '//') === 0) {
    $action = '/admin/dashboard';
}

engage_header([
    'title'   => 'Confirm your password',
    'heading' => 'Confirm your password',
    'lead'    => 'This action needs a recent sign-in. Nothing has been changed yet.',
    'noindex' => true,
    'page'    => 'admin-reauth',
]);
?>
<div class="auth-card">
    <?php if ($error): ?>
        <div class="alert error" role="alert"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    <?php if ($droppedFile): ?>
        <div class="alert warn" role="status">The file you chose cannot be kept while you confirm. Choose it again after this step.</div>
    <?php endif; ?>

    <form method="POST" action="<?= htmlspecialchars($action, ENT_QUOTES) ?>" autocomplete="off">
        <?= $replay ?>

        <label for="reauth_password">Password</label>
        <input type="password" name="reauth_password" id="reauth_password" required autofocus autocomplete="current-password">

<?php if ($needCode): ?>
        <label for="reauth_code">Authentication code or recovery code</label>
        <input type="text" name="reauth_code" id="reauth_code" required autocomplete="one-time-code" spellcheck="false" autocapitalize="characters" maxlength="24">
<?php endif; ?>

        <button type="submit" class="btn-primary">Confirm and continue</button>
    </form>
    <p class="alt"><a href="/admin/dashboard">Cancel</a></p>
</div>
<?php engage_footer(); ?>
