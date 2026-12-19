<?php
require_once __DIR__ . '/../includes/crypto.php';
require_once __DIR__ . '/../includes/app_log.php';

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
    // Submission
    // ------------------------------------------------------------------

    /**
     * Accepts 9876543210, +91 98765 43210, 098765-43210 etc. and returns the
     * bare 10-digit Indian mobile number, or null if it isn't one.
     */
    private static function normalizePhone($raw) {
        $p = preg_replace('/[\s\-]/', '', (string) $raw);
        if (preg_match('/^(?:\+91|91|0)?([6-9]\d{9})$/', $p, $m)) {
            return $m[1];
        }
        return null;
    }

    /**
     * True if this email has a request that hasn't reached a final state.
     */
    public function hasOpenRequest($email) {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM internet_requests
             WHERE email = :email AND status NOT IN ('Rejected', 'Discarded', 'Closed', 'Closed Without Receipt')"
        );
        $stmt->execute(['email' => strtolower(trim($email))]);
        return (bool) $stmt->fetchColumn();
    }

    private function hasRecentRequest($email) {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM internet_requests
             WHERE email = :email AND status NOT IN ('Rejected', 'Discarded')
               AND created_at > (NOW() - INTERVAL :days DAY)"
        );
        $stmt->execute([
            'email' => strtolower(trim($email)),
            'days'  => (int) self::MIN_DAYS_BETWEEN_REQUESTS,
        ]);
        return (bool) $stmt->fetchColumn();
    }

    // ------------------------------------------------------------------
    // Field cleaners shared by the edit-on-resubmit flow
    // ------------------------------------------------------------------

    private function cleanOperator($v) {
        $v = trim(preg_replace('/\s+/', ' ', (string) $v));
        if ($v === '' || mb_strlen($v) > 50) {
            throw new \InvalidArgumentException('Please enter your mobile operator (50 characters max).');
        }
        return $v;
    }

    private function cleanPackageName($v) {
        $v = trim(preg_replace('/\s+/', ' ', (string) $v));
        if (mb_strlen($v) < 3 || mb_strlen($v) > 120) {
            throw new \InvalidArgumentException('Please describe the pack you need, e.g. "1.5 GB/day, 28 days" (3 to 120 characters).');
        }
        return $v;
    }

    private function cleanAmountPaise($v) {
        $v = trim((string) $v);
        if (!preg_match('/^\d{1,6}(\.\d{1,2})?$/', $v) || (float) $v <= 0) {
            throw new \InvalidArgumentException('Please enter the pack price as a positive amount, e.g. 299.');
        }
        $paise = (int) round(((float) $v) * 100);
        $settings = $this->getSettings();
        $maxPaise = $settings ? (int) $settings['max_amount_paise'] : 0;
        if ($maxPaise > 0 && $paise > $maxPaise) {
            throw new \InvalidArgumentException('Requests are limited to Rs ' . number_format($maxPaise / 100) . '. Please choose a smaller pack.');
        }
        return $paise;
    }

    private function cleanValidityDays($v) {
        $v = trim((string) $v);
        if ($v === '') return null;
        if (ctype_digit($v) && (int) $v >= 1 && (int) $v <= 365) return (int) $v;
        throw new \InvalidArgumentException('Validity must be a whole number of days between 1 and 365, or left blank.');
    }

    /**
     * Organisers can't know in advance which pack a volunteer needs, so the
     * operator, plan and amount are all stated by the applicant and are
     * UNVERIFIED. Reviewers judge whether the amount is reasonable (and may
     * approve a different amount); finance confirms the operator's real price
     * when doing the recharge (and may recharge a different amount).
     *
     * Eligibility rule: an applicant who is actively contributing to DCW technical
     * projects is eligible outright; everyone else needs BOTH 80+ manual edits in the
     * past month AND attendance at the last 3 Conversation Hours.
     *
     * The edits answer is self-declared. The Conversation Hour and technical answers are
     * NEVER taken from the caller: they are always looked up here from the staff records using
     * 'member_id', whatever the form posted. A caller that does not pass 'member_id' is
     * refused, so no entry point can skip the check. With fewer than 3 sessions logged,
     * nobody qualifies by attendance.
     *
     * @param string $email        the signed-in member's email
     * @param string $amountRupees e.g. "299" or "299.50"
     * @param mixed  $validityDays optional whole days, '' for none
     * @param array  $eligibility  keys: wikimedia_username (the member's VERIFIED username, from member_profile),
     *                             member_id (the signed-in member's Member ID; required),
     *                             edits_80 ('yes'|'no'; attended_ch / tech_contributor are ignored: the staff records decide),
     *                             contributions, plans (free text), pack_ends_on ('YYYY-MM-DD': when the
     *                             applicant's current pack ends; required)
     * @throws \InvalidArgumentException on any validation failure
     * @return array ['id' => int, 'tracking_id' => string]
     */
    public function createRequest($email, $applicantName, $phone, $operator, $packageName, $amountRupees, $validityDays, $reason, array $eligibility = []) {
        $settings = $this->getSettings();
        if (!$settings || (int) $settings['is_active'] !== 1) {
            throw new \InvalidArgumentException('Internet support requests are closed right now.');
        }

        $email = strtolower(trim($email));
        $applicantName = trim($applicantName);
        $operator = trim(preg_replace('/\s+/', ' ', (string) $operator));
        $packageName = trim(preg_replace('/\s+/', ' ', (string) $packageName));
        $reason = trim($reason);

        if ($applicantName === '') {
            throw new \InvalidArgumentException('Please enter your name.');
        }
        if (mb_strlen($applicantName) > 255) {
            throw new \InvalidArgumentException('Name is too long (255 characters max).');
        }

        $phoneNormalized = self::normalizePhone($phone);
        if ($phoneNormalized === null) {
            throw new \InvalidArgumentException('Please enter a valid 10-digit Indian mobile number.');
        }

        if ($operator === '' || mb_strlen($operator) > 50) {
            throw new \InvalidArgumentException('Please enter your mobile operator (50 characters max).');
        }
        if (mb_strlen($packageName) < 3 || mb_strlen($packageName) > 120) {
            throw new \InvalidArgumentException('Please describe the pack you need, e.g. "1.5 GB/day, 28 days" (3 to 120 characters).');
        }

        $amountRupees = trim((string) $amountRupees);
        if (!preg_match('/^\d{1,6}(\.\d{1,2})?$/', $amountRupees) || (float) $amountRupees <= 0) {
            throw new \InvalidArgumentException('Please enter the pack price as a positive amount, e.g. 299.');
        }
        $amountPaise = (int) round(((float) $amountRupees) * 100);
        $maxPaise = (int) $settings['max_amount_paise'];
        if ($amountPaise > $maxPaise) {
            throw new \InvalidArgumentException('Requests are limited to Rs ' . number_format($maxPaise / 100) . '. Please choose a smaller pack.');
        }

        $validityDays = trim((string) $validityDays);
        if ($validityDays === '') {
            $validity = null;
        } elseif (ctype_digit($validityDays) && (int) $validityDays >= 1 && (int) $validityDays <= 365) {
            $validity = (int) $validityDays;
        } else {
            throw new \InvalidArgumentException('Validity must be a whole number of days between 1 and 365, or left blank.');
        }

        $len = mb_strlen($reason);
        if ($len < self::MIN_REASON_LENGTH) {
            throw new \InvalidArgumentException('Please tell us a little more about why you need this.');
        }
        if ($len > self::MAX_REASON_LENGTH) {
            throw new \InvalidArgumentException('Reason is too long (' . self::MAX_REASON_LENGTH . ' characters max).');
        }

        // --- When the current pack ends (short notice is flagged to reviewers, never blocked) ---
        $packEndsOn = $this->cleanPackEndDate($eligibility['pack_ends_on'] ?? '');

        // --- Wikimedia username (lets reviewers check edits on XTools etc.) ---
        // The caller passes the member's verified profile username; this is a last safety check.
        $wikiUser = trim(preg_replace('/\s+/', ' ', str_replace('_', ' ', (string) ($eligibility['wikimedia_username'] ?? ''))));
        $wikiUser = preg_replace('/^User:\s*/i', '', $wikiUser);
        if ($wikiUser === '') {
            throw new \InvalidArgumentException('Please enter your Wikimedia username.');
        }
        if (strlen($wikiUser) > 255 || preg_match('/[#<>\[\]|{}\/@]/', $wikiUser)) {
            throw new \InvalidArgumentException('That doesn\'t look like a valid Wikimedia username. Enter the username only, without "User:" or a link.');
        }

        // --- Eligibility ---
        $yesNo = function ($key) use ($eligibility) {
            $v = $eligibility[$key] ?? '';
            return in_array($v, ['yes', 'no'], true) ? $v : null;
        };
        $edits80     = $yesNo('edits_80');
        $attendedCH  = $yesNo('attended_ch');
        $techContrib = $yesNo('tech_contributor');

        // The Conversation Hour and technical answers ALWAYS come from the staff records, never from
        // the caller. This runs here (not only on the page) so no entry point can get around it, and
        // it fails closed: no Member ID, or a lookup error, means no request.
        require_once __DIR__ . '/CommunityRecordsModel.php';
        $memberId = strtoupper(trim((string) ($eligibility['member_id'] ?? '')));
        if ($memberId === '') {
            throw new \InvalidArgumentException('Please make internet support requests from the member support page while signed in.');
        }
        $check = (new CommunityRecordsModel())->eligibilityFor($memberId, trim((string) ($eligibility['wikimedia_username'] ?? '')));
        $attendedCH  = !empty($check['attended_ch']) ? 'yes' : 'no';
        $techContrib = !empty($check['tech']) ? 'yes' : 'no';

        if ($edits80 === null || $attendedCH === null || $techContrib === null) {
            throw new \InvalidArgumentException('Please answer all the eligibility questions.');
        }

        // Active technical contributors skip the edit-count and Conversation Hour criteria.
        if ($techContrib !== 'yes' && !($edits80 === 'yes' && $attendedCH === 'yes')) {
            throw new \InvalidArgumentException(
                "Sorry, you're not eligible for internet support right now. To qualify you need 80+ manual edits "
                . "in the past month and attendance at the last 3 DCW Conversation Hours, "
                . "or be actively contributing to DCW technical projects."
            );
        }

        $contributions = trim((string) ($eligibility['contributions'] ?? ''));
        $plans         = trim((string) ($eligibility['plans'] ?? ''));
        foreach ([$contributions, $plans] as $text) {
            $n = mb_strlen($text);
            if ($n < self::MIN_NARRATIVE_LENGTH || $n > self::MAX_NARRATIVE_LENGTH) {
                throw new \InvalidArgumentException(
                    'Please answer both questions about your contributions and plans ('
                    . self::MIN_NARRATIVE_LENGTH . ' to ' . self::MAX_NARRATIVE_LENGTH . ' characters each).'
                );
            }
        }

        if ($this->hasOpenRequest($email)) {
            throw new \InvalidArgumentException('You already have an internet support request in progress. You can follow it from your dashboard.');
        }
        if ($this->hasRecentRequest($email)) {
            throw new \InvalidArgumentException('Internet support can be requested once every ' . self::MIN_DAYS_BETWEEN_REQUESTS . ' days.');
        }

        $trackingId = $this->generateTrackingId();

        $stmt = $this->db->prepare(
            "INSERT INTO internet_requests
                (tracking_id, email, applicant_name, phone_enc,
                 operator, package_name, package_price_paise, package_validity_days, reason,
                 wikimedia_username, edits_80, attended_ch, tech_contributor, contributions, plans,
                 current_pack_ends_on)
             VALUES
                (:tracking_id, :email, :name, :phone_enc,
                 :operator, :package_name, :price, :validity, :reason,
                 :wikimedia_username, :edits_80, :attended_ch, :tech_contributor, :contributions, :plans,
                 :pack_ends)"
        );
        $stmt->execute([
            'tracking_id'      => $trackingId,
            'email'            => $email,
            'name'             => $applicantName,
            'phone_enc'        => Crypto::encrypt($phoneNormalized),
            'operator'         => $operator,
            'package_name'     => $packageName,
            'price'            => $amountPaise,
            'validity'         => $validity,
            'reason'           => $reason,
            'wikimedia_username' => $wikiUser,
            'edits_80'         => $edits80 === 'yes' ? 1 : 0,
            'attended_ch'      => $attendedCH === 'yes' ? 1 : 0,
            'tech_contributor' => $techContrib === 'yes' ? 1 : 0,
            'contributions'    => $contributions,
            'plans'            => $plans,
            'pack_ends'        => $packEndsOn,
        ]);

        return ['id' => (int) $this->db->lastInsertId(), 'tracking_id' => $trackingId];
    }

    private function generateTrackingId() {
        for ($i = 0; $i < 5; $i++) {
            $candidate = 'IS-' . strtoupper(bin2hex(random_bytes(4)));
            $stmt = $this->db->prepare("SELECT 1 FROM internet_requests WHERE tracking_id = :t");
            $stmt->execute(['t' => $candidate]);
            if (!$stmt->fetchColumn()) {
                return $candidate;
            }
        }
        throw new \RuntimeException('Could not generate a unique tracking ID after 5 attempts.');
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

    // ------------------------------------------------------------------
    // Reviewer <-> applicant messages ("Info Requested")
    //
    // The applicant only ever sees "DCW reviewer". The reviewer's identifier
    // is stored for audit and is deliberately NOT in any applicant-facing
    // SELECT.
    // ------------------------------------------------------------------

    private function cleanMessage($message) {
        $message = trim((string) $message);
        $len = mb_strlen($message);
        if ($len < self::MIN_MESSAGE_LENGTH) {
            throw new \InvalidArgumentException('Please write a little more.');
        }
        if ($len > self::MAX_MESSAGE_LENGTH) {
            throw new \InvalidArgumentException('Message is too long (' . self::MAX_MESSAGE_LENGTH . ' characters max).');
        }
        return $message;
    }

    private function insertMessage($requestId, $sender, $author, $body) {
        $stmt = $this->db->prepare(
            "INSERT INTO internet_request_messages (request_id, sender, author, body)
             VALUES (:rid, :sender, :author, :body)"
        );
        $stmt->execute([
            'rid'    => (int) $requestId,
            'sender' => $sender,
            'author' => $author,
            'body'   => $body,
        ]);
    }

    /**
     * Reviewer needs more input. Moves Submitted -> Info Requested and stores
     * the question in one transaction. Returns false if the request wasn't
     * 'Submitted' (someone else got there first). The caller should email the
     * applicant a "please check your request" nudge WITHOUT the message text.
     *
     * @throws \InvalidArgumentException if the message is too short or long
     */
    public function requestInfo($requestId, $reviewerIdentifier, $message) {
        $message = $this->cleanMessage($message);

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "UPDATE internet_requests SET status = 'Info Requested'
                 WHERE id = :id AND status = 'Submitted'"
            );
            $stmt->execute(['id' => (int) $requestId]);
            if ($stmt->rowCount() !== 1) {
                $this->db->rollBack();
                return false;
            }

            $this->insertMessage($requestId, 'reviewer', $reviewerIdentifier, $message);
            $this->db->commit();
            return true;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Applicant answers (tracking ID + email pair) WITHOUT editing
     * anything. Moves Info Requested -> Submitted so it returns to the
     * reviewers' queue. Returns false if the pair doesn't match or the
     * request isn't waiting on them.
     *
     * /member/request now uses resubmitDraft() instead, which also saves corrected
     * answers. This stays for any caller that only wants to send a reply.
     *
     * @throws \InvalidArgumentException if the message is too short or long
     */
    public function replyToInfoRequest($trackingId, $email, $message) {
        $message = $this->cleanMessage($message);

        $this->db->beginTransaction();
        try {
            $find = $this->db->prepare(
                "SELECT id FROM internet_requests
                 WHERE tracking_id = :t AND email = :email AND status = 'Info Requested'
                 FOR UPDATE"
            );
            $find->execute(['t' => $trackingId, 'email' => strtolower(trim($email))]);
            $id = $find->fetchColumn();
            if ($id === false) {
                $this->db->rollBack();
                return false;
            }

            $update = $this->db->prepare(
                "UPDATE internet_requests SET status = 'Submitted'
                 WHERE id = :id AND status = 'Info Requested'"
            );
            $update->execute(['id' => (int) $id]);
            if ($update->rowCount() !== 1) {
                $this->db->rollBack();
                return false;
            }

            $this->insertMessage($id, 'applicant', null, $message);
            $this->db->commit();
            return true;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    // ------------------------------------------------------------------
    // Send-back-as-draft: the applicant edits their own answers
    // ------------------------------------------------------------------

    /**
     * Once the Conversation Hour / technical-list check is live, an applicant cannot change the
     * attended_ch or tech_contributor answers when resubmitting. They stay as stored on the request,
     * whatever the form posts. (edits_80 stays editable: reviewers check it on the contributions link.)
     */
    private function withLockedEligibility($trackingId, $email, array $answers) {
        $stmt = $this->db->prepare(
            "SELECT attended_ch, tech_contributor FROM internet_requests
             WHERE tracking_id = :t AND email = :email AND status = 'Info Requested'"
        );
        $stmt->execute(['t' => $trackingId, 'email' => strtolower(trim($email))]);
        $row = $stmt->fetch();
        if (!$row) {
            return $answers;   // resubmitDraft() will return false for this pair
        }
        // NULL = a request from before the eligibility questions existed: leave as posted.
        if ($row['attended_ch'] !== null)      $answers['attended_ch']      = (int) $row['attended_ch'] === 1 ? 'yes' : 'no';
        if ($row['tech_contributor'] !== null) $answers['tech_contributor'] = (int) $row['tech_contributor'] === 1 ? 'yes' : 'no';
        return $answers;
    }

    /**
     * Same rules as createRequest() for everything an applicant may edit when a request is
     * sent back. NOT editable here: the Wikimedia username (verified profile) and, via
     * withLockedEligibility(), attended_ch / tech_contributor.
     *
     * @param string|null $storedPackEnds the date currently on the request (kept as-is if unchanged)
     * @throws \InvalidArgumentException
     * @return array normalised values, eligibility flags as 1/0; 'phone' is null when unchanged
     */
    private function cleanEditableAnswers(array $in, $storedPackEnds = null) {
        $name = trim((string) ($in['applicant_name'] ?? ''));
        if ($name === '') {
            throw new \InvalidArgumentException('Please enter your name.');
        }
        if (mb_strlen($name) > 255) {
            throw new \InvalidArgumentException('Name is too long (255 characters max).');
        }

        // Blank phone = keep the number already on the request.
        $phoneRaw = trim((string) ($in['phone'] ?? ''));
        $phone = null;
        if ($phoneRaw !== '') {
            $phone = self::normalizePhone($phoneRaw);
            if ($phone === null) {
                throw new \InvalidArgumentException('Please enter a valid 10-digit Indian mobile number.');
            }
        }

        $operator = $this->cleanOperator($in['operator'] ?? '');
        $package  = $this->cleanPackageName($in['package_name'] ?? '');
        $price    = $this->cleanAmountPaise($in['amount'] ?? '');
        $validity = $this->cleanValidityDays($in['validity_days'] ?? '');

        $postedEnds = trim((string) ($in['pack_ends_on'] ?? ''));
        if ($postedEnds === '' && $storedPackEnds === null) {
            $packEnds = null;                               // older request with no date: leave it
        } elseif ($postedEnds !== '' && $postedEnds === (string) $storedPackEnds) {
            $packEnds = $postedEnds;                        // unchanged: don't re-apply the date window
        } else {
            $packEnds = $this->cleanPackEndDate($postedEnds);
        }

        $reason = trim((string) ($in['reason'] ?? ''));
        $len = mb_strlen($reason);
        if ($len < self::MIN_REASON_LENGTH) {
            throw new \InvalidArgumentException('Please tell us a little more about why you need this.');
        }
        if ($len > self::MAX_REASON_LENGTH) {
            throw new \InvalidArgumentException('Reason is too long (' . self::MAX_REASON_LENGTH . ' characters max).');
        }

        $yesNo = function ($key) use ($in) {
            $v = $in[$key] ?? '';
            return in_array($v, ['yes', 'no'], true) ? $v : null;
        };
        $edits80     = $yesNo('edits_80');
        $attendedCH  = $yesNo('attended_ch');
        $techContrib = $yesNo('tech_contributor');
        if ($edits80 === null || $attendedCH === null || $techContrib === null) {
            throw new \InvalidArgumentException('Please answer all the eligibility questions.');
        }
        if ($techContrib !== 'yes' && !($edits80 === 'yes' && $attendedCH === 'yes')) {
            throw new \InvalidArgumentException(
                "With these answers you would not be eligible for internet support. To qualify you need 80+ manual edits "
                . "in the past month and attendance at the last 3 DCW Conversation Hours, "
                . "or be actively contributing to DCW technical projects."
            );
        }

        $contributions = trim((string) ($in['contributions'] ?? ''));
        $plans         = trim((string) ($in['plans'] ?? ''));
        foreach ([$contributions, $plans] as $text) {
            $n = mb_strlen($text);
            if ($n < self::MIN_NARRATIVE_LENGTH || $n > self::MAX_NARRATIVE_LENGTH) {
                throw new \InvalidArgumentException(
                    'Please answer both questions about your contributions and plans ('
                    . self::MIN_NARRATIVE_LENGTH . ' to ' . self::MAX_NARRATIVE_LENGTH . ' characters each).'
                );
            }
        }

        return [
            'applicant_name'        => $name,
            'phone'                 => $phone,              // null = unchanged
            'operator'              => $operator,
            'package_name'          => $package,
            'package_price_paise'   => $price,
            'package_validity_days' => $validity,
            'current_pack_ends_on'  => $packEnds,
            'reason'                => $reason,
            'contributions'         => $contributions,
            'plans'                 => $plans,
            'edits_80'              => $edits80 === 'yes' ? 1 : 0,
            'attended_ch'           => $attendedCH === 'yes' ? 1 : 0,
            'tech_contributor'      => $techContrib === 'yes' ? 1 : 0,
        ];
    }

    /**
     * The applicant's own answers, for the draft form on /member/request.
     * Only returned while 'Info Requested' and the tracking ID + email pair matches.
     * The phone number is returned MASKED only (last 4 digits); the form leaves it blank
     * to keep it. Nothing finance-side is selected.
     */
    public function getDraftForApplicant($trackingId, $email) {
        $stmt = $this->db->prepare(
            "SELECT applicant_name, phone_enc, operator, package_name, package_price_paise,
                    package_validity_days, current_pack_ends_on,
                    wikimedia_username, reason, contributions, plans,
                    edits_80, attended_ch, tech_contributor
             FROM internet_requests
             WHERE tracking_id = :t AND email = :email AND status = 'Info Requested'"
        );
        $stmt->execute(['t' => $trackingId, 'email' => strtolower(trim($email))]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }

        try {
            $phone = Crypto::decrypt($row['phone_enc']);
            $row['phone_masked'] = str_repeat('X', max(0, strlen($phone) - 4)) . substr($phone, -4);
        } catch (\RuntimeException $e) {
            $row['phone_masked'] = '';
        }
        unset($row['phone_enc']);

        $row['amount']        = number_format($row['package_price_paise'] / 100, 2, '.', '');
        $row['validity_days'] = $row['package_validity_days'] !== null ? (string) $row['package_validity_days'] : '';
        $row['pack_ends_on']  = (string) ($row['current_pack_ends_on'] ?? '');
        return $row;
    }

    /**
     * Applicant corrects their request and answers the reviewer, in one step.
     * Everything except the Wikimedia username and the two staff-verified eligibility
     * answers can be changed. The note is stored with a line listing what changed
     * (a changed phone number is listed as changed, never printed), and the request
     * moves Info Requested -> Submitted in one transaction.
     * Returns false if the pair doesn't match or the request is no longer waiting.
     *
     * @param array $answers keys: applicant_name, phone (blank = keep), operator, package_name,
     *                       amount (rupees), validity_days, pack_ends_on, reason, contributions,
     *                       plans, edits_80, attended_ch, tech_contributor
     * @throws \InvalidArgumentException on any validation failure
     */
    public function resubmitDraft($trackingId, $email, array $answers, $note) {
        $answers = $this->withLockedEligibility($trackingId, $email, $answers);
        $note = $this->cleanMessage($note);

        $textLabels = [
            'applicant_name'       => 'Name',
            'operator'             => 'Operator',
            'package_name'         => 'Data pack',
            'current_pack_ends_on' => 'Current pack end date',
            'reason'               => 'Why you need support',
            'contributions'        => 'Contributions',
            'plans'                => 'Plans',
            'edits_80'             => '80+ edits answer',
            'attended_ch'          => 'Conversation Hours answer',
            'tech_contributor'     => 'Technical projects answer',
        ];

        $this->db->beginTransaction();
        try {
            $find = $this->db->prepare(
                "SELECT id, phone_enc, package_price_paise, package_validity_days, "
                . implode(', ', array_keys($textLabels)) . "
                 FROM internet_requests
                 WHERE tracking_id = :t AND email = :email AND status = 'Info Requested'
                 FOR UPDATE"
            );
            $find->execute(['t' => $trackingId, 'email' => strtolower(trim($email))]);
            $current = $find->fetch();
            if (!$current) {
                $this->db->rollBack();
                return false;
            }

            $new = $this->cleanEditableAnswers($answers, $current['current_pack_ends_on']);

            $changed = [];
            foreach ($textLabels as $col => $label) {
                if ((string) $current[$col] !== (string) $new[$col]) {
                    $changed[] = $label;
                }
            }
            if ((int) $current['package_price_paise'] !== $new['package_price_paise']) {
                $changed[] = sprintf('Pack price (Rs %s -> Rs %s)',
                    number_format($current['package_price_paise'] / 100, 2),
                    number_format($new['package_price_paise'] / 100, 2));
            }
            if ((string) $current['package_validity_days'] !== (string) $new['package_validity_days']) {
                $changed[] = 'Validity';
            }

            // Phone: blank = keep. Only re-encrypt if it really is a different number.
            $phoneEnc = $current['phone_enc'];
            if ($new['phone'] !== null) {
                $same = false;
                try { $same = (Crypto::decrypt($current['phone_enc']) === $new['phone']); } catch (\RuntimeException $e) {}
                if (!$same) {
                    $phoneEnc = Crypto::encrypt($new['phone']);
                    $changed[] = 'Mobile number';
                }
            }

            $update = $this->db->prepare(
                "UPDATE internet_requests
                 SET applicant_name = :applicant_name, phone_enc = :phone_enc,
                     operator = :operator, package_name = :package_name,
                     package_price_paise = :price, package_validity_days = :validity,
                     current_pack_ends_on = :pack_ends,
                     reason = :reason, contributions = :contributions, plans = :plans,
                     edits_80 = :edits_80, attended_ch = :attended_ch, tech_contributor = :tech_contributor,
                     status = 'Submitted'
                 WHERE id = :id AND status = 'Info Requested'"
            );
            $update->execute([
                'applicant_name'   => $new['applicant_name'],
                'phone_enc'        => $phoneEnc,
                'operator'         => $new['operator'],
                'package_name'     => $new['package_name'],
                'price'            => $new['package_price_paise'],
                'validity'         => $new['package_validity_days'],
                'pack_ends'        => $new['current_pack_ends_on'],
                'reason'           => $new['reason'],
                'contributions'    => $new['contributions'],
                'plans'            => $new['plans'],
                'edits_80'         => $new['edits_80'],
                'attended_ch'      => $new['attended_ch'],
                'tech_contributor' => $new['tech_contributor'],
                'id'               => (int) $current['id'],
            ]);
            if ($update->rowCount() !== 1) {
                $this->db->rollBack();
                return false;
            }

            $body = $note . "\n\n" . ($changed
                ? '[Updated: ' . implode(', ', $changed) . ']'
                : '[No answers changed]');
            $this->insertMessage($current['id'], 'applicant', null, $body);

            $this->db->commit();
            return true;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /** Full thread for the reviewer screen, oldest first. Includes who asked, for audit. */
    public function getMessagesForReview($requestId) {
        $stmt = $this->db->prepare(
            "SELECT sender, author, body, created_at
             FROM internet_request_messages
             WHERE request_id = :id
             ORDER BY id ASC"
        );
        $stmt->execute(['id' => (int) $requestId]);
        return $stmt->fetchAll();
    }

    /**
     * Thread for the applicant. No author column: reviewers stay anonymous.
     * Same tracking ID + email pairing as getStatusForApplicant, and
     * Discarded requests look like "no record".
     */
    public function getMessagesForApplicant($trackingId, $email) {
        $stmt = $this->db->prepare(
            "SELECT m.sender, m.body, m.created_at
             FROM internet_request_messages m
             JOIN internet_requests r ON r.id = m.request_id
             WHERE r.tracking_id = :t AND r.email = :email AND r.status <> 'Discarded'
             ORDER BY m.id ASC"
        );
        $stmt->execute(['t' => $trackingId, 'email' => strtolower(trim($email))]);
        return $stmt->fetchAll();
    }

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
