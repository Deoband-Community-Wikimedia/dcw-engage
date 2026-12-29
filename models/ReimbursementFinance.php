<?php
/** Reimbursements: payment, receipts and retention. */
trait ReimbursementFinance
{
    // Finance (includes owners): payment execution (did the transfer go through?)

    /** Only payment details and receipt files, for finance. */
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

    /** One request with the details needed to notify the applicant. */
    public function getForNotification($requestId) {
        $stmt = $this->db->prepare(
            "SELECT id, tracking_id, applicant_name, email, event_name, status
             FROM reimbursement_requests WHERE id = :id"
        );
        $stmt->execute(['id' => $requestId]);
        return $stmt->fetch() ?: null;
    }

    /** $receiptsDownloaded: finance confirmed they saved the receipts. */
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

    // Receipt retention (used by bin/purge_receipts.php)

    /** Receipt files that are safe to delete: the request is Paid AND finance confirmed they downloaded the receipts. */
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

    /** The transfer itself failed (bad account number, bounced UPI, etc). */
    public function markPaymentFailed($requestId, $financeIdentifier, $notes) {
        $stmt = $this->db->prepare(
            "UPDATE reimbursement_requests
             SET status = 'Payment Failed', paid_by = :who, paid_at = NOW(), payment_notes = :notes
             WHERE id = :id AND status = 'Approved for Payment'"
        );
        $stmt->execute(['who' => $financeIdentifier, 'notes' => $notes, 'id' => $requestId]);
        return $stmt->rowCount() === 1;
    }

    /** Lightweight list of closed requests for the "download receipts" page. */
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

    /** For the payment-confirmation PDF, generated on demand when a finance officer wants it. */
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

        // Masked, not full — this becomes a standalone file a finance officer can save, email, or print outside the app.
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
