<?php
require_once __DIR__ . '/../includes/crypto.php';
require_once __DIR__ . '/../includes/app_log.php';
require_once __DIR__ . '/InternetSupportSubmission.php';
require_once __DIR__ . '/InternetSupportReview.php';
require_once __DIR__ . '/InternetSupportSendBack.php';
require_once __DIR__ . '/InternetSupportFinance.php';

/** Internet Support Requests */
class InternetSupportModel {
    use InternetSupportSubmission;
    use InternetSupportReview;
    use InternetSupportSendBack;
    use InternetSupportFinance;

    public const MIN_REASON_LENGTH = 15;
    public const MAX_REASON_LENGTH = 1000;

    /** Bounds for the "contributions" and "plans" answers. */
    public const MIN_NARRATIVE_LENGTH = 30;
    public const MAX_NARRATIVE_LENGTH = 2000;

    /** Bounds for reviewer questions and applicant replies. */
    public const MIN_MESSAGE_LENGTH = 5;
    public const MAX_MESSAGE_LENGTH = 1000;

    /** The notice the programme usually wants: apply at least this many days before the current pack ends. */
    public const PREFERRED_NOTICE_DAYS = 7;

    /** Accepted range for "when does your current pack end": this many days back / ahead of today. */
    public const PACK_END_MAX_PAST_DAYS  = 30;
    public const PACK_END_MAX_AHEAD_DAYS = 90;

    /** Longest reason a reviewer or finance may give for changing an amount. */
    public const MAX_AMOUNT_NOTE_LENGTH = 500;

    /** One request per email per this many days (rejected/discarded ones don't count). Policy default: change freely. */
    public const MIN_DAYS_BETWEEN_REQUESTS = 30;

    /** Final status for a recharged request whose applicant never uploaded a receipt. Fits status varchar(30). */
    public const CLOSED_WITHOUT_RECEIPT = 'Closed Without Receipt';

    /** Statuses in which the recharge has been paid. Used wherever "money has moved" matters. */
    public const MONEY_MOVED_STATUSES = ['Awaiting Receipt', 'Receipt Submitted', 'Closed', self::CLOSED_WITHOUT_RECEIPT];

    /** Finance flags a request as overdue once it has waited this many days for the receipt. */
    public const RECEIPT_OVERDUE_DAYS = 30;

    /** Longest reason finance can give for closing without a receipt. */
    public const MAX_CLOSE_REASON_LENGTH = 1000;

    private $db;

    public function __construct() {
        $this->db = DB::getInstance()->getConnection();
    }

    // Settings (single row, id = 1)

    public function getSettings() {
        $row = $this->db->query(
            "SELECT is_active, max_amount_paise FROM internet_settings WHERE id = 1"
        )->fetch();
        return $row ?: null;
    }

    /** True when the programme is switched on. A missing settings row counts as closed. */
    public function isOpen() {
        $settings = $this->getSettings();
        return $settings && (int) $settings['is_active'] === 1;
    }

    // Amounts

    /** What the applicant asked for (the pack price they typed). */
    public function requestedAmountPaise($requestId) {
        $stmt = $this->db->prepare("SELECT package_price_paise FROM internet_requests WHERE id = :id");
        $stmt->execute(['id' => (int) $requestId]);
        return (int) $stmt->fetchColumn();
    }

    /** What the reviewer approved: the requested price unless they changed it. */
    public function approvedAmountPaise($requestId) {
        $stmt = $this->db->prepare(
            "SELECT COALESCE(approved_amount_paise, package_price_paise)
             FROM internet_requests WHERE id = :id"
        );
        $stmt->execute(['id' => (int) $requestId]);
        return (int) $stmt->fetchColumn();
    }

    // Applicant (signed-in member; tracking ID + email pair)

    /** Status-only view. */
    public function getStatusForApplicant($trackingId, $email) {
        $stmt = $this->db->prepare(
            "SELECT tracking_id, operator, package_name, package_price_paise, status,
                    admin_notes, finance_notes, recharge_reference, created_at,
                    COALESCE(approved_amount_paise, package_price_paise) AS approved_paise,
                    approved_amount_note,
                    COALESCE(paid_amount_paise, approved_amount_paise, package_price_paise) AS paid_paise,
                    paid_amount_note
             FROM internet_requests
             WHERE tracking_id = :tracking_id AND email = :email
               AND status <> 'Discarded'"
        );
        $stmt->execute([
            'tracking_id' => $trackingId,
            'email'       => strtolower(trim($email)),
        ]);
        return $stmt->fetch() ?: null;
    }

    /** Every request this email has made, newest first, for the member dashboard. */
    public function listForMember($email) {
        $stmt = $this->db->prepare(
            "SELECT tracking_id, package_name, package_price_paise, status, created_at,
                    COALESCE(approved_amount_paise, package_price_paise) AS approved_paise,
                    CASE WHEN status IN ('Awaiting Receipt', 'Receipt Submitted', 'Closed', 'Closed Without Receipt')
                         THEN COALESCE(paid_amount_paise, approved_amount_paise, package_price_paise)
                    END AS paid_paise
             FROM internet_requests
             WHERE email = :email AND status <> 'Discarded'
             ORDER BY created_at DESC"
        );
        $stmt->execute(['email' => strtolower(trim($email))]);
        return $stmt->fetchAll();
    }

    /** Attach the uploaded receipt. */
    public function submitReceipt($trackingId, $email, $receiptPath) {
        $stmt = $this->db->prepare(
            "UPDATE internet_requests
             SET status = 'Receipt Submitted', receipt_path = :path,
                 receipt_submitted_at = NOW(), finance_notes = NULL
             WHERE tracking_id = :tracking_id AND email = :email AND status = 'Awaiting Receipt'"
        );
        $stmt->execute([
            'path'        => $receiptPath,
            'tracking_id' => $trackingId,
            'email'       => strtolower(trim($email)),
        ]);
        return $stmt->rowCount() === 1;
    }

    // Notifications

    /** Context for sending the matching email right after a transition. */
    public function getForNotification($requestId) {
        $stmt = $this->db->prepare(
            "SELECT id, tracking_id, applicant_name, email, operator, package_name,
                    status, recharge_reference
             FROM internet_requests WHERE id = :id"
        );
        $stmt->execute(['id' => (int) $requestId]);
        return $stmt->fetch() ?: null;
    }

    // Receipt retention (for a bin/purge_internet_receipts.php, same shape as bin/purge_receipts.php)

    public function listReceiptsReadyForPurge() {
        return $this->db->query(
            "SELECT id, receipt_path FROM internet_requests
             WHERE status = 'Closed'
               AND receipts_downloaded_at IS NOT NULL
               AND receipt_path <> ''"
        )->fetchAll();
    }

    public function markReceiptPurged($requestId) {
        $stmt = $this->db->prepare("UPDATE internet_requests SET receipt_path = '' WHERE id = :id");
        $stmt->execute(['id' => (int) $requestId]);
    }
}
