<?php
/** Refreshes participants of open contests, up to 2 days after the end. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../models/ContestModel.php';
set_time_limit(0);

$m = new ContestModel();
foreach ($m->all() as $c) {
    $now = time();
    if ($c['status'] !== 'open' || $now < strtotime($c['starts_at'] . ' UTC') || $now > strtotime($c['ends_at'] . ' UTC') + 172800) continue;
    foreach ($m->participantsOf((int) $c['id']) as $p) {
        try { $m->refresh($c, $p); }
        catch (Throwable $e) { app_log('Contest fetch failed: ' . $c['slug'] . ' ' . $p['member_id'] . ': ' . $e->getMessage()); }
    }
}
echo "Contests: done\n";
