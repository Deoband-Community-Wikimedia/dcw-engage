<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../models/FormModel.php';
require_once __DIR__ . '/../../models/FeedbackModel.php';   // applyLengthRules() reads its answer caps

// Creating and editing forms (and their schemas): organizers and owners for ordinary forms.
// Membership coordinators get in too, but only for membership forms of their OWN chapters
// (FormModel::userCanEdit decides, for the form being edited and for the slug being saved).
// Before this, any signed-in account could open the builder.
Auth::requireLogin();
requireRole(['owner', 'organizer', 'membership_coordinator']);

// Form types the builder can create. Membership is not one of them: it comes from the URL slug.
// 'application' stores no "kind" key; every other type is stored as the schema's "kind".
const BUILDER_KINDS = ['application', 'scholarship', 'swag', 'feedback'];

$formModel = new FormModel();

$success = '';
$error = '';

$existingSchema = null;
$existingFormType = '';
$existingNotifyEmails = '';
$existingDeadlineInput = '';   // the saved deadline, in IST, in datetime-local format
$existingUnlisted = false;     // "link only": live, but not listed on the home page
$existingMultistep = false;    // one titled section per step
$existingSuccessMessage = '';  // wikitext shown after a final submission instead of the default text
// New form: ?kind=feedback (or scholarship, swag) preselects the type. Fixed once the form exists.
$existingKind = in_array($_GET['kind'] ?? '', BUILDER_KINDS, true) ? (string) $_GET['kind'] : 'application';
if (isset($_GET['edit'])) {
    $form = $formModel->getFormById($_GET['edit']);
    // Same response for "missing" and "not yours to open", so nobody can tell
    // whether a form they can't edit exists. Membership forms: owners, and
    // coordinators of that form's chapter.
    if (!$form || !FormModel::userCanEdit($form)) {
        engage_error("Form not found.", 404);
    }
    $existingSchema = $form['schema'];
    $existingFormType = $form['form_type'];
    $existingNotifyEmails = $form['notify_emails'] ?? '';
    $existingDeadlineInput = FormModel::utcToIstInput($form['deadline_at'] ?? null);
    $existingUnlisted = !empty($form['schema']['unlisted']);
    $existingSuccessMessage = (string) ($form['schema']['success_message'] ?? '');
    $existingMultistep = !empty($form['schema']['multistep']);
    $k = FormModel::kindOf($form);
    $existingKind = $k === 'membership' ? 'application' : $k;   // membership is never stored as a kind
}

