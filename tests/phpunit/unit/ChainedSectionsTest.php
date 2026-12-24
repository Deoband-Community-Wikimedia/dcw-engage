<?php
use PHPUnit\Framework\TestCase;

/** Tests for chained conditional sections in models/FormModel.php. */
/** @preserveGlobalState disabled */
final class ChainedSectionsTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../models/FormModel.php';

        $failures = 0;
        function section(string $field, array $options, ?array $showIf = null): array {
            $s = ['id' => $field, 'title' => $field, 'fields' => [
                ['name' => $field, 'label' => $field, 'type' => 'select', 'required' => true, 'options' => $options]]];
            if ($showIf) $s['show_if'] = ['field' => $showIf[0], 'values' => [$showIf[1]]];
            return $s;
        }

        $s = ['sections' => [section('club', ['AMU', 'Jamia']), section('call', ['Edit-a-thon'], ['club', 'AMU']),
                             section('topic', ['History'], ['call', 'Edit-a-thon'])]];
        check('a chain is accepted', FormModel::applyShowIfRules($s, 'application') === null);
        $names = fn(array $answers) => array_column(FormModel::visibleFields($s, $answers), 'name');
        check('the whole chain shows', $names(['club' => 'AMU', 'call' => 'Edit-a-thon']) === ['club', 'call', 'topic']);
        check('a hidden parent hides what depends on it', $names(['club' => 'Jamia', 'call' => 'Edit-a-thon']) === ['club']);
        check('and its answers are dropped', FormModel::stripHiddenAnswers($s, ['club' => 'Jamia', 'call' => 'Edit-a-thon', 'topic' => 'History'])
            === ['club' => 'Jamia']);

        $loop = ['sections' => [section('a', ['x'], ['b', 'y']), section('b', ['y'], ['a', 'x'])]];
        check('a loop is refused', FormModel::applyShowIfRules($loop, 'application') !== null);
        check('a saved loop shows nothing and ends', FormModel::visibleFields($loop, ['a' => 'x', 'b' => 'y']) === []);
    }
}
