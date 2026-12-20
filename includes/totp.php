<?php
/**
 * DCW Engage - time-based one-time passwords (TOTP, RFC 6238) for staff two-factor sign-in.
 *
 * Works with Google Authenticator, Microsoft Authenticator, Authy, 1Password, Aegis and the like:
 * HMAC-SHA1, 6 digits, a new code every 30 seconds, secret shown as base32 or as a QR code.
 *
 * Pure functions, no session and no database, so tests can run them anywhere.
 *
 *   Totp::generateSecret()              20 random bytes as base32 (what the authenticator app stores)
 *   Totp::code($secret, $time)          the 6-digit code for a moment
 *   Totp::verify($secret, $input, $afterStep, &$matchedStep)
 *                                       is the typed code right now (one step either side, for clock drift),
 *                                       and newer than the last one accepted ($afterStep)? Codes are never
 *                                       accepted twice: the caller stores $matchedStep and passes it next time.
 *   Totp::uri($secret, $account, $issuer)   the otpauth:// text that goes in the QR code
 */
class Totp {
    public const DIGITS = 6;
    public const PERIOD = 30;
    /** Steps accepted either side of "now": 1 allows about 30 seconds of clock difference. */
    public const WINDOW = 1;

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function generateSecret(int $bytes = 20): string {
        return self::base32Encode(random_bytes($bytes));
    }

    public static function base32Encode(string $raw): string {
        $bits = '';
        foreach (str_split($raw) as $c) $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
        }
        return $out;   // no "=" padding: authenticator apps do not need it
    }

    /** Raw bytes of a base32 text (case, spaces, dashes and "=" ignored), or null when it holds anything else. */
    public static function base32Decode(string $text): ?string {
        $text = strtoupper(str_replace([' ', '-', '='], '', $text));
        if ($text === '') return null;
        $bits = '';
        foreach (str_split($text) as $c) {
            $v = strpos(self::ALPHABET, $c);
            if ($v === false) return null;
            $bits .= str_pad(decbin($v), 5, '0', STR_PAD_LEFT);
        }
        $raw = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) $raw .= chr(bindec($byte));   // leftover padding bits are dropped
        }
        return $raw;
    }

    /** The one-time code for the step $step (a step is PERIOD seconds since 1970). */
    public static function codeForStep(string $secret, int $step): string {
        $key = self::base32Decode($secret);
        if ($key === null || $key === '') throw new InvalidArgumentException('Not a valid base32 secret.');
        $counter = pack('N2', $step >> 32 & 0xFFFFFFFF, $step & 0xFFFFFFFF);   // 8 bytes, big endian
        $hash = hash_hmac('sha1', $counter, $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $bin = ((ord($hash[$offset]) & 0x7F) << 24) | (ord($hash[$offset + 1]) << 16)
             | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);
        return str_pad((string) ($bin % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    public static function code(string $secret, ?int $time = null): string {
        return self::codeForStep($secret, intdiv($time ?? time(), self::PERIOD));
    }

    /**
     * Checks a typed code. Spaces and dashes are ignored ("123 456" is fine). Returns true when it matches a step
     * within WINDOW of $time AND that step is later than $afterStep (the last step already used, or null), and puts
     * that step in $matchedStep. Every step in the window is compared, so the time taken does not show which
     * one matched.
     */
    public static function verify(string $secret, string $input, ?int $afterStep = null, ?int &$matchedStep = null, ?int $time = null): bool {
        $matchedStep = null;
        $input = str_replace([' ', '-'], '', trim($input));
        if (!preg_match('/^\d{' . self::DIGITS . '}$/', $input)) return false;

        $now = intdiv($time ?? time(), self::PERIOD);
        $found = null;
        for ($step = $now - self::WINDOW; $step <= $now + self::WINDOW; $step++) {
            if (hash_equals(self::codeForStep($secret, $step), $input) && ($afterStep === null || $step > $afterStep)) {
                $found = $step;   // keep going: no early exit
            }
        }
        $matchedStep = $found;
        return $found !== null;
    }

    /** The otpauth:// address for a QR code or a "set up manually" link. */
    public static function uri(string $secret, string $account, string $issuer): string {
        $label = rawurlencode($issuer) . ':' . rawurlencode($account);
        return 'otpauth://totp/' . $label . '?secret=' . rawurlencode($secret)
             . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=' . self::DIGITS . '&period=' . self::PERIOD;
    }

    /**
     * A shorter otpauth:// address that fits the project's small QR encoder (106 bytes). It leaves out algorithm,
     * digits and period, which every authenticator app assumes to be SHA1, 6 and 30 (the values used here), and uses
     * the short issuer name. The label is "issuer:account"; for a long email address, where that would not fit, it
     * is the issuer alone, so a code can always be drawn (the person still sees which account in the app's own
     * naming, and the full address stays on the page).
     */
    public static function compactUri(string $secret, string $account, string $issuer = 'DCW', int $maxBytes = 106): string {
        $make = function (string $label) use ($secret, $issuer): string {
            return 'otpauth://totp/' . $label . '?secret=' . rawurlencode($secret) . '&issuer=' . rawurlencode($issuer);
        };
        // "@" is allowed unescaped in the label and saves two bytes per address.
        $full = $make(rawurlencode($issuer) . ':' . str_replace('%40', '@', rawurlencode($account)));
        if (strlen($full) <= $maxBytes) return $full;
        return $make(rawurlencode($issuer));
    }
}
