<?php
/** Remove one account's two-factor sign-in (a lost phone with no recovery codes) */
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
