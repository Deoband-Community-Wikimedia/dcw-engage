<?php
/** Counts the saved entries of open contests again, up to 2 days after the end. */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../models/ContestModel.php';
set_time_limit(0);

$m = new ContestModel();
$checked = $failed = 0;
foreach ($m->all() as $c) {
    $now = time();
    if ($c['status'] !== 'open' || $now < strtotime($c['starts_at'] . ' UTC') || $now > strtotime($c['ends_at'] . ' UTC') + 172800) continue;
    foreach ($m->participantsOf((int) $c['id']) as $p) {
        try {
            $r = $m->refresh($c, $p);
        } catch (Throwable $e) {
            $r = ['checked' => 0, 'failed' => [$e->getMessage()]];
        }
        $checked += $r['checked'];
        $failed += count($r['failed']);
        foreach ($r['failed'] as $why) app_log('Contest fetch failed: ' . $c['slug'] . ' ' . $p['member_id'] . ': ' . $why);
    }
}
echo "Contests: $checked entries checked, $failed failed\n";
