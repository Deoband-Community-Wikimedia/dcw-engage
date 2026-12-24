<?php
/**
 * DCW Engage - internet support, "Info Requested": messages, and the applicant correcting and resubmitting.
 * Part of InternetSupportModel, moved out unchanged. It uses that class's $db and constants.
 */
trait InternetSupportSendBack
{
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
}
