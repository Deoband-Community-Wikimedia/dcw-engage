<?php
/**
 * DCW Engage - Form Model
 * 
 * Handles parsing and validation of dynamic JSON form schemas.
 */

require_once __DIR__ . '/MemberModel.php';   // chapterOfSlug(): which chapter a membership slug belongs to
require_once __DIR__ . '/../includes/dates.php';

class FormModel {
    /**
     * form_type values that count as membership forms. Plain organizers must
     * not see or open these. VERIFY against your data:
     *   SELECT form_type, COUNT(*) FROM forms GROUP BY form_type;
     * and list every membership value here (e.g. 'membership-renewal-2026').
     */
    const MEMBERSHIP_TYPES = ['membership'];

    // Any slug starting with one of these is a membership form too, so a new
    // 'membership-renewal-2027' is covered without editing a list. This matches
    // ApplicationModel, which already treats 'membership-renewal*' as renewals.
    const MEMBERSHIP_PREFIXES = ['membership-', 'membership_'];

    /**
     * Timezone deadlines are typed and shown in. Deadlines are STORED in UTC
     * (forms.deadline_at) and PHP runs in UTC (see includes/init.php); this is
     * only for input and display.
     */
    const DISPLAY_TZ = 'Asia/Kolkata';

    /**
     * Form kinds. Stored in the schema as "kind" (see builder.php), except:
     *   'application' carries no "kind" key at all (every older form is one);
     *   'membership' is never stored: it comes from the slug (isMembershipType()).
     * 'scholarship' covers scholarships and fellowships (letters and award confirmation are switched on per form).
     * 'swag' forms can be marked Dispatched after acceptance (courier + consignment number, emailed).
     */
    const KINDS = [
        'application'  => 'Program application',
        'scholarship'  => 'Scholarship / fellowship',
        'swag'         => 'Swag',
        'membership'   => 'Membership',
        'feedback'     => 'Feedback',
    ];

    /**
     * Kinds whose responses are NOT decided in Application review: membership forms are handled in
     * Membership review, feedback forms are read in the Feedback tab. Every other kind (program,
     * scholarship, swag) is reviewed in Application review.
     */
    const NOT_IN_APPLICATION_REVIEW = ['membership', 'feedback'];

