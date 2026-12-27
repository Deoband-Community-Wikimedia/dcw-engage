<?php
/**
 * DCW Engage - Admin Authentication
 *
 * Session based login for the organizer workspace.
 * Every view under /admin must call Auth::requireLogin() before it renders
 * anything, including before it reads $_GET or touches the database.
 *
 * ROLES
 * An account can hold several roles (admin_user_roles). admin_users.role holds
 * the primary one. Ask "can this person do X?" with Auth::hasRole() or
 * Auth::hasAnyRole(), never by comparing Auth::role(), which is only the
 * primary role and exists so older code keeps working.
 *
 * KEEP ME SIGNED IN
 * A login can be remembered for up to 6 months from last use (includes/remember.php). When there is no live
 * session, check() restores one from that cookie, then runs its usual checks, so roles and the password stamp
 * are still read from the database on every request.
 *
 * TWO-FACTOR SIGN-IN (models/TwoFactorModel.php, views/admin/two_factor.php)
 * Owners and finance must use an authenticator app; everyone else may. A correct password for such an account does
 * NOT start a session: it starts a short-lived "pending" sign-in (no admin_id, so nothing treats it as signed in)
 * that only /admin/2fa can finish, with a code from the app or a recovery code. check() also refuses any session
 * for an owner or finance account that has no two-factor, so no view, and not /file either, can be reached around it.
 * Remember-me for those roles lasts 30 days at most, and a remembered or restored session counts as NOT recently
 * confirmed: role changes always ask again, payments and bulk email only if the device was not confirmed lately.
 *
 * CONFIDENTIALITY AGREEMENT (models/TeamAgreementModel.php, views/admin/agreement.php)
 * A signed-in account that has not accepted the current version has no access: check() is false and requireLogin()
 * sends it to /admin/agreement. signedIn() is check() without that rule, for the pages that must work before it.
 *
 * RE-CONFIRMING FOR SENSITIVE ACTIONS
 * Auth::requireRecentAuth() on a POST handler (role changes; payments and bulk email use requireSensitiveAuth()) asks for the password (and the
 * two-factor code) when the last sign-in or confirmation was more than REAUTH_SECONDS ago. It shows the person's
 * own form fields back as hidden inputs, so confirming carries on with the same request and nothing is retyped.
 */

require_once __DIR__ . '/remember.php';
require_once __DIR__ . '/rate_limiter.php';
require_once __DIR__ . '/../models/TwoFactorModel.php';
require_once __DIR__ . '/../models/TeamAgreementModel.php';

class Auth {
    /**
     * Minimum password length, and the single place it is defined.
     *
     * It used to be hard-coded in bin/create_admin.php and again in
     * InviteModel, which is how two account-creation paths end up disagreeing
     * with each other. Everything now reads this.
     */
    public const MIN_PASSWORD_LENGTH = 8;

    /**
     * Every role that exists, highest privilege first. The first one an
     * account holds is its primary role. InviteModel::ROLES reads this, so
     * adding a role means editing it here only.
     *
     * 'member_support' is shown to people as "DCW Support" (see
     * MemberTicketModel::SUPPORT_LABEL and team_role_label()). The stored key
     * stays member_support so existing rows keep working.
     */
    public const ROLES = [
        'owner',
        'organizer',
        'finance',
        'support_reviewer',
        'member_support',
        'membership_reviewer',
        'membership_coordinator',
        'technical_manager',
    ];

    /** Failed attempts from one session before a cooldown starts (the first, cookie-based layer). */
    private const MAX_ATTEMPTS = 5;

    /** How long that cooldown lasts, in seconds. Also the window of the database limits below. */
    private const LOCKOUT_SECONDS = 900;

    /**
     * Database-backed limits (includes/rate_limiter.php), which clearing cookies does not reset.
     * Per account across all addresses, and per IP across all accounts. The IP limit is the higher one
     * because several organizers can share one office or phone network.
     */
    private const DB_MAX_PER_ACCOUNT = 10;
    private const DB_MAX_PER_IP      = 20;

    /** Wrong second-factor codes (or re-confirmations) per account in LOCKOUT_SECONDS. A code has only a million values. */
    private const DB_MAX_2FA_PER_ACCOUNT = 5;

    /** How long a sign-in may wait at the second-factor step, and how many wrong codes it gets. */
    private const PENDING_SECONDS   = 600;
    private const PENDING_MAX_TRIES = 5;

    /** A password check (or sign-in) counts as recent for this long, for the sensitive actions. */
    public const REAUTH_SECONDS = 900;

    /** On a remembered device, payments and bulk email accept a confirmation used within this long. */
    public const SENSITIVE_IDLE_SECONDS = 15 * 86400;

    /** Remember-me for roles that must use two-factor: at most this many days, from the day it was made. */
    public const REMEMBER_PRIVILEGED_DAYS = 30;

