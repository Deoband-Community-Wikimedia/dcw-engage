<?php
/** Shared by the writing and photo contest results: winner cards, and the winner's own prize details form. */

/** Who the visitor may save details for on winner row $w, or null. */
function contest_prize_owner(array $w, ?array $claim, ?array $u, ?array $member): ?string
{
    if ($claim && (int) $claim['id'] === (int) $w['id']) return (string) $w['member_id'];
    foreach ([$member['member_id'] ?? null, $u['key'] ?? null] as $key) {
        if ($key !== null && (string) $key === (string) $w['member_id']) return (string) $key;
    }
    return null;
}

/** Handles the 'upi' and 'email' actions. */
function contest_prize_save(ContestRewardModel $rm, array $winners, ?array $claim, ?array $u, ?array $member): void
{
    foreach ($winners as $w) {
        if ((int) $w['id'] !== (int) ($_POST['winner_id'] ?? 0)) continue;
        $key = contest_prize_owner($w, $claim, $u, $member);
        if ($key === null) break;
        if (($_POST['action'] ?? '') === 'upi') $rm->saveUpi((int) $w['id'], $key, (string) ($_POST['upi'] ?? ''));
        else $rm->saveEmail((int) $w['id'], $key, (string) ($_POST['email'] ?? ''));
        $_SESSION['cflash'] = 'Your prize details are saved.';
        return;
    }
    throw new InvalidArgumentException('That link has expired. Ask the organisers to send a new one.');
}

/** A banner with the form, for each prize that belongs to the visitor. */
function contest_prize_banners(array $winners, ?array $claim, ?array $u, ?array $member, callable $prize): void
{
    $h = fn($v) => htmlspecialchars((string) $v);
    foreach ($winners as $w) {
        $key = contest_prize_owner($w, $claim, $u, $member);
        if ($key === null || $w['status'] === 'no_payment') continue;
        $cash = $w['prize_type'] === 'cash';
        $asksEmail = !$cash && strncmp($key, 'wm-', 3) === 0;
        echo '<div class="action-banner prize-claim"><strong>' . $h($w['label'] . ': ' . $prize($w)) . '</strong>';
        if ($w['status'] === 'paid') echo '<span>Sent.</span>';
        elseif ($cash || $asksEmail) {
            $name = $cash ? 'upi' : 'email';
            $label = $cash ? 'Your UPI ID' : 'Email for your voucher';
            $value = $cash ? $w['upi_id'] : ($w['email'] ?: ($claim ? (new ContestClaim())->emailFor($w) : ($u['email'] ?? '')));
            echo '<form method="POST" class="qform">' . CSRF::getInputField()
                . '<input type="hidden" name="action" value="' . $name . '"><input type="hidden" name="winner_id" value="' . (int) $w['id'] . '">'
                . '<label for="prize-' . (int) $w['id'] . '">' . $label . '</label>'
                . '<input type="text" id="prize-' . (int) $w['id'] . '" name="' . $name . '" required value="' . $h($value) . '">'
                . '<button class="btn-ok">Save</button></form>';
        } else echo '<span>Your voucher will be emailed to your member email.</span>';
        echo '</div>';
    }
}

/** Winner cards in place order. Photo results also carry thumb_url, page_url, title and licence. */
function contest_winner_cards(array $winners, callable $prize): void
{
    $h = fn($v) => htmlspecialchars((string) $v);
    echo '<h2 class="sec-title">Winners</h2><ol class="winners">';
    foreach ($winners as $w) {
        echo '<li' . ((int) $w['position'] === 1 ? ' class="first"' : '') . '>';
        if (!empty($w['thumb_url'])) {
            echo '<a href="' . $h($w['page_url']) . '" target="_blank" rel="noopener"><img loading="lazy" src="' . $h($w['thumb_url'])
                . '" alt="' . $h(preg_replace('/^File:|\.\w+$/', '', $w['title'])) . '"></a>';
        }
        echo '<div><span>' . $h($w['label']) . '</span><strong dir="auto">' . $h($w['username']) . '</strong><em>' . $h($prize($w)) . '</em>';
        if (!empty($w['licence'])) echo '<small>' . $h($w['licence']) . '</small>';
        echo '</div></li>';
    }
    echo '</ol>';
}
