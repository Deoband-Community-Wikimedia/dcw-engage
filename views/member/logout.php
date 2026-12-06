<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/member_session.php';

// "Sign out on all devices" is a POST with a CSRF token, so a link or an image on another site cannot trigger it.
// A plain sign out (a link, as before) only ends this device.
$all = $_SERVER['REQUEST_METHOD'] === 'POST'
    && !empty($_POST['all'])
    && CSRF::validate($_POST['csrf_token'] ?? '');

if ($all) {
    // check() first, so a login restored from the "keep me signed in" cookie is known to this request.
    MemberSession::check();
    MemberSession::logoutEverywhere();
    $_SESSION['member_notice'] = 'You have been signed out on all devices.';
} else {
    // Ends the member session only. An organizer who is also signed in on this browser stays signed in.
    MemberSession::logout();
    // Shown once as a small line under the headline on the home page (views/home.php), then cleared.
    $_SESSION['member_notice'] = 'You have been signed out.';
}

header('Location: /');
exit;
