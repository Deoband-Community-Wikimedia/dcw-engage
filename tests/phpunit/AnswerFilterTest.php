<?php
require_once __DIR__ . '/../../models/ApplicationModel.php';

/** The review queue's filter by answer, against a real database. */
class AnswerFilterTest extends DatabaseTestCase
{
    public function testSingleAnswersAndTickedBoxes(): void
    {
        if (!self::$db) $this->markTestSkipped('No test database.');
        self::$db->exec("INSERT INTO forms (id, form_type, schema_json) VALUES (900, 'answer-filter', '{}')");
        $add = self::$db->prepare("INSERT INTO applications (form_id, email, status, form_data) VALUES (900, ?, ?, ?)");
        $add->execute(['a@x.org', 'New', json_encode(['club' => 'AMU', 'tools' => ['Commons', 'Wikidata']])]);
        $add->execute(['b@x.org', 'Rejected', json_encode(['club' => 'AMU'])]);
        $add->execute(['c@x.org', 'New', json_encode(['club' => 'Jamia'])]);

        $model = new ApplicationModel();
        $this->assertEquals(['New' => 1, 'Rejected' => 1], $model->statusCountsForAnswer(900, ['club', 'AMU']));
        $this->assertSame(['New' => 1], $model->statusCountsForAnswer(900, ['tools', 'Wikidata']));
        $this->assertSame(['a@x.org'], array_column($model->reviewRows(900, '', 10, 0, ['club', 'AMU']), 'email'));
        $this->assertCount(2, $model->reviewRows(900, '', 10, 0));
    }
}
