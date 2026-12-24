<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for the minimum and maximum length rules in models/FormModel.php. No framework needed:
 */
/** @preserveGlobalState disabled */
final class LengthRulesTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../models/FormModel.php';
        require ENGAGE_TESTS_DIR . '/../models/FeedbackModel.php';

        $failures = 0;

        $field = ['name' => 'why', 'label' => 'Why', 'type' => 'textarea', 'min_length' => 3, 'max_length' => 5];

        check('empty is left to the required rule', FormModel::lengthError($field, '  ') === null);
        check('too short, ignoring padding', FormModel::lengthError($field, '  ab  ') !== null);
        check('too long', FormModel::lengthError($field, 'abcdef') !== null);
        check('characters, not bytes', FormModel::lengthError($field, 'ééééé') === null);
        check('a line break counts once', FormModel::lengthError($field, "ab\r\ncd") === null);
        check('attributes', FormModel::lengthAttrs($field) === ' minlength="3" maxlength="5"');
        check('cap applies without a rule', FormModel::lengthAttrs([], 500) === ' maxlength="500"' && FormModel::lengthAttrs([]) === '');

        $schema = ['sections' => [['fields' => [
            ['name' => 'a', 'type' => 'text', 'min_length' => '2', 'max_length' => ''],
            ['name' => 'b', 'type' => 'select', 'min_length' => 2],
        ]]]];
        check('valid rules are accepted', FormModel::applyLengthRules($schema, 'application') === null);
        check('tidied to numbers', $schema['sections'][0]['fields'][0] === ['name' => 'a', 'type' => 'text', 'min_length' => 2]);
        check('dropped from other types', !isset($schema['sections'][0]['fields'][1]['min_length']));

        foreach ([['min_length' => 6, 'max_length' => 5], ['max_length' => 0], ['min_length' => '1.5'],
                  ['max_length' => FormModel::LENGTH_LIMIT + 1]] as $bad) {
            $s = ['fields' => [$bad + ['name' => 'a', 'type' => 'text']]];
            check('refused: ' . json_encode($bad), FormModel::applyLengthRules($s, 'application') !== null);
        }
        $s = ['fields' => [['name' => 'a', 'type' => 'text', 'min_length' => FeedbackModel::MAX_TEXT + 1]]];
        check('feedback cannot ask for more than it stores', FormModel::applyLengthRules($s, 'feedback') !== null);

        [, $errors] = FeedbackModel::collectAnswers(['fields' => [$field]], ['why' => 'ab']);
        check('feedback answers are checked', isset($errors['why']));

        $model = (new ReflectionClass(FormModel::class))->newInstanceWithoutConstructor();
        check('submitting checks the rule', isset($model->validateSubmission(['fields' => [$field]], ['why' => 'ab'])['why']));
        check('a draft does not', $model->validateSubmission(['fields' => [$field]], ['why' => 'ab'], true) === []);
    }
}
