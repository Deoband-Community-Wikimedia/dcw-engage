<?php
/**
 * DCW Engage - the recall chat: thread, unread counts, notices, staff escalations and retention.
 * Part of AssetModel, moved out unchanged (#391). It uses AssetModel's $pdo and private helpers.
 */
trait AssetRecallChat
{
    // ======================================================================================================
    // Phase 3c: the recall chat
    // ======================================================================================================
    //
    // One thread per recall, shared by the holder, the current picker (if any) and "the DCW team".
    //   role 'staff'   sees everything, with the staff author and any staff-only notes.
    //   role 'holder'  sees the recall's messages except staff-only notes.
    //   role 'picker'  sees only the messages of THEIR open pickup, and only while that pickup is open and they are not struck off.
    // Members see each other by display name (verified Wikimedia username, else first name). Staff are always "DCW team".
    // A message the DCW team has hidden shows to members as "Removed by the DCW team".

    public const RECALL_MSG_MAX         = 40;   // messages one party (the holder, or the picker) may send per recall
    public const MSG_COOLDOWN_SECONDS   = 15;   // a member waits this long between messages
    public const CHAT_NOTIFY_HOURS      = 6;    // one "new message" email per member per this many hours, until they have read it
    public const CHAT_ANSWER_DAYS       = 3;    // a picker or holder who has not answered after this long is escalated to staff
    public const CHAT_RETENTION_DAYS    = 30;   // chats are deleted this long after the recall closes

    /** An active, recalled loan to a member (with the gadget's tag and name), or null. */
    private function recalledMemberLoan(int $loanId): ?array
    {
        $l = $this->getLoan($loanId);
        return ($l && $l['status'] === 'Active' && $l['recall_requested_at'] !== null && $l['holder_type'] === 'member') ? $l : null;
    }

    /**
     * The messages one viewer may see, oldest first. Each row is a whitelist: id, sender (holder|picker|staff|system),
     * name, body, created_at, mine, hidden. Staff rows also carry author and internal.
     * @param 'staff'|'holder'|'picker' $role   $who = the member's ID for holder and picker
     */
    public function thread(int $loanId, string $role, string $who = ''): array
    {
        $recall = $this->openRecallRow($loanId);
        if (!$recall) return [];
        $sql = 'SELECT id, sender, author, body, is_internal, hidden_at, created_at FROM asset_loan_messages WHERE recall_id = :r';
        $args = [':r' => $recall['id']];
        if ($role === 'holder') {
            $l = $this->getLoan($loanId);
            if (!$l || strtoupper((string) $l['holder_member_id']) !== strtoupper($who)) return [];
            $sql .= ' AND is_internal = 0';
        } elseif ($role === 'picker') {
            $pk = $this->openPickupRow((int) $recall['id']);
            if (!$pk || strtoupper((string) $pk['picker_member_id']) !== strtoupper($who) || $this->isStruck($who)) return [];
            $sql .= ' AND is_internal = 0 AND pickup_id = :p';
            $args[':p'] = $pk['id'];
        } elseif ($role !== 'staff') {
            return [];
        }
        $st = $this->pdo->prepare($sql . ' ORDER BY id');
        $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        $ids = [];
        foreach ($rows as $r) if (in_array($r['sender'], ['member', 'holder', 'picker'], true)) $ids[] = $r['author'];
        $dn = $this->displayNames($ids);

        $out = [];
        foreach ($rows as $r) {
            $s = $r['sender'] === 'member' ? 'holder' : (string) $r['sender'];
            $name = $s === 'staff' ? 'DCW team' : ($s === 'system' ? 'DCW' : ($dn[strtoupper((string) $r['author'])] ?? 'Member'));
            $hidden = $r['hidden_at'] !== null;
            $m = ['id' => (int) $r['id'], 'sender' => $s, 'name' => $name,
                  'body' => ($hidden && $role !== 'staff') ? 'Removed by the DCW team' : (string) $r['body'],
                  'created_at' => (string) $r['created_at'], 'hidden' => $hidden,
                  'mine' => ($role === $s)];
            if ($role === 'staff') { $m['author'] = (string) $r['author']; $m['internal'] = (bool) $r['is_internal']; }
            $out[] = $m;
        }
        return $out;
    }

