<?php
/**
 * DCW Engage - pickups: another member collects a recalled gadget for DCW.
 * Part of AssetModel, moved out unchanged (#391). It uses AssetModel's $pdo and private helpers.
 */
trait AssetPickups
{
    // ---- Pickups -----------------------------------------------------------------------------------
    //
    // Staff ask another member to collect a recalled gadget. The picker accepts or declines, collects it (confirming the
    // condition), and DCW then records the return with receive(). Nobody's email address is shared: everything
    // is arranged in the recall chat. Only the picker's "collected" moves custody.

    /** Why a member cannot be a picker, or null when they can. */
    private function pickerProblem(string $pid): ?string
    {
        $st = $this->pdo->prepare("SELECT 1 FROM members WHERE member_id = :m AND status = 'active' AND expires_at > :n LIMIT 1");
        $st->execute([':m' => $pid, ':n' => gmdate('Y-m-d H:i:s')]);
        if ($st->fetchColumn() === false) return 'That member does not have an active membership.';
        $st = $this->pdo->prepare("SELECT 1 FROM member_profile WHERE member_id = :m AND username_verified_at IS NOT NULL AND wikimedia_username <> '' LIMIT 1");
        $st->execute([':m' => $pid]);
        if ($st->fetchColumn() === false) return 'That member has no verified Wikimedia username yet.';
        if ($this->isDefaulted($pid)) return 'That member has a gadget in default and cannot be asked.';
        return null;
    }

