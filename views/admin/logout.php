<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';

// POST only, so a stray link or an image tag on another site cannot sign
// an organizer out mid review.
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !CSRF::validate($_POST['csrf_token'] ?? '')) {
    header('Location: /admin/dashboard');
    exit;
}

if (!empty($_POST['all'])) {
    // "Sign out on all devices". signedIn() first, so a login restored from the "keep me signed in" cookie
    // is known to this request.
    Auth::signedIn();
    $id    = Auth::id();
    $email = Auth::email();
    if ($id && $email) {
        AuditLog::record('session.revoke_all', (int) $id, (string) $email, (string) $email, 'Signed out on all devices');
    }
    Auth::logoutEverywhere();
} else {
    Auth::logout();
}

header('Location: /admin/login');
exit;
