<?php
require_once dirname(__DIR__, 2) . '/includes/finance_export.php';

final class FinanceLedgerTest extends DatabaseTestCase
{
    private FinanceLedger $l;
    private int $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->l = new FinanceLedger(self::$db);
        $this->id = $this->l->createProject(['drive_url' => 'https://drive.google.com/x', 'name' => 'P', 'starts_on' => '2026-07-01', 'ends_on' => '2026-12-31'], 'f@x');
    }

    private function cat(string $name): int { return (int) array_column($this->l->categories(), 'id', 'name')[$name]; }

    private function expense(array $over = []): array
    {
        return $over + ['spent_on' => '2026-07-08', 'category_id' => $this->cat('Food and beverages'), 'component' => 'project', 'description' => 'Lunch',
            'units' => '2', 'unit_price' => '500', 'inr_per_usd' => '95'];
    }

    private function refused(callable $work): void
    {
        try { $work(); } catch (InvalidArgumentException $e) { $this->addToAssertionCount(1); return; }
        $this->fail('Should have been refused.');
    }

    public function testReleasesExpensesAndVoidsAddUp(): void
    {
        $this->l->addRelease($this->id, ['released_on' => '2026-07-01', 'component' => 'project', 'gross' => '1,00,000'], '', 'f@x');
        $this->l->addRelease($this->id, ['released_on' => '2026-07-01', 'component' => 'staff', 'gross' => '50000'], '', 'f@x');
        $first = $this->l->addExpense($this->id, $this->expense(), '', 'f@x');
        $this->l->addExpense($this->id, $this->expense(['description' => 'Tea']), '', 'f@x');
        $this->l->void('expense', $this->id, $first, 'entered twice', 'f@x');

        $t = $this->l->totals($this->id);
        $this->assertSame([15000000, 600000, 14400000, 100000, 14300000], [$t['gross'], $t['tds'], $t['net'], $t['spent'], $t['in_hand']]);
        $this->assertCount(2, $this->l->expenses($this->id));
        $this->assertSame(['1', '2'], array_map([FinanceLedger::class, 'voucher'], $this->l->expenses($this->id)));
        $this->refused(fn() => $this->l->addExpense($this->id, $this->expense(['inr_per_usd' => '']), '', 'f@x'));
        $this->refused(fn() => $this->l->addExpense($this->id, $this->expense(['spent_on' => '2027-01-05']), '', 'f@x'));
    }

    public function testOrganiserRequestBecomesAReservation(): void
    {
        $this->l->updateProject($this->id, ['drive_url' => 'https://drive.google.com/x', 'name' => 'P', 'starts_on' => '2026-07-01'], 'f@x');
        $this->l->changeEndDate($this->id, '2099-12-31', 'test', '', 'f@x');
        $this->l->setBudgetLine($this->id, $this->cat('Prizes and awards'), 'project', '50000', '50000', 'f@x');
        $ask = ['project_id' => $this->id, 'amounts' => [$this->cat('Prizes and awards') => '5000', $this->cat('Food and beverages') => ''], 'name' => 'Contest', 'details' => 'Prizes for winners', 'planned_on' => '2099-01-01'];
        $this->refused(fn() => $this->l->requestFunds(['amounts' => [$this->cat('CA fees') => '1']] + $ask, 'o@x'));
        $this->refused(fn() => $this->l->requestFunds(['amounts' => []] + $ask, 'o@x'));
        $this->refused(fn() => $this->l->requestFunds(['details' => '  '] + $ask, 'o@x'));
        $this->l->requestFunds($ask, 'o@x');
        $this->assertCount(1, $this->l->fundRequests($this->id));   // the blank line asks for nothing
        $r = (int) $this->l->fundRequests($this->id)[0]['id'];
        $this->refused(fn() => $this->l->approveRequest($this->id, $r, '5000', '', 'f@x'));   // nothing in the bank yet
        $this->l->addRelease($this->id, ['released_on' => '2026-07-01', 'component' => 'project', 'net' => '10000', 'tds' => '0'], '', 'f@x');
        $this->l->approveRequest($this->id, $r, '4000', '', 'f@x');
        $this->assertSame(400000, $this->l->totals($this->id)['reserved']);
        $this->assertSame('Reserved', $this->l->fundRequests(null, 'o@x')[0]['status']);
        $this->refused(fn() => $this->l->declineRequest($this->id, $r, 'late', 'f@x'));
    }

    public function testReservationsShowInTheirBudgetLine(): void
    {
        $food = $this->cat('Food and beverages'); $travel = $this->cat('Travel and accommodation');
        $this->l->addRelease($this->id, ['released_on' => '2026-07-01', 'component' => 'project', 'net' => '50000', 'tds' => '0'], '', 'f@x');
        $this->l->setBudgetLine($this->id, $food, 'project', '', '10000', 'f@x');
        $this->l->addExpense($this->id, $this->expense(), '', 'f@x');   // 1,000 on food
        $line = fn(int $cat) => array_column($this->l->budget($this->id), null, 'category_id')[$cat] ?? null;
        $this->refused(fn() => $this->l->reserve($this->id, 'Meetup', '100', '2026-09-01', '', 'f@x'));

        $this->l->reserve($this->id, 'Meetup', '3000', '2026-09-01', "$food/project", 'f@x');
        $this->assertSame([300000, 590000], [$line($food)['reserved'], $line($food)['remaining']]);   // 9,900 less 1,000 and 3,000

        $r = (int) $this->l->reservations($this->id)[0]['id'];
        $this->l->addExpense($this->id, $this->expense(['reservation_id' => $r]), '', 'f@x');
        $this->assertSame([200000, 200000, 590000], [$line($food)['spent'], $line($food)['reserved'], $line($food)['remaining']]);

        $this->l->setReservationLine($this->id, $r, "$travel/project", 'f@x');   // a line with no budget yet
        $this->assertSame([0, 200000], [$line($food)['reserved'], $line($travel)['reserved']]);
        $this->l->closeReservation($this->id, $r, 'f@x');
        $this->assertNull($line($travel));
    }

    public function testRequestsCoverSeveralLinesAndOnlyRunningProjects(): void
    {
        $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        $this->l->updateProject($this->id, ['drive_url' => 'https://drive.google.com/x', 'name' => 'P', 'starts_on' => '2026-07-01'], 'f@x');
        $this->l->changeEndDate($this->id, '2099-12-31', 'test', '', 'f@x');
        $this->l->setBudgetLine($this->id, $this->cat('Travel and accommodation'), 'project', '50000', '50000', 'f@x');
        $this->l->setBudgetLine($this->id, $this->cat('Food and beverages'), 'project', '50000', '50000', 'f@x');
        $ask = ['project_id' => $this->id, 'name' => 'Meetup', 'details' => 'District meetup', 'planned_on' => $today,
            'amounts' => [$this->cat('Travel and accommodation') => '3000', $this->cat('Food and beverages') => '2000']];
        $this->l->requestFunds($ask, 'o@x');
        $this->assertCount(2, $this->l->fundRequests($this->id));
        $this->assertContains($this->cat('Food and beverages'), array_keys($this->l->requestableCategories($this->id)));
        $this->l->setBudgetLine($this->id, $this->cat('Food and beverages'), 'project', '0', '0', 'f@x');
        // A spent-out or empty budget line can still be asked from.
        $this->assertContains($this->cat('Food and beverages'), array_keys($this->l->requestableCategories($this->id)));

        $this->l->updateProject($this->id, ['drive_url' => 'https://drive.google.com/x', 'name' => 'P', 'starts_on' => '2099-01-01'], 'f@x');
        // A project that has not started can be asked from, for an activity of several days.
        $this->refused(fn() => $this->l->requestFunds(['planned_on' => '2099-02-03', 'planned_to' => '2099-02-01'] + $ask, 'o@x'));
        $this->l->requestFunds(['planned_on' => '2099-02-01', 'planned_to' => '2099-02-03'] + $ask, 'o@x');
        $r = $this->l->fundRequests($this->id)[0];
        $this->assertSame(['2099-02-01', '2099-02-03'], [$r['planned_on'], $r['planned_to']]);
        // Finance may move the dates, and approve before the money is in.
        $this->refused(fn() => $this->l->approveRequest($this->id, (int) $r['id'], '100', '', 'f@x', ['from' => '2099-03-01', 'to' => '2099-03-02']));
        $done = $this->l->approveRequest($this->id, (int) $r['id'], '100', '', 'f@x', ['from' => '2099-03-01', 'to' => '2099-03-02', 'ahead' => true]);
        $this->assertSame(['2099-03-01', '2099-03-02'], [$done['approved_from'], $done['approved_to']]);
    }

    public function testCategoriesBelongToEachProject(): void
    {
        $other = $this->l->createProject(['name' => 'Next', 'starts_on' => '2027-01-31', 'ends_on' => '2027-06-30', 'drive_url' => 'https://drive.google.com/y'], 'f@x');
        $this->l->addCategory($this->id, 'Venue deposits', 'f@x');
        $has = fn(int $p) => in_array('Venue deposits', array_column($this->l->categories(false, $p), 'name'), true);
        $this->assertTrue($has($this->id));
        $this->assertFalse($has($other));
        $this->refused(fn() => $this->l->setBudgetLine($other, $this->cat('Venue deposits'), 'project', '1', '1', 'f@x'));
        $this->refused(fn() => $this->l->addCategory($this->id, 'venue deposits', 'f@x'));

        $food = $this->cat('Food and beverages');
        $this->l->setCategoryActive($this->id, $food, false, 'f@x');
        $this->assertNotContains($food, array_column($this->l->categories(true, $this->id), 'id'));
        $this->assertContains($food, array_column($this->l->categories(true, $other), 'id'));
    }

    public function testReservationsHoldMoneyInTheBank(): void
    {
        $this->l->addRelease($this->id, ['released_on' => '2026-07-01', 'component' => 'project', 'net' => '10000', 'tds' => '0'], '', 'f@x');
        $this->refused(fn() => $this->l->reserve($this->id, 'Contest', '10001', '2026-09-01', $this->cat('Prizes and awards') . '/project', 'f@x'));
        $this->l->reserve($this->id, 'Contest', '8000', '2026-09-01', $this->cat('Prizes and awards') . '/project', 'f@x');
        $r = (int) $this->l->reservations($this->id)[0]['id'];
        $this->assertSame([800000, 200000], [$this->l->totals($this->id)['reserved'], $this->l->totals($this->id)['free']]);

        $big = $this->expense(['units' => '1', 'unit_price' => '3000']);
        $this->refused(fn() => $this->l->addExpense($this->id, $big, '', 'f@x'));
        $paid = $this->l->addExpense($this->id, $big + ['reservation_id' => $r], '', 'f@x');
        $this->assertSame([500000, 200000], [$this->l->totals($this->id)['reserved'], $this->l->totals($this->id)['free']]);
        $this->l->void('expense', $this->id, $paid, 'wrong', 'f@x');
        $this->assertSame(800000, $this->l->totals($this->id)['reserved']);

        $this->l->closeReservation($this->id, $r, 'f@x');
        $this->assertSame([0, 1000000], [$this->l->totals($this->id)['reserved'], $this->l->totals($this->id)['free']]);
        $this->refused(fn() => $this->l->addExpense($this->id, $big + ['reservation_id' => $r], '', 'f@x'));
    }

    public function testBudgetReallocationAndExtensionKeepHistory(): void
    {
        $food = $this->cat('Food and beverages'); $other = $this->cat('Other');
        $this->l->setBudgetLine($this->id, $food, 'project', '10000', '8000', 'f@x');
        $this->l->setBudgetLine($this->id, $other, 'project', '1000', '2000', 'f@x');
        $this->l->addExpense($this->id, $this->expense(), '', 'f@x');   // 1,000 on food
        [$a, $b] = array_column($this->l->budget($this->id), 'id');

        $this->refused(fn() => $this->l->move($this->id, $a, $b, '7001', '2026-08-01', 'why', '', 'f@x'));
        $this->l->move($this->id, $a, $b, '3000', '2026-08-01', 'why', '', 'f@x');
        $lines = $this->l->budget($this->id);
        $this->assertSame([492000, 498000], array_column($lines, 'revised'));   // 8,000 and 2,000 less 1%, then 3,000 moved
        $this->assertSame(1000000, $this->l->totals($this->id)['approved']);   // unchanged by the move
        $this->refused(fn() => $this->l->setBudgetLine($this->id, $food, 'project', '10000', '3500', 'f@x'));

        $this->refused(fn() => $this->l->changeEndDate($this->id, '2026-07-01', 'too early', '', 'f@x'));
        $this->l->changeEndDate($this->id, '2027-02-28', 'extension', '', 'f@x');
        $p = $this->l->project($this->id);
        $this->assertSame(['2026-12-31', '2027-02-28'], [$p['original_ends_on'], $p['ends_on']]);
        $this->assertStringContainsString('Budget reallocated', finance_ca_sheets($this->l, $this->id)['budget-and-date-history.csv']);
    }

    public function testAmountsEnteredWithTheProjectStartTheBalance(): void
    {
        $id = $this->l->createProject(['drive_url' => 'https://drive.google.com/x', 'name' => 'Q', 'starts_on' => '2026-07-01', 'ends_on' => '2026-12-31', 'approved_total' => '2,00,000',
            'received_project' => '99000', 'received_staff' => '45000', 'received_on' => '2026-07-02'], 'f@x');
        $t = $this->l->totals($id);
        $this->assertSame([20000000, 14400000, 600000, 15000000, 5000000], [$t['approved'], $t['net'], $t['tds'], $t['gross'], $t['to_receive']]);

        $this->l->addExpense($id, $this->expense(), '', 'f@x');
        $this->assertSame(14300000, $this->l->totals($id)['in_hand']);
        $this->refused(fn() => $this->l->createProject(['drive_url' => 'https://drive.google.com/x', 'name' => 'R', 'starts_on' => '2026-07-01', 'ends_on' => '2026-12-31', 'received_staff' => 'abc'], 'f@x'));
        $this->assertNotContains('R', array_column($this->l->projects(), 'name'));
    }

    public function testAReallocationIsAnAmountAfterTds(): void
    {
        $admin = $this->cat('Administration and fees'); $ca = $this->cat('CA fees');
        $this->l->setBudgetLine($this->id, $admin, 'project', '', '5000', 'f@x');
        $this->l->setBudgetLine($this->id, $ca, 'project', '', '8000', 'f@x');
        $line = fn(int $cat) => array_column($this->l->budget($this->id), null, 'category_id')[$cat];
        $this->l->move($this->id, $line($admin)['id'], $line($ca)['id'], '80', '2026-12-01', 'CA fee is 8,000', '', 'f@x');

        $this->assertSame([800000, 800000, 8000], [$line($ca)['value'], $line($ca)['revised'], $line($ca)['moved']]);
        $this->assertSame([500000, 487000], [$line($admin)['value'], $line($admin)['revised']]);
        // Saving the budget table again must not fold the move into the approved amount.
        $this->l->saveBudgets($this->id, ["$ca/project" => '8000'], 'f@x');
        $this->assertSame(800000, $line($ca)['revised']);
    }

    public function testBudgetsAreSavedTogether(): void
    {
        $id = $this->l->createProject(['drive_url' => 'https://drive.google.com/x', 'name' => 'E', 'starts_on' => '2026-07-01', 'ends_on' => '2026-12-31'], 'f@x');
        $key = array_key_first($this->l->budgetSheet($id));
        $this->l->saveBudgets($id, [$key => '1,15,000'], 'f@x');
        $this->assertSame(11500000, $this->l->budgetSheet($id)[$key]['value']);
        $this->assertSame(11500000, $this->l->totals($id)['allocated']);
        $this->l->saveBudgets($id, [$key => ''], 'f@x');
        $this->assertNull($this->l->budgetSheet($id)[$key]['value']);
    }

    public function testBankInterestAddsToTheBalanceButNotTheGrant(): void
    {
        $id = $this->l->createProject(['drive_url' => 'https://drive.google.com/x', 'name' => 'I', 'starts_on' => '2026-07-01', 'ends_on' => '2026-12-31', 'approved_total' => '1000'], 'f@x');
        $this->l->addInterest($id, ['received_on' => '2026-09-30', 'amount' => '250.50'], '', 'f@x');
        $t = $this->l->totals($id);
        $this->assertSame([25050, 25050, 0, 100000], [$t['interest'], $t['in_hand'], $t['net'], $t['to_receive']]);
        $this->assertStringContainsString('Bank interest', finance_ca_sheets($this->l, $id)['fund-statement.csv']);
    }

    public function testImportSkipsBlankRowsAndDoesNotDuplicate(): void
    {
        $csv = "Rapid Fund Expense Template,,,,INR\n"
            . "Date,Expense type,Description,Location of purchase,Number of Units,Unit Price (Local),Unit Price (USD),Expense Total (Local),Expense Total (USD),Vendor,Receipt number,Receipt status\n"
            . "Please state the date,Please select,,,,,,,,,,\n"
            . "7/8/2026,Logistics and space,Venue,Nehru Place,1,4720,\$49.58,4720,\$49.58,91SpringBoard,RI-1,Receipt provided\n"
            . "7/21/2026,Merchendize,=Stickers,Online,2,500,,900,,Shop,,\n"
            . "7/22/2026,Unknown thing,x,,1,5,,,,,,\n"
            . ",Food and beverages,,,,,,,,,,\n";

        $rows = $this->l->readCsv($this->id, $csv, '95', 'project')['rows'];
        $this->assertCount(3, $rows);
        $this->assertNotSame('', $rows[2]['error']);
        $this->assertCount(2, $rows[1]['warnings']);   // no USD price, and the sheet's total is off
        $this->assertSame(2, $this->l->import($this->id, $csv, '95', 'project', 'f@x'));
        $this->assertSame(0, $this->l->import($this->id, $csv, '95', 'project', 'f@x'));
        $this->assertStringContainsString("'=Stickers", finance_wmf_csv($this->l, $this->id));
    }

    public function testARequestWithoutAProjectIsFiledByItsDateAndCanBeMoved(): void
    {
        $url = 'https://drive.google.com/x';
        $first = $this->l->createProject(['name' => 'First', 'starts_on' => '2090-01-01', 'ends_on' => '2090-06-30', 'drive_url' => $url], 'f@x');
        $next = $this->l->createProject(['name' => 'Next', 'starts_on' => '2090-07-01', 'ends_on' => '2090-12-31', 'drive_url' => $url], 'f@x');
        $travel = $this->cat('Travel and accommodation');
        $this->assertArrayHasKey($travel, $this->l->openCategories());
        $this->l->requestFunds(['name' => 'Walk', 'details' => 'Photo walk', 'planned_on' => '2090-08-01', 'amounts' => [$travel => '10']], 'o@x');
        $r = $this->l->fundRequests($next)[0];
        $this->assertSame('Walk', $r['name']);
        $this->l->moveRequest($next, (int) $r['id'], $first, 'f@x');
        $this->assertSame((int) $r['id'], (int) $this->l->fundRequests($first)[0]['id']);
    }
}
