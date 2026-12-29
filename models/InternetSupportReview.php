<?php
/** Internet support, support reviewers: list, approve, reject, discard, send back to review. */
trait InternetSupportReview
{
    // Support reviewers: is the request reasonable?

    /** Deliberately excludes phone, receipt and recharge-reference columns. */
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

    /** Approve the request for $amountPaise (null = approve as requested). */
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

    /** Finance sends an approved request BACK to the reviewers (for example an accidental approval). */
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

    /** Whole days from today until the current pack ends. */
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