    /**
     * A structurally valid bcrypt hash that no password matches.
     * Verified against when the email is unknown so that the response time
     * does not reveal which addresses belong to real organizers.
     */
    private const DUMMY_HASH = '$2y$10$OuT1..v46RCs9DMbVq3KAOKlt3.02ymH0mlNsAbFT1dmyo8h4gcc.';

    /** Roles loaded for this request by check()/attempt(). */
    private static $roles = null;

    /**
     * Attempt a login. Returns null on success, or a message on failure.
     * The message is deliberately vague — it never distinguishes an unknown
     * email from a wrong password.
     *
     * $remember = true also remembers this device for up to 6 months (the
     * "Keep me signed in" checkbox). False clears any earlier remembered
     * login on this device, so an unticked box means what it says.
     */
    public static function attempt($email, $password, $remember = false) {
        $rules = self::loginRules((string) $email);
        $wait = max(self::lockoutRemaining(), RateLimiter::retryAfter('admin_login', $rules));
        if ($wait > 0) {
            return "Too many failed attempts. Try again in " . RateLimiter::minutes($wait) . ".";
        }

        $db = DB::getInstance()->getConnection();
        $stmt = $db->prepare("SELECT id, email, password_hash, role, password_changed_at FROM admin_users WHERE email = :email");
        $stmt->execute(['email' => $email]);
        $admin = $stmt->fetch();

        // Always run the comparison, even when there is no such admin.
        $passwordOk = password_verify($password, $admin['password_hash'] ?? self::DUMMY_HASH);

        if (!$admin || !$passwordOk) {
            self::recordFailure();
            RateLimiter::hit('admin_login', $rules);
            return "Incorrect email or password.";
        }

        self::clearFailures();
        // Clear this account's count only. The IP's count stays, so signing in to one's own account
        // between guesses cannot reset the limit on guessing other accounts.
        RateLimiter::clear('admin_login', self::accountKey((string) $email));

        // Second factor? Owners and finance must have one; anyone who turned it on has to use it.
        try {
            $gate = self::twoFactorGate((int) $admin['id'], self::rolesFor((int) $admin['id'], (string) ($admin['role'] ?? '')));
        } catch (Throwable $e) {
            app_log_ignored('auth.php:twoFactorGate', $e);
            return 'Sign-in is not available right now. Please try again in a moment.';   // never skip the check on an error
        }
        if ($gate !== 'none') {
            // A new session id, and NO admin_id: only /admin/2fa can finish this sign-in.
            session_regenerate_id(true);
            unset($_SESSION['admin_id'], $_SESSION['admin_email'], $_SESSION['admin_pw_stamp'], $_SESSION['admin_auth_at']);
            $_SESSION['pending_2fa'] = [
                'admin_id' => (int) $admin['id'],
                'mode'     => $gate,                       // 'verify' (has one) or 'setup' (must set one up)
                'remember' => (bool) $remember,
                'pw_stamp' => $admin['password_changed_at'],
                'expires'  => time() + self::PENDING_SECONDS,
                'tries'    => 0,
                'secret'   => null,
            ];
            return null;
        }

        self::establish($admin, (bool) $remember);
        return null;
    }

    /**
     * Starts the real session for an account whose sign-in is complete (password, and second factor if it has one).
     * $admin: id, email, password_changed_at, role.
     */
    private static function establish(array $admin, bool $remember): void {
        $db = DB::getInstance()->getConnection();

        // New session id on privilege change, so a fixated cookie is useless.
        session_regenerate_id(true);
        unset($_SESSION['pending_2fa']);

        $_SESSION['admin_id']    = (int) $admin['id'];
        $_SESSION['admin_email'] = $admin['email'];
        // Remembered so a later password change can invalidate this session.
        $_SESSION['admin_pw_stamp'] = $admin['password_changed_at'];
        // The moment the person proved who they are: the sensitive actions look at this.
        $_SESSION['admin_auth_at'] = time();
        self::loadRoles((int) $admin['id'], (string) ($admin['role'] ?? ''));

        $db->prepare("UPDATE admin_users SET last_login = NOW() WHERE id = :id")
           ->execute(['id' => $admin['id']]);

        if ($remember) {
            Remember::issue('admin', (int) $admin['id'], $admin['password_changed_at'], self::rememberDays(self::roles()));
        } else {
            Remember::forget('admin');
        }
    }

    // ------------------------------------------------------------------------------------------------
    // Two-factor sign-in
    // ------------------------------------------------------------------------------------------------

