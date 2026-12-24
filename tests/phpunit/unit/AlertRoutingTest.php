<?php
use PHPUnit\Framework\TestCase;

/** Tests for alert emails by answer in models/FormModel.php. */
/** @preserveGlobalState disabled */
final class AlertRoutingTest extends TestCase
{
    public function testBehaviour(): void
    {
        global $failures, $checks, $passed, $failed;
        $failures = $checks = $passed = $failed = 0;
        require ENGAGE_TESTS_DIR . '/../models/FormModel.php';

        $failures = 0;
        function schema(array $alerts, string $type = 'select'): array {
            return ['sections' => [['id' => 's1', 'title' => '', 'description' => '', 'fields' => [
                ['name' => 'club', 'label' => 'Club', 'type' => $type, 'options' => ['AMU', 'Jamia'], 'alerts' => $alerts],
            ]]]];
        }

        $s = schema(['AMU' => 'a@x.org,  b@x.org ']);
        check('valid rules are tidied', FormModel::applyAlertRules($s, 'application') === null
            && $s['sections'][0]['fields'][0]['alerts'] === ['AMU' => 'a@x.org, b@x.org']);
        check('form and answer addresses, once each',
            FormModel::alertRecipients($s, ['club' => 'AMU'], 'A@x.org, z@x.org') === 'A@x.org, z@x.org, b@x.org');
        check('another answer adds nothing', FormModel::alertRecipients($s, ['club' => 'Jamia'], 'z@x.org') === 'z@x.org');
        check('works with no form address', FormModel::alertRecipients($s, ['club' => 'AMU'], null) === 'a@x.org, b@x.org');

        $m = schema(['AMU' => 'a@x.org', 'Jamia' => 'j@x.org'], 'checkbox_group');
        check('every ticked answer counts', FormModel::alertRecipients($m, ['club' => ['AMU', 'Jamia']], '') === 'a@x.org, j@x.org');

        foreach ([['Other' => 'a@x.org'], ['AMU' => 'nope'], ['AMU' => '']] as $bad) {
            $b = schema($bad);
            check('refused: ' . json_encode($bad), FormModel::applyAlertRules($b, 'application') !== null);
        }
        $f = schema(['AMU' => 'a@x.org']);
        check('refused on feedback forms', FormModel::applyAlertRules($f, 'feedback') !== null);
        $t = schema(['AMU' => 'a@x.org'], 'text');
        check('dropped from other question types', FormModel::applyAlertRules($t, 'application') === null
            && !isset($t['sections'][0]['fields'][0]['alerts']));

        // The review queue's filter by answer accepts only pairs the form really has.
        $filters = FormModel::answerFilters(json_encode(schema([])));
        check('choice questions can be filtered', array_keys($filters) === ['club']);
        check('a real pair is read', FormModel::parseAnswerFilter($filters, 'club=AMU') === ['club', 'AMU']);
        check('anything else is ignored', FormModel::parseAnswerFilter($filters, 'club=Other') === null
            && FormModel::parseAnswerFilter($filters, 'x=AMU') === null && FormModel::parseAnswerFilter($filters, '') === null);
    }
}
