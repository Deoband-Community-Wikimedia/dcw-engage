<?php /* The "activities" tab. Part of views/admin/goodies.php, moved out unchanged. */ ?>
    <?php
    // Group by category, in the order PointsModel::CATEGORIES lists them; unknown categories go last.
    $groups = [];
    foreach ($allTypes as $t) $groups[(string) $t['category']][] = $t;
    $groupOrder = array_values(array_unique(array_merge(array_intersect($gdCatKeys, array_keys($groups)), array_keys($groups))));
    ?>

<?php if ($bulkMode): ?>

    <p class="u-margin-0-0-14px"><a class="ac-pill" href="/admin/goodies?tab=activities">← Back to activities</a></p>

    <?php if ($pointsPreview !== null): $pv = $pointsPreview; ?>
        <section class="pt-review" id="pt-review">
            <h3>Review before saving: nothing is saved yet</h3>
            <?php if ($pv['errors']): ?>
                <div class="alert error"><?php foreach ($pv['errors'] as $er): ?><div><?= gd_h($er) ?></div><?php endforeach; ?></div>
            <?php endif; ?>
            <?php if (!$pv['rows'] && !$pv['errors']): ?>
                <p class="gd-note">Nothing has changed.</p>
            <?php elseif ($pv['rows']): ?>
                <div class="pt-wrap u-margin-0-0-12px">
                    <table class="pt">
                        <thead><tr><th>Activity</th><th>Points</th><th>Awards revised</th><th>Members</th><th>Net change</th></tr></thead>
                        <tbody>
                        <?php foreach ($pv['rows'] as $row): ?>
                            <tr>
                                <td><strong><?= gd_h($row['name']) ?></strong>
                                    <?php if (!empty($row['crosses'])): ?><span class="pt-sub u-color-92400e">Now <?= (int) PointsModel::SECOND_APPROVAL_AT ?>+ points: new awards by non-owner reviewers will need a second reviewer. Past awards are revised without one.</span><?php endif; ?></td>
                                <td class="num"><?= (int) $row['old'] ?> → <strong><?= (int) $row['new'] ?></strong></td>
                                <td class="num"><?= (int) $row['revised'] ?></td>
                                <td class="num"><?= (int) $row['members'] ?></td>
                                <td class="num <?= $row['net'] < 0 ? 'neg' : ($row['net'] > 0 ? 'pos' : '') ?>"><?= sprintf('%+d', $row['net']) ?> pts</td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p><strong><?= count($pv['rows']) ?></strong> activit<?= count($pv['rows']) === 1 ? 'y' : 'ies' ?> · <strong><?= (int) $pv['awards'] ?></strong> award(s) revised · <strong><?= (int) $pv['members'] ?></strong> member(s) affected ·
                    net <span class="<?= $pv['net'] < 0 ? 'neg' : 'pos' ?>"><?= sprintf('%+d', $pv['net']) ?> points</span></p>
                <?php if ($pv['negative'] > 0): ?>
                    <p class="gd-warn"><strong><?= (int) $pv['negative'] ?></strong> member(s) would end up with a balance below zero, because these cuts reach points they have already spent.</p>
                <?php endif; ?>
                <?php if (!$pv['errors']): ?>
                    <form method="POST" action="/admin/goodies?tab=activities&amp;mode=bulk" data-once class="u-margin-top-14px">
                        <?= CSRF::getInputField() ?>
                        <input type="hidden" name="do" value="points_save">
                        <?php foreach ($pv['changes'] as $cid => $c): ?>
                            <input type="hidden" name="changes[<?= (int) $cid ?>][points]" value="<?= (int) $c['points'] ?>">
                            <?php if ($c['below'] !== null): ?><input type="hidden" name="changes[<?= (int) $cid ?>][below]" value="<?= (int) $c['below'] ?>"><?php endif; ?>
                        <?php endforeach; ?>
                        <label class="gd-tg u-margin-0-0-12px"><input type="checkbox" name="understood" value="1" required> I understand past awards will be revised and balances will move</label>
                        <div><button type="submit" class="gd-btn">Save all changes</button> <span class="gd-note u-margin-left-8px">All or nothing: if anything fails, nothing is changed.</span></div>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <p class="gd-info"><strong>Changing points revises past awards.</strong> Every award already made for an activity moves each member’s balance by the difference, and it shows in their history. You will see how many awards and members are affected before anything is saved.</p>

    <form method="POST" action="/admin/goodies?tab=activities&amp;mode=bulk" id="pt-form">
        <?= CSRF::getInputField() ?>
        <input type="hidden" name="do" value="points_preview">

        <div class="pt-tools" role="group" aria-label="Quick changes">
            <select id="pt-scope" aria-label="Apply to">
                <option value="">All activities</option>
                <?php foreach ($groupOrder as $c): ?><option value="<?= gd_h($c) ?>"><?= gd_h(PointsModel::CATEGORIES[$c] ?? $c) ?></option><?php endforeach; ?>
            </select>
            <select id="pt-op" aria-label="Change">
                <option value="add">Add points (use a minus to cut)</option>
                <option value="pct">Change by percent</option>
                <option value="set">Set all to</option>
            </select>
            <input type="number" id="pt-val" value="10" aria-label="Value">
            <button type="button" class="gd-btn line" id="pt-apply">Apply</button>
            <button type="button" class="gd-btn line" id="pt-reset">Reset</button>
            <span class="grow" id="pt-count">No changes yet</span>
        </div>

        <div class="pt-wrap">
            <table class="pt">
                <thead><tr><th>Activity</th><th>Awarded</th><th>Now</th><th>New points</th></tr></thead>
                <tbody>
                <?php foreach ($groupOrder as $cat): ?>
                    <tr class="cat" data-css="--h:<?= $gdHue($cat) ?>"><td colspan="4"><?= gd_h(PointsModel::CATEGORIES[$cat] ?? $cat) ?></td></tr>
                    <?php foreach ($groups[$cat] as $t):
                        $id = (int) $t['id'];
                        $hasBelow = $t['below_min_points'] !== null;
                        $curP = (int) ($pointsTyped[$id]['points'] ?? $t['points']);
                        $curB = $hasBelow ? ($pointsTyped[$id]['below'] ?? (int) $t['below_min_points']) : null;
                    ?>
                        <tr data-id="<?= $id ?>" data-cat="<?= gd_h($cat) ?>" data-points="<?= (int) $t['points'] ?>" data-below="<?= $hasBelow ? (int) $t['below_min_points'] : '' ?>"<?= (int) $t['is_active'] ? '' : ' class="off"' ?>>
                            <td><span class="pt-n"><?= gd_h($t['name']) ?></span>
                                <?php if (!(int) $t['is_active']): ?> <span class="ac-tag off">Switched off</span><?php endif; ?>
                                <?php if ($hasBelow): ?><span class="pt-sub">Host points under <?= (int) $t['min_attendees'] ?> attendees</span><?php endif; ?></td>
                            <td class="num"><?= (int) ($usage[$id] ?? 0) ?></td>
                            <td class="num"><?= (int) $t['points'] ?><?= $hasBelow ? '<span class="pt-sub">' . (int) $t['below_min_points'] . '</span>' : '' ?></td>
                            <td>
                                <input type="number" class="pt-new" name="changes[<?= $id ?>][points]" value="<?= $curP ?>" min="1" max="10000" required aria-label="New points for <?= gd_h($t['name']) ?>">
                                <?php if ($hasBelow): ?><span class="pt-sub"><input type="number" class="pt-below" name="changes[<?= $id ?>][below]" value="<?= (int) $curB ?>" min="0" max="10000" aria-label="New points under the minimum for <?= gd_h($t['name']) ?>"></span><?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="u-margin-16px-0-0"><button type="submit" class="gd-btn" id="pt-go" disabled>Review changes</button></p>
    </form>

    <script nonce="<?= Csp::nonce() ?>">
    (function () {
        var f = document.getElementById('pt-form');
        var rows = [].slice.call(f.querySelectorAll('tr[data-id]'));
        var counter = document.getElementById('pt-count'), go = document.getElementById('pt-go');
        function mark() {
            var n = 0;
            rows.forEach(function (r) {
                var p = r.querySelector('.pt-new'), b = r.querySelector('.pt-below');
                var ch = p.value !== r.dataset.points || (b && b.value !== r.dataset.below);
                r.classList.toggle('chg', !!ch);
                if (ch) n++;
            });
            counter.textContent = n ? n + ' changed' : 'No changes yet';
            go.disabled = !n;
        }
        rows.forEach(function (r) { r.addEventListener('input', mark); });
        document.getElementById('pt-apply').addEventListener('click', function () {
            var scope = document.getElementById('pt-scope').value, op = document.getElementById('pt-op').value;
            var v = parseInt(document.getElementById('pt-val').value, 10);
            if (isNaN(v)) return;
            rows.forEach(function (r) {
                if (scope && r.dataset.cat !== scope) return;
                var p = r.querySelector('.pt-new'), cur = parseInt(p.value, 10) || 0;
                var nv = op === 'add' ? cur + v : (op === 'pct' ? Math.round(cur * (100 + v) / 100) : v);
                p.value = Math.max(1, Math.min(10000, nv));
            });
            mark();
        });
        document.getElementById('pt-reset').addEventListener('click', function () {
            rows.forEach(function (r) {
                r.querySelector('.pt-new').value = r.dataset.points;
                var b = r.querySelector('.pt-below'); if (b) b.value = r.dataset.below;
            });
            mark();
        });
        mark();
        var rv = document.getElementById('pt-review');
        if (rv) rv.scrollIntoView({ block: 'start' });
    })();
    </script>

