<?php
require_once __DIR__ . '/../includes/crypto.php';
require_once __DIR__ . '/ReimbursementSubmission.php';
require_once __DIR__ . '/ReimbursementReview.php';
require_once __DIR__ . '/ReimbursementSendBack.php';
require_once __DIR__ . '/ReimbursementFinance.php';

/** Reimbursement Requests */
class ReimbursementModel {
    use ReimbursementSubmission;
    use ReimbursementReview;
    use ReimbursementSendBack;
    use ReimbursementFinance;

    /** Claims above this total must be paid by bank transfer; at or below, UPI is the default. */
    public const UPI_MAX_PAISE = 80000; // ₹800

    /** A claim is only valid if filed within this many days of the event. */
    public const CLAIM_WINDOW_DAYS = 5;

    /** Bounds for reviewer questions and applicant replies (same as internet support). */
    public const MIN_MESSAGE_LENGTH = 5;
    public const MAX_MESSAGE_LENGTH = 1000;

    /** Cap for an expense description edited from /member/request. */
    public const MAX_ITEM_DESCRIPTION_LENGTH = 500;

    /** Most expense lines one claim can have when it is edited and resubmitted. */
    public const MAX_ITEMS = 20;

    /** Longest reason a reviewer or finance may give for changing an amount. */
    public const MAX_AMOUNT_NOTE_LENGTH = 500;

    /** An applicant who doesn't answer a sent-back claim within this many days has it closed as unsuccessful. */
    public const INFO_EXPIRY_DAYS = 7;

    /** "Today" for the claim window is judged in India time, not server time. */
    private const CLAIM_TIMEZONE = 'Asia/Kolkata';

    private $db;

    public function __construct() {
        $this->db = DB::getInstance()->getConnection();
    }

    // Eligibility (informational only — see class docblock)

    /** True if accepted into any event or added to the eligibility list. */
    public function isEligible($email) {
        $email = strtolower(trim($email));

        $stmt = $this->db->prepare(
            "SELECT 1 FROM applications WHERE email = :email AND status = 'Accepted'"
        );
        $stmt->execute(['email' => $email]);
        if ($stmt->fetchColumn()) {
            return true;
        }

        $stmt = $this->db->prepare(
            "SELECT 1 FROM reimbursement_global_eligibility WHERE email = :email"
        );
        $stmt->execute(['email' => $email]);
        return (bool) $stmt->fetchColumn();
    }

    /** One spelling of an event name for storing and comparing. */
    public static function normalizeEventName($name) {
        return trim(preg_replace('/\s+/u', ' ', (string) $name));
    }

    /** True if this email already has a non-Rejected, non-Discarded request for THIS event name specifically. */
    public function hasOpenOrPaidRequest($email, $eventName) {
        $email = strtolower(trim($email));
        $eventName = self::normalizeEventName($eventName);

        $stmt = $this->db->prepare(
            "SELECT 1 FROM reimbursement_requests
             WHERE email = :email AND event_name = :event_name
               AND status NOT IN ('Rejected', 'Discarded')"
        );
        $stmt->execute(['email' => $email, 'event_name' => $eventName]);
        if ($stmt->fetchColumn()) {
            return true;
        }

        $others = $this->db->prepare(
            "SELECT event_name FROM reimbursement_requests
             WHERE email = :email AND status NOT IN ('Rejected', 'Discarded')"
        );
        $others->execute(['email' => $email]);
        $wanted = mb_strtolower($eventName);
        foreach ($others->fetchAll(PDO::FETCH_COLUMN) as $existing) {
            if (mb_strtolower(self::normalizeEventName($existing)) === $wanted) {
                return true;
            }
        }
        return false;
    }

    // Amounts

    /** What the applicant claimed (the sum of their line items). */
    public function claimedAmountPaise($requestId) {
        $stmt = $this->db->prepare("SELECT total_amount_paise FROM reimbursement_requests WHERE id = :id");
        $stmt->execute(['id' => (int) $requestId]);
        return (int) $stmt->fetchColumn();
    }

    /** What the reviewer approved: the claimed total unless they changed it. */
    public function approvedAmountPaise($requestId) {
        $stmt = $this->db->prepare(
            "SELECT COALESCE(approved_amount_paise, total_amount_paise)
             FROM reimbursement_requests WHERE id = :id"
        );
        $stmt->execute(['id' => (int) $requestId]);
        return (int) $stmt->fetchColumn();
    }

    /** For the public /track lookup. */
    public function getStatusForApplicant($trackingId, $email) {
        $stmt = $this->db->prepare(
            "SELECT tracking_id, event_name, event_date, total_amount_paise, status,
                    admin_notes, payment_reference, paid_at, created_at,
                    COALESCE(approved_amount_paise, total_amount_paise) AS approved_paise,
                    approved_amount_note, payment_fix,
                    COALESCE(paid_amount_paise, approved_amount_paise, total_amount_paise) AS paid_paise,
                    paid_amount_note
             FROM reimbursement_requests
             WHERE tracking_id = :tracking_id AND email = :email
               AND status <> 'Discarded'"
        );
        $stmt->execute([
            'tracking_id' => $trackingId,
            'email'       => strtolower(trim($email)),
        ]);

        return $stmt->fetch() ?: null;
    }

    /** Every reimbursement request this email has made, newest first, for the member dashboard. */
    public function listForMember($email) {
        $stmt = $this->db->prepare(
            "SELECT tracking_id, event_name, total_amount_paise, status, created_at,
                    COALESCE(approved_amount_paise, total_amount_paise) AS approved_paise,
                    CASE WHEN status = 'Paid'
                         THEN COALESCE(paid_amount_paise, approved_amount_paise, total_amount_paise)
                    END AS paid_paise
             FROM reimbursement_requests
             WHERE email = :email AND status <> 'Discarded'
             ORDER BY created_at DESC"
        );
        $stmt->execute(['email' => strtolower(trim($email))]);
        return $stmt->fetchAll();
    }

    /** For an APPLICANT looking up their own request by tracking ID. */
    public function getByTrackingId($trackingId) {
        $stmt = $this->db->prepare("SELECT * FROM reimbursement_requests WHERE tracking_id = :t");
        $stmt->execute(['t' => $trackingId]);
        $row = $stmt->fetch();
        if ($row) {
            unset($row['bank_account_number_enc']);
            $row['line_items'] = $this->getLineItems($row['id']);
        }
        return $row ?: null;
    }
}
