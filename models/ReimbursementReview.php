<?php
/**
 * DCW Engage - Reimbursements: what reviewers see and decide.
 * Part of ReimbursementModel, moved out unchanged (#391). It uses ReimbursementModel's $db, constants and helpers.
 */
trait ReimbursementReview
{
    // ------------------------------------------------------------------
    // Admin/organizer: substance review (is the claim valid?)
    // ------------------------------------------------------------------

    /**
     * How many claims need a reviewer right now: new ones, ones being looked at, and ones whose payment
     * failed (they come back to the reviewers). Claims sent back to the applicant ('Info Requested') are
     * left out, because the next move is theirs. Claims finance sent back to review are 'Submitted' again,
     * so they are counted. This is the number behind the "reimbursements to review" badge on the
     * Workspace dashboard; it matches what reimbursement_review.php shows as needing action.
     * One COUNT query, no rows loaded.
     */
    public function countAwaitingReview() {
        return (int) $this->db->query(
            "SELECT COUNT(*) FROM reimbursement_requests
             WHERE status IN ('Submitted', 'Under Review', 'Payment Failed')"
        )->fetchColumn();
    }

    /**
     * Full detail for admin/organizer substance review: line items and
     * receipts included, but NO payment-execution fields at all —
     * payment_method, upi_id, bank_account_name, bank_ifsc,
     * bank_account_number_enc, payment_reference, paid_by, paid_at are all
     * deliberately absent from this SELECT, not just hidden in the markup.
     * "Nobody except finance sees payment details" has to be enforced at
     * the query level: a column that's fetched but merely not printed can
     * still leak through a future template change, a var_dump left in by
     * mistake, or an error trace. An admin/organizer judging whether a
     * claim is legitimate needs the amount, the event name, and the
     * receipts — not how or where the money will be sent.
     *
     * Global now, not scoped to one event's config — one form covers every
     * event, so this lists every request across all of them, and
     * event_name (typed by the applicant) is just another column.
     *
     * Each request also carries its reviewer <-> applicant conversation
     * under 'messages' (see getMessagesForReview()).
     *
     * approved_amount_paise is NULL until a reviewer has approved; for a
     * 'Payment Failed' request it holds the amount approved the first time.
     */
    public function listForAdminReview($status = null) {
        $sql = "SELECT id, email, applicant_name, event_name, event_date,
                       total_amount_paise, approved_amount_paise, status, tracking_id,
                       sent_back_note, sent_back_at,
                       admin_notes, decided_by, decided_at,
                       payment_notes, created_at
                FROM reimbursement_requests";
        $params = [];

        if ($status !== null) {
            $sql .= " WHERE status = :status";
            $params['status'] = $status;
        }

        $sql .= " ORDER BY created_at ASC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $requests = $stmt->fetchAll();

        foreach ($requests as &$req) {
            $req['line_items'] = $this->getLineItems($req['id']);
            $req['messages'] = $this->getMessagesForReview($req['id']);
            // Informational only (see isEligible()'s docblock) — helps a
            // reviewer spot the requests discard() exists for, but never
            // blocks anything itself.
            $req['previously_eligible'] = $this->isEligible($req['email']);
        }

        return $requests;
    }

    private function getLineItems($requestId) {
        $stmt = $this->db->prepare(
            "SELECT category, description, amount_paise, receipt_path
             FROM reimbursement_line_items WHERE request_id = :rid ORDER BY id ASC"
        );
        $stmt->execute(['rid' => $requestId]);
        return $stmt->fetchAll();
    }

    /**
     * Approve the claim for $amountPaise (null = approve the full claimed total).
     * The amount may be below or above the claim. $amountNote is the reason the
     * amount differs from the claim; the applicant sees it. Pass '' when the
     * amount is unchanged. The caller is responsible for checking $amountPaise is
     * positive, that a reason is given when it differs, and exceedsUpiLimit().
     */
    public function approveForPayment($requestId, $adminIdentifier, $amountPaise = null, $amountNote = '') {
        $amountNote = trim((string) $amountNote);
        $stmt = $this->db->prepare(
            "UPDATE reimbursement_requests
             SET status = 'Approved for Payment', decided_by = :who, decided_at = NOW(),
                 approved_amount_paise = :amt, approved_amount_note = :note,
                 sent_back_by = NULL, sent_back_at = NULL, sent_back_note = NULL
             WHERE id = :id AND status IN ('Submitted', 'Under Review', 'Payment Failed')"
        );
        $stmt->execute([
            'who'  => $adminIdentifier,
            'amt'  => $amountPaise !== null ? (int) $amountPaise : null,
            'note' => $amountNote !== '' ? mb_substr($amountNote, 0, self::MAX_AMOUNT_NOTE_LENGTH) : null,
            'id'   => $requestId,
        ]);
        return $stmt->rowCount() === 1;
    }

