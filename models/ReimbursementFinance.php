<?php
/**
 * DCW Engage - Reimbursements: payment, receipts and retention.
 * Part of ReimbursementModel, moved out unchanged (#391). It uses ReimbursementModel's $db, constants and helpers.
 */
trait ReimbursementFinance
{
    // ------------------------------------------------------------------
    // Finance (includes owners): payment execution (did the transfer go through?)
    // ------------------------------------------------------------------

    /**
     * Deliberately narrow: payment details, plus the receipt FILES (paths
     * only) so finance can download them for their records before marking
     * a request paid. Still no line items, categories or expense
     * descriptions — finance needs to know how much, where to send it, and
     * to keep the paperwork, not what each expense was for. Bank account
     * numbers are decrypted only here, only for rows finance is actively
     * meant to pay.
     *
     * approved_paise is the amount the reviewer approved (the claimed total
     * unless they changed it); total_amount_paise stays as the applicant's
     * own claim.
     */
    public function listForFinanceQueue() {
        $stmt = $this->db->query(
            "SELECT id, tracking_id, applicant_name, email, event_name, total_amount_paise,
                    COALESCE(approved_amount_paise, total_amount_paise) AS approved_paise,
                    payment_method, upi_id, bank_account_name, bank_account_number_enc, bank_ifsc,
                    decided_by, decided_at
             FROM reimbursement_requests
             WHERE status = 'Approved for Payment'
             ORDER BY decided_at ASC"
        );
        $rows = $stmt->fetchAll();

        foreach ($rows as &$row) {
            if ($row['bank_account_number_enc'] !== null) {
                $row['bank_account_number'] = Crypto::decrypt($row['bank_account_number_enc']);
            }
            unset($row['bank_account_number_enc']);
            $row['receipts'] = $this->getReceiptPaths($row['id']);
        }

        return $rows;
    }

