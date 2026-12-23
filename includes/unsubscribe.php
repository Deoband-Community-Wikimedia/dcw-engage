<?php
/**
 * DCW Engage - the unsubscribe link in bulk announcement emails.
 *
 * What it covers: ONLY bulk announcements (/admin/email-bulk). Emails about a member's own account (sign-in codes,
 * password and Member ID reminders, membership and reimbursement mail) and one-to-one messages from staff are not
 * announcements, so they are not affected and carry no link.
 *
 * The link is  /unsubscribe?m=<Member ID>&t=<token>. The token is a keyed hash of the Member ID (Crypto::hmac, so it
 * needs a valid security.field_encryption_key) cut to 128 bits. It cannot be made or guessed without the key, it
 * holds nothing personal, and it does not expire: an unsubscribe link in an old email must keep working. It lets
 * whoever holds it unsubscribe or re-subscribe THAT member, and nothing else.
 *
 * Who is left out of a bulk email is stored in member_bulk_optout (migrations/2026_12_22_member_bulk_optout.sql);
 * MemberBulkMailModel::recipients() skips them, and the cron checks again just before each send.
 */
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