    /**
     * Staff ask a member to collect a recalled gadget. $note = when and where. Reassigning closes the earlier pickup
     * (that picker is told and loses access) and starts a new thread for the new picker. $override: allow a picker who is already
     * collecting another gadget. @return array{ok:bool, error?:string, emailed?:bool}
     */
    public function assignPickup(int $loanId, string $pickerId, string $note, string $actor, bool $override = false): array
    {
        $pid = strtoupper(trim($pickerId));
        $note = trim($note);
        if (!MemberMessageModel::isMemberId($pid)) return ['ok' => false, 'error' => 'Enter the Member ID of the person who will collect it.'];
        if ($note === '' || mb_strlen($note) > 300) return ['ok' => false, 'error' => 'Say when and where (up to 300 characters).'];
        $l0 = $this->recalledMemberLoan($loanId);
        if (!$l0) return ['ok' => false, 'error' => 'There is no recalled loan to a member here.'];
        if ($pid === strtoupper((string) $l0['holder_member_id'])) return ['ok' => false, 'error' => 'The holder cannot collect their own gadget.'];
        if (!empty($l0['custodian_member_id'])) return ['ok' => false, 'error' => 'A picker has already collected it. Reverse the collection first.'];

        $picker = (new MemberMessageModel())->recipientFor($pid);
        if (!$picker) return ['ok' => false, 'error' => 'No member has that Member ID.'];
        if ($this->isStruck($pid)) return ['ok' => false, 'error' => 'That member is struck off and cannot be asked.'];
        if ($why = $this->pickerProblem($pid)) return ['ok' => false, 'error' => $why];
        if (!$override) {
            $st = $this->pdo->prepare('SELECT COUNT(*) FROM asset_pickups WHERE picker_member_id = :p AND open_recall_id IS NOT NULL AND loan_id <> :l');
            $st->execute([':p' => $pid, ':l' => $loanId]);
            if ((int) $st->fetchColumn() > 0) return ['ok' => false, 'error' => 'That member is already collecting another gadget. Tick "Assign anyway" to allow two.'];
        }

        $oldPicker = null; $now = gmdate('Y-m-d H:i:s'); $newId = 0;
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM assets WHERE id = :id FOR UPDATE')->execute([':id' => $l0['asset_id']]);
            $st = $this->pdo->prepare('SELECT * FROM asset_loans WHERE id = :id FOR UPDATE');
            $st->execute([':id' => $loanId]);
            $l = $st->fetch(PDO::FETCH_ASSOC);
            if (!$l || $l['status'] !== 'Active' || $l['recall_requested_at'] === null || !empty($l['custodian_member_id'])) {
                $this->pdo->rollBack(); return ['ok' => false, 'error' => 'There is no recalled loan to a member here.'];
            }
            $rs = $this->pdo->prepare("SELECT * FROM asset_recalls WHERE loan_id = :l AND status = 'Open' ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $rs->execute([':l' => $loanId]);
            $recall = $rs->fetch(PDO::FETCH_ASSOC);
            if (!$recall) { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'There is no open recall for this loan.']; }

            $ps = $this->pdo->prepare('SELECT * FROM asset_pickups WHERE open_recall_id = :r FOR UPDATE');
            $ps->execute([':r' => $recall['id']]);
            $old = $ps->fetch(PDO::FETCH_ASSOC);
            if ($old) {
                if ($old['status'] === 'Collected') { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'A picker has already collected it. Reverse the collection first.']; }
                $this->pdo->prepare("UPDATE asset_pickups SET status = 'Cleared', open_recall_id = NULL, closed_by = :by, closed_at = :n WHERE id = :id")
                    ->execute([':by' => $actor, ':n' => $now, ':id' => $old['id']]);
                $oldPicker = (string) $old['picker_member_id'];
            }
            $this->pdo->prepare("INSERT INTO asset_pickups (recall_id, loan_id, picker_member_id, note, status, open_recall_id, assigned_by, assigned_at)
                                 VALUES (:r, :l, :p, :n, 'Assigned', :o, :by, :at)")
                ->execute([':r' => $recall['id'], ':l' => $loanId, ':p' => $pid, ':n' => $note, ':o' => $recall['id'], ':by' => $actor, ':at' => $now]);
            $newId = (int) $this->pdo->lastInsertId();
            $this->pdo->prepare('UPDATE asset_loans SET picker_member_id = :p, pickup_note = :n, pickup_set_at = :t WHERE id = :id')
                ->execute([':p' => $pid, ':n' => $note, ':t' => $now, ':id' => $loanId]);
            $dn = $this->displayNames([$pid])[$pid] ?? 'A DCW member';
            $this->systemMessage($loanId, (int) $recall['id'], $newId, 'Pickup arranged. ' . $dn . ' will collect it. ' . $note);
            $this->event((int) $l0['asset_id'], $loanId, 'pickup_assigned', 'Collector ' . $pid, $actor);
            $this->pdo->commit();
        } catch (PDOException $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if (($e->errorInfo[1] ?? 0) === 1062) return ['ok' => false, 'error' => 'Another pickup was just saved for this recall. Reload and try again.'];
            $this->log('assignPickup failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not save the pickup.'];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('assignPickup failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not save the pickup.'];
        }
        $this->audit($actor, 'assets.pickup', (string) $l0['tag'], 'Collector ' . $pid);