// What the deadline box shows: what was just posted (so a failed save does not lose it), else the saved value.
$deadlineValue = $existingDeadlineInput;
// Same for the "link only" checkbox.
$unlistedValue = $existingUnlisted;
$successMessageValue = $existingSuccessMessage;
$multistepValue = $existingMultistep;
// And for the form type.
$kindValue = $existingKind;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'])) {
        engage_error('This page expired. Go back, reload it and try again.', 403);
    }

    $formType = trim($_POST['form_type']);
    $schemaJson = $_POST['schema_json'];
    $notifyEmailsRaw = trim($_POST['notify_emails'] ?? '');
    $deadlineRaw = trim($_POST['deadline_at'] ?? '');
    $deadlineValue = $deadlineRaw;
    $unlistedChecked = !empty($_POST['unlisted']);
    $unlistedValue = $unlistedChecked;
    $multistepValue = !empty($_POST['multistep']);
    // Normalise line endings; trimmed so a box holding only spaces counts as empty.
    $successMessageRaw = trim(str_replace("\r\n", "\n", (string) ($_POST['success_message'] ?? '')));
    $successMessageValue = $successMessageRaw;

    // Editing an existing form is identified by its stable form_id,
    // not by matching form_type — matching on form_type meant that
    // renaming a form's slug found no existing row to match against
    // and silently INSERTed a brand new form instead of updating the
    // one being edited (see #56).
    $formId = !empty($_POST['form_id']) ? (int) $_POST['form_id'] : null;

    // The form being edited must be one this user may edit. This is checked
    // on the POST itself, not just on page load, since a crafted POST skips
    // the page.
    $savedDeadlineInput = '';
    $savedKind = null;
    if ($formId) {
        $target = $formModel->getFormById($formId);
        if (!$target || !FormModel::userCanEdit($target)) {
            engage_error("Form not found.", 404);
        }
        $savedDeadlineInput = FormModel::utcToIstInput($target['deadline_at'] ?? null);
        $k = FormModel::kindOf($target);
        $savedKind = $k === 'membership' ? 'application' : $k;
    }

    // Form type: an existing form keeps the type it was created with (its responses live in a table
    // that depends on it, and its review tools depend on it); only a new form takes the type from the
    // select. The select is disabled when editing, so it is not even posted then.
    $postedKind = (string) ($_POST['form_kind'] ?? '');
    $kind = $savedKind ?? (in_array($postedKind, BUILDER_KINDS, true) ? $postedKind : 'application');
    $kindValue = $kind;

    // Normalise the comma-separated recipients and validate each one.
    // Empty is allowed — a form with no recipients simply sends no alerts.
    $notifyEmails = '';
    $badEmail = null;
    if ($notifyEmailsRaw !== '') {
        $parts = array_filter(array_map('trim', explode(',', $notifyEmailsRaw)));
        foreach ($parts as $addr) {
            if (!filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                $badEmail = $addr;
                break;
            }
        }
        $notifyEmails = implode(', ', $parts);
    }

    // Deadline: optional. Typed in IST, stored in UTC. A new deadline must be in the future;
    // an unchanged one is left alone even if it has already passed (the form is just closed).
    $deadlineUtc = null;
    $deadlineError = null;
    if ($deadlineRaw !== '') {
        $deadlineTs = FormModel::istInputToTs($deadlineRaw);
        if ($deadlineTs === null) {
            $deadlineError = "The deadline is not a valid date and time.";
        } elseif ($deadlineRaw !== $savedDeadlineInput && $deadlineTs <= time()) {
            $deadlineError = "The deadline must be in the future.";
        } else {
            $deadlineUtc = gmdate('Y-m-d H:i:s', $deadlineTs);
        }
    }

    if (empty($formType) || empty($schemaJson)) {
        $error = "Form type and schema are required.";
    } elseif (!preg_match('/^[a-z0-9_-]+$/', $formType)) {
        $error = "Invalid URL Slug. Use only lowercase letters, numbers, hyphens, and underscores.";
    } elseif (!FormModel::userCanEdit(['form_type' => $formType])) {
        // The NEW slug counts too: otherwise an organizer could rename a form
        // into a membership slug (or a coordinator into another chapter's), or
        // create one, and bypass the rule above.
        $error = htmlspecialchars(FormModel::editDeniedMessage($formType));
    } elseif (FormModel::slugConflictsWithKind($formType, $kind)) {
        // A membership slug makes the form a membership form (FormModel::kindOf), so it cannot also be a
        // scholarship, swag or feedback form: other pages read the schema's kind and would disagree.
        $error = "Membership forms (URL slugs starting with membership-) must use the Application type.";
    } elseif ($badEmail !== null) {
        $error = "Notification email '" . htmlspecialchars($badEmail) . "' is not a valid address.";
    } elseif ($deadlineError !== null) {
        $error = htmlspecialchars($deadlineError);
    } elseif (mb_strlen($successMessageRaw) > 5000) {
        $error = "The message shown after submitting is too long (5000 characters at most).";
    } else {
        // Validate JSON
        $decodedSchema = json_decode($schemaJson, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decodedSchema)) {
            $error = "Invalid JSON schema format generated.";
        } elseif (!FormModel::hasUniqueFieldNames($decodedSchema)) {
            $error = "Every question must have a unique, non-empty field name. Please use distinct question labels and try again.";
        } elseif ($kind === 'feedback' && in_array('file', array_column(FormModel::schemaFields($decodedSchema), 'type'), true)) {
            // Feedback responses are stored without any upload handling, so a file question could never work.
            $error = "Feedback forms cannot include file upload questions.";
        } elseif (count(array_filter(FormModel::schemaFields($decodedSchema), fn($f) => !empty($f['or_next']) && ($f['type'] ?? '') === 'file'))
                !== count(FormModel::eitherPairs($decodedSchema))) {
            $error = "An upload that accepts a link instead must have a Link question right below it, in the same section.";
        } elseif (($showIfError = FormModel::applyShowIfRules($decodedSchema, $kind)) !== null) {
            // Sections that only show for certain answers: checked and tidied here, not trusted from builder.js.
            $error = htmlspecialchars($showIfError);
        } elseif (($alertError = FormModel::applyAlertRules($decodedSchema, $kind)) !== null) {
            $error = htmlspecialchars($alertError);
        } elseif (($lengthError = FormModel::applyLengthRules($decodedSchema, $kind)) !== null) {
            $error = htmlspecialchars($lengthError);
        } else {
            // "Link only" is set here, on the server, from the checkbox, rather than by builder.js.
            // That way the flag is always exactly what the checkbox says, and a builder that only
            // rebuilds the known keys can never silently drop it.
            if ($unlistedChecked) {
                $decodedSchema['unlisted'] = true;
            } else {
                unset($decodedSchema['unlisted']);
            }

            // "One section per step" comes from its checkbox too. Feedback forms have their own page.
            if ($multistepValue && $kind !== 'feedback') {
                $decodedSchema['multistep'] = true;
            } else {
                unset($decodedSchema['multistep']);
            }

            // The after-submission message is set here too, from its own box, for the same reason.
            // An empty box (or a feedback form, which has no application receipt to customise)
            // removes the key, so the built-in text is used.
            if ($successMessageRaw !== '' && $kind !== 'feedback') {
                $decodedSchema['success_message'] = $successMessageRaw;
            } else {
                unset($decodedSchema['success_message']);
            }

            // Same for the form type: "kind" is written here, not by builder.js.
            // Applications carry no "kind" key at all, so every existing form stays an application.
            if ($kind === 'application') {
                unset($decodedSchema['kind']);
            } else {
                $decodedSchema['kind'] = $kind;
            }
            // Preserve the legacy flat field list for review pages and filters that still read schema['fields'];
            // sections remains available for layout and display order.
            $decodedSchema['fields'] = FormModel::schemaFields($decodedSchema);
            $schemaJson = json_encode($decodedSchema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            global $db;

            try {
                if ($formId) {
                    $stmt = $db->prepare("UPDATE forms SET form_type = ?, schema_json = ?, notify_emails = ?, deadline_at = ? WHERE id = ?");
                    $stmt->execute([$formType, $schemaJson, $notifyEmails !== '' ? $notifyEmails : null, $deadlineUtc, $formId]);
                } else {
                    $stmt = $db->prepare("INSERT INTO forms (form_type, schema_json, notify_emails, deadline_at, is_active) VALUES (?, ?, ?, ?, 1)");
                    $stmt->execute([$formType, $schemaJson, $notifyEmails !== '' ? $notifyEmails : null, $deadlineUtc]);
                }
                // Back to the workspace dashboard on success (see #47) — a
                // standard Post/Redirect/Get, same pattern already used by every
                // other admin page's POST handler in this codebase.
                header('Location: /admin/dashboard');
                exit;
            } catch (PDOException $e) {
                // form_type is UNIQUE — this fires if the new/renamed slug
                // collides with a different, already-existing form.
                if ($e->getCode() === '23000') {
                    $error = "That URL slug is already in use by another form. Please choose a different one.";
                } else {
                    $error = "Something went wrong while saving the form. Please try again.";
                }
            }
        }
    }
}

