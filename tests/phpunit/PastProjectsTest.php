<?php
require_once dirname(__DIR__, 2) . '/models/PastProjects.php';

final class PastProjectsTest extends DatabaseTestCase
{
    public function testTotalsCountOnceInEachYear(): void
    {
        $past = new PastProjects(self::$db);
        $ledger = new FinanceLedger(self::$db);
        $in = ['name' => 'Old', 'starts_on' => '2023-10-01', 'ends_on' => '2024-03-31', 'approved' => '2000', 'spent' => '1,830', 'returned' => '170'];
        $id = $past->save(0, $in, 'f@x');
        $t = $ledger->totals($id);
        $this->assertSame([200000, 183000, 0], [$t['approved'], $t['spent'], $t['free']]);

        // October to December is 92 of the 183 days.
        $this->assertSame([2024 => ['spent' => 91000, 'estimated' => true], 2023 => ['spent' => 92000, 'estimated' => true]], $past->spendingByYear());

        $refused = function (callable $work): void {
            try { $work(); $this->fail('Should have been refused'); } catch (InvalidArgumentException $e) { $this->addToAssertionCount(1); }
        };
        $refused(fn() => $past->save(0, ['ends_on' => '2099-01-01'] + $in, 'f@x'));
        $category = array_column($ledger->categories(), 'id', 'name')['Other'];
        $expense = ['spent_on' => '2024-02-01', 'category_id' => $category, 'component' => 'project', 'description' => 'x', 'units' => '1', 'unit_price' => '5', 'inr_per_usd' => '80'];
        $refused(fn() => $ledger->addExpense($id, $expense, '', 'f@x'));

        // A project with entries cannot also take totals.
        $other = $ledger->createProject(['name' => 'Led', 'starts_on' => '2024-01-01', 'ends_on' => '2024-12-31', 'drive_url' => 'https://drive.google.com/x'], 'f@x');
        $ledger->addExpense($other, $expense, '', 'f@x');
        $refused(fn() => $past->save($other, $in, 'f@x'));
        $this->assertSame(91500, $past->spendingByYear()[2024]['spent']);
    }

    public function testInterestKeptUnderspendAndLaterYear(): void
    {
        $past = new PastProjects(self::$db);
        $ledger = new FinanceLedger(self::$db);
        $first = ['name' => 'A', 'starts_on' => '2019-01-01', 'ends_on' => '2019-06-30', 'approved' => '1000', 'interest' => '50', 'spent' => '800'];
        $id = $past->save(0, $first, 'f@x');
        $this->assertSame(5000, $ledger->totals($id)['interest']);
        $this->assertSame(25000, $past->underspendHeld($ledger));

        $past->save(0, ['name' => 'B', 'starts_on' => '2020-11-01', 'ends_on' => '2021-01-15', 'approved' => '500', 'spent' => '600',
            'carried_in' => '100', 'later_year' => '150'], 'f@x');
        $this->assertSame(15000, $past->underspendHeld($ledger));
        $years = $past->spendingByYear();
        $this->assertSame([['spent' => 15000, 'estimated' => false], ['spent' => 45000, 'estimated' => false]], [$years[2021], $years[2020]]);

        // An overspend saves, and leaves what other projects kept alone.
        $past->save(0, ['spent' => '1100', 'interest' => ''] + $first, 'f@x');
        $this->assertSame(15000, $past->underspendHeld($ledger));

        foreach ([['later_year' => '1'], ['spent' => '2000', 'returned' => '1'], ['carried_in' => '900']] as $wrong) {
            try { $past->save(0, $wrong + $first, 'f@x'); $this->fail('Should have been refused'); } catch (InvalidArgumentException $e) { $this->addToAssertionCount(1); }
        }
    }
}
