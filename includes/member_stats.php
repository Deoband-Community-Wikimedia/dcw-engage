<?php
// includes/member_stats.php Member statistics for the home page (and anywhere else that needs them).

/**
 * @return array ['ok' => bool, 'people' => int, 'active' => int, 'memberships' => int]
 */
function member_stats(): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $cache = ['ok' => false, 'people' => 0, 'active' => 0, 'memberships' => 0];

    try {
        require_once __DIR__ . '/../models/MemberModel.php';
        $n = (new MemberModel())->memberStats();

        $cache = [
            'ok'          => true,
            'people'      => $n['people'],
            'active'      => $n['active'],
            'memberships' => $n['memberships'],
        ];
    } catch (Throwable $e) {
        app_log_ignored('member_stats.php:40', $e);
        // leave ok = false
    }

    return $cache;
}
