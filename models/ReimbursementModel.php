<?php
require_once __DIR__ . '/../includes/crypto.php';
require_once __DIR__ . '/ReimbursementSubmission.php';
require_once __DIR__ . '/ReimbursementReview.php';
require_once __DIR__ . '/ReimbursementSendBack.php';
require_once __DIR__ . '/ReimbursementFinance.php';

/**
 * DCW Engage - Reimbursement Requests
 *
 * Handles the applicant-facing submission (eligibility, server-computed
 * total, encrypted bank details) and the two-stage approval flow:
 *   - an ADMIN/ORGANIZER decides whether the claim is valid (Approved for
 *     Payment / Rejected / Discarded) — see reject() vs discard() below
 *   - FINANCE (which includes owners), a separate role, decides whether the
 *     transfer actually went through (Paid / Payment Failed) — see
 *     listForFinanceQueue(), which deliberately excludes line items and
 *     receipts. Finance needs to know how much and where to send it, not
 *     what was bought.
 *
 * AMOUNTS. Three figures can exist for one request:
 *   - claimed:  total_amount_paise, summed from the applicant's line items
 *   - approved: approved_amount_paise, set by the reviewer when approving.
 *               It may be below OR above the claimed total (for example when
 *               the claim was mistyped against the receipt), but a reason is
 *               then required. NULL means "approved as claimed"
 *               (see approvedAmountPaise()).
 *   - paid:     paid_amount_paise, set by finance when marking the request paid.
 *               NULL means "paid as approved" (older rows).
 * Whenever a figure differs from the one before it, a reason is stored
 * (approved_amount_note, paid_amount_note). Those reasons ARE shown to the
 * applicant; staff-only remarks live in internal_notes (InternalNoteModel).
 *
 * Send-back-as-draft: a reviewer may return a claim with a question
 * (requestInfo(): Submitted/Under Review -> Info Requested). The applicant
 * then sees the question plus their own editable claim
 * (getDraftForApplicant()), corrects it, adds a note and resubmits in one
 * step (resubmitDraft(): Info Requested -> Submitted). The applicant may
 * change the event name/date and, for the expenses, the category,
 * description, amount and receipt, and may add or remove expenses.
 * Payment details are never shown or changed from there, and receipt
 * PATHS are never handed to the applicant (only whether a receipt is on
 * file). While Info Requested, a claim can only be rejected or discarded;
 * it cannot be approved until it comes back. If the applicant does not
 * reply within INFO_EXPIRY_DAYS days, autoCloseStaleInfoRequests() (run
 * daily by bin/expire_info_requests.php) closes it as unsuccessful.
 *
 * The class is split by subject, one trait per file: ReimbursementSubmission, ReimbursementReview,
 * ReimbursementSendBack and ReimbursementFinance. Constants, eligibility, amounts and the applicant's
 * status lookups stay here.
 *
 * One global form now, not one per event: the applicant types the event
 * name themselves (event_name, free text) rather than this being scoped to
 * a specific row in `forms`. That's why nothing here takes a $formId or
 * $reimbursementFormId anymore, and why there's no join back to `forms` —
 * event_name lives directly on reimbursement_requests.
 *
 * isEligible() is no longer a submission gate — any verified email can
 * submit a request now. It stays here as an informational signal for the
 * admin/organizer review queue (see listForAdminReview()'s use of it in
 * reimbursement_review.php), so a reviewer can see at a glance whether a
 * request came from someone with a prior accepted application or an
 * explicit allowlist entry, versus someone with neither — the latter is
 * exactly the case discard() exists for.
 */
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

    // ------------------------------------------------------------------
    // Eligibility (informational only — see class docblock)
    // ------------------------------------------------------------------

    /**
     * True if either: accepted into ANY event's application process
     * (status = 'Accepted' on any form), or an owner/organizer explicitly
     * added this email to the global eligibility list. No longer used to
     * block submission — see class docblock — but still useful context for
     * whoever is reviewing the claim.
     */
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

    /**
     * One spelling of an event name for storing and comparing: trimmed, and any run of whitespace
     * (spaces, tabs, line breaks, non-breaking spaces) collapsed to a single space. Without this,
     * "Wiki Meetup" and "Wiki  Meetup" counted as two different events.
     */
    public static function normalizeEventName($name) {
        return trim(preg_replace('/\s+/u', ' ', (string) $name));
    }

    /**
     * True if this email already has a non-Rejected, non-Discarded request
     * for THIS event name specifically. Scoped per (email, event_name)
     * rather than globally per email, since the same person can legitimately
     * claim reimbursement for two different events they attended — the
     * duplicate-payment risk this guards against is filing twice for the
     * *same* event, not ever submitting more than once at all.
     *
     * Names are compared after normalizeEventName(). Requests saved before names were normalized can
     * still hold doubled spaces, so the member's other open requests are compared the same way.
     */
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

    // ------------------------------------------------------------------
    // Amounts
    // ------------------------------------------------------------------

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

    /**
     * For the public /track lookup. Requires BOTH the tracking ID and the
     * email it was submitted with — same reasoning as
     * ApplicationModel::getApplicationByTrackingIdAndEmail(): a tracking ID
     * alone is unguessable, but an email address often isn't a secret, so
     * the pair is what keeps a single leaked/guessed value from being
     * enough to pull up someone's request.
     *
     * Status-only, deliberately: no payment_method, upi_id, bank_account_*,
     * or bank_ifsc. An applicant checking on their own request doesn't need
     * those echoed back, and payment_reference is only ever surfaced once
     * Paid — that's on your own successful payment, not a preview of it.
     *
     * approved_paise / paid_paise always hold a figure (falling back to the
     * claimed total) so callers can compare them; the page decides when each
     * is meaningful for the current status. The two *_amount_note columns are
     * the reasons the applicant is meant to see. Staff-only internal notes
     * are never selected here.
     *
     * Excludes 'Discarded' requests on purpose — see discard()'s docblock.
     * A discarded request must look exactly like "no record found" here,
     * the same way it never generates a notification.
     */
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

    /**
     * Every reimbursement request this email has made, newest first, for
     * the member dashboard. Same privacy rules as getStatusForApplicant():
     * no payment details and no line items, and Discarded requests are left
     * out so they look like "no record".
     *
     * paid_paise is only filled once the request is Paid; it is NULL before that.
     */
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

    /**
     * For an APPLICANT looking up their own request by tracking ID — this
     * is the one place payment fields are legitimately returned in full,
     * since it's the applicant's own data. Never call this from an
     * admin/organizer/finance-facing view; those go through
     * listForAdminReview() or listForFinanceQueue() instead, which are
     * scoped to what each role should see.
     */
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
