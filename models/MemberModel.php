<?php
/**
 * DCW Engage - Membership review + members.
 * Reads the existing applications/forms tables; only form_type 'membership-%'
 * rows are ever visible or changeable through this class.
 *
 * Review queue and Members tab are paged and filtered in SQL:
 *   applicationsPage()  queue rows (scope, slug, status, search), 50 per page
 *   membersPage()       one entry per Member ID, built from the members table, 50 per page
 *   statusCounts() / peopleCount() / countAwaiting()   sidebar and dashboard numbers
 *   memberStats()      home page numbers (people, active, memberships) from one aggregate query
 * Nothing here loads every application or every member into PHP.
 */
require_once __DIR__ . '/MemberStrikeModel.php';
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/MemberLists.php';
require_once __DIR__ . '/MemberReview.php';
require_once __DIR__ . '/MemberLinking.php';

class MemberModel {
    use MemberLists;
    use MemberReview;
    use MemberLinking;

    const TERM = '+1 year';                       // membership length, confirm with organizers
    const OPEN = ['New', 'Submitted', 'Under Review'];
    const CHAPTERS = ['generic', 'amu', 'jamia', 'photographers'];

    /** Rows per page in the review queue and the Members tab. */
    const PER_PAGE = 50;

    /** A search looks at most this many candidate applications (newest first) before checking answers in PHP. */
    const SEARCH_CANDIDATES = 1500;

    /**
     * members.status values that must NOT get their Member ID emailed by the "Forgot your Member ID?"
     * page (e.g. a membership a reviewer has struck off).
     */
    const ID_REMINDER_EXCLUDED_STATUSES = ['struck_off'];

    /** Chapter key -> club display name (used in emails). Keep in sync with LABELS. */
    const CHAPTER_NAMES = [
        'generic'       => 'DCW Generic Community',
        'amu'           => 'Wiki Club AMU',
        'jamia'         => 'Wiki Club Jamia',
        'photographers' => 'DCW Photographers Club',
    ];

    /** Display name -> chapter key (the renewal form stores the display name). Keep in sync with CHAPTER_NAMES. */
    const LABELS = [
        'DCW Generic Community' => 'generic', 'Wiki Club AMU' => 'amu',
        'Wiki Club Jamia' => 'jamia', 'DCW Photographers Club' => 'photographers',
    ];

    /**
     * First letter of a member ID, as a hint to the chapter it was FIRST issued for: D = DCW,
     * A = AMU, J = Jamia, P = Photographers. Letters must stay unique per chapter. The letter
     * says where the ID came from, not which memberships it covers: one person keeps one ID
     * for every chapter they join, in any order.
     */
    const ID_PREFIX = ['generic' => 'D', 'amu' => 'A', 'jamia' => 'J', 'photographers' => 'P'];

    /** Number of random digits after the letter, e.g. A48213977 (9 characters in total). */
    const MEMBER_ID_DIGITS = 8;

    /**
     * Key of the Member ID answer in a renewal form's form_data. The form builder makes a key
     * from the question's label, so rewording the question changes it: re-check after any edit.
     */
    const RENEWAL_ID_FIELD = 'membership_id';

    /**
     * Key under which views/forms/renderer.php stores the Member ID of someone joining another
     * chapter on a normal membership form (from the session of a signed-in member, or the ID a
     * guest typed on /membership). It is set by the server, never by a form field.
     */
    const JOIN_ID_FIELD = 'join_member_id';

    /**
     * Keys that can hold the chapter answer on a renewal form, newest first. Older saved
     * applications used 'chapter'; the current form calls it 'your_membership' (confirm this).
     */
    const RENEWAL_CHAPTER_FIELDS = ['your_membership', 'chapter'];

    private $db;

    public function __construct() { $this->db = DB::getInstance()->getConnection(); }

    public static function isRenewal(array $app): bool {
        return str_starts_with($app['form_type'], 'membership-renewal');
    }

