<?php
// includes/mail/MemberSupportMail.php Member support conversations.
require_once __DIR__ . '/CoreMail.php';

class MemberSupportMail {
    /** $kind: 'reply'  = DCW Support answered 'status' = the status changed */
    public static function update($email, $memberName, $trackingId, $kind = 'reply') {
        // Drop any age typed after the name ("Name (20)"); empty falls back to "member".
        $memberName = CoreMail::cleanName($memberName);
        $name = CoreMail::e($memberName !== '' ? $memberName : 'member');
        $tid  = CoreMail::e($trackingId);
        $url  = CoreMail::appUrl() . '/member/dashboard';

        if ($kind === 'status') {
            $subject = 'An update on your conversation with DCW Support';
            $line = "There is an update on your conversation with DCW Support (reference <strong>$tid</strong>).";
            $alt  = "There is an update on your conversation with DCW Support (reference $trackingId).";
        } else {
            $subject = 'You have a new reply from DCW Support';
            $line = "DCW Support has replied to your conversation (reference <strong>$tid</strong>).";
            $alt  = "DCW Support has replied to your conversation (reference $trackingId).";
        }

        $inner = "
            <p>Hello <strong>$name</strong>,</p>
            <p>$line</p>
            <p>For your privacy we do not put the message in this email. Sign in with your Member ID to read it.</p>"
            . CoreMail::button($url, 'Open my dashboard') . "
            <p style='margin-bottom:0;'>If you were not expecting this, you can ignore this email.</p>";

        return CoreMail::send([
            'to' => $email, 'to_name' => $memberName,
            'subject' => $subject,
            'html' => $inner,
            'alt' => "Hello " . ($memberName !== '' ? $memberName : 'member') . ",\n\n$alt\n\nFor your privacy we do not put the message in this email. "
                   . "Sign in with your Member ID to read it:\n$url",
            'dev_result' => false, 'dev_log' => "Member support email to $email: $subject ($trackingId)",
        ]);
    }
}