    /**
     * What a correct password still needs: 'verify' (the account has two-factor: ask for a code), 'setup' (it must
     * have one and does not: set it up first) or 'none'. Always 'none' while two-factor is not active on this
     * server (switched off in config, no encryption key, or the migration has not been run).
     */
    private static function twoFactorGate(int $adminId, array $roles): string {
        if (!TwoFactorModel::active()) return 'none';
        if ((new TwoFactorModel())->isEnrolled($adminId)) return 'verify';
        return TwoFactorModel::rolesRequire($roles) ? 'setup' : 'none';
    }

    /** The sign-in waiting for its second factor, or null (none, or it timed out). */
    public static function pending(): ?array {
        $p = $_SESSION['pending_2fa'] ?? null;
        if (!is_array($p)) return null;
        if (($p['expires'] ?? 0) < time()) {
            unset($_SESSION['pending_2fa']);
            return null;
        }
        return $p;
    }

    /** Drops a waiting sign-in (the person chose to start again, or it failed). */
    public static function cancelPending(): void {
        unset($_SESSION['pending_2fa']);
    }

    /** The secret being set up in a forced set-up sign-in. Made once, kept in the session until confirmed. */
    public static function pendingSecret(): ?string {
        $p = self::pending();
        if (!$p || $p['mode'] !== 'setup') return null;
        if (empty($p['secret'])) {
            $_SESSION['pending_2fa']['secret'] = Totp::generateSecret();
        }
        return $_SESSION['pending_2fa']['secret'];
    }

    /** The email of the waiting sign-in, for the QR code label. Null when none. */
    public static function pendingEmail(): ?string {
        $p = self::pending();
        if (!$p) return null;
        $st = DB::getInstance()->getConnection()->prepare('SELECT email FROM admin_users WHERE id = :id');
        $st->execute(['id' => $p['admin_id']]);
        $e = $st->fetchColumn();
        return $e === false ? null : (string) $e;
    }

    /**
     * Second step of a sign-in that has two-factor: checks the typed code (authenticator or recovery code).
     * Returns ['ok' => bool, 'error' => message or null, 'kind' => 'totp'|'recovery'|null, 'admin_id' => int|null,
     *          'email' => string|null, 'codes_left' => int|null].
     * Wrong codes are counted per account in the database and per sign-in attempt, so clearing cookies does not help.
     */
    public static function verifySecondFactor(string $code): array {
        $fail = fn(string $m) => ['ok' => false, 'error' => $m, 'kind' => null, 'admin_id' => null, 'email' => null, 'codes_left' => null];
        $p = self::pending();
        if (!$p || $p['mode'] !== 'verify') return $fail('Your sign-in timed out. Please sign in again.');

        $id = (int) $p['admin_id'];
        $rules = self::secondFactorRules($id);
        $wait = RateLimiter::retryAfter('admin_2fa', $rules);
        if ($wait > 0) return $fail('Too many wrong codes. Try again in ' . RateLimiter::minutes($wait) . '.');

        $tf = new TwoFactorModel();
        $kind = $tf->verify($id, $code);
        if ($kind === null) {
            RateLimiter::hit('admin_2fa', $rules);
            $_SESSION['pending_2fa']['tries'] = (int) $p['tries'] + 1;
            if ($_SESSION['pending_2fa']['tries'] >= self::PENDING_MAX_TRIES) {
                self::cancelPending();
                return $fail('Too many wrong codes. Please sign in again.');
            }
            return $fail('That code is not right. Check the code in your authenticator app, or use a recovery code.');
        }

        RateLimiter::clear('admin_2fa', self::secondFactorKey($id));
        $admin = self::finishPending();
        if (!$admin) return $fail('Your sign-in timed out. Please sign in again.');
        return ['ok' => true, 'error' => null, 'kind' => $kind, 'admin_id' => $id, 'email' => (string) $admin['email'],
                'codes_left' => $kind === 'recovery' ? $tf->remainingCodes($id) : null];
    }

    /**
     * Last step of a forced set-up sign-in: $code must come from the pending secret. Saves the secret, makes the
     * recovery codes and completes the sign-in. Returns ['ok', 'error', 'codes' => plain-text recovery codes, 'email'].
     */
    public static function confirmPendingSetup(string $code): array {
        $fail = fn(string $m) => ['ok' => false, 'error' => $m, 'codes' => [], 'email' => null, 'admin_id' => null];
        $p = self::pending();
        $secret = self::pendingSecret();
        if (!$p || $secret === null) return $fail('Your sign-in timed out. Please sign in again.');

        $id = (int) $p['admin_id'];
        $rules = self::secondFactorRules($id);
        $wait = RateLimiter::retryAfter('admin_2fa', $rules);
        if ($wait > 0) return $fail('Too many wrong codes. Try again in ' . RateLimiter::minutes($wait) . '.');

        $step = TwoFactorModel::verifyAgainst($secret, $code);
        if ($step === null) {
            RateLimiter::hit('admin_2fa', $rules);
            $_SESSION['pending_2fa']['tries'] = (int) $p['tries'] + 1;
            if ($_SESSION['pending_2fa']['tries'] >= self::PENDING_MAX_TRIES * 2) {   // set-up gets more room: typing the first code is where people slip
                self::cancelPending();
                return $fail('Too many wrong codes. Please sign in again.');
            }
            return $fail('That code is not right. Make sure the app shows the DCW Engage entry, then type the 6 digits it shows now.');
        }

        $codes = (new TwoFactorModel())->enroll($id, $secret, $step);
        RateLimiter::clear('admin_2fa', self::secondFactorKey($id));
        $admin = self::finishPending();
        if (!$admin) return $fail('Your sign-in timed out. Please sign in again.');
        return ['ok' => true, 'error' => null, 'codes' => $codes, 'email' => (string) $admin['email'], 'admin_id' => $id];
    }

