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

    public function testUnderspendIsHeldUntilSpent(): void
    {
        $past = new PastProjects(self::$db);
        $ledger = new FinanceLedger(self::$db);
        $in = ['name' => 'Held', 'starts_on' => '2017-01-01', 'ends_on' => '2017-06-30', 'approved' => '1000', 'spent' => '700'];
        $id = $past->save(0, $in, 'f@x');
        $before = $past->underspendHeld($ledger);
        $use = ['spent_on' => '2018-03-05', 'amount' => '200', 'activity' => 'Workshop', 'approved_by' => 'PO'];
        $past->addUse($id, $use, 'f@x');
        $this->assertSame([20000, $before - 20000, 20000], [$past->used($id), $past->underspendHeld($ledger), $past->spendingByYear()[2018]['spent']]);

        $refused = function (callable $work): void {
            try { $work(); $this->fail('Should have been refused'); } catch (InvalidArgumentException $e) { $this->addToAssertionCount(1); }
        };
        $refused(fn() => $past->addUse($id, $use, 'f@x'));                    // only 100 is left
        $refused(fn() => $past->addUse($id, ['approved_by' => ''] + $use, 'f@x'));
        $refused(fn() => $past->save($id, ['spent' => '900'] + $in, 'f@x'));  // would leave less than was used

        // Part of a later project's total: counted there, once.
        $later = ['name' => 'Later', 'starts_on' => '2019-01-01', 'ends_on' => '2019-06-30', 'approved' => '500', 'spent' => '550', 'carried_in' => '50'];
        $other = $past->save(0, $later, 'f@x');
        [$held, $year] = [$past->underspendHeld($ledger), $past->spendingByYear()[2019]['spent']];
        $past->addUse($id, ['spent_on' => '2019-02-01', 'amount' => '50', 'reported_project_id' => $other] + $use, 'f@x');
        $this->assertSame([$held, $year], [$past->underspendHeld($ledger), $past->spendingByYear()[2019]['spent']]);
        $refused(fn() => $past->save($other, ['carried_in' => ''] + $later, 'f@x'));

        $past->voidUse($id, (int) $past->uses($id)[0]['id'], 'f@x');
        $this->assertSame(5000, $past->used($id));
    }

    public function testTdsIsNeitherSpentNorAvailable(): void
    {
        $past = new PastProjects(self::$db);
        $ledger = new FinanceLedger(self::$db);
        $before = $past->underspendHeld($ledger);
        $in = ['name' => 'Taxed', 'starts_on' => '2015-01-01', 'ends_on' => '2015-06-30', 'approved' => '1000', 'tds' => '40', 'spent' => '900'];
        $id = $past->save(0, $in, 'f@x');
        $this->assertSame([4000, 90000], [$ledger->totals($id)['tds'], $past->spendingByYear()[2015]['spent']]);
        $this->assertSame($before + 6000, $past->underspendHeld($ledger));
        $this->expectException(InvalidArgumentException::class);
        $past->save($id, ['returned' => '61'] + $in, 'f@x');
    }

    public function testDismissedLeftoverClearsWithoutCountingAsSpending(): void
    {
        $past = new PastProjects(self::$db);
        $ledger = new FinanceLedger(self::$db);
        $id = $past->save(0, ['name' => 'Paise', 'starts_on' => '2013-01-01', 'ends_on' => '2013-06-30', 'approved' => '100', 'spent' => '99.89'], 'f@x');
        $row = fn() => $ledger->project($id);
        $this->assertSame(11, $past->balance($row(), $ledger->totals($id)));
        $past->addUse($id, ['spent_on' => '2014-01-01', 'amount' => '0.11', 'activity' => 'Too small to use', 'approved_by' => 'PO', 'dismissed' => '1'], 'f@x');
        $this->assertSame(0, $past->balance($row(), $ledger->totals($id)));
        $this->assertArrayNotHasKey(2014, $past->spendingByYear());
    }

    public function testStaffAndCommunicationsPaidOnNewYearsDayCountInTheYearBefore(): void
    {
        $past = new PastProjects(self::$db);
        $ledger = new FinanceLedger(self::$db);
        $id = $ledger->createProject(['name' => 'New Year', 'starts_on' => '2010-12-01', 'ends_on' => '2011-01-31', 'drive_url' => 'https://drive.google.com/x'], 'f@x');
        $category = array_column($ledger->categories(), 'id', 'name');
        foreach ([['Staff related expenses', 'staff', '1'], ['Communications and materials', 'project', '2'], ['Other', 'project', '4']] as [$name, $component, $price]) {
            $ledger->addExpense($id, ['spent_on' => '2011-01-01', 'category_id' => $category[$name], 'component' => $component, 'description' => $name, 'units' => '1', 'unit_price' => $price, 'inr_per_usd' => '80'], '', 'f@x');
        }
        $years = $past->spendingByYear();
        $this->assertSame([300, 400], [$years[2010]['spent'], $years[2011]['spent']]);
    }
}
