<?php
/** Stands in for includes/mailer.php, which needs config.php. Records what would have been sent. */
class Mailer
{
    /** @var list<array{0:string,1:string}> [method, address] */
    public static array $sent = [];
    public static bool $works = true;

    private static function record(string $method, string $email): bool
    {
        if (self::$works) self::$sent[] = [$method, $email];
        return self::$works;
    }

    public static function sendAssetIssued(string $email, ...$rest): bool { return self::record('sendAssetIssued', $email); }
    public static function sendAssetAckReminder(string $email, ...$rest): bool { return self::record('sendAssetAckReminder', $email); }
    public static function sendAssetReturned(string $email, ...$rest): bool { return self::record('sendAssetReturned', $email); }
    public static function sendAssetRequestUpdate(string $email, ...$rest): bool { return self::record('sendAssetRequestUpdate', $email); }
    public static function sendAssetReportReminder(string $email, ...$rest): bool { return self::record('sendAssetReportReminder', $email); }
    public static function sendAssetRecall(string $email, ...$rest): bool { return self::record('sendAssetRecall', $email); }
    public static function sendAssetRecallReminder(string $email, ...$rest): bool { return self::record('sendAssetRecallReminder', $email); }
    public static function sendAssetAgreementUpdate(string $email, ...$rest): bool { return self::record('sendAssetAgreementUpdate', $email); }
    public static function sendAssetOverdueReminder(string $email, ...$rest): bool { return self::record('sendAssetOverdueReminder', $email); }
    public static function sendAssetDefaultNotice(string $email, ...$rest): bool { return self::record('sendAssetDefaultNotice', $email); }
    public static function sendAssetDefaultCleared(string $email, ...$rest): bool { return self::record('sendAssetDefaultCleared', $email); }
    public static function sendAssetChatNotice(string $email, ...$rest): bool { return self::record('sendAssetChatNotice', $email); }
    public static function sendAssetPickupUpdate(string $email, ...$rest): bool { return self::record('sendAssetPickupUpdate', $email); }
    public static function sendOrderPlaced(string $email, ...$rest): bool { return self::record('sendOrderPlaced', $email); }
    public static function sendOrderDispatched(string $email, ...$rest): bool { return self::record('sendOrderDispatched', $email); }
    public static function sendOrderRefunded(string $email, ...$rest): bool { return self::record('sendOrderRefunded', $email); }
    public static function sendOrderCancelled(string $email, ...$rest): bool { return self::record('sendOrderCancelled', $email); }
}
