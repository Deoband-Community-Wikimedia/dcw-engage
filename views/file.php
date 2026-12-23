<?php
/**
 * DCW Engage - uploaded files, served only to people allowed to see them.
 *
 *   /file?p=uploads/NAME          staff, signed in, or an applicant who opened the resume link of the
 *                                 application the file belongs to (kept in the session, never in this URL)
 *   /file?g=NAME                  a goody picture (uploads/goodies/NAME): a signed-in member, or a support
 *                                 reviewer / owner. Shown inline in the page, not as a download.
 *   /file?a=NAME                  a gadget picture (uploads/assets/NAME): anyone, when its gadget is Public and
 *                                 not Retired or Lost; otherwise a support reviewer / owner. Shown inline.
 *
 * Direct requests to /uploads/ are refused by .htaccess, so this is the only way to read a file.
 * Who may read it depends on what the file belongs to:
 *   goody picture                signed-in members, support reviewers, owners
 *   gadget picture               anyone if the gadget is Public and not Retired/Lost; support reviewers, owners
 *   reimbursement receipt        support reviewers, finance, owners
 *   internet support receipt     support reviewers, finance, owners
 *   answer on an application     staff who can open that form (FormModel::userCanOpen), or the applicant
 *                                holding a valid resume link for that application
 * Anything else (unknown file, no permission) gets the same 404, so nobody can probe which files exist.
 */
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/member_session.php';
require_once __DIR__ . '/../includes/application_files.php';
require_once __DIR__ . '/../models/FormModel.php';
require_once __DIR__ . '/../models/ApplicationModel.php';
require_once __DIR__ . '/../models/GoodyImages.php';
require_once __DIR__ . '/../models/AssetImages.php';

function file_not_found(): void {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    exit("File not found.\n");
}

