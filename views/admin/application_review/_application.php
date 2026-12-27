<?php
/**
 * Part of views/admin/application_review.php, moved out unchanged (#391): the screen for one application.
 * Required from there, so it shares that page's variables. Not a route of its own.
 */
    $form = $formModel->getFormById((int) $app['form_id']);
    $schema = $form['schema'] ?? [];
    $data = json_decode($app['form_data'] ?? '', true) ?: [];
    $open = in_array($app['status'], APP_OPEN, true);
    $lettersOn = $letterOn($app['form_id']); ?>
    <section class="sect">
        <div class="qhead">
            <h3><?= $h($app['applicant_name'] ?: $app['email']) ?></h3>
            <span class="pill <?= $tone($app['status']) ?>"><?= $h($label($app['status'])) ?></span>
        </div>
        <p class="qmeta">
            <?= $h($app['email']) ?> &middot;
            <?= $h($app['form_title'] ?: $app['form_type']) ?> &middot;
            <?= $h($app['tracking_id']) ?> &middot;
            Submitted <?= $h($app['created_at']) ?>
            <?php if (!empty($app['letter_sent_at'])): ?> &middot; Letter emailed <?= $h($app['letter_sent_at']) ?><?php endif; ?>
        </p>
        <dl class="answers">
        <?php foreach ($schema['fields'] ?? [] as $f):
            if (empty($f['name'])) continue;
            $v = $data[$f['name']] ?? ''; if (is_array($v)) $v = implode(', ', $v); ?>
            <dt><?= MiniWikiText::inline($h($f['label'] ?? $f['name'])) ?></dt>
            <dd><?= $v === '' ? '&mdash;' : (($f['type'] ?? '') === 'file' ? 'File uploaded: ' . $h($v) : $h($v)) ?></dd>
        <?php endforeach; ?>
        </dl>
        <p class="qmeta u-margin-top-16px"><a href="/admin/form_manager?id=<?= (int) $app['form_id'] ?>">Open in form manager</a>
            for internal notes and CSV export.</p>
    </section>

    <?php if ($open): ?>
    <section class="sect">
        <form method="POST"><?= CSRF::getInputField() ?>
            <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
            <?php if ($lettersOn): ?>
                <p class="qmeta u-margin-0-0-14px">Scholarship letters are on for this program. <strong>Accept</strong> emails the committee&rsquo;s award letter and <strong>Reject</strong> emails its decline letter, instead of the standard status email.</p>
            <?php else: ?>
            <div class="field">
                <label for="applicat-note">Note to include in the email to the applicant (optional)</label>
                <input id="applicat-note" type="text" name="note" class="u-width-100pct">
            </div>
            <?php endif; ?>
            <div class="actrow">
            <button name="action" value="approve" class="btn-ok"
                    data-confirm="Accept this application? <?= $lettersOn ? 'The award letter is emailed right now. ' : '' ?>It will be locked.">Accept</button>
            <?php if ($app['status'] !== 'Under Review'): ?>
                <button name="action" value="review" class="btn-ghost">Mark under review</button>
            <?php endif; ?>
            <button name="action" value="reject" class="btn-bad"
                    data-confirm="Reject this application? <?= $lettersOn ? 'The decline letter is emailed right now. ' : '' ?>It will be locked.">Reject</button>
            <button name="action" value="discard" class="btn-ghost"
                    data-confirm="Discard this application? The applicant will NOT be notified. You can restore it later.">Discard</button>
            </div>
        </form>
        <form method="POST" class="actform"><?= CSRF::getInputField() ?>
            <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
            <div class="field">
                <label for="applicat-message">Ask for more information (emails the applicant your message and a one-time link to edit and resubmit)</label>
                <textarea id="applicat-message" name="message" rows="3" placeholder="e.g. Please upload a clearer copy of your ID."></textarea>
            </div>
            <button name="action" value="info" class="btn-ghost">Send back for more information</button>
        </form>
    </section>
    <?php elseif ($app['status'] === 'Draft'): ?>
    <section class="sect">
        <p class="u-margin-0-0-12px">Waiting for the applicant to finish or update. It returns to the queue when they submit.</p>
        <form method="POST" class="actform u-margin-top-0-padding-top-0-border-top-0"><?= CSRF::getInputField() ?>
            <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
            <?php $lastAsk = $model->lastInfoMessage((int) $app['id']); ?>
            <div class="field">
                <label for="applicat-message-2"><?= $lastAsk !== null ? 'Add a note (optional). The original request is included automatically.' : 'Note to include in the email (optional)' ?></label>
                <input id="applicat-message-2" type="text" name="message" class="u-width-100pct">
            </div>
            <?php if ($lastAsk !== null): ?>
                <p class="qmeta u-margin-0-0-4px">The email will also say what was asked earlier:</p>
                <div class="hist-quote"><?= nl2br($h($lastAsk)) ?></div>
            <?php endif; ?>
            <button name="action" value="resend" class="btn-ghost"
                    data-confirm="Email this applicant a new link to their application?">Email a new link</button>
        </form>
    </section>
    <?php elseif ($app['status'] === 'Discarded'): ?>
    <section class="sect">
        <p class="u-margin-0-0-12px">Discarded. The applicant was not notified, and this application is hidden from the queue.</p>
        <form method="POST"><?= CSRF::getInputField() ?>
            <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
            <button name="action" value="restore" class="btn-ghost">Restore to queue</button>
        </form>
    </section>
    <?php else: ?>
        <div class="empty-note">This application has been decided and is locked.</div>
        <?php if (isset($swagForms[(int) $app['form_id']]) && $app['status'] === 'Accepted'): ?>
        <section class="sect">
            <div class="qhead"><h3>Dispatch</h3></div>
            <p class="qmeta">Record how the swag was sent. Choose a courier and its consignment (AWB) number, or &ldquo;Delivered by hand&rdquo; when it was handed over in person (no AWB needed). The status changes to Dispatched.</p>
            <form method="POST" class="actform" id="dispatchForm"><?= CSRF::getInputField() ?>
                <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                <div class="field"><label for="dm">How was it sent?</label>
                    <select id="dm" name="method">
                        <option value="courier">By courier</option>
                        <option value="hand">Delivered by hand</option>
                    </select></div>
                <div class="field" data-courier-only><label for="dc">Courier</label>
                    <select id="dc" name="courier">
                        <option value="">-- Choose a courier --</option>
                        <?php foreach (ApplicationModel::COURIERS as $c): ?>
                            <option value="<?= $h($c) ?>"><?= $h($c) ?></option>
                        <?php endforeach; ?>
                    </select></div>
                <div class="field" data-courier-only><label for="dawb">Consignment (AWB) number</label>
                    <input type="text" id="dawb" name="awb" maxlength="80" class="u-width-100pct"></div>
                <div class="field" data-courier-only><label for="dtu">Tracking link (optional, must start with https://)</label>
                    <input type="text" id="dtu" name="tracking_url" maxlength="500" placeholder="https://" class="u-width-100pct"></div>
                <button name="action" value="dispatch" class="btn-ok"
                        data-confirm="Mark this application as dispatched?">Mark as dispatched</button>
            </form>
            <script nonce="<?= Csp::nonce() ?>">
            (function () {
                var m = document.getElementById('dm');
                var awb = document.getElementById('dawb');
                var courier = document.getElementById('dc');
                function sync() {
                    var hand = m.value === 'hand';
                    document.querySelectorAll('#dispatchForm [data-courier-only]').forEach(function (e) { e.hidden = hand; });
                    awb.required = !hand;
                    courier.required = !hand;
                }
                m.addEventListener('change', sync);
                sync();
            })();
            </script>
        </section>
        <?php elseif ($app['status'] === 'Dispatched'):
            $dsp = $model->dispatchFor((int) $app['id']); ?>
        <div class="empty-note">This swag has been dispatched.</div>
        <?php if ($dsp): ?>
        <section class="sect">
            <div class="qhead"><h3>Dispatch details</h3></div>
            <?php if (ApplicationModel::isHandDelivery($dsp)): ?>
                <p class="qmeta">Delivered by hand. No courier or consignment number.</p>
            <?php else: ?>
                <dl class="answers">
                    <dt>Courier</dt><dd><?= $h($dsp['courier']) ?></dd>
                    <dt>Consignment (AWB) number</dt><dd><?= (string) ($dsp['awb'] ?? '') === '' ? '&mdash;' : $h($dsp['awb']) ?></dd>
                    <?php if (!empty($dsp['tracking_url'])): ?>
                        <dt>Tracking link</dt><dd><a href="<?= $h($dsp['tracking_url']) ?>" target="_blank" rel="noopener noreferrer"><?= $h($dsp['tracking_url']) ?></a></dd>
                    <?php endif; ?>
                </dl>
            <?php endif; ?>
            <?php if (!empty($dsp['dispatched_at'])): ?><p class="qmeta u-margin-top-12px">Dispatched <?= $h($dsp['dispatched_at']) ?> (UTC)<?= !empty($dsp['dispatched_by']) ? ' by ' . $h($dsp['dispatched_by']) : '' ?></p><?php endif; ?>
        </section>
        <?php endif; ?>
        <?php endif; ?>
        <?php if ($lettersOn && !empty($app['letter_failed']) && in_array($app['status'], ['Accepted', 'Rejected'], true)): ?>
        <section class="sect">
            <p class="u-margin-0-0-12px"><strong>The <?= $app['status'] === 'Accepted' ? 'award' : 'decline' ?> letter has not been sent.</strong> The decision is saved.</p>
            <form method="POST"><?= CSRF::getInputField() ?>
                <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                <button name="action" value="resend_letter" class="btn-ghost">Send letter again</button>
            </form>
        </section>
        <?php endif; ?>

        <?php
        // Award confirmation: what the awardee answered, a button to email their link again, and a way to record
        // a decline that arrived by email or phone.
        $cState = $confState($app);
        $cRow = $confFor((int) $app['id']);
        if ($app['status'] === 'Accepted' && ($cState !== 'none' || $confOn($app['form_id']))):
            $cBlob = AwardConfirmationModel::decrypt($cRow['answers_enc'] ?? ''); ?>
        <section class="sect">
            <div class="qhead">
                <h3>Award confirmation</h3>
                <?php if ($cState !== 'none'): ?><span class="pill <?= $confTone[$cState] ?>"><?= $h($confLabel[$cState]) ?></span><?php endif; ?>
            </div>
            <p class="qmeta">
                <?php if ($cState === 'confirmed' || $cState === 'declined'): ?>
                    <?= $cState === 'confirmed' ? 'Confirmed' : 'Declined' ?> on <?= $h(ist_label($cRow['responded_at'] ?? null)) ?>
                <?php elseif ($cState === 'overdue'): ?>
                    No answer, and the deadline (<?= $h(ist_label($confSettings[(int) $app['form_id']]['deadline_at'] ?? null)) ?>) has passed. Nothing has been changed: the place is yours to keep or offer to someone else.
                <?php elseif ($cState === 'awaiting'): ?>
                    Waiting for an answer. Deadline <?= $h(ist_label($confSettings[(int) $app['form_id']]['deadline_at'] ?? null)) ?>.
                <?php else: ?>
                    This awardee has not been sent a confirmation link yet.
                <?php endif; ?>
                <?php if (!empty($cRow['reminder_count'])): ?> &middot; Link emailed <?= (int) $cRow['reminder_count'] ?> time<?= (int) $cRow['reminder_count'] === 1 ? '' : 's' ?> as a reminder<?php endif; ?>
            </p>
            <?php if ($cBlob['answers']): ?>
                <dl class="answers">
                <?php foreach ($cBlob['answers'] as $a): ?>
                    <dt><?= $h($a['label'] ?? '') ?></dt>
                    <dd><?= (string) ($a['value'] ?? '') === '' ? '&mdash;' : $h($a['value']) ?></dd>
                <?php endforeach; ?>
                </dl>
            <?php endif; ?>
            <?php if ($cBlob['reason'] !== ''): ?>
                <dl class="answers"><dt>Reason given for declining</dt><dd><?= $h($cBlob['reason']) ?></dd></dl>
            <?php endif; ?>
            <?php if ($confOn($app['form_id']) && !in_array($cState, ['confirmed', 'declined'], true)): ?>
                <form method="POST" class="u-margin-top-16px"><?= CSRF::getInputField() ?>
                    <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                    <button name="action" value="remind_confirm" class="btn-ghost"
                            data-confirm="Email this awardee their confirmation link?"><?= $cState === 'none' ? 'Send confirmation link' : 'Send reminder' ?></button>
                </form>
            <?php endif; ?>
            <?php if ($confOn($app['form_id']) && $cState !== 'declined'): ?>
                <form method="POST" class="actform"><?= CSRF::getInputField() ?>
                    <input type="hidden" name="id" value="<?= (int) $app['id'] ?>">
                    <div class="field">
                        <label for="applicat-reason">Declined by email or phone? Record it here (reason optional, nothing is emailed)</label>
                        <input id="applicat-reason" type="text" name="reason" class="u-width-100pct">
                    </div>
                    <button name="action" value="mark_declined" class="btn-bad"
                            data-confirm="Mark this awardee as declined? Nothing is emailed and no place is released automatically. If they had confirmed, their travel and stay answers are removed.">Mark as declined</button>
                </form>
            <?php endif; ?>
        </section>
        <?php endif; ?>
    <?php endif; ?>

    <?php
    // ---- History: every decision on this application, newest first. Shown for every status, locked ones too.
    $hist = $model->history((int) $app['id']);
    $histTone = ['approved' => '#357A4C', 'rejected' => '#D4452B', 'info_requested' => '#b45309', 'under_review' => '#6d28d9',
                 'link_resent' => '#106b9a', 'discarded' => '#64748b', 'restored' => '#1F7A74'];
    $histName = ['approved' => 'Accepted', 'rejected' => 'Rejected', 'info_requested' => 'Asked for more information',
                 'under_review' => 'Marked under review', 'link_resent' => 'New link emailed', 'discarded' => 'Discarded',
                 'restored' => 'Restored to the queue'];
    if ($hist): ?>
    <section class="sect">
        <h3>History</h3>
        <ol class="tl">
        <?php foreach ($hist as $item): ?>
            <li data-css="--c: <?= $h($histTone[$item['decision']] ?? '#1F7A74') ?>">
                <b><?= $h($histName[$item['decision']] ?? ucfirst(str_replace('_', ' ', $item['decision']))) ?></b>
                <span class="who"><?= $h(staff_name($item['decided_by'])) ?> &middot; <?= $h(ist_label((string) $item['decided_at'])) ?></span>
                <?php if ($item['reason']): ?><div class="why"><?= nl2br($h($item['reason'])) ?></div><?php endif; ?>
            </li>
        <?php endforeach; ?>
        </ol>
    </section>
    <?php endif; ?>
