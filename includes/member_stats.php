<?php
// includes/member_stats.php
// Member statistics for the home page (and anywhere else that needs them).
//
// PEOPLE ARE COUNTED BY MEMBER ID. One Member ID is one person, even when it covers the DCW
// Generic Community plus several clubs. Memberships (one row per club) are counted separately.
//
// Built on MemberModel::memberStats(), one aggregate query (the home page no longer reads every member row).
// "Active" means the person holds at least one membership whose expiry date is still in the future
// (expires_at is stored in UTC).
//
// Never throws: on any failure it returns ok = false, so a broken statistics query can never
// take the public home page down.

/**
 * @return array ['ok' => bool, 'people' => int, 'active' => int, 'memberships' => int]
 *   people       distinct Member IDs ever issued
 *   active       distinct Member IDs with at least one unexpired membership
 *   memberships  membership rows (an ID in three clubs counts three times here)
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
