<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/includes/finance_view.php';

final class FinanceViewTest extends TestCase
{
    public function testDaysLeft(): void
    {
        $this->assertSame('4 days left', finance_days_left('2026-12-31', '2026-12-27'));
        $this->assertSame('Ends today', finance_days_left('2026-12-31', '2026-12-31'));
        $this->assertSame('Ended 1 day ago', finance_days_left('2026-12-31', '2027-01-01'));
    }

    public function testOnlyARunningProjectIsActive(): void
    {
        $p = ['starts_on' => '2027-01-31', 'ends_on' => '2027-06-30'];
        $this->assertFalse(finance_is_active($p, '2027-01-30'));
        $this->assertTrue(finance_is_active($p, '2027-01-31'));
        $this->assertTrue(finance_is_active($p, '2027-06-30'));
        $this->assertFalse(finance_is_active($p, '2027-07-01'));
        $this->assertSame('Starts in 34 days', finance_days_left('2027-06-30', '2026-12-28', '2027-01-31'));
    }

    public function testPanelShowsAnOverspendAndEscapesTheName(): void
    {
        ob_start();
        finance_panel(['starts_on' => '2026-07-01', 'ends_on' => '2026-12-31'],
            ['in_hand' => -30000, 'spent' => 30000, 'tds' => 0, 'to_receive' => 100000, 'approved' => 100000, 'net' => 0, 'interest' => 0], '', '<b>P</b>', '/x');
        $html = (string) ob_get_clean();
        $this->assertStringContainsString('spent more than received', $html);
        $this->assertStringContainsString('&lt;b&gt;P&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('style=', $html);
    }
}
