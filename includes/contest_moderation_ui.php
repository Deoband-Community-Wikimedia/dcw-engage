<?php
/** Forms for emailing and disallowing participants, shared by the jury tab and the admin contest page. */
require_once __DIR__ . '/../models/ContestModeration.php';

/** Handles the three posts. $selfName is the juror's Wikimedia name ('' for staff). Returns the message to show. */
function contest_moderation_post(array $c, string $action, string $by, bool $staff, string $selfName = ''): string
{
    $m = new ContestModeration();
    $key = (string) ($_POST['member_id'] ?? '');
    if (!RateLimiter::allow('contest_moderation', 'acct:' . $by, 60, 3600)) throw new InvalidArgumentException('Too many actions in the last hour. Please try again later.');
    if ($action === 'contest_allow') {
        $m->lift($c, (int) ($_POST['block_id'] ?? 0), $by, $staff);
        return 'Allowed again.';
    }
    if ($action === 'contest_block') {
        $name = (new ContestModel())->participant((int) $c['id'], $key)['username'] ?? '';
        if ($selfName !== '' && ContestModel::userKey($name) === ContestModel::userKey($selfName)) throw new InvalidArgumentException('You cannot disallow yourself.');
        $m->block($c, $key, $_POST['reason'] ?? '', !empty($_POST['everywhere']), $by, $staff);
        return 'Disallowed. Their entries no longer count.';
    }
    // Replies go to the public mailbox if one is set, otherwise to whoever created the contest.
    require_once __DIR__ . '/engage_page.php';
    $replyTo = '';
    foreach ([engage_footer_config()['contact_email'], $c['created_by'] ?? ''] as $address) {
        if (filter_var($address, FILTER_VALIDATE_EMAIL)) { $replyTo = $address; break; }
    }
    $m->send($c, $key, $_POST['subject'] ?? '', $_POST['message'] ?? '', $by, $staff, $replyTo);
    return 'Email sent.';
}

/** "Email" and "Disallow" for one participant, each folded away until wanted. */
function contest_person_tools(array $c, string $key, string $username, bool $staff, bool $locked): void
{
    $h = fn($v) => htmlspecialchars((string) $v);
    $m = new ContestModeration();
    $sent = $m->messages($c, $key);
    $hidden = fn(string $action) => CSRF::getInputField() . '<input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="member_id" value="' . $h($key) . '">';
    ?>
    <div class="jperson">
        <details><summary>Email <?= $h($username) ?><?= $sent ? ' (' . count($sent) . ' sent)' : '' ?></summary>
            <form method="POST"><?= $hidden('contest_mail') ?>
                <input type="text" name="subject" required maxlength="150" aria-label="Subject" placeholder="Subject">
                <textarea name="message" required rows="4" maxlength="4000" aria-label="Message" placeholder="Your question. It is sent by Engage, and you do not see their address."></textarea>
                <button class="btn-ghost sm">Send email</button>
            </form>
            <?php foreach ($sent as $s): ?><p class="jsent"><b><?= $h($s['subject']) ?></b> &middot; <?= $h(date('j M', strtotime($s['created_at'] . ' UTC'))) ?> by <?= $h($s['sent_by']) ?><br><?= nl2br($h($s['body'])) ?></p><?php endforeach; ?>
        </details>
        <?php if (!$locked && !$m->blockFor($c, $key, $username)): ?>
        <details><summary class="danger">Disallow</summary>
            <form method="POST"><?= $hidden('contest_block') ?>
                <input type="text" name="reason" required maxlength="500" aria-label="Reason" placeholder="Reason (seen by organisers and jury only)">
                <?php if ($staff): ?><label class="jcheck"><input type="checkbox" name="everywhere" value="1"> All writing contests, not only this one</label><?php endif; ?>
                <button class="btn-ghost sm" data-confirm="Disallow <?= $h($username) ?>? Their entries stop counting until they are allowed again.">Disallow participant</button>
            </form>
        </details>
        <?php endif; ?>
    </div>
    <?php
}

/** Who is disallowed in this contest, with "Allow again" where this viewer may. */
function contest_blocked_list(array $c, bool $staff, bool $locked): void
{
    $h = fn($v) => htmlspecialchars((string) $v);
    $rows = (new ContestModeration())->blocked($c);
    if (!$rows) return;
    echo '<h3 class="sec-title">Disallowed participants</h3><div class="tbl-wrap"><table class="tbl"><tr><th>Participant</th><th>Reason</th><th>By</th><th></th></tr>';
    foreach ($rows as $b) {
        $may = !$locked && ($staff || ($b['contest_id'] !== null && strncmp($b['blocked_by'], 'jury:', 5) === 0));
        echo '<tr><td>' . $h($b['username']) . ($b['contest_id'] === null ? '<br><small>All writing contests</small>' : '') . '</td><td>' . $h($b['reason']) . '</td><td>' . $h($b['blocked_by']) . '</td><td class="act">';
        if ($may) echo '<form method="POST">' . CSRF::getInputField() . '<input type="hidden" name="action" value="contest_allow"><input type="hidden" name="block_id" value="' . (int) $b['id'] . '"><button class="btn-ghost sm">Allow again</button></form>';
        echo '</td></tr>';
    }
    echo '</table></div>';
}
