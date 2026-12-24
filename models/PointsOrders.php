<?php
/**
 * DCW Engage - orders: redeeming, refunds, dispatch and clean-up.
 * Part of PointsModel, moved out unchanged (#391). It uses PointsModel's $pdo, constants and private helpers.
 */
trait PointsOrders
{
    // ---- Redemptions ---------------------------------------------------------------------------
    //
    // An order is ONE row in redemptions: one GD- tracking ID, one address, one status, one parcel. Its goodies are
    // lines in redemption_items. Points are debited once for the whole order (ledger refund_id 0).
    // Part of an order can be refunded (a goody that is out of stock, say) while it is Requested or Ordered: that is a
    // row in redemption_refunds (units, points, reason) with its own ledger row (refund_id = that row's id), and
    // the rest of the order ships. When nothing is left the order becomes Cancelled by itself.
    // Each goody may have a "max per order" (goodies.max_per_order), counted across all its sizes.

    /** One goody, one unit: the old single-item call, now a cart of one. */
    public function redeem(string $memberId, int $goodyId, string $variant, array $shipping): array
    {
        return $this->redeemCart($memberId, [['goody_id' => $goodyId, 'variant' => $variant, 'qty' => 1]], $shipping);
    }

    /**
     * A member spends points on a cart. Prices, stock, limits and the balance are all read here, never taken from the
     * browser. All or nothing: one order and one debit, or no change at all.
     * @param list<array{goody_id:int, variant:string, qty:int}> $cart
     * @return array{ok:bool, error?:string, tracking_id?:string, units?:int}
     */
    public function redeemCart(string $memberId, array $cart, array $shipping): array
    {
        $want = [];   // "goodyId|variant" => the line, repeated lines merged
        foreach ($cart as $c) {
            if (!is_array($c)) continue;
            $gid = (int) ($c['goody_id'] ?? 0);
            $qty = (int) ($c['qty'] ?? 0);
            $var = trim((string) ($c['variant'] ?? ''));
            if ($gid < 1 || $qty < 1) continue;
            $k = $gid . '|' . $var;
            $want[$k] = ['goody_id' => $gid, 'variant' => $var, 'qty' => ($want[$k]['qty'] ?? 0) + $qty];
        }
        if (!$want) return ['ok' => false, 'error' => 'Your cart is empty.'];
        if (count($want) > self::MAX_LINES) return ['ok' => false, 'error' => 'Please keep an order to ' . self::MAX_LINES . ' different goodies or sizes.'];
        $units = [];  // goody id => units across all sizes
        foreach ($want as $w) $units[$w['goody_id']] = ($units[$w['goody_id']] ?? 0) + $w['qty'];

        // A per-member advisory lock: two simultaneous clicks queue up instead of both seeing the old balance.
        $lock = 'dcw_pts_' . md5($memberId);
        $got = $this->pdo->prepare('SELECT GET_LOCK(:l, 5)');
        $got->execute([':l' => $lock]);
        if ((int) $got->fetchColumn() !== 1) return ['ok' => false, 'error' => 'Please try again in a moment.'];

        try {
            $this->pdo->beginTransaction();
            $fail = function (string $msg): array {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                return ['ok' => false, 'error' => $msg];
            };
            try {
                // Stock is shared by every member, so lock the goody rows (in id order, so two carts cannot deadlock).
                $ids = array_keys($units);
                sort($ids);
                $in = implode(',', array_fill(0, count($ids), '?'));
                $st = $this->pdo->prepare("SELECT * FROM goodies WHERE id IN ($in) ORDER BY id FOR UPDATE");
                $st->execute($ids);
                $goodies = [];
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $g) $goodies[(int) $g['id']] = $g;

                $total = 0; $lines = []; $stocks = []; $touched = []; $unitCount = 0;
                foreach ($want as $w) {
                    $g = $goodies[$w['goody_id']] ?? null;
                    if (!$g || !(int) $g['is_active']) return $fail('A goody in your cart is no longer available. Please check your cart.');
                    $gid = (int) $g['id'];
                    $variants = $g['variants_json'] ? (json_decode((string) $g['variants_json'], true) ?: []) : [];
                    $variant = $w['variant'];
                    if ($variants) {
                        if (!in_array($variant, $variants, true)) return $fail('Please choose a size or option for ' . $g['name'] . '.');
                    } else {
                        $variant = '';
                    }
                    $label = self::itemLabel((string) $g['name'], $variant);
                    $cap = ($g['max_per_order'] ?? null) === null ? self::MAX_UNITS : (int) $g['max_per_order'];
                    if ($units[$gid] > $cap) return $fail('You can order at most ' . $cap . ' of "' . $g['name'] . '" in one order.');

                    if (!array_key_exists($gid, $stocks)) $stocks[$gid] = self::decodeStock($g['stock_json'] ?? null);
                    if ($stocks[$gid] !== null) {
                        $key = $variants ? $variant : self::STOCK_ALL;
                        $left = (int) ($stocks[$gid][$key] ?? 0);
                        if ($left < $w['qty']) {
                            return $fail($left < 1 ? 'Sorry, ' . $label . ' is out of stock. Nothing was spent.'
                                                   : 'Only ' . $left . ' of ' . $label . ' left. Nothing was spent.');
                        }
                        $stocks[$gid][$key] = $left - $w['qty'];
                        $touched[$gid] = true;
                    }
                    $each = (int) $g['points_cost'];
                    $total += $each * $w['qty'];
                    $unitCount += $w['qty'];
                    $lines[] = ['goody_id' => $gid, 'variant' => $variant, 'qty' => $w['qty'], 'points_each' => $each, 'name' => (string) $g['name']];
                }
                if ($this->balance($memberId) < $total) return $fail('You do not have enough points for this order. Nothing was spent.');

                foreach (array_keys($touched) as $gid) {
                    $this->pdo->prepare('UPDATE goodies SET stock_json = :s WHERE id = :id')
                        ->execute([':s' => json_encode($stocks[$gid], JSON_UNESCAPED_UNICODE), ':id' => $gid]);
                }

                $tracking = $this->insertRedemption($memberId, $total, $shipping);
                $rid = (int) $this->pdo->lastInsertId();
                $ins = $this->pdo->prepare('INSERT INTO redemption_items (redemption_id, goody_id, variant, qty, points_each) VALUES (:r, :g, :v, :q, :p)');
                foreach ($lines as $l) {
                    $ins->execute([':r' => $rid, ':g' => $l['goody_id'], ':v' => $l['variant'] !== '' ? $l['variant'] : null, ':q' => $l['qty'], ':p' => $l['points_each']]);
                }
                $summary = self::orderSummary($lines);
                $lg = $this->pdo->prepare("INSERT INTO points_ledger (member_id, points, entry_type, redemption_id, refund_id, reason, actor_email) VALUES (:m, :p, 'redemption', :r, 0, :why, :a)");
                $lg->execute([':m' => $memberId, ':p' => -$total, ':r' => $rid, ':why' => mb_substr('Redeemed: ' . $summary . ' (' . $tracking . ')', 0, 255), ':a' => $memberId]);
                $this->pdo->commit();
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) $this->pdo->rollBack();
                $this->log('redeemCart failed: ' . $e->getMessage());
                return ['ok' => false, 'error' => 'Could not place the order. Your points have not been spent.'];
            }
            // The member's own action, so the actor is the member (no staff account is involved).
            $this->audit('member ' . $memberId, 'goodies.redeem', $tracking, $summary . ', ' . $unitCount . ' unit(s), ' . $total . ' pts');
            $this->mailMember($memberId, 'sendOrderPlaced', [$tracking, array_map(fn($l) => ['name' => $l['name'], 'variant' => $l['variant'], 'qty' => $l['qty']], $lines), $total]);
            return ['ok' => true, 'tracking_id' => $tracking, 'units' => $unitCount];
        } finally {
            $rel = $this->pdo->prepare('SELECT RELEASE_LOCK(:l)');
            $rel->execute([':l' => $lock]);
        }
    }

    /** Inserts the order under a fresh public ID (GD- plus 8 characters, unrelated to the row id). */
    private function insertRedemption(string $memberId, int $cost, array $shipping): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';   // no 0/O or 1/I/L
        for ($try = 0; $try < 5; $try++) {
            $id = 'GD-';
            for ($i = 0; $i < 8; $i++) $id .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            try {
                $st = $this->pdo->prepare('INSERT INTO redemptions (tracking_id, member_id, goody_id, variant, points_spent, shipping_json) VALUES (:t, :m, NULL, NULL, :c, :s)');
                $st->execute([':t' => $id, ':m' => $memberId, ':c' => $cost, ':s' => json_encode($shipping, JSON_UNESCAPED_UNICODE)]);
                return $id;
            } catch (PDOException $e) {
                if ($try === 4 || (string) $e->getCode() !== '23000') throw $e;   // only retry a duplicate tracking ID
            }
        }
        throw new RuntimeException('Could not generate a tracking ID.');
    }

    /** "T-shirt (M) ×2": a goody, its size and (above one) the units. */
    public static function itemLabel(string $name, string $variant = '', int $qty = 1): string
    {
        return $name . ($variant !== '' ? ' (' . $variant . ')' : '') . ($qty > 1 ? ' ×' . $qty : '');
    }

    /** One line for an order: "T-shirt (M)", or "T-shirt (M) +2 more". Each item has name, variant and qty. */
    public static function orderSummary(array $items): string
    {
        $items = array_values($items);
        if (!$items) return 'Order';
        $first = self::itemLabel((string) $items[0]['name'], (string) ($items[0]['variant'] ?? ''), (int) ($items[0]['qty'] ?? 1));
        return count($items) > 1 ? $first . ' +' . (count($items) - 1) . ' more' : $first;
    }

    /**
     * Adds to each order: 'items' (name, variant, qty, qty_refunded, qty_open, points_each, stock_left, refunds),
     * 'goody_name' (a one-line summary, kept so older pages keep working), 'refunded_points' and 'net_points'.
     */
    private function attachItems(array $rows): array
    {
        if (!$rows) return [];
        $ids = array_map(fn($r) => (int) $r['id'], $rows);
        $in = implode(',', array_fill(0, count($ids), '?'));

        $it = $this->pdo->prepare("SELECT i.id, i.redemption_id, i.goody_id, i.variant, i.qty, i.qty_refunded, i.points_each,
                                          g.name, g.variants_json, g.stock_json
                                     FROM redemption_items i JOIN goodies g ON g.id = i.goody_id
                                    WHERE i.redemption_id IN ($in) ORDER BY i.id");
        $it->execute($ids);
        $items = [];
        foreach ($it->fetchAll(PDO::FETCH_ASSOC) as $i) {
            $stock = self::decodeStock($i['stock_json'] ?? null);
            $hasVariants = !empty($i['variants_json']) && (json_decode((string) $i['variants_json'], true) ?: []);
            $i['id'] = (int) $i['id'];
            $i['qty'] = (int) $i['qty'];
            $i['qty_refunded'] = (int) $i['qty_refunded'];
            $i['qty_open'] = max(0, $i['qty'] - $i['qty_refunded']);
            $i['points_each'] = (int) $i['points_each'];
            $i['stock_left'] = $stock === null ? null : (int) ($stock[$hasVariants ? (string) ($i['variant'] ?? '') : self::STOCK_ALL] ?? 0);
            $i['refunds'] = [];
            unset($i['variants_json'], $i['stock_json']);
            $items[(int) $i['redemption_id']][$i['id']] = $i;
        }

        $rf = $this->pdo->prepare("SELECT id, redemption_id, item_id, qty, points, reason, created_at FROM redemption_refunds WHERE redemption_id IN ($in) ORDER BY id");
        $rf->execute($ids);
        $refunded = [];
        foreach ($rf->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $rid = (int) $f['redemption_id'];
            $refunded[$rid] = ($refunded[$rid] ?? 0) + (int) $f['points'];
            if (isset($items[$rid][(int) $f['item_id']])) $items[$rid][(int) $f['item_id']]['refunds'][] = $f;
        }

        foreach ($rows as &$r) {
            $rid = (int) $r['id'];
            $list = array_values($items[$rid] ?? []);
            $r['items'] = $list;
            $r['goody_name'] = self::orderSummary($list);
            $r['refunded_points'] = (int) ($refunded[$rid] ?? 0);
            $r['net_points'] = max(0, (int) $r['points_spent'] - $r['refunded_points']);
        }
        unset($r);
        return $rows;
    }

    public function redemptionsForMember(string $memberId): array
    {
        $st = $this->pdo->prepare(
            'SELECT r.id, r.tracking_id, r.points_spent, r.status, r.created_at,
                    r.delivery_method, r.courier, r.awb, r.tracking_url, r.handover_note
             FROM redemptions r
             WHERE r.member_id = :m ORDER BY r.id DESC LIMIT 50'
        );
        $st->execute([':m' => $memberId]);
        return $this->attachItems($st->fetchAll(PDO::FETCH_ASSOC));
    }

    /** For the reviewer queue. $status = '' means every status. */
    public function redemptionQueue(string $status = ''): array
    {
        $sql = 'SELECT r.* FROM redemptions r';
        $args = [];
        if ($status !== '' && isset(self::REDEMPTION_FLOW[$status])) { $sql .= ' WHERE r.status = :s'; $args[':s'] = $status; }
        $st = $this->pdo->prepare($sql . ' ORDER BY r.id DESC LIMIT 200');
        $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) $r['shipping'] = $r['shipping_json'] ? (json_decode((string) $r['shipping_json'], true) ?: []) : [];
        unset($r);
        return $this->attachItems($rows);
    }

    /** The lines of an order for an email: name, variant, qty (only what is still open when $onlyOpen). */
    private function emailLines(int $redemptionId, bool $onlyOpen): array
    {
        $st = $this->pdo->prepare('SELECT g.name, i.variant, i.qty, i.qty_refunded FROM redemption_items i JOIN goodies g ON g.id = i.goody_id WHERE i.redemption_id = :r ORDER BY i.id');
        $st->execute([':r' => $redemptionId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $i) {
            $q = $onlyOpen ? (int) $i['qty'] - (int) $i['qty_refunded'] : (int) $i['qty'];
            if ($q < 1) continue;
            $out[] = ['name' => (string) $i['name'], 'variant' => (string) ($i['variant'] ?? ''), 'qty' => $q];
        }
        return $out;
    }

    private function refundedTotal(int $redemptionId): int
    {
        $st = $this->pdo->prepare('SELECT COALESCE(SUM(points), 0) FROM redemption_refunds WHERE redemption_id = :r');
        $st->execute([':r' => $redemptionId]);
        return (int) $st->fetchColumn();
    }

    /** The still-open lines of an order, locked, in goody order (so stock locks follow the same order as redeemCart). */
    private function openItems(int $redemptionId): array
    {
        $st = $this->pdo->prepare('SELECT id, goody_id, variant, qty, qty_refunded, points_each, (qty - qty_refunded) AS qty_open
                                     FROM redemption_items WHERE redemption_id = :r AND qty > qty_refunded ORDER BY goody_id, id FOR UPDATE');
        $st->execute([':r' => $redemptionId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Refund $qty units of one line, INSIDE an open transaction that already holds the order's row lock.
     * Writes the refund row, bumps qty_refunded, writes the ledger credit and (when $restock) puts the units back
     * in stock. Returns the points refunded.
     */
    private function refundInTx(array $item, int $qty, string $reason, bool $restock, string $actorEmail, array $order): int
    {
        $points = $qty * (int) $item['points_each'];
        $this->pdo->prepare('INSERT INTO redemption_refunds (redemption_id, item_id, qty, points, reason, restocked, refunded_by) VALUES (:r, :i, :q, :p, :why, :rs, :by)')
            ->execute([':r' => $order['id'], ':i' => $item['id'], ':q' => $qty, ':p' => $points, ':why' => mb_substr($reason, 0, 255), ':rs' => $restock ? 1 : 0, ':by' => $actorEmail]);
        $refundId = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('UPDATE redemption_items SET qty_refunded = qty_refunded + :q WHERE id = :id')->execute([':q' => $qty, ':id' => $item['id']]);

        $g = $this->pdo->prepare('SELECT name, stock_json FROM goodies WHERE id = :id' . ($restock ? ' FOR UPDATE' : ''));
        $g->execute([':id' => $item['goody_id']]);
        $goody = $g->fetch(PDO::FETCH_ASSOC) ?: ['name' => 'goody', 'stock_json' => null];

        $label = self::itemLabel((string) $goody['name'], (string) ($item['variant'] ?? ''), $qty);
        $this->pdo->prepare("INSERT INTO points_ledger (member_id, points, entry_type, redemption_id, refund_id, reason, actor_email) VALUES (:m, :p, 'refund', :r, :f, :why, :a)")
            ->execute([':m' => $order['member_id'], ':p' => $points, ':r' => $order['id'], ':f' => $refundId,
                       ':why' => mb_substr('Refund: ' . $order['tracking_id'] . ' (' . $label . ')', 0, 255), ':a' => $actorEmail]);

        if ($restock) {
            $stock = self::decodeStock($goody['stock_json']);
            if ($stock !== null) {
                $key = (string) ($item['variant'] ?? '') !== '' ? (string) $item['variant'] : self::STOCK_ALL;
                if (array_key_exists($key, $stock)) {
                    $stock[$key] += $qty;
                    $this->pdo->prepare('UPDATE goodies SET stock_json = :s WHERE id = :id')
                        ->execute([':s' => json_encode($stock, JSON_UNESCAPED_UNICODE), ':id' => $item['goody_id']]);
                }
            }
        }
        return $points;
    }

    /**
     * Refund some or all units of one order line (for example the goody is out of stock) and let the rest of the
     * order ship. Only while the order is Requested or Ordered. $restock puts the units back in stock: leave it off
     * when the reason is that they are out of stock. When the last open unit is refunded the order becomes Cancelled.
     * The member is emailed after the change is saved ('email' says whether it went; null = could not tell).
     * @return array{ok:bool, error?:string, points?:int, cancelled?:bool, email?:bool}
     */
    public function refundItem(int $itemId, int $qty, string $reason, bool $restock, string $actorEmail): array
    {
        $reason = trim($reason);
        if ($reason === '') return ['ok' => false, 'error' => 'Give a reason. The member reads it.'];
        if (mb_strlen($reason) > 255) return ['ok' => false, 'error' => 'Please keep the reason under 255 characters.'];

        $st = $this->pdo->prepare('SELECT redemption_id FROM redemption_items WHERE id = :id');
        $st->execute([':id' => $itemId]);
        $rid = (int) $st->fetchColumn();
        if ($rid < 1) return ['ok' => false, 'error' => 'That item no longer exists.'];

        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare('SELECT * FROM redemptions WHERE id = :id FOR UPDATE');
            $st->execute([':id' => $rid]);
            $order = $st->fetch(PDO::FETCH_ASSOC);
            if (!$order || !in_array($order['status'], ['Requested', 'Ordered'], true)) {
                $this->pdo->rollBack();
                return ['ok' => false, 'error' => 'Items can only be refunded before the order is shipped.'];
            }
            $st = $this->pdo->prepare('SELECT id, goody_id, variant, qty, qty_refunded, points_each, (qty - qty_refunded) AS qty_open FROM redemption_items WHERE id = :id AND redemption_id = :r FOR UPDATE');
            $st->execute([':id' => $itemId, ':r' => $rid]);
            $item = $st->fetch(PDO::FETCH_ASSOC);
            if (!$item || $qty < 1 || $qty > (int) $item['qty_open']) {
                $this->pdo->rollBack();
                return ['ok' => false, 'error' => 'Choose how many units to refund (1 to ' . (int) ($item['qty_open'] ?? 0) . ').'];
            }
            $points = $this->refundInTx($item, $qty, $reason, $restock, $actorEmail, $order);
            $left = $this->pdo->prepare('SELECT COALESCE(SUM(qty - qty_refunded), 0) FROM redemption_items WHERE redemption_id = :r');
            $left->execute([':r' => $rid]);
            $cancelled = (int) $left->fetchColumn() === 0;
            if ($cancelled) $this->pdo->prepare("UPDATE redemptions SET status = 'Cancelled' WHERE id = :id")->execute([':id' => $rid]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('refundItem failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not refund the item.'];
        }

        $this->audit($actorEmail, 'goodies.redemption_refund', (string) $order['tracking_id'],
            $qty . ' unit(s), ' . $points . ' pts' . ($restock ? ', back in stock' : '') . ': ' . mb_substr($reason, 0, 150) . ($cancelled ? ' (order now cancelled)' : ''));

        if ($cancelled) {
            $email = $this->mailMember((string) $order['member_id'], 'sendOrderCancelled', [(string) $order['tracking_id'], $this->emailLines($rid, false), $this->refundedTotal($rid)]);
        } else {
            $n = $this->pdo->prepare('SELECT g.name, i.variant FROM redemption_items i JOIN goodies g ON g.id = i.goody_id WHERE i.id = :id');
            $n->execute([':id' => $itemId]);
            $row = $n->fetch(PDO::FETCH_ASSOC) ?: ['name' => 'item', 'variant' => ''];
            $email = $this->mailMember((string) $order['member_id'], 'sendOrderRefunded',
                [(string) $order['tracking_id'], [['name' => (string) $row['name'], 'variant' => (string) ($row['variant'] ?? ''), 'qty' => $qty]], $points]);
        }
        return ['ok' => true, 'points' => $points, 'cancelled' => $cancelled, 'email' => $email];
    }

    /**
     * Move a redemption along. Cancelling refunds every unit still open (and puts them back in stock).
     * To refund only part of an order use refundItem().
     *
     * Marking an order Shipped needs $dispatch, because the member is told how it is coming:
     *   method           'courier' or 'hand'
     *   courier, awb     required for a courier (awb is the courier's consignment number, not our GD- ID)
     *   tracking_url     optional link from the courier's site (http or https)
     *   handover_note    required by hand: who hands it over, where and when
     * The member is emailed after the status is saved (shipped, cancelled). A failed email never undoes the move;
     * 'email' in the result says whether it went (null = no email for this move), and resendDispatchEmail() tries again.
     * @return array{ok:bool, error?:string, email?:?bool}
     */
    public function setRedemptionStatus(int $id, string $to, string $actorEmail, array $dispatch = []): array
    {
        $this->pdo->beginTransaction();
        try {
            $st = $this->pdo->prepare('SELECT * FROM redemptions WHERE id = :id FOR UPDATE');
            $st->execute([':id' => $id]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            if (!$r || !in_array($to, self::REDEMPTION_FLOW[$r['status']] ?? [], true)) {
                $this->pdo->rollBack();
                return ['ok' => false, 'error' => 'That status change is not allowed.'];
            }

            $d = null;
            if ($to === 'Shipped') {
                $d = self::cleanDispatch($dispatch);
                if (isset($d['error'])) {
                    $this->pdo->rollBack();
                    return ['ok' => false, 'error' => $d['error']];
                }
                $this->pdo->prepare(
                    'UPDATE redemptions SET status = :s, delivery_method = :m, courier = :c, awb = :a, tracking_url = :u,
                            handover_note = :h, dispatched_by = :by, dispatched_at = :at, email_sent_at = NULL WHERE id = :id'
                )->execute([':s' => $to, ':m' => $d['method'], ':c' => $d['courier'], ':a' => $d['awb'], ':u' => $d['tracking_url'],
                            ':h' => $d['handover_note'], ':by' => $actorEmail, ':at' => gmdate('Y-m-d H:i:s'), ':id' => $id]);
            } else {
                $this->pdo->prepare('UPDATE redemptions SET status = :s WHERE id = :id')->execute([':s' => $to, ':id' => $id]);
            }

            if ($to === 'Cancelled') {
                foreach ($this->openItems($id) as $it) {
                    $this->refundInTx($it, (int) $it['qty_open'], 'Order cancelled', true, $actorEmail, $r);
                }
            }
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            $this->log('setRedemptionStatus failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'Could not update the order.'];
        }
        $detail = $r['status'] . ' -> ' . $to;
        if ($d) $detail .= $d['method'] === 'hand' ? ' (by hand: ' . $d['handover_note'] . ')' : ' (' . $d['courier'] . ' ' . $d['awb'] . ')';
        $this->audit($actorEmail, 'goodies.redemption_' . strtolower($to), (string) $r['tracking_id'], $detail);

        $email = null;
        if ($to === 'Shipped') {
            $email = $this->sendDispatchEmail($id);
        } elseif ($to === 'Cancelled') {
            $email = $this->mailMember((string) $r['member_id'], 'sendOrderCancelled', [(string) $r['tracking_id'], $this->emailLines($id, false), $this->refundedTotal($id)]);
        }
        return ['ok' => true, 'email' => $email];
    }

    /** Checks and trims the dispatch details. Returns the clean fields, or ['error' => ...]. */
    public static function cleanDispatch(array $in): array
    {
        $method = (string) ($in['method'] ?? '');
        $c = trim((string) ($in['courier'] ?? ''));
        $a = trim((string) ($in['awb'] ?? ''));
        $u = trim((string) ($in['tracking_url'] ?? ''));
        $h = trim((string) ($in['handover_note'] ?? ''));

        if ($method === 'courier') {
            if ($c === '' || $a === '') return ['error' => 'Enter the courier and the consignment (AWB) number.'];
            if (mb_strlen($c) > 60 || mb_strlen($a) > 80) return ['error' => 'The courier name or AWB number is too long.'];
            if ($u !== '' && (!preg_match('#^https?://\S+$#i', $u) || mb_strlen($u) > 500)) return ['error' => 'The tracking link must start with http:// or https://.'];
            return ['method' => 'courier', 'courier' => $c, 'awb' => $a, 'tracking_url' => $u !== '' ? $u : null, 'handover_note' => null];
        }
        if ($method === 'hand') {
            if ($h === '') return ['error' => 'Say who is handing it over, and where or when.'];
            if (mb_strlen($h) > 255) return ['error' => 'Please keep the hand-over details under 255 characters.'];
            return ['method' => 'hand', 'courier' => null, 'awb' => null, 'tracking_url' => null, 'handover_note' => $h];
        }
        return ['error' => 'Choose how it is being sent: courier or by hand.'];
    }

    /** Email the member how their order is coming (the units still open). Records email_sent_at on success. Returns whether it went out. */
    private function sendDispatchEmail(int $id): bool
    {
        $st = $this->pdo->prepare('SELECT * FROM redemptions WHERE id = :id');
        $st->execute([':id' => $id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r || !$r['delivery_method']) return false;

        $ok = $this->mailMember((string) $r['member_id'], 'sendOrderDispatched', [
            (string) $r['tracking_id'], $this->emailLines($id, true), (string) $r['delivery_method'],
            (string) ($r['courier'] ?? ''), (string) ($r['awb'] ?? ''), (string) ($r['tracking_url'] ?? ''), (string) ($r['handover_note'] ?? ''),
        ]);
        if ($ok) $this->pdo->prepare('UPDATE redemptions SET email_sent_at = :t WHERE id = :id')->execute([':t' => gmdate('Y-m-d H:i:s'), ':id' => $id]);
        return $ok;
    }

    /** "Send email again" for an order that was shipped but whose email did not go out. */
    public function resendDispatchEmail(int $id, string $actorEmail): array
    {
        $st = $this->pdo->prepare('SELECT status, delivery_method, tracking_id FROM redemptions WHERE id = :id');
        $st->execute([':id' => $id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r || !$r['delivery_method'] || !in_array($r['status'], ['Shipped', 'Delivered'], true)) {
            return ['ok' => false, 'error' => 'That order has not been shipped yet.'];
        }
        if (!$this->sendDispatchEmail($id)) return ['ok' => false, 'error' => 'The email could not be sent. Check the mail settings and try again.'];
        $this->audit($actorEmail, 'goodies.dispatch_email', (string) $r['tracking_id'], 'Dispatch email sent again');
        return ['ok' => true];
    }

    /**
     * Email a member through the Mailer facade ($method is a Mailer::sendX name; the member's email and name
     * are looked up from the members table and put first). Best effort: returns false when nothing went out.
     */
    private function mailMember(string $memberId, string $method, array $args): bool
    {
        try {
            if (!class_exists('Mailer', false)) require_once __DIR__ . '/../includes/mailer.php';   // tests define their own
            if (!class_exists('Mailer') || !method_exists('Mailer', $method)) return false;
            $st = $this->pdo->prepare('SELECT email, full_name FROM members WHERE member_id = :m ORDER BY id DESC LIMIT 1');
            $st->execute([':m' => $memberId]);
            $m = $st->fetch(PDO::FETCH_ASSOC);
            if (!$m || trim((string) $m['email']) === '') return false;
            return (bool) Mailer::$method((string) $m['email'], (string) $m['full_name'], ...$args);
        } catch (Throwable $e) {
            $this->log('email ' . $method . ' failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * For the retention cron: removes shipping details from orders that are finished (Delivered or
     * Cancelled) and untouched for $days days. Wire it into your existing cron/ scrubbing job.
     *
     * With $dryRun = true nothing is changed: it returns how many orders a real run would clear.
     */
    public function scrubShipping(int $days = 30, bool $dryRun = false): int
    {
        $where = "shipping_json IS NOT NULL AND status IN ('Delivered','Cancelled')
               AND updated_at < (NOW() - INTERVAL " . max(1, (int) $days) . ' DAY)';
        if ($dryRun) {
            return (int) $this->pdo->query('SELECT COUNT(*) FROM redemptions WHERE ' . $where)->fetchColumn();
        }
        $st = $this->pdo->prepare('UPDATE redemptions SET shipping_json = NULL WHERE ' . $where);
        $st->execute();
        return $st->rowCount();
    }
}
