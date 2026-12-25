<?php
require_once __DIR__ . '/ContestRewardModel.php';
require_once __DIR__ . '/../includes/crypto.php';

/**
 * Telling winners, and the private link that lets them send prize details without signing in.
 * Only the SHA-256 of a link's token is stored, and a new link replaces the old one.
 *
 * Email addresses: a Wikimedia-only participant's address is kept encrypted until results are published. Then only
 * the winners' copies are kept, until their prize is marked paid. Members' addresses come from their member record.
 */
class ContestClaim
{
    public const LINK_DAYS = 30;
    private PDO $db;
    public function __construct() { $this->db = DB::getInstance()->getConnection(); }

    private function q(string $sql, array $a = []): PDOStatement { $s = $this->db->prepare($sql); $s->execute($a); return $s; }

    /** Does the winner still have to tell us something before the prize can be sent? */
    public static function needsDetails(array $w): bool
    {
        if ($w['prize_type'] === 'cash') return $w['status'] === 'awaiting_details';
        return $w['prize_type'] === 'voucher' && $w['status'] === 'ready'
            && strncmp($w['member_id'], 'wm-', 3) === 0 && empty($w['email']);
    }

    /** Keeps a participant's Wikimedia email until publication. Does nothing for anyone who has not joined. */
    public function rememberEmail(int $contestId, string $key, string $email): void
    {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) return;
        try {
            $this->q('UPDATE contest_participants SET notify_email = ? WHERE contest_id = ? AND member_id = ? AND notify_email IS NULL
                      AND NOT EXISTS (SELECT 1 FROM contest_winners WHERE contest_id = ?)',
                [Crypto::encrypt($email), $contestId, $key, $contestId]);
        } catch (Throwable $e) { app_log_ignored('ContestClaim.php:rememberEmail', $e); }
    }

    /** The address to write to, or '' when we have none. */
    public function emailFor(array $w): string
    {
        if (strncmp($w['member_id'], 'wm-', 3) !== 0) {
            return (string) $this->q('SELECT email FROM members WHERE member_id = ? LIMIT 1', [$w['member_id']])->fetchColumn();
        }
        try { return empty($w['notify_email']) ? '' : Crypto::decrypt($w['notify_email']); }
        catch (Throwable $e) { app_log_ignored('ContestClaim.php:emailFor', $e); return ''; }
    }

    /** A fresh private link for this winner. The earlier one stops working. */
    public function issueLink(array $contest, int $winnerId, string $baseUrl): string
    {
        $token = bin2hex(random_bytes(32));
        $this->q('UPDATE contest_winners SET claim_token_hash = ?, claim_expires_at = ? WHERE id = ? AND contest_id = ?',
            [hash('sha256', $token), gmdate('Y-m-d H:i:s', time() + self::LINK_DAYS * 86400), $winnerId, $contest['id']]);
        return rtrim($baseUrl, '/') . '/contests?c=' . rawurlencode($contest['slug']) . '&claim=' . $token;
    }

    public function winnerByToken(int $contestId, string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
        try {
            $w = $this->q('SELECT * FROM contest_winners WHERE contest_id = ? AND claim_token_hash = ? AND claim_expires_at > ?',
                [$contestId, hash('sha256', $token), gmdate('Y-m-d H:i:s')])->fetch(PDO::FETCH_ASSOC);
            return $w ?: null;
        } catch (Throwable $e) { app_log_ignored('ContestClaim.php:winnerByToken', $e); return null; }
    }

    /** Congratulates one winner, with a link when we still need details. False when there is no address or it failed. */
    public function notify(array $contest, array $w): bool
    {
        try {
            $email = $this->emailFor($w);
            if ($email === '') return false;
            if (!class_exists('Mailer', false)) require_once __DIR__ . '/../includes/mailer.php';
            require_once __DIR__ . '/../includes/mail/CoreMail.php';
            $link = self::needsDetails($w) ? $this->issueLink($contest, (int) $w['id'], CoreMail::appUrl()) : '';
            if (!Mailer::sendContestWinner($email, $w['username'], $contest['name'], $w['label'], $link)) return false;
            $this->q('UPDATE contest_winners SET notified_at = UTC_TIMESTAMP() WHERE id = ?', [$w['id']]);
            return true;
        } catch (Throwable $e) { app_log_ignored('ContestClaim.php:notify', $e); return false; }
    }

    /** Call once, right after results are published. Returns a sentence for the organiser. */
    public function afterPublish(array $contest): string
    {
        $c = (int) $contest['id'];
        try {
            $this->q('UPDATE contest_winners w JOIN contest_participants p ON p.contest_id = w.contest_id AND p.member_id = w.member_id
                      SET w.notify_email = p.notify_email WHERE w.contest_id = ?', [$c]);
            $this->q('UPDATE contest_participants SET notify_email = NULL WHERE contest_id = ?', [$c]);
        } catch (Throwable $e) {
            app_log_ignored('ContestClaim.php:afterPublish', $e);
            return 'Results are published. Winner emails could not be prepared: check that the migration has run.';
        }
        $sent = 0; $missed = [];
        foreach ((new ContestRewardModel())->winners($c) as $w) {
            if ($this->notify($contest, $w)) $sent++; else $missed[] = $w['username'];
        }
        return 'Results are published. ' . $sent . ' winner(s) emailed.'
            . ($missed ? ' Not emailed: ' . implode(', ', $missed) . '. See below.' : '');
    }

    /** The prize is paid: the address and the link are no longer needed. */
    public function forget(int $winnerId): void
    {
        try {
            $this->q('UPDATE contest_winners SET notify_email = NULL, claim_token_hash = NULL, claim_expires_at = NULL WHERE id = ?', [$winnerId]);
        } catch (Throwable $e) { app_log_ignored('ContestClaim.php:forget', $e); }
    }
}