    /**
     * Chapter named in a membership form's slug, or null when the slug does not name one.
     *   membership-amu, membership-amu-2027           -> amu   (join forms)
     *   membership-renewal-amu-2027                   -> amu   (a chapter's own renewal form)
     *   membership-renewal-2026                       -> null  (the shared renewal form: chapter is an answer)
     * Used for the chapter of an application AND for which forms a chapter coordinator may manage.
     */
    public static function chapterOfSlug(string $slug): ?string {
        if (!str_starts_with($slug, 'membership-')) return null;
        $rest = substr($slug, strlen('membership-'));
        if (str_starts_with($rest, 'renewal-')) $rest = substr($rest, strlen('renewal-'));
        foreach (self::CHAPTERS as $c) {
            if ($rest === $c || str_starts_with($rest, $c . '-')) return $c;
        }
        return null;
    }

    public static function chapterOf(array $app): ?string {
        $fromSlug = self::chapterOfSlug((string) $app['form_type']);
        if (self::isRenewal($app)) {
            if ($fromSlug !== null) return $fromSlug;   // a chapter's own renewal form
            $d = json_decode($app['form_data'] ?? '', true) ?: [];   // the shared renewal form: read the answer
            $label = '';
            foreach (self::RENEWAL_CHAPTER_FIELDS as $key) {
                if (!empty($d[$key])) { $label = trim((string) $d[$key]); break; }
            }
            return self::LABELS[$label] ?? null;
        }
        return $fromSlug;
    }

    /**
     * True when the chapter is DCW itself (the generic community) or unknown,
     * i.e. NOT a separate club. Emails use this to say "DCW" instead of a club name.
     */
    public static function isDcw(?string $chapter): bool {
        return $chapter === null || $chapter === 'generic';
    }

    /**
     * Public WhatsApp group invite link for a chapter, from config.php ('whatsapp' block), or null.
     * Null when the chapter is unknown, nothing is set, or the value is not a chat.whatsapp.com link
     * (a typo must never put an arbitrary URL in an official email; a warning is logged instead).
     * This is the only place that knows where the links live.
     */
    public static function whatsappLinkFor(?string $chapter): ?string {
        static $links = null;
        if ($links === null) {
            $links = [];
            $file = __DIR__ . '/../includes/config.php';
            if (is_file($file)) {
                $config = require $file;
                if (is_array($config['whatsapp'] ?? null)) $links = $config['whatsapp'];
            }
        }
        if ($chapter === null || !in_array($chapter, self::CHAPTERS, true)) return null;
        $url = trim((string) ($links[$chapter] ?? ''));
        if ($url === '') return null;
        if (!preg_match('#^https://chat\.whatsapp\.com/[A-Za-z0-9]+/?(\?[A-Za-z0-9=&%._-]*)?$#', $url)) {
            if (function_exists('app_log')) app_log("WhatsApp link for chapter '$chapter' in config.php is not a chat.whatsapp.com invite link; ignored.");
            return null;
        }
        return $url;
    }

    /** Chapter key hinted at by a member ID's first letter ('A48213977' -> 'amu'), or null if it doesn't fit the format. */
    public static function chapterFromMemberId(string $memberId): ?string {
        if (!preg_match('/^([A-Z])\d{' . self::MEMBER_ID_DIGITS . '}$/', $memberId, $m)) return null;
        $chapter = array_search($m[1], self::ID_PREFIX, true);
        return $chapter === false ? null : $chapter;
    }

    /**
     * The Member ID attached to an application, or null when there is none.
     *   - renewal form: the answer under RENEWAL_ID_FIELD
     *   - any other membership form: JOIN_ID_FIELD, set by the renderer for someone joining
     *     another chapter (signed-in member, or a guest who typed their ID)
     *   - given but not letter + 8 digits, or an unknown letter -> InvalidArgumentException
     *   - otherwise the ID, trimmed and upper-cased
     */
    public static function applicationMemberId(array $app): ?string {
        $d = json_decode($app['form_data'] ?? '', true) ?: [];
        $key = self::isRenewal($app) ? self::RENEWAL_ID_FIELD : self::JOIN_ID_FIELD;
        $id = strtoupper(trim((string) ($d[$key] ?? '')));
        if ($id === '') return null;
        if (self::chapterFromMemberId($id) === null) {
            throw new InvalidArgumentException('That Member ID is not valid. It is one letter ('
                . implode(', ', array_values(self::ID_PREFIX)) . ') followed by ' . self::MEMBER_ID_DIGITS . ' digits, for example A48213977.');
        }
        return $id;
    }

