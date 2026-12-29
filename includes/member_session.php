<?php
/** Member session (Member ID + password login). */
require_once __DIR__ . '/../models/MemberAuthModel.php';
require_once __DIR__ . '/../models/MemberStrikeModel.php';
require_once __DIR__ . '/remember.php';

class MemberSession {
    /** Member row loaded by check() for this request. */
    private static $row = null;

    /** Memberships held under the signed-in Member ID, cached for this request. */
    private static $held = null;

    /** Start a member session after MemberAuthModel::authenticate() returned 'ok'. */
    public static function login(array $member, bool $remember = false): void {
        session_regenerate_id(true);
        $_SESSION['member_row_id']  = (int) $member['id'];
        $_SESSION['member_pw_stamp'] = $member['password_set_at'] ?? null;
        self::$row = null;
        self::$held = null;

        if ($remember) {
            Remember::issue('member', (int) $member['id'], $member['password_set_at'] ?? null);
        } else {
            Remember::forget('member');
        }
    }

    /** Is a member signed in on this session? Re-reads the member row on each request. */
    public static function check(): bool {
        if (self::$row !== null) return true;
        if (empty($_SESSION['member_row_id']) && !self::restoreFromCookie()) return false;

        $st = DB::getInstance()->getConnection()->prepare(
            'SELECT id, member_id, full_name, email, chapter, status, expires_at, password_set_at FROM members WHERE id = :id');
        $st->execute(['id' => $_SESSION['member_row_id']]);
        $row = $st->fetch();

        // Member removed, or the password changed since this session began.
        if (!$row || ($row['password_set_at'] ?? null) !== ($_SESSION['member_pw_stamp'] ?? null)) {
            self::logout();
            return false;
        }

        // Struck off: end the session at once.
        if ((new MemberStrikeModel())->isStruck((string) $row['member_id'])) {
            self::logout();
            return false;
        }

        self::$row = $row;
        return true;
    }

    /** Rebuild a session from the "keep me signed in" cookie. */
    private static function restoreFromCookie(): bool {
        if (headers_sent() || session_status() !== PHP_SESSION_ACTIVE) return false;

        $tok = Remember::lookup('member');
        if (!$tok) return false;

        $st = DB::getInstance()->getConnection()->prepare(
            'SELECT id, password_set_at FROM members WHERE id = :id');
        $st->execute(['id' => $tok['user_id']]);
        $row = $st->fetch();

        if (!$row || (string) ($row['password_set_at'] ?? '') !== (string) ($tok['pw_stamp'] ?? '')) {
            Remember::drop($tok);
            return false;
        }

        session_regenerate_id(true);
        $_SESSION['member_row_id']   = (int) $row['id'];
        $_SESSION['member_pw_stamp'] = $row['password_set_at'] ?? null;

        Remember::touch($tok);
        return true;
    }

    /** The signed-in member's row, or null. */
    public static function current(): ?array {
        return self::check() ? self::$row : null;
    }

    /** Memberships the signed-in Member ID already has, keyed by chapter key. */
    public static function heldChapters(): array {
        if (self::$held !== null) return self::$held;
        $m = self::current();
        if ($m === null) return self::$held = [];

        $held = [];
        try {
            $st = DB::getInstance()->getConnection()->prepare(
                "SELECT chapter, status, expires_at FROM members
                 WHERE member_id = :mid AND status <> 'rejected'");
            $st->execute(['mid' => $m['member_id']]);
            foreach ($st->fetchAll() as $r) {
                $held[(string) $r['chapter']] = [
                    'status'     => (string) $r['status'],
                    'expires_at' => $r['expires_at'] ?? null,
                ];
            }
        } catch (Throwable $ex) {
            // Fall back to the row that is loaded, so the page still works.
            $held[(string) $m['chapter']] = [
                'status'     => (string) $m['status'],
                'expires_at' => $m['expires_at'] ?? null,
            ];
        }
        return self::$held = $held;
    }

    /** Active = approved and not past the expiry date, on ANY membership under this Member ID. */
    public static function isActive(): bool {
        $m = self::current();
        return $m !== null && (MemberAuthModel::isActive($m)
            || (new MemberAuthModel())->anyActive((string) $m['member_id']));
    }

    /** Send the visitor to the member login unless they are signed in. Call at the top of a gated page. */
    public static function requireLogin(): void {
        if (self::check()) return;
        $next = $_SERVER['REQUEST_URI'] ?? '';
        header('Location: /member/login' . (self::isSafeNext($next) ? '?next=' . urlencode($next) : ''));
        exit;
    }

    /** End the member session only, and forget this device's "keep me signed in" login so signing out really signs out. */
    public static function logout(): void {
        Remember::forget('member');
        unset($_SESSION['member_row_id'], $_SESSION['member_pw_stamp']);
        self::$row = null;
        self::$held = null;
        if (session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
    }

    /** Sign out on ALL devices, then this one. */
    public static function logoutEverywhere(): void {
        $rowId = (int) ($_SESSION['member_row_id'] ?? 0);

        if ($rowId > 0) {
            try {
                $db = DB::getInstance()->getConnection();
                $st = $db->prepare('SELECT password_set_at FROM members WHERE id = :id');
                $st->execute(['id' => $rowId]);
                $cur = $st->fetchColumn();

                // Stored as UTC, like every date written by MemberAuthModel.
                $new = gmdate('Y-m-d H:i:s');
                if ($cur && strtotime($cur . ' UTC') >= strtotime($new . ' UTC')) {
                    $new = gmdate('Y-m-d H:i:s', strtotime($cur . ' UTC') + 1);
                }
                $db->prepare('UPDATE members SET password_set_at = :n WHERE id = :id')
                   ->execute(['n' => $new, 'id' => $rowId]);
            } catch (Throwable $e) {
                app_log_ignored('member_session.php:logoutEverywhere', $e);
            }
            Remember::forgetAll('member', $rowId);
        }

        self::logout();
    }

    /** Dashboard */
    public static function isSafeNext($next): bool {
        if (!is_string($next)) return false;
        if (strpos($next, "\n") !== false || strpos($next, "\r") !== false) return false;
        if (strpos($next, '\\') !== false) return false;          // /\evil.com is treated as //evil.com by browsers
        if (strpos($next, '//') === 0) return false;
        if (preg_match('#^/member/(login|logout)(/|\?|$)#', $next) === 1) return false;
        return preg_match('#^/(support|contests|member(/[A-Za-z0-9_\-]+)*)(/|\?|$)#', $next) === 1;
    }
}
