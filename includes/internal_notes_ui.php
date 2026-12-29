<?php
require_once __DIR__ . '/staff_name.php';
// includes/internal_notes_ui.php The "Internal notes" box shown under a request card on the staff pages.

function internal_notes_block(string $queue, int $id, array $notes, string $buttonName = 'result', string $tab = ''): void
{
    $h = fn($s) => htmlspecialchars((string) $s);
    ?>
    <details class="inotes"<?= $notes ? ' open' : '' ?>>
        <summary>Internal notes (<?= count($notes) ?>): staff only, never shown to the applicant</summary>
        <?php foreach ($notes as $n): ?>
            <div class="inote">
                <div class="inote-meta"><?= $h(staff_name($n['author_email'])) ?> &middot; <?= $h($n['created_at']) ?> UTC</div>
                <?= nl2br($h($n['body'])) ?>
            </div>
        <?php endforeach; ?>
        <form method="POST">
            <?= CSRF::getInputField() ?>
            <?= CSRF::getSubmitField() ?>
            <input type="hidden" name="queue" value="<?= $h($queue) ?>">
            <input type="hidden" name="tab" value="<?= $h($tab) ?>">
            <input type="hidden" name="request_id" value="<?= (int) $id ?>">
            <textarea name="internal_note" maxlength="2000" required placeholder="Add an internal note (colleagues can see it; the applicant cannot)"></textarea>
            <button type="submit" name="<?= $h($buttonName) ?>" value="internal_note" class="btn-neutral">Add note</button>
        </form>
    </details>
    <?php
}
