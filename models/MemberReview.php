<?php
/** Members, opening one application and deciding it. */
trait MemberReview
{
    public function getApplication(int $id, ?array $scope) {
        $st = $this->db->prepare("SELECT a.*, f.form_type, f.schema_json
            FROM applications a JOIN forms f ON a.form_id = f.id
            WHERE a.id = :id AND f.form_type LIKE 'membership-%'");
        $st->execute(['id' => $id]);
        $row = $st->fetch();
        return ($row && self::inScope($row, $scope)) ? $row : false;   // out of scope looks like "not found"
    }

    /** Change one answer in an OPEN application's form_data (used by the reviewer's Wikimedia username fix). */
    public function setAnswer(array $app, string $field, string $value, string $by): void {
        $id = (int) $app['id'];
        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare('SELECT status, form_data FROM applications WHERE id = :id FOR UPDATE');
            $st->execute(['id' => $id]);
            $row = $st->fetch();
            if (!$row) throw new Exception('Application not found.');
            if (!in_array($row['status'], self::OPEN, true)) {
                throw new Exception('This application is no longer open, so its answers cannot be edited.');
            }

            $data = json_decode((string) ($row['form_data'] ?? ''), true);
            $data = is_array($data) ? $data : [];
            $old = (string) ($data[$field] ?? '');
            if ($old === $value) {   // nothing to change
                $this->db->commit();
                return;
            }
            $data[$field] = $value;

            $this->db->prepare('UPDATE applications SET form_data = :d WHERE id = :id')
                ->execute(['d' => json_encode($data, JSON_UNESCAPED_UNICODE), 'id' => $id]);
            $this->db->commit();

            if (function_exists('app_log')) {
                AuditLog::activity('membership.answer_changed', 'Application #' . $id,
                    "$field: '" . mb_strimwidth((string) $old, 0, 200, '…') . "' -> '" . mb_strimwidth((string) $value, 0, 200, '…') . "'", (string) $by);
            }
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /** Approve: create or extend the member, mark Accepted, log the decision. */
    public function approve(array $app, string $by): array {
        $chapter = self::chapterOf($app);
        if (!$chapter) throw new Exception('Could not work out the chapter for this application.');
        // No Member ID on the application is simply treated as a normal application; a malformed or unmatched ID throws.
        $verified = $this->verifyRenewalMember($app);
        // A strike covers every chapter the person holds, so check every Member ID they could be approved under.
        $struckId = $this->struckIdFor($app, $verified);
        if ($struckId !== null) {
            throw new Exception("$struckId is struck off, so this application can't be approved. Reinstate them first.");
        }
        $shared = false;

        $this->db->beginTransaction();
        try {
            $this->lockOpen($app['id']);
            $st = $this->db->prepare('SELECT * FROM members WHERE email = :e AND chapter = :c FOR UPDATE');
            $st->execute(['e' => $app['email'], 'c' => $chapter]);
            $m = $st->fetch();

            if ($m) {   // renewal (or a returning member): extend from the later of now / current expiry
                $base = max(strtotime($m['expires_at']), time());
                $exp = date('Y-m-d H:i:s', strtotime(self::TERM, $base));
                $this->db->prepare("UPDATE members SET status='active', expires_at=:x, full_name=:n, application_id=:a WHERE id=:id")
                    ->execute(['x' => $exp, 'n' => $app['applicant_name'], 'a' => $app['id'], 'id' => $m['id']]);
                $memberId = $m['member_id'];   // existing members keep their current ID
            } else {
                $exp = date('Y-m-d H:i:s', strtotime(self::TERM));
                // Someone who already holds a membership in any chapter keeps their ID.
                $useId = $this->sharedIdFor($app, $verified);
                $memberId = $this->insertMember($app, $chapter, $exp, $useId);
                $shared = $useId !== null;
            }
            $this->log($app['id'], 'approved', null, $by);
            $this->db->commit();
            return [$memberId, $exp, $shared];
        } catch (Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    public function reject(array $app, string $reason, string $by): void {
        $this->decide($app, 'Rejected', 'rejected', $reason, $by);
    }

    /** Send back for more information. */
    public function requestInfo(array $app, string $message, string $by): string {
        $this->decide($app, 'Draft', 'info_requested', $message, $by);
        // Remember it was sent back, so the applicant can resubmit even after the form's deadline.
        $this->db->prepare("UPDATE applications SET sent_back_at = UTC_TIMESTAMP() WHERE id = :id")
                 ->execute(['id' => (int) $app['id']]);
        return $this->newResumeToken((int) $app['id']);
    }

    public function resendLink(array $app): string {
        if (!$this->awaitingApplicant($app)) throw new Exception('This application is not waiting on the applicant.');
        return $this->newResumeToken((int) $app['id']);
    }

    public function awaitingApplicant(array $app): bool {
        return $app['status'] === 'Draft' && $this->lastInfoMessage((int) $app['id']) !== null;
    }

    public function lastInfoMessage(int $appId): ?string {
        $st = $this->db->prepare("SELECT reason FROM membership_decisions
            WHERE application_id = :a AND decision = 'info_requested' ORDER BY id DESC LIMIT 1");
        $st->execute(['a' => $appId]);
        $r = $st->fetchColumn();
        return $r === false ? null : (string) $r;
    }

    public function history(int $appId): array {
        $st = $this->db->prepare('SELECT decision, reason, decided_by, decided_at
            FROM membership_decisions WHERE application_id = :a ORDER BY id DESC');
        $st->execute(['a' => $appId]);
        return $st->fetchAll();
    }

    private function newResumeToken(int $appId): string {
        require_once __DIR__ . '/ApplicationModel.php';
        return (new ApplicationModel())->generateMagicLink($appId, true);
    }

    public function markUnderReview(array $app, string $by): void {
        $this->decide($app, 'Under Review', 'under_review', null, $by);
    }

    private function decide(array $app, string $newStatus, string $decision, ?string $reason, string $by): void {
        $this->db->beginTransaction();
        try {
            $this->lockOpen($app['id'], $newStatus);
            $this->log($app['id'], $decision, $reason, $by);
            $this->db->commit();
        } catch (Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    /** Status flip that fails if someone else already decided (double-click / two coordinators). */
    private function lockOpen(int $id, string $to = 'Accepted'): void {
        $st = $this->db->prepare("UPDATE applications SET status = :to
            WHERE id = :id AND status IN ('New','Submitted','Under Review')");
        $st->execute(['to' => $to, 'id' => $id]);
        if ($st->rowCount() !== 1) throw new Exception('This application was already decided.');
    }

    private function log(int $appId, string $decision, ?string $reason, string $by): void {
        $this->db->prepare('INSERT INTO membership_decisions (application_id, decision, reason, decided_by)
            VALUES (:a, :d, :r, :b)')->execute(['a' => $appId, 'd' => $decision, 'r' => $reason, 'b' => $by]);
    }

    /** The Member ID an approval should reuse, or null to generate a new one. */
    /** The first Member ID this application's person holds (or renews) that is struck off, or null. */
    private function struckIdFor(array $app, ?array $verified): ?string {
        $ids = [];
        if ($verified) $ids[] = (string) $verified['member_id'];
        foreach ($this->membershipsForEmail((string) $app['email']) as $m) $ids[] = (string) $m['member_id'];
        $strikes = new MemberStrikeModel();
        foreach (array_unique($ids) as $id) {
            if ($strikes->isStruck($id)) return $id;
        }
        return null;
    }

    private function sharedIdFor(array $app, ?array $verified): ?string {
        try {
            $st = $this->db->prepare('SELECT member_id FROM membership_id_links WHERE application_id = :a');
            $st->execute(['a' => $app['id']]);
            $id = $st->fetchColumn();
            if ($id) return (string) $id;
        } catch (Throwable $e) { app_log_ignored('MemberModel.php:546', $e); /* links table not created yet */ }

        if ($verified) return (string) $verified['member_id'];

        $st = $this->db->prepare("SELECT member_id FROM members WHERE email = :e
            ORDER BY (chapter = 'generic') DESC, id ASC LIMIT 1");
        $st->execute(['e' => $app['email']]);
        $id = $st->fetchColumn();
        return $id ? (string) $id : null;
    }

    /** New member row. */
    private function insertMember(array $app, string $chapter, string $exp, ?string $useId = null): string {
        $insert = function (string $memberId) use ($app, $chapter, $exp) {
            $this->db->prepare('INSERT INTO members (member_id, email, full_name, chapter, expires_at, application_id)
                VALUES (:m, :e, :n, :c, :x, :a)')
                ->execute(['m' => $memberId, 'e' => $app['email'], 'n' => $app['applicant_name'],
                           'c' => $chapter, 'x' => $exp, 'a' => $app['id']]);
        };

        if ($useId !== null) {
            $insert($useId);
            return $useId;
        }

        $prefix = self::ID_PREFIX[$chapter] ?? null;
        if ($prefix === null) throw new Exception('No member ID letter defined for this chapter.');

        for ($try = 1; $try <= 5; $try++) {
            $digits = str_pad((string) random_int(0, (10 ** self::MEMBER_ID_DIGITS) - 1), self::MEMBER_ID_DIGITS, '0', STR_PAD_LEFT);
            $memberId = $prefix . $digits;
            try {
                $insert($memberId);
                return $memberId;
            } catch (PDOException $e) {
                $dup   = (int) ($e->errorInfo[1] ?? 0) === 1062;   // MySQL/MariaDB duplicate key
                $clash = $dup && isset($e->errorInfo[2]) && str_contains($e->errorInfo[2], 'member_id');
                if (!$clash || $try === 5) throw $e;
            }
        }
        throw new Exception('Could not generate a unique member ID.');
    }
}
