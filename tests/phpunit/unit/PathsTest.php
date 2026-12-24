<?php
use PHPUnit\Framework\TestCase;

/** Paths must not depend on where the web root is (docs/PUBLIC_WEB_ROOT.md). */
/** @preserveGlobalState disabled */
final class PathsTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../includes/paths.php';
        require ENGAGE_TESTS_DIR . '/../models/GoodyImages.php';
        require ENGAGE_TESTS_DIR . '/../models/AssetImages.php';

        $passed = $failed = 0;

        $app = sys_get_temp_dir() . '/engage-paths-' . bin2hex(random_bytes(4));
        mkdir($app . '/assets', 0775, true);
        check('before the move, public files are in the app folder', engage_public_dir($app) === $app);
        mkdir($app . '/public');
        check('an empty public/ does not count', engage_public_dir($app) === $app);
        mkdir($app . '/public/assets');
        check('after the move, they are in public/', engage_public_dir($app) === $app . '/public');
        rmdir($app . '/public/assets'); rmdir($app . '/public'); rmdir($app . '/assets'); rmdir($app);

        $_SERVER['DOCUMENT_ROOT'] = '/somewhere/else/public';
        $root = dirname(ENGAGE_TESTS_DIR);
        check('goody pictures stay in the app folder', GoodyImages::dir() === $root . '/uploads/goodies');
        check('gadget pictures stay in the app folder', AssetImages::dir() === $root . '/uploads/assets');

        // Nothing may go back to reading assets/ by a fixed path.
        foreach (['includes', 'models', 'views'] as $folder) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$folder", FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->getExtension() !== 'php') continue;
                $code = file_get_contents($file->getPathname());
                check($file->getFilename() . ' has no fixed assets/ path',
                    !preg_match('#(ENGAGE_TESTS_DIR|dirname\(ENGAGE_TESTS_DIR\))\s*\.\s*(\'/(\.\./)*assets/|self::LOGO_DIR)#', $code));
            }
        }
    }
}
