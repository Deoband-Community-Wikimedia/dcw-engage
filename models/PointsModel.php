<?php
/** Goodies: non-expiring member points, and their redemption for goodies. */
require_once __DIR__ . '/../includes/app_log.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/MemberStrikeModel.php';
require_once __DIR__ . '/GoodyImages.php';
require_once __DIR__ . '/PointsBulkAwards.php';
require_once __DIR__ . '/PointsHourAwards.php';
require_once __DIR__ . '/PointsMemberLookup.php';
require_once __DIR__ . '/PointsActivities.php';
require_once __DIR__ . '/PointsCatalogue.php';
require_once __DIR__ . '/PointsOrders.php';

class PointsModel
{
    use PointsBulkAwards;
    use PointsHourAwards;
    use PointsMemberLookup;
    use PointsActivities;
    use PointsCatalogue;
    use PointsOrders;

    /** Awards at or above this many points, made by a non-owner reviewer, need a second, different reviewer. */
    public const SECOND_APPROVAL_AT = 150;

    /** The most people one bulk award can include. */
    public const BULK_MAX = 200;

    /** Most different goodies/sizes in one order, and most units of a goody that has no "max per order". */
    public const MAX_LINES = 20;
    public const MAX_UNITS = 50;

    /** Allowed redemption status moves. Cancelling refunds the points. */
    public const REDEMPTION_FLOW = [
        'Requested' => ['Ordered', 'Cancelled'],
        'Ordered'   => ['Shipped', 'Cancelled'],
        'Shipped'   => ['Delivered'],
        'Delivered' => [],
        'Cancelled' => [],
    ];

    /** Key used in goodies.stock_json for a goody that has no sizes/options. */
    public const STOCK_ALL = '_all';

    /** Activities the code looks up by their code (Conversation Hour awards, the TaW edition check). */
    public const BUILT_IN_CODES = ['ch_attend', 'ch_host', 'taw_graduate', 'contest_prize', 'wiki_mission'];

    public const CATEGORIES = ['learn' => 'Learning', 'contribute' => 'Contributing', 'community' => 'Community', 'organisation' => 'Organising'];

    /** Train a Wikipedian: one award for graduating from the whole programme, and only from the April 2026 TaW onwards. */
    public const TAW_FIRST_EDITION = '2026-04';

    private PDO $pdo;

    /** Per-request lookups for Conversation Hour awards, built on first use. Matching is done in PHP. */
    private ?array $knownMembers = null;     // MEMBER ID => true
    private ?array $verifiedUsers = null;    // lower-case verified Wikimedia username => MEMBER ID
    private ?array $struckMembers = null;    // MEMBER ID => strike row
    private ?array $directory = null;        // MEMBER ID => ['name' => ..., 'username' => ...]

    public function __construct(?PDO $pdo = null)
    {
        $this->pdo = $pdo ?? DB::getInstance()->getConnection();
    }

    // ---- Reading -------------------------------------------------------------------------------

    public function balance(string $memberId): int
    {
        $st = $this->pdo->prepare('SELECT COALESCE(SUM(points), 0) FROM points_ledger WHERE member_id = :m');
        $st->execute([':m' => $memberId]);
        return (int) $st->fetchColumn();
    }

