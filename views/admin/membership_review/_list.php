<?php /* The queue, Members and Struck off tabs. Part of views/admin/membership_review.php, moved out unchanged. */
    // Sidebar numbers come from SQL (grouped counts), never from loading the queue.
    $cnt = $model->statusCounts($fSlug, $scope);
    $peopleCount = $model->peopleCount($fSlug, $scope);

    // Strikes in force: [member_id => row] for the "Struck off" pills, and the full list for reviewers.
    $strikeMap = $strikes->activeMap();
    $struckList = $canStrike ? $strikes->activeList() : [];

    $openCount = $cnt['New'] + $cnt['Submitted'] + $cnt['Under Review'] + $cnt['Draft'];

    // Sidebar filters under Applications. Clicking the active one clears it.
    $subs = [
        ['todo',         'To review',          $cnt['New'] + $cnt['Submitted']],
        ['Under Review', 'Under review',       $cnt['Under Review']],
        ['Draft',        'Awaiting applicant', $cnt['Draft']],
        ['Rejected',     'Rejected',           $cnt['Rejected']],
    ];
    $svg = [
        'inbox'  => '<polyline points="22 12 16 12 14 15 10 15 8 12 2 12"/><path d="M5.45 5.11L2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/>',
        'people' => '<path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'alert'  => '<circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>',
    ];
    ?>
    <div class="adm-shell">

    <nav class="vtabs" aria-label="Membership review sections">
        <a class="vtab<?= $tab === 'apps' ? ' on' : '' ?>" href="<?= $h($qUrl(['tab' => '', 'status' => ''])) ?>"<?= $tab === 'apps' ? ' aria-current="page"' : '' ?>>
            <svg viewBox="0 0 24 24" aria-hidden="true"><?= $svg['inbox'] ?></svg><span>Applications</span>
            <span class="vcount<?= $openCount === 0 ? ' zero' : '' ?>"><?= $openCount ?></span>
        </a>
        <?php if ($tab === 'apps'): foreach ($subs as [$val, $text, $n]): $on = $fStatus === $val; ?>
            <a class="vsub<?= $on ? ' on' : '' ?>" href="<?= $h($qUrl(['status' => $on ? '' : $val])) ?>"<?= $on ? ' aria-current="true" title="Click to clear this filter"' : '' ?>>
                <span><?= $h($text) ?></span><span><?= (int) $n ?></span></a>
        <?php endforeach; endif; ?>
        <a class="vtab<?= $tab === 'members' ? ' on' : '' ?>" href="<?= $h($qUrl(['tab' => 'members', 'status' => ''])) ?>"<?= $tab === 'members' ? ' aria-current="page"' : '' ?>>
            <svg viewBox="0 0 24 24" aria-hidden="true"><?= $svg['people'] ?></svg><span>Members</span>
            <span class="vcount zero"><?= $peopleCount ?></span>
        </a>
        <?php if ($canStrike): ?>
        <a class="vtab<?= $tab === 'struck' ? ' on' : '' ?>" href="<?= $h($qUrl(['tab' => 'struck', 'status' => '', 'q' => ''])) ?>"<?= $tab === 'struck' ? ' aria-current="page"' : '' ?>>
            <svg viewBox="0 0 24 24" aria-hidden="true"><?= $svg['alert'] ?></svg><span>Struck off</span>
            <span class="vcount<?= count($struckList) === 0 ? ' zero' : '' ?>"><?= count($struckList) ?></span>
        </a>
        <?php endif; ?>
    </nav>

    <div class="adm-main">

    <?php if ($tab !== 'struck'): ?>
    <form method="GET" class="rv-search" role="search">
        <?php if ($tab !== 'apps'): ?><input type="hidden" name="tab" value="<?= $h($tab) ?>"><?php endif; ?>
        <?php if ($fStatus !== ''): ?><input type="hidden" name="status" value="<?= $h($fStatus) ?>"><?php endif; ?>
        <input type="search" name="q" value="<?= $h($search) ?>" maxlength="100" autocomplete="off"
               placeholder="Search name, email, Wikimedia username or Member ID" aria-label="Search">
        <select name="form" aria-label="Membership" data-autosubmit><option value="">All memberships</option>
            <?php foreach ($model->formSlugs() as $s): ?>
                <option value="<?= $h($s) ?>" <?= $s === $fSlug ? 'selected' : '' ?>><?= $h($slugLabel($s)) ?></option>
            <?php endforeach; ?></select>
        <button class="btn-solid sm">Search</button>
        <?php if ($search !== '' || $fSlug !== '' || $fStatus !== ''): ?>
            <a class="clear" href="<?= $h($qUrl(['q' => '', 'form' => '', 'status' => ''])) ?>">Clear all</a>
        <?php endif; ?>
    </form>
    <?php endif; ?>

    <?php if ($tab === 'apps'):
        // One page of the queue, filtered and counted in SQL. Accepted people live in the Members tab, rejected ones under the Rejected filter.
        $res = $model->applicationsPage($fSlug, $fStatus, $scope, $search, $page, true);
        $queue = $res['rows'];
        $page = $res['page'];

        // Lookups for the rows on this page only.
        $rowEmails = array_column($queue, 'email');
        $held = $model->heldPairsFor($rowEmails);
        $byEmail = $model->membershipsForEmails($rowEmails);
        ?>
    <?php if ($search !== ''): ?><p class="rv-result"><?= (int) $res['total'] ?> application<?= $res['total'] === 1 ? '' : 's' ?> match &ldquo;<?= $h($search) ?>&rdquo;.</p><?php endif; ?>

    <section class="sect">
        <?php /* Posts back to this same URL, so the active filters and the page are kept. */ ?>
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
            </select>
            <input type="text" name="note" id="bulkNote"
                placeholder="Note to applicants (required for Needs information / Rejected)">
            <button type="submit" id="bulkApply" class="btn-solid sm">Apply to selected</button>
        </form>

        <div class="tbl-wrap">
        <table class="tbl"><thead><tr>
            <th class="pick"><input type="checkbox" id="pickAll" aria-label="Select all"></th>
            <th>Applicant</th><th>Membership</th><th>Status</th><th></th></tr></thead><tbody>
        <?php foreach ($queue as $r):
            $rowOpen = in_array($r['status'], MemberModel::OPEN, true);
            $kind = MemberModel::kindLabel($r, $held);
            $kindCls = $kind === 'Renewal' ? 'k-renew' : ($kind === 'New applicant' ? 'k-new' : 'k-join');
            $kindTxt = $kind === 'Renewal' ? 'Renewal' : ($kind === 'New applicant' ? 'New' : 'Joining another');
            $ck = MemberModel::chapterOf($r);
            $rowIds = $idGroups($byEmail[strtolower((string) $r['email'])] ?? []);
            $rowStated = MemberModel::statedMemberId($r);
            $age = $daysSince($r['created_at']);
            $waiting = in_array($r['status'], ['New', 'Submitted', 'Under Review', 'Draft'], true);
            $isStruck = false;
            foreach ($rowIds as $mid => $_) { if (isset($strikeMap[strtoupper(trim((string) $mid))])) $isStruck = true; } ?>
            <tr>
                <td class="pick"><input type="checkbox" class="pick-row" value="<?= (int) $r['id'] ?>"
                    <?= $rowOpen ? '' : 'disabled title="Already decided or waiting on the applicant"' ?>></td>
                <td><a class="dl" href="?id=<?= (int) $r['id'] ?>"><?= $h($r['applicant_name'] ?: $r['email']) ?></a>
                    <span class="sub"><?= $h($r['email']) ?></span>
                    <?php /* Member ID only shows when something needs attention. */ ?>
                    <?php if ($isStruck): ?><span class="warn bad">Struck off</span><?php endif; ?>
                    <?php if ($rowStated !== null && !isset($rowIds[$rowStated])): ?><span class="warn">Member ID <?= $h($rowStated) ?>: no match</span><?php endif; ?>
                    <?php if (count($rowIds) > 1): ?><span class="warn">More than one Member ID</span><?php endif; ?></td>
                <td><span class="kind <?= $kindCls ?>"><?= $h($kindTxt) ?></span><br>
                    <?= $chapChip($ck, $chapterLabel($r)) ?></td>
                <td><span class="pill <?= $tone($r['status']) ?>"><?= $h($label($r['status'])) ?></span>
                    <?php if ($waiting): ?>
                        <span class="age<?= $age >= 7 ? ' late' : '' ?>"><?= $age === 0 ? 'Today' : 'Waiting ' . $age . ' day' . ($age === 1 ? '' : 's') ?></span>
                    <?php else: ?>
                        <span class="age"><?= $h(date('j M Y', (int) strtotime((string) $r['created_at']))) ?></span>
                    <?php endif; ?></td>
                <td class="act"><a class="<?= $rowOpen ? 'btn-ghost' : 'dl' ?>" href="?id=<?= (int) $r['id'] ?>"><?= $rowOpen ? 'Review' : 'View' ?> &rarr;</a></td>
            </tr>
        <?php endforeach; if (!$queue): ?><tr><td colspan="5"><?= $search !== '' || $fStatus !== '' ? 'Nothing matches these filters.' : 'Nothing to review here.' ?></td></tr><?php endif; ?>
        </tbody></table>
        </div>
        <?= $pager($res) ?>
    </section>

    <?php elseif ($tab === 'members'):
        // One page of people (one entry per Member ID), straight from the members table.
        $res = $model->membersPage($fSlug, $scope, $search, $page);
        $acceptedGroups = $res['groups'];
        $page = $res['page'];

        // Wikimedia usernames for the people on this page, in one query.
        $profMap = [];
        try { $profMap = $profiles->mapFor(array_column($acceptedGroups, 'mid')); } catch (Throwable $e) { app_log('Profile lookup failed: ' . $e->getMessage()); }
        ?>
    <p class="rv-result"><?= (int) $res['total'] ?> <?= $res['total'] === 1 ? 'person' : 'people' ?><?= $search !== '' ? ' match &ldquo;' . $h($search) . '&rdquo;' : '' ?>.
        One row per person, counted by Member ID, newest member first. Valid until is the latest expiry across their memberships.</p>
    <section class="sect">
        <?php if (!$acceptedGroups): ?>
            <div class="empty-note"><?= $search !== '' || $fSlug !== '' ? 'Nobody matches these filters.' : 'No accepted memberships yet.' ?></div>
        <?php else: ?>
        <div class="tbl-wrap">
        <table class="tbl"><thead><tr>
            <th>Member</th><th>Chapters</th><th>Member ID</th><th>Valid until</th><th></th></tr></thead><tbody>
        <?php foreach ($acceptedGroups as $g):
            $mships = $g['memberships'];
            $pr = $g['mid'] !== '' ? ($profMap[$g['mid']] ?? null) : null;
            $prName = (string) ($pr['wikimedia_username'] ?? '');
            $prOk = $prName !== '' && !empty($pr['username_verified_at']);
            $isStruck = $g['mid'] !== '' && isset($strikeMap[strtoupper(trim($g['mid']))]);
            $expTitle = [];
            foreach ($mships as $m) {
                $expTitle[] = $m['label'] . ': ' . ($m['expires'] ? ist_label($m['expires'], 'j M Y') : 'no date'); }
            $left = $g['expires'] ? (int) floor(((int) strtotime($g['expires']) - time()) / 86400) : null;
            $vuCls = $left === null ? '' : ($left < 0 ? ' gone' : ($left <= 30 ? ' soon' : '')); ?>
            <tr>
                <td><?php if ($g['open_id']): ?><a class="dl" href="?id=<?= (int) $g['open_id'] ?>"><?= $h($g['name'] ?: $g['email']) ?></a>
                    <?php else: ?><strong><?= $h($g['name'] ?: $g['email']) ?></strong><?php endif; ?>
                    <span class="sub"><?= $h($g['email']) ?></span>
                    <?php if ($prName !== ''): ?>
                        <span class="vbadge<?= $prOk ? '' : ' no' ?>" title="<?= $prOk ? 'Verified' : 'Not verified' ?>"><?= $prOk ? '&#10003;' : '&#9888;' ?> <?= $h($prName) ?></span>
                    <?php endif; ?></td>
                <td><?php foreach ($mships as $m): ?><?php if ($m['id']): ?><a href="?id=<?= (int) $m['id'] ?>" class="u-text-decoration-none"><?= $chapChip($m['key'], $m['label']) ?></a><?php else: ?><?= $chapChip($m['key'], $m['label']) ?><?php endif; ?><?php endforeach; ?></td>
                <td><?= $g['mid'] !== '' ? '<code>' . $h($g['mid']) . '</code>' : '<span class="muted">&mdash;</span>' ?>
                    <?php if ($isStruck): ?><span class="pill st-bad">Struck off</span><?php endif; ?></td>
                <td title="<?= $h(implode('; ', $expTitle)) ?>">
                    <?php if ($g['expires']): ?>
                        <span class="vu<?= $vuCls ?>"><?= $h(ist_label($g['expires'], 'j M Y')) ?></span>
                        <span class="age<?= $vuCls !== '' ? ' late' : '' ?><?= $vuCls === ' gone' ? ' u-text-expired' : '' ?>"><?=
                            $left < 0 ? 'Expired' : ($left <= 30 ? 'Expires in ' . $left . ' day' . ($left === 1 ? '' : 's') : '') ?></span>
                        <?php if (count($mships) > 1): ?><span class="sub">latest of <?= count($mships) ?></span><?php endif; ?>
                    <?php else: ?><span class="muted">&mdash;</span><?php endif; ?></td>
                <td class="act wm-cell">
                    <?php if ($g['open_id']): ?><a class="btn-ghost" href="?id=<?= (int) $g['open_id'] ?>">Open</a><?php endif; ?>
                    <?php if ($g['mid'] !== '' && $prName !== '' && !$prOk && $mayEditProfile($g['mid'])): ?>
                    <form method="POST"><?= CSRF::getInputField() ?>
                        <input type="hidden" name="member_id" value="<?= $h($g['mid']) ?>">
                        <button name="action" value="profile_verify" class="btn-ok">Verify</button>
                    </form>
                    <?php endif; ?>
                    <?php if ($canLinkIds && $g['mid'] !== '' && $g['open_id'] && !$isStruck): ?>
                        <a class="btn-ghost" href="/admin/membership-card?id=<?= (int) $g['open_id'] ?>">Card PDF</a>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody></table>
        </div>
        <?= $pager($res) ?>
        <?php endif; ?>
    </section>

    <?php else: /* struck */ ?>
    <p class="rv-result">A strike covers every chapter a person holds. It ends their session, retires their card and blocks new approvals.
        To strike someone off, open their application and use Advanced.</p>
    <section class="sect">
        <?php if (!$struckList): ?>
            <div class="empty-note">Nobody is struck off.</div>
        <?php else: ?>
        <div class="tbl-wrap">
        <table class="tbl"><thead><tr>
            <th>Member</th><th>Member ID</th><th>Reason</th><th>Struck by</th><th>When</th><th>Reinstate</th></tr></thead><tbody>
        <?php foreach ($struckList as $s): ?>
            <tr>
                <td><?= $h($s['full_name'] ?: ($s['email'] ?: '—')) ?><span class="sub"><?= $h($s['email']) ?></span></td>
                <td><code><?= $h($s['member_id']) ?></code></td>
                <td class="u-white-space-pre-wrap"><?= $h($s['reason']) ?></td>
                <td><?= $h(staff_name($s['struck_by'])) ?></td>
                <td><?= $h(ist_label((string) $s['struck_at'], 'j M Y')) ?></td>
                <td>
                    <form method="POST" class="idform u-margin-0"><?= CSRF::getInputField() ?>
                        <input type="hidden" name="member_id" value="<?= $h($s['member_id']) ?>">
                        <input type="text" name="reason" placeholder="Reason" required maxlength="2000" aria-label="Reason for reinstating">
                        <button name="action" value="strike_lift" class="btn-ghost"
                                data-confirm="Reinstate this member?">Reinstate</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody></table>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    </div><!-- /.adm-main -->
    </div><!-- /.adm-shell -->

    <?php if ($tab === 'apps'): ?>
    <script nonce="<?= Csp::nonce() ?>">
    (function () {
        var bulkForm = document.getElementById('bulkForm');
        var all = document.getElementById('pickAll') || { addEventListener: function () {}, style: {} };
        var rows = Array.prototype.slice.call(document.querySelectorAll('.pick-row:not(:disabled)'));
        var count = document.getElementById('bulkCount');
        var action = document.getElementById('bulkAction');
        var note = document.getElementById('bulkNote');
        var ids = document.getElementById('bulkIdsContainer');

        function picked() { return rows.filter(function (r) { return r.checked; }); }

        // The bar only appears once something is ticked.
        function sync() {
            var n = picked().length;
            bulkForm.style.display = n > 0 ? 'flex' : 'none';
            count.textContent = n + ' selected';
            all.checked = rows.length > 0 && n === rows.length;
            all.indeterminate = n > 0 && n < rows.length;
            all.disabled = rows.length === 0;
        }

        // Select all only ticks rows that can actually be acted on (the rows on this page).
        all.addEventListener('change', function () {
            rows.forEach(function (r) { r.checked = all.checked; });
            sync();
        });
        rows.forEach(function (r) { r.addEventListener('change', sync); });

        // Returns false (and says why) if the action needs a note and has none.
        function ok(act, text) {
            if ((act === 'info' || act === 'reject') && text.trim() === '') {
                alert(act === 'reject'
                    ? 'Give a reason so the applicants know what to do next.'
                    : 'Say what you need from the applicants.');
                return false;
            }
            return true;
        }

        function confirmText(act, n) {
            var plural = n + ' application' + (n === 1 ? '' : 's');
            return {
                approve: 'Accept ' + plural + '? Each applicant is emailed and this cannot be undone.',
                reject: 'Reject ' + plural + '? Each applicant is emailed the reason and this cannot be undone.',
                info: 'Send ' + plural + ' back for more information? Each applicant is emailed.'
            }[act];
        }

        bulkForm.addEventListener('submit', function (e) {
            var chosen = picked();
            if (chosen.length === 0) { e.preventDefault(); return; }
            if (!action.value) { e.preventDefault(); alert('Choose a status first.'); return; }
            if (!ok(action.value, note.value)) { e.preventDefault(); return; }
            var warn = confirmText(action.value, chosen.length);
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

        sync();
    })();
    </script>
    <?php endif; ?>
