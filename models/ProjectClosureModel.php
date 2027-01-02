<?php
/**
 * A project closes twice, in either order: financially when the CA report is accepted, which locks the ledger, and
 * procedurally when the activity report is approved, which locks the metrics. Both together make it completed.
 */
require_once __DIR__ . '/FinanceLedger.php';
require_once __DIR__ . '/ProjectMetricsModel.php';

class ProjectClosureModel
{
    public const KINDS = ['financial', 'procedural'];

    private PDO $db;

    public function __construct(?PDO $db = null) { $this->db = $db ?? DB::getInstance()->getConnection(); }

    private static function q(PDO $db, string $sql, array $args = []): PDOStatement
    {
        $st = $db->prepare($sql);
        $st->execute($args);
        return $st;
    }

    /** The closure of this kind now in force, or null. */
    public static function current(PDO $db, int $project, string $kind): ?array
    {
        return self::q($db, 'SELECT * FROM project_closures WHERE project_id = ? AND kind = ? AND reopened_at IS NULL', [$project, $kind])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Refuses a change to a side of the project that has been closed. */
    public static function guard(PDO $db, int $project, string $kind): void
    {
        if (self::current($db, $project, $kind)) {
            throw new InvalidArgumentException("This project is closed {$kind}ly. " . ($kind === 'financial' ? 'Finance or an owner' : 'An owner') . " has to reopen it before anything can change.");
        }
    }

    public function get(int $project, string $kind): ?array { return self::current($this->db, $project, $kind); }

    /** "Completed", which side is closed, or '' while the project is open. */
    public function state(int $project): string
    {
        $financial = $this->get($project, 'financial');
        $procedural = $this->get($project, 'procedural');
        if ($financial && $procedural) return 'Completed';
        if ($financial) return 'Financially closed';
        return $procedural ? 'Procedurally closed' : '';
    }

    public function close(int $project, string $kind, $on, $link, string $by): void
    {
        if (!in_array($kind, self::KINDS, true)) throw new InvalidArgumentException('Nothing to close.');
        $ledger = new FinanceLedger($this->db);
        $p = $ledger->project($project);
        if (!$p) throw new InvalidArgumentException('That project does not exist.');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', (string) $on);
        if (!$date || $date->format('Y-m-d') !== $on) throw new InvalidArgumentException('Enter the date.');
        $today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        if ($on > $today || $on < $p['ends_on']) throw new InvalidArgumentException('The date must be on or after the end of the project, and not in the future.');
        $link = trim((string) $link);
        if ($link !== '' && (strlen($link) > 500 || !preg_match('~^https://(drive|docs)\.google\.com/\S+$~', $link))) throw new InvalidArgumentException('Enter a Google Drive link.');

        $snapshot = null;
        if ($kind === 'financial') {
            if (array_filter($ledger->reservations($project), fn($r) => $r['left'] > 0)) throw new InvalidArgumentException('Close the open reservations first.');
            if (array_filter($ledger->fundRequests($project), fn($r) => $r['status'] === 'Pending')) throw new InvalidArgumentException('Decide the pending fund requests first.');
        } else {
            $metrics = new ProjectMetricsModel($this->db, fn() => []);
            if ($metrics->pending($project)) throw new InvalidArgumentException('Some people have not been read. Fetch from the wikis first.');
            // The figures as approved: later wiki or contest changes do not alter them.
            $snapshot = json_encode($metrics->report($p), JSON_UNESCAPED_UNICODE);
        }

        $this->db->beginTransaction();
        try {
            self::q($this->db, 'SELECT id FROM finance_projects WHERE id = ? FOR UPDATE', [$project]);
            if ($this->get($project, $kind)) throw new InvalidArgumentException('That is already closed.');
            self::q($this->db, 'INSERT INTO project_closures (project_id, kind, closed_on, drive_url, snapshot, closed_by) VALUES (?,?,?,?,?,?)',
                [$project, $kind, $on, $link, $snapshot, $by]);
            $this->db->commit();
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        AuditLog::activity('project.closed_' . $kind, 'Project #' . $project, $on, $by);
    }

    public function reopen(int $project, string $kind, $reason, string $by): void
    {
        $reason = trim((string) $reason);
        if ($reason === '' || mb_strlen($reason) > 500) throw new InvalidArgumentException('Give a reason of up to 500 characters.');
        $done = self::q($this->db, 'UPDATE project_closures SET reopened_by = ?, reopened_at = UTC_TIMESTAMP(), reopen_reason = ? WHERE project_id = ? AND kind = ? AND reopened_at IS NULL',
            [$by, $reason, $project, $kind])->rowCount();
        if (!$done) throw new InvalidArgumentException('That is not closed.');
        AuditLog::activity('project.reopened_' . $kind, 'Project #' . $project, $reason, $by);
    }
}
