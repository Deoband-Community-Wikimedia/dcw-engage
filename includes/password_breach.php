<?php
/**
 * Breached-password check for NEW passwords, using the Have I Been Pwned range API.
 * Only the first 5 characters of the password's SHA-1 hash leave the server. If the service
 * cannot be reached the password is accepted, so an outage never blocks anyone.
 * Switch off with security.breached_password_check => false in config.php.
 */
require_once __DIR__ . '/app_log.php';

class PasswordBreach
{
    public const MESSAGE = 'This password has appeared in a known data breach. Please choose a different one.';

    /** @var callable|null fn(string $prefix): ?string. Replaces the network call in tests. */
    private static $fetcher = null;

    public static function useFetcherForTests(?callable $fetcher): void { self::$fetcher = $fetcher; }

    public static function isBreached(string $password): bool
    {
        if (!self::$fetcher && !self::enabled()) return false;
        $hash = strtoupper(sha1($password));
        $body = (self::$fetcher ?? [self::class, 'fetch'])(substr($hash, 0, 5));
        if ($body === null) {
            app_log('Breached-password check unavailable; password accepted without it.');
            return false;
        }
        // Lines are SUFFIX:COUNT. Padding lines, added to hide the response size, have a count of 0.
        return preg_match('/^' . substr($hash, 5) . ':0*[1-9]/mi', $body) === 1;
    }

    private static function enabled(): bool
    {
        $file = __DIR__ . '/config.php';
        $config = is_file($file) ? require $file : [];
        return (bool) ($config['security']['breached_password_check'] ?? true);
    }

    private static function fetch(string $prefix): ?string
    {
        $url = 'https://api.pwnedpasswords.com/range/' . $prefix;
        $headers = ['Add-Padding: true', 'User-Agent: DCW-Engage'];
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers,
                CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => 3]);
            $body = curl_exec($ch);
            $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            return is_string($body) && $status === 200 ? $body : null;
        }
        $context = stream_context_create(['http' => ['timeout' => 3, 'header' => implode("\r\n", $headers)]]);
        $body = @file_get_contents($url, false, $context);
        return is_string($body) && $body !== '' ? $body : null;
    }
}
