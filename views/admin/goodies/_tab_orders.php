<?php /* The "orders" tab. Part of views/admin/goodies.php, moved out unchanged. */ ?>

    <nav class="gd-nav" aria-label="Filter orders">
        <?php foreach (array_merge([''], array_keys(PointsModel::REDEMPTION_FLOW)) as $s): ?>
            <a href="/admin/goodies?tab=redemptions<?= $s !== '' ? '&amp;status=' . rawurlencode($s) : '' ?>"<?= $statusFilter === $s ? ' class="on"' : '' ?>><?= $s === '' ? 'All' : htmlspecialchars($s) ?></a>
        <?php endforeach; ?>
    </nav>

    <section class="gd-card">
        <?php if (!$orders): ?>
            <div class="gd-empty">No orders here.</div>
        <?php else: foreach ($orders as $o): $ship = $o['shipping']; ?>
            <div class="gd-row">
                <div>
                    <strong><?= htmlspecialchars($o['goody_name']) ?> · <?= (int) $o['net_points'] ?> pts<?= (int) $o['refunded_points'] > 0 ? ' (' . (int) $o['refunded_points'] . ' refunded)' : '' ?></strong>
                    <p><code><?= htmlspecialchars((string) $o['tracking_id']) ?></code> · Member <?= htmlspecialchars((string) $o['member_id']) ?> · <?= htmlspecialchars($when($o['created_at'])) ?> · <strong><?= htmlspecialchars((string) $o['status']) ?></strong></p>
                    <?php if ($ship): ?>
                        <p>Ship to <?= htmlspecialchars((string) ($ship['name'] ?? '')) ?>, <?= htmlspecialchars((string) ($ship['phone'] ?? '')) ?> · <?= nl2br(htmlspecialchars((string) ($ship['address'] ?? ''))) ?></p>
                    <?php elseif (in_array($o['status'], ['Delivered', 'Cancelled'], true)): ?>
                        <p>Shipping details cleared.</p>
                    <?php endif; ?>
                    <?php goodies_order_info($o); ?>
                    <?php goodies_order_items($o); ?>
                </div>
                <div>
                    <?php goodies_order_actions($o); ?>
                </div>
            </div>
        <?php endforeach; endif; ?>
    </section>