    /**
     * Member ID entered on a renewal form (answer key RENEWAL_ID_FIELD in form_data).
     * Kept for older callers; returns null for anything that is not a renewal form.
     */
    public static function renewalMemberId(array $app): ?string {
        return self::isRenewal($app) ? self::applicationMemberId($app) : null;
    }

    /**
     * Verify the Member ID on an application (a renewal, or a member joining another chapter).
     *   - no ID given -> null (the caller treats it as a normal application)
     *   - malformed ID -> InvalidArgumentException (from applicationMemberId)
     *   - no member with that ID and this email -> InvalidArgumentException
     *   - joining a chapter the person already holds -> InvalidArgumentException (use renewal)
     *   - otherwise a members row: the one for the chosen chapter if it exists (a plain
     *     renewal), else the person's Generic Community row, else any other membership under
     *     that ID. The ID is then shared instead of a new one being made. ANY chapter's ID works.
     * The applicant's email is the one they verified (magic link, or the signed-in session), so a
     * match proves the ID is theirs.
     * The error is deliberately the same for "no such ID" and "someone else's ID", so IDs can't be probed.
     * Call this when the form is submitted and again on approval.
     */
    public function verifyRenewalMember(array $app): ?array {
        $id = self::applicationMemberId($app);
        if ($id === null) return null;

        $st = $this->db->prepare('SELECT * FROM members WHERE member_id = :m');
        $st->execute(['m' => $id]);
        $mine = array_values(array_filter($st->fetchAll(),
            fn($r) => strcasecmp((string) $r['email'], (string) $app['email']) === 0));

        $chapter = self::chapterOf($app);   // from the chapter answer on the form; may be null if not answered yet
        $row = null;
        foreach ($mine as $r) {
            if ($chapter !== null && $r['chapter'] === $chapter) { $row = $r; break; }   // plain renewal
        }
        if ($row !== null && !self::isRenewal($app)) {
            throw new InvalidArgumentException('You already hold this membership. Use the renewal option to extend it.');
        }
        if ($row === null) {
            foreach ($mine as $r) {
                if ($r['chapter'] === 'generic') { $row = $r; break; }                   // joining with the Generic ID
            }
            if ($row === null && $mine) $row = $mine[0];                                 // joining with a club ID
        }

        if ($row === null) {
            throw new InvalidArgumentException('We could not match that Member ID to your email address and chosen membership. '
                . (self::isRenewal($app)
                    ? 'Please check it, or go back and apply as a new member.'
                    : 'Please check it, or go back to the membership page and leave the Member ID empty.'));
        }
        return $row;
    }

    /**
     * Which chapters this staff member may see. null = all chapters.
     *   owner, membership_reviewer (DCW Generic Reviewers) -> all
     *   membership_coordinator -> only the chapters assigned in membership_scopes
     *   anyone else (including organizers, who only work with forms) -> none
     *
     * $roles is the person's FULL role list (array). An account can hold several
     * roles, and admin_users.role only holds the primary one, so callers must pass
     * the whole list (e.g. from admin_user_roles). A single role string still works.
     */
    public function scopeFor($roles, string $email): ?array {
        $roles = is_array($roles)
            ? $roles
            : array_filter(array_map('trim', explode(',', (string) $roles)));
        if (array_intersect($roles, ['owner', 'membership_reviewer'])) return null;   // all chapters
        if (!in_array('membership_coordinator', $roles, true)) return [];
        return $this->chaptersFor($email);
    }

