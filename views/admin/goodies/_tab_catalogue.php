<?php /* The "catalogue" tab. Part of views/admin/goodies.php, moved out unchanged. */ ?>

    <details class="gd-add u-margin-0-0-22px">
        <summary>＋ Add a goody</summary>
        <section class="gd-card">
            <form method="POST" action="/admin/goodies?tab=catalogue" class="gd-form" enctype="multipart/form-data">
                <?= CSRF::getInputField() ?>
                <input type="hidden" name="do" value="save_goody">
                <label>Name<input type="text" name="name" required maxlength="120"></label>
                <label>Cost (points)<input type="number" name="points_cost" min="1" max="100000" required></label>
                <label>Sizes or options<small>Comma separated, optional</small><input type="text" name="variants" placeholder="S, M, L, XL"></label>
                <label>Max per order<small>Blank = no limit. Big items 1, smaller items 2.</small><input type="number" name="max_per_order" min="1" max="99" placeholder="e.g. 1"></label>
                <label class="wide">Description<input type="text" name="description" maxlength="500"></label>
                <?php $gdImages(null); ?>
                <?php $gdStock(null); ?>
                <div class="ac-flags"><label class="gd-tg"><input type="checkbox" name="is_active" value="1" checked> Show to members</label></div>
                <div class="ac-foot"><button type="submit" class="gd-btn">Add goody</button></div>
            </form>
        </section>
    </details>

    <p class="gd-info">Members only see goodies that are switched on. Changing a cost never affects orders already placed. With <strong>Track stock</strong> on, each order takes its units from stock and a cancelled order puts them back. <strong>Max per order</strong> caps the units of a goody in one order, across all its sizes. The first picture of a goody is its cover on the member page; without a picture members see a coloured initial.</p>

    <section>
        <h4 class="u-margin-0-0-10px-font-size-15px">Catalogue <span class="u-color-var-muted-font-weight-8b8fb7"><?= count($goodies) ?></span></h4>
        <?php if (!$goodies): ?><div class="gd-empty gd-card">No goodies yet. Add the first one above.</div><?php endif; ?>
        <?php foreach ($goodies as $g): $on = (int) $g['is_active'] === 1; ?>
            <details class="ac<?= $on ? '' : ' off' ?>" data-css="--h:<?= abs(crc32((string) $g['name'])) % 360 ?>">
                <summary>
                    <div>
                        <span class="ac-name"><?php if ($g['images']): ?><img class="ac-thumb" src="<?= htmlspecialchars(GoodyImages::url($g['images'][0]['file'])) ?>" alt=""><?php endif; ?><?= htmlspecialchars($g['name']) ?></span>
                        <span class="ac-meta">
                            <?php if (!$on): ?><span class="ac-tag off">Hidden from members</span><?php endif; ?>
                            <?php
                            $tracked = $g['stock'] !== null;
                            if (!PointsModel::inStock($g)): ?><span class="ac-tag warn">Out of stock</span><?php endif;
                            if ($g['variants']):
                                foreach ($g['variants'] as $v): $n = PointsModel::stockFor($g, $v); ?>
                                    <span class="ac-tag<?= $n !== null && $n < 1 ? ' warn' : '' ?>"><?= htmlspecialchars($v) ?><?= $n !== null ? ': ' . $n : '' ?></span>
                                <?php endforeach;
                            elseif ($tracked): ?><span class="ac-tag<?= PointsModel::inStock($g) ? '' : ' warn' ?>"><?= (int) PointsModel::stockFor($g) ?> in stock</span><?php endif; ?>
                            <?php if ($g['max_per_order'] !== null): ?><span class="ac-tag">Max <?= (int) $g['max_per_order'] ?> per order</span><?php endif; ?>
                            <?php if ($g['images']): ?><span class="ac-tag"><?= count($g['images']) ?> picture<?= count($g['images']) === 1 ? '' : 's' ?></span><?php endif; ?>
                            <?php if ((string) $g['description'] !== ''): ?><span><?= htmlspecialchars(mb_strimwidth((string) $g['description'], 0, 90, '…')) ?></span><?php endif; ?>
                        </span>
                    </div>
                    <span class="ac-pts"><?= number_format((int) $g['points_cost']) ?><small>points</small></span>
                    <span class="ac-edit" aria-hidden="true"></span>
                </summary>
                <form method="POST" action="/admin/goodies?tab=catalogue" class="gd-form ac-form" enctype="multipart/form-data">
                    <?= CSRF::getInputField() ?>
                    <input type="hidden" name="do" value="save_goody">
                    <input type="hidden" name="id" value="<?= (int) $g['id'] ?>">
                    <label>Name<input type="text" name="name" value="<?= htmlspecialchars($g['name']) ?>" required maxlength="120"></label>
                    <label>Cost (points)<input type="number" name="points_cost" value="<?= (int) $g['points_cost'] ?>" min="1" max="100000" required></label>
                    <label>Options<small>Comma separated</small><input type="text" name="variants" value="<?= htmlspecialchars(implode(', ', $g['variants'])) ?>"></label>
                    <label>Max per order<small>Blank = no limit</small><input type="number" name="max_per_order" min="1" max="99" value="<?= $g['max_per_order'] === null ? '' : (int) $g['max_per_order'] ?>"></label>
                    <label class="wide">Description<input type="text" name="description" value="<?= htmlspecialchars((string) $g['description']) ?>" maxlength="500"></label>
                    <?php $gdImages($g); ?>
                    <?php $gdStock($g); ?>
                    <div class="ac-flags"><label class="gd-tg"><input type="checkbox" name="is_active" value="1"<?= $on ? ' checked' : '' ?>> Show to members</label></div>
                    <div class="ac-foot"><button type="submit" class="gd-btn">Save changes</button></div>
                </form>
            </details>
        <?php endforeach; ?>
    </section>

    <script nonce="<?= Csp::nonce() ?>">
    // Stock rows follow the "Sizes or options" field: one number per size, or one number when there are no sizes.
    document.querySelectorAll('.gd-stock').forEach(function (box) {
        var form = box.closest('form'), vin = form.querySelector('input[name=variants]');
        var track = box.querySelector('.st-track'), rows = box.querySelector('.st-rows');
        track.addEventListener('change', function () { rows.hidden = !track.checked; });
        vin.addEventListener('input', function () {
            var old = {};
            rows.querySelectorAll('.st-row').forEach(function (r) {
                old[r.querySelector('[name="stock_name[]"]').value] = r.querySelector('[name="stock_qty[]"]').value;
            });
            var names = vin.value.split(',').map(function (s) { return s.trim(); }).filter(function (s, i, a) { return s && a.indexOf(s) === i; });
            if (!names.length) names = [''];
            rows.innerHTML = '';
            names.forEach(function (n) {
                var l = document.createElement('label'); l.className = 'st-row';
                var sp = document.createElement('span'); sp.textContent = n || 'In stock';
                var h = document.createElement('input'); h.type = 'hidden'; h.name = 'stock_name[]'; h.value = n;
                var q = document.createElement('input'); q.type = 'number'; q.name = 'stock_qty[]'; q.min = 0; q.max = 1000000;
                q.value = old[n] !== undefined ? old[n] : 0;
                l.appendChild(sp); l.appendChild(h); l.appendChild(q); rows.appendChild(l);
            });
        });
    });

    // Pictures: reorder and remove the saved ones, preview the ones picked. The server re-checks everything
    // (type, size, count), so this is only here to save a round trip.
    document.querySelectorAll('.gd-imgs').forEach(function (box) {
        var list = box.querySelector('.im-list'), pick = box.querySelector('.im-pick'), prev = box.querySelector('.im-new');
        var max = +box.dataset.max, mb = +box.dataset.mb;
        box.addEventListener('click', function (e) {
            var row = e.target.closest('.im-row'); if (!row) return;
            if (e.target.closest('.im-rm')) { row.remove(); show(); }
            else if (e.target.closest('.im-up') && row.previousElementSibling) list.insertBefore(row, row.previousElementSibling);
            else if (e.target.closest('.im-dn') && row.nextElementSibling) list.insertBefore(row.nextElementSibling, row);
        });
        function show() {
            prev.innerHTML = '';
            var files = [].slice.call(pick.files), kept = list.children.length;
            var tooMany = kept + files.length > max;
            var bad = files.some(function (f) { return f.size > mb * 1048576 || !/^image\/(jpeg|png|webp)$/.test(f.type); });
            if (tooMany || bad) {
                alert(tooMany ? 'A goody can have up to ' + max + ' pictures.' : 'Use JPG, PNG or WebP pictures of up to ' + mb + ' MB each.');
                pick.value = '';
                return;
            }
            files.forEach(function (f) {
                var i = document.createElement('img'); i.src = URL.createObjectURL(f); i.alt = '';
                i.onload = function () { URL.revokeObjectURL(i.src); };
                prev.appendChild(i);
            });
        }
        pick.addEventListener('change', show);
    });
    </script>
