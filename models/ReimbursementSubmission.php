<?php
/**
 * DCW Engage - Reimbursements: filing a claim.
 * Part of ReimbursementModel, moved out unchanged (#391). It uses ReimbursementModel's $db, constants and helpers.
 */
trait ReimbursementSubmission
{
    // ------------------------------------------------------------------
    // Submission
    // ------------------------------------------------------------------

    /**
     * Create a request with its line items in one transaction.
     *
     * $lineItems: array of ['category' => ..., 'description' => ..., 'amount_paise' => int, 'receipt_path' => string]
     * (receipt_path is optional — '' when the applicant didn't attach one)
     *
     * $eventDate: 'YYYY-MM-DD'. Must not be in the future, and the claim must
     * be filed within CLAIM_WINDOW_DAYS of it.
     * $payment: ['method' => 'upi'|'bank', 'upi_id' => ?, 'bank_account_name' => ?, 'bank_account_number' => ?, 'bank_ifsc' => ?]
     * Cash is not an option. UPI is the default up to UPI_MAX_PAISE;
     * above that, bank transfer is required.
     *
     * The total is summed HERE from the line items, never taken from a
     * client-supplied total field. The UPI cap is re-verified here too —
     * the form disables UPI client-side once the running total crosses
     * it, but that's a UX hint, not enforcement.
     *
     * No eligibility check happens here — any verified email may submit.
     * A reviewer sorts out legitimacy afterwards via approveForPayment(),
     * reject(), or discard().
     *
     * @param array $settings The single row from ReimbursementSettingsModel::get()
     * @throws \InvalidArgumentException on any validation failure
     * @return array ['id' => int, 'tracking_id' => string, 'total_paise' => int]
     */
    public function createRequest($settings, $email, $applicantName, $eventName, $eventDate, array $payment, array $lineItems, string $reservedId = '') {
        $eventName = self::normalizeEventName($eventName);
        if ($eventName === '') {
            throw new \InvalidArgumentException('Please enter the name of the event.');
        }
        if (mb_strlen($eventName) > 255) {
            throw new \InvalidArgumentException('Event name is too long (255 characters max).');
        }

        $eventDate = $this->validateEventDate($eventDate);

        if (empty($lineItems)) {
            throw new \InvalidArgumentException('At least one expense line item is required.');
        }

        $totalPaise = 0;
        foreach ($lineItems as $item) {
            if (empty($item['category']) || empty($item['description'])) {
                throw new \InvalidArgumentException('Every expense needs a category and a description.');
            }
            $amount = (int) $item['amount_paise'];
            if ($amount <= 0) {
                throw new \InvalidArgumentException('Every expense amount must be greater than zero.');
            }
            $totalPaise += $amount;
        }

        $method = $payment['method'] ?? '';
        if (!in_array($method, ['upi', 'bank'], true)) {
            throw new \InvalidArgumentException('Please select a payment method.');
        }

        // UPI is the default up to the cap; above it, bank transfer only.
        // The form disables UPI client-side once the total crosses this,
        // but this is the check that actually enforces it.
        if ($method === 'upi' && $totalPaise > self::UPI_MAX_PAISE) {
            $rupees = number_format(self::UPI_MAX_PAISE / 100);
            throw new \InvalidArgumentException("For claims above ₹$rupees, please provide bank account details instead of UPI.");
        }

        $upiId = null;
        $bankAccountName = null;
        $bankAccountNumberEnc = null;
        $bankIfsc = null;

        if ($method === 'upi') {
            $upiId = trim($payment['upi_id'] ?? '');
            if (!preg_match('/^[\w.\-]{2,49}@[a-zA-Z]{2,64}$/', $upiId)) {
                throw new \InvalidArgumentException('Please enter a valid UPI ID (e.g. name@bank).');
            }
        } elseif ($method === 'bank') {
            $bankAccountName = trim($payment['bank_account_name'] ?? '');
            $accountNumber = trim($payment['bank_account_number'] ?? '');
            $accountNumberConfirm = trim($payment['bank_account_number_confirm'] ?? '');
            $bankIfsc = strtoupper(trim($payment['bank_ifsc'] ?? ''));

            if ($bankAccountName === '') {
                throw new \InvalidArgumentException('Account holder name is required.');
            }
            if (!preg_match('/^\d{6,20}$/', $accountNumber)) {
                throw new \InvalidArgumentException('Please enter a valid account number.');
            }
            if ($accountNumber !== $accountNumberConfirm) {
                throw new \InvalidArgumentException('Account number and confirmation do not match.');
            }
            if (!preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $bankIfsc)) {
                throw new \InvalidArgumentException('Please enter a valid IFSC code.');
            }

            $bankAccountNumberEnc = Crypto::encrypt($accountNumber);
        }

        // Use the ID reserved for the receipt file names, unless it is malformed or has been taken since.
        $trackingId = $this->isFreeTrackingId($reservedId) ? $reservedId : $this->generateTrackingId();

