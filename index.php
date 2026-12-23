<?php
/**
 * DCW Engage Portal - Main Router
 * 
 * Strict Vanilla PHP 8.x + PDO implementation.
 * Ensures clean architecture, separating routing from business logic.
 */

// Local development only (php -S localhost:8000 index.php): this file is the router, so it has to hand static
// files back to PHP's server. Only /assets/ and /robots.txt, so uploads, SQL and config files are never served.
// On Apache, .htaccess does this and the block never runs.
if (PHP_SAPI === 'cli-server') {
    $staticPath = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (preg_match('#^/(assets/[\w./-]+|robots\.txt)$#', $staticPath) && !str_contains($staticPath, '..')
            && is_file(__DIR__ . $staticPath)) {
        return false;
    }
}

// Initialize application (Session, DB, CSRF, Configuration).
// The session is started inside init.php so that every entry point gets the
// same hardened cookie flags. Starting one here first would win and quietly
// drop them (HttpOnly, SameSite), which the admin login depends on.
require_once __DIR__ . '/includes/init.php';

$requestPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$basePath = '/'; // Update this depending on subdirectory hosting

$route = str_replace($basePath, '/', $requestPath);
$route = rtrim($route, '/');
if ($route === '') $route = '/';

// The route table is in includes/router.php. Views are required here, at global scope, because they use $db and
// the token or ID globals set below.
require_once __DIR__ . '/includes/router.php';

$engageRedirect = Router::redirectFor($route, $_GET);
if ($engageRedirect !== null) {
    header('Location: ' . $engageRedirect, true, 302);
    exit;
}

[$engageView, $engageParams] = Router::match($route);
foreach ($engageParams as $engageName => $engageValue) {
    $GLOBALS[$engageName] = $engageValue;
}
require __DIR__ . '/views/' . $engageView;
