<?php
/**
 * DCW Engage - Application Log
 *
 * PHP's error_log() writes to whatever the server's `error_log` ini
 * directive points at. On this host we could not locate that destination
 * from any account path we tried (incident 2026-09-16), even though the
 * calls were confirmed to be firing — so failures had no visible trail.
 *
 * Rather than keep guessing server configuration, write our own log to an
 * explicit file we control: the engage app root, next to index.php. That
 * path is blocked from being served over HTTP by the *.log rule in
 * .htaccess.
 *
 * Personal data and secrets never reach the file: every line goes through app_log_redact() first (#183).
 * Callers should still log IDs rather than emails; the redaction is a backstop, not a licence.
 */

/**
 * Remove personal data and secrets from a log line:
 *   email addresses             -> [email]
 *   link tokens (24+ hex chars) -> [token]   (resume, confirm, card, set-password, invite and reset links)
 *   verification codes          -> [code]    (shown as ABCD-EFGH)
 *   Indian mobile numbers       -> [phone]
 * Line breaks become " | " so one entry stays on one line and a value can't forge a new entry.
 */
function app_log_redact($message): string {
    $s = (string) $message;
    $s = preg_replace('/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/', '[email]', $s);
    $s = preg_replace('/\b[a-fA-F0-9]{24,}\b/', '[token]', $s);
    $s = preg_replace('/\b[A-Z0-9]{4}-[A-Z0-9]{4}\b/', '[code]', $s);
    $s = preg_replace('/(?<!\d)(?:\+?91[\s-]?)?[6-9]\d{4}[\s-]?\d{5}(?!\d)/', '[phone]', $s);
    return app_log_single_line($s);
}

/**
 * Turn every line break (CRLF, bare CR, LF) into " | ", so one log entry always stays on one line and a value
 * can't forge a new entry. Used for redacted and unredacted lines alike.
 */
function app_log_single_line($message): string {
    return str_replace(["\r\n", "\r", "\n"], ' | ', (string) $message);
}

/**
 * $redact = false is only for CoreMail's dev-mode lines when config app.debug is on (a developer's own machine,
 * where the verification code or link is needed to test a flow). Everything else is always redacted.
 */
function app_log($message, bool $redact = true) {
    $text = $redact ? app_log_redact($message) : app_log_single_line($message);
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $text . PHP_EOL;
    $path = app_log_path();
    app_log_rotate_if_needed($path);
    if (@file_put_contents($path, $line, FILE_APPEND | LOCK_EX) === false && $path !== APP_LOG_DEFAULT) {
        // The configured file can't be written (missing folder, permissions): never lose the line.
        @file_put_contents(APP_LOG_DEFAULT, $line, FILE_APPEND | LOCK_EX);
    }
}

/**
 * Keep the log from growing for ever. Once the file is over APP_LOG_MAX_BYTES it is renamed to
 * <name>-YYYYmmdd-HHiiss-xxxx.<ext> (so app_errors.log becomes app_errors-20261219-101500-3f9a.log) and a new
 * file starts. The .log ending is kept on purpose: .htaccess refuses *.log over HTTP, and a name ending in a
 * timestamp would be served. Only the newest APP_LOG_KEEP rotated files are kept.
 *
 * No lock: if two requests rotate at the same moment the worst case is one extra, nearly empty rotated file.
 * Nothing is lost and a log call never fails because of this. Checked on the first call of a request and then
 * every 100th, so a busy page does not stat the file on every line.
 */
define('APP_LOG_MAX_BYTES', 5 * 1024 * 1024);
define('APP_LOG_KEEP', 5);

function app_log_rotate_if_needed(string $path, ?int $maxBytes = null, ?int $keep = null): bool {
    static $calls = 0;
    if ($maxBytes === null && $calls++ % 100 !== 0) return false;
    $maxBytes = $maxBytes ?? APP_LOG_MAX_BYTES;
    $keep = $keep ?? APP_LOG_KEEP;

    clearstatcache(true, $path);
    $size = @filesize($path);
    if ($size === false || $size <= $maxBytes) return false;

    $dir  = dirname($path);
    $ext  = pathinfo($path, PATHINFO_EXTENSION);
    $base = pathinfo($path, PATHINFO_FILENAME);
    $suffix = $ext === '' ? '' : '.' . $ext;
    $rotated = $dir . '/' . $base . '-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(2)) . $suffix;
    if (!@rename($path, $rotated)) return false;   // can't rotate (permissions): keep appending, never lose a line

    // Drop the oldest rotated files beyond $keep. The timestamp in the name sorts oldest first.
    $pattern = '/^' . preg_quote($base, '/') . '-\d{8}-\d{6}-[0-9a-f]{4}' . preg_quote($suffix, '/') . '$/';
    $old = [];
    foreach ((array) @scandir($dir) as $entry) {
        if (preg_match($pattern, (string) $entry)) $old[] = $entry;
    }
    sort($old);
    foreach (array_slice($old, 0, max(0, count($old) - max(1, $keep))) as $entry) {
        @unlink($dir . '/' . $entry);
    }
    return true;
}

