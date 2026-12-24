<?php /*
 * Part of views/admin/application_review.php, moved out unchanged (#391): the messages at the top of the page.
 * Required from there, so it shares that page's variables. Not a route of its own.
 */ ?>
<?php if ($notice): ?><div class="alert ok"><?= $h($notice) ?></div><?php endif; ?>
<?php if ($manual): ?>
    <div class="action-banner">
        <?php if (!empty($manual['emailFailed'])): ?>
            <span><strong>The email could not be sent.</strong> Send <?= $h($manual['who']) ?> (<?= $h($manual['email']) ?>) this one-time link<?= $manual['message'] !== '' ? ' with your message' : '' ?>:</span>
        <?php else: ?>
            <span><strong>Nothing was emailed.</strong> Send <?= $h($manual['who']) ?> (<?= $h($manual['email']) ?>) this one-time link<?= $manual['message'] !== '' ? ' with your message' : '' ?>:</span>
        <?php endif; ?>
        <?php if ($manual['message'] !== ''): ?><code class="flash-link"><?= nl2br($h($manual['message'])) ?></code><?php endif; ?>
        <code class="flash-link"><?= $h($manual['url']) ?></code>
    </div>
<?php endif; ?>
<?php if ($bulk): ?>
    <div class="alert <?= $bulk['done'] ? 'ok' : 'error' ?>">
        <?= (int) $bulk['done'] ?> application<?= $bulk['done'] === 1 ? '' : 's' ?> <?= $h($bulkVerb[$bulk['act']] ?? 'updated') ?>.
        <?= $bulk['skipped'] ? count($bulk['skipped']) . ' skipped.' : '' ?>
        <?php if ($bulk['act'] === 'info' && $bulk['done'] > count($bulk['links'])): ?>
            <?= (int) ($bulk['done'] - count($bulk['links'])) ?> emailed.
        <?php endif; ?>
        <?php if (!empty($bulk['letters'])): ?>
            <?= (int) $bulk['letters'] ?> letter<?= $bulk['letters'] === 1 ? '' : 's' ?> emailed.
        <?php endif; ?>
        <?php if (!empty($bulk['reminded'])): ?>
            <?= (int) $bulk['reminded'] ?> confirmation link<?= $bulk['reminded'] === 1 ? '' : 's' ?> emailed.
        <?php endif; ?>
    </div>
    <?php if (!empty($bulk['remind_failed'])): ?>
        <div class="action-banner"><strong>These confirmation emails could not be sent.</strong> Tick them and try again, or write to them yourself:
            <ul><?php foreach ($bulk['remind_failed'] as $l): ?><li><?= $h($l['who']) ?> (<?= $h($l['email']) ?>)</li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>
    <?php if ($bulk['skipped']): ?>
        <div class="action-banner"><strong>Skipped</strong><ul><?php foreach ($bulk['skipped'] as $s): ?><li><?= $h($s) ?></li><?php endforeach; ?></ul></div>
    <?php endif; ?>
    <?php if (!empty($bulk['letter_failed'])): ?>
        <div class="action-banner"><strong>These letters could not be sent.</strong> The decisions are saved. Tick them and choose &ldquo;Resend unsent letter&rdquo; to try again, or write to them yourself:
            <ul><?php foreach ($bulk['letter_failed'] as $l): ?><li><?= $h($l['who']) ?> (<?= $h($l['email']) ?>)</li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>
    <?php if ($bulk['links']): ?>
        <div class="action-banner"><strong>These emails could not be sent.</strong> Send each of these applicants your message and their one-time link:
            <?php if ($bulk['message'] !== ''): ?><code class="flash-link"><?= nl2br($h($bulk['message'])) ?></code><?php endif; ?>
            <ul><?php foreach ($bulk['links'] as $l): ?><li><?= $h($l['who']) ?> (<?= $h($l['email']) ?>): <code><?= $h($l['url']) ?></code></li><?php endforeach; ?></ul>
        </div>
    <?php endif; ?>
<?php endif; ?>
<?php if ($error): ?><div class="alert error"><?= $h($error) ?></div><?php endif; ?>
