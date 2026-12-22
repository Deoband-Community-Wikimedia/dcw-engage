<?php
/** "Upload a file or give a link" rule.  php tests/either_upload_or_link_test.php */
require __DIR__ . '/../models/FormModel.php';

$failures = 0;
function check(string $name, bool $ok): void {
    global $failures;
    if (!$ok) { $failures++; echo "FAIL: $name\n"; }
}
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

echo $failures === 0 ? "OK: all checks passed\n" : "$failures checks FAILED\n";
exit($failures === 0 ? 0 : 1);
