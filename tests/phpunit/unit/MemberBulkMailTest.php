<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for models/MemberBulkMailModel.php: who receives a bulk email and what happens to its PDF. No framework:
 *
 * Runs against an in-memory SQLite database (needs pdo_sqlite) and a temporary folder, so it touches no real data.
 * Covers: audience, struck-off and duplicate addresses, hand-picked recipients (a pick can only narrow the audience),
 * queueing with and without a PDF, the PDF being kept inside uploads/bulk_email only and deleted when the message is
 * cancelled or done, and a stored path that tries to escape the folder. Exits with status 1 if any check fails.
 * Meant to be ported to PHPUnit when that is added.
 */
/** @preserveGlobalState disabled */
final class MemberBulkMailTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../models/MemberBulkMailModel.php';

        $failures = 0; $checks = 0;

        $root = sys_get_temp_dir() . '/bulk_test_' . bin2hex(random_bytes(4));
        mkdir($root, 0700, true);
        register_shutdown_function(static function () use ($root) {
            exec('rm -rf ' . escapeshellarg($root));
        });

        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $pdo->exec("CREATE TABLE members (id INTEGER PRIMARY KEY AUTOINCREMENT, member_id TEXT, full_name TEXT, email TEXT, chapter TEXT, status TEXT)");
        $pdo->exec("CREATE TABLE member_strikes (id INTEGER PRIMARY KEY AUTOINCREMENT, member_id TEXT, lifted_at TEXT)");
        $pdo->exec("CREATE TABLE member_bulk_emails (id INTEGER PRIMARY KEY AUTOINCREMENT, subject TEXT, body TEXT, audience TEXT, created_by TEXT,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP, status TEXT DEFAULT 'queued', total INTEGER DEFAULT 0,
            attachment_path TEXT, attachment_size INTEGER, attachment_sha TEXT, doc_type TEXT DEFAULT '', doc_other TEXT DEFAULT '')");
        $pdo->exec("CREATE TABLE member_bulk_recipients (id INTEGER PRIMARY KEY AUTOINCREMENT, bulk_id INTEGER, member_id TEXT, email TEXT, name TEXT DEFAULT '',
            status TEXT DEFAULT 'pending', attempts INTEGER DEFAULT 0, sent_at TEXT, UNIQUE (bulk_id, email))");

        $ins = $pdo->prepare('INSERT INTO members (member_id, full_name, email, chapter, status) VALUES (?,?,?,?,?)');
        foreach ([
            ['A00000001', 'Asha Verma',   'asha@example.org',  'generic', 'active'],
            ['A00000002', 'Bilal Khan',   'bilal@example.org', 'generic', 'active'],
            ['A00000003', 'Chitra Rao',   'chitra@example.org','generic', 'active'],
            ['A00000004', 'Dev Anand',    'dev@example.org',   'generic', 'expired'],     // not active
            ['A00000005', 'Esha Gupta',   'esha@example.org',  'generic', 'active'],      // struck off below
            ['A00000006', 'Farah Ali',    'ASHA@example.org',  'generic', 'active'],      // same address as Asha (different case)
            ['A00000007', 'Gita Nair',    'not-an-email',      'generic', 'active'],      // unusable address
            ['A00000001', 'Asha Verma',   'asha@example.org',  'amu',     'active'],      // second chapter, same person
            ['A00000002', 'Bilal Khan',   'bilal@example.org', 'amu',     'active'],
        ] as $r) $ins->execute($r);
        $pdo->exec("INSERT INTO member_strikes (member_id, lifted_at) VALUES ('A00000005', NULL)");
        $pdo->exec("INSERT INTO member_strikes (member_id, lifted_at) VALUES ('A00000003', '2026-01-01')");   // lifted: counts again

        $m = new MemberBulkMailModel($pdo, $root);
        $ids = fn(array $people) => array_column($people, 'member_id');

        // --- the audience -----------------------------------------------------------------------------------------------
        $all = $m->recipients('all');
        check('all: active, not struck off, one per address, valid address',
            $ids($all) === ['A00000001', 'A00000002', 'A00000003'], $ids($all));
        check('a lifted strike counts again', in_array('A00000003', $ids($all), true));
        check('struck-off member excluded', !in_array('A00000005', $ids($all), true));
        check('expired member excluded', !in_array('A00000004', $ids($all), true));
        check('same address twice: only the first', !in_array('A00000006', $ids($all), true));
        check('unusable address excluded', !in_array('A00000007', $ids($all), true));
        check('unknown audience is empty', $m->recipients('nope') === []);
        check('a chapter audience', $ids($m->recipients('amu')) === ['A00000001', 'A00000002']);

        // --- hand-picked recipients ---------------------------------------------------------------------------------------
        check('pick narrows the audience', $ids($m->recipients('all', ['A00000002'])) === ['A00000002']);
        check('pick of everyone is the same as no pick', $ids($m->recipients('all', ['A00000001', 'A00000002', 'A00000003'])) === $ids($all));
        check('an empty pick is nobody', $m->recipients('all', []) === []);
        check('a pick cannot add a struck-off member', $m->recipients('all', ['A00000005']) === []);
        check('a pick cannot add an expired member', $m->recipients('all', ['A00000004']) === []);
        check('a pick cannot add someone from another audience', $ids($m->recipients('amu', ['A00000003'])) === []);
        check('a pick cannot add an invented ID', $m->recipients('all', ['Z99999999', "A00000001' OR '1'='1"]) === []);
        check('a pick keeps only the ticked people among others', $ids($m->recipients('all', ['A00000001', 'A00000004', 'Z1'])) === ['A00000001']);

        // --- queueing ----------------------------------------------------------------------------------------------------
        [$id1, $n1] = $m->queue('Hello', 'Body', 'all', 'owner@example.org');
        check('queue everyone: 3 recipients', $n1 === 3 && (int) $pdo->query("SELECT COUNT(*) FROM member_bulk_recipients WHERE bulk_id = $id1")->fetchColumn() === 3);
        check('no PDF recorded', $pdo->query("SELECT attachment_path FROM member_bulk_emails WHERE id = $id1")->fetchColumn() === null);
        check('no PDF folder created without a PDF', !is_dir("$root/uploads/bulk_email"));

        [$id2, $n2] = $m->queue('Picked', 'Body', 'all', 'owner@example.org', null, ['A00000003', 'A00000001', 'A00000004']);
        check('queue picked: only the valid picked people', $n2 === 2);
        $got = $pdo->query("SELECT member_id FROM member_bulk_recipients WHERE bulk_id = $id2 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
        check('queue picked: stored recipients', $got === ['A00000001', 'A00000003'], $got);

        $threw = false;
        try { $m->queue('Nobody', 'Body', 'all', 'owner@example.org', null, []); } catch (InvalidArgumentException $e) { $threw = true; }
        check('queueing an empty pick is refused', $threw);
        check('and leaves no row behind', (int) $pdo->query("SELECT COUNT(*) FROM member_bulk_emails")->fetchColumn() === 2);

        // --- a PDF ---------------------------------------------------------------------------------------------------------
        $pdf = "$root/upload.pdf";
        file_put_contents($pdf, "%PDF-1.4\nfake\n%%EOF");
        $att = ['path' => $pdf, 'doc_type' => 'other', 'doc_other' => 'Notice', 'size' => filesize($pdf), 'sha' => 'abc123abc123'];
        [$id3, $n3] = $m->queue('With PDF', 'Body', 'all', 'owner@example.org', $att);
        $row = $pdo->query("SELECT * FROM member_bulk_emails WHERE id = $id3")->fetch();
        check('PDF path is inside uploads/bulk_email', strpos((string) $row['attachment_path'], 'uploads/bulk_email/bulk_' . $id3 . '_') === 0 && substr($row['attachment_path'], -4) === '.pdf');
        check('PDF file exists and has the same content', is_file("$root/{$row['attachment_path']}") && file_get_contents("$root/{$row['attachment_path']}") === file_get_contents($pdf));
        check('file name does not hold the uploaded name or any member name', strpos(basename($row['attachment_path']), 'upload') === false && strpos($row['attachment_path'], 'Asha') === false);
        check('size, hash and document type recorded', (int) $row['attachment_size'] === $att['size'] && $row['attachment_sha'] === 'abc123abc123' && $row['doc_type'] === 'other' && $row['doc_other'] === 'Notice');
        check('file is not world-readable', (fileperms("$root/{$row['attachment_path']}") & 0007) === 0);

        $batchRow = ['attachment_path' => $row['attachment_path'], 'doc_type' => 'other', 'doc_other' => 'Notice'];
        $a = $m->attachmentFor($batchRow);
        check('attachmentFor: path, type and name parts', is_array($a) && $a['path'] === "$root/{$row['attachment_path']}" && $a['doc_type'] === 'other' && $a['type'] === 'application/pdf');
        check('attachmentFor: a message without a PDF is null', $m->attachmentFor(['attachment_path' => null]) === null && $m->attachmentFor([]) === null);
        check('attachmentFor: missing file is false', $m->attachmentFor(['attachment_path' => 'uploads/bulk_email/gone.pdf']) === false);
        // Real files outside the bulk folder: refusing them must come from the guard, not from the file being absent.
        mkdir("$root/includes", 0700, true);
        file_put_contents("$root/includes/config.php", '<?php return [];');
        file_put_contents("$root/uploads/other.pdf", '%PDF-');
        check('attachmentFor: a real file outside the folder is refused', $m->attachmentFor(['attachment_path' => 'includes/config.php']) === false);
        check('attachmentFor: a sibling folder of uploads is refused', $m->attachmentFor(['attachment_path' => 'uploads/other.pdf']) === false);
        check('attachmentFor: .. to a real file is refused', $m->attachmentFor(['attachment_path' => 'uploads/bulk_email/../../includes/config.php']) === false);
        check('attachmentFor: an absolute path is refused', $m->attachmentFor(['attachment_path' => "$root/includes/config.php"]) === false);

        // A failed queue must not leave a file behind.
        $before = glob("$root/uploads/bulk_email/*.pdf");
        $bad = $att; $bad['path'] = "$root/does-not-exist.pdf";
        $threw = false;
        try { $m->queue('Fails', 'Body', 'all', 'owner@example.org', $bad); } catch (Throwable $e) { $threw = true; }
        check('a PDF that cannot be saved fails the queue', $threw);
        check('and leaves no new file or row', glob("$root/uploads/bulk_email/*.pdf") === $before && (int) $pdo->query("SELECT COUNT(*) FROM member_bulk_emails")->fetchColumn() === 3);

        // --- the PDF is deleted when the message ends --------------------------------------------------------------------
        $file3 = "$root/{$row['attachment_path']}";
        check('a queued message keeps its PDF', $m->purgeFinishedAttachments() === 0 && is_file($file3));
        check('cancel works', $m->cancel($id3) === true);
        check('cancel deletes the PDF', !is_file($file3));
        check('and clears the path', $pdo->query("SELECT attachment_path FROM member_bulk_emails WHERE id = $id3")->fetchColumn() === null);
        check('cancelling twice is refused', $m->cancel($id3) === false);

        [$id4] = $m->queue('Done soon', 'Body', 'all', 'owner@example.org', $att);
        $file4 = "$root/" . $pdo->query("SELECT attachment_path FROM member_bulk_emails WHERE id = $id4")->fetchColumn();
        $pdo->exec("UPDATE member_bulk_emails SET status = 'done' WHERE id = $id4");   // the cron closed it
        check('a finished message: the sweep deletes the PDF', $m->purgeFinishedAttachments() === 1 && !is_file($file4));
        check('the sweep is repeatable', $m->purgeFinishedAttachments() === 0);

        [$id5] = $m->queue('Stopped', 'Body', 'all', 'owner@example.org', $att);
        $m->cancelMissingAttachment($id5);
        check('cancelMissingAttachment stops the message', $pdo->query("SELECT status FROM member_bulk_emails WHERE id = $id5")->fetchColumn() === 'cancelled');
        check('and the next sweep removes its PDF', $m->purgeFinishedAttachments() === 1);

        // A tampered row cannot make the sweep delete something else.
        $victim = "$root/precious.txt"; file_put_contents($victim, 'keep');
        $pdo->exec("INSERT INTO member_bulk_emails (subject, body, audience, created_by, status, attachment_path) VALUES ('t','b','all','x','done','uploads/bulk_email/../../precious.txt')");
        $m->purgeFinishedAttachments();
        check('a path with .. is never deleted by the sweep', is_file($victim));
    }
}
