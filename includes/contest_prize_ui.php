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
        else $rm->saveVoucher((int) $w['id'], $key, (string) ($_POST['brand'] ?? ''), (string) ($_POST['email'] ?? ''));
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
        echo '<div class="action-banner prize-claim"><strong>' . $h($w['label'] . ': ' . $prize($w)) . '</strong>';
        if ($w['status'] === 'paid') echo '<span>Sent.</span>';
        else {
            $id = (int) $w['id'];
            $name = $cash ? 'upi' : 'email';
            $value = $cash ? $w['upi_id'] : ($w['email'] ?: ($claim && (int) $claim['id'] === $id ? (new ContestClaim())->emailFor($w) : ($member['email'] ?? $u['email'] ?? '')));
            echo '<form method="POST" class="qform">' . CSRF::getInputField()
                . '<input type="hidden" name="action" value="' . $name . '"><input type="hidden" name="winner_id" value="' . $id . '">';
            if (!$cash) {
                echo '<label for="brand-' . $id . '">Voucher</label><select id="brand-' . $id . '" name="brand" required><option value="">Choose one</option>';
                foreach (ContestRewardModel::VOUCHERS as $brand) echo '<option' . ($w['voucher_brand'] === $brand ? ' selected' : '') . '>' . $h($brand) . '</option>';
                echo '</select>';
            }
            echo '<label for="prize-' . $id . '">' . ($cash ? 'Your UPI ID' : 'Email for your voucher') . '</label>'
                . '<input type="' . ($cash ? 'text' : 'email') . '" id="prize-' . $id . '" name="' . $name . '" required value="' . $h($value) . '">'
                . '<button class="btn-ok">Save</button></form>';
        }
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
