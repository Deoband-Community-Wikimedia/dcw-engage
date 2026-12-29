<?php
/** Generic 404 page for the whole Engage site. */

if (!function_exists('engage_header')) {
    require_once __DIR__ . '/engage_page.php';
}

// Status and robots headers must go out before any output.
if (!headers_sent()) {
    http_response_code(404);
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store');   // something may exist at this address later
}

// One log line makes dead links easy to find.
$nfPath = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$nfNote = (isset($notFoundWhat) && is_string($notFoundWhat)) ? ' (' . $notFoundWhat . ')' : '';
require_once __DIR__ . '/../../includes/not_found_log.php';
$nfLine = substr(preg_replace('/[^\x20-\x7E]/', '?', $nfPath . $nfNote), 0, 200);
if (nf_should_log($nfLine)) {   // repeats are sampled: once an hour per address
    app_log('404 ' . $nfLine);
}

// Signed-in members see their chapter colours and menu, like on every other member page.
$nfMember = null;
if (class_exists('MemberSession') && session_status() === PHP_SESSION_ACTIVE) {
    try {
        $nfMember = MemberSession::current() ?: null;
    } catch (Throwable $ex) {
        $nfMember = null;
    }
}

$nfOptions = [
    'title'   => 'Page not found',
    'heading' => 'Page not found',
    'crumbs'  => [['Home', '/'], ['Page not found']],
];
if ($nfMember) {
    $nfOptions['member'] = $nfMember;
    try {
        $nfOptions['tools'] = engage_member_menu($nfMember);
    } catch (Throwable $ex) {
        app_log_ignored('not_found.php:menu', $ex);   // no menu; the page still renders
    }
}

engage_header($nfOptions);
?>
<div class="fcard notice-card notice-roomy">
    <p class="notice-code">404</p>
    <p class="notice-text"><strong>We couldn't find that page.</strong></p>
    <p class="notice-sub">The link may be mistyped or out of date, or the page may have been removed. Please double-check the address you were given.</p>
    <p class="notice-ref">Already applied? <a href="/track">Track your application</a>.</p>
    <a class="back-link notice-back" href="/">&larr; Back to DCW Engage</a>
</div>
<?php engage_footer(); ?>
