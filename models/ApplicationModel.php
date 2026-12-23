<?php
/**
 * DCW Engage - Application Model
 * 
 * Enforces the State Machine (Draft -> Submitted -> Under Review)
 * and handles Magic Link generation.
 *
 * "Discarded" is a staff-only status for spam / junk applications: it is set silently (no email),
 * hides the application from the review queue, and can be undone ("Restore" sets it back to New).
 * Applicants never see it: the public tracking lookup reports a discarded application as "Under Review",
 * and the member dashboard does the same (see dash_app_status() in includes/member_requests.php).
 *
 * "Dispatched" is for swag forms only: Accepted -> Dispatched, with the delivery details stored in
 * application_dispatches. It is deliberately NOT in VALID_STATUSES, so updateStatus(), updateStatusBulk() and
 * updateStatusIfOpen() can never set it; the only way is dispatch(), which needs the delivery details.
 * A dispatch is either by courier (courier + consignment/AWB number, optional https tracking link) or
 * HAND-DELIVERED (courier is HAND_DELIVERY, no AWB, no tracking link). Anything that shows dispatch details
 * should use isHandDelivery() and say "Delivered by hand" instead of printing an empty AWB.
 *
 * Review queue (views/admin/application_review.php) reads through statusCountsByForm() and reviewRows():
 * counts come from one GROUP BY query and rows are paged per program, without form_data.
 */

require_once __DIR__ . '/../includes/application_files.php';
require_once __DIR__ . '/MemberModel.php';
require_once __DIR__ . '/FormModel.php';   // FormModel::isOpen(): the one open/closed rule (active + deadline)

class ApplicationModel {
    /** Every status updateStatus() and friends may set. 'Dispatched' is NOT here: see dispatch(). Keep in sync with the ENUM. */
    private const VALID_STATUSES = ['Draft', 'New', 'Submitted', 'Under Review', 'Accepted', 'Rejected', 'Discarded'];

    /**
     * Statuses an applicant can no longer edit (resume page and saveApplication() both use this list).
     */
    public const LOCKED_STATUSES = ['Under Review', 'Accepted', 'Rejected', 'Discarded', 'Dispatched'];

    /** Couriers offered when marking a swag application as dispatched. */
    public const COURIERS = ['India Post', 'DTDC', 'Delhivery', 'Blue Dart', 'Other'];

    /**
     * Stored in application_dispatches.courier when a swag item was handed over in person.
     * Such a dispatch has no AWB number (stored as an empty string) and no tracking link (NULL).
     */
    public const HAND_DELIVERY = 'Delivered by hand';

    /**
     * Applicant-facing status groups for the "My applications" filter (/member/applications).
     * Keys are what the page puts in ?status=; values are [label, stored statuses].
     * 'Discarded' sits under "Under review" on purpose: applicants are never told it was discarded.
     */
    public const STATUS_GROUPS = [
        'draft'     => ['Draft',        ['Draft']],
        'submitted' => ['Submitted',    ['New', 'Submitted']],
        'review'    => ['Under review', ['Under Review', 'Discarded']],
        'accepted'  => ['Accepted',     ['Accepted']],
        'dispatched'=> ['Dispatched',   ['Dispatched']],
        'rejected'  => ['Not accepted', ['Rejected']],
    ];

    private $db;

    public function __construct() {
        $this->db = DB::getInstance()->getConnection();
    }

    /**
     * Check if user already has an application for this form
     */
    public function getApplicationByEmail($formId, $email) {
        $stmt = $this->db->prepare("SELECT * FROM applications WHERE form_id = :form_id AND email = :email");
        $stmt->execute([
            'form_id' => $formId,
            'email' => $email
        ]);
        return $stmt->fetch();
    }

    /**
     * Server-side guard: refuse the save when the form is closed (switched off
     * or past its deadline). Throws InvalidArgumentException with a message
     * that is safe to show to the applicant.
     */
    private function assertFormOpen($formId) {
        $stmt = $this->db->prepare("SELECT is_active, deadline_at FROM forms WHERE id = :id");
        $stmt->execute(['id' => $formId]);
        $form = $stmt->fetch();

        if (!$form) {
            throw new InvalidArgumentException('This form could not be found.');
        }
        if (!FormModel::isOpen($form)) {
            throw new InvalidArgumentException(
                !empty($form['deadline_at']) && (int) $form['is_active']
                    ? 'Applications for this form closed on ' . ist_label($form['deadline_at']) . '.'
                    : 'This form is no longer accepting applications.'
            );
        }
    }

