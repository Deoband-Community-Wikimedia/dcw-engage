<?php
/**
 * DCW Engage - internet support, recharge, receipts, closing.
 * Part of InternetSupportModel, moved out unchanged. It uses that class's $db and constants.
 */
trait InternetSupportFinance
{
    // ------------------------------------------------------------------
    // Finance (includes owners): recharge, then receipt verification
    // ------------------------------------------------------------------

    /**
     * Approved requests waiting for a recharge. Phone is decrypted only
     * here, only for rows finance is actively meant to act on. The reason
     * is not selected: finance needs the number, operator and pack.
     * approved_paise is the amount the reviewer approved (the requested
     * price unless they changed it); package_price_paise stays as the
     * applicant's own figure.
     */
    public function listForRechargeQueue() {
        $rows = $this->db->query(
            "SELECT id, tracking_id, applicant_name, email, phone_enc,
                    operator, package_name, package_price_paise, package_validity_days,
                    COALESCE(approved_amount_paise, package_price_paise) AS approved_paise,
                    current_pack_ends_on,
                    decided_by, decided_at
             FROM internet_requests
             WHERE status = 'Approved for Support'
             ORDER BY (current_pack_ends_on IS NULL), current_pack_ends_on ASC, decided_at ASC"
        )->fetchAll();

        return $this->attachDecryptedPhones($rows);
    }

    /** Receipts the applicant has uploaded, waiting for finance to check them. */
    public function listForReceiptVerification() {
        $rows = $this->db->query(
            "SELECT id, tracking_id, applicant_name, email, phone_enc,
                    operator, package_name, package_price_paise,
                    COALESCE(approved_amount_paise, package_price_paise) AS approved_paise,
                    COALESCE(paid_amount_paise, approved_amount_paise, package_price_paise) AS paid_paise,
                    recharge_reference, recharged_at, receipt_path, receipt_submitted_at
             FROM internet_requests
             WHERE status = 'Receipt Submitted'
             ORDER BY receipt_submitted_at ASC"
        )->fetchAll();

        return $this->attachDecryptedPhones($rows);
    }

    /**
     * Decrypts each row's phone number. A row that can't be decrypted (a
     * damaged value, or the encryption key having changed) gets phone = null
     * and phone_error = true instead of throwing, so one bad row can't take
     * the whole queue down. Views must check phone_error and must NOT offer
     * a recharge for such a row: we never guess at a number to pay.
     */
    private function attachDecryptedPhones(array $rows) {
        foreach ($rows as &$row) {
            try {
                $row['phone'] = Crypto::decrypt($row['phone_enc']);
                $row['phone_error'] = false;
            } catch (\RuntimeException $e) {
                $row['phone'] = null;
                $row['phone_error'] = true;
                // Tracking ID only: never log the number or the ciphertext.
                app_log('Internet support: could not decrypt phone for ' . ($row['tracking_id'] ?? '?') . ' - ' . $e->getMessage());
            }
            unset($row['phone_enc']);
        }
        unset($row);

        return $rows;
    }

    /**
     * Finance recharged the number. The request now waits on the applicant's receipt.
     * $paidPaise is the amount actually recharged; $amountNote is the reason it
     * differs from the approved amount (the applicant sees it; '' if it doesn't differ).
     */
    public function markRechargeDone($requestId, $financeIdentifier, $reference, $paidPaise = null, $amountNote = '') {
        $amountNote = trim((string) $amountNote);
        $stmt = $this->db->prepare(
            "UPDATE internet_requests
             SET status = 'Awaiting Receipt', recharged_by = :who, recharged_at = NOW(),
                 recharge_reference = :ref, recharge_notes = NULL,
                 paid_amount_paise = :paid, paid_amount_note = :pnote
             WHERE id = :id AND status = 'Approved for Support'"
        );
        $stmt->execute([
            'who'   => $financeIdentifier,
            'ref'   => $reference,
            'paid'  => $paidPaise !== null ? (int) $paidPaise : null,
            'pnote' => $amountNote !== '' ? mb_substr($amountNote, 0, self::MAX_AMOUNT_NOTE_LENGTH) : null,
            'id'    => (int) $requestId,
        ]);
        return $stmt->rowCount() === 1;
    }

