<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for includes/pii_scrub.php, the rules cron/scrub_pii.php applies to each application. No framework,
 * no database; it builds a throwaway folder in the system temp directory and removes it afterwards:
 *
 * Exits with status 1 if any check fails. Meant to be ported to PHPUnit when that is added.
 */
/** @preserveGlobalState disabled */
final class PiiScrubTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../includes/pii_scrub.php';

        $failures = 0;
        $checks = 0;

        // A fake app: <root>/uploads/cv.pdf, plus a secret file next to uploads/ that must never be reachable.
        $root = sys_get_temp_dir() . '/dcw_pii_test_' . bin2hex(random_bytes(4));
        mkdir($root . '/uploads', 0777, true);
        file_put_contents($root . '/uploads/cv.pdf', 'pdf');
        file_put_contents($root . '/uploads/photo.jpg', 'jpg');
        file_put_contents($root . '/secret.php', '<?php // not an upload');
        $root = realpath($root);
        $uploadDir = realpath($root . '/uploads');

        // --- resolveUploadPath: only real files inside uploads/ ---------------------------------------------------
        check('existing upload resolves to its absolute path',
            PiiScrub::resolveUploadPath('uploads/cv.pdf', $uploadDir, $root) === $uploadDir . DIRECTORY_SEPARATOR . 'cv.pdf');
        check('missing file: null', PiiScrub::resolveUploadPath('uploads/gone.pdf', $uploadDir, $root) === null);
        check('path climbing out of uploads: null', PiiScrub::resolveUploadPath('uploads/../secret.php', $uploadDir, $root) === null);
        check('not under uploads/: null', PiiScrub::resolveUploadPath('secret.php', $uploadDir, $root) === null);
        check('absolute path: null', PiiScrub::resolveUploadPath($root . '/secret.php', $uploadDir, $root) === null);
        check('the uploads folder itself: null', PiiScrub::resolveUploadPath('uploads/', $uploadDir, $root) === null);
        check('non-string values: null',
            PiiScrub::resolveUploadPath(['uploads/cv.pdf'], $uploadDir, $root) === null
            && PiiScrub::resolveUploadPath(42, $uploadDir, $root) === null
            && PiiScrub::resolveUploadPath(null, $uploadDir, $root) === null);
        check('uploads folder missing (realpath false): null', PiiScrub::resolveUploadPath('uploads/cv.pdf', false, $root) === null);

        // --- redactFormData ---------------------------------------------------------------------------------------
        $data = [
            'full_name'  => 'Asha Verma',
            'father_name' => 'R. Verma',           // a field name nobody planned for: still redacted
            'phone'      => '9876543210',
            'interests'  => ['photos', 'wikis'],   // non-scalar answers too
            'cv'         => 'uploads/cv.pdf',
            'portrait'   => 'uploads/photo.jpg',
            'sneaky'     => 'uploads/../secret.php',
        ];
        [$clean, $files] = PiiScrub::redactFormData($data, $uploadDir, $root);

        check('text answers become [REDACTED_PII]', $clean['full_name'] === '[REDACTED_PII]' && $clean['phone'] === '[REDACTED_PII]');
        check('an unexpected field name is still redacted', $clean['father_name'] === '[REDACTED_PII]');
        check('an array answer is redacted', $clean['interests'] === '[REDACTED_PII]');
        check('upload values become [FILE_DELETED]', $clean['cv'] === '[FILE_DELETED]' && $clean['portrait'] === '[FILE_DELETED]');
        check('exactly the two real uploads are returned for deletion',
            count($files) === 2 && in_array($uploadDir . DIRECTORY_SEPARATOR . 'cv.pdf', $files, true)
            && in_array($uploadDir . DIRECTORY_SEPARATOR . 'photo.jpg', $files, true));
        check('a path that escapes uploads/ is redacted, never queued for deletion',
            $clean['sneaky'] === '[REDACTED_PII]' && !in_array($root . DIRECTORY_SEPARATOR . 'secret.php', $files, true));
        check('no original value survives', !in_array('Asha Verma', $clean, true) && !in_array('9876543210', $clean, true));
        check('the keys are kept (the shape of the answers is not PII)', array_keys($clean) === array_keys($data));
        check('redactFormData deletes nothing itself', is_file($uploadDir . '/cv.pdf') && is_file($uploadDir . '/photo.jpg'));

        // Scrubbing twice changes nothing more and finds no files: a re-run is safe.
        [$again, $againFiles] = PiiScrub::redactFormData($clean, $uploadDir, $root);
        check('scrubbing already scrubbed data leaves it redacted', array_unique(array_values($again)) === ['[REDACTED_PII]']);
        check('scrubbing already scrubbed data finds no files', $againFiles === []);

        // Rows whose JSON could not be decoded, and empty answers.
        [$bad, $badFiles] = PiiScrub::redactFormData(null, $uploadDir, $root);
        check('undecodable form_data (null) is returned unchanged with no files', $bad === null && $badFiles === []);
        [$empty, $emptyFiles] = PiiScrub::redactFormData([], $uploadDir, $root);
        check('empty answers stay empty', $empty === [] && $emptyFiles === []);

        // --- clean up ---------------------------------------------------------------------------------------------
        foreach (['uploads/cv.pdf', 'uploads/photo.jpg', 'secret.php'] as $f) { @unlink("$root/$f"); }
        @rmdir("$root/uploads");
        @rmdir($root);
    }
}
