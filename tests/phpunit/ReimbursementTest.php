<?php
final class ReimbursementTest extends DatabaseTestCase
{
    private ReimbursementModel $claims;

    protected function setUp(): void
    {
        parent::setUp();
        $this->claims = new ReimbursementModel();
    }

    private function file(string $event, int $paise = 10000, array $payment = ['method' => 'upi', 'upi_id' => 'test@bank'], ?string $date = null): array
    {
        $today = (new DateTimeImmutable('today', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        return $this->claims->createRequest([], 'member@example.org', 'Test Member', $event, $date ?? $today, $payment,
            [['category' => 'Travel', 'description' => 'Bus', 'amount_paise' => $paise, 'receipt_path' => '']]);
    }

    public function testRupeesAreParsedStrictly(): void
    {
        $this->assertSame(1050, ReimbursementModel::rupeesToPaise('10.5'));
        foreach (['0', '-1', '1.234', '1,000', 'ten', ''] as $bad) {
            $this->assertNull(ReimbursementModel::rupeesToPaise($bad), $bad);
        }
    }

    public function testDuplicateEventIsRefused(): void
    {
        $this->file('Wiki Meetup');
        $this->expectException(InvalidArgumentException::class);
        $this->file('Wiki   Meetup');
    }

    public function testRecurringEventCanBeClaimedForAnotherDate(): void
    {
        $yesterday = (new DateTimeImmutable('yesterday', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        $this->file('Mehfil-e-Wiki', 10000, ['method' => 'upi', 'upi_id' => 'test@bank'], $yesterday);
        $this->assertNotEmpty($this->file('Mehfil-e-Wiki')['id']);
        $this->expectException(InvalidArgumentException::class);
        $this->file('mehfil-e-wiki', 10000, ['method' => 'upi', 'upi_id' => 'test@bank'], $yesterday);
    }

    public function testUpiHasALimit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->file('Over the cap', ReimbursementModel::UPI_MAX_PAISE + 1);
    }

    public function testBankAccountNumberIsStoredEncrypted(): void
    {
        $result = $this->file('Bank claim', 200000, ['method' => 'bank', 'bank_account_name' => 'Test Member',
            'bank_account_number' => '123456789012', 'bank_account_number_confirm' => '123456789012', 'bank_ifsc' => 'ABCD0123456']);
        $stored = $this->value('SELECT bank_account_number_enc FROM reimbursement_requests WHERE id = ?', [$result['id']]);
        $this->assertStringNotContainsString('123456789012', $stored);
        $this->assertSame('123456789012', Crypto::decrypt($stored));
    }

    public function testOldEventIsRefused(): void
    {
        $old = (new DateTimeImmutable('-' . (ReimbursementModel::CLAIM_WINDOW_DAYS + 2) . ' days'))->format('Y-m-d');
        $this->expectException(InvalidArgumentException::class);
        $this->file('Old event', 10000, ['method' => 'upi', 'upi_id' => 'test@bank'], $old);
    }

    public function testPaymentNeedsApprovalAndHappensOnce(): void
    {
        $id = $this->file('Paid once')['id'];
        $this->assertFalse($this->claims->markPaid($id, 'fin@example.org', 'REF'), 'not approved yet');
        $this->assertTrue($this->claims->approveForPayment($id, 'rev@example.org'));
        $this->assertTrue($this->claims->markPaid($id, 'fin@example.org', 'REF'));
        $this->assertFalse($this->claims->markPaid($id, 'fin@example.org', 'REF2'));
        $this->assertFalse($this->claims->approveForPayment($id, 'rev@example.org'), 'a paid claim cannot be reopened');
    }
}