    /**
     * The recharge itself failed (wrong operator, number not recharge-able,
     * etc). Goes back to the support reviewers, NOT to the applicant — same
     * reasoning as ReimbursementModel::markPaymentFailed().
     */
    public function markRechargeFailed($requestId, $financeIdentifier, $notes) {
        $stmt = $this->db->prepare(
            "UPDATE internet_requests
             SET status = 'Recharge Failed', recharged_by = :who, recharged_at = NOW(), recharge_notes = :notes
             WHERE id = :id AND status = 'Approved for Support'"
        );
        $stmt->execute(['who' => $financeIdentifier, 'notes' => $notes, 'id' => (int) $requestId]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Receipt isn't acceptable. Returns the old receipt's stored path (so the
     * caller can unlink the file) or false if the request wasn't in
     * 'Receipt Submitted'. Compare with === false: the path can be ''.
     */
    public function sendBackForReceipt($requestId, $financeIdentifier, $notes) {
        $stmt = $this->db->prepare(
            "SELECT receipt_path FROM internet_requests
             WHERE id = :id AND status = 'Receipt Submitted'"
        );
        $stmt->execute(['id' => (int) $requestId]);
        $oldPath = $stmt->fetchColumn();
        if ($oldPath === false) {
            return false;
        }

        $update = $this->db->prepare(
            "UPDATE internet_requests
             SET status = 'Awaiting Receipt', receipt_path = '', receipt_submitted_at = NULL,
                 finance_notes = :notes
             WHERE id = :id AND status = 'Receipt Submitted'"
        );
        $update->execute(['notes' => $notes, 'id' => (int) $requestId]);

        return $update->rowCount() === 1 ? (string) $oldPath : false;
    }

    /**
     * Requests that were recharged and are waiting for the applicant's receipt, longest wait first.
     * Finance sees these so a receipt that never comes does not sit unnoticed. No phone, no reason.
     * finance_notes is set when an earlier receipt was bounced.
     */
    public function listAwaitingReceipt(): array {
        return $this->db->query(
            "SELECT id, tracking_id, applicant_name, email, operator, package_name,
                    COALESCE(paid_amount_paise, approved_amount_paise, package_price_paise) AS paid_paise,
                    recharge_reference, recharged_at, finance_notes
             FROM internet_requests
             WHERE status = 'Awaiting Receipt'
             ORDER BY recharged_at ASC, id ASC"
        )->fetchAll();
    }

    /**
     * Whole days since the recharge, or null when the date is missing. $rechargedAtUtc is the stored UTC value.
     * $now exists so tests can fix the clock.
     */
    public static function daysWaiting(?string $rechargedAtUtc, ?DateTimeImmutable $now = null): ?int {
        if ($rechargedAtUtc === null || trim($rechargedAtUtc) === '') return null;
        try {
            $from = new DateTimeImmutable($rechargedAtUtc, new DateTimeZone('UTC'));
        } catch (Exception $e) {
            return null;
        }
        $now = $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $secs = $now->getTimestamp() - $from->getTimestamp();
        return $secs <= 0 ? 0 : intdiv($secs, 86400);
    }

    /** True once a request has waited RECEIPT_OVERDUE_DAYS or more for its receipt. */
    public static function isReceiptOverdue(?string $rechargedAtUtc, ?DateTimeImmutable $now = null): bool {
        $d = self::daysWaiting($rechargedAtUtc, $now);
        return $d !== null && $d >= self::RECEIPT_OVERDUE_DAYS;
    }

    /**
     * Finance gives up waiting for the receipt. Only from 'Awaiting Receipt' (one guarded UPDATE, so a
     * double click or an applicant uploading at the same moment cannot do both). The reason is NOT stored
     * here: the caller writes it to the internal notes and the audit log, so it is never shown to the applicant
     * (finance_notes is applicant-facing and is left alone). Returns false when the request had moved on.
     */
    public function closeWithoutReceipt($requestId, $financeIdentifier): bool {
        $stmt = $this->db->prepare(
            "UPDATE internet_requests
             SET status = 'Closed Without Receipt', closed_by = :who, closed_at = NOW()
             WHERE id = :id AND status = 'Awaiting Receipt'"
        );
        $stmt->execute(['who' => $financeIdentifier, 'id' => (int) $requestId]);
        return $stmt->rowCount() === 1;
    }

    /**
     * $receiptsDownloaded: finance confirmed they saved the receipt. That
     * timestamp is what makes the file eligible for the purge cron.
     */
    public function close($requestId, $financeIdentifier, $receiptsDownloaded = false) {
        $stmt = $this->db->prepare(
            "UPDATE internet_requests
             SET status = 'Closed', closed_by = :who, closed_at = NOW(),
                 receipts_downloaded_at = IF(:dl = 1, NOW(), NULL)
             WHERE id = :id AND status = 'Receipt Submitted'"
        );
        $stmt->execute([
            'who' => $financeIdentifier,
            'dl'  => $receiptsDownloaded ? 1 : 0,
            'id'  => (int) $requestId,
        ]);
        return $stmt->rowCount() === 1;
    }

    /** Index for the closed-requests page (links to each receipt PDF). No phone, no reason. */
    public function listClosedForFinance() {
        return $this->db->query(
            "SELECT id, tracking_id, applicant_name, email, operator, package_name, package_price_paise,
                    COALESCE(approved_amount_paise, package_price_paise) AS approved_paise,
                    COALESCE(paid_amount_paise, approved_amount_paise, package_price_paise) AS paid_paise,
                    recharge_reference, closed_by, closed_at
             FROM internet_requests
             WHERE status = 'Closed'
             ORDER BY closed_at DESC"
        )->fetchAll();
    }

    /**
     * For the receipt PDF, generated on demand and streamed to the browser,
     * never stored. Scoped to status = 'Closed': there is no receipt for a
     * request that hasn't completed.
     *
     * The phone number is masked to its last four digits, because this
     * becomes a standalone file that can be saved or emailed outside the app
     * (same treatment as the masked bank account on the reimbursement
     * receipt). The reason, eligibility answers and the receipt file the
     * volunteer uploaded are deliberately not included. Internal notes are
     * never included either.
     */
    public function getClosedRequestForReceipt($requestId) {
        $stmt = $this->db->prepare(
            "SELECT id, tracking_id, applicant_name, email, phone_enc,
                    operator, package_name, package_price_paise, package_validity_days,
                    approved_amount_paise, approved_amount_note,
                    paid_amount_paise, paid_amount_note,
                    created_at, decided_by, decided_at,
                    recharged_by, recharged_at, recharge_reference,
                    closed_by, closed_at
             FROM internet_requests
             WHERE id = :id AND status = 'Closed'"
        );
        $stmt->execute(['id' => (int) $requestId]);
        $row = $stmt->fetch();

        if (!$row) {
            return null;
        }

        try {
            $phone = Crypto::decrypt($row['phone_enc']);
            $row['phone_masked'] = str_repeat('X', max(0, strlen($phone) - 4)) . substr($phone, -4);
        } catch (\RuntimeException $e) {
            $row['phone_masked'] = null;
        }
        unset($row['phone_enc']);

        return $row;
    }
}
