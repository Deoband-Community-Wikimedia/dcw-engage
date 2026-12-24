<?php /* The "award" tab. Part of views/admin/goodies.php, moved out unchanged. */ ?>
    <?php
    $awardMode = $bulk !== null ? 'many' : 'one';
    $bkType = $bulk['type'] ?? 0;
    // The reviewer's own Member IDs as a lookup, for the "waiting for a second reviewer" list.
    $ownSet = array_fill_keys(array_map(fn($m) => strtoupper(trim((string) $m)), $ownIds), true);
    ?>

    <datalist id="gd-members">
        <?php foreach ($directory as $mid => $m): ?>
            <option value="<?= htmlspecialchars($mid) ?>"><?= htmlspecialchars($m['name'] . ($m['username'] !== '' ? ' · ' . $m['username'] : '')) ?></option>
        <?php endforeach; ?>
    </datalist>

    <?php if ($bulkResult): $br = $bulkResult; $n = (int) $br['awarded']; $pn = (int) $br['pending']; ?>
        <section class="bk-win" role="status" aria-live="polite" id="bk-win" data-celebrate="<?= $n > 0 ? 1 : 0 ?>">
            <?php if ($n > 0): ?>
                <h3>🎉 <?= $n ?> <?= $n === 1 ? 'person just got' : 'people just got' ?> +<?= (int) $br['each'] ?></h3>
                <p><?= gd_h($br['activity']) ?> · <?= number_format($n * (int) $br['each']) ?> points added to balances.</p>
            <?php else: ?>
                <h3>⏳ Saved, waiting for a second reviewer</h3>
                <p><?= gd_h($br['activity']) ?> · +<?= (int) $br['each'] ?> each.</p>
            <?php endif; ?>
            <?php if ($pn > 0): ?><p>⏳ <?= $pn ?> <?= $pn === 1 ? 'award is' : 'awards are' ?> <?= (int) $br['each'] ?> points each, so a different reviewer must approve <?= $pn === 1 ? 'it' : 'them' ?> before <?= $pn === 1 ? 'it counts' : 'they count' ?>.</p><?php endif; ?>
            <?php if ((int) $br['skipped'] > 0): ?><p><?= (int) $br['skipped'] ?> <?= (int) $br['skipped'] === 1 ? 'person was' : 'people were' ?> not added (already had it, struck off since the preview, or already saved).</p><?php endif; ?>
            <?php if ($br['ok'] || $br['pend'] || $br['skip']): ?>
                <details>
                    <summary>Who got what</summary>
                    <?php if ($br['ok']): ?><p><strong>+<?= (int) $br['each'] ?> now:</strong> <?= gd_h(implode(', ', $br['ok'])) ?></p><?php endif; ?>
                    <?php if ($br['pend']): ?><p><strong>Waiting for approval:</strong> <?= gd_h(implode(', ', $br['pend'])) ?></p><?php endif; ?>
                    <?php if ($br['skip']): ?><p><strong>Not added:</strong> <?= gd_h(implode(', ', $br['skip'])) ?></p><?php endif; ?>
                </details>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <section class="gd-card">
        <h3>Award points</h3>
        <div class="gd-modes" role="group" aria-label="Who to award">
            <button type="button" class="ac-pill<?= $awardMode === 'one' ? ' on' : '' ?>" data-mode="one">One person</button>
            <button type="button" class="ac-pill<?= $awardMode === 'many' ? ' on' : '' ?>" data-mode="many">Several people</button>
        </div>

        <!-- One person: awarded straight away -->
        <div data-pane="one"<?= $awardMode === 'one' ? '' : ' hidden' ?>>
            <form method="POST" action="/admin/goodies?tab=award" class="gd-form" data-once>
                <?= CSRF::getInputField() ?>
                <input type="hidden" name="do" value="award">
                <label>Member<small>Name, Wikimedia username or Member ID</small><input type="text" name="member_id" list="gd-members" required maxlength="190" autocomplete="off"></label>
                <label>Evidence link<small>A diff or page. Needed for some activities.</small><input type="url" name="evidence_url" maxlength="500" placeholder="https://"></label>
                <label>Note<small>Optional</small><input type="text" name="note" maxlength="500"></label>
                <div class="wide"><span class="bk-lab">Activity</span><?php $gdTiles($types, 'one', 0); ?></div>
                <div class="wide"><button type="submit" class="gd-btn">Award</button></div>
            </form>
        </div>

        <!-- Several people: pick, preview, confirm -->
        <div data-pane="many"<?= $awardMode === 'many' ? '' : ' hidden' ?>>
            <form method="POST" action="/admin/goodies?tab=award" class="gd-form" id="bk-form" data-once>
                <?= CSRF::getInputField() ?>
                <input type="hidden" name="do" value="bulk_preview">
                <div class="wide">
                    <label for="bk-input" class="bk-lab u-display-block">Who <small class="u-display-inline-font-weight-4-6513b9">Type a name, username or Member ID, then press Enter. Each person becomes a chip.</small></label>
                    <div class="bk-chips" id="bk-chips"><input type="text" id="bk-input" list="gd-members" autocomplete="off" maxlength="190" placeholder="Add a member…"></div>
                </div>
                <label class="wide">Or paste a list<small>One per line: a name, username or Member ID. For a different link per person, add it after the name: <code>Asha Rao, https://en.wikipedia.org/wiki/Special:Diff/123</code></small>
                    <textarea name="paste" id="bk-paste" rows="4" placeholder="Asha Rao&#10;A48213977&#10;SomeUsername, https://…"><?= $bulk ? gd_h($bulk['lines']) : '' ?></textarea></label>
                <div class="wide"><span class="bk-lab">Activity</span><?php $gdTiles($types, 'many', (int) $bkType); ?></div>
                <label>Shared evidence link<small>For example the event page. Used for anyone without their own link.</small><input type="url" name="shared_evidence" maxlength="500" placeholder="https://" value="<?= $bulk ? gd_h($bulk['evidence']) : '' ?>"></label>
                <label>Shared note<small>Optional. Saved with every award.</small><input type="text" name="note" maxlength="500" value="<?= $bulk ? gd_h($bulk['note']) : '' ?>"></label>
                <div class="wide bk-foot">
                    <span class="bk-live" id="bk-live" aria-live="polite">0 people · pick an activity</span>
                    <button type="submit" class="gd-btn">Preview</button>
                </div>
            </form>

            <?php if ($bulk !== null): $pl = $bulk['plan']; ?>
                <div class="bk-preview" id="bk-preview">
                    <h3>Preview: nothing is saved yet</h3>
                    <?php if (!empty($pl['error'])): ?>
                        <div class="alert error u-margin-top-10px"><?= gd_h($pl['error']) ?></div>
                    <?php else:
                        $readyOthers = array_values(array_filter($pl['ready'], fn($r) => empty($r['self'])));
                        $readySelf   = array_values(array_filter($pl['ready'], fn($r) => !empty($r['self'])));
                        $nReady = count($pl['ready']);
                        $each = (int) $pl['points'];
                    ?>
                        <p class="gd-note"><?= gd_h($pl['type']['name']) ?> · <?= $each ?> points each</p>

                        <?php
                        gd_group('Ready to award', 150, array_map(function ($r) use ($bulk) {
                            $li = gd_h($r['name']) . ' <small class="u-color-var-muted">' . gd_h($r['member_id']) . '</small>';
                            if ($r['evidence'] !== '' && $r['evidence'] !== $bulk['evidence']) $li .= ' · <a href="' . gd_h($r['evidence']) . '" target="_blank" rel="noopener noreferrer">link</a>';
                            return $li;
                        }, $readyOthers));
                        if (!$readyOthers && !$readySelf) echo '<div class="bk-group u-h-150"><h4>Ready to award <span>0</span></h4><p class="gd-note u-margin-0-0-8px">Nobody can be awarded yet. Fix the groups below and preview again.</p></div>';

                        if ($isOwner) {
                            gd_group('Your own ID', 275, array_map(fn($r) => gd_h($r['name']) . ' <small class="u-color-var-muted">' . gd_h($r['member_id']) . '</small>', $readySelf),
                                'As an owner you can award yourself. These are awarded with everyone else and logged as goodies.award_self.');
                        } else {
                            gd_group('Your own ID (skipped)', 275, array_map('gd_h', $pl['own']),
                                'You cannot award points to yourself. Ask another reviewer or an owner.');
                        }
                        gd_group('Ambiguous', 48, array_map(fn($a) => '<strong>' . gd_h($a['typed']) . '</strong>: ' . gd_h($a['error']), $pl['ambiguous']),
                            'Shared or partial names. Use the Member ID of the right person and preview again.');
                        gd_group('Not found', 355, array_map('gd_h', $pl['notfound']), 'Try the full name, the verified Wikimedia username or the Member ID.');
                        gd_group('Needs an evidence link', 28, array_map(fn($i) => '<strong>' . gd_h($i['name']) . '</strong>: ' . gd_h($i['error']), $pl['invalid']));
                        gd_group('Struck off (skipped)', 0, array_map('gd_h', $pl['struck']));
                        gd_group('Already has it (once per member)', 215, array_map('gd_h', $pl['already']));
                        ?>
                        <?php if ($pl['dupes'] > 0): ?><p class="gd-note"><?= (int) $pl['dupes'] ?> repeated entr<?= $pl['dupes'] === 1 ? 'y was' : 'ies were' ?> ignored.</p><?php endif; ?>

                        <form method="POST" action="/admin/goodies?tab=award" class="bk-confirm" data-once>
                            <?= CSRF::getInputField() ?>
                            <input type="hidden" name="do" value="bulk_confirm">
                            <input type="hidden" name="token" value="<?= gd_h($bulk['token']) ?>">
                            <input type="hidden" name="activity_type_id" value="<?= (int) $bulk['type'] ?>">
                            <input type="hidden" name="note" value="<?= gd_h($bulk['note']) ?>">
                            <input type="hidden" name="shared_evidence" value="<?= gd_h($bulk['evidence']) ?>">
                            <textarea name="lines" hidden><?= gd_h($bulk['lines']) ?></textarea>
                            <div class="bk-sum">
                                <?= $nReady ?> <?= $nReady === 1 ? 'person' : 'people' ?> × <?= $each ?> pts = <?= number_format($nReady * $each) ?> pts
                                <small>
                                    <?php if ($pl['needs_second']): ?>Each award is <?= PointsModel::SECOND_APPROVAL_AT ?> points or more, so a different reviewer must approve each one before it counts.
                                    <?php elseif ($isOwner): ?>Owner awards are approved straight away.
                                    <?php else: ?>Approved straight away.<?php endif; ?>
                                </small>
                            </div>
                            <button type="submit" class="gd-btn"<?= $nReady ? '' : ' disabled' ?>>Confirm and award</button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($isOwner): ?>
            <p class="gd-note u-margin-14px-0-0">As an owner, the points you award are approved straight away, with no second review. Awards to your own Member ID are marked <code>goodies.award_self</code> in the audit log.</p>
        <?php else: ?>
            <p class="gd-note u-margin-14px-0-0">Awards of <?= (int) PointsModel::SECOND_APPROVAL_AT ?> points or more need approval from a different reviewer or an owner before they count.</p>
        <?php endif; ?>
    </section>

    <section class="gd-card">
        <h3>Conversation Hour</h3>
        <p class="gd-note">Points for attendance logged in <a href="/admin/community-records">Community records</a>. Members logged present earn the attend points; each host earns the host points instead (fewer if under the minimum attendance). Award now can be run again later: it only adds people logged since.</p>
        <?php if ($chError !== ''): ?>
            <div class="gd-empty"><?= htmlspecialchars($chError) ?></div>
        <?php elseif (!$chRows): ?>
            <div class="gd-empty">No sessions logged yet.</div>
        <?php else: foreach ($chRows as $row):
            $sess = $row['session']; $p = $row['plan']; $sid = (int) $sess['id'];
            $todo = count($p['award']); $done = (int) $p['done']; $total = $done + $todo;
            $pct = $total > 0 ? (int) round($done * 100 / $total) : 0;
            $caughtUp = $total > 0 && $todo === 0;
            $stack = array_slice($p['award'], 0, 5);
            $sessTitle = (string) $sess['title'];
            $sessDate = date('j M Y', strtotime((string) $sess['held_on']));
        ?>
            <div class="gd-row ch-row">
                <div class="ch-ring" data-css="--p:<?= $pct ?>;--h:<?= $caughtUp ? 150 : 205 ?>" role="img" aria-label="<?= $done ?> of <?= $total ?> awarded"><span><?= $total ? $done . '/' . $total . ($caughtUp ? ' ✓' : '') : '–' ?></span></div>
                <div class="ch-main">
                    <div class="ch-top">
                        <strong><?= htmlspecialchars($sessTitle) ?> · <?= htmlspecialchars($sessDate) ?></strong>
                        <?php if ($caughtUp): ?><span class="ch-done">All caught up ✨</span><?php endif; ?>
                        <?php if ($stack): ?>
                            <span class="av-stack" aria-label="<?= $todo ?> still to award">
                                <?php foreach ($stack as $a): $nm = $directory[$a['member_id']]['name'] ?? $a['member_id']; ?>
                                    <span class="av" data-css="--h:<?= abs(crc32((string) $a['member_id'])) % 360 ?>" title="<?= htmlspecialchars($nm) ?>"><?= htmlspecialchars(gd_initials($nm)) ?></span>
                                <?php endforeach; ?>
                                <?php if ($todo > count($stack)): ?><span class="av more">+<?= $todo - count($stack) ?></span><?php endif; ?>
                            </span>
                        <?php endif; ?>
                    </div>
                    <p><?= (int) $p['present'] ?> present · <?= $done ?> awarded · <strong><?= $todo ?> to award</strong>
                        <?php if ($p['hosts'] && $p['host_points']): ?> · host <?= (int) $p['host_points'] ?> pts<?php endif; ?></p>
                    <?php if ($p['missing']): ?><p class="gd-warn">Switched off or missing activity: <?= htmlspecialchars(implode(', ', $p['missing'])) ?>. Nothing is awarded for it.</p><?php endif; ?>
                    <?php if ($p['own']): ?><p class="gd-warn">Your own award (<?= htmlspecialchars(implode(', ', $p['own'])) ?>) is left for another reviewer.</p><?php endif; ?>
                    <?php if ($p['struck']): ?><p class="gd-warn">Struck off, not awarded: <?= htmlspecialchars(implode(', ', $p['struck'])) ?></p><?php endif; ?>
                    <?php if ($p['unresolved']): ?><p class="gd-warn">Not matched to a member (no Member ID or verified username): <?= htmlspecialchars(implode(', ', $p['unresolved'])) ?></p><?php endif; ?>
                    <?php if ($p['gone']): ?><p class="gd-warn">Awarded, but no longer logged present: <?= htmlspecialchars(implode(', ', $p['gone'])) ?>. If that was a mistake, take the points back below.</p><?php endif; ?>
                    <div class="gd-hosts">
                        <span class="u-font-size-13px-color-var-muted">Hosts:</span>
                        <?php foreach ($p['hosts'] as $h): ?>
                            <form method="POST" action="/admin/goodies?tab=award" class="gd-chip"><?= CSRF::getInputField() ?>
                                <input type="hidden" name="do" value="ch_host_remove"><input type="hidden" name="session_id" value="<?= $sid ?>"><input type="hidden" name="member_id" value="<?= htmlspecialchars($h) ?>">
                                <?= htmlspecialchars($h) ?><button type="submit" aria-label="Remove host <?= htmlspecialchars($h) ?>" title="Remove host">×</button>
                            </form>
                        <?php endforeach; ?>
                        <form method="POST" action="/admin/goodies?tab=award" class="gd-inline"><?= CSRF::getInputField() ?>
                            <input type="hidden" name="do" value="ch_host_add"><input type="hidden" name="session_id" value="<?= $sid ?>">
                            <input type="text" name="member_id" list="gd-members" required maxlength="190" placeholder="Host: name or ID" aria-label="Host for <?= htmlspecialchars($sessTitle) ?>: name, Wikimedia username or Member ID" autocomplete="off">
                            <button type="submit" class="gd-btn line">Add host</button>
                        </form>
                    </div>
                    <?php if ($chAttendId): ?>
                        <details class="gd-extra">
                            <summary>Add other attendees</summary>
                            <p class="gd-note u-margin-6px-0-0">For people who attended but were not logged. You will see a preview before anything is saved.</p>
                            <form method="POST" action="/admin/goodies?tab=award"><?= CSRF::getInputField() ?>
                                <input type="hidden" name="do" value="bulk_preview">
                                <input type="hidden" name="activity_type_id" value="<?= $chAttendId ?>">
                                <input type="hidden" name="note" value="<?= htmlspecialchars('Conversation Hour: ' . $sessTitle . ', ' . $sessDate) ?>">
                                <textarea name="paste" required placeholder="One per line: name, username or Member ID" aria-label="Other attendees of <?= htmlspecialchars($sessTitle) ?>"></textarea>
                                <button type="submit" class="gd-btn line">Preview</button>
                            </form>
                        </details>
                    <?php endif; ?>
                </div>
                <div class="ch-act">
                    <form method="POST" action="/admin/goodies?tab=award" data-once><?= CSRF::getInputField() ?>
                        <input type="hidden" name="do" value="ch_award"><input type="hidden" name="session_id" value="<?= $sid ?>">
                        <button type="submit" class="gd-btn"<?= $todo ? '' : ' disabled' ?>>Award now<?= $todo ? ' (' . $todo . ')' : '' ?></button>
                    </form>
                </div>
            </div>
        <?php endforeach; endif; ?>
    </section>

    <section class="gd-card">
        <h3>Waiting for a second reviewer (<?= count($awaiting) ?>)</h3>
        <?php if ($awaiting): ?>
            <?php if ($isOwner): ?>
                <p class="gd-note">As an owner you can approve any of these, including awards you created or awards made to your own Member ID. Those approvals are marked in the audit log so they stay easy to review.</p>
            <?php else: ?>
                <p class="gd-note">A different reviewer or an owner must approve each award. You cannot approve awards you created or awards made to your own Member ID.</p>
            <?php endif; ?>
        <?php endif; ?>
        <?php if (!$awaiting): ?>
            <div class="gd-empty">Nothing is waiting.</div>
        <?php else: ?>
            <form method="POST" action="/admin/goodies?tab=award" id="bulk-wait"><?= CSRF::getInputField() ?></form>
            <div class="gd-wait-bar">
                <label><input type="checkbox" id="wait-all"> Select all</label>
                <button type="submit" form="bulk-wait" name="do" value="bulk_approve" class="gd-btn">Approve selected</button>
                <button type="submit" form="bulk-wait" name="do" value="bulk_reject" class="gd-btn red"
                        data-confirm="Reject the selected awards?">Reject selected</button>
            </div>
            <?php foreach ($awaiting as $a):
                $mine = strcasecmp((string) $a['first_reviewer_email'], $actor) === 0;      // I created it
                $toMe = isset($ownSet[strtoupper((string) $a['member_id'])]);               // it is for one of my Member IDs
                $blocked = !$isOwner && ($mine || $toMe);                                   // owners are never blocked
                $blockWhy = $toMe ? 'You cannot approve points awarded to yourself' : 'A different reviewer must approve this';
            ?>
                <div class="gd-row">
                    <div>
                        <strong><label class="gd-tick"><input type="checkbox" class="wait-pick" form="bulk-wait" name="award_ids[]" value="<?= (int) $a['id'] ?>" aria-label="Select award <?= (int) $a['id'] ?>"></label><?= htmlspecialchars($a['activity_name']) ?> · <?= (int) $a['points'] ?> pts · <?= htmlspecialchars((string) $a['member_id']) ?></strong>
                        <?php if ($mine || $toMe): ?>
                            <span class="gd-tags">
                                <?php if ($mine): ?><span class="ac-tag warn">Created by you</span><?php endif; ?>
                                <?php if ($toMe): ?><span class="ac-tag warn">For your Member ID</span><?php endif; ?>
                            </span>
                        <?php endif; ?>
                        <p>Created by <?= htmlspecialchars((string) $a['first_reviewer_email']) ?> on <?= htmlspecialchars($when($a['created_at'])) ?>
                            <?php if (!empty($a['evidence_url'])): ?> · <a href="<?= htmlspecialchars((string) $a['evidence_url']) ?>" target="_blank" rel="noopener noreferrer">evidence</a><?php endif; ?>
                            <?php if (!empty($a['note'])): ?> · <?= htmlspecialchars((string) $a['note']) ?><?php endif; ?></p>
                    </div>
                    <div>
                        <form method="POST" action="/admin/goodies?tab=award"><?= CSRF::getInputField() ?>
                            <input type="hidden" name="do" value="approve"><input type="hidden" name="award_id" value="<?= (int) $a['id'] ?>">
                            <button type="submit" class="gd-btn"<?= $blocked ? ' disabled title="' . htmlspecialchars($blockWhy) . '"' : '' ?>>Approve</button>
                        </form>
                        <form method="POST" action="/admin/goodies?tab=award"><?= CSRF::getInputField() ?>
                            <input type="hidden" name="do" value="reject"><input type="hidden" name="award_id" value="<?= (int) $a['id'] ?>">
                            <button type="submit" class="gd-btn red">Reject</button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </section>

    <section class="gd-card">
        <h3>Take points back</h3>
        <p class="gd-note">For a bad award or a code-of-conduct breach. This adds a negative entry to the member’s history; the original award stays on record. A balance can go below zero if the points were already spent.</p>
        <form method="POST" action="/admin/goodies?tab=award" class="gd-form">
            <?= CSRF::getInputField() ?>
            <input type="hidden" name="do" value="reverse">
            <label>Member<small>Name, Wikimedia username or Member ID</small><input type="text" name="member_id" list="gd-members" required maxlength="190" autocomplete="off"></label>
            <label>Points to take back<small>A positive number</small><input type="number" name="points" min="1" max="100000" required></label>
            <label class="wide">Reason<small>Shown to the member</small><input type="text" name="reason" required maxlength="230"></label>
            <div><button type="submit" class="gd-btn red">Take back</button></div>
        </form>
    </section>

    <script nonce="<?= Csp::nonce() ?>">
    (function () {
        var DIR = <?= json_encode(array_map(fn($m) => $m['name'], $directory), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_FORCE_OBJECT) ?>;
        var MAX = <?= (int) PointsModel::BULK_MAX ?>;
        var SECOND = <?= (int) PointsModel::SECOND_APPROVAL_AT ?>;

        // One person / Several people
        var modeBtns = [].slice.call(document.querySelectorAll('[data-mode]'));
        var panes = [].slice.call(document.querySelectorAll('[data-pane]'));
        modeBtns.forEach(function (b) {
            b.addEventListener('click', function () {
                modeBtns.forEach(function (x) { x.classList.toggle('on', x === b); });
                panes.forEach(function (p) { p.hidden = p.dataset.pane !== b.dataset.mode; });
            });
        });

        // Chips + live counter
        var form = document.getElementById('bk-form');
        if (form) {
            var box = document.getElementById('bk-chips'), inp = document.getElementById('bk-input'),
                paste = document.getElementById('bk-paste'), live = document.getElementById('bk-live');
            var chips = [];
            var norm = function (v) { return v.replace(/\s+/g, ' ').trim(); };
            var label = function (v) { var id = v.toUpperCase(); return DIR[id] ? DIR[id] + ' (' + id + ')' : v; };
            function draw() {
                [].slice.call(box.querySelectorAll('.bk-chip')).forEach(function (c) { c.remove(); });
                chips.forEach(function (v, i) {
                    var s = document.createElement('span'); s.className = 'bk-chip';
                    s.appendChild(document.createTextNode(label(v)));
                    var h = document.createElement('input'); h.type = 'hidden'; h.name = 'chips[]'; h.value = v; s.appendChild(h);
                    var x = document.createElement('button'); x.type = 'button'; x.textContent = '×'; x.title = 'Remove'; x.setAttribute('aria-label', 'Remove ' + label(v));
                    x.addEventListener('click', function () { chips.splice(i, 1); draw(); inp.focus(); });
                    s.appendChild(x); box.insertBefore(s, inp);
                });
                count();
            }
            function add(v) {
                v = norm(v); if (!v) return;
                if (DIR[v.toUpperCase()]) v = v.toUpperCase();
                if (chips.some(function (c) { return c.toLowerCase() === v.toLowerCase(); })) return;
                chips.push(v); draw();
            }
            function count() {
                var lines = paste.value.split(/\n/).filter(function (s) { return s.trim() !== ''; }).length;
                var n = chips.length + lines;
                var sel = form.querySelector('input[name=activity_type_id]:checked');
                var txt = n + (n === 1 ? ' person' : ' people');
                live.className = 'bk-live';
                if (sel) {
                    txt += ' · +' + (n * parseInt(sel.dataset.points, 10)).toLocaleString() + ' points';
                    if (sel.dataset.second === '1' && n > 0) txt += ' · each needs a second reviewer';
                    if (n > 0) live.classList.add('hot');
                } else { txt += ' · pick an activity'; }
                if (n > MAX) { txt = n + ' people is over the limit of ' + MAX; live.className = 'bk-live bad'; }
                live.textContent = txt;
            }
            inp.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' || e.key === ',') { e.preventDefault(); add(inp.value); inp.value = ''; }
                else if (e.key === 'Backspace' && inp.value === '' && chips.length) { chips.pop(); draw(); }
            });
            inp.addEventListener('input', function (e) {
                // A pick from the type-ahead list arrives as an input event that is not typing.
                var picked = !e.inputType || e.inputType === 'insertReplacementText';
                if (picked && DIR[inp.value.trim().toUpperCase()]) { add(inp.value); inp.value = ''; }
            });
            inp.addEventListener('change', function () { if (inp.value.trim()) { add(inp.value); inp.value = ''; } });
            inp.addEventListener('blur', function () { if (inp.value.trim()) { add(inp.value); inp.value = ''; } });
            box.addEventListener('click', function (e) { if (e.target === box) inp.focus(); });
            paste.addEventListener('input', count);
            form.addEventListener('change', count);
            form.addEventListener('submit', function () { if (inp.value.trim()) { add(inp.value); inp.value = ''; } });
            count();
        }

        // Select all in the "waiting for a second reviewer" list
        var all = document.getElementById('wait-all');
        if (all) all.addEventListener('change', function () {
            [].slice.call(document.querySelectorAll('.wait-pick')).forEach(function (c) { c.checked = all.checked; });
        });

        // A double click cannot send a form twice (the batch token is the server-side guard as well).
        [].slice.call(document.querySelectorAll('form[data-once]')).forEach(function (f) {
            f.addEventListener('submit', function () {
                setTimeout(function () {
                    [].slice.call(f.querySelectorAll('button[type=submit]')).forEach(function (b) { b.disabled = true; });
                }, 0);
            });
        });

        // The preview is the thing to look at after pressing Preview.
        var pv = document.getElementById('bk-preview');
        if (pv) pv.scrollIntoView({ block: 'start' });

        // A short confetti burst when people got points. Nothing at all for reduced motion.
        var win = document.getElementById('bk-win');
        if (win && win.dataset.celebrate === '1' && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            var cv = document.createElement('canvas');
            cv.setAttribute('aria-hidden', 'true');
            cv.style.cssText = 'position:fixed;inset:0;width:100%;height:100%;pointer-events:none;z-index:9999';
            document.body.appendChild(cv);
            var ctx = cv.getContext('2d'), W = cv.width = window.innerWidth, H = cv.height = window.innerHeight;
            var colors = ['#106b9a', '#36b3a0', '#f59e0b', '#e11d48', '#8b5cf6', '#22c55e'];
            var bits = [];
            for (var i = 0; i < 130; i++) bits.push({
                x: W / 2 + (Math.random() - .5) * 160, y: H * .35, vx: (Math.random() - .5) * 13, vy: -Math.random() * 12 - 3,
                s: 5 + Math.random() * 6, r: Math.random() * 6, vr: (Math.random() - .5) * .4, c: colors[i % colors.length]
            });
            var t0 = performance.now();
            (function frame(t) {
                var age = t - t0;
                ctx.clearRect(0, 0, W, H);
                bits.forEach(function (b) {
                    b.vy += .35; b.x += b.vx; b.y += b.vy; b.r += b.vr;
                    ctx.save(); ctx.translate(b.x, b.y); ctx.rotate(b.r);
                    ctx.globalAlpha = Math.max(0, 1 - age / 1900);
                    ctx.fillStyle = b.c; ctx.fillRect(-b.s / 2, -b.s / 3, b.s, b.s * .66); ctx.restore();
                });
                if (age < 1900) requestAnimationFrame(frame); else cv.remove();
            })(t0);
        }
    })();
    </script>
