<?php
require_once dirname(__DIR__, 2) . '/models/PaidExpense.php';

final class PaidExpenseTest extends DatabaseTestCase
{
    public function testPaymentAndExpenseHappenTogether(): void
    {
        $l = new FinanceLedger(self::$db);
        $id = $l->createProject(['drive_url' => 'https://drive.google.com/x', 'name' => 'P', 'starts_on' => '2020-01-01', 'ends_on' => '2099-12-31'], 'f@x');
        $p = new PaidExpense(self::$db);
        $category = array_column($l->categories(), 'id', 'name')[PaidExpense::INTERNET_CATEGORY];
        $choice = "$id:$category";
        $this->assertArrayHasKey($choice, $p->choices());
        $e = ['description' => 'Internet recharge IS-1', 'unit_price' => '299.50', 'receipt_no' => 'IS-1'];
        $paid = 0;
        $pay = function () use (&$paid) {
            $paid++;
            self::$db->exec("INSERT INTO finance_categories (name, standard) VALUES ('marker$paid', 0)");
            return true;
        };

        $this->assertTrue($p->payAndRecord($pay, $choice, '90', $e, 'f@x'));
        $this->assertSame([29950], array_map('intval', array_column($l->expenses($id), 'total_paise')));

        // A refused expense undoes the payment step too.
        try { $p->payAndRecord($pay, $choice, '', $e, 'f@x'); $this->fail('No rate'); } catch (InvalidArgumentException $x) {}
        $this->assertEquals(0, $this->value("SELECT COUNT(*) FROM finance_categories WHERE name = 'marker2'"));

        // Nothing chosen: nothing is paid. Already handled or "not from a project": nothing is recorded.
        try { $p->payAndRecord($pay, '', '90', $e, 'f@x'); $this->fail('No choice'); } catch (InvalidArgumentException $x) {}
        $this->assertSame(2, $paid);
        $this->assertFalse($p->payAndRecord(fn() => false, $choice, '90', $e, 'f@x'));
        $this->assertTrue($p->payAndRecord(fn() => true, PaidExpense::NONE, '', $e, 'f@x'));
        $this->assertCount(1, $l->expenses($id));

        $p->noReceipt('IS-1');
        $this->assertSame('Not available', $l->expenses($id)[0]['receipt_status']);
    }
}
