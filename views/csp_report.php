<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/rate_limiter.php';

/** Receives Content-Security-Policy violation reports (POST /csp-report). */
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

http_response_code(204);

$rules = [RateLimiter::rule('csp:' . RateLimiter::ip(), 30, 3600)];
try {
    if (RateLimiter::retryAfter('csp_report', $rules) > 0) exit;
    RateLimiter::hit('csp_report', $rules);

    $raw = (string) file_get_contents('php://input', false, null, 0, 16384);
    $line = Csp::summarizeReport(json_decode($raw, true));
    if ($line !== null) app_log($line);
} catch (Throwable $e) {
    // A reporting endpoint must never produce an error page. app_log_ignored() records why, for the log.
    if (function_exists('app_log_ignored')) app_log_ignored('csp_report.php', $e);
}
exit;
