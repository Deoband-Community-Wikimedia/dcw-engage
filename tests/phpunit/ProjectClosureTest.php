<?php
require_once __DIR__ . '/../../models/ProjectClosureModel.php';

class ProjectClosureTest extends DatabaseTestCase
{
    private function refused(callable $work): void
    {
        try { $work(); $this->fail('Should have been refused'); } catch (InvalidArgumentException $e) { $this->addToAssertionCount(1); }
    }

    public function testEachClosureLocksItsOwnSide(): void
    {
        $ledger = new FinanceLedger(self::$db);
        $metrics = new ProjectMetricsModel(self::$db, fn() => []);
        $closures = new ProjectClosureModel(self::$db);
        $id = $ledger->createProject(['name' => 'Done', 'starts_on' => '2026-01-01', 'ends_on' => '2026-06-30', 'drive_url' => 'https://drive.google.com/drive/folders/x'], 'o@x');
        $metrics->save($id, '', '', ['extra_participants' => '4']);

        $this->refused(fn() => $closures->close($id, 'financial', '2026-06-01', '', 'f@x'));   // before the project ended
        $closures->close($id, 'financial', '2026-08-01', '', 'f@x');
        $this->assertSame('Financially closed', $closures->state($id));
        $this->refused(fn() => $ledger->addInterest($id, ['amount' => '1', 'received_on' => '2026-08-02'], '', 'f@x'));
        $this->refused(fn() => $ledger->setReportRate($id, '90', 'f@x'));
        $metrics->save($id, '', '', ['extra_participants' => '5']);   // metrics stay open

        $closures->close($id, 'procedural', '2026-09-01', '', 'o@x');
        $this->assertSame('Completed', $closures->state($id));
        $this->refused(fn() => $metrics->save($id, '', '', []));
        $this->assertSame(5, $metrics->report($ledger->project($id))['metrics']['participants']);

        $closures->reopen($id, 'financial', 'Correction', 'w@x');
        $ledger->setReportRate($id, '90.5', 'f@x');
        $this->assertSame('90.5000', $ledger->project($id)['inr_per_usd']);
        $this->assertSame('Procedurally closed', $closures->state($id));
    }
}