    /**
     * Membership renewals only: before a renewal is submitted (any status other than Draft),
     * the Membership ID on the form must match a real member who owns that email address
     * (and chosen chapter). Drafts are saved as they are, since the ID may not be filled in yet.
     * Throws InvalidArgumentException with a message that is safe to show to the applicant.
     * Every other form type is left alone.
     */
    private function assertValidRenewal($formId, $email, $status, $formDataJson) {
        if ($status === 'Draft') return;

        $stmt = $this->db->prepare("SELECT form_type FROM forms WHERE id = :id");
        $stmt->execute(['id' => $formId]);
        $formType = (string) $stmt->fetchColumn();
        if (!str_starts_with($formType, 'membership-renewal')) return;

        $app = ['form_type' => $formType, 'form_data' => $formDataJson, 'email' => $email];
        $member = (new MemberModel())->verifyRenewalMember($app);   // throws if the ID is malformed or unmatched
        if ($member === null) {
            throw new InvalidArgumentException('Please enter your Membership ID to renew. '
                . 'If you do not have one, apply as a new member instead.');
        }
    }

    /** True when this application is a Draft that staff sent back for more information. */
    public function isSentBackDraft(int $appId): bool {
        $stmt = $this->db->prepare("SELECT 1 FROM applications WHERE id = :id AND status = 'Draft' AND sent_back_at IS NOT NULL");
        $stmt->execute(['id' => $appId]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * "Needs information": return the application to the applicant as a Draft and remember that staff sent it
     * back, so it can still be resubmitted after the form's deadline (see saveApplication()).
     */
    public function sendBack(int $appId): void {
        $stmt = $this->db->prepare("UPDATE applications SET status = 'Draft', sent_back_at = UTC_TIMESTAMP() WHERE id = :id");
        $stmt->execute(['id' => $appId]);
    }

    /**
     * History of reviewer decisions on an application (table application_history, see
     * migrations/2026_12_02_application_history.sql). It mirrors MemberModel's membership_decisions.
     *
     * A decision is already saved when it is recorded here, so none of these methods may fail the request:
     * if the table is missing (migration not run yet) or the write fails, the problem is logged and the
     * caller carries on. Without the table, history() is empty and lastInfoMessage() is null, so the review
     * page behaves exactly as it did before.
     */
    public const HISTORY_DECISIONS = ['under_review', 'approved', 'rejected', 'info_requested', 'link_resent',
                                      'discarded', 'restored', 'dispatched', 'marked_declined', 'letter_resent'];

    /** $reason is the reviewer's note or message; empty means none. $by is currentAdminIdentifier(). */
    public function recordHistory(int $appId, string $decision, ?string $reason, string $by): void {
        if (!in_array($decision, self::HISTORY_DECISIONS, true)) {
            throw new InvalidArgumentException("Unknown history decision: $decision");
        }
        $reason = $reason === null ? '' : trim($reason);
        try {
            $this->db->prepare('INSERT INTO application_history (application_id, decision, reason, decided_by)
                VALUES (:a, :d, :r, :b)')
                ->execute(['a' => $appId, 'd' => $decision, 'r' => $reason === '' ? null : $reason, 'b' => $by]);
        } catch (Throwable $e) {
            app_log("Application history not recorded for application #$appId ($decision): " . $e->getMessage());
        }
    }

    /** Newest first. Empty when there is none (or the table does not exist yet). */
    public function history(int $appId): array {
        try {
            $st = $this->db->prepare('SELECT decision, reason, decided_by, decided_at
                FROM application_history WHERE application_id = :a ORDER BY id DESC');
            $st->execute(['a' => $appId]);
            return $st->fetchAll();
        } catch (Throwable $e) {
            app_log("Application history not read for application #$appId: " . $e->getMessage());
            return [];
        }
    }

    /**
     * What the reviewers last asked this applicant for: the newest info_requested entry. A later link_resent
     * note is never returned here. Null when the application was never sent back since history began.
     */
    public function lastInfoMessage(int $appId): ?string {
        try {
            $st = $this->db->prepare("SELECT reason FROM application_history
                WHERE application_id = :a AND decision = 'info_requested' ORDER BY id DESC LIMIT 1");
            $st->execute(['a' => $appId]);
            $r = $st->fetchColumn();
            return ($r === false || $r === null || trim((string) $r) === '') ? null : (string) $r;
        } catch (Throwable $e) {
            app_log("Last info message not read for application #$appId: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Save or update an application
     */
    public function saveApplication($formId, $email, $applicantName, $status, $formDataJson, $appId = null, $trackingId = null) {
        // Deadline / closed-form guard. A closed form takes no NEW applications
        // and no final submissions (a new application, or any save that is not
        // a Draft, is refused). Saving an existing draft as a draft still works.
        //
        // Exception: an application staff SENT BACK for more information (sent_back_at is set and it is a
        // Draft) can always be resubmitted. Staff asked for it, usually after the deadline, and without this
        // the applicant could never answer.
        if (!$appId || $status !== 'Draft') {
            if (!($appId && $this->isSentBackDraft((int) $appId))) {
                $this->assertFormOpen($formId);
            }
        }

        // Renewals must carry a valid Membership ID before they can be submitted.
        $this->assertValidRenewal($formId, $email, $status, $formDataJson);

        if ($appId) {
            // Check State Machine before allowing update
            $stmt = $this->db->prepare("SELECT status FROM applications WHERE id = :id");
            $stmt->execute(['id' => $appId]);
            $currentStatus = $stmt->fetchColumn();

            // Discarded and Dispatched are locked too: an applicant must not be able to edit a discarded
            // application and quietly bring it back into the review queue, or overwrite a dispatched one.
            if (in_array($currentStatus, self::LOCKED_STATUSES, true)) {
                throw new Exception("This application is locked and cannot be edited.");
            }

            // tracking_id is deliberately not touched here — it's assigned
            // once at creation and stays the same across every Draft -> New
            // edit, so an applicant's tracking ID never changes underneath
            // them.
            $stmt = $this->db->prepare("UPDATE applications SET applicant_name = :name, status = :status, form_data = :data WHERE id = :id");
            $stmt->execute([
                'name' => $applicantName,
                'status' => $status,
                'data' => $formDataJson,
                'id' => $appId
            ]);
            ApplicationFiles::sync($this->db, (int) $appId, $formDataJson);
            return $appId;
        } else {
            // A handful of retries against the UNIQUE constraint, not a
            // check-then-insert — the space is ~1.1 trillion codes (see
            // generateTrackingId()), so a genuine collision is not expected
            // to ever actually happen; this only guards against it.
            $maxAttempts = 5;
            for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                // The caller's reserved ID (its uploads are already named with it) is tried first;
                // only a clash gets a fresh one. File access never depends on the ID in a file name.
                if ($attempt > 1 || !$trackingId) {
                    $trackingId = self::generateTrackingId();
                }
                try {
                    $stmt = $this->db->prepare("INSERT INTO applications (form_id, email, applicant_name, status, form_data, tracking_id) VALUES (:form_id, :email, :name, :status, :data, :tracking_id)");
                    $stmt->execute([
                        'form_id' => $formId,
                        'email' => $email,
                        'name' => $applicantName,
                        'status' => $status,
                        'data' => $formDataJson,
                        'tracking_id' => $trackingId
                    ]);
                    $newId = $this->db->lastInsertId();   // read before sync() inserts anything
                    ApplicationFiles::sync($this->db, (int) $newId, $formDataJson);
                    return $newId;
                } catch (PDOException $e) {
                    // Only retry a tracking_id clash specifically — a
                    // duplicate (form_id, email) race on uniq_form_email is
                    // a real error the caller needs to see, not something a
                    // fresh tracking_id would ever fix.
                    $isTrackingIdClash = isset($e->errorInfo[2]) && str_contains($e->errorInfo[2], 'tracking_id');
                    if (!$isTrackingIdClash || $attempt === $maxAttempts) {
                        throw $e;
                    }
                }
            }
        }
    }

    /**
     * Random public-facing ID, e.g. 'DCW-7K4N9XQ2'. Deliberately unrelated
     * to the row's auto-increment id (see #32) so it can't be walked by
     * guessing neighbouring numbers or used to infer how many applications
     * a form has received.
     *
     * Alphabet excludes 0/O/1/I/L, which read alike when an applicant is
     * typing the code back in by hand on the tracking lookup page.
     *
     * Public so a new submission can reserve its ID before saving, name its uploaded files with it,
     * and then pass it to saveApplication(). Nothing is written to the database here.
     */
    public static function generateTrackingId() {
        $alphabet = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
        $code = '';
        for ($i = 0; $i < 8; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        return 'DCW-' . $code;
    }

    /**
     * Fetch just the tracking ID for a row — e.g. right after
     * saveApplication() hands back a freshly-inserted row's id, which is
     * all it returns.
     */
    public function getTrackingId($id) {
        $stmt = $this->db->prepare("SELECT tracking_id FROM applications WHERE id = :id");
        $stmt->execute(['id' => $id]);
        return $stmt->fetchColumn();
    }

    /**
     * Look up a single application by the combination of its tracking ID
     * and the email it was submitted with — the public "check my status"
     * lookup on the homepage (see #32). Both must match; a tracking ID
     * alone is not treated as sufficient, since (unlike the id it replaces)
     * it is otherwise unguessable but an applicant's email is often not a
     * secret, so requiring both keeps a single leaked/guessed value from
     * being enough on its own.
     *
     * This is the applicant-facing lookup, so a Discarded application is reported as
     * "Under Review": the applicant is never told it was discarded as spam.
     */
    public function getApplicationByTrackingIdAndEmail($trackingId, $email) {
        $stmt = $this->db->prepare("
            SELECT a.*, JSON_UNQUOTE(JSON_EXTRACT(f.schema_json, '$.title')) as form_title
            FROM applications a
            JOIN forms f ON a.form_id = f.id
            WHERE a.tracking_id = :tracking_id AND a.email = :email
        ");
        $stmt->execute(['tracking_id' => $trackingId, 'email' => $email]);
        $row = $stmt->fetch();
        if ($row && ($row['status'] ?? '') === 'Discarded') {
            $row['status'] = 'Under Review';
        }
        return $row;
    }

    /**
     * Every application submitted with this email, newest first. Powers "My applications" on the
     * member dashboard (/member/dashboard), which passes the signed-in member's own email, so
     * nobody sees anyone else's applications.
     *
     * The status is returned as stored. This is applicant-facing data, so the caller must map
     * 'Discarded' to "Under Review" (dash_app_status() does), like getApplicationByTrackingIdAndEmail().
     * Deliberately does not return form_data: the list needs only the title, type, status and IDs.
     */
    public function listForMember($email) {
        $stmt = $this->db->prepare("
            SELECT a.id, a.status, a.tracking_id, a.created_at,
                   f.form_type,
                   JSON_UNQUOTE(JSON_EXTRACT(f.schema_json, '$.title')) AS form_title
            FROM applications a
            JOIN forms f ON a.form_id = f.id
            WHERE a.email = :email
            ORDER BY a.created_at DESC
        ");
        $stmt->execute(['email' => $email]);
        return $stmt->fetchAll();
    }

    /**
     * Years (newest first) in which this email has applied. Fills the "Year" filter
     * on /member/applications.
     */
    public function yearsForMember($email) {
        $stmt = $this->db->prepare("SELECT DISTINCT YEAR(created_at) FROM applications WHERE email = :email ORDER BY 1 DESC");
        $stmt->execute(['email' => $email]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * One page of this member's applications, filtered in the database (/member/applications).
     * $q matches the form title, form type or tracking ID. $group is a key of STATUS_GROUPS ('' = all).
     * Drafts come first, then newest first. Returns ['total' => int, 'rows' => array].
     * Like listForMember(), the status is returned as stored: the caller maps it with dash_app_status().
     * form_data is deliberately not returned.
     */
    public function searchForMember($email, $q = '', $group = '', $year = 0, $limit = 20, $offset = 0) {
        $where = ['a.email = :email'];
        $args  = ['email' => $email];

        if ($q !== '') {
            // Separate placeholders: PDO does not allow reusing one named placeholder when emulation is off.
            $where[] = "(JSON_UNQUOTE(JSON_EXTRACT(f.schema_json, '$.title')) LIKE :q1 OR a.tracking_id LIKE :q2 OR f.form_type LIKE :q3)";
            $like = '%' . addcslashes($q, '\\%_') . '%';
            $args['q1'] = $args['q2'] = $args['q3'] = $like;
        }
        if ($group !== '' && isset(self::STATUS_GROUPS[$group])) {
            $marks = [];
            foreach (self::STATUS_GROUPS[$group][1] as $i => $st) {
                $marks[] = ':st' . $i;
                $args['st' . $i] = $st;
            }
            $where[] = 'a.status IN (' . implode(',', $marks) . ')';
        }
        if ($year > 0) {
            $where[] = 'YEAR(a.created_at) = :year';
            $args['year'] = (int) $year;
        }
        $whereSql = implode(' AND ', $where);

        $stmt = $this->db->prepare("SELECT COUNT(*) FROM applications a JOIN forms f ON a.form_id = f.id WHERE $whereSql");
        $stmt->execute($args);
        $total = (int) $stmt->fetchColumn();

        $limit  = max(1, (int) $limit);
        $offset = max(0, (int) $offset);
        $stmt = $this->db->prepare("
            SELECT a.id, a.status, a.tracking_id, a.created_at,
                   f.form_type,
                   JSON_UNQUOTE(JSON_EXTRACT(f.schema_json, '$.title')) AS form_title
            FROM applications a
            JOIN forms f ON a.form_id = f.id
            WHERE $whereSql
            ORDER BY (a.status = 'Draft') DESC, a.created_at DESC, a.id DESC
            LIMIT $limit OFFSET $offset
        ");
        $stmt->execute($args);

        return ['total' => $total, 'rows' => $stmt->fetchAll()];
    }

    /**
     * Generate a Magic Link for resuming/editing
     */
    public function generateMagicLink($applicationId, $isDraft = true) {
        $config = require __DIR__ . '/../includes/config.php';
        $expiryStr = $isDraft ? $config['security']['magic_link_expiry_draft'] : $config['security']['magic_link_expiry_edit'];
        $expiresAt = date('Y-m-d H:i:s', strtotime($expiryStr));
        
        $token = bin2hex(random_bytes(32));

        $stmt = $this->db->prepare("INSERT INTO magic_links (application_id, token, expires_at) VALUES (:app_id, :token, :expires)");
        $stmt->execute([
            'app_id' => $applicationId,
            'token' => $token,
            'expires' => $expiresAt
        ]);

        return $token;
    }

    /**
     * Get Application by Magic Link Token
     * (f.deadline_at is included so the resume page can show a "closed" notice
     * with FormModel::isOpen($row) instead of an editable form.)
     */
    public function getApplicationByToken($token) {
        $stmt = $this->db->prepare("
            SELECT a.*, f.schema_json, f.form_type, f.is_active, f.deadline_at, f.notify_emails, m.expires_at
            FROM magic_links m
            JOIN applications a ON m.application_id = a.id
            JOIN forms f ON a.form_id = f.id
            WHERE m.token = :token
        ");
        $stmt->execute(['token' => $token]);
        $row = $stmt->fetch();
        
        if ($row && strtotime($row['expires_at']) > time()) {
            return $row;
        }
        return false;
    }

    /**
     * Get all applications with form details
     * (includes Discarded rows; loads form_data too, so do NOT use it for a queue:
     * the review queue uses statusCountsByForm() + reviewRows() instead)
     */
    public function getAllApplications() {
        $stmt = $this->db->query("
            SELECT a.*, JSON_UNQUOTE(JSON_EXTRACT(f.schema_json, '$.title')) as form_title, f.form_type 
            FROM applications a 
            JOIN forms f ON a.form_id = f.id 
            ORDER BY a.created_at DESC
        ");
        return $stmt->fetchAll();
    }

    // ---------------------------------------------------------------------
    // Review queue (views/admin/application_review.php)
    // ---------------------------------------------------------------------

    /** Statuses a reviewer can still decide from. Same list as OPEN_STATUSES below. */
    private const REVIEW_OPEN_SQL = "'New','Submitted','Under Review'";

    /**
     * Applications per program and status, in one GROUP BY query: [form_id => [status => count]].
     * Served by the (form_id, status, created_at) index, so it never reads form_data.
     */
    public function statusCountsByForm(): array {
        $out = [];
        $q = $this->db->query("SELECT form_id, status, COUNT(*) AS n FROM applications GROUP BY form_id, status");
        foreach ($q as $r) {
            $out[(int) $r['form_id']][(string) $r['status']] = (int) $r['n'];
        }
        return $out;
    }

    /**
     * The SQL for "gave this answer" ($answer is [field name, option] from FormModel::parseAnswerFilter()).
     * JSON_CONTAINS matches a single answer and one of several ticked boxes alike.
     */
    private function answerSql(array $answer, array &$args): string {
        $args['av'] = json_encode((string) $answer[1], JSON_UNESCAPED_UNICODE);
        $args['ap'] = '$.' . json_encode((string) $answer[0], JSON_UNESCAPED_UNICODE);
        return ' AND JSON_CONTAINS(a.form_data, :av, :ap)';
    }

    /** One program's count per status, among the applications that gave $answer: [status => n]. */
    public function statusCountsForAnswer(int $formId, array $answer): array {
        $args = ['f' => $formId];
        $sql = 'SELECT a.status, COUNT(*) AS n FROM applications a WHERE a.form_id = :f'
             . $this->answerSql($answer, $args) . ' GROUP BY a.status';
        $st = $this->db->prepare($sql);
        $st->execute($args);
        $out = [];
        foreach ($st->fetchAll() as $r) $out[(string) $r['status']] = (int) $r['n'];
        return $out;
    }

    /**
     * One page of one program's applications for the review queue. No form_data.
     * $status '' = everything except Discarded and Rejected (hidden by default); otherwise exactly that status.
     * Open applications come first, then newest first.
     */
    public function reviewRows(int $formId, string $status, int $limit, int $offset, ?array $answer = null): array {
        $where = 'a.form_id = :f';
        $args = ['f' => $formId];
        if ($status === '') {
            $where .= " AND a.status NOT IN ('Discarded','Rejected')";
        } else {
            $where .= ' AND a.status = :s';
            $args['s'] = $status;
        }
        if ($answer !== null) $where .= $this->answerSql($answer, $args);
        $limit = max(1, $limit);
        $offset = max(0, $offset);
        $stmt = $this->db->prepare("
            SELECT a.id, a.form_id, a.email, a.applicant_name, a.tracking_id, a.status, a.created_at,
                   a.letter_sent_at, a.letter_failed
            FROM applications a
            WHERE $where
            ORDER BY (a.status IN (" . self::REVIEW_OPEN_SQL . ")) DESC, a.created_at DESC, a.id DESC
            LIMIT $limit OFFSET $offset
        ");
        $stmt->execute($args);
        return $stmt->fetchAll();
    }

    /** Accepted applications of one program (name order), for the award-confirmation CSV. No form_data. */
    public function getAcceptedForForm(int $formId): array {
        $stmt = $this->db->prepare("
            SELECT a.id, a.form_id, a.email, a.applicant_name, a.tracking_id, a.status
            FROM applications a
            WHERE a.form_id = :f AND a.status = 'Accepted'
            ORDER BY a.applicant_name ASC, a.id ASC
        ");
        $stmt->execute(['f' => $formId]);
        return $stmt->fetchAll();
    }

    /**
     * Applications waiting for a first decision (status New or Submitted), counted per form.
     * Returns [form_id => count]. Powers the "N waiting" badge on the workspace dashboard,
     * so it counts rows in the database instead of loading every application.
     * Drafts (the applicant is still writing, or was sent back), decided and Discarded
     * applications are not counted.
     */
    /** Applications waiting for a first decision on these forms, longest wait first. */
    public function oldestAwaiting(array $formIds, int $limit = 8): array {
        if (!$formIds) return [];
        $in = implode(',', array_map('intval', $formIds));
        return $this->db->query("
            SELECT id, form_id, email, applicant_name, created_at
            FROM applications
            WHERE status IN ('New', 'Submitted') AND form_id IN ($in)
            ORDER BY created_at, id
            LIMIT " . max(1, $limit))->fetchAll();
    }

    public function countAwaitingByForm() {
        $rows = $this->db->query("
            SELECT form_id, COUNT(*) AS n
            FROM applications
            WHERE status IN ('New', 'Submitted')
            GROUP BY form_id
        ")->fetchAll();
        return array_column($rows, 'n', 'form_id');
    }

    /**
     * Accepted applications, counted per form: [form_id => count]. For swag forms these are the ones
     * still waiting to be dispatched (a dispatched application is no longer Accepted).
     */
    public function countAcceptedByForm() {
        $rows = $this->db->query("
            SELECT form_id, COUNT(*) AS n
            FROM applications
            WHERE status = 'Accepted'
            GROUP BY form_id
        ")->fetchAll();
        return array_column($rows, 'n', 'form_id');
    }

    /**
     * Get a single application by ID
     */
    public function getApplicationById($id) {
        $stmt = $this->db->prepare("
            SELECT a.*, JSON_UNQUOTE(JSON_EXTRACT(f.schema_json, '$.title')) as form_title, f.form_type 
            FROM applications a 
            JOIN forms f ON a.form_id = f.id 
            WHERE a.id = :id
        ");
        $stmt->execute(['id' => $id]);
        return $stmt->fetch();
    }

    /**
     * Update application status
     */
    public function updateStatus($id, $status) {
        if (!in_array($status, self::VALID_STATUSES, true)) {
            throw new Exception("Invalid status.");
        }
        $stmt = $this->db->prepare("UPDATE applications SET status = :status WHERE id = :id");
        return $stmt->execute(['status' => $status, 'id' => $id]);
    }
    
    /** Statuses an application can still be decided from (the same rule as application_review.php). */
    public const OPEN_STATUSES = ['New', 'Submitted', 'Under Review'];

    /**
     * Change the status of one application of $formId, but only while it is still open and only if the
     * status really changes. One guarded UPDATE, so two people clicking at once, or a double click, change
     * it (and email the applicant) once. A decided (Accepted/Rejected), Discarded or Draft application is
     * never changed here. Returns true when the row was changed.
     */
    public function updateStatusIfOpen(int $id, string $status, int $formId): bool {
        if (!in_array($status, self::VALID_STATUSES, true)) {
            throw new Exception("Invalid status.");
        }
        $open = implode(',', array_map(fn($s) => $this->db->quote($s), self::OPEN_STATUSES));
        $stmt = $this->db->prepare(
            "UPDATE applications SET status = :status
              WHERE id = :id AND form_id = :form_id AND status IN ($open) AND status <> :same"
        );
        $stmt->execute(['status' => $status, 'id' => $id, 'form_id' => $formId, 'same' => $status]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Bulk-update status for many applications at once.
     * Validates the status against the same whitelist as updateStatus(), and
     * scopes every update to $formId so a request can only touch rows that
     * belong to the form being managed.
     */
    public function updateStatusBulk($applicationIds, $status, $formId) {
        if (!in_array($status, self::VALID_STATUSES, true)) {
            throw new Exception("Invalid status.");
        }
        $stmt = $this->db->prepare("UPDATE applications SET status = :status WHERE id = :id AND form_id = :form_id");
        foreach ($applicationIds as $id) {
            $stmt->execute([
                'status' => $status,
                'id' => $id,
                'form_id' => $formId
            ]);
        }
    }

    // ---------------------------------------------------------------------
    // Swag: Accepted -> Dispatched
    // ---------------------------------------------------------------------

    /**
     * True when a dispatch row (from dispatchFor()) records a hand delivery: no courier, no AWB number.
     * Use this wherever dispatch details are shown or emailed, so an empty AWB is never printed.
     */
    public static function isHandDelivery(?array $dispatch): bool {
        return $dispatch !== null && (string) ($dispatch['courier'] ?? '') === self::HAND_DELIVERY;
    }

    /**
     * Accepted -> Dispatched, with the delivery details, in ONE transaction. Returns false (and changes
     * nothing) when the application is not Accepted any more, e.g. a double click. Throws
     * InvalidArgumentException, with a message safe to show, for bad details.
     * The caller has already checked that the form is a swag form.
     *
     * Two ways to dispatch:
     *   - By courier: $courier must be one of COURIERS, $awb is required, $url is optional (https only).
     *   - By hand: pass $courier = HAND_DELIVERY. No AWB or link is needed; whatever is passed for them
     *     is ignored (stored as '' and NULL).
     */
    public function dispatch(int $id, int $formId, string $courier, string $awb, string $url, string $by): bool {
        $courier = trim($courier);
        $awb = trim($awb);
        $url = trim($url);

        if ($courier === self::HAND_DELIVERY) {
            $awb = '';
            $url = '';
        } else {
            if (!in_array($courier, self::COURIERS, true)) {
                throw new InvalidArgumentException('Choose a courier, or "Delivered by hand".');
            }
            if (!preg_match('/^[A-Za-z0-9\-\/ ]{3,80}$/', $awb)) {
                throw new InvalidArgumentException('Enter the consignment (AWB) number: letters, digits, spaces and dashes, 3 to 80 characters.');
            }
            if ($url !== '' && (strlen($url) > 500 || !preg_match('#^https://\S+$#i', $url) || !filter_var($url, FILTER_VALIDATE_URL))) {
                throw new InvalidArgumentException('The tracking link must start with https://.');
            }
        }

        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare("UPDATE applications SET status = 'Dispatched' WHERE id = :id AND form_id = :f AND status = 'Accepted'");
            $st->execute(['id' => $id, 'f' => $formId]);
            if ($st->rowCount() !== 1) {
                $this->db->rollBack();
                return false;
            }
            $this->db->prepare('INSERT INTO application_dispatches (application_id, courier, awb, tracking_url, dispatched_by, dispatched_at)
                                VALUES (:a, :c, :w, :u, :b, UTC_TIMESTAMP())')
                ->execute(['a' => $id, 'c' => $courier, 'w' => $awb, 'u' => $url !== '' ? $url : null, 'b' => $by]);
            $this->db->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    /** The dispatch details of an application, or null. */
    public function dispatchFor(int $id): ?array {
        $st = $this->db->prepare('SELECT * FROM application_dispatches WHERE application_id = :id');
        $st->execute(['id' => $id]);
        return $st->fetch() ?: null;
    }

    /** Record whether the dispatch email went out (a failure never undoes the dispatch). */
    public function markDispatchEmail(int $id, bool $sent): void {
        $this->db->prepare('UPDATE application_dispatches
                               SET email_sent_at = IF(:s = 1, UTC_TIMESTAMP(), email_sent_at),
                                   email_failed = IF(:s2 = 1, 0, 1)
                             WHERE application_id = :id')
            ->execute(['s' => $sent ? 1 : 0, 's2' => $sent ? 1 : 0, 'id' => $id]);
    }

    /**
     * Every application of one form, with form_data, newest first. Only the CSV export needs this:
     * the form manager list pages through formManagerRows() instead. $status '' = all statuses.
     */
    public function getApplicationsByFormId($formId, string $status = '') {
        $sql = "SELECT * FROM applications WHERE form_id = :form_id";
        $args = ['form_id' => $formId];
        if ($status !== '') {
            $sql .= " AND status = :s";
            $args['s'] = $status;
        }
        $stmt = $this->db->prepare($sql . " ORDER BY created_at DESC");
        $stmt->execute($args);
        return $stmt->fetchAll();
    }

    // ---------------------------------------------------------------------
    // Form manager list (views/admin/form_manager.php): filtered and paged in SQL
    // ---------------------------------------------------------------------

    /** Rows per page on the form manager list. */
    public const FORM_MANAGER_PER_PAGE = 50;

    /** Statuses the form manager "status" filter accepts. Anything else is ignored. */
    public const FORM_MANAGER_STATUS_FILTERS = ['New', 'Under Review', 'Accepted', 'Rejected', 'Draft'];

    /**
     * id => status for every application of one form. No form_data, so the page can check on each POST
     * that an id belongs to this form without loading every answer.
     */
    public function statusMapByForm($formId): array {
        $stmt = $this->db->prepare("SELECT id, status FROM applications WHERE form_id = :f");
        $stmt->execute(['f' => $formId]);
        $out = [];
        foreach ($stmt as $r) {
            $out[(int) $r['id']] = (string) $r['status'];
        }
        return $out;
    }

    /**
     * WHERE clause (without the word WHERE) and bound arguments for the form manager list.
     * $status: one of FORM_MANAGER_STATUS_FILTERS, or '' / anything else for no status filter.
     * $answerFilters: [field name => expected answer]. The caller passes only names that are select fields
     * of the form's schema; the name still never goes into the SQL text, it is bound as a JSON path.
     * The answer is compared exactly (binary collation), like the old PHP === check.
     * Pure function, so the tests can read the SQL without a database.
     */
    public static function formManagerWhere(int $formId, string $status, array $answerFilters): array {
        $where = ['a.form_id = :f'];
        $args = ['f' => $formId];
        if (in_array($status, self::FORM_MANAGER_STATUS_FILTERS, true)) {
            $where[] = 'a.status = :s';
            $args['s'] = $status;
        }
        $i = 0;
        foreach ($answerFilters as $name => $expected) {
            if (!is_string($expected) || $expected === '') continue;
            $name = (string) $name;
            // JSON path with a quoted key: $."club". Backslash and double quote are escaped inside the quotes.
            $where[] = "JSON_UNQUOTE(JSON_EXTRACT(a.form_data, :p$i)) = :v$i COLLATE utf8mb4_bin";
            $args["p$i"] = '$."' . addcslashes($name, '\\"') . '"';
            $args["v$i"] = $expected;
            $i++;
        }
        return [implode(' AND ', $where), $args];
    }

    /** Page count and the page to show, clamped into range: [pages, page]. At least one page. */
    public static function formManagerPaging(int $total, int $page, int $perPage = self::FORM_MANAGER_PER_PAGE): array {
        $perPage = max(1, $perPage);
        $pages = max(1, (int) ceil(max(0, $total) / $perPage));
        return [$pages, min(max(1, $page), $pages)];
    }

    /** How many applications of one form match the form manager filters. */
    public function formManagerCount(int $formId, string $status, array $answerFilters): int {
        [$where, $args] = self::formManagerWhere($formId, $status, $answerFilters);
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM applications a WHERE $where");
        $stmt->execute($args);
        return (int) $stmt->fetchColumn();
    }

    /** One page of the form manager list, newest first (with form_data: the "View data" window needs it). */
    public function formManagerRows(int $formId, string $status, array $answerFilters, int $limit, int $offset): array {
        [$where, $args] = self::formManagerWhere($formId, $status, $answerFilters);
        $limit = max(1, $limit);
        $offset = max(0, $offset);
        $stmt = $this->db->prepare("
            SELECT a.id, a.tracking_id, a.email, a.applicant_name, a.status, a.form_data, a.created_at
            FROM applications a
            WHERE $where
            ORDER BY a.created_at DESC, a.id DESC
            LIMIT $limit OFFSET $offset
        ");
        $stmt->execute($args);
        return $stmt->fetchAll();
    }

    /**
     * Assign a tracking_id to every row that predates the column (see #32
     * and the migration note in database.sql). Used by
     * bin/backfill_tracking_ids.php on an existing install; a fresh import
     * never has any rows to backfill since the column is on the CREATE
     * TABLE itself.
     *
     * Returns how many rows were updated.
     */
    public function backfillMissingTrackingIds() {
        $ids = $this->db->query("SELECT id FROM applications WHERE tracking_id IS NULL")->fetchAll(PDO::FETCH_COLUMN);

        $updated = 0;
        foreach ($ids as $id) {
            // Same collision-retry approach as saveApplication()'s insert
            // path — see generateTrackingId() for why a real clash isn't
            // expected to ever actually happen.
            $maxAttempts = 5;
            for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                try {
                    $stmt = $this->db->prepare("UPDATE applications SET tracking_id = :tracking_id WHERE id = :id");
                    $stmt->execute(['tracking_id' => self::generateTrackingId(), 'id' => $id]);
                    $updated++;
                    break;
                } catch (PDOException $e) {
                    $isTrackingIdClash = isset($e->errorInfo[2]) && str_contains($e->errorInfo[2], 'tracking_id');
                    if (!$isTrackingIdClash || $attempt === $maxAttempts) {
                        throw $e;
                    }
                }
            }
        }

        return $updated;
    }
}
