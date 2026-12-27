<?php
/** Pins down how MemberModel lists, approves and links members today, so that its code can be moved safely. */
final class MemberTest extends DatabaseTestCase
{
    private const STAFF = 'coordinator@example.org';
    private MemberModel $members;

    protected function setUp(): void
    {
        parent::setUp();
        self::$db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (['forms', 'applications', 'members', 'membership_decisions', 'membership_id_links'] as $t) {
            self::$db->exec("DELETE FROM $t");
        }
        self::$db->exec('SET FOREIGN_KEY_CHECKS = 1');
        $this->members = new MemberModel();
    }

    private function application(string $slug, string $email, string $name = 'Test Person', array $data = []): array
    {
        $form = $this->value('SELECT id FROM forms WHERE form_type = ?', [$slug]);
        if (!$form) {
            self::$db->prepare("INSERT INTO forms (form_type, schema_json) VALUES (?, '{}')")->execute([$slug]);
            $form = self::$db->lastInsertId();
        }
        self::$db->prepare("INSERT INTO applications (form_id, email, applicant_name, status, form_data) VALUES (?, ?, ?, 'New', ?)")
            ->execute([$form, $email, $name, json_encode($data ?: ['city' => 'Deoband'])]);
        return $this->members->getApplication((int) self::$db->lastInsertId(), null);
    }

    public function testApproveMakesOneIdPerPersonAcrossChapters(): void
    {
        [$first, $expires, $shared] = $this->members->approve($this->application('membership-generic', 'a@example.org'), self::STAFF);
        $this->assertMatchesRegularExpression('/^D\d{8}$/', $first);
        $this->assertFalse($shared);
        $this->assertGreaterThan(date('Y-m-d H:i:s', strtotime('+11 months')), $expires);
        $club = $this->application('membership-amu', 'a@example.org');
        [$second, , $shared] = $this->members->approve($club, self::STAFF);
        $this->assertSame($first, $second);
        $this->assertTrue($shared);
        $this->assertCount(2, $this->members->membershipsFor($first));
        $this->assertSame('amu', $this->members->memberRowFor($club)['chapter']);
        $this->expectException(Exception::class);
        $this->members->approve($club, self::STAFF);
    }

    public function testScopeListsAndCounts(): void
    {
        $this->application('membership-amu', 'b@example.org', 'Amina');
        $jamia = $this->application('membership-jamia', 'c@example.org', 'Junaid');
        $this->assertFalse($this->members->getApplication((int) $jamia['id'], ['amu']));
        $this->assertSame(1, $this->members->applicationsPage('', '', ['amu'], '', 1)['total']);
        $this->assertSame(2, $this->members->applicationsPage('', '', null, '', 1)['total']);
        $this->assertSame('Junaid', $this->members->applicationsPage('', '', null, 'junaid', 1)['rows'][0]['applicant_name']);
        $this->assertSame(0, $this->members->applicationsPage('', '', [], '', 1)['total']);
        $this->assertSame(2, $this->members->countAwaiting(null));
        $this->assertSame(['membership-amu', 'membership-jamia'], $this->members->formSlugs());
        $this->members->approve($jamia, self::STAFF);
        $amina = $this->members->applicationsPage('', '', null, 'amina', 1)['rows'][0];
        $this->members->reject($this->members->getApplication((int) $amina['id'], null), 'Not eligible', self::STAFF);
        $this->assertSame(0, $this->members->applicationsPage('', '', null, '', 1)['total']);
        $this->assertSame(1, $this->members->applicationsPage('', 'Rejected', null, '', 1)['total']);
        $this->assertSame(1, $this->members->membersPage('', null, '', 1)['total']);
        $this->assertSame(1, $this->members->peopleCount('', null));
        $this->assertNotEmpty($this->members->membershipsForEmails(['c@example.org']));
    }

    public function testDecisionsAreRecordedOnce(): void
    {
        $app = $this->application('membership-generic', 'd@example.org');
        $this->members->markUnderReview($app, self::STAFF);
        $this->members->reject($app, 'Incomplete', self::STAFF);
        $this->assertSame('Rejected', $this->value('SELECT status FROM applications WHERE id = ?', [$app['id']]));
        $this->assertSame('rejected', $this->members->history((int) $app['id'])[0]['decision']);
        $this->expectException(Exception::class);
        $this->members->reject($app, 'Again', self::STAFF);
    }

    public function testLinkingAClubApplicationToAGenericId(): void
    {
        [$generic] = $this->members->approve($this->application('membership-generic', 'e@example.org'), self::STAFF);
        $club = $this->application('membership-amu', 'other@example.org');
        try {
            $this->members->linkMemberId($club, $generic, self::STAFF, false);
            $this->fail('linked across emails without confirmation');
        } catch (Exception $e) {
            $this->assertStringContainsString('different email', $e->getMessage());
        }
        $this->members->linkMemberId($club, $generic, self::STAFF, true);
        $this->assertSame($generic, $this->members->linkFor((int) $club['id'])['member_id']);
        $this->members->unlinkMemberId((int) $club['id']);
        $this->assertNull($this->members->linkFor((int) $club['id']));
        [$own] = $this->members->approve($club, self::STAFF);
        $this->assertNotSame($generic, $own);
        $club = $this->members->getApplication((int) $club['id'], null);
        $this->assertSame($own, $this->members->relinkApproved($club, $generic, self::STAFF, true));
        $this->assertSame($generic, $this->members->memberRowFor($club)['member_id']);
    }
}
