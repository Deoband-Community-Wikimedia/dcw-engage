<?php
require_once dirname(__DIR__, 2) . '/models/ContestClaim.php';

/** Private prize links and the winner's email address. */
final class ContestClaimTest extends DatabaseTestCase
{
    public function testLinkAndEmailLifecycle(): void
    {
        self::$db->exec("INSERT INTO contests (id, slug, name, type, wikis, starts_at, ends_at, status, rules, min_new_words, min_expand_words, points_new, points_expand, created_by)
            VALUES (1, 'demo', 'Demo', 'article', 'ur.wikipedia.org', '2026-01-01', '2026-02-01', 'closed', '', 300, 150, 3, 1, 'o@example.org')");
        self::$db->exec("INSERT INTO contest_participants (contest_id, member_id, username) VALUES (1, 'wm-5', 'Winner'), (1, 'wm-6', 'Other')");
        $claims = new ContestClaim();
        $claims->rememberEmail(1, 'wm-5', 'winner@example.org');
        $claims->rememberEmail(1, 'wm-6', 'other@example.org');
        $this->assertStringNotContainsString('winner@example.org', (string) $this->value("SELECT notify_email FROM contest_participants WHERE member_id = 'wm-5'"));

        self::$db->exec("INSERT INTO contest_winners (id, contest_id, position, label, member_id, username, amount_paise, prize_type, points, status)
            VALUES (9, 1, 1, '1st prize', 'wm-5', 'Winner', 50000, 'cash', 0, 'awaiting_details')");
        $contest = ['id' => 1, 'slug' => 'demo', 'name' => 'Demo'];
        $first = substr($claims->issueLink($contest, 9, 'https://example.org'), -64);
        $second = substr($claims->issueLink($contest, 9, 'https://example.org'), -64);
        $this->assertNull($claims->winnerByToken(1, $first), 'a new link replaces the old one');
        $this->assertSame('Winner', $claims->winnerByToken(1, $second)['username']);
        $this->assertNull($claims->winnerByToken(2, $second));
        $this->assertNotSame($second, $this->value('SELECT claim_token_hash FROM contest_winners WHERE id = 9'));
        self::$db->exec("UPDATE contest_winners SET claim_expires_at = '2000-01-01' WHERE id = 9");
        $this->assertNull($claims->winnerByToken(1, $second));

        // No config.php here, so the send itself fails quietly; the addresses must still move.
        $claims->afterPublish($contest);
        $this->assertSame(0, (int) $this->value('SELECT COUNT(*) FROM contest_participants WHERE notify_email IS NOT NULL'));
        $w = self::$db->query('SELECT * FROM contest_winners WHERE id = 9')->fetch();
        $this->assertSame('winner@example.org', $claims->emailFor($w));
        $claims->forget(9);
        $this->assertNull(self::$db->query('SELECT notify_email FROM contest_winners WHERE id = 9')->fetchColumn() ?: null);
    }

    public function testVoucherChoiceAndReceiptRecord(): void
    {
        self::$db->exec("INSERT IGNORE INTO contests (id, slug, name, type, wikis, starts_at, ends_at, status, rules, min_new_words, min_expand_words, points_new, points_expand, created_by)
            VALUES (2, 'two', 'Two', 'article', 'ur.wikipedia.org', '2026-01-01', '2026-02-01', 'closed', '', 300, 150, 3, 1, 'o@example.org')");
        self::$db->exec("INSERT INTO contest_winners (id, contest_id, position, label, member_id, username, amount_paise, prize_type, points, status)
            VALUES (21, 2, 1, '1st prize', 'wm-5', 'Winner', 50000, 'voucher', 0, 'awaiting_details'), (22, 2, 2, '2nd prize', 'wm-6', 'Other', 50000, 'cash', 0, 'awaiting_details')");
        $rm = new ContestRewardModel();
        try { $rm->saveVoucher(21, 'wm-5', 'Elsewhere', 'a@example.org'); $this->fail('unknown brand accepted'); }
        catch (InvalidArgumentException $e) { $this->assertSame('Choose a voucher.', $e->getMessage()); }
        $rm->saveVoucher(21, 'wm-5', 'Flipkart', 'a@example.org');
        $rm->saveUpi(22, 'wm-6', 'winner@bank');
        $this->assertTrue($rm->markPaid(21, 'ORDER-1', 'f@example.org'));
        $this->assertTrue($rm->markPaid(22, '412345678901', 'f@example.org'));
        $v = $rm->paid(21)[0];
        $this->assertSame(['Flipkart', 'a@example.org', 'ORDER-1'], [$v['voucher_brand'], $v['email'], $v['reference']]);
        $c = $rm->paid(22)[0];
        $this->assertSame(['wi***@bank', null, '412345678901'], [$c['upi_masked'], $c['upi_id'], $c['reference']]);
    }
}
