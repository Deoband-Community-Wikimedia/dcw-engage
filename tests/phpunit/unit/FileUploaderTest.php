<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for upload checks and stored file names (models/FileUploader.php). No framework needed:
 *
 * Detects real content types from small files written to the temp folder, and checks file names without
 * moving anything. Touches no database. Exits with status 1 if any check fails. Meant to be ported to
 * PHPUnit when that is added.
 */
/** @preserveGlobalState disabled */
final class FileUploaderTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../models/FileUploader.php';

        $failures = 0;
        $checks = 0;
        function same(string $name, $got, $want): void {
            check("$name (got " . var_export($got, true) . ", want " . var_export($want, true) . ")", $got === $want);
        }
        function refused(string $name, callable $fn, string $messagePart = ''): void {
            try { $fn(); check("$name: should have been refused", false); }
            catch (Exception $e) { check("$name: message mentions '$messagePart' (got: " . $e->getMessage() . ")", $messagePart === '' || stripos($e->getMessage(), $messagePart) !== false); }
        }

        // Small real files, so the content type is detected from bytes
        $dir = sys_get_temp_dir() . '/uploader_test_' . bin2hex(random_bytes(4));
        mkdir($dir);
        $files = [
            'pdf' => "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n",
            'png' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGP4z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg=='),
            'jpg' => base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA='),
            'php' => "<?php echo 'hi';\n",
            'txt' => "just text\n",
        ];
        $mime = [];
        foreach ($files as $k => $bytes) {
            file_put_contents("$dir/$k", $bytes);
            $mime[$k] = (string) (new finfo(FILEINFO_MIME_TYPE))->file("$dir/$k");
        }
        check('sample PDF is detected as a PDF', $mime['pdf'] === 'application/pdf');
        check('sample PNG is detected as a PNG', $mime['png'] === 'image/png');
        check('sample JPEG is detected as a JPEG', $mime['jpg'] === 'image/jpeg');

        // Extension and content agree
        same('pdf',          FileUploader::checkFile('cv.pdf', $mime['pdf']), 'pdf');
        same('png',          FileUploader::checkFile('scan.png', $mime['png']), 'png');
        same('jpg',          FileUploader::checkFile('photo.jpg', $mime['jpg']), 'jpg');
        same('jpeg',         FileUploader::checkFile('photo.jpeg', $mime['jpg']), 'jpeg');
        same('upper case',   FileUploader::checkFile('CV.PDF', $mime['pdf']), 'pdf');
        same('docx',         FileUploader::checkFile('a.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'), 'docx');
        refused('old Word format', fn() => FileUploader::checkFile('a.doc', 'application/msword'), 'extension');

        // Names with several dots are accepted: the original name is never stored
        same('multi-dot pdf',    FileUploader::checkFile('my.resume.v2.pdf', $mime['pdf']), 'pdf');
        same('multi-dot photo',  FileUploader::checkFile('IMG.2026.12.04.jpg', $mime['jpg']), 'jpg');
        same('inner php part',   FileUploader::checkFile('shell.php.pdf', $mime['pdf']), 'pdf');   // stored as a generated .pdf name
        same('spaces and unicode', FileUploader::checkFile('मेरा बायोडाटा (final).pdf', $mime['pdf']), 'pdf');
        same('control characters', FileUploader::checkFile("cv\x00.pdf", $mime['pdf']), 'pdf');
        same('windows path',     FileUploader::checkFile('C:\\Users\\me\\cv.pdf', $mime['pdf']), 'pdf');

        // Extension and content disagree, or the type is not allowed at all
        refused('png renamed to pdf',  fn() => FileUploader::checkFile('x.pdf', $mime['png']), 'does not match');
        refused('pdf renamed to png',  fn() => FileUploader::checkFile('x.png', $mime['pdf']), 'does not match');
        refused('jpg renamed to docx', fn() => FileUploader::checkFile('x.docx', $mime['jpg']), 'does not match');
        refused('jpeg content as png', fn() => FileUploader::checkFile('x.png', $mime['jpg']), 'does not match');
        refused('php content as pdf',  fn() => FileUploader::checkFile('x.pdf', $mime['php']), 'MIME');
        refused('text content as pdf', fn() => FileUploader::checkFile('x.pdf', $mime['txt']), 'MIME');
        refused('php extension',       fn() => FileUploader::checkFile('x.php', $mime['pdf']), 'extension');
        refused('no extension',        fn() => FileUploader::checkFile('resume', $mime['pdf']), 'extension');
        refused('trailing dot',        fn() => FileUploader::checkFile('resume.', $mime['pdf']), 'extension');
        refused('double extension ending in php', fn() => FileUploader::checkFile('x.pdf.php', $mime['pdf']), 'extension');
        refused('empty detected type', fn() => FileUploader::checkFile('x.pdf', ''), 'MIME');
        refused('svg',                 fn() => FileUploader::checkFile('x.svg', 'image/svg+xml'), 'extension');

        // Content checks
        $pdf = function (string $body) use ($dir): string {
            file_put_contents("$dir/c.pdf", "%PDF-1.7\n$body\n%%EOF\n");
            return "$dir/c.pdf";
        };
        $accepted = function (string $name, string $path, string $ext): void {
            try { FileUploader::checkContent($path, $ext); check($name, true); }
            catch (Exception $e) { check("$name (refused: " . $e->getMessage() . ")", false); }
        };
        foreach ([
            'script action'        => '1 0 obj<</S/JavaScript/JS(app.alert\(1\))>>endobj',
            'script in an object'  => '1 0 obj<</JS 5 0 R>>endobj',
            'launch action'        => '1 0 obj<</S /Launch /F (cmd.exe)>>endobj',
            'hex-spelled name'     => '1 0 obj<</S/J#61vaScript>>endobj',
            'after a stray stream' => "(a stream\n of text) 1 0 obj<</S/Launch>>endobj",
        ] as $name => $body) {
            refused($name, fn() => FileUploader::checkContent($pdf($body), 'pdf'), 'scripts or launch');
        }
        $accepted('plain PDF', $pdf('1 0 obj<</Type/Catalog/OpenAction[2 0 R /Fit]>>endobj'), 'pdf');
        $accepted('web address containing /JS/', $pdf('1 0 obj<</S/URI/URI(https://example.org/JS/JavaScript)>>endobj'), 'pdf');
        $accepted('bytes inside a stream', $pdf("1 0 obj<<>>stream\n\x01/JS(\x02/S/Launch \nendstream endobj"), 'pdf');

        $docx = function (array $entries) use ($dir): string {
            @unlink("$dir/c.docx");
            $zip = new ZipArchive();
            $zip->open("$dir/c.docx", ZipArchive::CREATE);
            foreach ($entries as $name => $text) $zip->addFromString($name, $text);
            $zip->close();
            return "$dir/c.docx";
        };
        $types = '<Types><Override ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>';
        $accepted('plain DOCX', $docx(['[Content_Types].xml' => $types, 'word/document.xml' => '<w/>']), 'docx');
        refused('macro file in DOCX', fn() => FileUploader::checkContent($docx(['[Content_Types].xml' => $types, 'word/vbaProject.bin' => 'x']), 'docx'), 'macros');
        refused('macro-enabled type', fn() => FileUploader::checkContent($docx(['[Content_Types].xml' => '<Override ContentType="application/vnd.ms-word.document.macroEnabled.main+xml"/>']), 'docx'), 'macros');
        refused('broken DOCX', fn() => FileUploader::checkContent("$dir/txt", 'docx'), 'could not be read');

        // Stored names
        $r = str_repeat('a', 16);
        same('with a tracking id',   FileUploader::storedName('RB-2026-0042', 'receipt', 'pdf', $r), "application_RB-2026-0042_receipt_$r.pdf");
        same('tracking id upper-cased', FileUploader::storedName('dcw-ab12cd', 'cv', 'pdf', $r), "application_DCW-AB12CD_cv_$r.pdf");
        same('new submission',       FileUploader::storedName('', 'portfolio', 'png', $r), "application_new_portfolio_$r.png");
        same('field is cleaned',     FileUploader::storedName('', 'Résumé / CV!', 'pdf', $r), "application_new_r__sum_____cv_$r.pdf");
        same('empty field',          FileUploader::storedName('', '!!!', 'pdf', $r), "application_new_file_$r.pdf");
        same('long field is cut',    strlen(FileUploader::storedName('', str_repeat('x', 200), 'pdf', $r)), strlen("application_new_") + 60 + 1 + 16 + 4);
        foreach (['Asha Verma', 'asha@example.org', '../../etc/passwd', "RB-1\n", 'x y-1', 'IS-' . str_repeat('9', 60)] as $notAnId) {
            $n = FileUploader::storedName($notAnId, 'cv', 'pdf', $r);
            check("not a tracking id, so it is not used: " . json_encode($notAnId), strpos($n, 'application_new_cv_') === 0 && strpos($n, '/') === false);
        }
        check('no applicant name can reach the name', strpos(FileUploader::storedName('Asha Verma', 'cv', 'pdf', $r), 'asha') === false);
        check('two names differ when the random part differs', FileUploader::storedName('', 'cv', 'pdf', 'aaaaaaaaaaaaaaaa') !== FileUploader::storedName('', 'cv', 'pdf', 'bbbbbbbbbbbbbbbb'));

        // Whole path: handleUpload refuses before moving anything
        $up = new FileUploader($dir . '/out/');
        refused('too big',      fn() => $up->handleUpload(['error' => UPLOAD_ERR_OK, 'size' => 11 * 1024 * 1024, 'name' => 'a.pdf', 'tmp_name' => "$dir/pdf"], 'cv'), 'maximum size');
        refused('mismatch',     fn() => $up->handleUpload(['error' => UPLOAD_ERR_OK, 'size' => 100, 'name' => 'a.pdf', 'tmp_name' => "$dir/png"], 'cv'), 'does not match');
        same('no file',         $up->handleUpload(['error' => UPLOAD_ERR_NO_FILE], 'cv'), null);
        check('nothing was stored', glob($dir . '/out/*') === []);

        foreach (glob("$dir/out/*") ?: [] as $f) unlink($f);
        @rmdir("$dir/out");
        foreach (glob("$dir/*") as $f) unlink($f);
        rmdir($dir);
    }
}
