<?php
/**
 * DCW Engage - internet support, support reviewers: list, approve, reject, discard, send back to review.
 * Part of InternetSupportModel, moved out unchanged. It uses that class's $db and constants.
 */
trait InternetSupportReview
{
    // ------------------------------------------------------------------
    // Support reviewers: is the request reasonable?
    // ------------------------------------------------------------------

    /**
     * Deliberately has NO phone_enc, receipt or recharge-reference columns.
     * recharge_notes is included so that, for a 'Recharge Failed' request,
     * the reviewer can see why finance sent it back.
     * prior_recharges counts earlier requests from the same email that were
     * actually paid for, to help spot repeat asks.
     * edits_80 / attended_ch / tech_contributor are NULL on requests made
     * before the eligibility questions existed.
     * approved_amount_paise is NULL until a reviewer has approved; for a
     * 'Recharge Failed' request it holds the amount approved the first time.
     */
    public function listForReview($status = null) {
        $sql = "SELECT r.id, r.tracking_id, r.email, r.applicant_name,
                       r.operator, r.package_name, r.package_price_paise, r.package_validity_days,
                       r.approved_amount_paise, r.sent_back_note, r.sent_back_at, r.current_pack_ends_on,
                       r.reason, r.wikimedia_username, r.edits_80, r.attended_ch, r.tech_contributor,
                       r.contributions, r.plans,
                       r.status, r.admin_notes, r.decided_by, r.decided_at,
                       r.recharge_notes, r.created_at,
                       (SELECT COUNT(*) FROM internet_requests p
                         WHERE p.email = r.email AND p.id <> r.id
                           AND p.status IN ('Awaiting Receipt', 'Receipt Submitted', 'Closed', 'Closed Without Receipt')) AS prior_recharges
                FROM internet_requests r";
        $params = [];

        if ($status !== null) {
            $sql .= " WHERE r.status = :status";
            $params['status'] = $status;
        } else {
            $sql .= " WHERE r.status IN ('Submitted', 'Info Requested', 'Recharge Failed')";
        }

        $sql .= " ORDER BY r.created_at ASC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * Approve the request for $amountPaise (null = approve as requested).
     * $amountNote is the reason the amount differs from the request; the
     * applicant sees it. Pass '' when the amount is unchanged.
     */
    public function approve($requestId, $adminIdentifier, $amountPaise = null, $amountNote = '') {
        $amountNote = trim((string) $amountNote);
        $stmt = $this->db->prepare(
            "UPDATE internet_requests
             SET status = 'Approved for Support', decided_by = :who, decided_at = NOW(),
                 approved_amount_paise = :amt, approved_amount_note = :note,
                 sent_back_by = NULL, sent_back_at = NULL, sent_back_note = NULL
             WHERE id = :id AND status IN ('Submitted', 'Recharge Failed')"
        );
        $stmt->execute([
            'who'  => $adminIdentifier,
            'amt'  => $amountPaise !== null ? (int) $amountPaise : null,
            'note' => $amountNote !== '' ? mb_substr($amountNote, 0, self::MAX_AMOUNT_NOTE_LENGTH) : null,
            'id'   => (int) $requestId,
        ]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Finance sends an approved request BACK to the reviewers (for example an
     * accidental approval). Moves 'Approved for Support' -> 'Submitted', so it
     * lands in the reviewers' "New requests" list as if new, where they can
     * approve, ask the applicant for information, reject or discard it again.
     *
     * The earlier approval is wiped (approved amount and its reason), so the
     * reviewer decides afresh from the requested price. $note is shown to the
     * reviewers only. NO applicant email: like 'Recharge Failed', this is
     * finance-to-reviewer plumbing, and on the member side the request simply
     * reads "In review" again. Returns false if the request is no longer
     * 'Approved for Support' (someone else got there first).
     */
    public function sendBackToReview($requestId, $financeIdentifier, $note) {
        $stmt = $this->db->prepare(
            "UPDATE internet_requests
             SET status = 'Submitted',
                 approved_amount_paise = NULL, approved_amount_note = NULL,
                 sent_back_by = :who, sent_back_at = NOW(), sent_back_note = :note
             WHERE id = :id AND status = 'Approved for Support'"
        );
        $stmt->execute([
            'who'  => $financeIdentifier,
            'note' => mb_substr(trim((string) $note), 0, 1000),
            'id'   => (int) $requestId,
        ]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Validates "when does your current pack end" (a 'YYYY-MM-DD' date, India time).
     * Must be a real date, no more than PACK_END_MAX_PAST_DAYS ago (someone whose pack
     * has just run out can still ask) and no more than PACK_END_MAX_AHEAD_DAYS ahead.
     * Returns the normalised string.
     *
     * @throws \InvalidArgumentException
     */
    private function cleanPackEndDate($raw) {
        $raw = trim((string) $raw);
        $tz  = new \DateTimeZone('Asia/Kolkata');

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $tz);
        if (!$date || $date->format('Y-m-d') !== $raw) {
            throw new \InvalidArgumentException('Please tell us the date your current pack ends.');
        }
        $today = new \DateTimeImmutable('today', $tz);
        $days  = (int) $today->diff($date)->format('%r%a');   // negative = already ended
        if ($days < -self::PACK_END_MAX_PAST_DAYS) {
            throw new \InvalidArgumentException('That date is too far in the past. Please enter the date your current pack ends (or ended, if it has just run out).');
        }
        if ($days > self::PACK_END_MAX_AHEAD_DAYS) {
            throw new \InvalidArgumentException('That date is too far ahead. Please enter the date your current pack ends (within the next ' . self::PACK_END_MAX_AHEAD_DAYS . ' days).');
        }
        return $raw;
    }

    /**
     * Whole days from today (India time) until the current pack ends: 0 = ends today,
     * negative = already ended, null = no date on file (older requests).
     * Reviewers use it to spot requests made with less than PREFERRED_NOTICE_DAYS' notice.
     */
    public static function packEndNoticeDays($packEndsOn): ?int {
        if (empty($packEndsOn)) {
            return null;
        }
        $tz  = new \DateTimeZone('Asia/Kolkata');
        $end = \DateTimeImmutable::createFromFormat('!Y-m-d', (string) $packEndsOn, $tz);
        if (!$end) {
            return null;
        }
        return (int) (new \DateTimeImmutable('today', $tz))->diff($end)->format('%r%a');
    }

    /** Valid request, but not something DCW will fund. The applicant IS notified. */
    public function reject($requestId, $adminIdentifier, $notes) {
        $stmt = $this->db->prepare(
            "UPDATE internet_requests
             SET status = 'Rejected', decided_by = :who, decided_at = NOW(), admin_notes = :notes
             WHERE id = :id AND status IN ('Submitted', 'Info Requested', 'Recharge Failed')"
        );
        $stmt->execute(['who' => $adminIdentifier, 'notes' => $notes, 'id' => (int) $requestId]);
        return $stmt->rowCount() === 1;
    }

    /** Spam / duplicate / not a real request. Silent: the caller must NOT notify the applicant. */
    public function discard($requestId, $adminIdentifier, $notes = null) {
        $stmt = $this->db->prepare(
            "UPDATE internet_requests
             SET status = 'Discarded', decided_by = :who, decided_at = NOW(), admin_notes = :notes
             WHERE id = :id AND status IN ('Submitted', 'Info Requested', 'Recharge Failed')"
        );
        $stmt->execute(['who' => $adminIdentifier, 'notes' => $notes, 'id' => (int) $requestId]);
        return $stmt->rowCount() === 1;
    }
}