    /**
     * Turns the pending sign-in into a real session. Checks the account again first: gone, or its password changed
     * while the person was at this step, ends it. Returns the account row or null.
     */
    private static function finishPending(): ?array {
        $p = self::pending();
        if (!$p) return null;
        $st = DB::getInstance()->getConnection()->prepare('SELECT id, email, role, password_changed_at FROM admin_users WHERE id = :id');
        $st->execute(['id' => $p['admin_id']]);
        $admin = $st->fetch();
        if (!$admin || (string) $admin['password_changed_at'] !== (string) $p['pw_stamp']) {
            self::cancelPending();
            return null;
        }
        self::establish($admin, (bool) $p['remember']);
        return $admin;
    }

    private static function secondFactorKey(int $adminId): string {
        return '2fa:' . $adminId;
    }

    private static function secondFactorRules(int $adminId): array {
        return [
            RateLimiter::rule(self::secondFactorKey($adminId), self::DB_MAX_2FA_PER_ACCOUNT, self::LOCKOUT_SECONDS),
            RateLimiter::rule('ip:' . RateLimiter::ip(), self::DB_MAX_PER_IP, self::LOCKOUT_SECONDS),
        ];
    }

    /**
     * An owner or finance account with no two-factor must not have a session at all. Used by check(), so this
     * holds for every page. False when two-factor is not active on this server.
     */
    private static function twoFactorMissing(int $adminId, array $roles): bool {
        if (!TwoFactorModel::rolesRequire($roles) || !TwoFactorModel::active()) return false;
        try {
            return !(new TwoFactorModel())->isEnrolled($adminId);
        } catch (Throwable $e) {
            app_log_ignored('auth.php:twoFactorMissing', $e);
            return true;   // cannot tell: do not let the session through
        }
    }

    // ------------------------------------------------------------------------------------------------
    // Remember-me policy
    // ------------------------------------------------------------------------------------------------

    /** Days a remembered login may last for these roles: REMEMBER_PRIVILEGED_DAYS for owner and finance, else null (the usual 6 months). */
    public static function rememberDays(array $roles): ?int {
        return TwoFactorModel::rolesRequire($roles) ? self::REMEMBER_PRIVILEGED_DAYS : null;
    }

    /**
     * May a remembered login made at $createdUtc (UTC "Y-m-d H:i:s") still be used by an account with these roles?
     * Owners and finance: only within REMEMBER_PRIVILEGED_DAYS of the day it was made, even if it was made, years
     * ago in effect, under the old 6-month rule or before the person became an owner.
     */
    public static function rememberAllowed(array $roles, string $createdUtc, ?int $now = null): bool {
        $days = self::rememberDays($roles);
        if ($days === null) return true;
        $created = strtotime($createdUtc . ' UTC');
        if ($created === false) return false;
        return (($now ?? time()) - $created) <= $days * 86400;
    }

    // ------------------------------------------------------------------------------------------------
    // Re-confirming for sensitive actions
    // ------------------------------------------------------------------------------------------------

    /** Did this session's person prove who they are (sign-in or confirmation) within $maxAge seconds? */
    public static function recentlyAuthenticated(int $maxAge = self::REAUTH_SECONDS, ?int $now = null): bool {
        $at = (int) ($_SESSION['admin_auth_at'] ?? 0);
        return $at > 0 && (($now ?? time()) - $at) <= $maxAge && $at <= ($now ?? time()) + 5;
    }

