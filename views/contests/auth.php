<?php
/** /contests/login, /contests/callback, /contests/logout: Wikimedia sign-in for contests. */
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/wm_oauth.php';
require_once __DIR__ . '/../../models/MemberProfileModel.php';

$action = basename((string) $route);
$safeNext = fn($n) => (is_string($n) && preg_match('#^/contests(\?[\w=&%-]*)?$#', $n)) ? $n : '/contests';

if ($action === 'logout') {
    unset($_SESSION['contest_user']);
    header('Location: /contests');
    exit;
}
if (!WmOAuth::configured()) { http_response_code(503); die('Wikimedia sign-in is not set up yet.'); }

if ($action === 'login') {
    $_SESSION['wm_state'] = bin2hex(random_bytes(16));
    $_SESSION['wm_next']  = $safeNext($_GET['next'] ?? '');
    header('Location: ' . WmOAuth::authorizeUrl($_SESSION['wm_state']));
    exit;
}

// callback
$state = (string) ($_SESSION['wm_state'] ?? '');
$next  = $safeNext($_SESSION['wm_next'] ?? '');
unset($_SESSION['wm_state'], $_SESSION['wm_next']);
try {
    if ($state === '' || !hash_equals($state, (string) ($_GET['state'] ?? '')) || empty($_GET['code'])) throw new RuntimeException('Sign-in was cancelled or expired');
    $p = WmOAuth::profile((string) $_GET['code']);
    if (!empty($p['blocked'])) throw new RuntimeException('Blocked account');

    // A verified DCW member keeps their Member ID, so points and member prizes stay with them.
    $st = DB::getInstance()->getConnection()->prepare('SELECT member_id FROM member_profile WHERE username_key = ? AND username_verified_at IS NOT NULL');
    $st->execute([MemberProfileModel::usernameKey((string) $p['username'])]);
    $memberId = $st->fetchColumn();

    session_regenerate_id(true);
    $_SESSION['contest_user'] = [
        'key' => $memberId ?: 'wm-' . (int) $p['sub'],
        'username' => (string) $p['username'],
        'email' => !empty($p['confirmed_email']) ? (string) ($p['email'] ?? '') : '',   // kept in the session only
        'member' => (bool) $memberId,
    ];
    header('Location: ' . $next);
} catch (Throwable $e) {
    app_log('Contest sign-in failed: ' . $e->getMessage());
    header('Location: /contests?login=failed');
}
exit;
