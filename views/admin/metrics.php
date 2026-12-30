<?php
/** Metrics moved to each project's report. Old links and bookmarks land there. */
require_once __DIR__ . '/../../includes/init.php';
require_once __DIR__ . '/../../includes/require_role.php';
requireRole(['organizer', 'owner']);

$id = (int) ($_GET['project'] ?? 0);
header('Location: ' . ($id ? '/finance/projects/view?id=' . $id . '&view=metrics' : '/finance/projects'));
