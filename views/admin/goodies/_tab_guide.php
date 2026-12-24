<?php /* The "guide" tab. Part of views/admin/goodies.php, moved out unchanged. */ ?>
    <?php
    // Read-only: every activity that can be awarded right now, grouped by category. $types is activityTypes() (active only).
    $pgGroups = [];
    foreach ($types as $t) $pgGroups[(string) $t['category']][] = $t;
    $pgOrder = array_values(array_unique(array_merge(array_intersect($gdCatKeys, array_keys($pgGroups)), array_keys($pgGroups))));
    ?>

    <div class="pg-hero">
        <div>
            <h3>What earns points</h3>
            <p>Every activity members can earn points for right now, and what each one is worth. This is a read-only view; to change points, use the Activities and points tab.</p>
        </div>
        <div class="pg-count"><b><?= count($types) ?></b><span>active activities</span></div>
    </div>

    <?php if (!$types): ?>
        <div class="gd-empty gd-card">No activities are switched on yet. Add one in Activities and points.</div>
    <?php endif; ?>

    <?php foreach ($pgOrder as $cat): $rows = $pgGroups[$cat]; ?>
        <section class="pg-group" data-css="--h:<?= $gdHue($cat) ?>">
            <h4><?= htmlspecialchars(PointsModel::CATEGORIES[$cat] ?? $cat) ?> <span><?= count($rows) ?></span></h4>
            <div class="pg-grid">
                <?php foreach ($rows as $t): $hasMin = $t['min_attendees'] !== null && $t['min_attendees'] !== ''; ?>
                    <div class="pg-card">
                        <div class="pg-name"><?= htmlspecialchars((string) $t['name']) ?></div>
                        <div class="pg-foot">
                            <div class="pg-tags">
                                <?php if ((int) $t['needs_evidence']): ?><span class="ac-tag">Evidence link</span><?php endif; ?>
                                <?php if ((int) ($t['one_time'] ?? 0)): ?><span class="ac-tag">Once per member</span><?php endif; ?>
                                <?php if (!empty($t['member_claimable'])): ?><span class="ac-tag">Members can claim</span><?php endif; ?>
                                <?php if (($t['cooldown_days'] ?? null) !== null): ?><span class="ac-tag">Every <?= (int) $t['cooldown_days'] ?> days</span><?php endif; ?>
                                <?php if ($hasMin): ?><span class="ac-tag">Host: <?= (int) $t['below_min_points'] ?> pts under <?= (int) $t['min_attendees'] ?> attendees</span><?php endif; ?>
                            </div>
                            <div class="pg-pts"><?= number_format((int) $t['points']) ?><small>points</small></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endforeach; ?>

    <p class="pg-edit">Need to change something? <a href="/admin/goodies?tab=activities">Edit activities and points</a>.</p>
