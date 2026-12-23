<?php
/** Route table checks: every view exists, patterns capture the right values, old addresses redirect. */
require __DIR__ . '/../includes/router.php';

$checks = 0;
$failed = 0;
function check(string $what, $expected, $actual): void {
    global $checks, $failed;
    $checks++;
    if ($expected === $actual) return;
    $failed++;
    echo "FAIL: $what\n  expected " . json_encode($expected) . "\n  got      " . json_encode($actual) . "\n";
}

foreach (Router::views() as $view) {
    check("views/$view exists", true, is_file(__DIR__ . '/../views/' . $view));
}

$hex32 = str_repeat('a1', 16);
$hex64 = str_repeat('b2', 32);
$cases = [
    '/'                    => ['home.php', []],
    '/members/activity'    => ['member_activity.php', []],
    '/contests/callback'   => ['contests/auth.php', []],
    '/admin/team'          => ['admin/team.php', []],
    "/member/set-password/$hex64"   => ['member/set_password.php', ['memberSetToken' => $hex64]],
    '/asset_register/DCW-LAP-008'   => ['asset_register.php', ['gadgetTag' => 'DCW-LAP-008']],
    "/card/$hex32"                  => ['card_check.php', ['cardToken' => $hex32]],
    "/event-card/$hex32"            => ['event_card_check.php', ['eventCardToken' => $hex32]],
    "/confirm/$hex64"               => ['forms/confirm.php', ['confirmToken' => $hex64]],
    '/resume/Ab_9-x'                => ['forms/resume.php', ['resumeToken' => 'Ab_9-x']],
    '/finance/reimbursements/receipt/12'   => ['finance/reimbursement_receipt.php', ['reimbursementReceiptId' => 12]],
    '/finance/internet-support/receipt/7'  => ['finance/internet_receipt.php', ['internetReceiptId' => 7]],
    '/scholarship'         => ['forms/renderer.php', ['formType' => 'scholarship']],
    '/card/short'          => ['forms/renderer.php', ['formType' => 'card/short']],
    '/Admin/Team'          => ['forms/renderer.php', ['formType' => 'Admin/Team']],
];
foreach ($cases as $route => $expected) {
    check("match $route", $expected, Router::match($route));
}

check('not a redirect', null, Router::redirectFor('/scholarship', []));
check('old access page', '/admin/team', Router::redirectFor('/admin/membership-access', ['x' => '1']));
check('/support', '/member/support', Router::redirectFor('/support', ['verify' => 'abc']));
check('/support keeps query', '/member/support?a=1', Router::redirectFor('/support', ['a' => '1', 'verify' => 'abc']));
check('/reimbursement', '/member/support?type=reimbursement', Router::redirectFor('/reimbursement', []));
check('/internet-support', '/member/support?type=internet', Router::redirectFor('/internet-support', ['type' => 'x']));

echo $failed ? "FAILED: $failed of $checks checks\n" : "OK: $checks checks passed\n";
exit($failed ? 1 : 0);
