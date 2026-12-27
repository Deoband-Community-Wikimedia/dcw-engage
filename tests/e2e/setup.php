<?php
/**
 * Prepares a THROWAWAY database and includes/config.php for the end-to-end scripts in this folder.
 *
 *     mysql -e "CREATE DATABASE engage"     # empty, reachable with the mysql client's own settings
 *     E2E_DB_USER=... E2E_DB_PASSWORD=... php tests/e2e/setup.php
 *
 * It refuses to run if includes/config.php already exists, so it cannot overwrite a real installation.
 */
if (PHP_SAPI !== 'cli') exit;
$root = dirname(__DIR__, 2);
require $root . '/includes/team_agreement.php';
$cfgFile = $root . '/includes/config.php';
if (file_exists($cfgFile)) {
    fwrite(STDERR, "includes/config.php already exists: not touching it.\n");
    exit(1);
}
$user = getenv('E2E_DB_USER') ?: 'root';
$pass = getenv('E2E_DB_PASSWORD') ?: '';

$config = require $root . '/includes/config.example.php';
$config['db'] = ['host' => '127.0.0.1', 'name' => 'engage', 'user' => $user, 'password' => $pass, 'charset' => 'utf8mb4'];
$config['security']['field_encryption_key'] = base64_encode(random_bytes(32));
$config['security']['breached_password_check'] = false;   // no outside calls from CI
// Written in the layout the scripts search and replace to switch two_factor_required and csp_mode.
$php = var_export($config, true);
$php = preg_replace("/'two_factor_required' => /", "'two_factor_required'     => ", $php);
$php = preg_replace("/'csp_mode' => /", "'csp_mode'                => ", $php);
file_put_contents($cfgFile, "<?php\nreturn " . $php . ";\n");

passthru('mysql engage < ' . escapeshellarg($root . '/database.sql'), $status);
if ($status !== 0) exit($status);

$db = new PDO('mysql:host=127.0.0.1;dbname=engage;charset=utf8mb4', $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$admin = $db->prepare('INSERT INTO admin_users (id, email, password_hash, role) VALUES (?, ?, ?, ?)');
$roles = $db->prepare('INSERT INTO admin_user_roles (admin_id, role) VALUES (?, ?)');
foreach ([[1, 'owner@example.org', 'OwnerPass123', 'owner'], [2, 'fin@example.org', 'FinancePass1', 'finance'],
          [3, 'org@example.org', 'OrganizerPass1', 'organizer']] as [$id, $email, $password, $role]) {
    $admin->execute([$id, $email, password_hash($password, PASSWORD_DEFAULT), $role]);
    $roles->execute([$id, $role]);
    // These accounts have accepted the confidentiality agreement, so the scripts reach the pages behind it.
    $db->prepare('INSERT INTO admin_agreements (admin_id, version, email, accepted_at) VALUES (?, ?, ?, UTC_TIMESTAMP())')
        ->execute([$id, TEAM_AGREEMENT_VERSION, $email]);
}
$db->prepare("INSERT INTO members (member_id, email, full_name, chapter, status, expires_at, password_hash)
    VALUES ('A00000001', 'asha@example.org', 'Asha Verma', 'generic', 'active', DATE_ADD(NOW(), INTERVAL 1 YEAR), ?)")
    ->execute([password_hash('MemberPass123!', PASSWORD_DEFAULT)]);
echo "End-to-end database and config are ready.\n";
