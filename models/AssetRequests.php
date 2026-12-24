<?php
/**
 * DCW Engage - gadget borrow requests: a member asks, staff decide, stale requests expire.
 * Part of AssetModel, moved out unchanged (#391). It uses AssetModel's $pdo and private helpers.
 */
trait AssetRequests
{
    // ======================================================================================================
    // Phase 2: borrow requests
    // ======================================================================================================
    //
    // A signed-in member asks for ONE available public gadget. The gadget becomes Reserved at once, so nobody else
    // can ask for it. Staff approve, reject or ask for more information; an approved request is turned into a loan
    // by recording the handover (issue() with request_id). A member can have only one open request
    // (asset_requests.open_member_id is unique). Lock order is always gadget row first, then request row.

    public const REQUEST_OPEN          = ['Pending', 'Needs info', 'Approved'];
    public const APPROVED_HANDOVER_DAYS = 30;   // an approved request with no handover after this long expires
    public const INFO_REPLY_DAYS        = 14;   // a "needs info" request with no reply after this long expires
    public const MAX_LOAN_MONTHS        = 12;

    /** Gadgets a member could ask for: public and in stock. Carries the id (member pages only). */
    public function borrowable(): array
    {
        $rows = $this->pdo->query("SELECT id, tag, type, make_model, acquired_on, status, images_json FROM assets
                                    WHERE visibility = 'public' AND status = 'In stock' ORDER BY type, tag")->fetchAll(PDO::FETCH_ASSOC);
        return array_map(function ($r) { $p = $this->publicRow($r); $p['id'] = (int) $r['id']; return $p; }, $rows);
    }

    public function borrowableByTag(string $tag): ?array
    {
        foreach ($this->borrowable() as $g) if ($g['tag'] === $tag) return $g;
        return null;
    }

    private function newTracking(string $prefix): string
    {
        $chars = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $id = $prefix . '-';
        for ($i = 0; $i < 8; $i++) $id .= $chars[random_int(0, strlen($chars) - 1)];
        return $id;
    }

    public function getRequest(int $id): ?array
    {
        $st = $this->pdo->prepare('SELECT r.*, a.tag, a.make_model, a.type, a.status AS asset_status FROM asset_requests r JOIN assets a ON a.id = r.asset_id WHERE r.id = :id');
        $st->execute([':id' => $id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if ($r) $r['member_name'] = $this->memberNames([$r['member_id']])[$r['member_id']] ?? '';
        return $r ?: null;
    }

    /** One of a member's own requests, by tracking ID. Never another member's. */
    public function requestForMember(string $tracking, string $memberId): ?array
    {
        $st = $this->pdo->prepare('SELECT id FROM asset_requests WHERE tracking_id = :t AND member_id = :m');
        $st->execute([':t' => $tracking, ':m' => strtoupper(trim($memberId))]);
        $id = $st->fetchColumn();
        return $id ? $this->getRequest((int) $id) : null;
    }

    public function requestsForMember(string $memberId): array
    {
        $st = $this->pdo->prepare('SELECT r.*, a.tag, a.make_model, a.type FROM asset_requests r JOIN assets a ON a.id = r.asset_id WHERE r.member_id = :m ORDER BY r.id DESC');
        $st->execute([':m' => strtoupper(trim($memberId))]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) unset($r['decided_by']);   // staff identity is for staff only
        unset($r);
        return $rows;
    }

    /** The approved request a Reserved gadget is waiting on, with the member's name, or null. */
    public function requestForAsset(int $assetId): ?array
    {
        $st = $this->pdo->prepare("SELECT id FROM asset_requests WHERE asset_id = :a AND status IN ('Pending','Needs info','Approved') ORDER BY id DESC LIMIT 1");
        $st->execute([':a' => $assetId]);
        $id = $st->fetchColumn();
        return $id ? $this->getRequest((int) $id) : null;
    }

    /** The conversation on a request. For a member ($forMember) the reviewer's name or email is removed. */
    public function requestMessages(int $requestId, bool $forMember = false): array
    {
        $st = $this->pdo->prepare('SELECT sender, author, body, created_at FROM asset_request_messages WHERE request_id = :r ORDER BY id');
        $st->execute([':r' => $requestId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if ($forMember) foreach ($rows as &$r) unset($r['author']);
        unset($r);
        return $rows;
    }

    /** Staff list. $filter 'open' (default) or 'all'. */
    public function requestsList(string $filter = 'open'): array
    {
        $sql = 'SELECT r.*, a.tag, a.make_model, a.type FROM asset_requests r JOIN assets a ON a.id = r.asset_id'
             . ($filter === 'all' ? '' : " WHERE r.status IN ('Pending','Needs info','Approved')")
             . " ORDER BY (r.status = 'Pending') DESC, r.id DESC LIMIT 300";
        $rows = $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $names = $this->memberNames(array_column($rows, 'member_id'));
        foreach ($rows as &$r) $r['member_name'] = $names[$r['member_id']] ?? '';
        unset($r);
        return $rows;
    }

    /** Requests waiting for a first decision (staff badge). */
    public function pendingRequestCount(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM asset_requests WHERE status = 'Pending'")->fetchColumn();
    }

    /**
     * A member asks to borrow a gadget. Everything is checked here, never taken from the browser.
     * $in: purpose, needed_from, expected_return (Y-m-d).
     * @return array{ok:bool, error?:string, tracking_id?:string}
     */
    public function createRequest(string $memberId, int $assetId, array $in): array
    {
        $mid = strtoupper(trim($memberId));
        $purpose = trim((string) ($in['purpose'] ?? ''));
        if ($purpose === '' || mb_strlen($purpose) > 1000) return ['ok' => false, 'error' => 'Say what you will use the gadget for (up to 1000 characters).'];

        $today = $this->today();
        $from = trim((string) ($in['needed_from'] ?? ''));
        $to   = trim((string) ($in['expected_return'] ?? ''));
        $df = DateTimeImmutable::createFromFormat('!Y-m-d', $from);
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $to);
        if (!$df || $df->format('Y-m-d') !== $from || $from < $today) return ['ok' => false, 'error' => 'Choose the date you need it from (today or later).'];
        if (!$dt || $dt->format('Y-m-d') !== $to || $to <= $from) return ['ok' => false, 'error' => 'Choose a return date after the date you need it.'];
        if ($to > $df->modify('+' . self::MAX_LOAN_MONTHS . ' months')->format('Y-m-d')) {
            return ['ok' => false, 'error' => 'A loan can be at most ' . self::MAX_LOAN_MONTHS . ' months. It can be renewed later.'];
        }

        $el = $this->memberEligibility($mid);
        if ($el['struck']) return ['ok' => false, 'error' => 'Gadgets cannot be requested from this account right now. Please talk to DCW Support.'];
        if ($el['defaulted']) return ['ok' => false, 'error' => 'You cannot request a gadget while an earlier gadget is in default. Please write to DCW Support using Talk to DCW Support and explain what happened.'];
        if ($el['holds']) return ['ok' => false, 'error' => 'You already hold a gadget. One gadget at a time.'];
        if ($el['basis'] === null) return ['ok' => false, 'error' => 'You do not meet a borrowing rule yet. ' . implode(' ', $el['reasons'])];

        for ($try = 0; $try < 5; $try++) {
            $tracking = $this->newTracking('AR');
            $this->pdo->beginTransaction();
            try {
                $st = $this->pdo->prepare('SELECT * FROM assets WHERE id = :id FOR UPDATE');
                $st->execute([':id' => $assetId]);
                $a = $st->fetch(PDO::FETCH_ASSOC);
                if (!$a || $a['visibility'] !== 'public' || $a['status'] !== 'In stock') {
                    $this->pdo->rollBack();
                    return ['ok' => false, 'error' => 'Sorry, this gadget is no longer available.'];
                }
                $this->pdo->prepare(
                    "INSERT INTO asset_requests (tracking_id, asset_id, member_id, purpose, needed_from, expected_return, eligibility_basis, status, open_member_id)
                     VALUES (:t, :a, :m, :p, :f, :r, :b, 'Pending', :m2)"
                )->execute([':t' => $tracking, ':a' => $assetId, ':m' => $mid, ':p' => $purpose, ':f' => $from, ':r' => $to, ':b' => $el['basis'], ':m2' => $mid]);
                $this->pdo->prepare("UPDATE assets SET status = 'Reserved' WHERE id = :id")->execute([':id' => $assetId]);
                $this->event($assetId, null, 'requested', $tracking . ' by ' . $mid . ' (' . $el['basis'] . ')', $mid);
                $this->pdo->commit();
                return ['ok' => true, 'tracking_id' => $tracking];
            } catch (PDOException $e) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                if (($e->errorInfo[1] ?? 0) === 1062) {
                    if (str_contains((string) ($e->errorInfo[2] ?? ''), 'open_member')) return ['ok' => false, 'error' => 'You already have an open request. Cancel it first if you want to ask for a different gadget.'];
                    continue;   // tracking ID clash: try another
                }
                $this->log('createRequest failed: ' . $e->getMessage());
                return ['ok' => false, 'error' => 'Could not save your request. Please try again.'];
            }
        }
        return ['ok' => false, 'error' => 'Could not save your request. Please try again.'];
    }

    /**
     * Close an open request and free the gadget. $to: Cancelled, Rejected or Expired. $onlyMember limits it to that
     * member's own request (null for staff and the daily job). Returns ['ok', 'error'?, 'request'?].
     */
    private function closeRequest(int $reqId, string $to, ?string $onlyMember, ?string $decidedBy, string $note, string $actor): array
    {
        $st = $this->pdo->prepare('SELECT asset_id FROM asset_requests WHERE id = :id');
        $st->execute([':id' => $reqId]);
        $assetId = (int) $st->fetchColumn();
        if ($assetId < 1) return ['ok' => false, 'error' => 'That request no longer exists.'];

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM assets WHERE id = :id FOR UPDATE')->execute([':id' => $assetId]);
            $st = $this->pdo->prepare('SELECT * FROM asset_requests WHERE id = :id FOR UPDATE');
            $st->execute([':id' => $reqId]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r || !in_array($r['status'], self::REQUEST_OPEN, true)) { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'That request is already closed.']; }
            if ($onlyMember !== null && strtoupper((string) $r['member_id']) !== strtoupper($onlyMember)) { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'That request is not yours.']; }

            $this->pdo->prepare('UPDATE asset_requests SET status = :s, open_member_id = NULL, decided_by = :by, decided_at = :at, decision_note = :n WHERE id = :id')
                ->execute([':s' => $to, ':by' => $decidedBy, ':at' => gmdate('Y-m-d H:i:s'), ':n' => $note !== '' ? mb_substr($note, 0, 1000) : null, ':id' => $reqId]);
            $this->pdo->prepare("UPDATE assets SET status = 'In stock' WHERE id = :id AND status = 'Reserved'")->execute([':id' => $assetId]);
            $this->event($assetId, null, 'request_' . strtolower($to), $r['tracking_id'] . ($note !== '' ? ': ' . mb_substr($note, 0, 200) : ''), $actor);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('closeRequest failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not update the request.'];
        }
        return ['ok' => true, 'request' => $r];
    }

