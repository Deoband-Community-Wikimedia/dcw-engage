<?php
use PHPUnit\Framework\TestCase;

/** Route table checks: every view exists, patterns capture the right values, old addresses redirect. */
/** @preserveGlobalState disabled */
final class RouterTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../includes/router.php';

        $checks = 0;
        $failed = 0;
        function check_same(string $what, $expected, $actual): void {
            \PHPUnit\Framework\Assert::assertSame($expected, $actual, $what);
        }

        foreach (Router::views() as $view) {
            check_same("views/$view exists", true, is_file(ENGAGE_TESTS_DIR . '/../views/' . $view));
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
            '/finance/contest-prizes/receipt/7'    => ['finance/contest_prize_receipt.php', ['contestReceiptId' => 7]],
            '/finance/reimbursements/receipt/12'   => ['finance/reimbursement_receipt.php', ['reimbursementReceiptId' => 12]],
            '/finance/internet-support/receipt/7'  => ['finance/internet_receipt.php', ['internetReceiptId' => 7]],
            '/scholarship'         => ['forms/renderer.php', ['formType' => 'scholarship']],
            '/card/short'          => ['forms/renderer.php', ['formType' => 'card/short']],
            '/Admin/Team'          => ['forms/renderer.php', ['formType' => 'Admin/Team']],
        ];
        foreach ($cases as $route => $expected) {
            check_same("match $route", $expected, Router::match($route));
        }

        check_same('not a redirect', null, Router::redirectFor('/scholarship', []));
        check_same('old access page', '/admin/team', Router::redirectFor('/admin/membership-access', ['x' => '1']));
        check_same('/support', '/member/support', Router::redirectFor('/support', ['verify' => 'abc']));
        check_same('/support keeps query', '/member/support?a=1', Router::redirectFor('/support', ['a' => '1', 'verify' => 'abc']));
        check_same('/reimbursement', '/member/support?type=reimbursement', Router::redirectFor('/reimbursement', []));
        check_same('/internet-support', '/member/support?type=internet', Router::redirectFor('/internet-support', ['type' => 'x']));

        $this->assertSame(0, $failures + $failed, 'see the FAIL lines in the output');
    }
}