        $due = $l0['recall_due_on'] ? date('j M Y', strtotime((string) $l0['recall_due_on'])) : '';
        if ($oldPicker) $this->mailMember($oldPicker, 'sendAssetPickupUpdate', [(string) $l0['tag'], 'cleared', '']);
        $emailed = $this->mailMember($pid, 'sendAssetPickupUpdate', [(string) $l0['tag'], 'assigned', $due]);
        $recall = $this->openRecallRow($loanId);
        if ($recall) $this->notifyThread($recall, $l0, $this->openPickupRow((int) $recall['id']), 'staff', ['picker']);
        return ['ok' => true, 'emailed' => (bool) $emailed];
    }

    /** Staff remove the collector before collection (the thread of that pickup closes; the holder is told by the chat). */
    public function clearPickup(int $loanId, string $actor): array
    {
        $l = $this->getLoan($loanId);
        if (!$l) return ['ok' => false, 'error' => 'That loan no longer exists.'];
        $recall = $this->openRecallRow($loanId);
        $pk = $recall ? $this->openPickupRow((int) $recall['id']) : null;
        if (!$pk) return ['ok' => false, 'error' => 'There is no pickup to clear.'];
        if ($pk['status'] === 'Collected') return ['ok' => false, 'error' => 'The picker has collected it. Reverse the collection first.'];

        $this->pdo->beginTransaction();
        try {
            $u = $this->pdo->prepare("UPDATE asset_pickups SET status = 'Cleared', open_recall_id = NULL, closed_by = :by, closed_at = :n
                                       WHERE id = :id AND open_recall_id IS NOT NULL AND status <> 'Collected'");
            $u->execute([':by' => $actor, ':n' => gmdate('Y-m-d H:i:s'), ':id' => $pk['id']]);
            if ($u->rowCount() !== 1) { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'There is no pickup to clear.']; }
            $this->pdo->prepare('UPDATE asset_loans SET picker_member_id = NULL, pickup_note = NULL, pickup_set_at = NULL WHERE id = :id')->execute([':id' => $loanId]);
            $this->systemMessage($loanId, (int) $recall['id'], (int) $pk['id'], 'DCW cancelled this pickup.');
            $this->event((int) $l['asset_id'], $loanId, 'pickup_cleared', 'Collector ' . $pk['picker_member_id'], $actor);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('clearPickup failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not clear the pickup.'];
        }
        $this->audit($actor, 'assets.pickup_clear', (string) $l['tag'], (string) $pk['picker_member_id']);
        $this->mailMember((string) $pk['picker_member_id'], 'sendAssetPickupUpdate', [(string) $l['tag'], 'cleared', '']);
        return ['ok' => true];
    }

    /** The picker accepts or declines. A decline frees the slot and shows staff a "reassign" count. */
    public function pickerRespond(int $loanId, string $memberId, bool $accept, string $note = ''): array
    {
        $mid = strtoupper(trim($memberId));
        $note = mb_substr(trim($note), 0, 300);
        if ($this->isStruck($mid)) return ['ok' => false, 'error' => 'This pickup is not available to you.'];
        $l = $this->recalledMemberLoan($loanId);
        $recall = $l ? $this->openRecallRow($loanId) : null;
        $pk = $recall ? $this->openPickupRow((int) $recall['id']) : null;
        if (!$pk || strtoupper((string) $pk['picker_member_id']) !== $mid || $pk['status'] !== 'Assigned') {
            return ['ok' => false, 'error' => 'This pickup is not waiting for your answer.'];
        }
        $dn = $this->displayNames([$mid])[$mid] ?? 'The collector';
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare("SELECT status FROM asset_pickups WHERE id = :id FOR UPDATE");
            $st->execute([':id' => $pk['id']]);
            if ($st->fetchColumn() !== 'Assigned') { $this->pdo->rollBack(); return ['ok' => false, 'error' => 'This pickup is not waiting for your answer.']; }
            if ($accept) {
                $this->pdo->prepare("UPDATE asset_pickups SET status = 'Accepted', responded_at = :n WHERE id = :id")->execute([':n' => gmdate('Y-m-d H:i:s'), ':id' => $pk['id']]);
                $this->systemMessage($loanId, (int) $recall['id'], (int) $pk['id'], $dn . ' accepted the pickup.');
            } else {
                $this->pdo->prepare("UPDATE asset_pickups SET status = 'Declined', open_recall_id = NULL, responded_at = :n, decline_note = :d WHERE id = :id")
                    ->execute([':n' => gmdate('Y-m-d H:i:s'), ':d' => $note !== '' ? $note : null, ':id' => $pk['id']]);
                $this->pdo->prepare('UPDATE asset_loans SET picker_member_id = NULL, pickup_note = NULL, pickup_set_at = NULL WHERE id = :id')->execute([':id' => $loanId]);
                $this->systemMessage($loanId, (int) $recall['id'], (int) $pk['id'], $dn . ' cannot collect it. DCW will arrange someone else.');
            }
            $this->event((int) $l['asset_id'], $loanId, $accept ? 'pickup_accepted' : 'pickup_declined', 'Collector ' . $mid, $mid);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('pickerRespond failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not save your answer.'];
        }
        $this->notifyThread($recall, $l, $accept ? $pk : null, 'picker');
        return ['ok' => true];
    }

    /** The holder says they handed the gadget over. Information only: custody moves when the picker confirms. */
    public function holderHandedOver(int $loanId, string $memberId): array
    {
        $mid = strtoupper(trim($memberId));
        $l = $this->recalledMemberLoan($loanId);
        $recall = $l ? $this->openRecallRow($loanId) : null;
        $pk = $recall ? $this->openPickupRow((int) $recall['id']) : null;
        if (!$l || strtoupper((string) $l['holder_member_id']) !== $mid || !$pk || !in_array($pk['status'], ['Assigned', 'Accepted'], true)) {
            return ['ok' => false, 'error' => 'There is no pickup to confirm.'];
        }
        $u = $this->pdo->prepare('UPDATE asset_pickups SET handed_over_at = :n WHERE id = :id AND handed_over_at IS NULL');
        $u->execute([':n' => gmdate('Y-m-d H:i:s'), ':id' => $pk['id']]);
        if ($u->rowCount() !== 1) return ['ok' => false, 'error' => 'You have already said it was handed over.'];
        $dn = $this->displayNames([$mid, $pk['picker_member_id']]);
        $this->systemMessage($loanId, (int) $recall['id'], (int) $pk['id'], ($dn[$mid] ?? 'The holder') . ' says the gadget was handed over. Waiting for ' . ($dn[strtoupper((string) $pk['picker_member_id'])] ?? 'the collector') . ' to confirm.');
        $this->event((int) $l['asset_id'], $loanId, 'pickup_handed_over', 'Holder says handed over', $mid);
        $this->notifyThread($recall, $l, $pk, 'holder');
        return ['ok' => true];
    }

    /**
     * The picker confirms they collected it, with the condition they saw. From now on the picker has the gadget: the holder is
     * freed from the one-gadget rule, the holder's reports stop, and reminders go to the picker. $accepted: the picker ticked
     * the responsibility box (ASSET_PICKER_ACK_VERSION).
     */
    public function pickerCollect(int $loanId, string $memberId, string $condition, bool $accepted): array
    {
        $mid = strtoupper(trim($memberId));
        if (!$accepted) return ['ok' => false, 'error' => 'Please tick the box to accept responsibility for the gadget.'];
        if (!in_array($condition, self::CONDITIONS, true)) return ['ok' => false, 'error' => 'Choose the condition you found it in.'];
        if ($this->isStruck($mid)) return ['ok' => false, 'error' => 'This pickup is not available to you.'];
        $l0 = $this->recalledMemberLoan($loanId);
        $recall0 = $l0 ? $this->openRecallRow($loanId) : null;
        $pk0 = $recall0 ? $this->openPickupRow((int) $recall0['id']) : null;
        if (!$pk0 || strtoupper((string) $pk0['picker_member_id']) !== $mid || $pk0['status'] !== 'Accepted') {
            return ['ok' => false, 'error' => 'Accept the pickup first, then confirm once you have the gadget.'];
        }
        $now = gmdate('Y-m-d H:i:s');
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM assets WHERE id = :id FOR UPDATE')->execute([':id' => $l0['asset_id']]);
            $st = $this->pdo->prepare('SELECT * FROM asset_loans WHERE id = :id FOR UPDATE');
            $st->execute([':id' => $loanId]);
            $l = $st->fetch(PDO::FETCH_ASSOC);
            $ps = $this->pdo->prepare("SELECT * FROM asset_pickups WHERE id = :id FOR UPDATE");
            $ps->execute([':id' => $pk0['id']]);
            $pk = $ps->fetch(PDO::FETCH_ASSOC);
            if (!$l || $l['status'] !== 'Active' || !empty($l['custodian_member_id']) || !$pk || $pk['status'] !== 'Accepted' || $pk['open_recall_id'] === null) {
                $this->pdo->rollBack(); return ['ok' => false, 'error' => 'This pickup can no longer be confirmed.'];
            }
            $this->pdo->prepare("UPDATE asset_pickups SET status = 'Collected', collected_at = :n, collected_condition = :c, collected_agreement_version = :v WHERE id = :id")
                ->execute([':n' => $now, ':c' => $condition, ':v' => self::pickerAckVersion(), ':id' => $pk['id']]);
            $this->pdo->prepare('UPDATE asset_loans SET custodian_member_id = :p, custody_since = :n, open_member_id = NULL WHERE id = :id')
                ->execute([':p' => $mid, ':n' => $now, ':id' => $loanId]);
            $this->pdo->prepare('DELETE FROM asset_reports WHERE loan_id = :l AND submitted_at IS NULL')->execute([':l' => $loanId]);
            $dn = $this->displayNames([$mid])[$mid] ?? 'The collector';
            $this->systemMessage($loanId, (int) $recall0['id'], (int) $pk['id'], $dn . ' collected the gadget. Condition recorded: ' . $condition . '. DCW will now receive it from them.');
            $this->event((int) $l0['asset_id'], $loanId, 'collected', 'By ' . $mid . ' (condition: ' . $condition . '; at issue: ' . $l['condition_at_issue'] . ')', $mid);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('pickerCollect failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not record the collection.'];
        }
        $this->notifyThread($recall0, $l0, $pk0, 'picker');
        return ['ok' => true];
    }

    /** Staff undo a wrong "collected": the gadget is shown as still with the holder. Refused if the holder has since been issued another gadget. */
    public function reverseCollection(int $loanId, string $actor): array
    {
        $l0 = $this->getLoan($loanId);
        if (!$l0) return ['ok' => false, 'error' => 'That loan no longer exists.'];
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('SELECT id FROM assets WHERE id = :id FOR UPDATE')->execute([':id' => $l0['asset_id']]);
            $st = $this->pdo->prepare('SELECT * FROM asset_loans WHERE id = :id FOR UPDATE');
            $st->execute([':id' => $loanId]);
            $l = $st->fetch(PDO::FETCH_ASSOC);
            $rs = $this->pdo->prepare("SELECT * FROM asset_recalls WHERE loan_id = :l AND status = 'Open' ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $rs->execute([':l' => $loanId]);
            $recall = $rs->fetch(PDO::FETCH_ASSOC);
            $ps = $recall ? $this->pdo->prepare("SELECT * FROM asset_pickups WHERE open_recall_id = :r AND status = 'Collected' FOR UPDATE") : null;
            $pk = null;
            if ($ps) { $ps->execute([':r' => $recall['id']]); $pk = $ps->fetch(PDO::FETCH_ASSOC); }
            if (!$l || $l['status'] !== 'Active' || empty($l['custodian_member_id']) || !$pk) {
                $this->pdo->rollBack(); return ['ok' => false, 'error' => 'There is no collection to reverse.'];
            }
            $this->pdo->prepare("UPDATE asset_pickups SET status = 'Accepted', collected_at = NULL, collected_condition = NULL, collected_agreement_version = NULL WHERE id = :id")
                ->execute([':id' => $pk['id']]);
            $this->pdo->prepare('UPDATE asset_loans SET custodian_member_id = NULL, custody_since = NULL, open_member_id = :h WHERE id = :id')
                ->execute([':h' => $l['holder_member_id'], ':id' => $loanId]);
            $this->systemMessage($loanId, (int) $recall['id'], (int) $pk['id'], 'DCW corrected the record: the gadget is shown as still with the holder.');
            $this->event((int) $l0['asset_id'], $loanId, 'collection_reversed', 'Picker ' . $pk['picker_member_id'], $actor);
            $this->pdo->commit();
        } catch (PDOException $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if (($e->errorInfo[1] ?? 0) === 1062) {
                return ['ok' => false, 'error' => 'The holder has since been given another gadget, so custody cannot go back to them. Record the return from the picker instead.'];
            }
            $this->log('reverseCollection failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not reverse it.'];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('reverseCollection failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not reverse it.'];
        }
        $this->audit($actor, 'assets.collection_reversed', (string) $l0['tag'], '');
        return ['ok' => true];
    }

    private static function pickerAckVersion(): int
    {
        return defined('ASSET_PICKER_ACK_VERSION') ? (int) ASSET_PICKER_ACK_VERSION : 1;
    }

    /**
     * The picker's own view: one row per pickup they are on (Assigned, Accepted or Collected, recall still open). A whitelist:
     * pickup_id, loan_id, pickup_status, pickup_note, handed_over (bool), tag, make_model, type, due_on, accessories,
     * condition_at_issue, holder_name (display name), thread (their messages), unread. Never the holder's email, purpose or
     * Member ID. Empty for a struck-off member.
     */
    public function pickupsForPicker(string $memberId): array
    {
        $mid = strtoupper(trim($memberId));
        if ($this->isStruck($mid)) return [];
        $st = $this->pdo->prepare(
            "SELECT p.id AS pickup_id, p.loan_id, p.status AS pickup_status, p.note AS pickup_note, p.handed_over_at,
                    a.tag, a.make_model, a.type, l.holder_member_id, l.accessories, l.condition_at_issue, r.due_on
               FROM asset_pickups p
               JOIN asset_loans l ON l.id = p.loan_id
               JOIN assets a ON a.id = l.asset_id
               JOIN asset_recalls r ON r.id = p.recall_id
              WHERE p.picker_member_id = :m AND p.open_recall_id IS NOT NULL AND r.status = 'Open' AND l.status = 'Active'
              ORDER BY p.id DESC"
        );
        $st->execute([':m' => $mid]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $dn = $this->displayNames(array_column($rows, 'holder_member_id'));
        foreach ($rows as &$r) {
            $r['holder_name'] = $dn[strtoupper((string) $r['holder_member_id'])] ?? 'The holder';
            unset($r['holder_member_id']);
            $r['handed_over'] = $r['handed_over_at'] !== null;
            unset($r['handed_over_at']);
            $r['thread'] = $this->thread((int) $r['loan_id'], 'picker', $mid);
            $r['unread'] = $this->unreadCount((int) $r['loan_id'], 'picker', $mid);
        }
        unset($r);
        return $rows;
    }

    /**
     * For the staff badge: recalls with no collector to rely on. A picker declined and nobody replaced them, or the open
     * picker is struck off.
     */
    public function pickupsNeedingStaffCount(): int
    {
        $n = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM asset_recalls r JOIN asset_loans l ON l.id = r.loan_id
              WHERE r.status = 'Open' AND l.status = 'Active'
                AND NOT EXISTS (SELECT 1 FROM asset_pickups o WHERE o.open_recall_id = r.id)
                AND (SELECT p.status FROM asset_pickups p WHERE p.recall_id = r.id ORDER BY p.id DESC LIMIT 1) = 'Declined'"
        )->fetchColumn();
        foreach ($this->pdo->query("SELECT picker_member_id FROM asset_pickups WHERE open_recall_id IS NOT NULL AND status IN ('Assigned','Accepted')")->fetchAll(PDO::FETCH_COLUMN) as $pid) {
            if ($this->isStruck((string) $pid)) $n++;
        }
        return $n;
    }
}
