<?php
/**
 * DCW Engage - internet support, a member asks: validation and the new request.
 * Part of InternetSupportModel, moved out unchanged. It uses that class's $db and constants.
 */
trait InternetSupportSubmission
{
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
}