    /**
     * Checks the password (and the two-factor code, for an account that has two-factor) of the signed-in person.
     * Returns null when right (and marks the session as freshly confirmed) or an error message. Wrong tries are
     * counted per account in the database, like a sign-in.
     */
    public static function verifyReauth(string $password, string $code = ''): ?string {
        $id = (int) ($_SESSION['admin_id'] ?? 0);
        if ($id <= 0) return 'You are signed out. Please sign in again.';

        $rules = [
            RateLimiter::rule('reauth:' . $id, self::DB_MAX_2FA_PER_ACCOUNT, self::LOCKOUT_SECONDS),
            RateLimiter::rule('ip:' . RateLimiter::ip(), self::DB_MAX_PER_IP, self::LOCKOUT_SECONDS),
        ];
        $wait = RateLimiter::retryAfter('admin_reauth', $rules);
        if ($wait > 0) return 'Too many wrong tries. Try again in ' . RateLimiter::minutes($wait) . '.';

        $st = DB::getInstance()->getConnection()->prepare('SELECT password_hash FROM admin_users WHERE id = :id');
        $st->execute(['id' => $id]);
        $hash = $st->fetchColumn();
        $ok = password_verify($password, $hash === false ? self::DUMMY_HASH : (string) $hash) && $hash !== false;

        // The code is only asked for, and so only checked, when the account has two-factor.
        if ($ok && TwoFactorModel::active()) {
            $tf = new TwoFactorModel();
            if ($tf->isEnrolled($id)) {
                $ok = $tf->verify($id, $code) !== null;
            }
        }

        if (!$ok) {
            RateLimiter::hit('admin_reauth', $rules);
            return 'The password or code is not right.';
        }
        RateLimiter::clear('admin_reauth', 'reauth:' . $id);
        $_SESSION['admin_auth_at'] = time();
        Remember::confirm('admin', $id);
        return null;
    }

    /** Is a device confirmation last used at $confirmedUtc (UTC "Y-m-d H:i:s") still good? */
    public static function deviceConfirmationValid(?string $confirmedUtc, ?int $now = null): bool {
        $at = $confirmedUtc === null ? false : strtotime($confirmedUtc . ' UTC');
        $now = $now ?? time();
        return $at !== false && ($now - $at) <= self::SENSITIVE_IDLE_SECONDS && $at <= $now + 5;
    }

    /**
     * The guard for payments and bulk email; same place in a handler as requireRecentAuth(). A remembered device
     * is not asked again while these actions (or a sign-in) happened within SENSITIVE_IDLE_SECONDS, and each one
     * restarts that window. Without a remembered device it is exactly requireRecentAuth().
     * Team changes and two-factor resets must keep using requireRecentAuth().
     */
    public static function requireSensitiveAuth(): void {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return;
        $id = (int) ($_SESSION['admin_id'] ?? 0);
        if (!self::deviceConfirmationValid(Remember::confirmedAt('admin', $id))) {
            self::requireRecentAuth();   // shows the confirm page and stops, unless confirmed just now
        }
        Remember::confirm('admin', $id);
    }

