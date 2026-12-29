<?php
/** DCW Engage Portal - Main Router */

// Local development only: this file is the router, so it has to hand static files back to PHP's server.
if (PHP_SAPI === 'cli-server') {
    $staticPath = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (preg_match('#^/(assets/[\w./-]+|robots\.txt)$#', $staticPath) && !str_contains($staticPath, '..')
            && is_file(__DIR__ . $staticPath)) {
        return false;
    }
}

// Initialize application (Session, DB, CSRF, Configuration).
require_once __DIR__ . '/includes/init.php';

$requestPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$basePath = '/'; // Update this depending on subdirectory hosting

$route = str_replace($basePath, '/', $requestPath);
$route = rtrim($route, '/');
if ($route === '') $route = '/';

// The route table is in includes/router.php.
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
