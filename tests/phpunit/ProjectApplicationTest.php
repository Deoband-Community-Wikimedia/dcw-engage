<?php
require_once __DIR__ . '/../../models/ProjectApplicationModel.php';

class ProjectApplicationTest extends DatabaseTestCase
{
    private function category(string $name): int { return (int) $this->value('SELECT id FROM finance_categories WHERE name = ?', [$name]); }

    private function draft(): array
    {
        $food = $this->category('Food and beverages');
        return ['name' => 'Year plan', 'starts_on' => '2027-01-01', 'ends_on' => '2027-12-31', 'inr_per_usd' => '90', 'ca_fee' => '8000',
            'items' => [['category_id' => $food, 'details' => 'Lunch', 'units' => '10', 'unit_price' => '100'],
                        ['category_id' => $food, 'details' => 'Tea', 'units' => '2.5', 'unit_price' => '20'],
                        ['category_id' => $this->category('Staff related expenses'), 'details' => 'Coordinator', 'units' => '12', 'unit_price' => '1000'],
                        // A type with nothing typed against it is not an item.
                        ['category_id' => $this->category('Other'), 'details' => '', 'units' => '', 'unit_price' => '']],
            'targets' => ['editors' => '25', 'translatewiki' => '500'], 'open' => [['label' => 'Partnerships', 'target' => 'Two libraries'], []]];
    }

    public function testApprovalFillsBudgetLinesAndTargets(): void
    {
        $m = new ProjectApplicationModel(self::$db);
        $id = $m->save(0, $this->draft(), 'o@x');
        $m->submit($id, 'o@x');
        $lunch = $m->items($id)[0]['id'];
        $project = $m->approve($id, ['approved_on' => '2026-12-01', 'approved' => [$lunch => '600'], 'drive_url' => 'https://drive.google.com/drive/folders/x'], 'w@x');

        $line = fn(string $cat) => self::$db->query('SELECT component, requested_paise, approved_paise FROM finance_budget_lines WHERE project_id = '
            . (int) $project . ' AND category_id = ' . $this->category($cat))->fetch(PDO::FETCH_NUM);
        $this->assertEquals(['project', 105000, 65000], $line('Food and beverages'));
        $this->assertEquals(['staff', 1200000, 1200000], $line('Staff related expenses'));
        $this->assertEquals(['project', 800000, 800000], $line('CA fees'));
        $this->assertSame([25, 500], array_values(array_intersect_key((new ProjectMetricsModel(self::$db, fn() => []))->targets($project), ['editors' => 0, 'translatewiki' => 0])));
        $open = $m->openTargets($project);
        $this->assertSame('Two libraries', $open[0]['target']);
        $m->saveResults($project, [$open[0]['id'] => 'One library']);
        $this->assertSame('One library', $m->openTargets($project)[0]['result']);
    }

    public function testExtraBudgetLinesCanBeNamedAndRenamed(): void
    {
        $m = new ProjectApplicationModel(self::$db);
        $line = fn(string $name) => ['items' => [['name' => $name, 'details' => '', 'units' => '2', 'unit_price' => '50']]] + $this->draft();
        $id = $m->save(0, $line('Venue deposit'), 'o@x');
        $this->assertSame(['Venue deposit'], array_column($m->items($id), 'category'));
        $m->save($id, $line('Hall booking'), 'o@x');
        $this->assertSame(['Hall booking'], array_column($m->items($id), 'category'));
        foreach (['', 'ca FEES'] as $bad) {
            try { $m->save($id, $line($bad), 'o@x'); $this->fail('Should have been refused'); } catch (InvalidArgumentException $e) { $this->addToAssertionCount(1); }
        }
        $m->submit($id, 'o@x');
        $project = $m->approve($id, ['approved_on' => '2026-12-01', 'drive_url' => 'https://drive.google.com/drive/folders/x'], 'w@x');
        $budget = (new FinanceLedger(self::$db))->budget($project);
        $this->assertContains('Hall booking', array_column($budget, 'category'));
    }

    public function testOnlyADraftChangesAndApprovalHappensOnce(): void
    {
        $m = new ProjectApplicationModel(self::$db);
        $id = $m->save(0, $this->draft(), 'o@x');
        $refused = function (callable $work): void {
            try { $work(); $this->fail('Should have been refused'); } catch (InvalidArgumentException $e) { $this->addToAssertionCount(1); }
        };
        $refused(fn() => $m->approve($id, [], 'w@x'));
        $m->submit($id, 'o@x');
        $refused(fn() => $m->save($id, $this->draft(), 'o@x'));
        // A failed approval leaves nothing behind.
        $before = $this->value('SELECT COUNT(*) FROM finance_projects');
        $refused(fn() => $m->approve($id, ['approved_on' => '2026-12-01', 'drive_url' => 'nonsense'], 'w@x'));
        $refused(fn() => $m->approve($id, ['drive_url' => 'https://drive.google.com/drive/folders/y'], 'w@x'));   // no date
        $refused(fn() => $m->approve($id, ['approved_on' => '2099-01-01', 'drive_url' => 'https://drive.google.com/drive/folders/y'], 'w@x'));
        $this->assertSame($before, $this->value('SELECT COUNT(*) FROM finance_projects'));
        $m->approve($id, ['approved_on' => '2026-12-01', 'drive_url' => 'https://drive.google.com/drive/folders/y'], 'w@x');
        $m->setApprovalDate($id, '2026-11-30', 'w@x');
        $this->assertSame('2026-11-30', $m->get($id)['approved_on']);
        $refused(fn() => $m->approve($id, ['drive_url' => 'https://drive.google.com/drive/folders/y'], 'w@x'));
        $refused(fn() => $m->reopen($id, 'o@x'));
    }

    public function testAProjectWithoutAnApplicationGetsOneAndKeepsItsLedger(): void
    {
        $ledger = new FinanceLedger(self::$db);
        $m = new ProjectApplicationModel(self::$db);
        $project = $ledger->createProject(['name' => 'Old', 'starts_on' => '2027-01-01', 'ends_on' => '2027-06-30', 'drive_url' => 'https://drive.google.com/drive/folders/z'], 'o@x');
        $ledger->saveBudgets($project, [$this->category('Food and beverages') . '/project' => '500', $this->category('CA fees') . '/project' => '80'], 'f@x');
        $lines = fn() => self::$db->query('SELECT category_id, requested_paise, approved_paise FROM finance_budget_lines WHERE project_id = ' . (int) $project . ' ORDER BY id')->fetchAll(PDO::FETCH_NUM);
        $before = $lines();

        $id = $m->createForProject($project, 'o@x');
        $this->assertSame($id, $m->createForProject($project, 'o@x'));
        $this->assertSame([50000, 8000], [ProjectApplicationModel::total($m->items($id)[0]), (int) $m->get($id)['ca_fee_paise']]);
        $count = $this->value('SELECT COUNT(*) FROM finance_projects');
        $this->assertNotEmpty($m->items($id));
        self::$db->exec('UPDATE project_applications SET inr_per_usd = 90 WHERE id = ' . (int) $id);
        $m->submit($id, 'o@x');
        try { $m->decline($id, 'w@x'); $this->fail('A funded project cannot be declined'); } catch (InvalidArgumentException $e) { $this->addToAssertionCount(1); }
        $this->assertSame($project, $m->approve($id, ['approved_on' => '2026-12-01'], 'w@x'));
        $this->assertSame($count, $this->value('SELECT COUNT(*) FROM finance_projects'));
        $this->assertEquals($before, $lines());
    }
}