/** The app folder's own log, refused over HTTP by the *.log rule in .htaccess. */
define('APP_LOG_DEFAULT', __DIR__ . '/../app_errors.log');

/**
 * Where the log is written: config app.log_file when it is set (an absolute path, ideally outside
 * public_html so the web server can't serve it even if .htaccess stops applying), otherwise APP_LOG_DEFAULT.
 */
function app_log_path(): string {
    static $path = null;
    if ($path !== null) return $path;
    $path = APP_LOG_DEFAULT;
    $cfgFile = __DIR__ . '/config.php';
    if (is_file($cfgFile)) {
        $cfg = (static function (string $f) { return include $f; })($cfgFile);
        $custom = is_array($cfg) ? trim((string) ($cfg['app']['log_file'] ?? '')) : '';
        if ($custom !== '') $path = $custom;
    }
    return $path;
}

/**
 * Log an exception without its stack trace or arguments, and return a short reference to show the user
 * instead of the raw message, e.g. "Something went wrong (ref 3F9A1C2B)". The same reference is in the
 * log line, so a maintainer can find it.
 */
function app_log_exception(string $context, Throwable $e): string {
    $ref = strtoupper(bin2hex(random_bytes(4)));
    app_log("[ref $ref] $context: " . get_class($e) . ': ' . $e->getMessage()
        . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    return $ref;
}

/**
 * The message to show a user for a caught exception. Messages written for users (validation, "already
 * decided", "invalid file format": InvalidArgumentException or a plain Exception) are shown as they are.
 * System failures (RuntimeException, which includes every PDOException, and PHP Errors) are logged and
 * replaced with a generic message carrying the log reference, so SQL and file paths never reach the page.
 */
function engage_user_message(Throwable $e, string $context): string {
    if ($e instanceof RuntimeException || $e instanceof Error) {
        $ref = app_log_exception($context, $e);
        return "Something went wrong on our side. Please try again. If it keeps happening, quote reference $ref.";
    }
    return $e->getMessage();
}

/**
 * An exception whose message is written for the person using the page (e.g. "You have sent several
 * reports in the last hour"). engage_user_message() always shows it. Use it instead of RuntimeException
 * for anything a user should read, since RuntimeException messages are hidden as system failures.
 */
class UserFacingException extends Exception {}

/**
 * For errors that are caught and deliberately ignored (the page carries on without that piece).
 * They are logged, so a real failure doesn't vanish. A missing table or column usually means a migration
 * has not been run, so it is marked MIGRATION and written at most once an hour for each.
 */
function app_log_ignored(string $context, Throwable $e): void {
    $caller = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0] ?? [];
    $at = basename((string) ($caller['file'] ?? '?')) . ':' . (int) ($caller['line'] ?? 0);
    $missing = $e instanceof PDOException && in_array((string) $e->getCode(), ['42S02', '42S22'], true);
    if ($missing && !app_log_once_per_hour($e->getMessage())) return;

    $level = $missing ? 'MIGRATION? missing table or column' : 'ERROR (ignored)';
    app_log("$level: $context at $at: " . get_class($e) . ': ' . $e->getMessage()
        . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
}

/** True the first time a key is seen in an hour. A marker file in the temp folder remembers it. */
function app_log_once_per_hour(string $key, ?string $dir = null): bool {
    $marker = ($dir ?? sys_get_temp_dir()) . '/engage_log_' . md5(__DIR__ . $key);
    clearstatcache(true, $marker);
    $seen = @filemtime($marker);
    if ($seen !== false && time() - $seen < 3600) return false;
    @touch($marker);   // if this fails the line is simply logged again next time
    return true;
}