    /** How many messages from other people this member has not read yet in this loan's open recall. */
    public function unreadCount(int $loanId, string $role, string $memberId): int
    {
        $recall = $this->openRecallRow($loanId);
        if (!$recall) return 0;
        $st = $this->pdo->prepare('SELECT last_read_message_id FROM asset_message_reads WHERE recall_id = :r AND member_id = :m');
        $st->execute([':r' => $recall['id'], ':m' => strtoupper(trim($memberId))]);
        $last = (int) ($st->fetchColumn() ?: 0);
        $n = 0;
        foreach ($this->thread($loanId, $role, $memberId) as $m) {
            if ($m['id'] > $last && !$m['mine'] && $m['sender'] !== 'system') $n++;
        }
        return $n;
    }

    /** Mark everything this member can see as read, and allow the next "new message" email. */
    public function markRead(int $loanId, string $role, string $memberId): void
    {
        $recall = $this->openRecallRow($loanId);
        if (!$recall) return;
        $msgs = $this->thread($loanId, $role, $memberId);
        if (!$msgs) return;
        try {
            $this->pdo->prepare(
                'INSERT INTO asset_message_reads (recall_id, member_id, last_read_message_id, last_notified_at) VALUES (:r, :m, :i, NULL)
                 ON DUPLICATE KEY UPDATE last_read_message_id = GREATEST(last_read_message_id, VALUES(last_read_message_id)), last_notified_at = NULL'
            )->execute([':r' => $recall['id'], ':m' => strtoupper(trim($memberId)), ':i' => max(array_column($msgs, 'id'))]);
        } catch (Throwable $e) {
            $this->log('markRead failed: ' . $e->getMessage());
        }
    }

    /**
     * Write one message. $role 'holder' or 'picker' ($who = Member ID), or 'staff' ($who = the staff email; $internal = a
     * note only staff can read). Members: 1000 characters, RECALL_MSG_MAX per recall each, MSG_COOLDOWN_SECONDS apart.
     * The other members are emailed a generic notice (no text, no name), at most one per CHAT_NOTIFY_HOURS while unread.
     * @return array{ok:bool, error?:string, emailed?:bool}
     */
    public function postMessage(int $loanId, string $role, string $who, string $body, bool $internal = false): array
    {
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 1000) return ['ok' => false, 'error' => 'Write your message (up to 1000 characters).'];
        $l = $this->recalledMemberLoan($loanId);
        $recall = $l ? $this->openRecallRow($loanId) : null;
        if (!$l || !$recall) return ['ok' => false, 'error' => 'This gadget has not been recalled.'];
        $pk = $this->openPickupRow((int) $recall['id']);
        $who = $role === 'staff' ? $who : strtoupper(trim($who));

        $pickupId = null;
        if ($role === 'holder') {
            if (strtoupper((string) $l['holder_member_id']) !== $who) return ['ok' => false, 'error' => 'This gadget has not been recalled.'];
            $pickupId = $pk ? (int) $pk['id'] : null;
        } elseif ($role === 'picker') {
            if (!$pk || strtoupper((string) $pk['picker_member_id']) !== $who || $this->isStruck($who)) return ['ok' => false, 'error' => 'You do not have a pickup for this gadget.'];
            $pickupId = (int) $pk['id'];
        } elseif ($role === 'staff') {
            $pickupId = ($pk && !$internal) ? (int) $pk['id'] : null;
        } else {
            return ['ok' => false, 'error' => 'Not allowed.'];
        }

        if ($role !== 'staff') {
            $senders = $role === 'holder' ? ['holder', 'member'] : ['picker'];
            $in = implode(',', array_fill(0, count($senders), '?'));
            $st = $this->pdo->prepare("SELECT COUNT(*) AS n, TIMESTAMPDIFF(SECOND, MAX(created_at), CURRENT_TIMESTAMP) AS ago FROM asset_loan_messages WHERE recall_id = ? AND sender IN ($in)");
            $st->execute(array_merge([(int) $recall['id']], $senders));
            $c = $st->fetch(PDO::FETCH_ASSOC);
            if ((int) $c['n'] >= self::RECALL_MSG_MAX) return ['ok' => false, 'error' => 'You have sent a lot of messages already. Please talk to DCW Support.'];
            if ($c['ago'] !== null && (int) $c['ago'] < self::MSG_COOLDOWN_SECONDS) return ['ok' => false, 'error' => 'Please wait a moment before sending another message.'];
        }

