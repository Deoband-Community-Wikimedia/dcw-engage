<?php
/**
 * Part of views/admin/application_review.php, moved out unchanged (#391): the queue of applications.
 * Required from there, so it shares that page's variables. Not a route of its own.
 */
    // ---- The queue -------------------------------------------------------------------------------------------
    // One query gives every program's count per status. Rows are then read per program, a few at a time.
    $counts = $model->statusCountsByForm();                       // form id => [status => n]
    // A closed or test program is listed once it has an open application; the program named in ?form= is always listed.
    $listedForms = []; $hiddenForms = [];
    foreach ($allForms as $f) {
        $fid = (int) $f['id'];
        $open = ($counts[$fid]['New'] ?? 0) + ($counts[$fid]['Submitted'] ?? 0) + ($counts[$fid]['Under Review'] ?? 0);
        if (!review_hidden_form($f) || $open > 0 || $f['form_type'] === $fForm) $listedForms[] = $f; else $hiddenForms[] = $f;
    }

    $single = $fForm !== '';

    // Filtering by an answer needs one program, because each program has its own questions.
    $answerFilters = [];
    foreach ($listedForms as $f) {
        if ($single && $f['form_type'] === $fForm) $answerFilters = FormModel::answerFilters($f['schema_json'] ?? null);
    }
    $answer = FormModel::parseAnswerFilter($answerFilters, (string) ($_GET['answer'] ?? ''));
    $fAnswer = $answer === null ? '' : $answer[0] . '=' . $answer[1];
    if ($answer !== null) {
        foreach ($listedForms as $f) {
            if ($f['form_type'] === $fForm) $counts[(int) $f['id']] = $model->statusCountsForAnswer((int) $f['id'], $answer);
        }
    }
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $cnt = fn(int $fid, string $s): int => (int) ($counts[$fid][$s] ?? 0);
    $openN = fn(int $fid): int => $cnt($fid, 'New') + $cnt($fid, 'Submitted') + $cnt($fid, 'Under Review');
    // What the current filter shows for a program: one status, or everything except Rejected and Discarded.
    $visibleN = function (int $fid) use ($counts, $fStatus): int {
        $c = $counts[$fid] ?? [];
        if ($fStatus !== '') return (int) ($c[$fStatus] ?? 0);
        return (int) array_sum($c) - (int) ($c['Discarded'] ?? 0) - (int) ($c['Rejected'] ?? 0);
    };

    $groups = [];
    foreach ($listedForms as $f) {
        if ($single && $f['form_type'] !== $fForm) continue;
        $fid = (int) $f['id'];
        $n = $visibleN($fid);
        if ($n === 0) continue;
        $groups[$fid] = ['form' => $f, 'n' => $n, 'counts' => $counts[$fid] ?? [], 'rows' => [],
                         'waiting' => $cnt($fid, 'New') + $cnt($fid, 'Submitted')];
    }
    // Programs with applications waiting come first, then the busiest.
    uasort($groups, fn($a, $b) => ($b['waiting'] <=> $a['waiting']) ?: ($b['n'] <=> $a['n']));

    $pages = 1;
    $allIds = [];
    foreach ($groups as $fid => &$g) {
        if ($single) {
            $pages = max(1, (int) ceil($g['n'] / REVIEW_PER_PAGE));
            $page = min($page, $pages);
            $g['rows'] = $model->reviewRows($fid, $fStatus, REVIEW_PER_PAGE, ($page - 1) * REVIEW_PER_PAGE, $answer);
        } else {
            $g['rows'] = $model->reviewRows($fid, $fStatus, GROUP_PREVIEW, 0);
        }
        foreach ($g['rows'] as $r) $allIds[] = (int) $r['id'];
    }
    unset($g);

    // Confirmation rows for the applications on screen only, and the per-program counts for the headers.
    $resp = $confModel->responsesFor($allIds);
    foreach ($allIds as $aid) $confCache[$aid] = $resp[$aid] ?? null;
    $confCounts = $confModel->countsByForm($confSettings);

    $filtering = $fForm !== '' || $fStatus !== '';
    $totalRows = array_sum(array_column($groups, 'n'));
    $totalWaiting = array_sum(array_column($groups, 'waiting'));
    $pageUrl = function (int $p) use ($fForm, $fStatus, $fAnswer): string {
        $q = array_filter(['form' => $fForm, 'status' => $fStatus, 'answer' => $fAnswer, 'page' => $p > 1 ? (string) $p : ''], 'strlen');
        return '/admin/application-review' . ($q ? '?' . http_build_query($q) : '');
    };
    /** @var Closure $h  defined in application_review.php; this note is for PHPStan */
    $optionFor = fn($f) => '<option value="' . $h($f['form_type']) . '"' . ($f['form_type'] === $fForm ? ' selected' : '') . '>' . $h($f['title'] ?: $f['form_type']) . '</option>'; ?>
    <section class="sect">
        <form method="GET" class="filters">
            <select name="form"><option value="">All programs</option>
                <?php foreach ($listedForms as $f) echo $optionFor($f); ?>
                <?php if ($hiddenForms): ?>
                    <optgroup label="Closed or test programs">
                        <?php foreach ($hiddenForms as $f) echo $optionFor($f); ?>
                    </optgroup>
                <?php endif; ?></select>
            <select name="status"><option value="">All statuses</option>
                <?php foreach ($statusChoices as $s): ?>
                    <option value="<?= $h($s) ?>" <?= $s === $fStatus ? 'selected' : '' ?>><?= $h($label($s)) ?></option>
                <?php endforeach; ?></select>
            <?php if ($answerFilters): ?>
                <select name="answer" aria-label="Answer"><option value="">All answers</option>
                    <?php foreach ($answerFilters as $name => $q): ?>
                        <optgroup label="<?= $h($q['label']) ?>">
                            <?php foreach ($q['options'] as $opt): ?>
                                <option value="<?= $h($name . '=' . $opt) ?>" <?= $fAnswer === $name . '=' . $opt ? 'selected' : '' ?>><?= $h($opt) ?></option>
                            <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?></select>
            <?php endif; ?>
            <button class="btn-ghost sm">Filter</button>
            <?php if ($filtering): ?><a href="/admin/application-review" class="btn-ghost sm u-text-decoration-none">Clear</a><?php endif; ?>
            <span class="toolbar-right">
                <span class="total"><?= (int) $totalRows ?> application<?= $totalRows === 1 ? '' : 's' ?>
                    in <?= count($groups) ?> program<?= count($groups) === 1 ? '' : 's' ?><?= $totalWaiting ? ' &middot; ' . (int) $totalWaiting . ' waiting' : '' ?><?= $fStatus === '' ? ' &middot; Rejected and discarded are hidden' : '' ?></span>
                <?php if (count($groups) > 1): ?>
                    <button type="button" class="btn-ghost sm" id="expandAll">Expand all</button>
                    <button type="button" class="btn-ghost sm" id="collapseAll">Collapse all</button>
                <?php endif; ?>
            </span>
        </form>

        <?php $saved = $filterModel->forAdmin((int) Auth::id());
        $current = ReviewFilterModel::queryFrom($_GET); ?>
        <?php if ($saved !== null && ($saved || $current !== '')): ?>
            <div class="saved-filters">
                <?php if ($saved): ?><span class="total">Saved filters</span><?php endif; ?>
                <?php foreach ($saved as $sf): ?>
                    <form method="POST"><?= CSRF::getInputField() ?>
                        <input type="hidden" name="action" value="delete_filter">
                        <input type="hidden" name="filter_id" value="<?= (int) $sf['id'] ?>">
                        <a class="btn-ghost sm u-text-decoration-none" href="/admin/application-review?<?= $h($sf['query']) ?>"
                            <?= $sf['query'] === $current ? 'aria-current="page"' : '' ?>><?= $h($sf['name']) ?></a>
                        <button type="submit" class="btn-ghost sm" data-confirm="Delete this saved filter?" aria-label="Delete saved filter <?= $h($sf['name']) ?>">&times;</button>
                    </form>
                <?php endforeach; ?>
                <?php if ($current !== ''): ?>
                    <form method="POST"><?= CSRF::getInputField() ?>
                        <input type="hidden" name="action" value="save_filter">
                        <input type="text" name="filter_name" required maxlength="<?= ReviewFilterModel::NAME_MAX ?>"
                            aria-label="Filter name" placeholder="Name this filter">
                        <button type="submit" class="btn-ghost sm">Save filter</button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php /* Posts back to this same URL, so the active filters are kept. Ticks from every program count together. */ ?>
        <form method="POST" id="bulkForm" class="bulkbar u-display-none"><?= CSRF::getInputField() ?>
            <input type="hidden" name="action" value="bulk">
            <div id="bulkIdsContainer"></div>
            <span class="count" id="bulkCount"></span>
            <select name="bulk_action" id="bulkAction" required>
                <option value="">Set status to&hellip;</option>
                <option value="review">Under Review</option>
                <option value="approve">Accepted</option>
                <option value="info">Needs information</option>
                <option value="reject">Rejected</option>
                <option value="discard">Discard (no email)</option>
                <option value="restore">Restore discarded</option>
                <option value="resend_letter">Resend unsent letter</option>
                <option value="remind_confirm">Email confirmation link / reminder</option>
                <option value="mark_declined">Mark awardees as declined (no email)</option>
            </select>
            <input type="text" name="note" id="bulkNote"
                placeholder="Note emailed with the decision (optional) / what you need (required for Needs information) / reason for a recorded decline">
            <button type="submit" id="bulkApply" class="btn-solid sm">Apply to selected</button>
        </form>

        <?php if (!$groups): ?>
            <div class="empty-note">Nothing to review here.</div>
        <?php endif; ?>
    </section>

    <?php foreach ($groups as $g):
        $f = $g['form']; $c = $g['counts']; $n = (int) $g['n'];
        $isOpen = $filtering || $g['waiting'] > 0 || $keepLetters !== null || $keepConfirm !== null;
        $cc = $confCounts[(int) $f['id']] ?? [];
        $hiddenWhy = review_hidden_form($f) ? (empty($f['is_active']) ? 'closed' : 'test') : '';
        $CS = $confSettings[(int) $f['id']] ?? null;
        $keepC = ($keepConfirm !== null && (int) ($keepConfirm['form_id'] ?? 0) === (int) $f['id']) ? $keepConfirm : null;
        // Confirmation panel values: what was just posted (if a save was refused), else what is stored, else a default.
        $cv = function (string $postKey, string $col, string $default = '') use ($keepC, $CS): string {
            if ($keepC !== null) return (string) ($keepC[$postKey] ?? '');
            $v = (string) ($CS[$col] ?? '');
            return $v !== '' ? $v : $default;
        };
        $cChecked = $keepC !== null ? !empty($keepC['confirm_enabled']) : !empty($CS['enabled']);
        $cDeadline = $keepC !== null ? (string) ($keepC['confirm_deadline'] ?? '') : FormModel::utcToIstInput($CS['deadline_at'] ?? null);
        $cMin = (new DateTimeImmutable('now', new DateTimeZone(FormModel::DISPLAY_TZ)))->format('Y-m-d\TH:i');
        $L = $letters[(int) $f['id']] ?? null;
        $keepL = ($keepLetters !== null && (int) ($keepLetters['form_id'] ?? 0) === (int) $f['id']) ? $keepLetters : null;
        // Value for a letter field: what was just posted (if a save was refused), else what is stored, else a default.
        $lv = function (string $key, string $default = '') use ($keepL, $L): string {
            if ($keepL !== null) return (string) ($keepL[$key] ?? '');
            $v = (string) ($L[$key] ?? '');
            return $v !== '' ? $v : $default;
        };
        $lChecked = $keepL !== null ? !empty($keepL['enabled']) : !empty($L['enabled']);
        $lActive = ScholarshipLetterModel::isActive($L);
        $shown = count($g['rows']); ?>
    <details class="sect prog-group"<?= $isOpen ? ' open' : '' ?>>
        <summary>
            <span class="pg-title"><?= $h($f['title'] ?: $f['form_type']) ?></span>
            <span class="pg-slug">/<?= $h($f['form_type']) ?></span>
            <span class="pg-stats">
                <?php if ($hiddenWhy !== ''): ?><span class="pill st-off"><?= $h($hiddenWhy) ?></span><?php endif; ?>
                <?php if ($lActive): ?><span class="pill st-ok">letters on</span><?php endif; ?>
                <?php if (!empty($cc['overdue'])): ?><span class="pill badge-attn"><?= (int) $cc['overdue'] ?> overdue</span><?php endif; ?>
                <?php if (!empty($cc['declined'])): ?><span class="pill st-off"><?= (int) $cc['declined'] ?> declined</span><?php endif; ?>
                <?php if (!empty($cc['confirmed']) || !empty($cc['awaiting'])): ?><span class="pill st-wait"><?= (int) ($cc['confirmed'] ?? 0) ?> confirmed &middot; <?= (int) ($cc['awaiting'] ?? 0) ?> awaiting</span><?php endif; ?>
                <?php if ($g['waiting']): ?><span class="pill badge-attn"><?= (int) $g['waiting'] ?> waiting</span><?php endif; ?>
                <?php if (!empty($c['Under Review'])): ?><span class="pill st-review"><?= (int) $c['Under Review'] ?> under review</span><?php endif; ?>
                <?php if (!empty($c['Draft'])): ?><span class="pill st-wait"><?= (int) $c['Draft'] ?> awaiting applicant</span><?php endif; ?>
                <?php if (!empty($c['Discarded'])): ?><span class="pill st-off"><?= (int) $c['Discarded'] ?> discarded</span><?php endif; ?>
                <span><?= (int) ($c['Accepted'] ?? 0) ?> accepted &middot; <?= (int) ($c['Rejected'] ?? 0) ?> rejected &middot; <?= (int) array_sum($c) ?> total</span>
            </span>
        </summary>
        <div class="pg-body">
        <div class="tbl-wrap">
        <table class="tbl"><thead><tr>
            <th class="pick"><input type="checkbox" class="pick-all" aria-label="Select all in <?= $h($f['title'] ?: $f['form_type']) ?>"></th>
            <th>Applicant</th><th>Tracking ID</th><th>Status</th><th>Submitted</th><th>Update</th></tr></thead><tbody>
        <?php foreach ($g['rows'] as $r):
            $rowOpen = in_array($r['status'], APP_OPEN, true);
            $rowDiscarded = $r['status'] === 'Discarded';
            $rowLetter = $letterOn($r['form_id']);   // Accept / Reject send the committee letter on this program
            $rowResend = $rowLetter && !empty($r['letter_failed']) && in_array($r['status'], ['Accepted', 'Rejected'], true);
            $rowConf = $confState($r);   // confirmed | declined | awaiting | overdue | none
            $rowRemind = $r['status'] === 'Accepted' && $confOn($r['form_id']) && in_array($rowConf, ['awaiting', 'overdue'], true);
            // An awardee who has not already declined can be recorded as declined (also one who had confirmed).
            $rowDecl = $r['status'] === 'Accepted' && $confOn($r['form_id']) && $rowConf !== 'declined';
            $rowPick = $rowOpen || $rowDiscarded || $rowResend || $rowRemind || $rowDecl; ?>
            <tr>
                <td class="pick"><input type="checkbox" class="pick-row" value="<?= (int) $r['id'] ?>" data-letters="<?= $rowLetter ? '1' : '0' ?>"
                    <?= $rowPick ? '' : 'disabled title="Already decided or waiting on the applicant"' ?>></td>
                <td><a class="dl" href="?id=<?= (int) $r['id'] ?>"><?= $h($r['applicant_name'] ?: $r['email']) ?></a>
                    <span class="sub"><?= $h($r['email']) ?></span></td>
                <td><code><?= $h($r['tracking_id']) ?></code></td>
                <td><span class="pill <?= $tone($r['status']) ?>"><?= $h($label($r['status'])) ?></span>
                    <?php if ($rowConf !== 'none'): ?><span class="pill <?= $confTone[$rowConf] ?>"><?= $h($confLabel[$rowConf]) ?></span><?php endif; ?></td>
                <td><?= $h($r['created_at']) ?></td>
                <td>
                <?php if ($rowOpen): ?>
                    <form method="POST" class="rowform" data-letters="<?= $rowLetter ? '1' : '0' ?>"><?= CSRF::getInputField() ?>
                        <input type="hidden" name="action" value="bulk">
                        <input type="hidden" name="ids[]" value="<?= (int) $r['id'] ?>">
                        <select name="bulk_action" aria-label="Set status">
                            <option value="review">Under Review</option>
                            <option value="approve">Accepted</option>
                            <option value="info">Needs information</option>
                            <option value="reject">Rejected</option>
                            <option value="discard">Discard (no email)</option>
                        </select>
                        <input type="text" name="note" placeholder="<?= $rowLetter ? 'Only for Needs information' : 'Note (optional)' ?>">
                        <button type="submit" class="btn-ghost sm">Apply</button>
                    </form>
                <?php elseif ($rowDiscarded): ?>
                    <form method="POST" class="rowform"><?= CSRF::getInputField() ?>
                        <input type="hidden" name="action" value="bulk">
                        <input type="hidden" name="bulk_action" value="restore">
                        <input type="hidden" name="ids[]" value="<?= (int) $r['id'] ?>">
                        <button type="submit" class="btn-ghost sm">Restore</button>
                    </form>
                <?php elseif ($rowResend): ?>
                    <form method="POST" class="rowform"><?= CSRF::getInputField() ?>
                        <input type="hidden" name="action" value="bulk">
                        <input type="hidden" name="bulk_action" value="resend_letter">
                        <input type="hidden" name="ids[]" value="<?= (int) $r['id'] ?>">
                        <span class="unsent">Letter not sent</span>
                        <button type="submit" class="btn-ghost sm">Resend letter</button>
                    </form>
                <?php elseif ($rowRemind || $rowDecl): ?>
                    <?php if ($rowRemind): ?>
                    <form method="POST" class="rowform"><?= CSRF::getInputField() ?>
                        <input type="hidden" name="action" value="bulk">
                        <input type="hidden" name="bulk_action" value="remind_confirm">
                        <input type="hidden" name="ids[]" value="<?= (int) $r['id'] ?>">
                        <button type="submit" class="btn-ghost sm">Send reminder</button>
                    </form>
                    <?php endif; ?>
                    <?php if ($rowDecl): ?>
                    <form method="POST" class="rowform"
                          data-confirm="Mark this awardee as declined? Nothing is emailed and no place is released automatically. If they had confirmed, their travel and stay answers are removed."><?= CSRF::getInputField() ?>
                        <input type="hidden" name="action" value="bulk">
                        <input type="hidden" name="bulk_action" value="mark_declined">
                        <input type="hidden" name="ids[]" value="<?= (int) $r['id'] ?>">
                        <input type="text" name="note" placeholder="Reason (optional)" aria-label="Reason for the decline">
                        <button type="submit" class="btn-ghost sm">Mark declined</button>
                    </form>
                    <?php endif; ?>
                <?php elseif ($r['status'] === 'Accepted' && isset($swagForms[(int) $r['form_id']])): ?>
                    <a class="btn-ghost sm u-text-decoration-none" href="?id=<?= (int) $r['id'] ?>">Dispatch&hellip;</a>
                <?php else: ?><span class="dash">&mdash;</span><?php endif; ?>
                </td></tr>
        <?php endforeach; ?>
        </tbody></table>
        </div>

        <?php if (!$single && $n > $shown): ?>
            <p class="rv-more">Showing the first <?= (int) $shown ?> of <?= $n ?>. Open applications come first.
                <a href="<?= $h('/admin/application-review?' . http_build_query(array_filter(['form' => $f['form_type'], 'status' => $fStatus], 'strlen'))) ?>">View all <?= $n ?> &rarr;</a></p>
        <?php elseif ($single && $pages > 1): ?>
            <nav class="rv-pager" aria-label="Pages">
                <a class="btn-ghost sm<?= $page <= 1 ? ' off' : '' ?> u-text-decoration-none" href="<?= $h($pageUrl($page - 1)) ?>"<?= $page <= 1 ? ' aria-disabled="true" tabindex="-1"' : '' ?>>Previous</a>
                <span>Page <?= $page ?> of <?= $pages ?> &middot; <?= $n ?> applications</span>
                <a class="btn-ghost sm<?= $page >= $pages ? ' off' : '' ?> u-text-decoration-none" href="<?= $h($pageUrl($page + 1)) ?>"<?= $page >= $pages ? ' aria-disabled="true" tabindex="-1"' : '' ?>>Next</a>
            </nav>
        <?php endif; ?>

        <details class="letters"<?= $keepC !== null ? ' open' : '' ?>>
            <summary>Award confirmation <?= AwardConfirmationModel::isOn($CS) ? '<span class="pill st-ok">on</span>' : '<span class="pill st-off">off</span>' ?></summary>
            <form method="POST" class="letterform"><?= CSRF::getInputField() ?>
                <input type="hidden" name="form_id" value="<?= (int) $f['id'] ?>">
                <label class="chk"><input type="checkbox" name="confirm_enabled" value="1" <?= $cChecked ? 'checked' : '' ?>>
                    <span>Turn on for this program: the award letter carries each awardee&rsquo;s private link, where they accept or decline the place and share their travel and stay details.</span></label>

                <div class="field">
                    <label for="cd-<?= (int) $f['id'] ?>">Respond by (IST)</label>
                    <input type="datetime-local" id="cd-<?= (int) $f['id'] ?>" name="confirm_deadline" value="<?= $h($cDeadline) ?>" min="<?= $h($cMin) ?>">
                </div>
                <div class="field">
                    <label for="ci-<?= (int) $f['id'] ?>">Introduction shown on the confirmation page (optional)</label>
                    <textarea id="ci-<?= (int) $f['id'] ?>" name="confirm_intro" rows="3" maxlength="<?= (int) AwardConfirmationModel::INTRO_MAX ?>"><?= $h($cv('confirm_intro', 'intro_text')) ?></textarea>
                </div>
                <div class="field">
                    <label for="cf-<?= (int) $f['id'] ?>">Questions, one per line</label>
                    <textarea id="cf-<?= (int) $f['id'] ?>" name="confirm_fields" rows="9" maxlength="<?= (int) AwardConfirmationModel::FIELDS_MAX_CHARS ?>"><?= $h($cv('confirm_fields', 'fields_text', AwardConfirmationModel::DEFAULT_FIELDS)) ?></textarea>
                </div>

                <p class="hint">Introduction formatting: <code>'''bold'''</code> <code>''italic''</code> <code>[https://example.org link text]</code> <code>* bullet</code> <code># numbered</code> <code>== heading ==</code>. Use &ldquo;Preview confirmation page&rdquo; to see it as an awardee will.<br>
                    Question format: <code>Question | type | required or optional | choices</code>. Types: text, textarea, date, tel, number, email, select (a select needs its choices, separated by commas). To ask a question only for some answers, add a fifth part: <code>Do you need accommodation? | select | required | Yes, No | if Are you local? = No</code> (the earlier question must be a select; leave the choices part empty for other types).
                    The award letter must contain <code>[{confirm_link} Confirm your place]</code> where the link should appear; confirmation can only be turned on once it does, and letters are on.
                    Answers are stored encrypted. Declining only flags the place as free: nothing is released automatically, and you accept whoever you choose.
                    If someone declines by email or phone, use &ldquo;Mark declined&rdquo; on their row to record it.
                    <?php if (!empty($CS['saved_at'])): ?>Last saved <?= $h($CS['saved_at']) ?> by <?= $h(staff_name($CS['saved_by'])) ?>.<?php endif; ?></p>
                <?php if (!$srcReady): ?><p class="hint u-color-var-accent">Add <code>mail.src_reply_to</code> to config.php before turning confirmation on.</p><?php endif; ?>

                <div class="actrow">
                    <button type="submit" name="action" value="save_confirm" class="btn-solid sm">Save confirmation settings</button>
                    <button type="submit" name="action" value="preview_confirm" formtarget="_blank" class="btn-ghost sm">Preview confirmation page</button>
                    <a class="btn-ghost sm u-text-decoration-none" href="?export_confirm=<?= (int) $f['id'] ?>">Download responses (CSV)</a>
                </div>
            </form>
        </details>

        <details class="letters"<?= $keepL !== null ? ' open' : '' ?>>
            <summary>Scholarship letters <?= $lActive ? '<span class="pill st-ok">on</span>' : '<span class="pill st-off">off</span>' ?></summary>
            <form method="POST" class="letterform"><?= CSRF::getInputField() ?>
                <input type="hidden" name="form_id" value="<?= (int) $f['id'] ?>">
                <label class="chk"><input type="checkbox" name="enabled" value="1" <?= $lChecked ? 'checked' : '' ?>>
                    <span>Turn on for this program: Accept emails the award letter and Reject emails the decline letter, instead of the standard status email. One email per decision.</span></label>

                <div class="field">
                    <label for="as-<?= (int) $f['id'] ?>">Award letter: subject</label>
                    <input type="text" id="as-<?= (int) $f['id'] ?>" name="award_subject" maxlength="<?= (int) ScholarshipLetterModel::SUBJECT_MAX ?>"
                           value="<?= $h($lv('award_subject', 'Scholarship award: {event}')) ?>">
                </div>
                <div class="field">
                    <label for="ab-<?= (int) $f['id'] ?>">Award letter: message (what the scholarship covers, next steps)</label>
                    <textarea id="ab-<?= (int) $f['id'] ?>" name="award_body" rows="10" maxlength="<?= (int) ScholarshipLetterModel::BODY_MAX ?>"><?= $h($lv('award_body')) ?></textarea>
                </div>
                <div class="field">
                    <label for="ds-<?= (int) $f['id'] ?>">Decline letter: subject</label>
                    <input type="text" id="ds-<?= (int) $f['id'] ?>" name="decline_subject" maxlength="<?= (int) ScholarshipLetterModel::SUBJECT_MAX ?>"
                           value="<?= $h($lv('decline_subject', 'Your application for {event}')) ?>">
                </div>
                <div class="field">
                    <label for="db-<?= (int) $f['id'] ?>">Decline letter: message (say what happens next, and whether they may apply again)</label>
                    <textarea id="db-<?= (int) $f['id'] ?>" name="decline_body" rows="8" maxlength="<?= (int) ScholarshipLetterModel::BODY_MAX ?>"><?= $h($lv('decline_body')) ?></textarea>
                </div>

                <p class="hint">Each email starts with &ldquo;Dear &lt;applicant name&gt;,&rdquo; and ends with &ldquo;Scholarship Review Committee, Deoband Community Wikimedia&rdquo;; write only what goes between.
                    Replies go to the committee address. Use <code>{event}</code> for the event name.
                    Formatting: <code>'''bold'''</code> <code>''italic''</code> <code>[https://example.org link text]</code> <code>* bullet</code> <code># numbered</code> <code>== heading ==</code>.
                    <?php if (!empty($L['saved_at'])): ?>Last saved <?= $h($L['saved_at']) ?> by <?= $h(staff_name($L['saved_by'])) ?> (version <?= (int) $L['version'] ?>).<?php endif; ?></p>
                <?php if (!$srcReady): ?><p class="hint u-color-var-accent">Add <code>mail.src_reply_to</code> to config.php before turning letters on.</p><?php endif; ?>

                <div class="actrow">
                    <button type="submit" name="action" value="save_letters" class="btn-solid sm">Save letters</button>
                    <button type="submit" name="action" value="preview_award" formtarget="_blank" class="btn-ghost sm">Preview award letter</button>
                    <button type="submit" name="action" value="preview_decline" formtarget="_blank" class="btn-ghost sm">Preview decline letter</button>
                </div>
            </form>
        </details>
        </div>
    </details>
    <?php endforeach; ?>

    <script nonce="<?= Csp::nonce() ?>">
    (function () {
        var bulkForm = document.getElementById('bulkForm');
        var rows = Array.prototype.slice.call(document.querySelectorAll('.pick-row:not(:disabled)'));
        var alls = Array.prototype.slice.call(document.querySelectorAll('.pick-all'));
        var count = document.getElementById('bulkCount');
        var action = document.getElementById('bulkAction');
        var note = document.getElementById('bulkNote');
        var ids = document.getElementById('bulkIdsContainer');

        function picked() { return rows.filter(function (r) { return r.checked; }); }
        function actionable(table) { return Array.prototype.slice.call(table.querySelectorAll('.pick-row:not(:disabled)')); }

        // The bar only appears once something is ticked, in any program.
        function sync() {
            var n = picked().length;
            bulkForm.style.display = n > 0 ? 'flex' : 'none';
            count.textContent = n + ' selected';
            alls.forEach(function (a) {
                var rs = actionable(a.closest('table'));
                var c = rs.filter(function (r) { return r.checked; }).length;
                a.checked = rs.length > 0 && c === rs.length;
                a.indeterminate = c > 0 && c < rs.length;
                a.disabled = rs.length === 0;
            });
        }

        // "Select all" ticks only the rows of its own program that can actually be acted on.
        alls.forEach(function (a) {
            a.addEventListener('change', function () {
                actionable(a.closest('table')).forEach(function (r) { r.checked = a.checked; });
                sync();
            });
        });
        rows.forEach(function (r) { r.addEventListener('change', sync); });

        var ex = document.getElementById('expandAll'), co = document.getElementById('collapseAll');
        if (ex) ex.addEventListener('click', function () {
            document.querySelectorAll('details.prog-group').forEach(function (d) { d.open = true; });
        });
        if (co) co.addEventListener('click', function () {
            document.querySelectorAll('details.prog-group').forEach(function (d) { d.open = false; });
        });

        // Returns false (and says why) if the action needs a message and has none.
        function ok(act, text) {
            if (act === 'info' && text.trim() === '') {
                alert('Say what you need from the applicants.');
                return false;
            }
            return true;
        }

        // n = how many applications, nl = how many of them are on a program with scholarship letters
        // (those get the committee letter right now instead of the standard status email).
        function confirmText(act, n, nl) {
            var plural = n + ' application' + (n === 1 ? '' : 's');
            var mail = nl === 0 ? 'Each applicant is emailed'
                : (nl === n ? 'Each applicant is emailed the committee letter right now (not the status email)'
                            : nl + ' of them are emailed the committee letter right now (the rest get the status email)');
            return {
                approve: 'Accept ' + plural + '? ' + mail + ', they are locked and this cannot be undone.',
                reject: 'Reject ' + plural + '? ' + mail + ', they are locked and this cannot be undone.',
                info: 'Send ' + plural + ' back for more information? Each applicant is emailed your message and a link to update their application.',
                discard: 'Discard ' + plural + '? The applicants are NOT notified. You can restore them later from the Discarded status filter.',
                resend_letter: 'Send the committee letter again to ' + plural + '?',
                remind_confirm: 'Email the confirmation link to ' + plural + '? Anyone who has already answered is skipped.',
                mark_declined: 'Mark ' + plural + ' as declined? Nothing is emailed and no place is released automatically. Any answers from awardees who had confirmed are removed.'
            }[act];
        }

        bulkForm.addEventListener('submit', function (e) {
            var chosen = picked();
            if (chosen.length === 0) { e.preventDefault(); return; }
            if (!action.value) { e.preventDefault(); alert('Choose a status first.'); return; }
            if (!ok(action.value, note.value)) { e.preventDefault(); return; }
            var nl = chosen.filter(function (c) { return c.getAttribute('data-letters') === '1'; }).length;
            var warn = confirmText(action.value, chosen.length, nl);
            if (warn && !confirm(warn)) { e.preventDefault(); return; }

            ids.innerHTML = '';
            chosen.forEach(function (cb) {
                var input = document.createElement('input');
                input.type = 'hidden'; input.name = 'ids[]'; input.value = cb.value;
                ids.appendChild(input);
            });
            var apply = document.getElementById('bulkApply');
            apply.disabled = true; apply.textContent = 'Working…';
        });

        // Per-row Apply uses the same checks. (Restore, Resend, Reminder and Mark declined rows have no dropdown:
        // they submit straight away, and Mark declined asks for its own confirmation.)
        document.querySelectorAll('.rowform').forEach(function (f) {
            f.addEventListener('submit', function (e) {
                var sel = f.querySelector('select');
                if (!sel) return;
                var act = sel.value;
                var t = f.querySelector('input[type=text]');
                if (!ok(act, t ? t.value : '')) { e.preventDefault(); return; }
                var warn = confirmText(act, 1, f.getAttribute('data-letters') === '1' ? 1 : 0);
                if (warn && !confirm(warn)) { e.preventDefault(); }
            });
        });

        sync();
    })();
    </script>