    /**
     * True if approving $amountPaise would put a UPI claim above the UPI payout cap.
     * Returns only a yes/no, never the payment method itself, so the reviewer side still
     * sees no payment details. A reviewer may raise an amount above the claim, but
     * not past what the claim's payout method allows.
     */
    public function exceedsUpiLimit($requestId, $amountPaise) {
        $stmt = $this->db->prepare("SELECT payment_method FROM reimbursement_requests WHERE id = :id");
        $stmt->execute(['id' => (int) $requestId]);
        return $stmt->fetchColumn() === 'upi' && (int) $amountPaise > self::UPI_MAX_PAISE;
    }

    /**
     * Reviewer corrects the event name. Same cleanup, length limit and one-claim-per-event
     * rule as submission, so a rename can't be used to slip past the duplicate check.
     * Only while the request is still open (not Approved for Payment, Paid, Rejected or Discarded).
     *
     * Returns null if the request isn't renameable any more,
     * otherwise ['old' => string, 'new' => string, 'changed' => bool].
     *
     * @throws \InvalidArgumentException on an empty/too long name or a duplicate
     */
    public function renameEvent($requestId, $newName) {
        $newName = self::normalizeEventName($newName);
        if ($newName === '') {
            throw new \InvalidArgumentException('Please enter the name of the event.');
        }
        if (mb_strlen($newName) > 255) {
            throw new \InvalidArgumentException('Event name is too long (255 characters max).');
        }

        $this->db->beginTransaction();
        try {
            $find = $this->db->prepare(
                "SELECT id, email, event_name FROM reimbursement_requests
                 WHERE id = :id AND status IN ('Submitted', 'Under Review', 'Payment Failed', 'Info Requested')
                 FOR UPDATE"
            );
            $find->execute(['id' => (int) $requestId]);
            $req = $find->fetch();
            if (!$req) {
                $this->db->rollBack();
                return null;
            }

            $old = $req['event_name'];
            if ($newName === self::normalizeEventName($old)) {
                $this->db->rollBack();
                return ['old' => $old, 'new' => $newName, 'changed' => false];
            }

            // The same member's other open requests, compared the same way as hasOpenOrPaidRequest().
            $others = $this->db->prepare(
                "SELECT event_name FROM reimbursement_requests
                 WHERE email = :email AND id <> :id AND status NOT IN ('Rejected', 'Discarded')"
            );
            $others->execute(['email' => $req['email'], 'id' => (int) $req['id']]);
            $wanted = mb_strtolower($newName);
            foreach ($others->fetchAll(\PDO::FETCH_COLUMN) as $existing) {
                if (mb_strtolower(self::normalizeEventName($existing)) === $wanted) {
                    throw new \InvalidArgumentException('This applicant already has another request for "' . $newName . '".');
                }
            }

            $up = $this->db->prepare("UPDATE reimbursement_requests SET event_name = :n WHERE id = :id");
            $up->execute(['n' => $newName, 'id' => (int) $req['id']]);

            $this->db->commit();
            return ['old' => $old, 'new' => $newName, 'changed' => true];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Finance sends an approved claim BACK to the reviewers (for example an
     * accidental approval, or a claim finance has doubts about). Moves
     * 'Approved for Payment' -> 'Submitted', so it lands in the reviewers'
     * "Awaiting review" list as if new, where they can approve, ask the
     * applicant for information, reject or discard it again.
     *
     * The earlier approval is wiped (approved amount and its reason), so the
     * reviewer decides afresh from the claimed total. $note is shown to the
     * reviewers only. NO applicant email: like 'Payment Failed', this is
     * finance-to-reviewer plumbing, and on the member side the request simply
     * reads "In review" again. Returns false if the claim is no longer
     * 'Approved for Payment' (someone else got there first).
     */
    public function sendBackToReview($requestId, $financeIdentifier, $note) {
        $stmt = $this->db->prepare(
            "UPDATE reimbursement_requests
             SET status = 'Submitted',
                 approved_amount_paise = NULL, approved_amount_note = NULL,
                 sent_back_by = :who, sent_back_at = NOW(), sent_back_note = :note
             WHERE id = :id AND status = 'Approved for Payment'"
        );
        $stmt->execute([
            'who'  => $financeIdentifier,
            'note' => mb_substr(trim((string) $note), 0, 1000),
            'id'   => (int) $requestId,
        ]);
        return $stmt->rowCount() === 1;
    }

    /**
     * The claim was reviewed and found invalid on its substance (wrong
     * amount, missing receipt, expense not covered, etc). The applicant
     * DID plausibly belong here, so they're notified — the caller
     * (reimbursement_review.php) sends the rejection email after this
     * returns true. Also allowed while 'Info Requested', for an applicant
     * who never replies.
     */
    public function reject($requestId, $adminIdentifier, $notes) {
        $stmt = $this->db->prepare(
            "UPDATE reimbursement_requests
             SET status = 'Rejected', decided_by = :who, decided_at = NOW(), admin_notes = :notes
             WHERE id = :id AND status IN ('Submitted', 'Under Review', 'Payment Failed', 'Info Requested')"
        );
        $stmt->execute(['who' => $adminIdentifier, 'notes' => $notes, 'id' => $requestId]);
        return $stmt->rowCount() === 1;
    }

    /**
     * The request never should have counted as a real claim in the first
     * place — spam, a duplicate, someone with no connection to any event
     * and no plausible reason to be submitting. Unlike reject(), this is
     * silent: the caller must NOT send the applicant any notification.
     * $notes is optional internal context for the audit log, not something
     * ever shown to the applicant.
     *
     * Because this is meant to be invisible to the applicant, it is also
     * excluded from getStatusForApplicant() below — a discarded request
     * looks identical to "no record found" from the tracking page, the
     * same as it looks identical to "no notification sent" from their
     * inbox. Silent means silent everywhere, not just in email.
     */
    public function discard($requestId, $adminIdentifier, $notes = null) {
        $stmt = $this->db->prepare(
            "UPDATE reimbursement_requests
             SET status = 'Discarded', decided_by = :who, decided_at = NOW(), admin_notes = :notes
             WHERE id = :id AND status IN ('Submitted', 'Under Review', 'Payment Failed', 'Info Requested')"
        );
        $stmt->execute(['who' => $adminIdentifier, 'notes' => $notes, 'id' => $requestId]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Close, as unsuccessful, every sent-back claim whose applicant hasn't replied within $days.
     * "Sent back" time is the date of the reviewer's latest message on the claim (there is no
     * separate column), so a claim with no reviewer message is never touched. Used by
     * bin/expire_info_requests.php.
     *
     * Moves 'Info Requested' -> 'Rejected' with an applicant-visible note. Re-checks status and
     * age in the UPDATE itself, so a reply that lands mid-run wins. Returns the closed requests
     * (getForNotification() rows plus a 'note' key) so the caller can audit-log and email each applicant.
     */
    public function autoCloseStaleInfoRequests($days = self::INFO_EXPIRY_DAYS) {
        $days = max(1, (int) $days);
        $stale = "r.status = 'Info Requested'
                  AND (SELECT MAX(m.created_at) FROM reimbursement_request_messages m
                       WHERE m.request_id = r.id AND m.sender = 'reviewer') < (NOW() - INTERVAL $days DAY)";

        $ids = $this->db->query("SELECT r.id FROM reimbursement_requests r WHERE $stale")
                        ->fetchAll(\PDO::FETCH_COLUMN);

        $note = "Closed automatically: we didn't receive a reply to the reviewer's question within $days days. "
              . "If you still want this claim considered, please write to the organisers.";

        $up = $this->db->prepare(
            "UPDATE reimbursement_requests r
             SET r.status = 'Rejected', r.decided_by = 'system', r.decided_at = NOW(), r.admin_notes = :note
             WHERE r.id = :id AND $stale"
        );

        $closed = [];
        foreach ($ids as $id) {
            $up->execute(['note' => $note, 'id' => (int) $id]);
            if ($up->rowCount() === 1) {
                $info = $this->getForNotification((int) $id);
                $info['note'] = $note;
                $closed[] = $info;
            }
        }
        return $closed;
    }
}
