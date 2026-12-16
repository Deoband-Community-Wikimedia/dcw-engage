<?php
require_once __DIR__ . '/../models/WikiActivityModel.php';
require_once __DIR__ . '/../models/MemberProfileModel.php';
require_once __DIR__ . '/member_session.php';

/**
 * Wikimedia OAuth 2.0 sign-in, identity only. Settings come from the 'wikimedia_oauth' section of includes/config.php
 * (client_id, client_secret, and optionally redirect; it defaults to app.url + /contests/callback).
 * The access token is used once to read the profile and is never stored.
 */
class WmOAuth
{
    private const BASE = 'https://meta.wikimedia.org/w/rest.php/oauth2';

    private static function cfg(): array
    {
        static $c = null;
        if ($c === null) {
            $all = is_file(__DIR__ . '/config.php') ? (array) (require __DIR__ . '/config.php') : [];
            $c = (array) ($all['wikimedia_oauth'] ?? []);
            if (empty($c['redirect']) && !empty($all['app']['url'])) $c['redirect'] = rtrim((string) $all['app']['url'], '/') . '/contests/callback';
        }
        return $c;
    }

    public static function configured(): bool
    {
        $c = self::cfg();
        return !empty($c['client_id']) && !empty($c['client_secret']) && !empty($c['redirect']);
    }

    public static function authorizeUrl(string $state): string
    {
        return self::BASE . '/authorize?' . http_build_query([
            'response_type' => 'code', 'client_id' => self::cfg()['client_id'], 'redirect_uri' => self::cfg()['redirect'], 'state' => $state,
        ]);
    }

    /** Exchange the code, read the profile (sub, username, blocked, email, confirmed_email). */
    public static function profile(string $code): array
    {
        $tok = self::call(self::BASE . '/access_token', [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query([
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::cfg()['redirect'],
            'client_id' => self::cfg()['client_id'], 'client_secret' => self::cfg()['client_secret'],
        ])]);
        if (empty($tok['access_token'])) throw new RuntimeException('No access token');
        $p = self::call(self::BASE . '/resource/profile', [CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $tok['access_token']]]);
        if (empty($p['sub']) || empty($p['username'])) throw new RuntimeException('Profile incomplete');
        return $p;
    }

    private static function call(string $url, array $opts): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, $opts + [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_USERAGENT => WikiActivityModel::UA]);
        $body = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $data = is_string($body) ? json_decode($body, true) : null;
        if ($http !== 200 || !is_array($data)) throw new RuntimeException('Wikimedia OAuth call failed (HTTP ' . $http . ')');
        return $data;
    }
}

class ContestAuth
{
    private static bool $done = false;
    private static ?array $user = null;

    /**
     * The signed-in participant: ['key', 'username', 'email', 'member', 'portal'], or null.
     *
     * A member who is signed in to the portal (Member ID + password) needs no Wikimedia login: their Member ID and
     * their VERIFIED Wikimedia username are used. Verified matters: entries are counted by username, so the portal
     * must know the member owns that account. Everyone else signs in with Wikimedia (session key contest_user).
     */
    public static function user(): ?array
    {
        if (self::$done) return self::$user;
        self::$done = true;
        try {
            $m = MemberSession::current();
            $name = $m ? (new MemberProfileModel())->verifiedUsername((string) $m['member_id']) : '';
            if ($m && $name !== '') {
                return self::$user = ['key' => (string) $m['member_id'], 'username' => $name,
                    'email' => strtolower((string) ($m['email'] ?? '')), 'member' => true, 'portal' => true];
            }
        } catch (Throwable $e) { app_log('Contest member lookup failed: ' . $e->getMessage()); }
        return self::$user = $_SESSION['contest_user'] ?? null;
    }
}
