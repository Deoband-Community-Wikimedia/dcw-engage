<?php
// includes/staff_name.php
// Team members' names. Records and logs keep the email address; only what people read shows the name.

/** The team member's name for an email address, or the value unchanged when no name is known. */
function staff_name($email): string {
    static $names = null;
    $email = (string) $email;
    if ($names === null) {
        try {
            $rows = DB::getInstance()->getConnection()->query("SELECT LOWER(email), name FROM admin_users WHERE name <> ''");
            $names = $rows->fetchAll(PDO::FETCH_KEY_PAIR);
        } catch (Throwable $e) {
            app_log_ignored('staff_name.php', $e);   // the column is not there until the migration runs
            $names = [];
        }
    }
    return $names[strtolower($email)] ?? $email;
}

/** "Hello Name" for a team member with a name, otherwise "Hello". */
function staff_hello($email, string $known = ''): string {
    $name = $known !== '' ? $known : staff_name($email);
    return $name === '' || $name === (string) $email ? 'Hello' : 'Hello ' . $name;
}

function staff_clean_name($name): string {
    return mb_substr(trim(preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', (string) $name)), 0, 100);
}

function staff_set_name(int $adminId, string $name): void {
    DB::getInstance()->getConnection()->prepare('UPDATE admin_users SET name = ? WHERE id = ?')->execute([staff_clean_name($name), $adminId]);
}
