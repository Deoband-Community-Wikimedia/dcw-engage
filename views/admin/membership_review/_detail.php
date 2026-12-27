<?php /* One application. Part of views/admin/membership_review.php, moved out unchanged. */
    $schema = json_decode($app['schema_json'], true) ?: [];
    $data = json_decode($app['form_data'] ?? '', true) ?: [];
    $open = in_array($app['status'], MemberModel::OPEN, true);
    $chapterKey = MemberModel::chapterOf($app);

    // Existing memberships of this one email, so "joining another chapter" can be told apart from "renewal" and "new".
    $held = $model->heldPairsFor([(string) $app['email']]);

    // Member IDs this person already has, for every reviewer and coordinator (not only those who can change IDs).
    $mine = $model->membershipsForEmail((string) $app['email']);
    $mineIds = $idGroups($mine);
    $statedId = MemberModel::statedMemberId($app);
    $outcome = $open ? $model->idOutcome($app) : null;

    // Wikimedia profile of this person (by Member ID) and the username they gave on the application.
    $pMid = $mine ? (string) $mine[0]['member_id'] : '';
    $prof = $pMid !== '' ? $profiles->get($pMid) : null;
    $profName = (string) ($prof['wikimedia_username'] ?? '');
    $profVerified = $profName !== '' && !empty($prof['username_verified_at']);
    $canProfile = $pMid !== '' && $mayEditProfile($pMid);

    // Strike in force for this person (covers every chapter they hold), or null.
    $struck = ($pMid !== '') ? $strikes->activeFor($pMid) : null;

    $appUser = '';
    foreach ($schema['fields'] ?? [] as $f) {
        if (!WikiUsername::isField($f)) continue;
        $val = $data[$f['name']] ?? '';
        if (is_string($val) && trim($val) !== '') { $appUser = WikiUsername::normalize($val); break; }
    }

    // Advanced controls (Change Member ID, Strike off): reviewers and owners only.
    $linkRow = null; $memberRow = null; $showLink = false;
    if ($canLinkIds && $chapterKey !== null && $chapterKey !== 'generic') {
        $linkRow = $model->linkFor((int) $app['id']);
        $memberRow = $app['status'] === 'Accepted' ? $model->memberRowFor($app) : null;
        $showLink = $open || $memberRow;
    }
    $showStrike = $canStrike && $pMid !== '';
    $showAdvanced = $showLink || $showStrike;
    $advOpen = !empty($_GET['done']) && preg_match('/^(strike|link_id|unlink_id|relink_id)/', (string) $_GET['done']);
    $hist = $model->history((int) $app['id']);
    $histTone = ['approved' => '#357A4C', 'rejected' => '#D4452B', 'info_requested' => '#b45309', 'under_review' => '#6d28d9'];
    $histName = ['approved' => 'Approved', 'rejected' => 'Rejected', 'info_requested' => 'Asked for more information', 'under_review' => 'Marked under review'];
    ?>
    <a class="rv-back" href="<?= $h($qUrl([])) ?>">&larr; Back to the queue</a>
    <div class="rv-head">
        <h2><?= $h($app['applicant_name'] ?: $app['email']) ?></h2>
        <span class="pill <?= $tone($app['status']) ?>"><?= $h($label($app['status'])) ?></span>
        <?php if ($struck): ?><span class="pill st-bad">Struck off</span><?php endif; ?>
    </div>
    <p class="rv-meta">
        <?= $h($app['email']) ?> &middot;
        <?= $h(MemberModel::kindLabel($app, $held)) ?> &middot;
        <?= $h($chapterLabel($app)) ?> &middot;
        <?= $h($app['tracking_id']) ?>
    </p>
    <?php if ($struck): ?>
        <div class="idbad"><strong>Struck off</strong> by <?= $h(staff_name($struck['struck_by'])) ?> on
            <?= $h(ist_label((string) $struck['struck_at'], 'j M Y')) ?>. This applies to every chapter they hold.
            <br><em><?= nl2br($h($struck['reason'])) ?></em></div>
    <?php endif; ?>

    <div class="rv-grid">
    <div class="rv-main">
        <section class="sect">
            <h3>Application</h3>
            <dl class="answers">
            <?php foreach ($schema['fields'] ?? [] as $f): $v = $data[$f['name']] ?? ''; if (is_array($v)) $v = implode(', ', $v); ?>
                <dt><?= MiniWikiText::inline($h($f['label'] ?? $f['name'])) ?></dt>
                <?php if ($v !== '' && WikiUsername::isField($f)):
                    $fixed = WikiUsername::normalize((string) $v); ?>
                <dd class="u"><?= $h($v) ?><br><?= $wmLinks((string) $fixed) ?>
                <?php if ($open): ?>
                    <form method="POST" class="idform userfix"><?= CSRF::getInputField() ?>
                        <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                        <input type="hidden" name="field" value="<?= $h($f['name']) ?>">
                        <input type="text" name="value" value="<?= $h($fixed) ?>" maxlength="255" autocomplete="off" required
                               aria-label="Corrected Wikimedia username">
                        <button name="action" value="fix_username" class="btn-ghost sm"><?= $fixed !== (string) $v ? 'Fix capitalisation' : 'Save' ?></button>
                    </form>
                <?php endif; ?></dd>
                <?php else: ?>
                <dd><?= $v === '' ? '&mdash;' : (($f['type'] ?? '') === 'file' ? 'File uploaded: ' . $h($v) : $h($v)) ?></dd>
                <?php endif; ?>
            <?php endforeach; ?>
            </dl>
        </section>
    </div>

    <aside class="rv-side">
        <?php /* ---- 1. Decision ---- */ ?>
        <?php if ($open): ?>
        <section class="sect rv-decision" id="decision">
            <h3>Decision</h3>
            <form method="POST" class="actrow"><?= CSRF::getInputField() ?>
                <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                <?php if (!$struck): ?><button name="action" value="approve" class="btn-ok">Approve</button><?php endif; ?>
                <button name="action" value="review" class="btn-ghost">Mark under review</button>
            </form>
            <?php if ($struck): ?>
                <p class="wm-sub u-margin-top-10px">Approval is blocked while this person is struck off. Reinstate them first.</p>
            <?php endif; ?>
            <details class="rv-fold">
                <summary>Ask for more information</summary>
                <form method="POST"><?= CSRF::getInputField() ?>
                    <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                    <div class="field">
                        <label for="membersh-message">Sent to the applicant with a link to edit and resubmit</label>
                        <textarea id="membersh-message" name="message" rows="3" placeholder="e.g. Please upload a clearer photo of your student ID."></textarea>
                    </div>
                    <button name="action" value="info" class="btn-ghost">Send back</button>
                </form>
            </details>
            <details class="rv-fold" id="rejectFold">
                <summary>Reject</summary>
                <form method="POST"><?= CSRF::getInputField() ?>
                    <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                    <div class="field">
                        <label for="membersh-reason">Reason (sent to the applicant)</label>
                        <textarea id="membersh-reason" name="reason" rows="3"></textarea>
                    </div>
                    <button name="action" value="reject" class="btn-bad">Reject</button>
                </form>
            </details>
        </section>
        <?php elseif ($model->awaitingApplicant($app)): ?>
        <section class="sect rv-decision">
            <h3>Waiting for the applicant</h3>
            <p class="u-margin-0-0-12px">They need to update and resubmit. It returns to the queue when they do.</p>
            <form method="POST"><?= CSRF::getInputField() ?>
                <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                <button name="action" value="resend" class="btn-ghost">Send the link again</button>
            </form>
        </section>
        <?php else: ?>
            <div class="empty-note u-margin-bottom-18px">This application has been decided and is locked.</div>
        <?php endif; ?>

        <?php /* ---- 2. Member: username, Member ID, card title, card download ---- */ ?>
        <section class="sect" id="member">
            <h3>Member</h3>

            <div class="mem-sec">
                <h4>Wikimedia username</h4>
                <?php if ($pMid === ''): ?>
                    <p class="idline u-margin-top-0">No Member ID yet. Once approved, this person gets a profile and the username can be verified here.</p>
                    <?php if ($appUser !== ''): ?>
                        <p class="idline">Given on the application: <strong><?= $h($appUser) ?></strong></p>
                        <p class="wm-links"><?= $wmLinks($appUser) ?></p>
                    <?php endif; ?>
                <?php else: ?>
                    <?php if ($profName !== ''): ?>
                        <p class="wm-name"><?= $h($profName) ?>
                            <?php if ($profVerified): ?><span class="pill u-tone-357a4c">Verified</span>
                            <?php else: ?><span class="pill u-tone-b45309">Not verified</span><?php endif; ?></p>
                        <?php if ($profVerified): ?>
                            <p class="wm-sub">By <?= $h(staff_name($prof['username_verified_by'])) ?> on <?= $h(ist_label((string) $prof['username_verified_at'], 'j M Y')) ?></p>
                        <?php endif; ?>
                        <p class="wm-links"><?= $wmLinks($profName) ?></p>
                    <?php else: ?>
                        <p class="idline u-margin-top-0">No username on the profile yet.<?= $appUser !== '' ? ' The one from the application is filled in below.' : '' ?></p>
                        <?php if ($appUser !== ''): ?><p class="wm-links"><?= $wmLinks($appUser) ?></p><?php endif; ?>
                    <?php endif; ?>

                    <?php if ($canProfile): ?>
                    <form method="POST" class="idform"><?= CSRF::getInputField() ?>
                        <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                        <input type="text" name="username" maxlength="255" autocomplete="off" required
                               value="<?= $h($profName !== '' ? $profName : $appUser) ?>" aria-label="Wikimedia username">
                        <button name="action" value="profile_save" class="btn-ghost">Save</button>
                        <button name="action" value="profile_save_verify" class="btn-ok"><?= $profVerified ? 'Save &amp; re-verify' : 'Save &amp; verify' ?></button>
                        <?php if ($profVerified): ?>
                            <button name="action" value="profile_unverify" class="btn-ghost" formnovalidate>Remove verification</button>
                        <?php endif; ?>
                    </form>
                    <p class="wm-sub u-margin-top-10px">Check the account on the links above before verifying. Changing to a different account clears verification.
                        This profile is shared across all of this person's memberships.</p>
                    <?php else: ?>
                        <p class="wm-sub u-margin-top-10px">You can view this profile, but only a reviewer or a coordinator of one of this person's chapters can change it.</p>
                    <?php endif; ?>
                <?php endif; ?>
            </div>

            <div class="mem-sec">
                <h4>Member ID</h4>
                <?php if ($mineIds): ?>
                    <p class="idline u-margin-top-0">Already holds, under <?= $h($app['email']) ?>:</p>
                    <ul class="idlist">
                    <?php foreach ($mine as $m): ?>
                        <li><code><?= $h($m['member_id']) ?></code> &middot; <?= $chapChip($m['chapter'], MemberModel::CHAPTER_NAMES[$m['chapter']] ?? $m['chapter']) ?>
                            <?= $h($m['status']) ?>, valid until <?= $h(ist_label($m['expires_at'], 'j M Y')) ?></li>
                    <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="idline u-margin-top-0">No membership is held under this email yet.</p>
                <?php endif; ?>

                <?php if ($statedId !== null): ?>
                    <p class="idline">Member ID given on this application: <code><?= $h($statedId) ?></code>
                        <?= isset($mineIds[$statedId]) ? '(matches their email)' : '(does not match any membership under this email)' ?></p>
                <?php endif; ?>

                <?php if (count($mineIds) > 1): ?>
                    <div class="idwarn"><strong>More than one Member ID.</strong> This person holds <?= count($mineIds) ?> different IDs
                        (<?= $h(implode(', ', array_keys($mineIds))) ?>). They are meant to have just one.</div>
                <?php endif; ?>

                <?php if ($outcome !== null): ?>
                    <?php if ($outcome['error']): ?>
                        <div class="idbad"><strong>Approval would fail:</strong> <?= $h($outcome['error']) ?></div>
                    <?php elseif ($outcome['id'] !== null): ?>
                        <p class="idline"><strong>On approval:</strong> keeps <code><?= $h($outcome['id']) ?></code>. No new ID is made.</p>
                    <?php else: ?>
                        <p class="idline"><strong>On approval:</strong> a new Member ID is generated.</p>
                    <?php endif; ?>
                    <?php
                    // A pure renewal (already holds this chapter) gets no invite; everyone else does.
                    $pureRenewal = MemberModel::isRenewal($app) && $chapterKey !== null && isset($held[strtolower((string) $app['email']) . '|' . $chapterKey]);
                    if (!$pureRenewal && !$outcome['error']): ?>
                        <p class="idline"><strong>WhatsApp:</strong> <?= MemberModel::whatsappLinkFor($chapterKey) !== null
                            ? 'the group invite for ' . $h($chapterLabel($app)) . ' will be included in the email.'
                            : 'no valid invite link is set for ' . $h($chapterLabel($app)) . ', so none will be sent.' ?></p>
                    <?php endif; ?>
                <?php endif; ?>
            </div>

            <?php if ($canLinkIds && $pMid !== ''): ?>
            <div class="mem-sec">
                <h4>Card</h4>
                <form method="POST" class="idform u-margin-top-0"><?= CSRF::getInputField() ?>
                    <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                    <input type="text" name="card_title" maxlength="120" autocomplete="off"
                           value="<?= $h($prof['card_title'] ?? '') ?>"
                           placeholder="Card title, e.g. Founder and Chair" aria-label="Card title">
                    <button name="action" value="profile_title" class="btn-ghost">Save title</button>
                </form>
                <p class="wm-sub">When set, the card shows this instead of the Member ID. Leave it empty to show the ID.</p>
                <?php if (!$struck): ?>
                    <p class="idline"><a class="btn-ok u-padding-8px-18px-font-size-13p5px" href="/admin/membership-card?id=<?= (int) $app['id'] ?>">Download card (PDF)</a></p>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </section>

        <?php /* ---- Advanced: reviewers and owners only ---- */ ?>
        <?php if ($showAdvanced): ?>
        <details class="sect rv-adv" id="advanced"<?= $advOpen ? ' open' : '' ?>>
            <summary>Advanced</summary>

            <?php if ($showLink): ?>
            <div class="adv-block">
                <h4>Change Member ID</h4>
                <?php if ($memberRow): ?>
                    <p class="idline u-margin-top-0">Current Member ID for this club: <code><?= $h($memberRow['member_id']) ?></code>.
                        To put this member on their DCW Generic Community ID instead, enter it below.</p>
                <?php elseif ($linkRow): ?>
                    <p class="idline u-margin-top-0">Linked to <code><?= $h($linkRow['member_id']) ?></code> by <?= $h(staff_name($linkRow['linked_by'])) ?>.
                        On approval this member keeps that ID and no new one is made.</p>
                <?php else: ?>
                    <p class="idline u-margin-top-0">If this person already holds a membership under this email, that ID is reused automatically.
                        If they used a different email, enter their DCW Generic Community Member ID here.</p>
                <?php endif; ?>

                <form method="POST" class="idform"><?= CSRF::getInputField() ?>
                    <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                    <input type="text" name="link_member_id" maxlength="<?= MemberModel::MEMBER_ID_DIGITS + 1 ?>" autocomplete="off"
                           placeholder="e.g. D48213977" value="<?= $h($linkRow['member_id'] ?? '') ?>" required>
                    <label class="chk"><input type="checkbox" name="link_confirm" value="1"> Link even if the email differs</label>
                    <?php if ($memberRow): ?>
                        <button name="action" value="relink_id" class="btn-ghost"
                                data-confirm="Change this member's ID? The email they already received shows the old one.">Change Member ID</button>
                    <?php else: ?>
                        <button name="action" value="link_id" class="btn-ghost"><?= $linkRow ? 'Update link' : 'Link Member ID' ?></button>
                        <?php if ($linkRow): ?><button name="action" value="unlink_id" class="btn-ghost" formnovalidate>Remove link</button><?php endif; ?>
                    <?php endif; ?>
                </form>
            </div>
            <?php endif; ?>

            <?php if ($showStrike): ?>
            <div class="adv-block" id="strike">
                <h4 class="danger">Strike off</h4>
                <?php if ($struck): ?>
                    <p class="idline u-margin-top-0">Currently struck off. Reinstating lifts it for all chapters; the old card stays dead.</p>
                    <form method="POST"><?= CSRF::getInputField() ?>
                        <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                        <div class="field u-margin-top-12px">
                            <label for="membersh-reason-2">Reason for reinstating (kept in the record)</label>
                            <textarea id="membersh-reason-2" name="reason" rows="3" required maxlength="2000"></textarea>
                        </div>
                        <button name="action" value="strike_reinstate" class="btn-ok"
                                data-confirm="Reinstate this member?">Reinstate</button>
                    </form>
                <?php else: ?>
                    <p class="idline u-margin-top-0">Covers every chapter under <code><?= $h($pMid) ?></code>. Ends their session,
                        retires their card, cancels reset links and blocks new approvals.</p>
                    <form method="POST"><?= CSRF::getInputField() ?>
                        <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                        <div class="field u-margin-top-12px">
                            <label for="membersh-reason-3">Reason (kept in the record, not emailed)</label>
                            <textarea id="membersh-reason-3" name="reason" rows="3" required maxlength="2000"></textarea>
                        </div>
                        <button name="action" value="strike" class="btn-bad"
                                data-confirm="Strike this member off? It applies to all their chapters and takes effect immediately.">Strike off</button>
                    </form>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </details>
        <?php endif; ?>

        <?php /* ---- History timeline ---- */ ?>
        <?php if ($hist): ?>
        <section class="sect">
            <h3>History</h3>
            <ol class="tl">
            <?php foreach ($hist as $e): ?>
                <li data-css="--c: <?= $h($histTone[$e['decision']] ?? '#1F7A74') ?>">
                    <b><?= $h($histName[$e['decision']] ?? ucfirst(str_replace('_', ' ', $e['decision']))) ?></b>
                    <span class="who"><?= $h(staff_name($e['decided_by'])) ?> &middot; <?= $h(ist_label((string) $e['decided_at'], 'j M Y, g:i a')) ?></span>
                    <?php if ($e['reason']): ?><div class="why"><?= nl2br($h($e['reason'])) ?></div><?php endif; ?>
                </li>
            <?php endforeach; ?>
            </ol>
        </section>
        <?php endif; ?>
    </aside>
    </div>

    <?php if ($open): ?>
    <?php /* Phones: Approve and Reject stay in reach at the bottom of the screen. */ ?>
    <div class="mbar" role="group" aria-label="Decision">
        <?php if (!$struck): ?>
        <form method="POST"><?= CSRF::getInputField() ?>
            <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
            <button name="action" value="approve" class="btn-ok">Approve</button>
        </form>
        <?php endif; ?>
        <button type="button" class="btn-bad" id="mbarReject">Reject</button>
    </div>
    <script nonce="<?= Csp::nonce() ?>">
    (function () {
        document.body.classList.add('has-mbar');
        var b = document.getElementById('mbarReject'), f = document.getElementById('rejectFold');
        if (!b || !f) return;
        b.addEventListener('click', function () {
            f.open = true;
            f.scrollIntoView({ behavior: 'smooth', block: 'center' });
            var t = f.querySelector('textarea'); if (t) t.focus({ preventScroll: true });
        });
    })();
    </script>
    <?php endif; ?>
