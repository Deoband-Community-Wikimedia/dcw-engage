<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for the server-side error markup (includes/field_errors.php). No framework needed:
 */
/** @preserveGlobalState disabled */
final class FieldErrorsTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../includes/field_errors.php';

        $failures = 0;

        $sections = [['fields' => [
            ['name' => 'city'],
            ['name' => 'cv', 'type' => 'file'],
            ['name' => 'days', 'type' => 'checkbox_group'],
        ]]];
        $errors = ['days' => 'Days is required.', 'cv' => '<b>CV</b> is required.', 'system' => 'Not a field'];

        check('no error, no markup', engage_field_aria($errors, 'city', 'city') === '' && engage_field_error($errors, 'city', 'city') === '');
        check('control points at its message', str_contains(engage_field_aria($errors, 'cv', 'file_cv'), 'aria-describedby="file_cv-server-error"')
            && str_contains(engage_field_error($errors, 'cv', 'file_cv'), 'id="file_cv-server-error"'));
        check('message is escaped', !str_contains(engage_field_error($errors, 'cv', 'file_cv'), '<b>'));

        $summary = engage_error_summary($errors, $sections);
        check('counts only fields on the page', str_contains($summary, 'There are 2 problems'));
        check('links use the control ids', str_contains($summary, 'href="#file_cv"') && str_contains($summary, 'href="#days-group"'));
        check('page order, not error order', strpos($summary, '#file_cv') < strpos($summary, '#days-group'));
        check('summary is escaped', !str_contains($summary, '<b>'));
        check('nothing to list, no summary', engage_error_summary(['system' => 'x'], $sections) === '');
    }
}
