<?php
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../includes/amount_helpers.php';
require_once __DIR__ . '/../../models/ContestRewardModel.php';
requireRole(['finance', 'owner']);
$rm = new ContestRewardModel(); $error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) engage_error('This page expired. Go back, reload it and try again.', 403);
    Auth::requireSensitiveAuth();   // paying a prize: asks for the password unless recently confirmed (before the token is used)
    try {
        if (CSRF::consumeSubmitToken($_POST['submit_token'] ?? '')) {
            $id = (int) $_POST['winner_id'];
            foreach ($rm->financeQueue() as $w) {
                if ((int) $w['id'] === $id && (Auth::isOwnEmail($w['email']) || Auth::isOwnEmail($w['member_email']))) throw new InvalidArgumentException('This is your own prize, so another finance member needs to pay it.');
            }
            $rm->markPaid($id, (string) $_POST['reference'], currentAdminIdentifier());
        }
        header('Location: /finance/contest-prizes');
        exit;
    } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
}
$h = fn($v) => htmlspecialchars((string) $v);
engage_header(['page' => 'contest-prizes', 'title' => 'Contest prizes', 'lead' => 'Pay cash prizes and send vouchers.', 'wide' => true, 'back' => ['Finance queue', '/finance']]);
if ($error) echo '<div class="alert error">' . $h($error) . '</div>';
$queue = $rm->financeQueue();
if (!$queue) echo '<div class="empty-note">No prizes awaiting payment.</div>';
foreach ($queue as $w): ?>
<div class="qcard pay">
    <div class="qhead"><h3><?= $h($w['full_name']) ?></h3><span class="qamount"><?= $h(rupees_label((int) $w['amount_paise'])) ?></span></div>
    <div class="kv"><div><span>Contest</span><strong><?= $h($w['contest']) ?>, <?= $h($w['label']) ?></strong></div>
        <?php if ($w['prize_type'] === 'voucher'): ?><div><span>Voucher</span><strong><?= $h($w['voucher_brand'] ?: 'Waiting for the winner to choose') ?></strong></div>
        <div><span>Send voucher to</span><strong><?= $h($w['voucher_brand'] ? $w['email'] : 'Waiting for the winner') ?></strong></div>
        <?php else: ?><div><span>UPI ID</span><strong><?= $h($w['upi_id'] ?: 'Waiting for the winner') ?></strong></div><?php endif; ?></div>
    <?php if ($w['status'] === 'ready' && ($w['prize_type'] === 'cash' || $w['voucher_brand'])): ?>
    <form method="POST" class="qform"><?= CSRF::getInputField() ?><?= CSRF::getSubmitField() ?><input type="hidden" name="winner_id" value="<?= (int) $w['id'] ?>">
        <input type="text" name="reference" required maxlength="255" aria-label="Payment reference" placeholder="<?= $w['prize_type'] === 'cash' ? 'Full UTR / bank reference ID' : $h($w['voucher_brand']) . ' order ID (never the voucher code)' ?>">
        <div class="qactions"><button class="btn-ok">Mark sent</button></div></form>
    <?php endif; ?>
</div>
<?php endforeach;
$paid = $rm->paid();
if ($paid): ?>
<h2 class="sec-title">Paid prizes</h2>
<div class="tbl-wrap"><table class="tbl"><tr><th>Winner</th><th>Contest</th><th class="num">Amount</th><th>Paid as</th><th>Paid on</th><th></th></tr>
<?php foreach ($paid as $w): ?><tr><td><?= $h($w['full_name']) ?></td><td><?= $h($w['contest'] . ', ' . $w['label']) ?></td><td class="num"><?= $h(rupees_label((int) $w['amount_paise'])) ?></td>
    <td><?= $h($w['prize_type'] === 'voucher' ? trim($w['voucher_brand'] . ' voucher') : 'UPI') ?></td><td><?= $h(ist_datetime($w['paid_at'])) ?></td>
    <td class="act"><a href="/finance/contest-prizes/receipt/<?= (int) $w['id'] ?>">Download receipt</a></td></tr><?php endforeach; ?></table></div>
<?php endif; engage_footer(); ?>