// Earliest time the date picker allows (now, in IST).
$deadlineMin = (new DateTimeImmutable('now', new DateTimeZone(FormModel::DISPLAY_TZ)))->format('Y-m-d\TH:i');

// Slug examples for a membership coordinator, built from the chapters they are assigned to.
$slugHint = '';
$coordChapters = FormModel::coordinatorChapters();
if ($coordChapters) {
    $examples = array_map(fn($c) => 'membership-' . $c . ' or membership-renewal-' . $c . '-2027', $coordChapters);
    $slugHint = 'Membership forms for your chapters must start with: ' . implode('; ', $examples) . '.';
}

// Page shell: header band, staff stylesheet, noindex and the shared footer all come from engage_header()/engage_footer().
engage_header([
    'title' => 'Visual form builder',
    'heading' => isset($_GET['edit']) ? 'Edit form' : 'New form',
    'kicker' => 'Organizer workspace',
    'lead' => 'Build the questions, then save and publish.',
    'tools' => '',
    'crumbs' => [['Workspace', '/admin/dashboard'], ['Form builder']],
]);
?>
<div class="builder">
    <?php if ($success): ?>
        <div class="alert ok"><?= $success ?></div><?php endif; ?>
    <?php if ($error): ?>
        <div class="alert error"><?= $error ?></div><?php endif; ?>

    <form id="builderForm" method="POST">
        <?= CSRF::getInputField() ?>
        <input type="hidden" name="schema_json" id="schema_json_input">
        <input type="hidden" name="form_id" value="<?= isset($_GET['edit']) ? (int) $_GET['edit'] : '' ?>">

        <!-- Global Form Settings -->
        <div class="header-card">
            <input type="text" class="field-title-input u-font-size-28px-i-width-100pct" id="form_title" placeholder="Form Title (e.g. Untitled Form)"
                required>

            <div id="description_toolbar" class="u-display-flex-gap-6px-margin-31ce42">
                <button type="button" class="btn-outline btn-sm u-font-weight-700" title="Bold" data-wiki-wrap="'''"
