<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for the home page member numbers (MemberModel::statsFrom, used by member_stats()).
 * No framework needed:
 *
 * Runs against an in-memory SQLite database (needs the pdo_sqlite extension), so it touches no real data.
 * Exits with status 1 if any check fails. Meant to be ported to PHPUnit when that is added.
 */
/** @preserveGlobalState disabled */
final class MemberStatsTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../models/MemberModel.php';

        $failures = 0;
        $checks = 0;

        function freshDb(array $rows): PDO {
            $pdo = new PDO('sqlite::memory:', null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $pdo->exec('CREATE TABLE members (id INTEGER PRIMARY KEY AUTOINCREMENT, member_id TEXT NOT NULL,
                email TEXT NOT NULL, chapter TEXT NOT NULL, expires_at TEXT NOT NULL)');
            $ins = $pdo->prepare('INSERT INTO members (member_id, email, chapter, expires_at) VALUES (:m, :e, :c, :x)');
            foreach ($rows as $r) $ins->execute(['m' => $r[0], 'e' => $r[1], 'c' => $r[2], 'x' => $r[3]]);
            return $pdo;
        }

        $now = '2026-12-19 10:00:00';

        $s = MemberModel::statsFrom(freshDb([]), $now);
        check('empty table is all zeros', $s === ['people' => 0, 'active' => 0, 'memberships' => 0]);

        $s = MemberModel::statsFrom(freshDb([
            ['D1', 'a@x.org', 'generic', '2027-06-01 00:00:00'],
        ]), $now);
        check('one active member', $s === ['people' => 1, 'active' => 1, 'memberships' => 1]);

        $s = MemberModel::statsFrom(freshDb([
            ['D1', 'a@x.org', 'generic',       '2027-06-01 00:00:00'],
            ['D1', 'a@x.org', 'amu',           '2027-07-01 00:00:00'],
            ['D1', 'a@x.org', 'photographers', '2025-01-01 00:00:00'],
        ]), $now);
        check('one ID in three clubs is one person, three memberships', $s === ['people' => 1, 'active' => 1, 'memberships' => 3]);

        $s = MemberModel::statsFrom(freshDb([
            ['D1', 'a@x.org', 'generic', '2025-01-01 00:00:00'],
            ['D1', 'a@x.org', 'amu',     '2025-02-01 00:00:00'],
        ]), $now);
        check('all memberships expired: person counted, not active', $s === ['people' => 1, 'active' => 0, 'memberships' => 2]);

        $s = MemberModel::statsFrom(freshDb([
            ['D1', 'a@x.org', 'generic', '2025-01-01 00:00:00'],
            ['D1', 'a@x.org', 'amu',     '2027-01-01 00:00:00'],
        ]), $now);
        check('one unexpired club makes the person active', $s['active'] === 1);

        $s = MemberModel::statsFrom(freshDb([
            ['D1', 'a@x.org', 'generic', '2027-01-01 00:00:00'],
            ['D2', 'b@x.org', 'generic', '2025-01-01 00:00:00'],
            ['D3', 'c@x.org', 'generic', '2027-01-01 00:00:00'],
        ]), $now);
        check('several people', $s === ['people' => 3, 'active' => 2, 'memberships' => 3]);

        $s = MemberModel::statsFrom(freshDb([
            ['D1', 'a@x.org', 'generic', '2026-12-19 10:00:00'],
        ]), $now);
        check('expiring exactly now is not active', $s['active'] === 0);

        $s = MemberModel::statsFrom(freshDb([
            ['',    'a@x.org', 'generic', '2027-01-01 00:00:00'],
            ['   ', 'b@x.org', 'generic', '2027-01-01 00:00:00'],
            ['D4',  'c@x.org', 'generic', '2027-01-01 00:00:00'],
        ]), $now);
        check('blank Member IDs are ignored, like the old PHP loop', $s === ['people' => 1, 'active' => 1, 'memberships' => 1]);

        $s = MemberModel::statsFrom(freshDb([
            [' D5 ', 'a@x.org', 'generic', '2027-01-01 00:00:00'],
            ['D5',   'a@x.org', 'amu',     '2027-01-01 00:00:00'],
        ]), $now);
        check('IDs are trimmed before counting people', $s['people'] === 1 && $s['memberships'] === 2);

        $s = MemberModel::statsFrom(freshDb([['D1', 'a@x.org', 'generic', '2027-01-01 00:00:00']]));
        check('default clock is the real time', $s['active'] === 1);
    }
}
