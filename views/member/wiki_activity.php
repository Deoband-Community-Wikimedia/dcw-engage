<?php
/** "My Wikimedia activity" panel. Included by views/member/dashboard.php, which provides $member, $wmOk and $wmName. */
require_once __DIR__ . '/../../models/WikiActivityModel.php';

if (!$wmOk) return;   // the profile chip and nudge already cover unverified members

try { $wa = (new WikiActivityModel())->forMember((string) $member['member_id']); }
catch (Throwable $e) { app_log_ignored('dashboard.php:wiki-activity', $e); return; }

if ($wa && $wa['username'] !== $wmName) $wa = null;   // username changed since the last fetch
?>
<section class="panel" id="activity">
    <div class="panel-head">
        <h2>My Wikimedia activity</h2>
        <p>From your public edits as <?= htmlspecialchars($wmName) ?>. Your username and totals appear on the public <a href="/members/activity">member activity</a> page, unless you opt out of the members list on your profile.</p>
    </div>
    <?php if (!$wa): ?>
        <div class="d-empty"><strong>Not fetched yet</strong><p>Your figures will appear after the next nightly update.</p></div>
    <?php else: ?>
        <p><strong><?= number_format((int) $wa['global_edits']) ?></strong> global edits.
           <strong><?= number_format($wa['recent']) ?></strong> edits in the last 30 days.</p>
        <?php if ($wa['wikis']): ?>
            <ul class="pc-more">
                <?php foreach ($wa['wikis'] as $wiki => $n): ?>
                    <li><?= htmlspecialchars((string) $wiki) ?>: <?= number_format((int) $n) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <p class="d-more" style="text-align:left">
            Updated <?= htmlspecialchars((new DateTimeImmutable($wa['fetched_at'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('j M Y, H:i')) ?> IST.
            Days are counted in UTC.<?= $wa['complete'] ? '' : ' Some wikis could not be read, so the 30-day figure may be low.' ?>
        </p>
    <?php endif; ?>
</section>