    /** Newest first. The bare ledger; the member pages use ledgerDetailed() instead. */
    public function history(string $memberId, int $limit = 50): array
    {
        $st = $this->pdo->prepare(
            'SELECT points, entry_type, reason, created_at FROM points_ledger
             WHERE member_id = :m ORDER BY id DESC LIMIT ' . max(1, (int) $limit)
        );
        $st->execute([':m' => $memberId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Points history, newest first, with the reason and balance for each row. */
    public function ledgerDetailed(string $memberId, int $limit = 2000): array
    {
        $st = $this->pdo->prepare(
            "SELECT l.id, l.points, l.entry_type, l.reason, l.created_at, l.award_id, l.redemption_id, l.refund_id,
                    a.tier, t.name AS activity_name, t.category, t.code AS activity_code,
                    s.title AS session_title, s.held_on AS session_date,
                    r.tracking_id AS order_tracking
               FROM points_ledger l
               LEFT JOIN point_awards a   ON a.id = l.award_id
               LEFT JOIN activity_types t ON t.id = a.activity_type_id
               LEFT JOIN ch_sessions s    ON a.source_ref LIKE 'ch-session-%'
                                         AND s.id = CAST(SUBSTRING(a.source_ref, 12) AS UNSIGNED)
               LEFT JOIN redemptions r    ON r.id = l.redemption_id
              WHERE l.member_id = :m
              ORDER BY l.id DESC
              LIMIT " . max(1, (int) $limit)
        );
        $st->execute([':m' => $memberId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        // What each order / refund was for: a refund names its own units, an order is summarised ("T-shirt (M) +2 more").
        $orderIds = $refundIds = [];
        foreach ($rows as $r) {
            if ($r['redemption_id'] !== null) $orderIds[(int) $r['redemption_id']] = true;
            if ((int) $r['refund_id'] > 0) $refundIds[(int) $r['refund_id']] = true;
        }
        $orderItems = [];
        foreach (array_chunk(array_keys($orderIds), 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $q = $this->pdo->prepare("SELECT i.redemption_id, i.qty, i.variant, g.name FROM redemption_items i JOIN goodies g ON g.id = i.goody_id WHERE i.redemption_id IN ($in) ORDER BY i.id");
            $q->execute($chunk);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $i) $orderItems[(int) $i['redemption_id']][] = $i;
        }
        $refundNames = [];
        foreach (array_chunk(array_keys($refundIds), 500) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $q = $this->pdo->prepare("SELECT f.id, f.qty, i.variant, g.name FROM redemption_refunds f JOIN redemption_items i ON i.id = f.item_id JOIN goodies g ON g.id = i.goody_id WHERE f.id IN ($in)");
            $q->execute($chunk);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $f) $refundNames[(int) $f['id']] = self::itemLabel((string) $f['name'], (string) ($f['variant'] ?? ''), (int) $f['qty']);
        }

        // Balance after each row: start from today's balance and step back through the newer rows.
        $running = $this->balance($memberId);
        foreach ($rows as &$r) {
            $r['goody_name'] = (int) $r['refund_id'] > 0
                ? ($refundNames[(int) $r['refund_id']] ?? '')
                : ($r['redemption_id'] !== null ? self::orderSummary($orderItems[(int) $r['redemption_id']] ?? []) : '');
            $r['balance_after'] = $running;
            $running -= (int) $r['points'];
        }
        unset($r);
        return $rows;
    }

    /** Awards that are saved but do not count yet (waiting for a second reviewer), newest first. */
    public function pendingForMember(string $memberId): array
    {
        $st = $this->pdo->prepare(
            "SELECT a.id, a.points, 'pending' AS entry_type, '' AS reason, a.created_at,
                    t.name AS activity_name, t.category, t.code AS activity_code,
                    s.title AS session_title, s.held_on AS session_date
               FROM point_awards a
               JOIN activity_types t   ON t.id = a.activity_type_id
               LEFT JOIN ch_sessions s ON a.source_ref LIKE 'ch-session-%'
                                      AND s.id = CAST(SUBSTRING(a.source_ref, 12) AS UNSIGNED)
              WHERE a.member_id = :m AND a.status = 'Needs Second Approval'
              ORDER BY a.id DESC"
        );
        $st->execute([':m' => $memberId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * The nearest goody the member cannot afford yet, and how many they can afford now.
     * @return array{next:?array, affordable:int}
     */
    public static function nextGoal(array $goodies, int $balance, bool $canRedeem = true): array
    {
        $next = null;
        $affordable = 0;
        foreach ($goodies as $g) {
            if (!self::inStock($g)) continue;
            $cost = (int) $g['points_cost'];
            if ($cost > $balance) {
                if ($next === null || $cost < (int) $next['points_cost']) $next = $g;
            } elseif ($canRedeem) {
                $affordable++;
            }
        }
        return ['next' => $next, 'affordable' => $affordable];
    }

    /** Orders still on their way: everything except Delivered and Cancelled. */
    public static function ordersInProgress(array $orders): array
    {
        return array_values(array_filter($orders, fn($o) => !in_array((string) $o['status'], ['Delivered', 'Cancelled'], true)));
    }

    public function activityTypes(bool $onlyActive = true): array
    {
        $sql = 'SELECT * FROM activity_types' . ($onlyActive ? ' WHERE is_active = 1' : '') . ' ORDER BY category, points DESC, name';
        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function activityType(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM activity_types WHERE id = :id');
        $st->execute([':id' => $id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function activityTypeByCode(string $code): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM activity_types WHERE code = :c');
        $st->execute([':c' => $code]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function award(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM point_awards WHERE id = :id');
        $st->execute([':id' => $id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Awards waiting for a second reviewer, oldest first. */
    public function awardsAwaitingSecond(): array
    {
        return $this->pdo->query(
            "SELECT a.*, t.name AS activity_name FROM point_awards a
             JOIN activity_types t ON t.id = a.activity_type_id
             WHERE a.status = 'Needs Second Approval' ORDER BY a.id"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Front-page figures for the reviewer. outstanding is DCW's liability at 1 point = ₹1. */
    public function totals(): array
    {
        $row = $this->pdo->query(
            "SELECT COALESCE(SUM(points), 0) AS outstanding,
                    COALESCE(SUM(CASE WHEN entry_type IN ('award','revaluation') THEN points END), 0) AS awarded,
                    COALESCE(-SUM(CASE WHEN entry_type IN ('redemption','refund') THEN points END), 0) AS spent
             FROM points_ledger"
        )->fetch(PDO::FETCH_ASSOC) ?: [];
        $row['awaiting_second'] = (int) $this->pdo->query("SELECT COUNT(*) FROM point_awards WHERE status = 'Needs Second Approval'")->fetchColumn();
        $row['requested']       = (int) $this->pdo->query("SELECT COUNT(*) FROM redemptions WHERE status = 'Requested'")->fetchColumn();
        return array_map('intval', $row);
    }

    // ---- Awards --------------------------------------------------------------------------------

    /** Checks that do not depend on the member: the evidence link and the TaW edition. */
    private function checkEvidence(array $type, string $evidence): ?string
    {
        if ($evidence !== '' && !preg_match('#^https?://\S+$#i', $evidence)) return 'Evidence must be a link starting with http:// or https://.';
        if ((int) $type['needs_evidence'] && $evidence === '') return 'This activity needs an evidence link (a diff or page).';
        if ((string) $type['code'] === 'taw_graduate') {
            $edition = self::tawEdition($evidence);
            if ($edition === null) {
                return 'Link the page of the TaW they graduated from, for example https://dcwwiki.org/Train_a_Wikipedian,_April_2026';
            }
            if ($edition < self::TAW_FIRST_EDITION) {
                return 'Only TaW April 2026 and later count. Earlier editions are not awarded.';
            }
        }
        return null;
    }

    /** True when the activity is one-time and this member already has it (rejected awards do not count). */
    private function hasOneTime(array $type, string $memberId): bool
    {
        if (!(int) ($type['one_time'] ?? 0)) return false;
        $st = $this->pdo->prepare("SELECT 1 FROM point_awards WHERE member_id = :m AND activity_type_id = :t AND status <> 'Rejected' LIMIT 1");
        $st->execute([':m' => $memberId, ':t' => (int) $type['id']]);
        return (bool) $st->fetchColumn();
    }

    /**
     * A reviewer awards points for an activity.
     * @return array{ok:bool, error?:string, status?:string, points?:int}
     */
    public function createAward(string $memberId, int $typeId, string $evidence, string $note, string $actorEmail, bool $actorIsOwner = false, bool $isSelf = false): array
    {
        $type = $this->activityType($typeId);
        if (!$type || !(int) $type['is_active']) return ['ok' => false, 'error' => 'That activity is not available.'];
        if ($err = $this->checkEvidence($type, $evidence)) return ['ok' => false, 'error' => $err];
        if ($this->hasOneTime($type, $memberId)) return ['ok' => false, 'error' => '"' . $type['name'] . '" can only be awarded once, and this member already has it.'];

        $points = (int) $type['points'];
        $needsSecond = $points >= self::SECOND_APPROVAL_AT && !$actorIsOwner;
        $status = $needsSecond ? 'Needs Second Approval' : 'Approved';

        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare(
                'INSERT INTO point_awards (member_id, activity_type_id, points, evidence_url, note, status, created_by_email, first_reviewer_email, decided_at)
                 VALUES (:m, :t, :p, :e, :n, :s, :a, :a2, :d)'
            );
            // :a and :a2 carry the same email: with native prepared statements a placeholder can't be used twice.
            $st->execute([
                ':m' => $memberId, ':t' => $typeId, ':p' => $points,
                ':e' => $evidence !== '' ? $evidence : null, ':n' => $note !== '' ? mb_substr($note, 0, 500) : null,
                ':s' => $status, ':a' => $actorEmail, ':a2' => $actorEmail, ':d' => $needsSecond ? null : gmdate('Y-m-d H:i:s'),
            ]);
            $awardId = (int) $this->pdo->lastInsertId();
            if (!$needsSecond) $this->writeAwardLedger($awardId, $memberId, $points, (string) $type['name'], $actorEmail);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('createAward failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not save the award. If it was already awarded for this event, it cannot be awarded twice.'];
        }
        $this->audit($actorEmail, ($actorIsOwner && $isSelf) ? 'goodies.award_self' : 'goodies.award', $memberId,
            $type['name'] . ' (' . $points . ' pts, ' . $status . ($actorIsOwner ? ', owner award' : '') . ')');
        return ['ok' => true, 'status' => $status, 'points' => $points];
    }

    /** The second reviewer approves a large award. */
    public function approveAward(int $awardId, string $actorEmail, bool $actorIsOwner = false): array
    {
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare(
                'SELECT a.*, t.name AS activity_name FROM point_awards a
                 JOIN activity_types t ON t.id = a.activity_type_id WHERE a.id = :id FOR UPDATE'
            );
            $st->execute([':id' => $awardId]);
            $a = $st->fetch(PDO::FETCH_ASSOC);
            if (!$a || $a['status'] !== 'Needs Second Approval') {
                $this->pdo->rollBack();
                return ['ok' => false, 'error' => 'That award is no longer waiting for approval.'];
            }
            $isCreator = strcasecmp((string) $a['first_reviewer_email'], $actorEmail) === 0;
            if ($isCreator && !$actorIsOwner) {
                $this->pdo->rollBack();
                return ['ok' => false, 'error' => 'A different reviewer must approve this award.'];
            }
            $up = $this->pdo->prepare("UPDATE point_awards SET status = 'Approved', second_reviewer_email = :a, decided_at = :d WHERE id = :id");
            $up->execute([':a' => $actorEmail, ':d' => gmdate('Y-m-d H:i:s'), ':id' => $awardId]);
            $this->writeAwardLedger($awardId, (string) $a['member_id'], (int) $a['points'], (string) $a['activity_name'], $actorEmail);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('approveAward failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not approve the award.'];
        }
        $this->audit($actorEmail, ($actorIsOwner && $isCreator) ? 'goodies.approve_self' : 'goodies.approve', (string) $a['member_id'],
            $a['activity_name'] . ' (' . $a['points'] . ' pts' . ($actorIsOwner ? ', owner approval' : '') . ')');
        return ['ok' => true];
    }

    /**
     * Approve several awards waiting for a second reviewer.
     * @return array{approved:int, skipped:int}
     */
    public function approveAwards(array $awardIds, string $actorEmail, array $ownIds = [], bool $actorIsOwner = false): array
    {
        $own = $actorIsOwner ? [] : array_fill_keys(array_map(fn($m) => strtoupper(trim((string) $m)), $ownIds), true);
        $approved = $skipped = 0;
        foreach (array_unique(array_map('intval', $awardIds)) as $id) {
            $a = $id > 0 ? $this->award($id) : null;
            if (!$a || isset($own[strtoupper((string) $a['member_id'])])) { $skipped++; continue; }
            if ($this->approveAward($id, $actorEmail, $actorIsOwner)['ok']) $approved++; else $skipped++;
        }
        return ['approved' => $approved, 'skipped' => $skipped];
    }

    /** @return array{rejected:int, skipped:int} */
    public function rejectAwards(array $awardIds, string $actorEmail): array
    {
        $rejected = $skipped = 0;
        foreach (array_unique(array_map('intval', $awardIds)) as $id) {
            if ($id > 0 && $this->rejectAward($id, $actorEmail)) $rejected++; else $skipped++;
        }
        return ['rejected' => $rejected, 'skipped' => $skipped];
    }

    /** The TaW edition ('YYYY-MM') a dcwwiki.org Train a Wikipedian page link points to, or null. */
    public static function tawEdition(string $url): ?string
    {
        $parts = parse_url(trim($url));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host !== 'dcwwiki.org' && $host !== 'www.dcwwiki.org') return null;
        $page = rawurldecode((string) ($parts['path'] ?? '') . (isset($parts['query']) ? '?' . $parts['query'] : ''));
        if (!preg_match('/Train[ _]a[ _]Wikipedian,?[ _]+([A-Za-z]+)[ _]+(\d{4})/i', $page, $m)) return null;
        $month = DateTimeImmutable::createFromFormat('!F Y', ucfirst(strtolower($m[1])) . ' ' . $m[2])
              ?: DateTimeImmutable::createFromFormat('!M Y', ucfirst(strtolower($m[1])) . ' ' . $m[2]);
        return $month ? $month->format('Y-m') : null;
    }

    public function rejectAward(int $awardId, string $actorEmail): bool
    {
        $st = $this->pdo->prepare("UPDATE point_awards SET status = 'Rejected', second_reviewer_email = :a, decided_at = :d WHERE id = :id AND status = 'Needs Second Approval'");
        $st->execute([':a' => $actorEmail, ':d' => gmdate('Y-m-d H:i:s'), ':id' => $awardId]);
        if ($st->rowCount() > 0) $this->audit($actorEmail, 'goodies.reject', '#' . $awardId, 'Award rejected');
        return $st->rowCount() > 0;
    }

    /** Take points back (a bad award, a code-of-conduct breach). Only ever negative; it is a new ledger row. */
    public function reverse(string $memberId, int $points, string $reason, string $actorEmail): array
    {
        if ($points <= 0) return ['ok' => false, 'error' => 'Enter a positive number of points to take back.'];
        if (trim($reason) === '') return ['ok' => false, 'error' => 'A reason is required.'];
        $st = $this->pdo->prepare("INSERT INTO points_ledger (member_id, points, entry_type, reason, actor_email) VALUES (:m, :p, 'reversal', :r, :a)");
        $st->execute([':m' => $memberId, ':p' => -$points, ':r' => 'Reversal: ' . mb_substr(trim($reason), 0, 230), ':a' => $actorEmail]);
        $this->audit($actorEmail, 'goodies.reverse', $memberId, '-' . $points . ' pts: ' . mb_substr(trim($reason), 0, 200));
        return ['ok' => true];
    }

    private function writeAwardLedger(int $awardId, string $memberId, int $points, string $label, string $actorEmail): void
    {
        $st = $this->pdo->prepare("INSERT INTO points_ledger (member_id, points, entry_type, award_id, reason, actor_email) VALUES (:m, :p, 'award', :aw, :r, :a)");
        $st->execute([':m' => $memberId, ':p' => $points, ':aw' => $awardId, ':r' => mb_substr('Award: ' . $label, 0, 255), ':a' => $actorEmail]);
    }

    /** One automatic award and, when it needs no second reviewer, its ledger row. */
    public function insertSourceAward(string $memberId, array $type, int $points, string $tier, string $sourceRef, string $label, string $actorEmail, bool $autoApprove = false, string $evidence = '', string $noteOverride = ''): bool
    {
        $needsSecond = $points >= self::SECOND_APPROVAL_AT && !$autoApprove;
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare(
                'INSERT INTO point_awards (member_id, activity_type_id, source_ref, points, tier, evidence_url, note, status, created_by_email, first_reviewer_email, decided_at)
                 VALUES (:m, :t, :r, :p, :tier, :e, :n, :s, :a, :a2, :d)'
            );
            $st->execute([
                ':m' => $memberId, ':t' => (int) $type['id'], ':r' => $sourceRef, ':p' => $points, ':tier' => $tier,
                ':e' => $evidence !== '' ? $evidence : null,
                ':n' => mb_substr($noteOverride !== '' ? $noteOverride : ltrim($label, ' '), 0, 500), ':s' => $needsSecond ? 'Needs Second Approval' : 'Approved',
                ':a' => $actorEmail, ':a2' => $actorEmail, ':d' => $needsSecond ? null : gmdate('Y-m-d H:i:s'),
            ]);
            if (!$needsSecond) {
                $this->writeAwardLedger((int) $this->pdo->lastInsertId(), $memberId, $points, $type['name'] . $label, $actorEmail);
            }
            $this->pdo->commit();
            return true;
        } catch (PDOException $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if (($e->errorInfo[1] ?? 0) === 1062) return false;   // already awarded (another run got there first)
            throw $e;
        }
    }

    // ---- Support -------------------------------------------------------------------------------

    /** Written to the same audit log as the rest of Engage (AuditLog::activity). Never breaks the action itself. */
    private function audit(string $actorEmail, string $action, string $target, string $detail): void
    {
        try {
            AuditLog::activity($action, $target, mb_substr($detail, 0, 500), $actorEmail);
        } catch (Throwable $e) {
            $this->log('audit failed: ' . $e->getMessage());
        }
    }

    private function log(string $message): void
    {
        app_log('PointsModel: ' . $message);
    }
}