    /** The member withdraws their own open request. */
    public function cancelRequest(int $reqId, string $memberId): array
    {
        $mid = strtoupper(trim($memberId));
        return $this->closeRequest($reqId, 'Cancelled', $mid, null, '', $mid);
    }

    /** The member answers a "needs info" question. The request goes back to Pending. */
    public function memberReply(int $reqId, string $memberId, string $body): array
    {
        $mid = strtoupper(trim($memberId));
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 1000) return ['ok' => false, 'error' => 'Write your answer (up to 1000 characters).'];
        $st = $this->pdo->prepare("UPDATE asset_requests SET status = 'Pending' WHERE id = :id AND member_id = :m AND status = 'Needs info'");
        $st->execute([':id' => $reqId, ':m' => $mid]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'This request is not waiting for an answer from you.'];
        $this->pdo->prepare("INSERT INTO asset_request_messages (request_id, sender, author, body) VALUES (:r, 'member', :a, :b)")->execute([':r' => $reqId, ':a' => $mid, ':b' => $body]);
        return ['ok' => true];
    }

    /**
     * Staff decide on a request: 'approve', 'reject' (note required) or 'info' (note = the question, required).
     * Nobody decides their own request. The member is emailed (the email never contains the note; they read it signed in).
     * Approving checks the borrowing rules again; $override lets staff approve anyway.
     */
    public function staffDecide(int $reqId, string $decision, string $note, string $actor, bool $override = false): array
    {
        $req = $this->getRequest($reqId);
        if (!$req) return ['ok' => false, 'error' => 'That request no longer exists.'];
        if (!in_array($req['status'], ['Pending', 'Needs info'], true)) return ['ok' => false, 'error' => 'That request is already ' . strtolower($req['status']) . '.'];
        $note = trim($note);

        $st = $this->pdo->prepare('SELECT 1 FROM members WHERE member_id = :m AND LOWER(email) = :e LIMIT 1');
        $st->execute([':m' => $req['member_id'], ':e' => strtolower(trim($actor))]);
        if ($st->fetchColumn() !== false) return ['ok' => false, 'error' => 'You cannot decide your own request. Ask another reviewer.'];

        $mid = (string) $req['member_id'];
        if ($decision === 'approve') {
            $el = $this->memberEligibility($mid);
            if ($el['struck']) return ['ok' => false, 'error' => 'This member is struck off, so the request cannot be approved.'];
            if ($el['defaulted']) return ['ok' => false, 'error' => 'This member has a gadget in default, so the request cannot be approved.'];
            if ($el['basis'] === null && !$override) return ['ok' => false, 'error' => 'This member no longer meets a borrowing rule. Tick "Approve anyway" if you are sure.'];
            $u = $this->pdo->prepare("UPDATE asset_requests SET status = 'Approved', decided_by = :by, decided_at = :at, decision_note = :n WHERE id = :id AND status IN ('Pending','Needs info')");
            $u->execute([':by' => $actor, ':at' => gmdate('Y-m-d H:i:s'), ':n' => $note !== '' ? mb_substr($note, 0, 1000) : null, ':id' => $reqId]);
            if ($u->rowCount() !== 1) return ['ok' => false, 'error' => 'That request was just decided by someone else.'];
            $this->event((int) $req['asset_id'], null, 'request_approved', $req['tracking_id'], $actor);
            $kind = 'approved';
        } elseif ($decision === 'reject') {
            if ($note === '') return ['ok' => false, 'error' => 'Give a reason. The member reads it.'];
            $r = $this->closeRequest($reqId, 'Rejected', null, $actor, $note, $actor);
            if (!$r['ok']) return $r;
            $kind = 'rejected';
        } elseif ($decision === 'info') {
            if ($note === '' || mb_strlen($note) > 1000) return ['ok' => false, 'error' => 'Write the question for the member (up to 1000 characters).'];
            $u = $this->pdo->prepare("UPDATE asset_requests SET status = 'Needs info' WHERE id = :id AND status IN ('Pending','Needs info')");
            $u->execute([':id' => $reqId]);
            if ($u->rowCount() < 1) $this->pdo->prepare("UPDATE asset_requests SET updated_at = :n WHERE id = :id")->execute([':n' => gmdate('Y-m-d H:i:s'), ':id' => $reqId]);
            $this->pdo->prepare("INSERT INTO asset_request_messages (request_id, sender, author, body) VALUES (:r, 'reviewer', :a, :b)")->execute([':r' => $reqId, ':a' => $actor, ':b' => $note]);
            $this->event((int) $req['asset_id'], null, 'request_info', $req['tracking_id'], $actor);
            $kind = 'info';
        } else {
            return ['ok' => false, 'error' => 'Unknown decision.'];
        }
        $this->audit($actor, 'assets.request_' . $kind, (string) $req['tracking_id'], $mid);
        $emailed = $this->mailMember($mid, 'sendAssetRequestUpdate', [(string) $req['tracking_id'], $kind]);
        return ['ok' => true, 'emailed' => $emailed];
    }

    /** Daily job: free gadgets held for requests that went nowhere. Emails the member. Returns how many were closed. */
    public function expireStale(): int
    {
        $n = 0;
        $rows = $this->pdo->query(
            "SELECT id, member_id, tracking_id FROM asset_requests
              WHERE (status = 'Approved'   AND decided_at < (UTC_TIMESTAMP() - INTERVAL " . self::APPROVED_HANDOVER_DAYS . " DAY))
                 OR (status = 'Needs info' AND updated_at < (UTC_TIMESTAMP() - INTERVAL " . self::INFO_REPLY_DAYS . " DAY))"
        )->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $c = $this->closeRequest((int) $r['id'], 'Expired', null, null, 'No reply or handover in time', 'system');
            if ($c['ok']) { $n++; $this->mailMember((string) $r['member_id'], 'sendAssetRequestUpdate', [(string) $r['tracking_id'], 'expired']); }
        }
        return $n;
    }
}
