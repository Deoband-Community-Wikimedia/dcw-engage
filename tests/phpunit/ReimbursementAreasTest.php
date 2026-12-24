<?php
/**
 * Covers the parts of ReimbursementModel that ReimbursementTest does not: reviewer decisions, send-back and
 * resubmission, finance lists and receipts, and what the applicant sees. Written before the file was split (#391).
 */
final class ReimbursementAreasTest extends DatabaseTestCase
{
    private const STAFF = 'rev@example.org';

    private ReimbursementModel $claims;
    private string $email;

    protected function setUp(): void
    {
        parent::setUp();
        $this->claims = new ReimbursementModel();
        $this->email = 'm' . bin2hex(random_bytes(4)) . '@example.org';
    }

    private function today(): string
    {
        return (new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    }

    private function file(string $event = 'Meetup', int $paise = 10000, string $receipt = ''): array
    {
        return $this->claims->createRequest([], $this->email, 'Test Member', $event, $this->today(),
            ['method' => 'upi', 'upi_id' => 'test@bank'],
            [['category' => 'Travel', 'description' => 'Bus', 'amount_paise' => $paise, 'receipt_path' => $receipt]]);
    }

    private function status(int $id): string
    {
        return (string) $this->value('SELECT status FROM reimbursement_requests WHERE id = ?', [$id]);
    }

    public function testEligibilityAndReservedId(): void
    {
        $this->assertFalse($this->claims->isEligible($this->email));
        self::$db->prepare('INSERT INTO reimbursement_global_eligibility (email, added_by) VALUES (?, ?)')->execute([$this->email, self::STAFF]);
        $this->assertTrue($this->claims->isEligible(strtoupper($this->email)));

        $reserved = $this->claims->reserveTrackingId();
        $filed = $this->claims->createRequest([], $this->email, 'Test Member', 'Reserved', $this->today(),
            ['method' => 'upi', 'upi_id' => 'test@bank'], [['category' => 'Travel', 'description' => 'Bus', 'amount_paise' => 100]], $reserved);
        $this->assertSame($reserved, $filed['tracking_id']);
    }

    public function testReviewerListRenameRejectAndDiscard(): void
    {
        $before = $this->claims->countAwaitingReview();
        $a = $this->file('First')['id'];
        $b = $this->file('Second')['id'];
        $this->assertSame($before + 2, $this->claims->countAwaitingReview());

        $mine = array_values(array_filter($this->claims->listForAdminReview('Submitted'), fn($r) => $r['email'] === $this->email));
        $this->assertCount(2, $mine);
        $this->assertArrayNotHasKey('upi_id', $mine[0]);
        $this->assertSame('Bus', $mine[0]['line_items'][0]['description']);

        $this->assertTrue($this->claims->renameEvent($a, 'Renamed')['changed']);
        $this->assertFalse($this->claims->renameEvent($a, ' Renamed ')['changed']);
        try {
            $this->claims->renameEvent($a, 'second');
            $this->fail('a duplicate name must be refused');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('already has', $e->getMessage());
        }

        $this->assertFalse($this->claims->exceedsUpiLimit($a, ReimbursementModel::UPI_MAX_PAISE));
        $this->assertTrue($this->claims->exceedsUpiLimit($a, ReimbursementModel::UPI_MAX_PAISE + 1));

        $this->assertTrue($this->claims->reject($a, self::STAFF, 'No'));
        $this->assertTrue($this->claims->discard($b, self::STAFF));
        $this->assertNull($this->claims->renameEvent($a, 'Too late'));
        $this->assertSame(['Rejected', 'Discarded'], [$this->status($a), $this->status($b)]);
        $this->assertCount(1, $this->claims->listForMember($this->email), 'discarded claims are hidden');
    }

    public function testSendBackEditAndResubmit(): void
    {
        $claim = $this->file('Draft', 10000, 'old.pdf');
        $this->assertTrue($this->claims->requestInfo($claim['id'], self::STAFF, 'Please check the amount'));
        $this->assertFalse($this->claims->requestInfo($claim['id'], self::STAFF, 'Again please'));

        $draft = $this->claims->getDraftForApplicant($claim['tracking_id'], $this->email);
        $this->assertTrue($draft['items'][0]['has_receipt']);
        $this->assertArrayNotHasKey('receipt_path', $draft['items'][0]);

        $result = $this->claims->resubmitDraft($claim['tracking_id'], $this->email, 'Draft', $this->today(),
            [['id' => $draft['items'][0]['id'], 'category' => 'Travel', 'description' => 'Train', 'amount_paise' => 20000, 'receipt_path' => 'new.pdf']],
            'Corrected now');
        $this->assertSame(['old.pdf'], $result['obsolete_receipts']);
        $this->assertSame('Submitted', $this->status($claim['id']));
        $this->assertSame(20000, $this->claims->claimedAmountPaise($claim['id']));
        $this->assertCount(2, $this->claims->getMessagesForReview($claim['id']));
        $this->assertArrayNotHasKey('author', $this->claims->getMessagesForApplicant($claim['tracking_id'], $this->email)[0]);
    }

    public function testUnansweredSendBackIsClosed(): void
    {
        $claim = $this->file('Silent');
        $this->claims->requestInfo($claim['id'], self::STAFF, 'Where is the receipt?');
        $this->assertSame([], $this->claims->autoCloseStaleInfoRequests());
        self::$db->prepare('UPDATE reimbursement_request_messages SET created_at = NOW() - INTERVAL 8 DAY WHERE request_id = ?')->execute([$claim['id']]);
        $closed = $this->claims->autoCloseStaleInfoRequests();
        $this->assertSame([$claim['tracking_id']], array_column($closed, 'tracking_id'));
        $this->assertSame('Rejected', $this->status($claim['id']));
    }

    public function testFailedPaymentIsCorrectedByTheApplicant(): void
    {
        $claim = $this->file('Bounced');
        $id = $claim['id'];
        $this->claims->approveForPayment($id, self::STAFF, 9000, 'Receipt says 90');
        $this->assertSame(9000, $this->claims->approvedAmountPaise($id));
        $this->assertTrue($this->claims->markPaymentFailed($id, 'fin@example.org', 'Bad UPI'));
        $this->assertTrue($this->claims->requestPaymentFix($id, self::STAFF, 'Please fix your UPI ID'));
        $this->assertTrue($this->claims->resubmitPayment($claim['tracking_id'], $this->email, ['method' => 'upi', 'upi_id' => 'new@bank'], 'Fixed it'));
        $this->assertSame('Submitted', $this->status($id));
        $this->assertSame(9000, $this->claims->approvedAmountPaise($id), 'the approved amount is kept');
        $this->assertSame('new@bank', $this->claims->getByTrackingId($claim['tracking_id'])['upi_id']);
    }

    public function testFinanceQueueReceiptsAndWhatTheApplicantSees(): void
    {
        $claim = $this->file('Paid', 10000, 'bill.pdf');
        $id = $claim['id'];
        $this->claims->approveForPayment($id, self::STAFF);
        $this->assertTrue($this->claims->sendBackToReview($id, 'fin@example.org', 'Please look again'));
        $this->claims->approveForPayment($id, self::STAFF);

        $row = array_values(array_filter($this->claims->listForFinanceQueue(), fn($r) => (int) $r['id'] === $id))[0];
        $this->assertSame(['bill.pdf'], $row['receipts']);
        $this->assertArrayNotHasKey('line_items', $row);
        $this->assertTrue($this->claims->hasReceipts($id));

        $this->assertTrue($this->claims->markPaid($id, 'fin@example.org', 'REF', true));
        $this->assertContains($id, array_map('intval', array_column($this->claims->listPaidForFinance(), 'id')));
        $this->assertArrayNotHasKey('receipt_path', $this->claims->getPaidRequestForReceipt($id)['line_items'][0]);
        $this->assertSame('Paid', $this->claims->getForNotification($id)['status']);
        $this->assertSame(10000, (int) $this->claims->getStatusForApplicant($claim['tracking_id'], $this->email)['paid_paise']);

        $mine = array_values(array_filter($this->claims->listReceiptsReadyForPurge(), fn($r) => $r['receipt_path'] === 'bill.pdf'));
        $this->claims->markReceiptPurged($mine[0]['id']);
        $this->assertFalse($this->claims->hasReceipts($id));
    }
}
