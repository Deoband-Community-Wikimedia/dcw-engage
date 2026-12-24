<?php
/** Pins down how AssetModel behaves today, so that its code can be moved safely. */
require_once __DIR__ . '/FakeMailer.php';

final class AssetTest extends DatabaseTestCase
{
    private const STAFF = 'staff@example.org';
    private static int $seq = 0;
    private AssetModel $assets;

    protected function setUp(): void
    {
        parent::setUp();
        self::$db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (['assets', 'asset_requests', 'asset_request_messages', 'asset_loans', 'asset_loan_messages', 'asset_recalls',
                  'asset_pickups', 'asset_message_reads', 'asset_defaults', 'asset_reports', 'asset_reminders', 'asset_events'] as $t) {
            self::$db->exec("DELETE FROM $t");
        }
        self::$db->exec('SET FOREIGN_KEY_CHECKS = 1');
        Mailer::$sent = [];
        Mailer::$works = true;
        $this->assets = new AssetModel(self::$db);
    }

    // ---- Helpers ------------------------------------------------------------------------------

    private function run_(string $sql, array $args = []): void
    {
        self::$db->prepare($sql)->execute($args);
    }

    private function day(string $shift = 'today'): string
    {
        return (new DateTimeImmutable($shift, new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    }

    /** A new member each time: MemberStrikeModel caches by Member ID for the whole process. */
    private function member(bool $eligible = true): string
    {
        $id = sprintf('T%08d', ++self::$seq);
        $this->run_("INSERT INTO members (member_id, email, full_name, chapter, expires_at) VALUES (?, ?, ?, 'generic', ?)",
            [$id, strtolower($id) . '@example.org', "Person $id", $this->day('+1 year') . ' 00:00:00']);
        // A verified username alone counts as "Active member", so an ineligible member has neither.
        if ($eligible) {
            $this->run_('INSERT INTO member_profile (member_id, wikimedia_username, username_key, username_verified_at) VALUES (?, ?, ?, UTC_TIMESTAMP())',
                [$id, "User$id", "user$id"]);
            $this->run_("INSERT INTO tech_contributors (member_id, added_by, reason) VALUES (?, 'test', 'test')", [$id]);
        }
        return $id;
    }

    private function gadget(array $in = []): int
    {
        $r = $this->assets->createAsset($in + ['type' => 'laptop', 'make_model' => 'Test laptop', 'visibility' => 'public'], self::STAFF);
        $this->assertTrue($r['ok'], $r['error'] ?? '');
        return $r['id'];
    }

    private function issueTo(string $member, int $asset): array
    {
        return $this->assets->issue($asset, ['holder_member_id' => $member, 'purpose' => 'Editing', 'condition_at_issue' => 'Good'], self::STAFF);
    }

    /** An accepted loan. Returns [loan id, member, asset id]. */
    private function activeLoan(): array
    {
        $m = $this->member();
        $a = $this->gadget();
        $loan = $this->issueTo($m, $a)['loan_id'];
        $this->assertTrue($this->assets->acknowledge($loan, $m)['ok']);
        // Acceptance must be earlier than any later recall for the default clause to apply.
        $this->run_('UPDATE asset_loans SET agreement_ack_at = UTC_TIMESTAMP() - INTERVAL 60 DAY WHERE id = ?', [$loan]);
        return [$loan, $m, $a];
    }

    private function recalledLoan(): array
    {
        $l = $this->activeLoan();
        $r = $this->assets->recall($l[0], array_key_first(AssetModel::RECALL_REASONS), '', '', self::STAFF);
        $this->assertTrue($r['ok'], $r['error'] ?? '');
        return $l;
    }

    private function makeOverdue(int $loan, int $days): void
    {
        $due = $this->day("-$days days");
        $this->run_('UPDATE asset_loans SET recall_due_on = ? WHERE id = ?', [$due, $loan]);
        $this->run_('UPDATE asset_recalls SET due_on = ? WHERE loan_id = ?', [$due, $loan]);
    }

    private function status(int $asset): string
    {
        return $this->assets->get($asset)['status'];
    }

    private function mails(string $method): int
    {
        return count(array_filter(Mailer::$sent, fn($s) => $s[0] === $method));
    }

    private function request(string $member, int $asset): array
    {
        return $this->assets->createRequest($member, $asset,
            ['purpose' => 'Editing', 'needed_from' => $this->day(), 'expected_return' => $this->day('+1 month')]);
    }

    // ---- Inventory ----------------------------------------------------------------------------

    public function testTagsCountUpPerTypeAndCannotRepeat(): void
    {
        $this->assertSame('DCW-LAP-001', $this->assets->get($this->gadget())['tag']);
        $this->assertSame('DCW-LAP-002', $this->assets->get($this->gadget())['tag']);
        $this->assertSame('DCW-CAM-001', $this->assets->get($this->gadget(['type' => 'camera']))['tag']);
        $r = $this->assets->createAsset(['type' => 'laptop', 'make_model' => 'X', 'tag_override' => 'DCW-LAP-001'], self::STAFF);
        $this->assertFalse($r['ok']);
    }

    public function testRetiringHidesAndAGadgetOnLoanCannotBeRetired(): void
    {
        $a = $this->gadget();
        $this->assertTrue($this->assets->setStatus($a, 'Retired', '', self::STAFF)['ok']);
        $this->assertSame('hidden', $this->assets->get($a)['visibility']);
        $b = $this->gadget();
        $this->issueTo($this->member(), $b);
        $this->assertFalse($this->assets->setStatus($b, 'Retired', '', self::STAFF)['ok']);
    }

    // ---- Issue and return ---------------------------------------------------------------------

    public function testMemberLoanWaitsForTheirOwnAcceptance(): void
    {
        $m = $this->member();
        $a = $this->gadget();
        $r = $this->issueTo($m, $a);
        $this->assertTrue($r['ok']);
        $this->assertSame('Issued', $this->status($a));
        $this->assertSame('Awaiting acknowledgement', $this->assets->getLoan($r['loan_id'])['status']);
        $this->assertSame(1, $this->mails('sendAssetIssued'));
        $this->assertFalse($this->assets->acknowledge($r['loan_id'], $this->member())['ok']);
        $this->assertTrue($this->assets->acknowledge($r['loan_id'], $m)['ok']);
        $this->assertFalse($this->assets->acknowledge($r['loan_id'], $m)['ok']);
    }

    public function testOneGadgetPerMemberAndOneLoanPerGadget(): void
    {
        $m = $this->member();
        $a = $this->gadget();
        $this->assertTrue($this->issueTo($m, $a)['ok']);
        $this->assertFalse($this->issueTo($m, $this->gadget())['ok']);
        $this->assertFalse($this->issueTo($this->member(), $a)['ok']);
    }

    public function testIneligibleNeedsOverrideAndStruckOffIsAlwaysRefused(): void
    {
        $in = ['purpose' => 'Editing', 'condition_at_issue' => 'Good'];
        $plain = $this->member(false);
        $a = $this->gadget();
        $this->assertFalse($this->issueTo($plain, $a)['ok']);
        $this->assertTrue($this->assets->issue($a, $in + ['holder_member_id' => $plain], self::STAFF, true)['ok']);

        $struck = $this->member();
        $this->run_("INSERT INTO member_strikes (member_id, reason, struck_by, struck_at) VALUES (?, 'x', 'test', UTC_TIMESTAMP())", [$struck]);
        $this->assertFalse($this->assets->issue($this->gadget(), $in + ['holder_member_id' => $struck], self::STAFF, true)['ok']);
    }

    public function testAcceptanceReminderHasACooldown(): void
    {
        $loan = $this->issueTo($this->member(), $this->gadget())['loan_id'];
        $this->assertTrue($this->assets->remindToAcknowledge($loan, self::STAFF)['ok']);
        $this->assertFalse($this->assets->remindToAcknowledge($loan, self::STAFF)['ok']);
        $this->assertSame(1, $this->mails('sendAssetAckReminder'));
    }

    public function testDamagedGadgetCannotReturnToStock(): void
    {
        [$loan, $m, $a] = $this->activeLoan();
        $this->assertFalse($this->assets->receive($loan, ['condition_at_return' => 'Damaged', 'outcome' => 'In stock'], self::STAFF)['ok']);
        $this->assertTrue($this->assets->receive($loan, ['condition_at_return' => 'Damaged', 'outcome' => 'Under repair'], self::STAFF)['ok']);
        $this->assertSame('Under repair', $this->status($a));
        $this->assertSame('Returned', $this->assets->getLoan($loan)['status']);
        $this->assertFalse($this->assets->memberEligibility($m)['holds']);
    }

    // ---- Borrow requests ----------------------------------------------------------------------

    public function testRequestReservesTheGadgetAndCancellingFreesIt(): void
    {
        $m = $this->member();
        $a = $this->gadget();
        $this->assertTrue($this->request($m, $a)['ok']);
        $this->assertSame('Reserved', $this->status($a));
        $this->assertFalse($this->request($this->member(), $a)['ok']);
        $this->assertFalse($this->request($m, $this->gadget())['ok'], 'one open request per member');
        $id = (int) $this->value('SELECT id FROM asset_requests WHERE member_id = ?', [$m]);
        $this->assertFalse($this->assets->cancelRequest($id, $this->member())['ok']);
        $this->assertTrue($this->assets->cancelRequest($id, $m)['ok']);
        $this->assertSame('In stock', $this->status($a));
    }

    public function testApprovedRequestBecomesALoanOnlyForThatMember(): void
    {
        $m = $this->member();
        $a = $this->gadget();
        $this->request($m, $a);
        $id = (int) $this->value('SELECT id FROM asset_requests WHERE member_id = ?', [$m]);
        $this->assertFalse($this->assets->staffDecide($id, 'approve', '', strtolower($m) . '@example.org')['ok'], 'own request');
        $this->assertTrue($this->assets->staffDecide($id, 'approve', '', self::STAFF)['ok']);
        $in = ['purpose' => 'Editing', 'condition_at_issue' => 'Good', 'request_id' => $id];
        $this->assertFalse($this->assets->issue($a, $in + ['holder_member_id' => $this->member()], self::STAFF)['ok']);
        $this->assertTrue($this->assets->issue($a, $in + ['holder_member_id' => $m], self::STAFF)['ok']);
        $this->assertSame('Issued', $this->assets->getRequest($id)['status']);
    }

    public function testStaleApprovalExpires(): void
    {
        $m = $this->member();
        $a = $this->gadget();
        $this->request($m, $a);
        $id = (int) $this->value('SELECT id FROM asset_requests WHERE member_id = ?', [$m]);
        $this->assets->staffDecide($id, 'approve', '', self::STAFF);
        $this->assertSame(0, $this->assets->expireStale());
        $this->run_('UPDATE asset_requests SET decided_at = UTC_TIMESTAMP() - INTERVAL 31 DAY WHERE id = ?', [$id]);
        $this->assertSame(1, $this->assets->expireStale());
        $this->assertSame('In stock', $this->status($a));
    }

    public function testRejectionNeedsAReasonAndAQuestionCanBeAnswered(): void
    {
        $m = $this->member();
        $a = $this->gadget();
        $tracking = $this->request($m, $a)['tracking_id'];
        $this->assertNull($this->assets->requestForMember($tracking, $this->member()));
        $id = (int) $this->assets->requestForMember($tracking, $m)['id'];
        $this->assertSame($id, (int) $this->assets->requestForAsset($a)['id']);
        $this->assertSame(1, $this->assets->pendingRequestCount());

        $this->assertFalse($this->assets->memberReply($id, $m, 'Early')['ok']);
        $this->assertTrue($this->assets->staffDecide($id, 'info', 'Which event?', self::STAFF)['ok']);
        $this->assertSame(0, $this->assets->pendingRequestCount());
        $this->assertFalse($this->assets->memberReply($id, $this->member(), 'Not mine')['ok']);
        $this->assertTrue($this->assets->memberReply($id, $m, 'The workshop')['ok']);
        $this->assertArrayNotHasKey('author', $this->assets->requestMessages($id, true)[0]);
        $this->assertCount(2, $this->assets->requestMessages($id));

        $this->assertFalse($this->assets->staffDecide($id, 'reject', '', self::STAFF)['ok']);
        $this->assertTrue($this->assets->staffDecide($id, 'reject', 'Needed elsewhere', self::STAFF)['ok']);
        $this->assertSame('In stock', $this->status($a));
        $this->assertArrayNotHasKey('decided_by', $this->assets->requestsForMember($m)[0]);
        $this->assertCount(0, $this->assets->requestsList());
        $this->assertCount(1, $this->assets->requestsList('all'));
    }

    // ---- Usage reports ------------------------------------------------------------------------

    public function testReportOpensOnceAndProblemsAreFlagged(): void
    {
        [$loan, $m] = $this->activeLoan();
        $this->assertSame(0, $this->assets->createDueReports()['created'], 'a date in this quarter has no report yet');
        $this->run_('UPDATE asset_loans SET issued_on = ? WHERE id = ?', [$this->day('-200 days'), $loan]);
        $this->assertSame(1, $this->assets->createDueReports()['created']);
        $this->assertSame(0, $this->assets->createDueReports()['created']);
        $id = (int) $this->assets->openReportForLoan($loan)['id'];
        $in = ['used_where' => 'Library', 'usage_level' => 'Daily', 'condition_now' => 'Damaged', 'still_needed' => 'yes'];
        $this->assertFalse($this->assets->submitReport($id, $this->member(), $in)['ok']);
        $r = $this->assets->submitReport($id, $m, $in);
        $this->assertTrue($r['ok']);
        $this->assertTrue($r['flagged']);
        $this->assertSame(1, $this->assets->reportAttentionCount());
        $this->assertTrue($this->assets->reviewReport($id, self::STAFF)['ok']);
        $this->assertSame(0, $this->assets->reportAttentionCount());
    }

    public function testReportReminderGoesOncePerStageAndLateOnesReachStaffOnce(): void
    {
        [$loan] = $this->activeLoan();
        $this->run_('UPDATE asset_loans SET issued_on = ? WHERE id = ?', [$this->day('-200 days'), $loan]);
        $this->assets->createDueReports();
        $dueIn = fn(string $shift) => $this->run_('UPDATE asset_reports SET due_on = ? WHERE loan_id = ?', [$this->day($shift), $loan]);

        $dueIn('+10 days');
        $this->assertSame(1, $this->assets->sendReminders()['sent']);
        $this->assertSame(0, $this->assets->sendReminders()['sent']);
        $this->assertCount(0, $this->assets->reportsList());

        $dueIn('-14 days');
        Mailer::$works = false;
        $r = $this->assets->sendReminders();
        $this->assertSame(0, $r['sent']);
        $this->assertCount(1, $r['escalations'], 'staff are told even if the member email fails');
        Mailer::$works = true;
        $r = $this->assets->sendReminders();
        $this->assertSame(1, $r['sent']);
        $this->assertCount(0, $r['escalations']);
        $this->assertTrue($this->assets->reportsList()[0]['overdue']);
    }

    public function testRecalledLoanGetsNoReportReminder(): void
    {
        [$loan] = $this->activeLoan();
        $this->run_('UPDATE asset_loans SET issued_on = ? WHERE id = ?', [$this->day('-200 days'), $loan]);
        $this->assets->createDueReports();
        $this->assets->recall($loan, array_key_first(AssetModel::RECALL_REASONS), '', '', self::STAFF);
        $this->assertSame(0, $this->assets->sendReminders()['sent']);
        $this->assertSame(0, $this->mails('sendAssetReportReminder'));
    }

    // ---- Recalls ------------------------------------------------------------------------------

    public function testRecallAndCancel(): void
    {
        [$loan, , $a] = $this->recalledLoan();
        $this->assertSame('Return requested', $this->status($a));
        $this->assertSame(1, $this->mails('sendAssetRecall'));
        $this->assertFalse($this->assets->recall($loan, array_key_first(AssetModel::RECALL_REASONS), '', '', self::STAFF)['ok']);
        $this->assertTrue($this->assets->cancelRecall($loan, self::STAFF)['ok']);
        $this->assertSame('Issued', $this->status($a));
        $this->assertNull($this->assets->getLoan($loan)['recall_requested_at']);
    }

    public function testOverdueRecallReminderGoesOnceAndFailedMailIsRetried(): void
    {
        [$loan] = $this->recalledLoan();
        $this->makeOverdue($loan, 1);
        Mailer::$works = false;
        $this->assertSame(0, $this->assets->sendRecallReminders()['sent']);
        Mailer::$works = true;
        $this->assertSame(1, $this->assets->sendRecallReminders()['sent']);
        $this->assertSame(0, $this->assets->sendRecallReminders()['sent']);
    }

    public function testLostGadgetIsHiddenAndLoanClosed(): void
    {
        [$loan, , $a] = $this->activeLoan();
        $this->assertTrue($this->assets->markLost($loan, 'Stolen', self::STAFF)['ok']);
        $this->assertSame('Lost', $this->status($a));
        $this->assertSame('hidden', $this->assets->get($a)['visibility']);
        $this->assertSame('Returned', $this->assets->getLoan($loan)['status']);
    }

    // ---- Collection by another member ---------------------------------------------------------

    public function testCustodyMovesOnlyWhenThePickerConfirms(): void
    {
        [$loan, $holder, $a] = $this->recalledLoan();
        $picker = $this->member();
        $this->assertFalse($this->assets->assignPickup($loan, $holder, 'Friday', self::STAFF)['ok']);
        $r = $this->assets->assignPickup($loan, $picker, 'Friday', self::STAFF);
        $this->assertTrue($r['ok'], $r['error'] ?? '');
        $this->assertFalse($this->assets->pickerCollect($loan, $picker, 'Good', true)['ok'], 'must accept first');
        $this->assertTrue($this->assets->pickerRespond($loan, $picker, true)['ok']);
        $this->assertNull($this->assets->getLoan($loan)['custodian_member_id']);
        $this->assertTrue($this->assets->pickerCollect($loan, $picker, 'Good', true)['ok']);
        $this->assertSame($picker, $this->assets->getLoan($loan)['custodian_member_id']);
        $this->assertFalse($this->assets->memberEligibility($holder)['holds']);
        $this->assertFalse($this->assets->cancelRecall($loan, self::STAFF)['ok']);
        $this->assertTrue($this->assets->receive($loan, ['condition_at_return' => 'Good', 'outcome' => 'In stock'], self::STAFF)['ok']);
        $this->assertSame('In stock', $this->status($a));
    }

    public function testPickupCanBeDeclinedReassignedAndCleared(): void
    {
        [$loan, $holder] = $this->recalledLoan();
        $first = $this->member();
        $this->assertTrue($this->assets->assignPickup($loan, $first, 'Friday', self::STAFF)['ok']);
        $this->assertFalse($this->assets->pickerRespond($loan, $this->member(), true)['ok']);
        $this->assertTrue($this->assets->pickerRespond($loan, $first, false, 'Away')['ok']);
        $this->assertSame(1, $this->assets->pickupsNeedingStaffCount());
        $this->assertSame([], $this->assets->pickupsForPicker($first));

        $second = $this->member();
        $this->assertTrue($this->assets->assignPickup($loan, $second, 'Monday', self::STAFF)['ok']);
        $this->assertSame(0, $this->assets->pickupsNeedingStaffCount());
        $view = $this->assets->pickupsForPicker($second)[0];
        $this->assertArrayNotHasKey('holder_member_id', $view);
        $this->assertSame("User$holder", $view['holder_name']);

        $this->assertTrue($this->assets->holderHandedOver($loan, $holder)['ok']);
        $this->assertFalse($this->assets->holderHandedOver($loan, $holder)['ok']);
        $this->assertNull($this->assets->getLoan($loan)['custodian_member_id'], 'the holder cannot move custody');

        $this->assertTrue($this->assets->clearPickup($loan, self::STAFF)['ok']);
        $this->assertSame([], $this->assets->pickupsForPicker($second));
    }

    public function testStaffCanReverseACollection(): void
    {
        [$loan, $holder] = $this->recalledLoan();
        $picker = $this->member();
        $this->assets->assignPickup($loan, $picker, 'Friday', self::STAFF);
        $this->assets->pickerRespond($loan, $picker, true);
        $this->assertFalse($this->assets->pickerCollect($loan, $picker, 'Good', false)['ok'], 'box not ticked');
        $this->assertTrue($this->assets->pickerCollect($loan, $picker, 'Good', true)['ok']);
        $this->assertFalse($this->assets->clearPickup($loan, self::STAFF)['ok']);
        $this->assertTrue($this->assets->reverseCollection($loan, self::STAFF)['ok']);
        $this->assertNull($this->assets->getLoan($loan)['custodian_member_id']);
        $this->assertTrue($this->assets->memberEligibility($holder)['holds']);
        $this->assertFalse($this->assets->reverseCollection($loan, self::STAFF)['ok']);
    }

    // ---- Defaults -----------------------------------------------------------------------------

    public function testOverdueRecallIsFlaggedThenConfirmedAndOnlyStaffCanLiftIt(): void
    {
        [$loan, $m] = $this->recalledLoan();
        $this->makeOverdue($loan, AssetModel::DEFAULT_AFTER_DAYS - 1);
        $this->assertCount(0, $this->assets->defaultFlags());
        $this->makeOverdue($loan, AssetModel::DEFAULT_AFTER_DAYS);
        $this->assertCount(1, $this->assets->defaultFlags());
        $this->assertCount(0, $this->assets->defaultFlags(), 'flagged once');
        $this->assertFalse($this->assets->isDefaulted($m), 'a flag alone is not a default');
        $this->assertTrue($this->assets->confirmDefault($loan, self::STAFF, 'No reply')['ok']);
        $this->assertTrue($this->assets->isDefaulted($m));
        $this->assets->receive($loan, ['condition_at_return' => 'Good', 'outcome' => 'In stock'], self::STAFF);
        $this->assertTrue($this->assets->isDefaulted($m), 'returning does not lift it');
        $this->assertFalse($this->issueTo($m, $this->gadget())['ok']);
        $this->assertTrue($this->assets->clearDefault($loan, self::STAFF, 'Explained')['ok']);
        $this->assertFalse($this->assets->isDefaulted($m));
    }

    public function testDismissedFlagBlocksNothingAndCannotBeConfirmed(): void
    {
        [$loan, $m] = $this->recalledLoan();
        $this->makeOverdue($loan, AssetModel::DEFAULT_AFTER_DAYS);
        $this->assets->defaultFlags();
        $this->assertSame(1, $this->assets->defaultsAwaitingStaffCount());
        $this->assertSame([], $this->assets->memberDefaultState($m), 'a member never sees a flag');
        $this->assertFalse($this->assets->dismissDefault($loan, self::STAFF, '')['ok']);
        $this->assertTrue($this->assets->dismissDefault($loan, self::STAFF, 'In hospital')['ok']);
        $this->assertFalse($this->assets->confirmDefault($loan, self::STAFF, 'No reply')['ok']);
        $this->assertFalse($this->assets->isDefaulted($m));
        $this->assertSame('Dismissed', $this->assets->defaultFor($loan)['status']);
    }

    public function testHolderReminderNeedsAnOverdueRecallAndHasACooldown(): void
    {
        [$loan] = $this->recalledLoan();
        $this->assertFalse($this->assets->remindHolder($loan, self::STAFF)['ok'], 'not overdue yet');
        $this->makeOverdue($loan, 2);
        $this->assertSame(1, $this->assets->overdueRecallCount());
        $this->assertTrue($this->assets->remindHolder($loan, self::STAFF)['ok']);
        $this->assertFalse($this->assets->remindHolder($loan, self::STAFF)['ok']);
        $this->assertSame(1, $this->mails('sendAssetOverdueReminder'));
    }

    // ---- Recall chat --------------------------------------------------------------------------

    public function testStaffNotesAndHiddenMessagesStayFromTheHolder(): void
    {
        [$loan, $m] = $this->recalledLoan();
        $this->assertTrue($this->assets->postMessage($loan, 'holder', $m, 'Can I bring it Monday?')['ok']);
        $this->assertFalse($this->assets->postMessage($loan, 'holder', $m, 'Again')['ok'], 'cooldown');
        $this->assertSame(1, $this->assets->recallRepliesWaitingCount());
        $this->assets->staffRecallNote($loan, 'Private note', self::STAFF);
        $this->assets->staffRecallMessage($loan, 'Monday is fine', self::STAFF);
        $this->assertCount(3, $this->assets->thread($loan, 'staff', self::STAFF));
        $this->assertCount(2, $this->assets->thread($loan, 'holder', $m));
        $this->assertSame([], $this->assets->thread($loan, 'holder', $this->member()));
        $first = $this->assets->thread($loan, 'staff', self::STAFF)[0]['id'];
        $this->assertTrue($this->assets->hideMessage($first, self::STAFF)['ok']);
        $this->assertSame('Removed by the DCW team', $this->assets->thread($loan, 'holder', $m)[0]['body']);
    }

    public function testUnreadCountAndOneNoticeUntilRead(): void
    {
        [$loan, $m] = $this->recalledLoan();
        $this->assets->staffRecallMessage($loan, 'First', self::STAFF);
        $this->assets->staffRecallMessage($loan, 'Second', self::STAFF);
        $this->assertSame(1, $this->mails('sendAssetChatNotice'), 'one email while unread');
        $this->assertSame(2, $this->assets->unreadCount($loan, 'holder', $m));
        $this->assertSame(2, $this->assets->memberChatAlerts($m)[0]['count']);
        $this->assets->markRead($loan, 'holder', $m);
        $this->assertSame(0, $this->assets->unreadCount($loan, 'holder', $m));
        $this->assertSame([], $this->assets->memberChatAlerts($m));
        $this->assets->staffRecallMessage($loan, 'Third', self::STAFF);
        $this->assertSame(2, $this->mails('sendAssetChatNotice'));
    }

    public function testUnansweredPickupIsEscalatedOnce(): void
    {
        [$loan] = $this->recalledLoan();
        $this->assertTrue($this->assets->assignPickup($loan, $this->member(), 'Friday', self::STAFF)['ok']);
        $issue = 'The collector has not answered the pickup request';
        $this->assertNotContains($issue, array_column($this->assets->chatEscalations(), 'issue'));
        $this->run_('UPDATE asset_pickups SET assigned_at = UTC_TIMESTAMP() - INTERVAL 4 DAY WHERE loan_id = ?', [$loan]);
        $this->assertContains($issue, array_column($this->assets->chatEscalations(), 'issue'));
        $this->assertNotContains($issue, array_column($this->assets->chatEscalations(), 'issue'));
    }

    public function testChatIsPurgedAfterTheRetentionPeriod(): void
    {
        [$loan, $m] = $this->recalledLoan();
        $this->assets->postMessage($loan, 'holder', $m, 'Hello');
        $this->assets->receive($loan, ['condition_at_return' => 'Good', 'outcome' => 'In stock'], self::STAFF);
        $this->assets->purgeChats();
        $this->assertGreaterThan(0, (int) $this->value('SELECT COUNT(*) FROM asset_loan_messages'));
        $this->run_('UPDATE asset_recalls SET closed_at = UTC_TIMESTAMP() - INTERVAL 31 DAY');
        $this->assets->purgeChats();
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM asset_loan_messages'));
    }
}
