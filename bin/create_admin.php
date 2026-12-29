<?php
/** Create or reset an organizer account */
if (php_sapi_name() !== 'cli') {
    die("ERROR: This script can only be executed via terminal.");
}

require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/auth.php';

/** Read a line from the terminal. */
function prompt($label) {
    echo $label;
    $value = fgets(STDIN);
    return $value === false ? '' : trim($value);
}

$email = $argv[1] ?? prompt("Organizer email: ");

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    die("ERROR: '$email' is not a valid email address.\n");
}

$minLength = Auth::MIN_PASSWORD_LENGTH;
$password = prompt("Password (min $minLength characters): ");

if (strlen($password) < $minLength) {
    die("ERROR: Password must be at least $minLength characters.\n");
}

if (PasswordBreach::isBreached($password)) {
    die("ERROR: " . PasswordBreach::MESSAGE . "\n");
}

if ($password !== prompt("Confirm password: ")) {
    die("ERROR: Passwords did not match.\n");
}

$db = DB::getInstance()->getConnection();

// The role is deliberately absent from the UPDATE branch.
$stmt = $db->prepare(
    "INSERT INTO admin_users (email, password_hash, role) VALUES (:email, :hash, 'owner')
     ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash)"
);

$stmt->execute([
    'email' => $email,
    'hash'  => password_hash($password, PASSWORD_DEFAULT)
]);

echo "\n[✓] Organizer account ready for $email\n";
echo "    Sign in at /admin/login\n";
