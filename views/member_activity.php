<?php
/** Public Wikimedia activity of members (/members/activity). No sign-in. Usernames only, never real names. */
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/engage_page.php';
require_once __DIR__ . '/../models/WikiActivityModel.php';

header('X-Robots-Tag: noindex');   // same as /members
$rows = (new WikiActivityModel())->publicList();
$rows = array_values(array_filter($rows, fn($r) => (int) $r['recent'] > 0));   // only those who edited in the last 30 days
usort($rows, fn($a, $b) => (int) $b['recent'] <=> (int) $a['recent']);   // ranked by last 30 days
$updated = $rows ? max(array_column($rows, 'fetched_at')) : null;
$h = fn($v) => htmlspecialchars((string) $v);
$user = trim((string) ($_GET['user'] ?? ''));
if ($user !== '') $rows = array_values(array_filter($rows, fn($r) => $r['username'] === $user));
$asOf = fn($t) => (new DateTimeImmutable($t, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Kolkata'))->format('j M Y, H:i') . ' IST';

engage_header(['title' => 'Member activity', 'heading' => 'Member activity', 'noindex' => true,
    'lead' => 'Public Wikimedia edit counts of our members.', 'back' => ['Members', '/members']]);
?>
<?php if ($user !== '' && $rows): $r = $rows[0]; ?>
    <div class="fcard">
        <h3><?= $h($r['username']) ?></h3>
        <p>An active member of the Deoband Community Wikimedia with a verified Wikimedia username.</p>
        <div class="kv">
            <div><span>Global edits</span><strong class="big"><?= number_format((int) $r['global_edits']) ?></strong></div>
            <div><span>Edits in the last 30 days</span><strong class="big"><?= number_format((int) $r['recent']) ?><?= $r['complete'] ? '' : ' (partial)' ?></strong></div>
            <div><span>Figures as of</span><strong><?= $h($asOf($r['fetched_at'])) ?></strong></div>
        </div>
        <p><a href="https://meta.wikimedia.org/wiki/Special:CentralAuth/<?= $h(rawurlencode(str_replace(' ', '_', $r['username']))) ?>" rel="noopener">Check the account on Wikimedia</a>
            &middot; <a href="/members/activity">All members</a></p>
    </div>
<?php elseif (!$rows): ?>
    <div class="empty-note">No edits in the last 30 days to show.</div>
<?php else: ?>
    <p class="note">Members who edited in the last 30 days: <?= count($rows) ?>.
        Ranked by edits in the last 30 days.
        Updated <?= $h(date('j M Y', strtotime($updated))) ?>. Edit counts do not measure the value of someone's work.</p>
    <div class="tbl-wrap"><table class="tbl">
        <tr><th class="num">Rank</th><th>Username</th><th class="num">Global edits</th><th class="num">Last 30 days</th></tr>
        <?php $rank = 0; $prev = null; ?>
        <?php foreach ($rows as $i => $r):
            if ((int) $r['recent'] !== $prev) { $rank = $i + 1; $prev = (int) $r['recent']; } ?>
            <tr>
                <td class="num"><?= $rank ?></td>
                <td><a href="/members/activity?user=<?= $h(rawurlencode($r['username'])) ?>"><?= $h($r['username']) ?></a></td>
                <td class="num"><?= number_format((int) $r['global_edits']) ?></td>
                <td class="num"><?= number_format((int) $r['recent']) ?><?= $r['complete'] ? '' : ' (partial)' ?></td>
            </tr>
        <?php endforeach; ?>
    </table></div>
<?php endif; ?>
<?php engage_footer(); ?>
