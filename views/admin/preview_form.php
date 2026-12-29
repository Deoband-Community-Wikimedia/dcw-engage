<?php
/** Renders an in-progress, unsaved form schema exactly as the public renderer would. */
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/require_role.php';
require_once __DIR__ . '/../../models/FormModel.php';

// Same people who can open the builder (builder.php): owners, organizers and membership coordinators.
Auth::requireLogin();
requireRole(['owner', 'organizer', 'membership_coordinator']);

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !CSRF::validate($_POST['csrf_token'] ?? '')) {
    engage_error('Invalid preview request.', 400);
}

$schema = json_decode($_POST['schema_json'] ?? '', true);

if (!is_array($schema) || (!is_array($schema['sections'] ?? null) && !is_array($schema['fields'] ?? null))) {
    engage_error('Nothing to preview yet — add at least one question first.', 400);
}

$schema['title'] = trim($schema['title'] ?? '') !== '' ? $schema['title'] : 'Untitled Form';
$schema['fields'] = FormModel::schemaFields($schema);
if (empty($schema['fields'])) {
    engage_error('Nothing to preview yet — add at least one question first.', 400);
}

global $formType, $previewSchema;
$formType = 'preview';
$previewSchema = $schema;

require __DIR__ . '/../forms/renderer.php';
