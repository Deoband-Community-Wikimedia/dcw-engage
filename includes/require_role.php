<?php
/** Role guard for admin views */

require_once __DIR__ . '/auth.php';

/**
 * @param string|array $allowedRoles One role, or an array of acceptable
 */
function requireRole($allowedRoles): void {
    Auth::requireLogin();

    if (!Auth::hasAnyRole($allowedRoles)) {
        engage_error("You don't have access to this page. Please contact DCW maintainers.", 403);
    }
}

function currentAdminIdentifier(): string {
    return Auth::email() ?? 'unknown';
}