    /**
     * Stores a new password for the signed-in account. The caller has already checked the rules and the current
     * password (verifyReauth()). Every other session, remembered device and reset link of the account stops
     * working; this session carries on, and stays remembered if it was.
     */
    public static function changePassword(string $newPassword): void {
        $id = (int) ($_SESSION['admin_id'] ?? 0);
        if ($id <= 0) return;
        $db = DB::getInstance()->getConnection();
        $remembered = Remember::lookup('admin');

        // At least one second past the old stamp, so the new value always differs from it.
        $db->prepare(
            "UPDATE admin_users
             SET password_hash = :hash,
                 password_changed_at = GREATEST(NOW(), DATE_ADD(COALESCE(password_changed_at, NOW()), INTERVAL 1 SECOND))
             WHERE id = :id"
        )->execute(['hash' => password_hash($newPassword, PASSWORD_DEFAULT), 'id' => $id]);
        $db->prepare('UPDATE password_resets SET invalidated_at = NOW()
                      WHERE admin_id = :id AND used_at IS NULL AND invalidated_at IS NULL')->execute(['id' => $id]);

        $st = $db->prepare('SELECT password_changed_at FROM admin_users WHERE id = :id');
        $st->execute(['id' => $id]);
        $stamp = $st->fetchColumn();

        session_regenerate_id(true);
        $_SESSION['admin_pw_stamp'] = $stamp;

        Remember::forgetAll('admin', $id);
        if ($remembered && (int) $remembered['user_id'] === $id) {
            Remember::issue('admin', $id, $stamp, self::rememberDays(self::roles()));
        }
    }

    /** Does the signed-in account have two-factor on (so the confirm form should ask for a code)? */
    public static function hasTwoFactor(): bool {
        $id = (int) ($_SESSION['admin_id'] ?? 0);
        if ($id <= 0 || !TwoFactorModel::active()) return false;
        try { return (new TwoFactorModel())->isEnrolled($id); } catch (Throwable $e) { return false; }
    }

    /**
     * Call at the top of a POST handler that moves money, changes access or sends to many people, AFTER the CSRF
     * check and BEFORE the one-time submit token is used. When the person has not signed in or confirmed in the
     * last $maxAge seconds, this shows a "confirm your password" page and stops. The page repeats the form's own
     * fields as hidden inputs, so confirming sends the SAME request again with nothing retyped; a chosen file
     * cannot be repeated, and the page says so. Not a GET guard: on any other method it does nothing.
     */
    public static function requireRecentAuth(int $maxAge = self::REAUTH_SECONDS): void {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return;
        if (self::recentlyAuthenticated($maxAge)) return;

        $error = '';
        if (isset($_POST['reauth_password'])) {
            $error = (string) self::verifyReauth((string) $_POST['reauth_password'], (string) ($_POST['reauth_code'] ?? ''));
            if ($error === '') {
                unset($_POST['reauth_password'], $_POST['reauth_code']);   // the handler carries on as if they were never sent
                return;
            }
        }

        $droppedFile = false;
        foreach ($_FILES as $f) {
            if (is_array($f) && (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) $droppedFile = true;
        }
        $replay = self::replayFields($_POST);
        $needCode = self::hasTwoFactor();

        if (!function_exists('engage_header')) require_once __DIR__ . '/engage_page.php';
        http_response_code(200);
        header('Cache-Control: no-store');
        require __DIR__ . '/../views/admin/reauth.php';
        exit;
    }

    /**
     * Hidden inputs that repeat a POST: nested arrays keep their shape (roles[], chapters[]). The confirm fields
     * themselves are left out. Everything is escaped.
     */
    public static function replayFields(array $post, string $prefix = ''): string {
        $html = '';
        $isList = $post === [] || array_keys($post) === range(0, count($post) - 1);
        foreach ($post as $k => $v) {
            if ($prefix === '' && ($k === 'reauth_password' || $k === 'reauth_code')) continue;
            $name = $prefix === '' ? (string) $k : $prefix . '[' . ($isList ? '' : (string) $k) . ']';
            if (is_array($v)) {
                $html .= self::replayFields($v, $name);
            } else {
                $html .= '<input type="hidden" name="' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8')
                       . '" value="' . htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8') . '">';
            }
        }
        return $html;
    }

    /**
     * Is there an authenticated admin on this session, who may use the workspace?
     *
     * With no live session, a valid "keep me signed in" cookie is tried first (restoreFromCookie()). Whatever
     * way the session came about, the checks below run on it.
     *
     * Also confirms the account has not changed password since this session
     * started. PHP has no way to enumerate and delete another user's session
     * files, so instead each session carries the password_changed_at value it
     * was issued under, and a mismatch ends it here. That is what makes
     * "reset my password" actually evict a session somebody else is holding.
     *
     * The same lookup refreshes the account's roles on every request, so a
     * role granted or taken away on the Team page applies on the person's
     * very next page load rather than at their next sign-in.
     */
    public static function check() {
        return self::signedIn() && !(new TeamAgreementModel())->needsAcceptance((int) $_SESSION['admin_id']);
    }

    /** A valid session, whether or not the agreement has been accepted. Use check() to grant access. */
    public static function signedIn() {
        if (empty($_SESSION['admin_id']) && !self::restoreFromCookie()) {
            return false;
        }

        // One indexed lookup per admin request. The workspace has a handful of
        // accounts, so this is far cheaper than the alternative of leaving a
        // compromised session alive.
        $stmt = DB::getInstance()->getConnection()
            ->prepare("SELECT password_changed_at, role FROM admin_users WHERE id = :id");
        $stmt->execute(['id' => $_SESSION['admin_id']]);
        $row = $stmt->fetch();
        // Account deleted underneath the session.
        if (!$row) {
            self::logout();
            return false;
        }

        $current = $row['password_changed_at'];
        $issued  = $_SESSION['admin_pw_stamp'] ?? null;

        if ($current !== $issued) {
            self::logout();
            return false;
        }

        self::loadRoles((int) $_SESSION['admin_id'], (string) ($row['role'] ?? ''));

        // Owners and finance cannot have a session without two-factor (a role just granted, or the feature just
        // switched on, ends their current session here; signing in again walks them through the set-up).
        if (self::twoFactorMissing((int) $_SESSION['admin_id'], self::$roles ?? [])) {
            self::logout();
            return false;
        }

        return true;
    }

    /**
     * Rebuild a session from the "keep me signed in" cookie. Returns true when one was restored.
     *
     * Needs the session started and no output sent yet (the session id is renewed and the cookie's expiry is
     * extended), so it quietly does nothing otherwise. A token whose password stamp no longer matches the
     * account (the password was changed or reset since) is deleted.
     */
    private static function restoreFromCookie() {
        if (headers_sent() || session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }

        $tok = Remember::lookup('admin');
        if (!$tok) {
            return false;
        }

        $stmt = DB::getInstance()->getConnection()
            ->prepare("SELECT id, email, role, password_changed_at FROM admin_users WHERE id = :id");
        $stmt->execute(['id' => $tok['user_id']]);
        $admin = $stmt->fetch();

        if (!$admin || (string) ($admin['password_changed_at'] ?? '') !== (string) ($tok['pw_stamp'] ?? '')) {
            Remember::drop($tok);
            return false;
        }

        // Owners and finance: a remembered login is good for 30 days from the day it was made, whatever the cookie
        // itself says (it may predate the current limit, or the person may have become an owner since).
        $roles = self::rolesFor((int) $admin['id'], (string) ($admin['role'] ?? ''));
        if (!self::rememberAllowed($roles, (string) ($tok['created_at'] ?? ''))) {
            Remember::drop($tok);
            return false;
        }

        session_regenerate_id(true);
        $_SESSION['admin_id']       = (int) $admin['id'];
        $_SESSION['admin_email']    = $admin['email'];
        $_SESSION['admin_pw_stamp'] = $admin['password_changed_at'];
        // A remembered device is not a fresh sign-in: the sensitive actions ask for the password again.
        unset($_SESSION['admin_auth_at']);

        // Owners and finance: the expiry does not slide forward with use.
        Remember::touch($tok, self::rememberDays($roles) === null);
        return true;
    }

    /**
     * Halt the request and send the visitor to the login screen unless they
     * are signed in. Call this at the very top of every admin view.
     */
    public static function requireLogin() {
        if (self::check()) {
            return;
        }

        $next = $_SERVER['REQUEST_URI'] ?? '';
        $page = self::signedIn() ? '/admin/agreement' : '/admin/login';
        header('Location: ' . $page . (self::isSafeNext($next) ? '?next=' . urlencode($next) : ''));
        exit;
    }

    public static function id() {
        return $_SESSION['admin_id'] ?? null;
    }

    public static function email() {
        return $_SESSION['admin_email'] ?? null;
    }

    /**
     * Is this the signed-in staff member's own address? Used so nobody reviews,
     * approves or pays a request they filed themselves (staff can be members too).
     */
    public static function isOwnEmail($email): bool {
        $mine = strtolower(trim((string) self::email()));
        return $mine !== '' && $mine === strtolower(trim((string) $email));
    }

    /**
     * Read the account's roles from admin_user_roles, add the primary role,
     * keep only roles that exist, and remember them for this request and in
     * the session. If admin_user_roles cannot be read (for example the
     * migration has not run yet) the primary role alone is used.
     */
    private static function loadRoles($adminId, $primaryRole) {
        $roles = self::rolesFor((int) $adminId, (string) $primaryRole);

        self::$roles = $roles;
        $_SESSION['admin_roles'] = $roles;
        $_SESSION['admin_role']  = $roles[0] ?? '';
    }

    /**
     * The roles an account holds, highest privilege first: its primary role plus admin_user_roles, keeping only roles
     * that exist. If admin_user_roles cannot be read (for example the migration has not run yet) the primary role
     * alone is used. Reads the database and changes nothing in the session.
     */
    private static function rolesFor(int $adminId, string $primaryRole): array {
        $held = [$primaryRole];

        try {
            $stmt = DB::getInstance()->getConnection()
                ->prepare("SELECT role FROM admin_user_roles WHERE admin_id = :id");
            $stmt->execute(['id' => $adminId]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $role) {
                $held[] = $role;
            }
        } catch (Throwable $e) {
            app_log_ignored('auth.php:195', $e);
            // Fall through with the primary role only.
        }

        $roles = [];
        foreach (self::ROLES as $role) {          // priority order
            if (in_array($role, $held, true)) {
                $roles[] = $role;
            }
        }
        return $roles;
    }

    /**
     * Every role the signed-in account holds, highest privilege first.
     * Unknown or blank values are dropped. An account with no valid role gets
     * an empty list, which means no access, not a silent promotion.
     */
    public static function roles() {
        if (self::$roles !== null) {
            return self::$roles;
        }

        $stored = $_SESSION['admin_roles'] ?? [];
        return is_array($stored) ? array_values(array_intersect(self::ROLES, $stored)) : [];
    }

    public static function hasRole($role) {
        return in_array($role, self::roles(), true);
    }

    /** True if the account holds at least one of the given roles. */
    public static function hasAnyRole($roles) {
        return (bool) array_intersect((array) $roles, self::roles());
    }

    /**
     * The primary (highest-privilege) role, or '' if the account has none.
     * Kept for older code. Use hasRole()/hasAnyRole() for permission checks,
     * because this ignores every other role the account holds.
     */
    public static function role() {
        return self::roles()[0] ?? '';
    }

    public static function isOwner() {
        return self::hasRole('owner');
    }

    /**
     * True for accounts that handle reimbursement payment execution (#71).
     * Mirrors isOwner() so views can gate finance-only screens the same way.
     */
    public static function isFinance() {
        return self::hasRole('finance');
    }

    /**
     * Gate for team management. Call at the top of any view that can create
     * or revoke access, after requireLogin().
     *
     * A signed-in organizer who is not an owner gets 403 rather than a
     * redirect to the login screen — they are authenticated, just not
     * authorised, and bouncing them to a form they have already passed reads
     * as a broken page.
     */
    public static function requireOwner() {
        self::requireLogin();

        if (self::isOwner()) {
            return;
        }

        if (!function_exists('engage_forbidden')) {
            require_once __DIR__ . '/engage_page.php';
        }
        engage_forbidden('Managing the organizer team is limited to workspace owners. Ask an owner if you need access.');
    }

    /**
     * Clear the session and its cookie completely, and forget this device's
     * "keep me signed in" login, so signing out really signs out.
     */
    public static function logout() {
        Remember::forget('admin');

        $_SESSION = [];
        self::$roles = null;

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'],
                $params['domain'],
                $params['secure'],
                $params['httponly']
            );
        }

        session_destroy();
    }