>B</button>
                <button type="button" class="btn-outline btn-sm u-font-style-italic" title="Italic" data-wiki-wrap="''"
>I</button>
                <button type="button" class="btn-outline btn-sm" title="Link" data-wiki-link="1">Link</button>
                <button type="button" class="btn-outline btn-sm" title="Large heading"
                    data-wiki-heading="==">H1</button>
                <button type="button" class="btn-outline btn-sm" title="Medium heading"
                    data-wiki-heading="===">H2</button>
                <button type="button" class="btn-outline btn-sm" title="Increase indent (up to 3 levels)"
                    data-wiki-indent="1">Indent</button>
                <button type="button" class="btn-outline btn-sm" title="Bullet list" data-wiki-list="*">&bull;
                    List</button>
                <button type="button" class="btn-outline btn-sm" title="Numbered list" data-wiki-list="#">1.
                    List</button>
            </div>
            <textarea id="form_description" placeholder="Form Description (Optional)"
                class="u-width-100pct-padding-12px-ma-a974e5"></textarea>
            <span class="hint u-margin-bottom-20px">Formatting supported: '''bold''', ''italic'',
                [https://example.com link text], == Large heading ==, === Medium heading === (each heading must start
                and end its own line), :/::/::: for indenting up to 3 levels, and */# for bullet/numbered lists
                (consecutive lines of the same marker group into one list) — use the buttons above or type wikitext
                directly.</span>

            <input type="url" id="banner_image"
                placeholder="Banner Image URL (Optional, e.g. https://example.com/banner.jpg)"
                class="u-width-100pct-padding-12px-ma-eb8ba0">

            <label for="form_kind">Form type</label>
            <?php /* Disabled when editing: a disabled select is not posted, and the server keeps the saved type anyway. */ ?>
            <select name="form_kind" id="form_kind" <?= isset($_GET['edit']) ? 'disabled' : '' ?>
                class="u-margin-bottom-0">
                <option value="application" <?= $kindValue === 'application' ? 'selected' : '' ?>>Application (tracked,
                    drafts, review queue)</option>
                <option value="scholarship" <?= $kindValue === 'scholarship' ? 'selected' : '' ?>>Scholarship / fellowship
                    (letters, award confirmation)</option>
                <option value="swag" <?= $kindValue === 'swag' ? 'selected' : '' ?>>Swag (tracked, can be marked
                    dispatched)</option>
                <option value="feedback" <?= $kindValue === 'feedback' ? 'selected' : '' ?>>Feedback (receipt email only,
                    no tracking)</option>
            </select>
            <span class="hint">
                <?= isset($_GET['edit']) ? 'The type cannot be changed after a form is created.' : 'Choose carefully: the type cannot be changed after the form is saved.' ?>
            </span>
            <div class="u-height-20px"></div>

            <label for="form_type">URL Slug (Identifier)</label>
            <input type="text" name="form_type" id="form_type" required placeholder="e.g. fellowship-2026"
                class="u-margin-bottom-0">
            <span class="hint">Users will access this form at: /&lt;slug&gt;</span>
            <?php if ($slugHint): ?>
                <span class="hint b-slug-hint"><?= htmlspecialchars($slugHint) ?></span>
            <?php endif; ?>

            <label for="notify_emails" class="u-margin-top-20px">Alert Emails (Optional)</label>
            <input type="text" name="notify_emails" id="notify_emails"
                placeholder="e.g. clublead@dcwwiki.org, coordinator@dcwwiki.org"
                value="<?= htmlspecialchars($existingNotifyEmails, ENT_QUOTES) ?>" class="u-margin-bottom-0">
            <span class="hint">Organizers notified when someone submits this form. Comma-separate multiple addresses.
                Leave blank for none.</span>

            <label for="deadline_at" class="u-margin-top-20px">Deadline (Optional)</label>
            <?php /* No min when the saved deadline has already passed: the browser would refuse to save any other edit to a closed form. The server checks a CHANGED deadline is in the future. */ ?>
            <input type="datetime-local" name="deadline_at" id="deadline_at"
                value="<?= htmlspecialchars($deadlineValue, ENT_QUOTES) ?>" <?= ($deadlineValue === '' || $deadlineValue >= $deadlineMin) ? ' min="' . htmlspecialchars($deadlineMin, ENT_QUOTES) . '"' : '' ?>
                class="u-margin-bottom-0">
            <span class="hint">The form closes automatically at this time (IST, India Standard Time). Leave blank for no
                deadline. You can extend it later from the form's manager page.</span>

            <div id="success_message_wrap" class="u-margin-top-20px">
                <label for="success_message">Message after submitting (Optional)</label>
                <div id="success_message_toolbar" class="u-display-flex-gap-6px-margin-31ce42"></div>
                <textarea name="success_message" id="success_message" maxlength="5000"
                    placeholder="e.g. Thank you for applying! Your next step is to join the orientation call on..."
                    class="u-width-100pct-padding-12px-ma-d6a405"><?= htmlspecialchars($successMessageValue) ?></textarea>
                <span class="hint">Shown to applicants after they submit, in place of &ldquo;No further action is required
                    at this time&rdquo;. Same formatting as the description. Leave blank to keep the default. The
                    confirmation email is not changed, and saving a draft keeps its own message.</span>
            </div>

            <label class="u-margin-top-20px-display-flex-1cd14a">
                <input type="checkbox" name="unlisted" id="unlisted" value="1" <?= $unlistedValue ? 'checked' : '' ?>
                    class="u-margin-0">
                <span>Link only (do not list on the home page)</span>
            </label>
            <span class="hint">The form stays live and anyone with its link can open it, but it is left out of the
                public "Open programs" list and asked not to be indexed by search engines. Share the link only with the
                people who should fill it in.</span>

            <label class="u-margin-top-20px-display-flex-1cd14a">
                <input type="checkbox" name="multistep" id="multistep" value="1" <?= $multistepValue ? 'checked' : '' ?>
                    class="u-margin-0">
                <span>Show one section per step</span>
            </label>
            <span class="hint">Applicants see a progress bar with Back and Next, and each titled section is one step.
                Needs at least two titled sections. Does not apply to feedback forms.</span>
        </div>

        <div class="b-notice" id="notice_application">
            Applicants give their <em>Name</em> and <em>Email Address</em> when they verify
            their email, before the form opens, and both are carried into the application automatically (the email is
            also used for Magic Links). You do not need to add questions for them below. A question that only asks for
            the applicant's name is hidden from applicants and filled in from that verified name. A combined "Name and
            age" question is kept, since it also collects the age.
        </div>
        <div class="b-notice u-display-none" id="notice_feedback">
            <em>Name</em> and <em>Email Address</em> fields are added automatically to the top
            of a feedback form. The email is used only to send a receipt, and organizers can write back from the
            Feedback page if they need to. Feedback forms cannot have file uploads.
        </div>
        <script nonce="<?= Csp::nonce() ?>">
            (function () {
                var sel = document.getElementById('form_kind');
                function sync() {
                    var fb = sel.value === 'feedback';
                    document.getElementById('notice_application').style.display = fb ? 'none' : '';
                    document.getElementById('notice_feedback').classList.toggle('u-display-none', !fb);
                }
                sel.addEventListener('change', sync);
                sync();
            })();
        </script>

        <!-- Optional section layout for form questions. -->
        <div class="builder-section-controls">
            <label class="builder-sections-toggle" for="use_sections">
                <input type="checkbox" id="use_sections">
                <span>
                    <strong>Use sections</strong>
                    <small>Organize questions into titled sections with optional introductions.</small>
                </span>
            </label>
        </div>

        <div id="sections_container"></div>

        <div class="builder-section-actions u-text-align-center-margin-top-24px">
            <button type="button" class="btn-outline u-display-none u-pill-button" id="add_question_btn"
