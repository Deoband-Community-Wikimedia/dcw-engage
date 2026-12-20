<?php
/**
 * DCW Engage - Remove one account's two-factor sign-in (a lost phone with no recovery codes)
 *
 * Terminal only, like bin/create_admin.php: reaching it already needs shell access to the server. It is the way back in
 * when the ONLY owner has lost both their phone and their recovery codes (an owner can reset anyone else from
 * the Team page, but not themselves).
 *
 *   php bin/reset_2fa.php organiser@dcwwiki.org
 *
 * It removes the authenticator and recovery codes, ends every session and remembered device of that account, and writes an
 * audit entry. An owner or finance account is then asked to set two-factor up again at its next sign-in (the password is
 * still needed first). If two-factor itself is broken for everyone, set 'two_factor_required' => false in config.php instead.
 */
if (php_sapi_name() !== 'cli') {
    die("ERROR: This script can only be executed via terminal.");
}

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/audit.php';

$email = trim((string) ($argv[1] ?? ''));
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    die("Usage: php bin/reset_2fa.php organiser@dcwwiki.org\n");
}

$db = DB::getInstance()->getConnection();
$st = $db->prepare('SELECT id FROM admin_users WHERE email = :e');
$st->execute(['e' => $email]);
$id = $st->fetchColumn();
if ($id === false) {
    die("ERROR: No organizer account has the email $email.\n");
}

$model = new TwoFactorModel();
if (!$model->isEnrolled((int) $id)) {
    die("Nothing to do: $email has no two-factor sign-in set up.\n");
}

$model->remove((int) $id);
Auth::endSessionsFor((int) $id);
AuditLog::record('2fa.reset', null, 'terminal', $email, 'Two-factor removed from the command line; all sessions ended');

echo "Done. Two-factor is removed for $email and every session of theirs has ended.\n";
echo "They must set it up again at their next sign-in if their role needs it.\n";
