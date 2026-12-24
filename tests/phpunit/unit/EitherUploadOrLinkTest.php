<?php
use PHPUnit\Framework\TestCase;

/** "Upload a file or give a link" rule. */
/** @preserveGlobalState disabled */
final class EitherUploadOrLinkTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../models/FormModel.php';

        $failures = 0;
        $model = (new ReflectionClass('FormModel'))->newInstanceWithoutConstructor();
        $schema = ['fields' => [
            ['name' => 'cv', 'label' => 'Portfolio', 'type' => 'file', 'or_next' => true, 'required' => true],
            ['name' => 'link', 'label' => 'Portfolio link', 'type' => 'url', 'required' => true],
        ]];
        check('pair found', FormModel::eitherPairs($schema) === ['cv' => 'link']);
        check('neither: one error', array_keys($model->validateSubmission($schema, [])) === ['cv']);
        check('link only passes', $model->validateSubmission($schema, ['link' => 'https://example.org/me']) === []);
        check('file only passes', $model->validateSubmission($schema, ['cv' => 'uploads/x.pdf']) === []);
        check('bad link refused', isset($model->validateSubmission($schema, ['link' => 'javascript:alert(1)'])['link']));
        check('draft may be empty', $model->validateSubmission($schema, [], true) === []);
        unset($schema['fields'][0]['or_next']);
        check('unpaired fields are each required', count($model->validateSubmission($schema, [])) === 2);
    }
}
