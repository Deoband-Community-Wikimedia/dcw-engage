<?php
/** Organiser side of winner emails, used by both contest admin pages. */
require_once __DIR__ . '/../models/ContestClaim.php';

/** The 'notify' and 'claim_link' actions. Returns the message to show. */
function contest_winner_action(array $contest, string $action, int $winnerId, string $by): string
{
    $claims = new ContestClaim();
    foreach ((new ContestRewardModel())->winners((int) $contest['id']) as $w) {
        if ((int) $w['id'] !== $winnerId) continue;
        if ($action === 'notify') {
            return $claims->notify($contest, $w) ? 'Email sent to ' . $w['username'] . '.' : 'The email to ' . $w['username'] . ' could not be sent.';
        }
        // A link in an organiser's hands could redirect a prize, so only when we cannot email it ourselves.
        if ($claims->emailFor($w) !== '' || !ContestClaim::needsDetails($w)) throw new InvalidArgumentException('A link cannot be made for this winner.');
        require_once __DIR__ . '/mail/CoreMail.php';
        $_SESSION['claim_link'] = [$w['username'], $claims->issueLink($contest, $winnerId, CoreMail::appUrl())];
        AuditLog::activity('contest.claim_link', $contest['slug'], $w['label'] . ', ' . $w['username'], $by);
        return 'Link made. It is shown below once.';
    }
    throw new InvalidArgumentException('Invalid winner.');
}

function contest_winners_admin(array $winners): void
{
    if (!$winners) return;
    $h = fn($v) => htmlspecialchars((string) $v);
    $claims = new ContestClaim();
    if ($link = $_SESSION['claim_link'] ?? null) {
        unset($_SESSION['claim_link']);
        echo '<div class="fcard wide"><h3>Private link for ' . $h($link[0]) . '</h3><p>Send it only to this person, for example with Special:EmailUser. Never post it on a public page.</p>'
            . '<div class="field"><label for="claim-link">Link (works for ' . ContestClaim::LINK_DAYS . ' days)</label><input id="claim-link" type="text" readonly value="' . $h($link[1]) . '"></div></div>';
    }
    echo '<div class="tbl-wrap"><table class="tbl"><tr><th>Place</th><th>Winner</th><th>Prize status</th><th>Last emailed</th><th></th></tr>';
    foreach ($winners as $w) {
        $has = $claims->emailFor($w) !== '';
        $action = $has ? ['notify', empty($w['notified_at']) ? 'Send email' : 'Send again'] : (ContestClaim::needsDetails($w) ? ['claim_link', 'Get private link'] : null);
        echo '<tr><td>' . $h($w['label']) . '</td><td>' . $h($w['username']) . '</td><td>' . $h(ucfirst(str_replace('_', ' ', $w['status']))) . '</td><td>'
            . (empty($w['notified_at']) ? ($has ? 'Not yet' : 'No email address') : $h(ist_datetime($w['notified_at']))) . '</td><td class="act">';
        if ($action) echo '<form method="POST" class="inline">' . CSRF::getInputField() . '<input type="hidden" name="winner_id" value="' . (int) $w['id'] . '">'
            . '<button class="btn-ghost sm" name="action" value="' . $action[0] . '">' . $action[1] . '</button></form>';
        echo '</td></tr>';
    }
    echo '</table></div>';
}
