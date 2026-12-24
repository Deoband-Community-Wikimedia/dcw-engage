<?php
/** Pins down how InternetSupportModel behaves today, so that its code can be moved safely. */
final class InternetSupportTest extends DatabaseTestCase
{
    private const EMAIL = 'member@example.org';
    private const REVIEWER = 'reviewer@example.org';
    private const FINANCE = 'finance@example.org';
    private const MEMBER = 'T90000001';

    private InternetSupportModel $support;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['internet_request_messages', 'internet_requests', 'internet_settings', 'tech_contributors'] as $t) {
            self::$db->exec("DELETE FROM $t");
        }
        self::$db->exec('INSERT INTO internet_settings (id, is_active, max_amount_paise) VALUES (1, 1, 100000)');
        self::$db->exec("INSERT INTO tech_contributors (member_id, added_by, reason) VALUES ('" . self::MEMBER . "', 'test', 'test')");
        $this->support = new InternetSupportModel();
    }

    private function answers(array $over = []): array
    {
        return $over + [
            'member_id' => self::MEMBER, 'wikimedia_username' => 'Test User', 'edits_80' => 'no',
            'attended_ch' => 'no', 'tech_contributor' => 'no',
            'contributions' => str_repeat('I edit articles. ', 3), 'plans' => str_repeat('I will edit more. ', 3),
            'pack_ends_on' => (new DateTimeImmutable('+10 days', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d'),
        ];
    }

    private function submit(string $amount = '299', array $over = []): array
    {
        return $this->support->createRequest(self::EMAIL, 'Test Member', '+91 98765 43210', 'Jio', '1.5 GB a day',
            $amount, '28', 'I need data to keep editing.', $this->answers($over));
    }

    private function status(int $id): string
    {
        return (string) $this->value('SELECT status FROM internet_requests WHERE id = ?', [$id]);
    }

    public function testSubmissionStoresCleanValuesAndStaffEligibility(): void
    {
        $r = $this->submit();
        $this->assertMatchesRegularExpression('/^IS-[0-9A-F]{8}$/', $r['tracking_id']);
        $this->assertSame('Submitted', $this->status($r['id']));
        $this->assertSame(29900, $this->support->requestedAmountPaise($r['id']));
        // The posted "no" is ignored: the technical list is what counts.
        $this->assertSame(1, (int) $this->value('SELECT tech_contributor FROM internet_requests WHERE id = ?', [$r['id']]));
        $this->assertTrue($this->support->hasOpenRequest(' Member@Example.org '));
    }

    public function testSubmissionRefusals(): void
    {
        foreach (['over the limit' => ['1001', []], 'not eligible' => ['299', ['member_id' => 'T90000002']],
                  'no member id' => ['299', ['member_id' => '']], 'no pack date' => ['299', ['pack_ends_on' => '']]] as $name => [$amount, $over]) {
            try {
                $this->submit($amount, $over);
                $this->fail("accepted: $name");
            } catch (InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
        $this->submit();
        $this->expectException(InvalidArgumentException::class);
        $this->submit();
    }

    public function testSwitchedOffProgrammeRefusesRequests(): void
    {
        self::$db->exec('UPDATE internet_settings SET is_active = 0');
        $this->assertFalse($this->support->isOpen());
        $this->expectException(InvalidArgumentException::class);
        $this->submit();
    }

    public function testApproveRechargeReceiptAndClose(): void
    {
        $r = $this->submit();
        $id = $r['id'];
        $this->assertCount(1, $this->support->listForReview());
        $this->assertTrue($this->support->approve($id, self::REVIEWER, 25000, 'Smaller pack'));
        $this->assertFalse($this->support->approve($id, self::REVIEWER), 'not twice');
        $this->assertSame(25000, $this->support->approvedAmountPaise($id));
        $this->assertSame('9876543210', $this->support->listForRechargeQueue()[0]['phone']);

        $this->assertTrue($this->support->markRechargeDone($id, self::FINANCE, 'REF1'));
        $this->assertCount(1, $this->support->listAwaitingReceipt());
        $this->assertFalse($this->support->submitReceipt($r['tracking_id'], 'someone@example.org', 'uploads/a.pdf'));
        $this->assertTrue($this->support->submitReceipt($r['tracking_id'], self::EMAIL, 'uploads/a.pdf'));

        $this->assertSame('uploads/a.pdf', $this->support->sendBackForReceipt($id, self::FINANCE, 'Unreadable'));
        $this->assertTrue($this->support->submitReceipt($r['tracking_id'], self::EMAIL, 'uploads/b.pdf'));
        $this->assertCount(1, $this->support->listForReceiptVerification());
        $this->assertTrue($this->support->close($id, self::FINANCE, true));
        $this->assertSame('Closed', $this->status($id));
        $this->assertCount(1, $this->support->listClosedForFinance());
        $this->assertSame('XXXXXX3210', $this->support->getClosedRequestForReceipt($id)['phone_masked']);
        $this->assertCount(1, $this->support->listReceiptsReadyForPurge());
        $this->support->markReceiptPurged($id);
        $this->assertCount(0, $this->support->listReceiptsReadyForPurge());
    }

    public function testFailedRechargeSendBackAndCloseWithoutReceipt(): void
    {
        $id = $this->submit()['id'];
        $this->support->approve($id, self::REVIEWER);
        $this->assertTrue($this->support->sendBackToReview($id, self::FINANCE, 'Check again'));
        $this->assertSame('Submitted', $this->status($id));
        $this->support->approve($id, self::REVIEWER);
        $this->assertTrue($this->support->markRechargeFailed($id, self::FINANCE, 'Wrong operator'));
        $this->assertSame('Recharge Failed', $this->status($id));
        $this->support->approve($id, self::REVIEWER);
        $this->support->markRechargeDone($id, self::FINANCE, 'REF2');
        $this->assertTrue($this->support->closeWithoutReceipt($id, self::FINANCE));
        $this->assertSame(InternetSupportModel::CLOSED_WITHOUT_RECEIPT, $this->status($id));
    }

    public function testSentBackDraftCanBeCorrectedAndResubmitted(): void
    {
        $r = $this->submit();
        [$id, $tracking] = [$r['id'], $r['tracking_id']];
        $this->assertNull($this->support->getDraftForApplicant($tracking, self::EMAIL));
        $this->assertTrue($this->support->requestInfo($id, self::REVIEWER, 'Which pack exactly?'));
        $draft = $this->support->getDraftForApplicant($tracking, self::EMAIL);
        $this->assertSame('XXXXXX3210', $draft['phone_masked']);

        $new = $this->answers(['applicant_name' => 'Test Member', 'phone' => '', 'operator' => 'Airtel',
            'package_name' => '1.5 GB a day', 'amount' => '399', 'validity_days' => '28',
            'reason' => 'I need data to keep editing.', 'edits_80' => 'yes', 'tech_contributor' => 'no']);
        $this->assertTrue($this->support->resubmitDraft($tracking, self::EMAIL, $new, 'Changed the operator'));
        $this->assertFalse($this->support->resubmitDraft($tracking, self::EMAIL, $new, 'Changed the operator'));
        $this->assertSame('Submitted', $this->status($id));
        $this->assertSame(1, (int) $this->value('SELECT tech_contributor FROM internet_requests WHERE id = ?', [$id]), 'locked');

        $thread = $this->support->getMessagesForReview($id);
        $this->assertCount(2, $thread);
        $this->assertStringContainsString('Operator', $thread[1]['body']);
        $this->assertArrayNotHasKey('author', $this->support->getMessagesForApplicant($tracking, self::EMAIL)[0]);

        $this->support->requestInfo($id, self::REVIEWER, 'One more thing?');
        $this->assertTrue($this->support->replyToInfoRequest($tracking, self::EMAIL, 'Here you are'));
    }

    public function testRejectedAndDiscardedAsTheApplicantSeesThem(): void
    {
        $r = $this->submit();
        $this->assertTrue($this->support->reject($r['id'], self::REVIEWER, 'Not this time'));
        $this->assertSame('Rejected', $this->support->getStatusForApplicant($r['tracking_id'], self::EMAIL)['status']);
        $this->assertSame('Rejected', $this->support->getForNotification($r['id'])['status']);
        $second = $this->submit();
        $this->assertTrue($this->support->discard($second['id'], self::REVIEWER));
        $this->assertNull($this->support->getStatusForApplicant($second['tracking_id'], self::EMAIL));
        $this->assertCount(1, $this->support->listForMember(self::EMAIL));
    }
}