        $this->pdo->prepare('INSERT INTO asset_loan_messages (loan_id, recall_id, pickup_id, sender, author, body, is_internal) VALUES (:l, :r, :p, :s, :a, :b, :i)')
            ->execute([':l' => $loanId, ':r' => $recall['id'], ':p' => $pickupId, ':s' => $role, ':a' => $who, ':b' => $body, ':i' => $internal ? 1 : 0]);
        $this->event((int) $l['asset_id'], $loanId,
            $role === 'staff' ? ($internal ? 'recall_note' : 'recall_reply') : 'recall_message',
            $role === 'holder' ? 'The holder wrote' : ($role === 'picker' ? 'The picker wrote' : ($internal ? 'Staff note' : 'Staff replied')),
            $role === 'staff' ? $who : $who);
        if ($role !== 'staff') $this->markRead($loanId, $role, $who);

        $emailed = false;
        if (!$internal) $emailed = $this->notifyThread($recall, $l, $pk, $role);
        return ['ok' => true, 'emailed' => $emailed];
    }

    /** Old name, still used by the member page: the sender is the holder, or the picker of this loan. */
    public function memberRecallMessage(int $loanId, string $memberId, string $body): array
    {
        $mid = strtoupper(trim($memberId));
        $l = $this->getLoan($loanId);
        $role = ($l && strtoupper((string) $l['holder_member_id']) === $mid) ? 'holder' : 'picker';
        return $this->postMessage($loanId, $role, $mid, $body);
    }

    /** Staff reply in the shared thread. */
    public function staffRecallMessage(int $loanId, string $body, string $actor): array
    {
        return $this->postMessage($loanId, 'staff', $actor, $body, false);
    }

    /** A note only staff can read. */
    public function staffRecallNote(int $loanId, string $body, string $actor): array
    {
        return $this->postMessage($loanId, 'staff', $actor, $body, true);
    }

    /** Staff hide one message from the members (they see "Removed by the DCW team"). Staff still see it. */
    public function hideMessage(int $messageId, string $actor): array
    {
        $st = $this->pdo->prepare('UPDATE asset_loan_messages SET hidden_at = :n, hidden_by = :by WHERE id = :id AND hidden_at IS NULL');
        $st->execute([':n' => gmdate('Y-m-d H:i:s'), ':by' => $actor, ':id' => $messageId]);
        if ($st->rowCount() !== 1) return ['ok' => false, 'error' => 'That message is already hidden or no longer exists.'];
        $this->audit($actor, 'assets.message_hidden', '#' . $messageId, '');
        return ['ok' => true];
    }

    /**
     * A generic "you have a new message" email to the holder and the picker (never the sender). One per member per
     * CHAT_NOTIFY_HOURS while they have not read it. The slot is claimed first and given back if the email fails.
     * $skip: roles not to notify ('holder', 'picker'). Returns true when at least one was sent.
     */
    private function notifyThread(array $recall, array $loan, ?array $pk, string $fromRole, array $skip = []): bool
    {
        $targets = [];
        if ($fromRole !== 'holder' && !in_array('holder', $skip, true)) $targets[] = strtoupper((string) $loan['holder_member_id']);
        if ($pk && $fromRole !== 'picker' && !in_array('picker', $skip, true) && in_array($pk['status'], ['Assigned', 'Accepted', 'Collected'], true)) {
            $targets[] = strtoupper((string) $pk['picker_member_id']);
        }
        $any = false;
        foreach ($targets as $mid) {
            try {
                $this->pdo->prepare('INSERT IGNORE INTO asset_message_reads (recall_id, member_id) VALUES (:r, :m)')->execute([':r' => $recall['id'], ':m' => $mid]);
                $c = $this->pdo->prepare('UPDATE asset_message_reads SET last_notified_at = :n
                                           WHERE recall_id = :r AND member_id = :m AND (last_notified_at IS NULL OR last_notified_at < :cut)');
                $c->execute([':n' => gmdate('Y-m-d H:i:s'), ':r' => $recall['id'], ':m' => $mid, ':cut' => gmdate('Y-m-d H:i:s', time() - self::CHAT_NOTIFY_HOURS * 3600)]);
                if ($c->rowCount() !== 1) continue;
                if ($this->mailMember($mid, 'sendAssetChatNotice', [(string) $loan['tag']])) { $any = true; continue; }
                $this->pdo->prepare('UPDATE asset_message_reads SET last_notified_at = NULL WHERE recall_id = :r AND member_id = :m')->execute([':r' => $recall['id'], ':m' => $mid]);
            } catch (Throwable $e) {
                $this->log('notifyThread failed: ' . $e->getMessage());
            }
        }
        return $any;
    }

    /** A line written by the system into a pickup's thread (for example "Pickup arranged"). */
    private function systemMessage(int $loanId, int $recallId, ?int $pickupId, string $body): void
    {
        $this->pdo->prepare("INSERT INTO asset_loan_messages (loan_id, recall_id, pickup_id, sender, author, body) VALUES (:l, :r, :p, 'system', 'system', :b)")
            ->execute([':l' => $loanId, ':r' => $recallId, ':p' => $pickupId, ':b' => mb_substr($body, 0, 1000)]);
    }

    /** Recalled loans where the holder or picker wrote last and staff have not replied. For the staff badge. */
    public function recallRepliesWaitingCount(): int
    {
        return (int) $this->pdo->query(
            "SELECT COUNT(*) FROM asset_recalls r JOIN asset_loans l ON l.id = r.loan_id
              WHERE r.status = 'Open' AND l.status = 'Active'
                AND (SELECT m.sender FROM asset_loan_messages m WHERE m.recall_id = r.id AND m.is_internal = 0 AND m.sender <> 'system' ORDER BY m.id DESC LIMIT 1)
                    IN ('member','holder','picker')"
        )->fetchColumn();
    }

    /**
     * Things the member dashboard should flag, as plain data (the page words them):
     * ['kind' => 'unread'|'respond', 'tag', 'make_model', 'count'?]. 'respond' = a pickup waiting for their answer.
     */
    public function memberChatAlerts(string $memberId): array
    {
        $mid = strtoupper(trim($memberId));
        $out = [];
        try {
            foreach ($this->loansForMember($mid) as $l) {
                if ($l['status'] !== 'Active' || $l['recall_requested_at'] === null) continue;
                $n = $this->unreadCount((int) $l['id'], 'holder', $mid);
                if ($n > 0) $out[] = ['kind' => 'unread', 'tag' => $l['tag'], 'make_model' => $l['make_model'], 'count' => $n];
            }
            foreach ($this->pickupsForPicker($mid) as $p) {
                if ($p['pickup_status'] === 'Assigned') $out[] = ['kind' => 'respond', 'tag' => $p['tag'], 'make_model' => $p['make_model']];
                if ($p['unread'] > 0) $out[] = ['kind' => 'unread', 'tag' => $p['tag'], 'make_model' => $p['make_model'], 'count' => $p['unread']];
            }
        } catch (Throwable $e) {
            $this->log('memberChatAlerts failed: ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * Daily: things staff should chase, each alerted once. A picker who has not answered after CHAT_ANSWER_DAYS, a holder who
     * has not replied to a recall after CHAT_ANSWER_DAYS (while they still have the gadget), and a pickup nobody has collected
     * by the day after the due date. @return list<array{tag:string, gadget:string, issue:string}>
     */
    public function chatEscalations(): array
    {
        $out = [];
        $cut = gmdate('Y-m-d H:i:s', time() - self::CHAT_ANSWER_DAYS * 86400);
        $yesterday = (new DateTimeImmutable($this->today()))->modify('-1 day')->format('Y-m-d');
        try {
            $st = $this->pdo->prepare("SELECT p.id, p.loan_id, a.tag, a.make_model FROM asset_pickups p
                                         JOIN asset_loans l ON l.id = p.loan_id JOIN assets a ON a.id = l.asset_id
                                        WHERE p.status = 'Assigned' AND p.open_recall_id IS NOT NULL AND p.assigned_at < :c");
            $st->execute([':c' => $cut]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ($this->claimOnce((int) $r['loan_id'], 'pickup_unanswered', (string) $r['id'])) {
                    $out[] = ['tag' => $r['tag'], 'gadget' => $r['make_model'], 'issue' => 'The collector has not answered the pickup request'];
                }
            }
            $st = $this->pdo->prepare("SELECT r.id, r.loan_id, a.tag, a.make_model FROM asset_recalls r
                                         JOIN asset_loans l ON l.id = r.loan_id JOIN assets a ON a.id = l.asset_id
                                        WHERE r.status = 'Open' AND l.status = 'Active' AND l.holder_type = 'member' AND l.custodian_member_id IS NULL AND r.requested_at < :c
                                          AND NOT EXISTS (SELECT 1 FROM asset_loan_messages m WHERE m.recall_id = r.id AND m.sender IN ('holder','member'))");
            $st->execute([':c' => $cut]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ($this->claimOnce((int) $r['loan_id'], 'holder_unanswered', (string) $r['id'])) {
                    $out[] = ['tag' => $r['tag'], 'gadget' => $r['make_model'], 'issue' => 'The holder has not replied to the recall'];
                }
            }
            $st = $this->pdo->prepare("SELECT r.id, r.loan_id, a.tag, a.make_model FROM asset_pickups p
                                         JOIN asset_recalls r ON r.id = p.recall_id JOIN asset_loans l ON l.id = r.loan_id JOIN assets a ON a.id = l.asset_id
                                        WHERE p.open_recall_id IS NOT NULL AND p.status IN ('Assigned','Accepted') AND l.status = 'Active' AND r.due_on <= :y");
            $st->execute([':y' => $yesterday]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if ($this->claimOnce((int) $r['loan_id'], 'pickup_uncollected', (string) $r['id'])) {
                    $out[] = ['tag' => $r['tag'], 'gadget' => $r['make_model'], 'issue' => 'Nobody has collected the gadget by the due date'];
                }
            }
        } catch (Throwable $e) {
            $this->log('chatEscalations failed: ' . $e->getMessage());
        }
        return $out;
    }

    /**
     * Daily: delete the chat, the read state and the pickup notes of recalls that closed CHAT_RETENTION_DAYS ago, and blank
     * the free text kept in asset_events for them. The recall, the pickup and the events stay as metadata. @return int recalls purged
     */
    public function purgeChats(): int
    {
        $n = 0;
        try {
            $st = $this->pdo->prepare("SELECT id, loan_id FROM asset_recalls
                                        WHERE status IN ('Completed','Cancelled') AND closed_at IS NOT NULL AND closed_at < :c AND purged_at IS NULL LIMIT 500");
            $st->execute([':c' => gmdate('Y-m-d H:i:s', time() - self::CHAT_RETENTION_DAYS * 86400)]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $this->pdo->beginTransaction();
                try {
                    $this->pdo->prepare('DELETE FROM asset_loan_messages WHERE recall_id = :r')->execute([':r' => $r['id']]);
                    $this->pdo->prepare('DELETE FROM asset_message_reads WHERE recall_id = :r')->execute([':r' => $r['id']]);
                    $this->pdo->prepare("UPDATE asset_pickups SET note = '', decline_note = NULL WHERE recall_id = :r")->execute([':r' => $r['id']]);
                    $this->pdo->prepare("UPDATE asset_loans SET pickup_note = NULL, handover_proposal = NULL WHERE id = :l AND status = 'Returned'")->execute([':l' => $r['loan_id']]);
                    $this->pdo->prepare("UPDATE asset_events SET detail = '' WHERE loan_id = :l AND event IN ('pickup_assigned','recall_message','recall_reply','recall_note')")->execute([':l' => $r['loan_id']]);
                    $this->pdo->prepare('UPDATE asset_recalls SET purged_at = :n WHERE id = :r')->execute([':n' => gmdate('Y-m-d H:i:s'), ':r' => $r['id']]);
                    $this->pdo->commit();
                    $n++;
                } catch (Throwable $e) {
                    if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                    $this->log('purgeChats recall ' . $r['id'] . ' failed: ' . $e->getMessage());
                }
            }
        } catch (Throwable $e) {
            $this->log('purgeChats failed: ' . $e->getMessage());
        }
        return $n;
    }
}