// ---- Goody pictures ---------------------------------------------------------------------------------
// Only a name GoodyImages could have made. The folder comes from GoodyImages::dir(), so it still works if
// config moves the pictures outside the web root.
if (isset($_GET['g'])) {
    $name = (string) $_GET['g'];
    if (!preg_match('/^[a-f0-9]{16}\.(?:jpg|png|webp)$/', $name)) file_not_found();

    $ok = false;
    try { $ok = MemberSession::current() !== null; } catch (Throwable $e) { app_log_ignored('file.php:goody-member', $e); }
    if (!$ok) {
        try { $ok = Auth::check() && Auth::hasAnyRole(['support_reviewer', 'owner']); } catch (Throwable $e) { app_log_ignored('file.php:goody-staff', $e); }
    }

    // Done with the session: release its lock so several pictures can load at the same time.
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

    $dir  = GoodyImages::dir();
    $full = $dir === '' ? '' : $dir . '/' . $name;
    if (!$ok || $full === '' || !is_file($full)) file_not_found();

    $types = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    header('Content-Type: ' . $types[pathinfo($name, PATHINFO_EXTENSION)]);
    header('Content-Length: ' . (string) filesize($full));
    header('Content-Disposition: inline; filename="' . $name . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=86400');   // "private": a browser may keep it, a shared cache may not
    header('X-Robots-Tag: noindex, nofollow');
    header_remove('Pragma');
    header_remove('Expires');
    readfile($full);
    exit;
}

// ---- Gadget pictures ---------------------------------------------------------------------------------
//   /file?a=NAME   uploads/assets/NAME. Allowed when its gadget is Public and not Retired or Lost (so the public
//                  register works without sign-in), or when a support reviewer / owner is signed in.
if (isset($_GET['a'])) {
    $name = (string) $_GET['a'];
    if (!AssetImages::isName($name)) file_not_found();

    $ok = false;
    try {
        $st = DB::getInstance()->getConnection()->prepare(
            "SELECT 1 FROM assets WHERE images_json LIKE :p AND visibility = 'public' AND status NOT IN ('Retired','Lost') LIMIT 1");
        $st->execute(['p' => '%' . $name . '%']);
        $ok = $st->fetchColumn() !== false;
    } catch (Throwable $e) { app_log_ignored('file.php:asset-public', $e); }
    if (!$ok) {
        try { $ok = Auth::check() && Auth::hasAnyRole(['support_reviewer', 'owner']); } catch (Throwable $e) { app_log_ignored('file.php:asset-staff', $e); }
    }

    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

    $dir  = AssetImages::dir();
    $full = $dir === '' ? '' : $dir . '/' . $name;
    if (!$ok || $full === '' || !is_file($full)) file_not_found();

    $types = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    header('Content-Type: ' . $types[pathinfo($name, PATHINFO_EXTENSION)]);
    header('Content-Length: ' . (string) filesize($full));
    header('Content-Disposition: inline; filename="' . $name . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=300');   // short, so a gadget made hidden stops being served soon
    header('X-Robots-Tag: noindex, nofollow');
    header_remove('Pragma');
    header_remove('Expires');
    readfile($full);
    exit;
}

$path  = (string) ($_GET['p'] ?? '');

// Only plain file names directly inside uploads/ (FileUploader never writes anywhere else).
if (!preg_match('#^uploads/[A-Za-z0-9._-]+$#', $path) || str_contains($path, '..')) {
    file_not_found();
}
$uploadDir = realpath(__DIR__ . '/../uploads');
$full      = realpath(__DIR__ . '/../' . $path);
if ($uploadDir === false || $full === false || !is_file($full)
    || strpos($full, $uploadDir . DIRECTORY_SEPARATOR) !== 0) {
    file_not_found();
}

$db      = DB::getInstance()->getConnection();
$isStaff = Auth::check();
$allowed = false;

// Receipts: the finance and support reviewer roles.
foreach (['reimbursement_line_items', 'internet_requests'] as $table) {
    $st = $db->prepare("SELECT 1 FROM $table WHERE receipt_path = :p LIMIT 1");
    $st->execute(['p' => $path]);
    if ($st->fetchColumn()) {
        $allowed = $isStaff && Auth::hasAnyRole(['support_reviewer', 'finance', 'owner']);
        if (!$allowed) file_not_found();
        break;
    }
}

// Application answers. application_files says which applications hold this file; the exact match is still
// checked on the decoded answers below. Before that table exists, LIKE narrows the search instead (on the file
// name alone, because json_encode() writes "/" as "\/").
if (!$allowed) {
    $ids    = ApplicationFiles::applicationIds($db, $path);
    $where  = 'a.form_data LIKE ?';
    $params = ['%' . basename($path) . '%'];
    if ($ids !== null) {
        // id 0 never exists, so a file no application holds matches nothing.
        $params = $ids ?: [0];
        $where  = 'a.id IN (' . implode(',', array_fill(0, count($params), '?')) . ')';
    }
    $st = $db->prepare(
        "SELECT a.id, a.form_data, f.id AS form_id, f.form_type
           FROM applications a JOIN forms f ON f.id = a.form_id
          WHERE $where"
    );
    $st->execute($params);
    foreach ($st->fetchAll() as $row) {
        $data = json_decode((string) $row['form_data'], true);
        if (!is_array($data) || !in_array($path, $data, true)) continue;

        if ($isStaff) {
            $form = (new FormModel())->getFormById((int) $row['form_id']);
            if ($form && FormModel::userCanOpen($form)) { $allowed = true; break; }
        }
        // Checked again here, so an expired or replaced link stops working.
        $token = (string) ($_SESSION['resume_files'][(int) $row['id']] ?? '');
        if ($token !== '') {
            $app = (new ApplicationModel())->getApplicationByToken($token);
            if ($app && (int) $app['id'] === (int) $row['id']) { $allowed = true; break; }
        }
    }
}

if (!$allowed) {
    file_not_found();
}

// Access is decided: release the session lock so a large download does not hold up the person's other pages.
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime  = $finfo->file($full) ?: 'application/octet-stream';

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($full));
header('Content-Disposition: attachment; filename="' . basename($full) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
readfile($full);
exit;