>
                + Add question
            </button>

            <button type="button" class="btn-outline u-border-radius-50px-padding-12px-30px" id="add_section_btn"
>
                + Add section
            </button>
        </div>

        <!-- Floating Save Actions -->
        <div class="floating-action">
            <button type="button" class="btn-outline" id="preview_form_btn">Preview</button>
            <button type="submit" class="btn-primary">Save form &amp; publish</button>
        </div>
    </form>

    <!-- Opens the live public-form template in a new tab against the
             builder's current (unsaved) schema — see #47. Submitted via JS
             once the schema is built, same as the main form. -->
    <form id="previewForm" method="POST" action="/admin/preview_form" target="_blank" class="u-display-none">
        <?= CSRF::getInputField() ?>
        <input type="hidden" name="schema_json" id="preview_schema_json_input">
    </form>
</div>

<script nonce="<?= Csp::nonce() ?>">
    // Load existing schema if editing
    const existingSchema = <?= isset($existingSchema) && $existingSchema ? json_encode($existingSchema) : 'null' ?>;
    const existingFormType = <?= isset($existingFormType) ? json_encode($existingFormType) : 'null' ?>;
</script>
<script nonce="<?= Csp::nonce() ?>">
    // Preview: builder.js builds the schema, but "kind" and "unlisted" are written by the SERVER on
    // save, so the preview payload would not carry them and a feedback form would preview with the
    // application layout. Add them from the form-type select and the "Link only" checkbox just
    // before the preview form is sent. Works whether builder.js calls submit() or requestSubmit().
    (function () {
        var pf = document.getElementById('previewForm');
        var out = document.getElementById('preview_schema_json_input');
        var kindSel = document.getElementById('form_kind');
        var unl = document.getElementById('unlisted');
        var steps = document.getElementById('multistep');
        if (!pf || !out || !kindSel) return;

        function patch() {
            try {
                var s = JSON.parse(out.value);
                if (!s || typeof s !== 'object') return;
                if (kindSel.value !== 'application') { s.kind = kindSel.value; } else { delete s.kind; }
                if (unl && unl.checked) { s.unlisted = true; } else { delete s.unlisted; }
                if (steps && steps.checked) { s.multistep = true; } else { delete s.multistep; }
                out.value = JSON.stringify(s);
            } catch (e) { /* leave the value as builder.js set it */ }
        }

        var nativeSubmit = HTMLFormElement.prototype.submit;
        pf.submit = function () { patch(); nativeSubmit.call(pf); };
        pf.addEventListener('submit', patch);
    })();
</script>
<script src="/assets/js/builder.js?v=<?= filemtime(__DIR__ . '/../../assets/js/builder.js') ?>"></script>
<?php engage_footer(); ?>
