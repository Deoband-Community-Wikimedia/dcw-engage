<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for closing an Internet Support request that never gets a receipt
 * (InternetSupportModel::closeWithoutReceipt, listAwaitingReceipt, daysWaiting, isReceiptOverdue).
 * No framework needed:
 *
 * Runs against an in-memory SQLite database (needs the pdo_sqlite extension), so it touches no real data.
 * Exits with status 1 if any check fails. Meant to be ported to PHPUnit when that is added.
 */
/** @preserveGlobalState disabled */
final class InternetReceiptTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../models/InternetSupportModel.php';

        $failures = 0;
        $checks = 0;

        /** A model on an in-memory SQLite database, without the constructor (which opens the real MySQL connection). */
        function modelWith(array $rows): array {
            $pdo = new PDO('sqlite::memory:', null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $pdo->sqliteCreateFunction('NOW', fn() => gmdate('Y-m-d H:i:s'), 0);
            $pdo->exec("CREATE TABLE internet_requests (
                id INTEGER PRIMARY KEY AUTOINCREMENT, tracking_id TEXT, email TEXT, applicant_name TEXT,
                operator TEXT DEFAULT 'Jio', package_name TEXT DEFAULT 'P', package_price_paise INTEGER DEFAULT 29900,
                approved_amount_paise INTEGER, paid_amount_paise INTEGER, status TEXT, recharge_reference TEXT,
                recharged_at TEXT, finance_notes TEXT, closed_by TEXT, closed_at TEXT, receipt_path TEXT DEFAULT '')");
            $ins = $pdo->prepare("INSERT INTO internet_requests (tracking_id, email, applicant_name, status, recharged_at, finance_notes)
                VALUES (:t, :e, :n, :s, :r, :f)");
            foreach ($rows as $r) {
                $ins->execute(['t' => $r[0], 'e' => $r[1], 'n' => $r[2], 's' => $r[3], 'r' => $r[4] ?? null, 'f' => $r[5] ?? null]);
            }
            $ref = new ReflectionClass(InternetSupportModel::class);
            $m = $ref->newInstanceWithoutConstructor();
            $p = $ref->getProperty('db');
            $p->setAccessible(true);
            $p->setValue($m, $pdo);
            return [$m, $pdo];
        }

        // --- Constants --------------------------------------------------------------------------------------------

        check('new status fits status varchar(30)', strlen(InternetSupportModel::CLOSED_WITHOUT_RECEIPT) <= 30);
        check('closed-without-receipt counts as money moved', in_array(InternetSupportModel::CLOSED_WITHOUT_RECEIPT, InternetSupportModel::MONEY_MOVED_STATUSES, true));
        check('Awaiting Receipt, Receipt Submitted and Closed still count as money moved',
            array_diff(['Awaiting Receipt', 'Receipt Submitted', 'Closed'], InternetSupportModel::MONEY_MOVED_STATUSES) === []);
        check('a request that was never recharged is not money moved', !in_array('Approved for Support', InternetSupportModel::MONEY_MOVED_STATUSES, true));

        // --- Waiting time -----------------------------------------------------------------------------------------

        $now = new DateTimeImmutable('2026-12-19 10:00:00', new DateTimeZone('UTC'));
        check('recharged just now: 0 days', InternetSupportModel::daysWaiting('2026-12-19 09:00:00', $now) === 0);
        check('one day and a bit: 1 day', InternetSupportModel::daysWaiting('2026-12-18 08:00:00', $now) === 1);
        check('29 days is not overdue', !InternetSupportModel::isReceiptOverdue('2026-11-20 10:00:00', $now) && InternetSupportModel::daysWaiting('2026-11-20 10:00:00', $now) === 29);
        check('exactly 30 days is overdue', InternetSupportModel::isReceiptOverdue('2026-11-19 10:00:00', $now));
        check('long ago is overdue', InternetSupportModel::isReceiptOverdue('2026-01-01 00:00:00', $now));
        check('a date in the future is 0 days, not negative', InternetSupportModel::daysWaiting('2027-01-01 00:00:00', $now) === 0);
        check('missing date is unknown, not overdue', InternetSupportModel::daysWaiting(null, $now) === null && !InternetSupportModel::isReceiptOverdue(null, $now));
        check('blank and nonsense dates are unknown', InternetSupportModel::daysWaiting('  ', $now) === null && InternetSupportModel::daysWaiting('not a date', $now) === null);

        // --- closeWithoutReceipt ----------------------------------------------------------------------------------

        [$m, $pdo] = modelWith([
            ['T1', 'a@x.org', 'Asha',  'Awaiting Receipt',     '2026-10-01 00:00:00'],
            ['T2', 'b@x.org', 'Bilal', 'Receipt Submitted',    '2026-10-01 00:00:00'],
            ['T3', 'c@x.org', 'Chitra','Approved for Support', null],
            ['T4', 'd@x.org', 'Dev',   'Closed',               '2026-10-01 00:00:00'],
            ['T5', 'e@x.org', 'Esha',  'Awaiting Receipt',     '2026-12-10 00:00:00', 'Receipt was blurry'],
        ]);
        $status = fn(int $id) => $pdo->query("SELECT status FROM internet_requests WHERE id = $id")->fetchColumn();

        check('closes an Awaiting Receipt request', $m->closeWithoutReceipt(1, 'fin@dcw.org') === true);
        check('status is now Closed Without Receipt', $status(1) === 'Closed Without Receipt');
        $row = $pdo->query('SELECT closed_by, closed_at, finance_notes FROM internet_requests WHERE id = 1')->fetch();
        check('closed_by and closed_at are set', $row['closed_by'] === 'fin@dcw.org' && !empty($row['closed_at']));
        check('applicant-facing finance_notes is left alone', $row['finance_notes'] === null);
        check('a second close is refused (already handled)', $m->closeWithoutReceipt(1, 'other@dcw.org') === false);
        check('Receipt Submitted cannot be closed this way', $m->closeWithoutReceipt(2, 'fin@dcw.org') === false && $status(2) === 'Receipt Submitted');
        check('Approved for Support cannot be closed this way', $m->closeWithoutReceipt(3, 'fin@dcw.org') === false && $status(3) === 'Approved for Support');
        check('a Closed request is untouched', $m->closeWithoutReceipt(4, 'fin@dcw.org') === false && $status(4) === 'Closed');
        check('unknown id is refused', $m->closeWithoutReceipt(999, 'fin@dcw.org') === false);

        // --- listAwaitingReceipt ----------------------------------------------------------------------------------

        $list = $m->listAwaitingReceipt();
        check('only Awaiting Receipt rows are listed (the closed one is gone)', count($list) === 1 && $list[0]['tracking_id'] === 'T5');
        check('the list carries the bounced-receipt note', $list[0]['finance_notes'] === 'Receipt was blurry');
        check('the list has no phone or reason column', !array_key_exists('phone_enc', $list[0]) && !array_key_exists('reason', $list[0]));

        [$m2] = modelWith([
            ['N1', 'a@x.org', 'A', 'Awaiting Receipt', '2026-12-10 00:00:00'],
            ['N2', 'b@x.org', 'B', 'Awaiting Receipt', '2026-10-01 00:00:00'],
            ['N3', 'c@x.org', 'C', 'Awaiting Receipt', '2026-11-01 00:00:00'],
        ]);
        check('longest wait first', array_column($m2->listAwaitingReceipt(), 'tracking_id') === ['N2', 'N3', 'N1']);

        // --- The applicant can ask again once it is closed --------------------------------------------------------

        [$m3, $pdo3] = modelWith([['O1', 'a@x.org', 'A', 'Awaiting Receipt', '2026-10-01 00:00:00']]);
        check('an Awaiting Receipt request blocks a new one', $m3->hasOpenRequest('a@x.org') === true);
        $m3->closeWithoutReceipt(1, 'fin@dcw.org');
        check('after closing without a receipt the applicant has no open request', $m3->hasOpenRequest('a@x.org') === false);
    }
}