    /** Receipt file paths actually on file for a request ('' means none was attached). */
    private function getReceiptPaths($requestId) {
        $stmt = $this->db->prepare(
            "SELECT receipt_path FROM reimbursement_line_items
             WHERE request_id = :rid AND receipt_path IS NOT NULL AND receipt_path <> ''
             ORDER BY id ASC"
        );
        $stmt->execute(['rid' => $requestId]);
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function hasReceipts($requestId) {
        return count($this->getReceiptPaths($requestId)) > 0;
    }

    /**
     * Fetch a single request with its email/name/tracking/event-name, for
     * use right after markPaid()/markPaymentFailed() to send the
     * corresponding notification without the caller needing to reconstruct
     * that context itself.
     */
    public function getForNotification($requestId) {
        $stmt = $this->db->prepare(
            "SELECT id, tracking_id, applicant_name, email, event_name, status
             FROM reimbursement_requests WHERE id = :id"
        );
        $stmt->execute(['id' => $requestId]);
        return $stmt->fetch() ?: null;
    }

    /**
     * $receiptsDownloaded: finance confirmed they saved the receipts. That
     * timestamp is what makes the receipt files eligible for the purge cron
     * (bin/purge_receipts.php) — nothing is ever deleted without it.
     *
     * $paidPaise is the amount actually paid; $amountNote is the reason it
     * differs from the approved amount (the applicant sees it; '' if it
     * doesn't differ). The caller checks the amount; this just stores it.
     */
    public function markPaid($requestId, $financeIdentifier, $paymentReference, $receiptsDownloaded = false, $paidPaise = null, $amountNote = '') {
        $amountNote = trim((string) $amountNote);
        $stmt = $this->db->prepare(
            "UPDATE reimbursement_requests
             SET status = 'Paid', paid_by = :who, paid_at = NOW(), payment_reference = :ref,
                 receipts_downloaded_at = IF(:dl = 1, NOW(), NULL),
                 paid_amount_paise = :paid, paid_amount_note = :pnote
             WHERE id = :id AND status = 'Approved for Payment'"
        );
        $stmt->execute([
            'who'   => $financeIdentifier,
            'ref'   => $paymentReference,
            'dl'    => $receiptsDownloaded ? 1 : 0,
            'paid'  => $paidPaise !== null ? (int) $paidPaise : null,
            'pnote' => $amountNote !== '' ? mb_substr($amountNote, 0, self::MAX_AMOUNT_NOTE_LENGTH) : null,
            'id'    => $requestId,
        ]);
        return $stmt->rowCount() === 1;
    }

    // ------------------------------------------------------------------
    // Receipt retention (used by bin/purge_receipts.php)
    // ------------------------------------------------------------------

    /**
     * Receipt files that are safe to delete: the request is Paid AND
     * finance confirmed they downloaded the receipts.
     */
    public function listReceiptsReadyForPurge() {
        return $this->db->query(
            "SELECT li.id, li.receipt_path
             FROM reimbursement_line_items li
             JOIN reimbursement_requests r ON r.id = li.request_id
             WHERE r.status = 'Paid'
               AND r.receipts_downloaded_at IS NOT NULL
               AND li.receipt_path IS NOT NULL AND li.receipt_path <> ''"
        )->fetchAll();
    }

    /** Blank the stored path once its file is gone, so it is never retried or linked. */
    public function markReceiptPurged($lineItemId) {
        $stmt = $this->db->prepare(
            "UPDATE reimbursement_line_items SET receipt_path = '' WHERE id = :id"
        );
        $stmt->execute(['id' => (int) $lineItemId]);
    }

    /**
     * The transfer itself failed (bad account number, bounced UPI, etc).
     * This is a finance signal, not a rejection of the claim's substance —
     * it goes back to an admin/organizer to fix payment details or
     * otherwise resolve, NOT back to the applicant.
     */
    public function markPaymentFailed($requestId, $financeIdentifier, $notes) {
        $stmt = $this->db->prepare(
            "UPDATE reimbursement_requests
             SET status = 'Payment Failed', paid_by = :who, paid_at = NOW(), payment_notes = :notes
             WHERE id = :id AND status = 'Approved for Payment'"
        );
        $stmt->execute(['who' => $financeIdentifier, 'notes' => $notes, 'id' => $requestId]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Lightweight list of closed (Paid) requests for the "download receipts"
     * page — applicant, amount, when it was processed, and enough to link
     * to getPaidRequestForReceipt()'s PDF for each row. Deliberately doesn't
     * include payment_method, upi_id, bank details, or line items: this is
     * an index to click into a receipt from, not a place to read payment
     * details directly. Most recently paid first.
     *
     * total_amount_paise is the claim; paid_paise is what was actually paid.
     */
    public function listPaidForFinance() {
        return $this->db->query(
            "SELECT id, tracking_id, applicant_name, event_name, total_amount_paise,
                    COALESCE(paid_amount_paise, approved_amount_paise, total_amount_paise) AS paid_paise,
                    paid_by, paid_at
             FROM reimbursement_requests
             WHERE status = 'Paid'
             ORDER BY paid_at DESC"
        )->fetchAll();
    }

    /**
     * For the payment-confirmation PDF, generated on demand when a finance
     * officer wants it — never written to disk, streamed straight to the
     * browser (see views/finance/reimbursement_receipt.php). Scoped to
     * status = 'Paid' only — there's no "confirmation" for a request that
     * hasn't actually been paid.
     *
     * UPDATE: this now includes line items (category, description, amount —
     * receipt file paths are NOT included, this isn't a place to browse
     * uploaded files from), unlike listForFinanceQueue(), which stays
     * itemless. The distinction: listForFinanceQueue() is the *working*
     * queue finance acts on before a payment exists, where "how much and
     * where to send it" is genuinely all that's needed; this method backs
     * the *finished* receipt handed out afterward, where showing what the
     * payment covered is the point of the document.
     *
     * It also carries the approved/paid amounts and their reasons, so the
     * receipt can show claimed vs approved vs paid when they differ.
     * Internal notes are never included.
     */
    public function getPaidRequestForReceipt($requestId) {
        $stmt = $this->db->prepare(
            "SELECT id, tracking_id, applicant_name, email, event_name, event_date,
                    total_amount_paise,
                    approved_amount_paise, approved_amount_note,
                    paid_amount_paise, paid_amount_note,
                    payment_method, upi_id, bank_account_name,
                    bank_account_number_enc, bank_ifsc, payment_reference,
                    decided_by, decided_at, paid_by, paid_at
             FROM reimbursement_requests
             WHERE id = :id AND status = 'Paid'"
        );
        $stmt->execute(['id' => (int) $requestId]);
        $row = $stmt->fetch();

        if (!$row) {
            return null;
        }

        // Masked, not full — this becomes a standalone file a finance
        // officer can save, email, or print outside the app, so it gets the
        // same "last 4 digits" treatment a bank statement or receipt would
        // use, even though they already saw the full number once while
        // processing the payment.
        if ($row['bank_account_number_enc'] !== null) {
            $full = Crypto::decrypt($row['bank_account_number_enc']);
            $row['bank_account_number_masked'] = str_repeat('X', max(0, strlen($full) - 4)) . substr($full, -4);
        } else {
            $row['bank_account_number_masked'] = null;
        }
        unset($row['bank_account_number_enc']);

        $row['line_items'] = array_map(function ($item) {
            unset($item['receipt_path']);
            return $item;
        }, $this->getLineItems($row['id']));

        return $row;
    }
}
