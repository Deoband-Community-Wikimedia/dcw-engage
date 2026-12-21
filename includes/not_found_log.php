<?php
/**
 * DCW Engage - sampled logging for 404s.
 *
 * A broken link or a scanner can request the same missing address thousands of times. Each address is logged
 * once an hour, and no more than NF_LOG_MAX lines an hour are written in total (for scanners that try a new
 * address every time). Uses RateLimiter, so it fails open: without its table every 404 is logged, as before.
 */
require_once __DIR__ . '/app_log.php';
require_once __DIR__ . '/rate_limiter.php';

const NF_LOG_MAX    = 100;
const NF_LOG_WINDOW = 3600;   // seconds

/** True when this 404 should be written to the log; counts it if so. */
function nf_should_log(string $what): bool
{
    $rules = [
        RateLimiter::rule('path:' . $what, 1, NF_LOG_WINDOW),
        RateLimiter::rule('all', NF_LOG_MAX, NF_LOG_WINDOW),
    ];
    if (RateLimiter::retryAfter('not_found_log', $rules) > 0) return false;
    RateLimiter::hit('not_found_log', $rules);
    return true;
}