    /**
     * Sign out on ALL devices, then this one.
     *
     * Deletes every remembered login of this account, and moves password_changed_at forward, which is the stamp
     * every open session carries (see check()): sessions still open on other devices stop working on their very
     * next request. Note this reuses the password stamp, so if a page ever shows "password last changed", it
     * will show this moment.
     */
    public static function logoutEverywhere() {
        $id = (int) ($_SESSION['admin_id'] ?? 0);

        if ($id > 0) {
            try {
                // At least one second past the old stamp, so the new value always differs from it.
                DB::getInstance()->getConnection()->prepare(
                    "UPDATE admin_users
                     SET password_changed_at = GREATEST(NOW(), DATE_ADD(COALESCE(password_changed_at, NOW()), INTERVAL 1 SECOND))
                     WHERE id = :id"
                )->execute(['id' => $id]);
            } catch (Throwable $e) {
                app_log_ignored('auth.php:logoutEverywhere', $e);
            }
            Remember::forgetAll('admin', $id);
        }

        self::logout();
    }

    /**
     * Ends every session and every remembered device of ANOTHER account (an owner resetting someone's two-factor).
     * Same mechanism as logoutEverywhere(): the password stamp moves on, so each open session of that account fails its
     * next check(). Unlike Remember::forgetAll() it leaves the caller's own cookie alone.
     */
    public static function endSessionsFor(int $adminId): void {
        if ($adminId <= 0) return;
        $db = DB::getInstance()->getConnection();
        $db->prepare(
            "UPDATE admin_users
             SET password_changed_at = GREATEST(NOW(), DATE_ADD(COALESCE(password_changed_at, NOW()), INTERVAL 1 SECOND))
             WHERE id = :id"
        )->execute(['id' => $adminId]);
        $db->prepare("DELETE FROM remember_tokens WHERE user_type = 'admin' AND user_id = :id")->execute(['id' => $adminId]);
    }

