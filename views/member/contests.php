<?php
// Contests moved to /contests (Wikimedia sign-in for everyone).
header('Location: /contests' . (isset($_GET['c']) ? '?c=' . rawurlencode((string) $_GET['c']) : ''), true, 302);
exit;