    public function chaptersFor(string $email): array {
        $st = $this->db->prepare('SELECT chapter FROM membership_scopes WHERE email = :e');
        $st->execute(['e' => strtolower(trim($email))]);
        return $st->fetchAll(PDO::FETCH_COLUMN);
    }

    /**
     * Emails of every account that holds the membership_coordinator role.
     * Roles live in admin_user_roles (one row per role); admin_users.role is only the
     * primary role, so a person who is also, say, an Organizer would be missed by
     * checking that column alone. Accounts with no rows in admin_user_roles fall back
     * to their primary role, matching InviteModel::rolesFor().
     */
    public function coordinators(): array {
        $st = $this->db->query(
            "SELECT u.email
               FROM admin_users u
              WHERE EXISTS (SELECT 1 FROM admin_user_roles r
                             WHERE r.admin_id = u.id AND r.role = 'membership_coordinator')
                 OR (u.role = 'membership_coordinator'
                     AND NOT EXISTS (SELECT 1 FROM admin_user_roles r2 WHERE r2.admin_id = u.id))
              ORDER BY u.email"
        );
        return $st->fetchAll(PDO::FETCH_COLUMN);
    }

    public function setChapters(string $email, array $chapters): void {
        $email  = strtolower(trim($email));
        $coords = array_map('strtolower', $this->coordinators());
        if (!in_array($email, $coords, true)) throw new Exception('Not a membership coordinator.');
        $chapters = array_values(array_intersect(self::CHAPTERS, $chapters));
        $this->db->beginTransaction();
        try {
            $this->db->prepare('DELETE FROM membership_scopes WHERE email = :e')->execute(['e' => $email]);
            $ins = $this->db->prepare('INSERT INTO membership_scopes (email, chapter) VALUES (:e, :c)');
            foreach ($chapters as $c) $ins->execute(['e' => $email, 'c' => $c]);
            $this->db->commit();
        } catch (Throwable $e) { $this->db->rollBack(); throw $e; }
    }

    /** Single rule used by the queue AND the detail/actions, so they cannot disagree. */
    public static function inScope(array $app, ?array $scope): bool {
        return $scope === null || in_array(self::chapterOf($app), $scope, true);
    }

    public function formSlugs(): array {
        return $this->db->query("SELECT form_type FROM forms WHERE form_type LIKE 'membership-%' ORDER BY form_type")
            ->fetchAll(PDO::FETCH_COLUMN);
    }

    /** Every table that stores a Member ID, as [table, column]. Add new ones here. */
    private const MEMBER_ID_COLUMNS = [
        ['member_profile', 'member_id'], ['member_directory_optout', 'member_id'], ['member_bulk_optout', 'member_id'],
        ['member_strikes', 'member_id'], ['member_cards', 'member_id'], ['member_tickets', 'member_id'],
        ['ch_attendance', 'member_id'], ['ch_eligibility_snapshots', 'member_id'],
        ['ch_session_hosts', 'member_id'], ['tech_contributors', 'member_id'],
        ['event_attendance', 'member_id'], ['point_awards', 'member_id'], ['point_claims', 'member_id'],
        ['points_ledger', 'member_id'], ['redemptions', 'member_id'],
        ['asset_requests', 'member_id'], ['asset_requests', 'open_member_id'],
        ['asset_loans', 'holder_member_id'], ['asset_loans', 'open_member_id'],
        ['asset_loans', 'custodian_member_id'], ['asset_loans', 'picker_member_id'],
        ['asset_pickups', 'picker_member_id'], ['asset_message_reads', 'member_id'],
        ['asset_defaults', 'member_id'],
        ['wiki_activity_members', 'member_id'], ['wiki_activity_wikis', 'member_id'],
        ['wiki_activity_daily', 'member_id'],
        ['contest_participants', 'member_id'], ['contest_pages', 'member_id'],
        ['contest_blocks', 'member_id'], ['contest_messages', 'member_id'],
        ['contest_winners', 'member_id'],
    ];
}