    /**
     * Only ever redirect back to a path inside /admin on this host.
     * Rejects protocol relative values like //evil.com that the browser
     * would otherwise treat as an absolute URL.
     */
    public static function isSafeNext($next) {
        return is_string($next)
            && strpos($next, '/admin/') === 0
            && strpos($next, '//') !== 0
            && strpos($next, "\n") === false
            && strpos($next, "\r") === false;
    }

    private static function accountKey(string $email): string {
        return 'acct:' . strtolower(trim($email));
    }

    /** The database limits for one sign-in attempt: this account (when an email was typed) and this IP. */
    private static function loginRules(string $email): array {
        $rules = [RateLimiter::rule('ip:' . RateLimiter::ip(), self::DB_MAX_PER_IP, self::LOCKOUT_SECONDS)];
        if (trim($email) !== '') {
            $rules[] = RateLimiter::rule(self::accountKey($email), self::DB_MAX_PER_ACCOUNT, self::LOCKOUT_SECONDS);
        }
        return $rules;
    }

    private static function recordFailure() {
        $_SESSION['login_failures'] = ($_SESSION['login_failures'] ?? 0) + 1;
        if ($_SESSION['login_failures'] >= self::MAX_ATTEMPTS) {
            $_SESSION['login_locked_until'] = time() + self::LOCKOUT_SECONDS;
        }
    }

    private static function clearFailures() {
        unset($_SESSION['login_failures'], $_SESSION['login_locked_until']);
    }

    /**
     * Seconds left on the cooldown, or 0 if there is none.
     */
    private static function lockoutRemaining() {
        $until = $_SESSION['login_locked_until'] ?? 0;

        if ($until <= time()) {
            // Expired, so let them start fresh.
            if ($until) {
                self::clearFailures();
            }
            return 0;
        }

        return $until - time();
    }
}
