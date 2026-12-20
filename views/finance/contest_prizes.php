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
    Auth::requireRecentAuth();   // paying a prize: a sign-in or password confirmation from the last 15 minutes (before the token is used)
    try {
        if (CSRF::consumeSubmitToken($_POST['submit_token'] ?? '')) {
            $id = (int) $_POST['winner_id'];
            foreach ($rm->financeQueue() as $w) {
                if ((int) $w['id'] === $id && Auth::isOwnEmail($w['email'])) throw new InvalidArgumentException('This is your own prize, so another finance member needs to pay it.');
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
        <?php if ($w['prize_type'] === 'voucher'): ?><div><span>Send voucher to</span><strong><?= $h($w['email'] ?: 'Waiting for the winner to add an email') ?></strong></div>
        <?php else: ?><div><span>UPI ID</span><strong><?= $h($w['upi_id'] ?: 'Waiting for the winner') ?></strong></div><?php endif; ?></div>
    <?php if ($w['status'] === 'ready' && ($w['prize_type'] === 'cash' || $w['email'])): ?>
    <form method="POST" class="qform"><?= CSRF::getInputField() ?><?= CSRF::getSubmitField() ?><input type="hidden" name="winner_id" value="<?= (int) $w['id'] ?>">
        <input type="text" name="reference" required maxlength="255" placeholder="<?= $w['prize_type'] === 'cash' ? 'UTR / transaction ID' : 'Voucher order reference (never the code)' ?>">
        <div class="qactions"><button class="btn-ok">Mark sent</button></div></form>
    <?php endif; ?>
</div>
<?php endforeach; engage_footer(); ?>
