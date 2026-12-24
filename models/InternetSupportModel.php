<?php
require_once __DIR__ . '/../includes/crypto.php';
require_once __DIR__ . '/../includes/app_log.php';
require_once __DIR__ . '/InternetSupportSubmission.php';
require_once __DIR__ . '/InternetSupportReview.php';
require_once __DIR__ . '/InternetSupportSendBack.php';
require_once __DIR__ . '/InternetSupportFinance.php';

/**
 * DCW Engage - Internet Support Requests
 *
 * A volunteer asks for help paying for a data pack. The flow, and who may
 * move a request at each step:
 *
 *   Submitted --(support reviewer)--> Approved for Support | Rejected | Discarded
 *   Approved for Support --(finance)--> Awaiting Receipt | Recharge Failed | Submitted (sent back to review)
 *   Recharge Failed --(support reviewer)--> Approved for Support | Rejected | Discarded
 *   Submitted --(support reviewer)--> Info Requested --(applicant, via /member/request)--> Submitted
 *   Info Requested --(support reviewer)--> Rejected | Discarded (applicant never replied)
 *   Awaiting Receipt --(applicant, via /member/request)--> Receipt Submitted
 *   Receipt Submitted --(finance)--> Closed | Awaiting Receipt (receipt bounced)
 *   Awaiting Receipt --(finance, with a reason)--> Closed Without Receipt (applicant never uploaded one)
 *
 * "Closed Without Receipt" is the way out for a recharge whose receipt never comes. The money has
 * already moved, so it is NOT a discard or a rejection: it is a final state like Closed, the applicant
 * is told, and the reason is kept in the internal notes and the audit log. There is no automatic expiry,
 * because closing a request whose money has moved is a finance decision. The finance queue lists every
 * request in Awaiting Receipt and flags the ones waiting longer than RECEIPT_OVERDUE_DAYS.
 *
 * AMOUNTS. Three figures can exist for one request:
 *   - requested: package_price_paise, typed by the applicant
 *   - approved:  approved_amount_paise, set by the reviewer when approving.
 *                NULL means "approved as requested" (see approvedAmountPaise()).
 *   - paid:      paid_amount_paise, set by finance when marking the recharge done.
 *                NULL means "recharged as approved" (older rows).
 * Whenever a figure differs from the one before it, a reason is stored
 * (approved_amount_note, paid_amount_note). Those reasons ARE shown to the
 * applicant; staff-only remarks live in internal_notes (InternalNoteModel).
 *
 * PACK END DATE. On the request form the applicant says when their CURRENT pack ends
 * (current_pack_ends_on; required for new requests, NULL on older ones). The programme
 * usually wants requests at least PREFERRED_NOTICE_DAYS ahead of that date: shorter
 * notice is flagged to the reviewers (see packEndNoticeDays()) but never blocks a
 * request. Finance sees the date in the recharge queue, soonest first.
 *
 * WIKIMEDIA USERNAME. When a request is made, the caller passes the member's VERIFIED username
 * (from member_profile, see MemberProfileModel). It is stored on the request for reviewers.
 * It is NOT editable afterwards: when a request is sent back ("Info Requested"), the applicant
 * can change their other answers but not the username, so an unverified account cannot be
 * swapped in by answering a reviewer.
 *
 * "Info Requested" sends the request back to the applicant AS A DRAFT: on
 * /member/request they see the reviewer's question and an editable copy of what they
 * submitted (getDraftForApplicant()), correct anything that is wrong, add a note and
 * resubmit in one step (resubmitDraft()). Only the Wikimedia username and the
 * staff-verified eligibility answers (Conversation Hours, technical status) are locked.
 * The phone number is shown MASKED; leaving it blank keeps the current number, and a
 * changed number is flagged to the reviewers in the thread as "changed" (never printed).
 *
 * Same conventions as ReimbursementModel: every transition is a conditional
 * UPDATE that re-checks the current status and reports success via
 * rowCount() === 1, so a double click or two people acting at once can never
 * move a request twice. Views must treat a false return as "someone else got
 * there first".
 *
 * What each role may see is enforced in the SELECT lists, not the markup:
 *   - reviewers: reason, eligibility answers and package, never the phone number
 *   - finance:   phone and package, never the reason or eligibility answers
 * A column that is fetched but not printed can still leak through a later
 * template change or an error trace.
 *
 * Discard is silent, as with reimbursements: no email, and a discarded
 * request looks identical to "no record found" for the applicant.
 */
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

    // ------------------------------------------------------------------
    // Settings (single row, id = 1)
    // ------------------------------------------------------------------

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

    // ------------------------------------------------------------------
    // Amounts
    // ------------------------------------------------------------------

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

    // ------------------------------------------------------------------
    // Applicant (signed-in member; tracking ID + email pair)
    // ------------------------------------------------------------------

    /**
     * Status-only view. No phone number, no reason, no internal notes except
     * admin_notes (shown on rejection, as with reimbursements) and
     * finance_notes (shown only so the applicant knows why a receipt was
     * sent back). 'Discarded' is excluded: it must look like "no record".
     *
     * approved_paise / paid_paise always hold a figure (falling back to the
     * requested price) so callers can compare them; the page decides when
     * each is meaningful for the current status. The two *_amount_note
     * columns are the reasons the applicant is meant to see. Staff-only
     * internal notes are never selected here.
     */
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

    /**
     * Every request this email has made, newest first, for the member
     * dashboard. Same privacy rules as getStatusForApplicant(): no phone,
     * no reason, no internal notes, and Discarded requests are left out so
     * they look like "no record".
     *
     * paid_paise is only filled once money has moved (recharge done); it is
     * NULL before that.
     */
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

    /**
     * Attach the uploaded receipt. Only works while the request is
     * 'Awaiting Receipt' AND the tracking ID + email pair match, so the
     * upload link can't be used by someone who only knows one of them.
     * Call FileUploader AFTER confirming the request is in that state, and
     * unlink the file if this returns false.
     */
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

    // ------------------------------------------------------------------
    // Notifications
    // ------------------------------------------------------------------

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

    // ------------------------------------------------------------------
    // Receipt retention (for a bin/purge_internet_receipts.php, same shape
    // as bin/purge_receipts.php)
    // ------------------------------------------------------------------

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