        // Check-then-insert is not safe on its own: two submissions that arrive together (same member on two
        // devices, or a host whose sessions do not serialize requests) both see "no claim yet" and both insert.
        // A named lock, one per member and event, makes the second one wait and then find the first.
        // GET_LOCK is per connection, so it also frees itself if this request dies.
        $lockName = 'reimb_' . md5(strtolower(trim($email)) . '|' . mb_strtolower($eventName));
        $gotLock = (int) $this->db->query('SELECT GET_LOCK(' . $this->db->quote($lockName) . ', 10)')->fetchColumn();
        if ($gotLock !== 1) {
            throw new \RuntimeException('Could not take the duplicate-claim lock for ' . $lockName);
        }

        try {
            if ($this->hasOpenOrPaidRequest($email, $eventName)) {
                throw new \InvalidArgumentException('You already have a reimbursement request registered for "' . $eventName . '".');
            }
            return $this->insertRequest($trackingId, $email, $applicantName, $eventName, $eventDate, $method,
                $totalPaise, $upiId, $bankAccountName, $bankAccountNumberEnc, $bankIfsc, $lineItems);
        } finally {
            $this->db->query('SELECT RELEASE_LOCK(' . $this->db->quote($lockName) . ')');
        }
    }

    /** The INSERT half of createRequest(): the request and its line items in one transaction. */
    private function insertRequest($trackingId, $email, $applicantName, $eventName, $eventDate, $method,
                                   $totalPaise, $upiId, $bankAccountName, $bankAccountNumberEnc, $bankIfsc, array $lineItems) {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                "INSERT INTO reimbursement_requests
                    (email, applicant_name, event_name, event_date, total_amount_paise,
                     payment_method, upi_id, bank_account_name, bank_account_number_enc, bank_ifsc,
                     tracking_id)
                 VALUES
                    (:email, :name, :event_name, :event_date, :total,
                     :method, :upi_id, :bank_name, :bank_acct_enc, :bank_ifsc,
                     :tracking_id)"
            );
            $stmt->execute([
                'email'         => strtolower(trim($email)),
                'name'          => $applicantName,
                'event_name'    => $eventName,
                'event_date'    => $eventDate,
                'total'         => $totalPaise,
                'method'        => $method,
                'upi_id'        => $upiId,
                'bank_name'     => $bankAccountName,
                'bank_acct_enc' => $bankAccountNumberEnc,
                'bank_ifsc'     => $bankIfsc,
                'tracking_id'   => $trackingId,
            ]);
            $requestId = (int) $this->db->lastInsertId();

            $itemStmt = $this->db->prepare(
                "INSERT INTO reimbursement_line_items (request_id, category, description, amount_paise, receipt_path)
                 VALUES (:request_id, :category, :description, :amount, :receipt_path)"
            );
            foreach ($lineItems as $item) {
                $itemStmt->execute([
                    'request_id'   => $requestId,
                    'category'     => $item['category'],
                    'description'  => $item['description'],
                    'amount'       => (int) $item['amount_paise'],
                    'receipt_path' => (string) ($item['receipt_path'] ?? ''),
                ]);
            }

            $this->db->commit();
        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }

        return ['id' => $requestId, 'tracking_id' => $trackingId, 'total_paise' => $totalPaise];
    }

    /**
     * The event must have already happened, and the claim must be filed
     * within CLAIM_WINDOW_DAYS of it. Judged in India time so a claim filed
     * late in the evening isn't affected by the server's own time zone.
     * Returns the normalised 'YYYY-MM-DD' string.
     */
    private function validateEventDate($raw) {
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

        if ((int) $date->diff($today)->days > self::CLAIM_WINDOW_DAYS) {
            throw new \InvalidArgumentException(
                'Reimbursement requests must be submitted within ' . self::CLAIM_WINDOW_DAYS . ' days of the event.'
            );
        }

        return $raw;
    }

    /** An ID for a claim that is not saved yet, so its receipt files can carry it. createRequest() takes it back. */
    public function reserveTrackingId(): string {
        return $this->generateTrackingId();
    }

    private function isFreeTrackingId(string $id): bool {
        if (!preg_match('/^RB-[0-9A-F]{8}\z/', $id)) {
            return false;
        }
        $stmt = $this->db->prepare("SELECT 1 FROM reimbursement_requests WHERE tracking_id = :t");
        $stmt->execute(['t' => $id]);
        return !$stmt->fetchColumn();
    }

    private function generateTrackingId() {
        // Retry on the rare collision rather than trusting randomness alone.
        for ($i = 0; $i < 5; $i++) {
            $candidate = 'RB-' . strtoupper(bin2hex(random_bytes(4)));
            $stmt = $this->db->prepare("SELECT 1 FROM reimbursement_requests WHERE tracking_id = :t");
            $stmt->execute(['t' => $candidate]);
            if (!$stmt->fetchColumn()) {
                return $candidate;
            }
        }
        throw new \RuntimeException('Could not generate a unique tracking ID after 5 attempts.');
    }
}
