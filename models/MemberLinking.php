<?php
/**
 * DCW Engage - members, shared Member IDs: lookups, linking and moving records.
 * Part of MemberModel, moved out unchanged. It uses that class's $db and constants.
 */
trait MemberLinking
{
    // ---- Shared IDs: reviewer tools and lookups ---------------------------------------------

    /** Every membership held under one Member ID, Generic Community first. */
    public function membershipsFor(string $memberId): array {
        $st = $this->db->prepare("SELECT * FROM members WHERE member_id = :m ORDER BY (chapter = 'generic') DESC, chapter");
        $st->execute(['m' => $memberId]);
        return $st->fetchAll();
    }

    /** The members row an application produced (same email and chapter), or null. */
    public function memberRowFor(array $app): ?array {
        $chapter = self::chapterOf($app);
        if ($chapter === null) return null;
        $st = $this->db->prepare('SELECT * FROM members WHERE email = :e AND chapter = :c LIMIT 1');
        $st->execute(['e' => $app['email'], 'c' => $chapter]);
        return $st->fetch() ?: null;
    }

    /** Every membership held under one email (any chapter), Generic Community first. */
    public function membershipsForEmail(string $email): array {
        $st = $this->db->prepare("SELECT member_id, chapter, status, expires_at FROM members
            WHERE email = :e ORDER BY (chapter = 'generic') DESC, id ASC");
        $st->execute(['e' => $email]);
        return $st->fetchAll();
    }

    /**
     * The account behind an email address (Generic Community row first), or null when the address
     * holds no membership. Used by the application form gate: a logged-out visitor whose address
     * belongs to a member is asked to sign in instead of being sent a verification code.
     * Returns member_id, full_name and status. Every status counts, struck-off included, so a
     * struck-off member cannot get past the gate as a guest.
     */
    public function accountForEmail(string $email): ?array {
        $st = $this->db->prepare("SELECT member_id, full_name, status FROM members
            WHERE email = :e ORDER BY (chapter = 'generic') DESC, id ASC LIMIT 1");
        $st->execute(['e' => trim($email)]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function findForIdReminder(string $usernameKey, string $email): ?array {
        $excluded = self::ID_REMINDER_EXCLUDED_STATUSES;
        $sql = 'SELECT m.member_id, m.email, m.full_name
                  FROM members m
                  JOIN member_profile p ON p.member_id = m.member_id
                 WHERE p.username_key = ?
                   AND p.username_verified_at IS NOT NULL
                   AND LOWER(m.email) = ?';
        $params = [$usernameKey, strtolower(trim($email))];
        if ($excluded) {
            $sql .= ' AND m.status NOT IN (' . implode(',', array_fill(0, count($excluded), '?')) . ')';
            array_push($params, ...$excluded);
        }
        $st = $this->db->prepare($sql . ' ORDER BY (m.chapter = \'generic\') DESC, m.id ASC LIMIT 1');
        $st->execute($params);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        // Struck-off members get no reminder (the page shows the same message either way).
        if ($row && (new MemberStrikeModel())->isStruck((string) $row['member_id'])) return null;
        return $row;
    }

    /** The Member ID attached to an application (typed on the renewal form, or set for a join), or null. Never throws. */
    public static function statedMemberId(array $app): ?string {
        try { return self::applicationMemberId($app); } catch (InvalidArgumentException $e) { return null; }
    }

    /**
     * What approval will do about the Member ID, for the reviewer:
     *   ['id' => 'A48213977', 'error' => null]  this ID is kept / reused (no new one is made)
     *   ['id' => null,        'error' => null]  nothing held yet: a new ID will be generated
     *   ['id' => null,        'error' => '...'] the ID on the application does not check out; approval would fail
     */
    public function idOutcome(array $app): array {
        if (self::chapterOf($app) === null) return ['id' => null, 'error' => null];
        try {
            $verified = $this->verifyRenewalMember($app);
            $own = $this->memberRowFor($app);                       // renewal: the chapter's own ID is kept
            if ($own) return ['id' => (string) $own['member_id'], 'error' => null];
            return ['id' => $this->sharedIdFor($app, $verified), 'error' => null];
        } catch (InvalidArgumentException $e) {
            return ['id' => null, 'error' => $e->getMessage()];
        }
    }

    /**
     * Numbers for the home page, from one aggregate query (no member rows are loaded):
     *   people       distinct Member IDs ever issued (one ID is one person, whatever clubs it covers)
     *   active       distinct Member IDs with at least one membership whose expires_at is still in the future
     *   memberships  membership rows (an ID in three clubs counts three times)
     * expires_at is stored in UTC. $nowUtc exists so tests can fix the clock; leave it out in real code.
     */
    public function memberStats(?string $nowUtc = null): array {
        return self::statsFrom($this->db, $nowUtc);
    }

    /** The query behind memberStats(), on any PDO connection (the tests run it on SQLite). */
    public static function statsFrom(PDO $db, ?string $nowUtc = null): array {
        $st = $db->prepare("
            SELECT SUM(CASE WHEN TRIM(member_id) <> '' THEN 1 ELSE 0 END) AS memberships,
                   COUNT(DISTINCT NULLIF(TRIM(member_id), '')) AS people,
                   COUNT(DISTINCT CASE WHEN expires_at > :now THEN NULLIF(TRIM(member_id), '') END) AS active
            FROM members");
        $st->execute(['now' => $nowUtc ?? gmdate('Y-m-d H:i:s')]);
        $r = $st->fetch() ?: [];
        return [
            'people'      => (int) ($r['people'] ?? 0),
            'active'      => (int) ($r['active'] ?? 0),
            'memberships' => (int) ($r['memberships'] ?? 0),
        ];
    }

    /** Plain-words description of an application, for the review screens. */
    public static function kindLabel(array $app, array $held): string {
        $chapter = self::chapterOf($app);
        $email = strtolower((string) $app['email']);
        if (self::isRenewal($app)) {
            // A "renewal" for a chapter they do not hold yet is really a join.
            $holdsThis = $chapter !== null && isset($held[$email . '|' . $chapter]);
            return ($chapter !== null && !$holdsThis) ? 'Existing member joining another chapter' : 'Renewal';
        }
        foreach (self::CHAPTERS as $c) {
            if ($c !== $chapter && isset($held[$email . '|' . $c])) return 'Existing member joining another chapter';
        }
        return 'New applicant';
    }

    /** The reviewer link on an application, or null. */
    public function linkFor(int $appId): ?array {
        try {
            $st = $this->db->prepare('SELECT member_id, linked_by, linked_at FROM membership_id_links WHERE application_id = :a');
            $st->execute(['a' => $appId]);
            return $st->fetch() ?: null;
        } catch (Throwable $e) { return null; }
    }

    /** A Generic Community member by ID, checked for format, existence and (unless confirmed) email. */
    private function genericRow(string $memberId, string $applicantEmail, bool $confirmOtherEmail): array {
        $id = strtoupper(trim($memberId));
        if (!preg_match('/^[A-Z]\d{' . self::MEMBER_ID_DIGITS . '}$/', $id)) {
            throw new Exception('A Member ID is one letter followed by ' . self::MEMBER_ID_DIGITS . ' digits, for example D48213977.');
        }
        $st = $this->db->prepare("SELECT * FROM members WHERE member_id = :m AND chapter = 'generic'");
        $st->execute(['m' => $id]);
        $g = $st->fetch();
        if (!$g) throw new Exception('No DCW Generic Community member has that ID.');
        if (strcasecmp((string) $g['email'], $applicantEmail) !== 0 && !$confirmOtherEmail) {
            throw new Exception('That ID belongs to a different email address (' . $g['email']
                . '). Tick "Link even if the email differs" if this is the same person.');
        }
        return $g;
    }

    private function clubChapterOrFail(array $app): string {
        $chapter = self::chapterOf($app);
        if ($chapter === null || $chapter === 'generic') {
            throw new Exception('Only club memberships can be linked to a Generic Member ID.');
        }
        return $chapter;
    }

    private function saveLink(int $appId, string $memberId, string $by): void {
        $this->db->prepare('INSERT INTO membership_id_links (application_id, member_id, linked_by)
            VALUES (:a, :m, :b)
            ON DUPLICATE KEY UPDATE member_id = VALUES(member_id), linked_by = VALUES(linked_by), linked_at = NOW()')
            ->execute(['a' => $appId, 'm' => $memberId, 'b' => $by]);
    }

    /** Open club application: remember which Generic ID to reuse at approval. */
    public function linkMemberId(array $app, string $memberId, string $by, bool $confirmOtherEmail): void {
        if (!in_array($app['status'], self::OPEN, true)) {
            throw new Exception('Only open applications can be linked. For an approved membership use "Change Member ID".');
        }
        $this->clubChapterOrFail($app);
        $g = $this->genericRow($memberId, (string) $app['email'], $confirmOtherEmail);
        $this->saveLink((int) $app['id'], (string) $g['member_id'], $by);
    }

    public function unlinkMemberId(int $appId): void {
        $this->db->prepare('DELETE FROM membership_id_links WHERE application_id = :a')->execute(['a' => $appId]);
    }

    /**
     * Already approved club membership (an old request that got its own ID): move it onto the
     * Generic ID. Returns the ID it had before. The member keeps their dates, and their profile, strikes, tickets, points, attendance and loans move with the ID.
     */
    public function relinkApproved(array $app, string $memberId, string $by, bool $confirmOtherEmail): string {
        $chapter = $this->clubChapterOrFail($app);
        if ($app['status'] !== 'Accepted') throw new Exception('Only an approved membership can have its ID changed.');
        $row = $this->memberRowFor($app);
        if (!$row) throw new Exception('No member record was found for this application.');

        $g = $this->genericRow($memberId, (string) $app['email'], $confirmOtherEmail);
        $new = (string) $g['member_id'];
        if ($row['member_id'] === $new) throw new Exception('This member already has that ID.');

        $st = $this->db->prepare('SELECT id FROM members WHERE member_id = :m AND chapter = :c AND id <> :id');
        $st->execute(['m' => $new, 'c' => $chapter, 'id' => $row['id']]);
        if ($st->fetch()) throw new Exception('Someone already holds that ID in this club.');

        $this->db->beginTransaction();
        try {
            $this->db->prepare('UPDATE members SET member_id = :m WHERE id = :id')->execute(['m' => $new, 'id' => $row['id']]);
            $this->saveLink((int) $app['id'], $new, $by);
            $this->moveMemberRecords((string) $row['member_id'], $new);
            $this->db->commit();
        } catch (Throwable $e) { $this->db->rollBack(); throw $e; }
        return (string) $row['member_id'];
    }


    /**
     * Moves everything a member has done from their old ID to the new one. Runs inside the caller's
     * transaction, so either all of it moves or none of it does. If the new ID already has its own
     * row where only one may exist (a profile, say), it stops and names the table rather than merge.
     */
    private function moveMemberRecords(string $old, string $new): void {
        foreach (self::MEMBER_ID_COLUMNS as [$table, $col]) {
            try {
                $this->db->prepare("UPDATE `$table` SET `$col` = :n WHERE `$col` = :o")->execute(['n' => $new, 'o' => $old]);
            } catch (PDOException $e) {
                $code = (string) $e->getCode();
                if ($code === '42S02' || $code === '42S22') continue;     // module not installed here
                if ($code === '23000') {
                    throw new Exception('Both IDs already have records in "' . $table . '". Merge them by hand first; nothing was changed.');
                }
                throw $e;
            }
        }
    }
}
