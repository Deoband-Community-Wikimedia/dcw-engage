<?php
/**
 * DCW Engage - Reimbursements: send-back, messages and resubmission.
 * Part of ReimbursementModel, moved out unchanged (#391). It uses ReimbursementModel's $db, constants and helpers.
 */
trait ReimbursementSendBack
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
            "INSERT INTO reimbursement_request_messages (request_id, sender, author, body)
             VALUES (:rid, :sender, :author, :body)"
        );
        $stmt->execute([
            'rid'    => (int) $requestId,
            'sender' => $sender,
            'author' => $author,
            'body'   => $body,
        ]);
    }

    /** "250" or "250.50" -> paise, or null if it isn't a positive amount. */
    public static function rupeesToPaise($raw) {
        $raw = trim((string) $raw);
        if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/', $raw)) {
            return null;
        }
        $paise = (int) round(((float) $raw) * 100);
        return $paise > 0 ? $paise : null;
    }

    /**
     * Reviewer needs more input. Moves Submitted/Under Review -> Info
     * Requested and stores the question in one transaction. Returns false if
     * someone else got there first. The caller should email the applicant a
     * "please check your request" nudge WITHOUT the message text.
     *
     * @throws \InvalidArgumentException if the message is too short or long
     */
    public function requestInfo($requestId, $reviewerIdentifier, $message) {
        $message = $this->cleanMessage($message);

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "UPDATE reimbursement_requests SET status = 'Info Requested'
                 WHERE id = :id AND status IN ('Submitted', 'Under Review')"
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
     * Finance's payment failed and the payout details look wrong: send the claim to the applicant to
     * correct them. Payment Failed -> Info Requested with payment_fix = 1. The approved amount is kept.
     * Returns false if someone else got there first. Email the applicant the usual nudge, without the text.
     *
     * @throws \InvalidArgumentException if the message is too short or long
     */
    public function requestPaymentFix($requestId, $reviewerIdentifier, $message) {
        $message = $this->cleanMessage($message);
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "UPDATE reimbursement_requests SET status = 'Info Requested', payment_fix = 1
                 WHERE id = :id AND status = 'Payment Failed'"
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
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Applicant gives corrected payout details after a failed payment. Checks them the way a new claim
     * does, stores them, and moves Info Requested -> Submitted so reviewers re-approve it (the approved
     * amount stays). Returns false if the claim is not waiting on payout details from this applicant.
     *
     * @param array $payment same shape as createRequest(): method, upi_id, bank_account_name,
     *                       bank_account_number, bank_account_number_confirm, bank_ifsc
     * @throws \InvalidArgumentException on any validation failure
     */
    public function resubmitPayment($trackingId, $email, array $payment, $note) {
        $note = $this->cleanMessage($note);
        $method = $payment['method'] ?? '';
        if (!in_array($method, ['upi', 'bank'], true)) {
            throw new \InvalidArgumentException('Please select a payment method.');
        }
        $upiId = $bankName = $acctEnc = $ifsc = null;
        if ($method === 'upi') {
            $upiId = trim($payment['upi_id'] ?? '');
            if (!preg_match('/^[\w.\-]{2,49}@[a-zA-Z]{2,64}$/', $upiId)) {
                throw new \InvalidArgumentException('Please enter a valid UPI ID (e.g. name@bank).');
            }
        } else {
            $bankName = trim($payment['bank_account_name'] ?? '');
            $acct     = trim($payment['bank_account_number'] ?? '');
            $ifsc     = strtoupper(trim($payment['bank_ifsc'] ?? ''));
            if ($bankName === '') throw new \InvalidArgumentException('Account holder name is required.');
            if (!preg_match('/^\d{6,20}$/', $acct)) throw new \InvalidArgumentException('Please enter a valid account number.');
            if ($acct !== trim($payment['bank_account_number_confirm'] ?? '')) {
                throw new \InvalidArgumentException('Account number and confirmation do not match.');
            }
            if (!preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $ifsc)) throw new \InvalidArgumentException('Please enter a valid IFSC code.');
            $acctEnc = Crypto::encrypt($acct);
        }

        $this->db->beginTransaction();
        try {
            $find = $this->db->prepare(
                "SELECT id, total_amount_paise FROM reimbursement_requests
                 WHERE tracking_id = :t AND email = :email AND status = 'Info Requested' AND payment_fix = 1
                 FOR UPDATE"
            );
            $find->execute(['t' => $trackingId, 'email' => strtolower(trim($email))]);
            $req = $find->fetch();
            if (!$req) {
                $this->db->rollBack();
                return false;
            }
            if ($method === 'upi' && (int) $req['total_amount_paise'] > self::UPI_MAX_PAISE) {
                throw new \InvalidArgumentException('For claims above ₹' . number_format(self::UPI_MAX_PAISE / 100)
                    . ', please provide bank account details instead of UPI.');
            }
            $up = $this->db->prepare(
                "UPDATE reimbursement_requests
                 SET payment_method = :m, upi_id = :upi, bank_account_name = :bn,
                     bank_account_number_enc = :enc, bank_ifsc = :ifsc,
                     status = 'Submitted', payment_fix = 0
                 WHERE id = :id"
            );
            $up->execute(['m' => $method, 'upi' => $upiId, 'bn' => $bankName, 'enc' => $acctEnc, 'ifsc' => $ifsc, 'id' => (int) $req['id']]);
            $this->insertMessage($req['id'], 'applicant', null, 'Payout details updated. ' . $note);
            $this->db->commit();
            return true;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /** Full thread for the reviewer screen, oldest first. Includes who asked, for audit. */
    public function getMessagesForReview($requestId) {
        $stmt = $this->db->prepare(
            "SELECT sender, author, body, created_at
             FROM reimbursement_request_messages
             WHERE request_id = :id
             ORDER BY id ASC"
        );
        $stmt->execute(['id' => (int) $requestId]);
        return $stmt->fetchAll();
    }

    /** Thread for /track. No author column: reviewers stay anonymous. Discarded looks like "no record". */
    public function getMessagesForApplicant($trackingId, $email) {
        $stmt = $this->db->prepare(
            "SELECT m.sender, m.body, m.created_at
             FROM reimbursement_request_messages m
             JOIN reimbursement_requests r ON r.id = m.request_id
             WHERE r.tracking_id = :t AND r.email = :email AND r.status <> 'Discarded'
             ORDER BY m.id ASC"
        );
        $stmt->execute(['t' => $trackingId, 'email' => strtolower(trim($email))]);
        return $stmt->fetchAll();
    }

    /**
     * The applicant's own editable claim, for the draft form on /member/request. Only
     * returned while 'Info Requested' and the tracking ID + email pair
     * matches. Event name/date and each expense's category, description,
     * amount, and whether a receipt is on file (has_receipt). The receipt
     * PATH is never returned, and neither are the payment method or any
     * UPI/bank fields.
     */
    public function getDraftForApplicant($trackingId, $email) {
        $stmt = $this->db->prepare(
            "SELECT id, event_name, event_date
             FROM reimbursement_requests
             WHERE tracking_id = :t AND email = :email AND status = 'Info Requested'"
        );
        $stmt->execute(['t' => $trackingId, 'email' => strtolower(trim($email))]);
        $req = $stmt->fetch();
        if (!$req) {
            return null;
        }

        $items = $this->db->prepare(
            "SELECT id, category, description, amount_paise,
                    (receipt_path IS NOT NULL AND receipt_path <> '') AS has_receipt
             FROM reimbursement_line_items WHERE request_id = :rid ORDER BY id ASC"
        );
        $items->execute(['rid' => (int) $req['id']]);

        $rows = $items->fetchAll();
        foreach ($rows as &$row) {
            $row['has_receipt'] = (bool) $row['has_receipt'];
        }
        unset($row);

        return [
            'event_name' => $req['event_name'],
            'event_date' => $req['event_date'],
            'items'      => $rows,
        ];
    }

    /**
     * A corrected event date must still be a real past date, and within the
     * claim window measured from when the claim was ORIGINALLY filed (the
     * window was met then; resubmitting later must not retroactively fail).
     */
    private function validateEditedEventDate($raw, $createdAt) {
        $raw = trim((string) $raw);
        $tz = new \DateTimeZone(self::CLAIM_TIMEZONE);

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw, $tz);
        if (!$date || $date->format('Y-m-d') !== $raw) {
            throw new \InvalidArgumentException('Please enter the date of the event.');
        }
        $today = new \DateTimeImmutable('today', $tz);
        if ($date > $today) {
            throw new \InvalidArgumentException('The event date cannot be in the future.');
        }
        // created_at is stored in UTC; convert it before taking the calendar day.
        $filed = (new \DateTimeImmutable((string) $createdAt, new \DateTimeZone('UTC')))->setTimezone($tz)->setTime(0, 0);
        if ($date < $filed->modify('-' . self::CLAIM_WINDOW_DAYS . ' days')) {
            throw new \InvalidArgumentException(
                'The event date must be within ' . self::CLAIM_WINDOW_DAYS . ' days of when you first submitted this request.'
            );
        }
        return $raw;
    }

    /**
     * Applicant corrects the claim and answers the reviewer, via /member/request.
     * Saves the event name/date and the full list of expenses, recomputes the
     * total HERE, stores the note (with a line listing what changed, visible to
     * the reviewer) and moves Info Requested -> Submitted, all in one
     * transaction.
     *
     * The applicant may change each expense's category, description, amount and
     * receipt, add new expenses, and drop existing ones. Not editable here:
     * payment method/details. If the new total would exceed the UPI cap on a
     * UPI claim, it is refused (the payment method can't be changed from this
     * page).
     *
     * $items is the complete list of expenses the claim should have after
     * this call, in display order. Each entry:
     *   'id'             int     an existing expense's id, or 0 for a new one
     *   'category'       string
     *   'description'    string
     *   'amount_paise'   int
     *   'receipt_path'   string  path of a NEWLY uploaded receipt, or '' to leave the receipt alone
     *   'remove_receipt' bool    drop the current receipt (ignored when a new one is given)
     * An existing expense that is not listed is deleted. Ids that do not belong
     * to this request are refused.
     *
     * $allowedCategories: the categories currently offered by the form. A new
     * or changed category must be one of them; an unchanged old category is
     * always kept as it was. Pass [] to skip the check.
     *
     * Files: this method only stores paths. The caller deletes its freshly
     * uploaded files when this returns false or throws, and deletes the files
     * listed in the returned 'obsolete_receipts' (receipts that were replaced,
     * removed, or belonged to a deleted expense) after a successful call.
     *
     * @return array|false ['obsolete_receipts' => string[]] on success;
     *                     false if the pair doesn't match or the request is no longer waiting on the applicant
     * @throws \InvalidArgumentException on any validation failure
     */
    public function resubmitDraft($trackingId, $email, $eventName, $eventDate, array $items, $note, array $allowedCategories = []) {
        $note = $this->cleanMessage($note);

        $eventName = self::normalizeEventName($eventName);
        if ($eventName === '') {
            throw new \InvalidArgumentException('Please enter the name of the event.');
        }
        if (mb_strlen($eventName) > 255) {
            throw new \InvalidArgumentException('Event name is too long (255 characters max).');
        }
        if (count($items) === 0) {
            throw new \InvalidArgumentException('At least one expense is required.');
        }
        if (count($items) > self::MAX_ITEMS) {
            throw new \InvalidArgumentException('A claim can have at most ' . self::MAX_ITEMS . ' expenses.');
        }

        $this->db->beginTransaction();
        try {
            $find = $this->db->prepare(
                "SELECT id, email, event_name, event_date, total_amount_paise, payment_method, created_at
                 FROM reimbursement_requests
                 WHERE tracking_id = :t AND email = :email AND status = 'Info Requested' AND payment_fix = 0
                 FOR UPDATE"
            );
            $find->execute(['t' => $trackingId, 'email' => strtolower(trim($email))]);
            $req = $find->fetch();
            if (!$req) {
                $this->db->rollBack();
                return false;
            }

            $eventDate = $this->validateEditedEventDate($eventDate, $req['created_at']);

            // Same duplicate rule as a fresh claim, ignoring this request itself.
            if ($eventName !== $req['event_name']) {
                $dup = $this->db->prepare(
                    "SELECT 1 FROM reimbursement_requests
                     WHERE email = :email AND event_name = :event_name AND id <> :id
                       AND status NOT IN ('Rejected', 'Discarded')"
                );
                $dup->execute(['email' => $req['email'], 'event_name' => $eventName, 'id' => (int) $req['id']]);
                if ($dup->fetchColumn()) {
                    throw new \InvalidArgumentException('You already have a request for an event with that name.');
                }
            }

            $cur = $this->db->prepare(
                "SELECT id, category, description, amount_paise, receipt_path
                 FROM reimbursement_line_items
                 WHERE request_id = :rid ORDER BY id ASC FOR UPDATE"
            );
            $cur->execute(['rid' => (int) $req['id']]);
            $existing = [];
            foreach ($cur->fetchAll() as $row) {
                $existing[(int) $row['id']] = $row;
            }

            $changes  = [];
            if ($eventName !== $req['event_name']) { $changes[] = 'Event name'; }
            if ($eventDate !== $req['event_date']) { $changes[] = 'Event date'; }

            $total    = 0;
            $seen     = [];
            $updates  = [];   // existing expenses to rewrite
            $inserts  = [];   // new expenses
            $obsolete = [];   // receipt files nobody points at after this

            $position = 0;
            foreach ($items as $in) {
                $position++;
                $label = 'Expense ' . $position;
                $id    = (int) ($in['id'] ?? 0);
                $old   = null;
                if ($id > 0) {
                    if (!isset($existing[$id]) || isset($seen[$id])) {
                        throw new \InvalidArgumentException('Something is wrong with one of the expenses. Please reload the page and try again.');
                    }
                    $seen[$id] = true;
                    $old = $existing[$id];
                }

                $category = trim((string) ($in['category'] ?? ''));
                $desc     = trim((string) ($in['description'] ?? ''));
                $amount   = (int) ($in['amount_paise'] ?? 0);
                $newPath  = trim((string) ($in['receipt_path'] ?? ''));
                $remove   = !empty($in['remove_receipt']);

                if ($category === '') {
                    throw new \InvalidArgumentException("$label needs a category.");
                }
                $categoryKept = $old !== null && $category === $old['category'];
                if ($allowedCategories && !$categoryKept && !in_array($category, $allowedCategories, true)) {
                    throw new \InvalidArgumentException("Please choose a valid category for $label.");
                }
                if ($desc === '') {
                    throw new \InvalidArgumentException('Every expense needs a description.');
                }
                if (mb_strlen($desc) > self::MAX_ITEM_DESCRIPTION_LENGTH) {
                    throw new \InvalidArgumentException('An expense description is too long (' . self::MAX_ITEM_DESCRIPTION_LENGTH . ' characters max).');
                }
                if ($amount <= 0) {
                    throw new \InvalidArgumentException('Every expense amount must be greater than zero.');
                }

                $oldReceipt = $old !== null ? (string) $old['receipt_path'] : '';
                $receipt    = $oldReceipt;
                if ($newPath !== '') {
                    $receipt = $newPath;
                    if ($oldReceipt !== '') { $obsolete[] = $oldReceipt; }
                    $changes[] = $label . ($oldReceipt !== '' ? ' receipt replaced' : ' receipt added');
                } elseif ($remove && $oldReceipt !== '') {
                    $receipt = '';
                    $obsolete[] = $oldReceipt;
                    $changes[] = $label . ' receipt removed';
                }

                if ($old === null) {
                    $changes[] = $label . ' added';
                    $inserts[] = [$category, $desc, $amount, $receipt];
                } else {
                    if ($category !== $old['category'])           { $changes[] = $label . ' category'; }
                    if ($desc !== $old['description'])            { $changes[] = $label . ' description'; }
                    if ($amount !== (int) $old['amount_paise'])   { $changes[] = $label . ' amount'; }
                    $updates[] = [$id, $category, $desc, $amount, $receipt];
                }
                $total += $amount;
            }

            // Existing expenses the applicant dropped.
            $deletes = [];
            foreach ($existing as $id => $row) {
                if (!isset($seen[$id])) {
                    $deletes[] = $id;
                    $changes[] = 'An expense was removed';
                    if ((string) $row['receipt_path'] !== '') { $obsolete[] = (string) $row['receipt_path']; }
                }
            }

            if ($req['payment_method'] === 'upi' && $total > self::UPI_MAX_PAISE) {
                $rupees = number_format(self::UPI_MAX_PAISE / 100);
                throw new \InvalidArgumentException(
                    "This total is above ₹$rupees, which is the limit for UPI payouts, and the payment method can't be changed here. "
                    . "Please lower the amounts or write to the organisers."
                );
            }
            if ($total !== (int) $req['total_amount_paise']) {
                $changes[] = 'Total (₹' . number_format($req['total_amount_paise'] / 100, 2)
                           . ' → ₹' . number_format($total / 100, 2) . ')';
            }

            if ($deletes) {
                $del = $this->db->prepare("DELETE FROM reimbursement_line_items WHERE id = :id AND request_id = :rid");
                foreach ($deletes as $itemId) {
                    $del->execute(['id' => $itemId, 'rid' => (int) $req['id']]);
                }
            }
            $upItem = $this->db->prepare(
                "UPDATE reimbursement_line_items
                 SET category = :c, description = :d, amount_paise = :a, receipt_path = :r
                 WHERE id = :id AND request_id = :rid"
            );
            foreach ($updates as [$itemId, $category, $desc, $amount, $receipt]) {
                $upItem->execute(['c' => $category, 'd' => $desc, 'a' => $amount, 'r' => $receipt,
                                  'id' => $itemId, 'rid' => (int) $req['id']]);
            }
            $insItem = $this->db->prepare(
                "INSERT INTO reimbursement_line_items (request_id, category, description, amount_paise, receipt_path)
                 VALUES (:rid, :c, :d, :a, :r)"
            );
            foreach ($inserts as [$category, $desc, $amount, $receipt]) {
                $insItem->execute(['rid' => (int) $req['id'], 'c' => $category, 'd' => $desc, 'a' => $amount, 'r' => $receipt]);
            }

            $upReq = $this->db->prepare(
                "UPDATE reimbursement_requests
                 SET event_name = :name, event_date = :date, total_amount_paise = :total, status = 'Submitted'
                 WHERE id = :id AND status = 'Info Requested'"
            );
            $upReq->execute(['name' => $eventName, 'date' => $eventDate, 'total' => $total, 'id' => (int) $req['id']]);
            if ($upReq->rowCount() !== 1) {
                $this->db->rollBack();
                return false;
            }

            $body = $note . "\n\n" . ($changes
                ? '[Updated: ' . implode(', ', $changes) . ']'
                : '[No details changed]');
            $this->insertMessage($req['id'], 'applicant', null, $body);

            $this->db->commit();
            return ['obsolete_receipts' => array_values(array_unique($obsolete))];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }
}
