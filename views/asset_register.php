<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/engage_page.php';
require_once __DIR__ . '/../includes/member_session.php';
require_once __DIR__ . '/../models/AssetModel.php';

/**
 * DCW Engage - the public gadget register (/asset_register and /asset_register/<tag>).
 * No sign-in. Shows what DCW holds and whether each gadget is available, and nothing else:
 * photo, type, make and model, tag, year acquired, Available or Unavailable,
 * and who holds it: a member's verified Wikimedia username, or "DCW Team" for a team account.
 * While a member is collecting a recalled gadget on DCW's behalf it reads "Held by a member", with no username.
 * Never shown: serial numbers, cost, funding, a holder's name, email or Member ID, why one is unavailable, loan history.
 * Only gadgets set to Public, and not Retired or Lost, appear; a hidden or retired gadget's page is a 404.
 * The query comes from AssetModel::publicList() / publicOne(), which select only those fields.
 */
$model  = new AssetModel();
$tag    = (string) ($GLOBALS['gadgetTag'] ?? '');
$member = null;
try { $member = MemberSession::current(); } catch (Throwable $e) { app_log_ignored('gadgets.php:member', $e); }

if ($tag !== '') {
    $g = null;
    try { $g = $model->publicOne($tag); } catch (Throwable $e) { app_log('Public gadget failed: ' . $e->getMessage()); }
    if (!$g) {
        http_response_code(404);
        engage_header(['title' => 'Gadget not found', 'heading' => 'Gadget not found', 'lead' => 'This gadget is not on the public register.',
                       'back' => ['Our gadgets', '/asset_register'], 'member' => $member, 'noindex' => true]);
        engage_footer();
        exit;
    }
    engage_header([
        'page' => 'gadgets', 'title' => $g['name'], 'heading' => $g['name'],
        'lead' => $g['type_label'] . ' · ' . $g['tag'] . ($g['year'] !== '' ? ' · acquired ' . $g['year'] : ''),
        'back' => ['Our gadgets', '/asset_register'], 'member' => $member,
        'description' => $g['name'] . ' (' . $g['tag'] . '), held by Deoband Community Wikimedia.',
    ]);
    ?>
    <section class="ga-one">
        <?php if ($g['images']): ?>
            <div class="ga-pics">
            <?php foreach ($g['images'] as $im): ?>
                <img src="<?= htmlspecialchars(AssetImages::url($im['file'])) ?>" alt="<?= htmlspecialchars(AssetImages::alt($g['name'], $im)) ?>" loading="lazy">
            <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <p><span class="pill" data-css="--tone: <?= $g['available'] ? 'var(--leaf-dark)' : 'var(--slate)' ?>;"><?= $g['available'] ? 'Available' : 'Unavailable' ?></span></p>
        <?php if ($g['custodian'] !== ''): ?><p><?= htmlspecialchars($g['custodian']) ?></p><?php endif; ?>
        <?php if ($g['available']):
            $go = '/member/gadgets?borrow=' . rawurlencode($g['tag']) . '#borrow';
            $href = $member ? $go : '/member/login?next=' . urlencode('/member/gadgets?borrow=' . rawurlencode($g['tag'])); ?>
            <p><a class="btn-pill" href="<?= htmlspecialchars($href) ?>">Request to borrow</a></p>
        <?php endif; ?>
        <p class="ga-note">DCW lends gadgets to members who contribute to Wikimedia projects, one gadget at a time. Signing in with your Member ID shows whether you can borrow.</p>
    </section>
    <?php
    engage_footer();
    exit;
}

$list = [];
$failed = false;
try { $list = $model->publicList(); } catch (Throwable $e) { $failed = true; app_log('Public gadgets failed: ' . $e->getMessage()); }

$fType = (string) ($_GET['type'] ?? '');
$types = [];
foreach ($list as $g) $types[$g['type']] = $g['type_label'];
if ($fType !== '' && !isset($types[$fType])) $fType = '';
$shown = array_values(array_filter($list, fn($g) => $fType === '' || $g['type'] === $fType));
$avail = count(array_filter($list, fn($g) => $g['available']));

engage_header([
    'page' => 'gadgets', 'title' => 'Our gadgets', 'heading' => 'Our gadgets',
    'lead' => 'The laptops, cameras and other equipment Deoband Community Wikimedia holds for its contributors.',
    'back' => ['Home', '/'], 'member' => $member, 'wide' => true,
    'description' => 'Gadgets held by Deoband Community Wikimedia and lent to contributors.',
]);
?>
<?php if ($failed): ?>
    <div class="empty-note">The register could not be loaded just now. Please try again in a moment.</div>
<?php elseif (!$list): ?>
    <div class="empty-note">No gadgets are listed yet.</div>
<?php else: ?>
    <p class="ga-totals"><strong><?= count($list) ?></strong> gadget<?= count($list) === 1 ? '' : 's' ?> <span>·</span> <strong><?= $avail ?></strong> available now</p>
    <?php if (count($types) > 1): ?>
        <nav class="tabs" aria-label="Filter by type">
            <a class="tab<?= $fType === '' ? ' on' : '' ?>" href="/asset_register">All</a>
            <?php foreach ($types as $k => $label): ?><a class="tab<?= $fType === $k ? ' on' : '' ?>" href="/asset_register?type=<?= htmlspecialchars(rawurlencode($k)) ?>"><?= htmlspecialchars($label) ?></a><?php endforeach; ?>
        </nav>
    <?php endif; ?>
    <ul class="ga-grid">
    <?php foreach ($shown as $g): ?>
        <li>
            <a class="ga-card" href="/asset_register/<?= htmlspecialchars(rawurlencode($g['tag'])) ?>">
                <span class="ga-ph"><?php if ($g['cover'] !== ''): ?><img src="<?= htmlspecialchars(AssetImages::url($g['cover'])) ?>" alt="" loading="lazy"><?php else: ?><i aria-hidden="true"><?= htmlspecialchars(mb_substr($g['type_label'], 0, 1)) ?></i><?php endif; ?></span>
                <span class="ga-body">
                    <b><?= htmlspecialchars($g['name']) ?></b>
                    <small><?= htmlspecialchars($g['type_label']) ?> · <?= htmlspecialchars($g['tag']) ?><?= $g['year'] !== '' ? ' · ' . htmlspecialchars($g['year']) : '' ?></small>
                    <?php if ($g['custodian'] !== ''): ?><small><?= htmlspecialchars($g['custodian']) ?></small><?php endif; ?>
                    <span class="pill" data-css="--tone: <?= $g['available'] ? 'var(--leaf-dark)' : 'var(--slate)' ?>;"><?= $g['available'] ? 'Available' : 'Unavailable' ?></span>
                </span>
            </a>
        </li>
    <?php endforeach; ?>
    </ul>
<?php endif; ?>
<?php engage_footer(); ?>
