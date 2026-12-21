<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/rate_limiter.php';

/**
 * DCW Engage - receives Content-Security-Policy violation reports (POST /csp-report).
 *
 * Browsers send these by themselves, without cookies or a CSRF token, so this endpoint is public. It is kept harmless:
 *   - POST only; anything else is 405.
 *   - The body is read up to 16 KB; more is ignored.
 *   - At most 30 reports per hour per IP are logged (the rest are dropped without a database write beyond the counter),
 *     because one visitor with a browser extension that injects scripts can produce a report on every page.
 *   - What is logged is one short line from Csp::summarizeReport(): the directive, what was blocked, which page and which
 *     file and line, with query strings removed and control characters stripped. Never the script's own text.
 *   - The answer is always 204, so the endpoint tells a caller nothing.
 *
 * Read the lines in app_errors.log ("CSP violation: ..."). In report-only mode they show what enforcing would block.
 */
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
