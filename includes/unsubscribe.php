<?php
/** The unsubscribe link in bulk announcement emails. */
require_once __DIR__ . '/crypto.php';

class BulkUnsubscribe {
    private const TOKEN_LENGTH = 32;   // hex characters = 128 bits

    /** A Member ID as it appears in the link: capitals and digits only, never empty. */
    public static function cleanId(string $memberId): string {
        $id = strtoupper(trim($memberId));
        return preg_match('/^[A-Z0-9]{1,20}$/', $id) ? $id : '';
    }

    /** The token for a Member ID. Throws when there is no usable encryption key. */
    public static function token(string $memberId): string {
        $id = self::cleanId($memberId);
        if ($id === '') throw new InvalidArgumentException('Not a Member ID.');
        return substr(Crypto::hmac('bulk-unsubscribe', $id), 0, self::TOKEN_LENGTH);
    }

    /** Is this token the right one for this Member ID? Never throws; a missing key means no. */
    public static function verify(string $memberId, string $token): bool {
        $id = self::cleanId($memberId);
        if ($id === '' || !preg_match('/^[a-f0-9]{' . self::TOKEN_LENGTH . '}$/', $token)) return false;
        try {
            return hash_equals(self::token($id), $token);
        } catch (Throwable $e) {
            return false;
        }
    }

    /** The full link for a member. $base is the site address, without a trailing slash (default: the configured one). */
    public static function url(string $memberId, ?string $base = null): string {
        $id = self::cleanId($memberId);
        if ($base === null) {
            require_once __DIR__ . '/mail/CoreMail.php';
            $base = CoreMail::appUrl();
        }
        return rtrim($base, '/') . '/unsubscribe?m=' . $id . '&t=' . self::token($id);
    }

    /** Can links be made on this server at all (is there a usable encryption key)? */
    public static function available(): bool {
        try {
            self::token('A00000000');
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }
}
