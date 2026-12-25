<?php
require_once __DIR__ . '/ContestModel.php';
require_once __DIR__ . '/PointsModel.php';

class ContestRewardModel
{
    public const PLACES = ['1st prize', '2nd prize', '3rd prize', 'Consolation 1', 'Consolation 2', 'Consolation 3'];
    public const VOUCHERS = ['Amazon', 'Flipkart'];
    private PDO $db;
    public function __construct() { $this->db = DB::getInstance()->getConnection(); }

    private function q(string $sql, array $a = []): PDOStatement { $s = $this->db->prepare($sql); $s->execute($a); return $s; }

    public function rewards(int $c): array
    {
        $out = [];
        foreach ($this->q('SELECT * FROM contest_rewards WHERE contest_id = ?', [$c])->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int) $r['position']] = $r;
        ksort($out);
        return $out;
    }

    public function winners(int $c): array
    {
        return $this->q('SELECT * FROM contest_winners WHERE contest_id = ? ORDER BY position', [$c])->fetchAll(PDO::FETCH_ASSOC);
    }

    /** $mode: none | prizes | points | both */
    public function save(int $c, string $mode, array $rows): void
    {
        if ($this->winners($c)) throw new InvalidArgumentException('Results are published, so rewards are locked.');
        $this->q('DELETE FROM contest_rewards WHERE contest_id = ?', [$c]);
        foreach (self::PLACES as $i => $label) {
            $r = $rows[$i] ?? [];
            $paise = in_array($mode, ['prizes', 'both'], true) ? (int) (rupees_to_paise($r['amount'] ?? '') ?? 0) : 0;
            $points = in_array($mode, ['points', 'both'], true) ? max(0, min(10000, (int) ($r['points'] ?? 0))) : 0;
            if (!$paise && !$points) continue;
            $type = $paise ? (($r['type'] ?? '') === 'cash' ? 'cash' : 'voucher') : 'none';
            $this->q('INSERT INTO contest_rewards VALUES (?,?,?,?,?,?)', [$c, $i + 1, $label, $paise, $type, $points]);
        }
    }

    public function standings(int $c): array
    {
        return $this->q("SELECT cp.member_id, cp.username, SUM(IF(p.is_new=1, c.points_new, c.points_expand)) AS score, SUM(p.is_new) AS new_pages
              FROM contest_pages p JOIN contests c ON c.id = p.contest_id
              JOIN contest_participants cp ON cp.contest_id = p.contest_id AND cp.member_id = p.member_id
             WHERE p.contest_id = ? AND p.decision = 'accepted'
               AND ((p.is_new=1 AND p.words >= c.min_new_words) OR (p.is_new=0 AND p.words >= c.min_expand_words))
             GROUP BY cp.member_id, cp.username ORDER BY score DESC, new_pages DESC, cp.username", [$c])->fetchAll(PDO::FETCH_ASSOC);
    }

    /** $picks: [position => member_id], as confirmed by the organiser. */
    public function publish(array $contest, array $picks, string $by, bool $isOwner): void
    {
        $c = (int) $contest['id'];
        if ($contest['status'] !== 'closed' || strtotime($contest['ends_at'] . ' UTC') > time()) throw new InvalidArgumentException('Close the contest after its end date first.');
        if ($this->winners($c)) throw new InvalidArgumentException('Results are already published.');
        foreach ((new ContestModel())->pages($c) as $p) {
            if ($p['decision'] === 'pending') throw new InvalidArgumentException('Review every pending entry first.');
        }
        $by_id = array_column($this->standings($c), null, 'member_id');
        $picks = array_filter($picks);
        if (!$picks || count($picks) !== count(array_unique($picks))) throw new InvalidArgumentException('Pick a different winner for each place.');
        $winners = [];
        foreach ($picks as $pos => $mid) {
            if (!isset($by_id[$mid])) throw new InvalidArgumentException('Invalid winner.');
            $winners[$pos] = ['member_id' => $mid, 'username' => $by_id[$mid]['username']];
        }
        $this->award($contest, $winners, $by, $isOwner);
    }

    /** Records winners and gives points. $winners: [position => ['member_id', 'username', 'photo_id' (photo contests)]]. */
    public function award(array $contest, array $winners, string $by, bool $isOwner): void
    {
        $c = (int) $contest['id'];
        if ($contest['status'] !== 'closed' || strtotime($contest['ends_at'] . ' UTC') > time()) throw new InvalidArgumentException('Close the contest after its end date first.');
        if ($this->winners($c)) throw new InvalidArgumentException('Results are already published.');
        if (!$winners) throw new InvalidArgumentException('Pick at least one winner.');
        $rewards = $this->rewards($c);
        foreach ($winners as $pos => $w) {
            if (!isset($rewards[$pos])) throw new InvalidArgumentException('Set a reward for every place you fill.');
            $email = $this->q('SELECT email FROM members WHERE member_id = ? LIMIT 1', [$w['member_id']])->fetchColumn();
            if (!$isOwner && strcasecmp((string) $email, $by) === 0) throw new InvalidArgumentException('You are a winner, so an owner must publish these results.');
        }
        $this->db->beginTransaction();
        try {
            foreach ($winners as $pos => $w) {
                $r = $rewards[$pos];
                $status = ['cash' => 'awaiting_details', 'voucher' => 'awaiting_details', 'none' => 'no_payment'][$r['prize_type']];
                $this->q('INSERT INTO contest_winners (contest_id, position, label, member_id, username, amount_paise, prize_type, points, status) VALUES (?,?,?,?,?,?,?,?,?)',
                    [$c, $pos, $r['label'], $w['member_id'], $w['username'], $r['amount_paise'], $r['prize_type'], $r['points'], $status]);
                if (!empty($w['photo_id'])) $this->q('UPDATE contest_winners SET photo_id = ? WHERE contest_id = ? AND position = ?', [$w['photo_id'], $c, $pos]);
            }
            $this->db->commit();
        } catch (Throwable $e) { $this->db->rollBack(); throw $e; }

        // Points go through the normal award rules (second approval at 150+ unless an owner).
        $pm = new PointsModel();
        $type = $pm->activityTypeByCode('contest_prize');
        foreach ($this->winners($c) as $w) {
            // Points are for DCW members only (their key is a Member ID, not wm-<id>).
            if ($type && $w['points'] > 0 && strncmp($w['member_id'], 'wm-', 3) !== 0 && !(new MemberStrikeModel())->isStruck($w['member_id'])) {
                $pm->insertSourceAward($w['member_id'], $type, (int) $w['points'], 'standard', 'contest-' . $c, ' (' . $contest['name'] . ', ' . $w['label'] . ')', $by, $isOwner);
            }
        }
        AuditLog::activity('contest.published', $contest['slug'], count($winners) . ' winner(s)', $by);
    }

    public function saveUpi(int $id, string $memberId, string $upi): void
    {
        $upi = trim($upi);
        if (!preg_match('/^[\w.\-]{2,60}@[A-Za-z0-9.\-]{2,30}$/', $upi)) throw new InvalidArgumentException('Enter a valid UPI ID, like name@bank.');
        $this->q("UPDATE contest_winners SET upi_id = ?, status = 'ready' WHERE id = ? AND member_id = ? AND status IN ('awaiting_details','ready') AND prize_type = 'cash'", [$upi, $id, $memberId]);
    }

    /** The voucher the winner wants, and where to send it. */
    public function saveVoucher(int $id, string $memberId, string $brand, string $email): void
    {
        $email = trim($email);
        if (!in_array($brand, self::VOUCHERS, true)) throw new InvalidArgumentException('Choose a voucher.');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255) throw new InvalidArgumentException('Enter a valid email address.');
        $this->q("UPDATE contest_winners SET voucher_brand = ?, email = ?, status = 'ready' WHERE id = ? AND member_id = ? AND prize_type = 'voucher' AND status IN ('awaiting_details','ready')",
            [$brand, $email, $id, $memberId]);
    }

    /** "name@bank" as "na***@bank": enough to match a bank statement, not enough to pay into. */
    public static function maskUpi(string $upi): string
    {
        [$name, $bank] = array_pad(explode('@', $upi, 2), 2, '');
        return substr($name, 0, strlen($name) > 2 ? 2 : 1) . '***' . ($bank !== '' ? '@' . $bank : '');
    }

    /** Paid prizes, newest first; with $id, just that one. Each has a receipt. */
    public function paid(?int $id = null): array
    {
        return $this->q("SELECT w.*, c.name AS contest,
                    COALESCE((SELECT full_name FROM members m WHERE m.member_id = w.member_id LIMIT 1), w.username) AS full_name
              FROM contest_winners w JOIN contests c ON c.id = w.contest_id
             WHERE w.status = 'paid'" . ($id === null ? '' : ' AND w.id = ?') . ' ORDER BY w.paid_at DESC, w.id DESC', $id === null ? [] : [$id])->fetchAll(PDO::FETCH_ASSOC);
    }

    public function financeQueue(): array
    {
        return $this->q("SELECT w.*, c.name AS contest, c.slug AS contest_slug,
                    COALESCE(w.email, (SELECT email FROM members m WHERE m.member_id = w.member_id LIMIT 1)) AS email,
                    (SELECT email FROM members m WHERE m.member_id = w.member_id LIMIT 1) AS member_email,
                    COALESCE((SELECT full_name FROM members m WHERE m.member_id = w.member_id LIMIT 1), w.username) AS full_name
              FROM contest_winners w JOIN contests c ON c.id = w.contest_id
             WHERE w.status IN ('ready','awaiting_details') ORDER BY w.status = 'ready' DESC, c.ends_at, w.position")->fetchAll(PDO::FETCH_ASSOC);
    }

    public function markPaid(int $id, string $ref, string $by): bool
    {
        if (trim($ref) === '') throw new InvalidArgumentException('Enter the UTR or voucher order reference. Never the voucher code.');
        $w = $this->q("SELECT prize_type, upi_id, voucher_brand, email FROM contest_winners WHERE id = ? AND status = 'ready'", [$id])->fetch(PDO::FETCH_ASSOC);
        if (!$w) return false;
        $voucher = $w['prize_type'] === 'voucher';
        if ($voucher && (!$w['voucher_brand'] || !$w['email'])) throw new InvalidArgumentException('The winner has not chosen a voucher yet.');
        // The full UPI ID is deleted as soon as the prize is paid. The masked one, and a voucher's email, stay for audit.
        $ok = $this->q("UPDATE contest_winners SET status = 'paid', reference = ?, upi_masked = ?, upi_id = NULL, paid_by = ?, paid_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'ready'",
            [mb_substr(trim($ref), 0, 255), $voucher || !$w['upi_id'] ? null : self::maskUpi($w['upi_id']), $by, $id])->rowCount() > 0;
        if ($ok) {
            require_once __DIR__ . '/ContestClaim.php';
            (new ContestClaim())->forget($id);
            AuditLog::activity('contest.prize_paid', (string) $id, $ref, $by);
        }
        return $ok;
    }
}