    public static function isMembershipType($formType) {
        $formType = (string) $formType;
        if (in_array($formType, self::MEMBERSHIP_TYPES, true)) {
            return true;
        }
        foreach (self::MEMBERSHIP_PREFIXES as $prefix) {
            if (str_starts_with($formType, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The kind of a forms row: one of the KINDS keys. Works on any row that carries one of
     *   kind         (getActiveForms())
     *   schema       (decoded schema, e.g. from getFormById())
     *   schema_json  (raw JSON, e.g. from getAllForms())
     * Membership comes from the slug; everything else from the schema's "kind"; no kind = 'application'.
     */
    public static function kindOf(array $form): string {
        if (self::isMembershipType($form['form_type'] ?? '')) return 'membership';
        $k = (string) ($form['kind'] ?? '');
        if ($k === '') {
            $schema = $form['schema'] ?? (isset($form['schema_json']) ? json_decode((string) $form['schema_json'], true) : null);
            $k = is_array($schema) ? (string) ($schema['kind'] ?? '') : '';
        }
        return ($k !== 'membership' && isset(self::KINDS[$k])) ? $k : 'application';
    }

    /** True when responses to this form are decided in Application review (see NOT_IN_APPLICATION_REVIEW). */
    public static function reviewedInApplicationReview(array $form): bool {
        return !in_array(self::kindOf($form), self::NOT_IN_APPLICATION_REVIEW, true);
    }

    /**
     * Group forms rows by kind: kind => forms. Every kind in KINDS has an entry (empty or not), so callers
     * can read $byKind['swag'] without checking it exists.
     */
    public static function groupByKind(array $forms): array {
        $byKind = array_fill_keys(array_keys(self::KINDS), []);
        foreach ($forms as $f) {
            $byKind[self::kindOf($f)][] = $f;
        }
        return $byKind;
    }

    /** Split forms into [open, closed] with isOpen() (active AND not past the deadline). Both lists are re-indexed. */
    public static function splitByOpen(array $forms): array {
        $open = []; $closed = [];
        foreach ($forms as $f) {
            if (self::isOpen($f)) $open[] = $f; else $closed[] = $f;
        }
        return [$open, $closed];
    }

    /**
     * A membership slug fixes the kind to membership, so it cannot also carry another stored kind
     * (kindOf() would say membership while renderer.php and feedback_review.php read the schema and
     * would say feedback). The builder uses this to refuse the combination.
     * $kind is a builder kind: 'application' (nothing stored), 'scholarship', 'swag' or 'feedback'.
     */
    public static function slugConflictsWithKind(string $formType, string $kind): bool {
        return self::isMembershipType($formType) && $kind !== 'application';
    }

    // ---------------------------------------------------------------------
    // Deadline time helpers: stored in UTC, typed and shown in IST.
    // ---------------------------------------------------------------------

    /** Stored UTC 'Y-m-d H:i:s' string -> Unix timestamp, or null when empty/unparseable. */
    public static function utcToTs($utc): ?int {
        if ($utc === null || trim((string) $utc) === '') return null;
        try {
            return (new DateTimeImmutable((string) $utc, new DateTimeZone('UTC')))->getTimestamp();
        } catch (Throwable $e) {
            return null;
        }
    }

    /** Stored UTC deadline -> value for <input type="datetime-local">, in IST ('' when none). */
    public static function utcToIstInput($utc): string {
        $ts = self::utcToTs($utc);
        if ($ts === null) return '';
        return (new DateTimeImmutable('@' . $ts))
            ->setTimezone(new DateTimeZone(self::DISPLAY_TZ))
            ->format('Y-m-d\TH:i');
    }

    /** A datetime-local value typed in IST -> Unix timestamp, or null if it is not a valid date and time. */
    public static function istInputToTs($input): ?int {
        $input = str_replace(' ', 'T', trim((string) $input));
        if ($input === '') return null;
        $tz = new DateTimeZone(self::DISPLAY_TZ);
        foreach (['Y-m-d\TH:i', 'Y-m-d\TH:i:s'] as $format) {
            $dt = DateTimeImmutable::createFromFormat('!' . $format, $input, $tz);
            $err = DateTimeImmutable::getLastErrors();
            if ($dt && (!$err || ($err['warning_count'] === 0 && $err['error_count'] === 0))) {
                return $dt->getTimestamp();
            }
        }
        return null;
    }

    /**
     * Is this form accepting submissions right now?
     * Open = active AND (no deadline OR deadline still in the future).
     * The stored deadline is UTC and is compared as UTC against time().
     */
    public static function isOpen(array $form): bool {
        if (isset($form['is_active']) && !(int) $form['is_active']) return false;
        if (empty($form['deadline_at'])) return true;
        $ts = self::utcToTs($form['deadline_at']);
        if ($ts === null) return true;   // unreadable deadline: treat as no deadline
        return $ts > time();
    }

    /** True when the form is switched on but has been closed automatically by its deadline. */
    public static function closedByDeadline(array $form): bool {
        if (empty($form['is_active']) || empty($form['deadline_at'])) return false;
        $ts = self::utcToTs($form['deadline_at']);
        return $ts !== null && $ts <= time();
    }

    private static $coordChapters = null;

    /**
     * Chapters the signed-in membership coordinator is assigned to (membership_scopes), cached for
     * the request. Empty for anyone who does not hold the coordinator role.
     */
    public static function coordinatorChapters(): array {
        if (!Auth::hasAnyRole(['membership_coordinator'])) return [];
        if (self::$coordChapters === null) {
            try {
                self::$coordChapters = (new MemberModel())->chaptersFor((string) Auth::email());
            } catch (Throwable $e) {
                self::$coordChapters = [];
            }
        }
        return self::$coordChapters;
    }

    /** True when the signed-in coordinator is assigned to the chapter this membership slug belongs to. */
    public static function coordinatesSlug(string $formType): bool {
        $chapter = MemberModel::chapterOfSlug($formType);
        return $chapter !== null && in_array($chapter, self::coordinatorChapters(), true);
    }

    /**
     * Can the signed-in user open this form in the form manager?
     *   membership forms -> membership_reviewer, owner (every chapter);
     *                       membership_coordinator (only forms of their own chapters)
     *   all other forms  -> organizer, owner
     * One rule, used by the dashboard grid and form_manager.php (and the
     * builder) so they can't drift apart.
     */
    public static function userCanOpen(array $form): bool {
        if (self::isMembershipType($form['form_type'])) {
            return Auth::hasAnyRole(['membership_reviewer', 'owner'])
                || self::coordinatesSlug((string) $form['form_type']);
        }
        return Auth::hasAnyRole(['organizer', 'owner']);
    }

    /**
     * Can the signed-in user create this form / edit its schema (also checked against a NEW slug, so a
     * form cannot be renamed into somebody else's chapter)?
     *   membership forms -> owner; membership_coordinator for forms of their own chapters
     *   all other forms  -> organizer, owner
     */
    public static function userCanEdit(array $form): bool {
        if (self::isMembershipType($form['form_type'])) {
            return Auth::hasAnyRole(['owner']) || self::coordinatesSlug((string) $form['form_type']);
        }
        return Auth::hasAnyRole(['organizer', 'owner']);
    }

    /** Deleting a form (and all its responses): owners for membership forms, organizers and owners for the rest. */
    public static function userCanDelete(array $form): bool {
        if (self::isMembershipType($form['form_type'])) {
            return Auth::hasAnyRole(['owner']);
        }
        return Auth::hasAnyRole(['organizer', 'owner']);
    }

    /** Message for the builder when userCanEdit() refuses a slug. */
    public static function editDeniedMessage(string $formType): string {
        if (!self::isMembershipType($formType)) {
            return 'Only organizers can create or edit that kind of form.';
        }
        if (Auth::hasAnyRole(['membership_coordinator'])) {
            return 'You can only manage membership forms for your own chapters. Start the URL slug with '
                . 'membership-<chapter> or membership-renewal-<chapter>- (for example membership-amu or '
                . 'membership-renewal-amu-2027).';
        }
        return 'That URL slug is reserved for membership forms.';
    }

    private $db;

    public function __construct() {
        $this->db = DB::getInstance()->getConnection();
    }

    /**
     * Fetch an OPEN form by its type (e.g., 'scholarship').
     * A form that is switched off, or whose deadline has passed, comes back as
     * false, so the renderer falls through to getAnyFormByType() -> closed.php.
     */
    public function getFormByType($formType) {
        $stmt = $this->db->prepare("SELECT * FROM forms WHERE form_type = :type AND is_active = 1");
        $stmt->execute(['type' => $formType]);
        $form = $stmt->fetch();

        if (!$form || !self::isOpen($form)) {
            return false;
        }

        $form['schema'] = json_decode($form['schema_json'], true);
        return $form;
    }

    /**
     * Fetch a form by type regardless of its active state or deadline.
     * Used to tell a closed form apart from one that never existed, so the
     * public renderer can show the right message instead of a blanket 404.
     */
    public function getAnyFormByType($formType) {
        $stmt = $this->db->prepare("SELECT * FROM forms WHERE form_type = :type");
        $stmt->execute(['type' => $formType]);
        $form = $stmt->fetch();

        if ($form) {
            $form['schema'] = json_decode($form['schema_json'], true);
        }

        return $form;
    }

    /** Return the schema sections, adapting older flat schemas without changing their stored data. */
    public static function schemaSections(array $schema): array {
        if (isset($schema['sections']) && is_array($schema['sections'])) {
            $sections = [];
            foreach ($schema['sections'] as $index => $section) {
                if (!is_array($section)) continue;
                $normalized = [
                    'id' => (string) ($section['id'] ?? ('section_' . ($index + 1))),
                    'title' => (string) ($section['title'] ?? ''),
                    'description' => (string) ($section['description'] ?? ''),
                    'fields' => is_array($section['fields'] ?? null) ? $section['fields'] : [],
                ];
                $showIf = self::normalizeShowIf($section['show_if'] ?? null);
                if ($showIf !== null) {
                    $normalized['show_if'] = $showIf;
                }
                $sections[] = $normalized;
            }
            return $sections;
        }

        // Legacy forms remain a single uninterrupted field list with no extra heading.
        return [[
            'id' => 'section_1',
            'title' => '',
            'description' => '',
            'fields' => is_array($schema['fields'] ?? null) ? $schema['fields'] : [],
        ]];
    }

    /** Ensure flattened field names are present and unique across all sections. */
    public static function hasUniqueFieldNames(array $schema): bool {
        $seen = [];
        foreach (self::schemaFields($schema) as $field) {
            $name = trim((string) ($field['name'] ?? ''));
            if ($name === '' || isset($seen[$name])) return false;
            $seen[$name] = true;
        }
        return true;
    }

    /** Flatten fields for validation, uploads, exports, and other non-layout operations. */
    public static function schemaFields(array $schema): array {
        $fields = [];
        foreach (self::schemaSections($schema) as $section) {
            foreach ($section['fields'] as $field) {
                if (is_array($field)) $fields[] = $field;
            }
        }
        return $fields;
    }

    /**
     * A section's "show only when" rule: ['field' => <dropdown question name>, 'values' => [<answers>]].
     * Returns null when there is no usable rule (so the section is always shown).
     */
    public static function normalizeShowIf($showIf): ?array {
        if (!is_array($showIf)) return null;
        $field = trim((string) ($showIf['field'] ?? ''));
        $values = [];
        foreach ((array) ($showIf['values'] ?? []) as $v) {
            if (is_string($v) && trim($v) !== '') $values[] = trim($v);
        }
        $values = array_values(array_unique($values));
        return ($field === '' || !$values) ? null : ['field' => $field, 'values' => $values];
    }

    /**
     * Checks (and tidies) every section's "show only when" rule on a schema about to be saved.
     * Returns an error message for the organizer, or null when the rules are fine.
     *
     * A rule must point at a dropdown question that exists and sits in a different section. That section may
     * be conditional itself (Club, then that club's call, then questions about the call), but the rules must
     * not form a loop. Every answer a rule lists must be one of that dropdown's options. A half-filled rule is dropped, so
     * the section is simply always shown. Feedback forms do not support rules at all.
     */
    public static function applyShowIfRules(array &$schema, string $kind): ?string {
        if (!isset($schema['sections']) || !is_array($schema['sections'])) {
            return null;
        }
        foreach ($schema['sections'] as $i => $section) {
            if (!is_array($section)) continue;
            $rule = $kind === 'feedback' ? null : self::normalizeShowIf($section['show_if'] ?? null);
            if ($rule === null) {
                unset($schema['sections'][$i]['show_if']);
            } else {
                $schema['sections'][$i]['show_if'] = $rule;
            }
        }

        // Where each question lives, so a rule can be checked against it.
        $home = [];
        foreach ($schema['sections'] as $i => $section) {
            foreach ((is_array($section) ? ($section['fields'] ?? []) : []) as $field) {
                if (is_array($field) && isset($field['name'])) $home[(string) $field['name']] = [$i, $field];
            }
        }

        foreach ($schema['sections'] as $i => $section) {
            $rule = is_array($section) ? ($section['show_if'] ?? null) : null;
            if ($rule === null) continue;
            $title = trim((string) ($section['title'] ?? '')) !== '' ? '"' . trim((string) $section['title']) . '"' : 'A section';
            if (!isset($home[$rule['field']])) {
                return "$title is set to show only for an answer to a question that no longer exists.";
            }
            [$controllerSection, $controller] = $home[$rule['field']];
            if ($controllerSection === $i) {
                return "$title cannot depend on a question inside itself.";
            }
            if (($controller['type'] ?? '') !== 'select') {
                return "$title can only depend on a dropdown question.";
            }
            // Follow the chain upwards: coming back to a section already passed means nothing in it could ever show.
            $seen = [$i => true];
            for ($up = $controllerSection; $up !== null; ) {
                if (isset($seen[$up])) return "$title is part of a loop of sections that depend on each other, so none could ever show.";
                $seen[$up] = true;
                $next = $schema['sections'][$up]['show_if']['field'] ?? null;
                $up = $next !== null ? ($home[$next][0] ?? null) : null;
            }
            if (empty($controller['required'])) {
                $q = trim((string) ($controller['label'] ?? '')) !== '' ? '"' . trim((string) $controller['label']) . '"' : 'The question it depends on';
                return "$title depends on $q, which must be marked required. Otherwise an applicant who skips it never sees the section.";
            }
            $options = array_map('trim', array_map('strval', (array) ($controller['options'] ?? [])));
            foreach ($rule['values'] as $v) {
                if (!in_array($v, $options, true)) {
                    return "$title lists the answer \"$v\", which is not one of the dropdown's options.";
                }
            }
        }
        return null;
    }

    /** data-* attributes (already escaped) that tell conditional-sections.js when to show a section. */
    public static function showIfAttrs(array $section): string {
        $rule = $section['show_if'] ?? null;
        if (!is_array($rule)) return '';
        return 'data-show-if-field="' . htmlspecialchars($rule['field'], ENT_QUOTES, 'UTF-8') . '" '
             . 'data-show-if-values="' . htmlspecialchars(json_encode($rule['values'], JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') . '"';
    }

    /**
     * Is this section shown for these answers? A section with no rule is always shown. $sections is every
     * section of the form: a section is shown only if the section holding the question it depends on is too.
     */
    public static function sectionIsVisible(array $section, array $postData, array $sections): bool {
        $passed = [];
        while (is_array($rule = $section['show_if'] ?? null)) {
            $name = $rule['field'];
            $answer = $postData[$name] ?? null;
            if (isset($passed[$name]) || !is_string($answer) || !in_array(trim($answer), $rule['values'], true)) return false;
            $passed[$name] = true;

            $section = [];   // if no section holds the question, the chain ends here
            foreach ($sections as $candidate) {
                if (in_array($name, array_column($candidate['fields'] ?? [], 'name'), true)) { $section = $candidate; break; }
            }
        }
        return true;
    }

    /** The questions the applicant can actually see for these answers (hidden sections left out). */
    public static function visibleFields(array $schema, array $postData): array {
        $fields = [];
        $sections = self::schemaSections($schema);
        foreach ($sections as $section) {
            if (!self::sectionIsVisible($section, $postData, $sections)) continue;
            foreach ($section['fields'] as $field) {
                if (is_array($field)) $fields[] = $field;
            }
        }
        return $fields;
    }

    /** Names of the questions that sit in a section hidden for these answers. */
    public static function hiddenFieldNames(array $schema, array $postData): array {
        $hidden = [];
        $sections = self::schemaSections($schema);
        foreach ($sections as $section) {
            if (self::sectionIsVisible($section, $postData, $sections)) continue;
            foreach ($section['fields'] as $field) {
                if (is_array($field) && isset($field['name'])) $hidden[] = (string) $field['name'];
            }
        }
        return $hidden;
    }

    /** Drops the answers given to questions in hidden sections, so they are never saved. */
    public static function stripHiddenAnswers(array $schema, array $postData): array {
        foreach (self::hiddenFieldNames($schema, $postData) as $name) {
            unset($postData[$name]);
        }
        return $postData;
    }

    /** The answers a 'rating' question offers. */
    public const RATING_VALUES = ['1', '2', '3', '4', '5'];

    /** The answers a radio or rating question accepts. */
    public static function choicesFor(array $field): array {
        if (($field['type'] ?? '') === 'rating') return self::RATING_VALUES;
        return array_map('strval', array_values((array) ($field['options'] ?? [])));
    }

    /**
     * The questions the review queue can filter by (those with fixed options): field name => [label, options].
     * $schema is schema_json, decoded or not.
     */
    public static function answerFilters($schema): array {
        if (is_string($schema)) $schema = json_decode($schema, true);
        if (!is_array($schema)) return [];
        $out = [];
        foreach (self::schemaFields($schema) as $field) {
            $name = (string) ($field['name'] ?? '');
            $options = array_values(array_filter(array_map('strval', (array) ($field['options'] ?? [])), 'strlen'));
            if ($name === '' || !$options || !in_array($field['type'] ?? '', self::ALERT_TYPES, true)) continue;
            $out[$name] = ['label' => (string) ($field['label'] ?? $name), 'options' => $options];
        }
        return $out;
    }

    /** Reads "field=option" from the address. [field, option] only if the form really has that pair, else null. */
    public static function parseAnswerFilter(array $filters, string $value): ?array {
        [$name, $option] = array_pad(explode('=', $value, 2), 2, null);
        return $option !== null && isset($filters[$name]) && in_array($option, $filters[$name]['options'], true)
            ? [$name, $option] : null;
    }

    /** Question types whose answers can each have their own alert addresses (field['alerts']: answer => emails). */
    private const ALERT_TYPES = ['select', 'radio', 'checkbox_group'];

    /** Checks and tidies every question's alert rules before a form is saved. Returns what is wrong, or null. */
    public static function applyAlertRules(array &$schema, string $kind): ?string {
        $error = null;
        $tidy = function (array &$fields) use (&$error, $kind): void {
            foreach ($fields as &$field) {
                if (!array_key_exists('alerts', $field)) continue;
                $rules = $field['alerts'];
                unset($field['alerts']);
                if (!is_array($rules) || !$rules || !in_array($field['type'] ?? '', self::ALERT_TYPES, true)) continue;

                $label = (string) ($field['label'] ?? $field['name'] ?? '');
                if ($kind === 'feedback') { $error ??= 'Feedback forms cannot send alerts by answer.'; continue; }
                $clean = [];
                foreach ($rules as $answer => $list) {
                    $answer = (string) $answer;
                    if (!in_array($answer, array_map('strval', (array) ($field['options'] ?? [])), true)) {
                        $error ??= "\"$label\" has alert emails for \"$answer\", which is not one of its options.";
                        continue;
                    }
                    $emails = array_values(array_filter(array_map('trim', explode(',', is_string($list) ? $list : ''))));
                    $bad = array_filter($emails, fn($e) => !filter_var($e, FILTER_VALIDATE_EMAIL));
                    if (!$emails || $bad) {
                        $error ??= "\"$label\", answer \"$answer\": write it as Answer = name@example.org, other@example.org.";
                        continue;
                    }
                    $clean[$answer] = implode(', ', $emails);
                }
                if ($clean) $field['alerts'] = $clean;
            }
        };
        if (isset($schema['sections']) && is_array($schema['sections'])) {
            foreach ($schema['sections'] as &$section) {
                if (isset($section['fields']) && is_array($section['fields'])) $tidy($section['fields']);
            }
            unset($section);
        }
        if (isset($schema['fields']) && is_array($schema['fields'])) $tidy($schema['fields']);
        return $error;
    }

    /** Who to alert about a submission: the form's own addresses plus those of the answers given. Comma-separated. */
    public static function alertRecipients(array $schema, array $answers, ?string $formEmails): string {
        $lists = [(string) $formEmails];
        foreach (self::visibleFields($schema, $answers) as $field) {
            foreach ((array) ($answers[$field['name'] ?? ''] ?? []) as $answer) {
                if (is_string($answer) && isset($field['alerts'][$answer])) $lists[] = (string) $field['alerts'][$answer];
            }
        }
        $unique = [];
        foreach (explode(',', implode(',', $lists)) as $email) {
            $email = trim($email);
            if ($email !== '') $unique[strtolower($email)] ??= $email;
        }
        return implode(', ', $unique);
    }

    /**
     * "Upload or link" pairs, [file field => link field]: a file question marked or_next, followed in the
     * same section by a link (url) question. Either answer is enough, and one of the two is required.
     */
    public static function eitherPairs(array $schema): array {
        $pairs = [];
        foreach (self::schemaSections($schema) as $section) {
            $fields = array_values(array_filter($section['fields'], 'is_array'));
            foreach ($fields as $i => $field) {
                $next = $fields[$i + 1] ?? [];
                if (!empty($field['or_next']) && ($field['type'] ?? '') === 'file' && ($next['type'] ?? '') === 'url') {
                    $pairs[$field['name']] = $next['name'];
                }
            }
        }
        return $pairs;
    }

    /** The largest length a question may ask for. */
    public const LENGTH_LIMIT = 10000;

    /**
     * Checks and tidies every question's min_length and max_length before a form is saved. Only short answer and
     * paragraph questions keep them. Returns what is wrong, or null.
     */
    public static function applyLengthRules(array &$schema, string $kind): ?string {
        $error = null;
        $tidy = function (array &$fields) use (&$error, $kind): void {
            foreach ($fields as &$field) {
                $given = [];
                foreach (['min_length', 'max_length'] as $key) {
                    if (isset($field[$key]) && $field[$key] !== '') $given[$key] = $field[$key];
                    unset($field[$key]);
                }
                $type = $field['type'] ?? 'text';
                if (!$given || !in_array($type, ['text', 'textarea'], true)) continue;

                $label = (string) ($field['label'] ?? $field['name'] ?? '');
                // Feedback answers are capped anyway, so a longer rule could never be met.
                $limit = $kind !== 'feedback' ? self::LENGTH_LIMIT
                    : ($type === 'textarea' ? FeedbackModel::MAX_LONG : FeedbackModel::MAX_TEXT);
                foreach ($given as $key => $value) {
                    $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $limit]]);
                    if ($number === false) {
                        $error ??= "\"$label\": a length must be a whole number from 1 to $limit.";
                        continue;
                    }
                    $field[$key] = $number;
                }
                if (isset($field['min_length'], $field['max_length']) && $field['min_length'] > $field['max_length']) {
                    $error ??= "\"$label\": the minimum length is larger than the maximum.";
                }
            }
        };
        if (isset($schema['sections']) && is_array($schema['sections'])) {
            foreach ($schema['sections'] as &$section) {
                if (isset($section['fields']) && is_array($section['fields'])) $tidy($section['fields']);
            }
            unset($section);
        }
        if (isset($schema['fields']) && is_array($schema['fields'])) $tidy($schema['fields']);
        return $error;
    }

    /**
     * What is wrong with an answer's length, or null. An empty answer is for the required rule, not this one.
     * A line break counts as one character, as it does in the browser.
     */
    public static function lengthError(array $field, $value): ?string {
        if (!is_string($value)) return null;
        $length = mb_strlen(trim(str_replace("\r\n", "\n", $value)));
        if ($length === 0) return null;
        $label = $field['label'] ?? $field['name'] ?? 'This answer';
        if (isset($field['min_length']) && $length < $field['min_length']) {
            return "$label is too short (minimum {$field['min_length']} characters).";
        }
        if (isset($field['max_length']) && $length > $field['max_length']) {
            return "$label is too long (maximum {$field['max_length']} characters).";
        }
        return null;
    }

    /** minlength / maxlength attributes for a question's box. $cap is the limit that applies without a rule. */
    public static function lengthAttrs(array $field, ?int $cap = null): string {
        $max = $field['max_length'] ?? $cap;
        return (isset($field['min_length']) ? ' minlength="' . (int) $field['min_length'] . '"' : '')
            . ($max !== null ? ' maxlength="' . (int) $max . '"' : '');
    }

    /** The line shown under a question with a length rule, or ''. */
    public static function lengthHint(array $field): string {
        $min = (int) ($field['min_length'] ?? 0);
        $max = (int) ($field['max_length'] ?? 0);
        if ($min && $max) return "Between $min and $max characters.";
        if ($min) return "At least $min characters.";
        return $max ? "Up to $max characters." : '';
    }

    public function validateSubmission($schema, $postData, $skipRequired = false) {
        $errors = [];
        $pairs = self::eitherPairs(is_array($schema) ? $schema : []);
        $paired = array_merge(array_keys($pairs), array_values($pairs));
        $labels = [];

        // Only questions in sections the applicant can see are checked; a hidden section's
        // required questions never block a submission.
        foreach (self::visibleFields(is_array($schema) ? $schema : [], is_array($postData) ? $postData : []) as $field) {
            $name = $field['name'];
            $type = $field['type'] ?? 'text';
            // A paired question is not required by itself; the pair is checked after the loop.
            $isRequired = ($field['required'] ?? false) && !in_array($name, $paired, true);
            $labels[$name] = $field['label'] ?? $name;

            // One button of a set. The value is checked even for a draft: it can only be wrong
            // if the request was edited or the options changed. ("0" is a valid option.)
            if ($type === 'radio' || $type === 'rating') {
                $answer = $postData[$name] ?? '';
                if ($answer === '') {
                    if ($isRequired && !$skipRequired) $errors[$name] = ($field['label'] ?? $name) . " is required.";
                } elseif (!in_array($answer, self::choicesFor($field), true)) {
                    $errors[$name] = "Please choose one of the listed options for " . ($field['label'] ?? $name) . ".";
                }
                continue;
            }

            // Check required — skipped entirely for a draft save, which is
            // allowed to be incomplete by definition.
            if ($isRequired && !$skipRequired) {
                if ($type === 'file') {
                    // Check if file was uploaded or if existing path is provided (for resume portal)
                    if (empty($_FILES[$name]['name']) && empty($postData[$name])) {
                        $errors[$name] = ($field['label'] ?? $name) . " is required.";
                    }
                } else {
                    if (empty($postData[$name])) {
                        $errors[$name] = ($field['label'] ?? $name) . " is required.";
                    }
                }
            }

            // Length rules wait for the real submission, like the required rule.
            if (!$skipRequired && !isset($errors[$name])
                    && ($lengthError = self::lengthError($field, $postData[$name] ?? '')) !== null) {
                $errors[$name] = $lengthError;
            }

            $link = $type === 'url' ? trim((string) ($postData[$name] ?? '')) : '';
            if ($link !== '' && !$skipRequired && !preg_match('~^https?://[^\s/]+\.[^\s]+$~iu', $link)) {
                $errors[$name] = ($field['label'] ?? $name) . " must be a full web address starting with http:// or https://.";
            }
        }

        foreach ($skipRequired ? [] : $pairs as $file => $url) {
            if (isset($labels[$file]) && empty($_FILES[$file]['name']) && empty($postData[$file])
                    && trim((string) ($postData[$url] ?? '')) === '') {
                $errors[$file] = "Upload a file for " . $labels[$file] . ", or fill in " . $labels[$url] . ".";
            }
        }
        
        return $errors;
    }

    /**
     * Fetch all forms for the admin grid (includes deadline_at via f.*)
     */
    public function getAllForms() {
        $stmt = $this->db->query("
            SELECT f.*,
                   JSON_UNQUOTE(JSON_EXTRACT(f.schema_json, '$.title')) as title,
                   (SELECT COUNT(*) FROM applications a WHERE a.form_id = f.id) as applicant_count
            FROM forms f
            ORDER BY f.created_at DESC
        ");
        return $stmt->fetchAll();
    }

    /**
     * Open forms only (active and not past their deadline), with title and
     * description pulled from the schema. Powers the public homepage listing
     * at engage.dcwwiki.org. Filtered in PHP so the deadline uses the same
     * clock as everything else.
     *
     * Each row also carries:
     *   id       the form's id
     *   kind     the schema's "kind" ('feedback' for feedback forms, '' otherwise).
     *            Callers use FeedbackModel::isFeedbackRow($row) to keep feedback forms
     *            out of "Open programs" lists (home page, member dashboard).
     *   unlisted 1 when the schema has "unlisted": true. Unlisted forms are live and
     *            reachable by their link, but the home page leaves them out.
     * The filtering itself is done by the caller, so any other page that uses this
     * method keeps getting every open form.
     */
    public function getActiveForms() {
        $stmt = $this->db->query("
            SELECT id, form_type, is_active, deadline_at,
                   JSON_UNQUOTE(JSON_EXTRACT(schema_json, '$.title')) as title,
                   JSON_UNQUOTE(JSON_EXTRACT(schema_json, '$.description')) as description,
                   COALESCE(JSON_UNQUOTE(JSON_EXTRACT(schema_json, '$.kind')), '') as kind,
                   COALESCE(JSON_UNQUOTE(JSON_EXTRACT(schema_json, '$.unlisted')) IN ('true', '1'), 0) as unlisted
            FROM forms
            WHERE is_active = 1
            ORDER BY created_at DESC
        ");
        return array_values(array_filter($stmt->fetchAll(), [self::class, 'isOpen']));
    }

    /**
     * Applications this email address has saved as a Draft (not yet submitted, or sent back to the
     * applicant) on forms that are still open. These are the only applications that need the applicant
     * to do something, so the member dashboard lists them under "Requires your attention". Every
     * other status (New, Under Review, Accepted, Rejected) reaches the applicant by email.
     * A draft on a form that has since closed is left out: there is nothing the applicant can do.
     */
    public function draftsForEmail(string $email): array {
        $stmt = $this->db->prepare("
            SELECT a.id, a.tracking_id, a.created_at,
                   f.form_type, f.is_active, f.deadline_at,
                   JSON_UNQUOTE(JSON_EXTRACT(f.schema_json, '$.title')) AS title
            FROM applications a
            JOIN forms f ON f.id = a.form_id
            WHERE LOWER(a.email) = :email AND a.status = 'Draft'
            ORDER BY a.created_at DESC
        ");
        $stmt->execute(['email' => strtolower(trim($email))]);
        return array_values(array_filter($stmt->fetchAll(), [self::class, 'isOpen']));
    }

    /**
     * Fetch a form by ID
     */
    public function getFormById($id) {
        $stmt = $this->db->prepare("SELECT * FROM forms WHERE id = :id");
        $stmt->execute(['id' => $id]);
        $form = $stmt->fetch();
        
        if ($form) {
            $form['schema'] = json_decode($form['schema_json'], true);
            $form['title'] = $form['schema']['title'] ?? 'Untitled Form';
        }
        
        return $form;
    }

    /**
     * Toggle active status
     */
    public function toggleFormStatus($id, $isActive) {
        $stmt = $this->db->prepare("UPDATE forms SET is_active = :status WHERE id = :id");
        return $stmt->execute(['status' => $isActive ? 1 : 0, 'id' => $id]);
    }

    /**
     * Set (or clear) the deadline. $deadline is null or '' to clear, a Unix
     * timestamp (int) to set, or a stored-format UTC 'Y-m-d H:i:s' string.
     * Always written as UTC. No "must be later" rule here; that rule belongs
     * to extendDeadline().
     */
    public function setDeadline($id, $deadline) {
        if ($deadline === null || (is_string($deadline) && trim($deadline) === '')) {
            $value = null;
        } else {
            $ts = is_int($deadline) ? $deadline : self::utcToTs($deadline);
            if ($ts === null) {
                throw new InvalidArgumentException('That is not a valid deadline date.');
            }
            $value = gmdate('Y-m-d H:i:s', $ts);
        }
        $stmt = $this->db->prepare("UPDATE forms SET deadline_at = :d WHERE id = :id");
        return $stmt->execute(['d' => $value, 'id' => $id]);
    }

    /**
     * Extend a form's deadline. $newDeadline is what the organizer typed in the
     * datetime-local box, in IST. It must be in the future and later than the
     * current one (so "extend" can't shorten it). Pass null or an empty string
     * to remove the deadline entirely.
     * Works on a form that has already closed by deadline: is_active is never
     * touched, so extending re-opens it (unless an admin switched it off).
     * Same permission as closing/re-opening: anyone who can open the form.
     */
    public function extendDeadline($id, $newDeadline) {
        $form = $this->getFormById($id);
        if (!$form) {
            throw new InvalidArgumentException('Form not found.');
        }
        if (!self::userCanOpen($form)) {
            throw new Exception('You are not allowed to change this form.');
        }

        if ($newDeadline === null || trim((string) $newDeadline) === '') {
            return $this->setDeadline($id, null);
        }

        $ts = self::istInputToTs($newDeadline);
        if ($ts === null || $ts <= time()) {
            throw new InvalidArgumentException('The new deadline must be a valid date in the future.');
        }
        $currentTs = self::utcToTs($form['deadline_at'] ?? null);
        if ($currentTs !== null && $ts <= $currentTs) {
            throw new InvalidArgumentException('The new deadline must be later than the current one.');
        }
        return $this->setDeadline($id, $ts);
    }

    /**
     * Delete a form entirely (Cascades to applications)
     */
    public function deleteForm($id) {
        $stmt = $this->db->prepare("DELETE FROM forms WHERE id = :id");
        return $stmt->execute(['id' => $id]);
    }
}
