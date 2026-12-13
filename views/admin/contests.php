<?php
/** /admin/contests: create, open, close and judge. */
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../includes/engage_page.php';
require_once __DIR__ . '/../../models/ContestModel.php';
requireRole(['organizer', 'owner']);

$m = new ContestModel();
$by = currentAdminIdentifier();
$c = isset($_GET['c']) ? $m->find((string) $_GET['c']) : null;
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::validate($_POST['csrf_token'] ?? '')) die('Invalid CSRF token.');
    try {
        $a = $_POST['action'] ?? '';
        if ($a === 'create') $m->create($_POST, $by);
        if ($a === 'status' && $c) $m->setStatus((int) $c['id'], (string) $_POST['status'], $by);
        if ($a === 'review') $m->review((int) $_POST['page_id'], (string) $_POST['decision'], (string) $_POST['comment'], $by);
        header('Location: /admin/contests' . ($c ? '?c=' . rawurlencode($c['slug']) : ''));
        exit;
    } catch (InvalidArgumentException $e) { $error = $e->getMessage(); }
}
$h = fn($v) => htmlspecialchars((string) $v);
engage_header(['title' => 'Contests', 'heading' => $c['name'] ?? 'Contests', 'wide' => true]);
?>
<?php if ($error): ?><div class="alert error"><?= $h($error) ?></div><?php endif; ?>
<?php if (!$c): ?>
<section class="panel"><ul>
    <?php foreach ($m->all(true) as $x): ?><li><a href="/admin/contests?c=<?= $h($x['slug']) ?>"><?= $h($x['name']) ?></a> (<?= $h($x['status']) ?>)</li><?php endforeach; ?>
</ul></section>
<section class="panel"><h2>New contest</h2>
<form method="POST"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="create">
    <?php foreach (['name' => ['Name', 'text', ''], 'slug' => ['Slug', 'text', ''], 'wikis' => ['Wikis', 'text', 'ur.wikipedia.org'],
        'starts_at' => ['Starts (UTC)', 'datetime-local', ''], 'ends_at' => ['Ends (UTC)', 'datetime-local', ''],
        'min_new_bytes' => ['Minimum bytes, new page', 'number', '2000'], 'min_expand_bytes' => ['Minimum bytes, expanded page', 'number', '1000'],
        'points_new' => ['Points, new page', 'number', '3'], 'points_expand' => ['Points, expanded page', 'number', '1']] as $n => [$label, $type, $val]): ?>
        <p><label><?= $label ?><br><input name="<?= $n ?>" type="<?= $type ?>" value="<?= $h($_POST[$n] ?? $val) ?>" required></label></p>
    <?php endforeach; ?>
    <p><label>Rules<br><textarea name="rules" rows="5"><?= $h($_POST['rules'] ?? '') ?></textarea></label></p>
    <button class="btn-ghost">Save as draft</button>
</form></section>
<?php else: ?>
<section class="panel">
    <form method="POST"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="status">
        <select name="status"><?php foreach (['draft', 'open', 'closed'] as $s): ?><option<?= $s === $c['status'] ? ' selected' : '' ?>><?= $s ?></option><?php endforeach; ?></select>
        <button class="btn-ghost">Change status</button></form>
</section>
<section class="panel"><h2>Jury review</h2>
    <?php foreach ($m->pages((int) $c['id']) as $p): ?>
        <form method="POST"><?= CSRF::getInputField() ?><input type="hidden" name="action" value="review"><input type="hidden" name="page_id" value="<?= (int) $p['id'] ?>">
            <p><?= $h($p['username']) ?>: <a dir="auto" target="_blank" rel="noopener" href="https://<?= $h($p['wiki']) ?>/wiki/<?= rawurlencode(str_replace(' ', '_', $p['title'])) ?>"><?= $h($p['title']) ?></a>
               (<?= $p['is_new'] ? 'new' : 'expanded' ?>, <?= number_format((int) $p['bytes']) ?> bytes, <?= $h($p['decision']) ?>)
               <input name="comment" placeholder="Comment" value="<?= $h($p['comment']) ?>">
               <button name="decision" value="accepted">Accept</button> <button name="decision" value="rejected">Reject</button></p>
        </form>
    <?php endforeach; ?>
</section>
<?php endif; ?>
<?php engage_footer(); ?>