<?php else: ?>

    <div class="ac-bar">
        <input type="search" id="ac-q" placeholder="Search activities…" aria-label="Search activities">
        <div class="ac-pills" id="ac-cats" role="group" aria-label="Filter by category">
            <button type="button" class="ac-pill on" data-cat="">All</button>
            <?php foreach ($groupOrder as $c): ?><button type="button" class="ac-pill" data-cat="<?= htmlspecialchars($c) ?>"><?= htmlspecialchars(PointsModel::CATEGORIES[$c] ?? $c) ?></button><?php endforeach; ?>
        </div>
        <label class="ac-tick"><input type="checkbox" id="ac-hideoff"> Hide switched off</label>
        <a class="ac-pill u-margin-left-auto" href="/admin/goodies?tab=activities&amp;mode=bulk">Edit points in bulk</a>
    </div>

    <details class="gd-add u-margin-0-0-22px">
        <summary>＋ Add an activity</summary>
        <section class="gd-card">
            <form method="POST" action="/admin/goodies?tab=activities" class="gd-form">
                <?= CSRF::getInputField() ?>
                <input type="hidden" name="do" value="activity_save">
                <label class="wide">Name<input type="text" name="name" required maxlength="160" placeholder="Attend a Wiki Loves Monuments walk"></label>
                <label>Category
                    <select name="category" required>
                        <?php foreach (PointsModel::CATEGORIES as $key => $label): ?><option value="<?= $key ?>"><?= htmlspecialchars($label) ?></option><?php endforeach; ?>
                    </select>
                </label>
                <label>Points<input type="number" name="points" min="1" max="10000" required></label>
                <label>Cooldown (days)<small>Optional. A member can claim it again only after this many days.</small><input type="number" name="cooldown_days" min="1" max="365"></label>
                <div class="ac-flags">
                    <label class="gd-tg"><input type="checkbox" name="needs_evidence" value="1"> Needs an evidence link</label>
                    <label class="gd-tg"><input type="checkbox" name="one_time" value="1"> Only once per member</label>
                    <label class="gd-tg"><input type="checkbox" name="is_active" value="1" checked> Can be awarded</label>
                    <label class="gd-tg"><input type="checkbox" name="member_claimable" value="1"> Members can claim it</label>
                </div>
                <div class="ac-foot"><button type="submit" class="gd-btn">Add activity</button></div>
            </form>
        </section>
    </details>

    <p class="gd-info"><strong>Changing points revises past awards.</strong> Every award already made for that activity moves each member’s balance by the difference, and it shows in their history. Awards of <?= (int) PointsModel::SECOND_APPROVAL_AT ?> points or more made by a reviewer need a second reviewer (awards made by an owner are the exception). An activity that has been awarded can be switched off but not deleted. <strong>Members can claim it</strong> lets members ask for these points themselves; you decide each claim on the Claims tab. A <strong>cooldown</strong> makes a claim repeatable (for example every 30 days), and cannot be combined with “Only once per member”.</p>

    <?php foreach ($groupOrder as $cat): $rows = $groups[$cat]; ?>
        <section class="ac-group" data-cat="<?= htmlspecialchars($cat) ?>" data-css="--h:<?= $gdHue($cat) ?>">
            <h4><?= htmlspecialchars(PointsModel::CATEGORIES[$cat] ?? $cat) ?> <span><?= count($rows) ?></span></h4>
            <?php foreach ($rows as $t):
                $id = (int) $t['id'];
                $used = (int) ($usage[$id] ?? 0);
                $builtIn = in_array((string) $t['code'], PointsModel::BUILT_IN_CODES, true);
                $on = (int) $t['is_active'] === 1;
                $hasMin = $t['min_attendees'] !== null && $t['min_attendees'] !== '';
            ?>
                <details class="ac<?= $on ? '' : ' off' ?>" data-name="<?= htmlspecialchars(mb_strtolower((string) $t['name'])) ?>">
                    <summary>
                        <div>
                            <span class="ac-name"><?= htmlspecialchars((string) $t['name']) ?></span>
                            <span class="ac-meta">
                                <?php if (!$on): ?><span class="ac-tag off">Switched off</span><?php endif; ?>
                                <?php if ((int) $t['points'] >= PointsModel::SECOND_APPROVAL_AT): ?><span class="ac-tag warn">Needs 2nd approval</span><?php endif; ?>
                                <?php if ((int) $t['needs_evidence']): ?><span class="ac-tag">Evidence link</span><?php endif; ?>
                                <?php if ((int) ($t['one_time'] ?? 0)): ?><span class="ac-tag">Once per member</span><?php endif; ?>
                                <?php if ($hasMin): ?><span class="ac-tag">Host: <?= (int) $t['below_min_points'] ?> pts under <?= (int) $t['min_attendees'] ?> attendees</span><?php endif; ?>
                                <?php if ($builtIn): ?><span class="ac-tag">Used by the app</span><?php endif; ?>
                                <?php if (!empty($t['member_claimable'])): ?><span class="ac-tag">Members can claim</span><?php endif; ?>
                                <?php if (($t['cooldown_days'] ?? null) !== null): ?><span class="ac-tag">Every <?= (int) $t['cooldown_days'] ?> days</span><?php endif; ?>
                                <span><?= $used ? 'Awarded ' . $used . ' time' . ($used === 1 ? '' : 's') : 'Not awarded yet' ?></span>
                            </span>
                        </div>
                        <span class="ac-pts"><?= number_format((int) $t['points']) ?><small>points</small></span>
                        <span class="ac-edit" aria-hidden="true"></span>
                    </summary>

                    <form method="POST" action="/admin/goodies?tab=activities" class="gd-form ac-form gd-activity"
                          data-used="<?= $used ?>" data-points="<?= (int) $t['points'] ?>" data-below="<?= $t['below_min_points'] === null ? '' : (int) $t['below_min_points'] ?>">
                        <?= CSRF::getInputField() ?>
                        <input type="hidden" name="do" value="activity_save">
                        <input type="hidden" name="id" value="<?= $id ?>">
                        <label class="wide">Name<input type="text" name="name" value="<?= htmlspecialchars((string) $t['name']) ?>" required maxlength="160"></label>
                        <label>Category
                            <select name="category" required>
                                <?php foreach (PointsModel::CATEGORIES as $key => $label): ?><option value="<?= $key ?>"<?= $t['category'] === $key ? ' selected' : '' ?>><?= htmlspecialchars($label) ?></option><?php endforeach; ?>
                            </select>
                        </label>
                        <label>Points<input type="number" name="points" value="<?= (int) $t['points'] ?>" min="1" max="10000" required></label>
                        <label>Cooldown (days)<small>Optional. A member can claim it again only after this many days.</small><input type="number" name="cooldown_days" value="<?= ($t['cooldown_days'] ?? null) === null ? '' : (int) $t['cooldown_days'] ?>" min="1" max="365"></label>
                        <label>Minimum attendance<small>Optional. For hosts only.</small><input type="number" name="min_attendees" value="<?= $t['min_attendees'] === null ? '' : (int) $t['min_attendees'] ?>" min="1" max="1000"></label>
                        <label>Points under the minimum<small>What the host earns below it.</small><input type="number" name="below_min_points" value="<?= $t['below_min_points'] === null ? '' : (int) $t['below_min_points'] ?>" min="0" max="10000"></label>
                        <div class="ac-flags">
                            <label class="gd-tg"><input type="checkbox" name="needs_evidence" value="1"<?= (int) $t['needs_evidence'] ? ' checked' : '' ?>> Needs an evidence link</label>
                            <label class="gd-tg"><input type="checkbox" name="one_time" value="1"<?= (int) ($t['one_time'] ?? 0) ? ' checked' : '' ?>> Only once per member</label>
                            <label class="gd-tg"><input type="checkbox" name="is_active" value="1"<?= $on ? ' checked' : '' ?>> Can be awarded</label>
                            <?php if (!$builtIn): ?><label class="gd-tg"><input type="checkbox" name="member_claimable" value="1"<?= !empty($t['member_claimable']) ? ' checked' : '' ?>> Members can claim it</label><?php endif; ?>
                        </div>
                        <div class="ac-foot">
                            <button type="submit" class="gd-btn">Save changes</button>
                            <?php if (!$used && !$builtIn): ?>
                                <button type="submit" class="gd-btn red grow" form="del-<?= $id ?>" formnovalidate
                                        data-confirm="Delete this activity? It has never been awarded.">Delete activity</button>
                            <?php endif; ?>
                        </div>
                    </form>
                    <?php if (!$used && !$builtIn): ?>
                        <form method="POST" action="/admin/goodies?tab=activities" id="del-<?= $id ?>">
                            <?= CSRF::getInputField() ?>
                            <input type="hidden" name="do" value="activity_delete"><input type="hidden" name="id" value="<?= $id ?>">
                        </form>
                    <?php endif; ?>
                </details>
            <?php endforeach; ?>
        </section>
    <?php endforeach; ?>
    <div class="gd-empty gd-card" id="ac-none" hidden>No activity matches. Clear the search or pick another category.</div>

    <script nonce="<?= Csp::nonce() ?>">
    // Changing the points of an activity that has been awarded revises those awards: say so before saving.
    document.querySelectorAll('form.gd-activity').forEach(function (f) {
        f.addEventListener('submit', function (ev) {
            if (ev.submitter && ev.submitter.getAttribute('form')) return; // the delete button
            var used = +f.dataset.used, p = f.elements.points.value, b = f.elements.below_min_points.value;
            if (used > 0 && (p !== f.dataset.points || b !== f.dataset.below)
                && !confirm('This activity has been awarded ' + used + ' time(s). Saving new points revises all of those awards, and members\' balances move by the difference. Continue?')) {
                ev.preventDefault();
            }
        });
    });
    // Search, category and "hide switched off" filters. Nothing is sent to the server.
    (function () {
        var q = document.getElementById('ac-q'), off = document.getElementById('ac-hideoff'), cat = '';
        var items = [].slice.call(document.querySelectorAll('.ac-group .ac'));
        function run() {
            var s = q.value.trim().toLowerCase();
            items.forEach(function (el) {
                el.hidden = !((!s || el.dataset.name.indexOf(s) > -1) && (!off.checked || !el.classList.contains('off')));
            });
            document.querySelectorAll('.ac-group').forEach(function (g) {
                g.hidden = !((!cat || g.dataset.cat === cat) && g.querySelector('.ac:not([hidden])'));
            });
            document.getElementById('ac-none').hidden = !!document.querySelector('.ac-group:not([hidden])');
        }
        q.addEventListener('input', run);
        off.addEventListener('change', run);
        document.getElementById('ac-cats').addEventListener('click', function (e) {
            var b = e.target.closest('.ac-pill'); if (!b) return;
            cat = b.dataset.cat;
            document.querySelectorAll('#ac-cats .ac-pill').forEach(function (x) { x.classList.toggle('on', x === b); });
            run();
        });
    })();
    </script>

<?php endif; ?>
