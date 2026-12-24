<?php
use PHPUnit\Framework\TestCase;

/**
 * DCW Engage - radio and rating questions: server validation and markup. No database, no network.
 */
/** @preserveGlobalState disabled */
final class ChoiceFieldTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require_once ENGAGE_TESTS_DIR . '/../models/FormModel.php';
        require_once ENGAGE_TESTS_DIR . '/../models/FeedbackModel.php';
        require_once ENGAGE_TESTS_DIR . '/../includes/choice_field.php';

        $failures = 0; $checks = 0;

        $radio  = ['name' => 'club', 'label' => 'Club', 'type' => 'radio', 'required' => true, 'options' => ['0', 'AMU', 'A "quoted" <one>']];
        $rating = ['name' => 'score', 'label' => 'Score', 'type' => 'rating', 'required' => false];
        $schema = ['fields' => [$radio, $rating]];

        $forms = (new ReflectionClass(FormModel::class))->newInstanceWithoutConstructor();   // validation needs no database
        $errs = fn(array $post, bool $draft = false) => array_keys($forms->validateSubmission($schema, $post, $draft));

        check('listed answers pass', $errs(['club' => 'AMU', 'score' => '5']) === []);
        check('an option "0" counts as answered', $errs(['club' => '0']) === []);
        check('a required radio left empty is reported', $errs([]) === ['club']);
        check('a draft may be incomplete', $errs([], true) === []);
        check('an unlisted radio answer is refused', $errs(['club' => 'Other']) === ['club']);
        check('a rating outside 1 to 5 is refused', $errs(['club' => 'AMU', 'score' => '6']) === ['score']);
        check('a posted list is refused', $errs(['club' => ['AMU']]) === ['club']);
        check('a draft cannot store an unlisted answer either', $errs(['score' => '9'], true) === ['score']);

        $fb = fn(array $post) => FeedbackModel::collectAnswers($schema, $post);
        check('feedback: listed answers are kept', $fb(['club' => '0', 'score' => '1'])[0] === ['club' => '0', 'score' => '1']);
        check('feedback: required and unlisted answers are reported',
            array_keys($fb(['score' => '7'])[1]) === ['club', 'score']);

        $html = engage_choice_field($radio, 'AMU', [], 'opt-group', 'opt');
        check('one radio per option', substr_count($html, 'type="radio"') === 3);
        check('the answer is selected', substr_count($html, ' checked') === 1 && strpos($html, 'value="AMU" checked') !== false);
        check('options are escaped', strpos($html, '<one>') === false && strpos($html, '&lt;one&gt;') !== false);
        check('the group has the id the error summary links to', strpos($html, 'id="club-group"') !== false);
        $html = engage_choice_field($rating, '3', ['score' => 'x'], 'opt-group', 'opt', true);
        check('a rating shows 1 to 5, disabled when locked', substr_count($html, ' disabled') === 5);
        check('an error marks every button', substr_count($html, 'aria-invalid="true"') === 5);
        check('no inline styles', strpos($html, 'style=') === false);
    }
}
