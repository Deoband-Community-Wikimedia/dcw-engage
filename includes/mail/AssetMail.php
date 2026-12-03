<?php
// includes/mail/AssetMail.php
//
// Gadget loan emails to members. Same pattern as PointsMail / MemberSupportMail: wording here, sending in CoreMail.
// They never contain an address or the staff member's name, and send the member to their dashboard to act.
// Called through the Mailer facade (sendAssetIssued, sendAssetReturned), see includes/mailer.php.

require_once __DIR__ . '/CoreMail.php';

class AssetMail {
    private static function url(): string {
        return CoreMail::appUrl() . '/member/gadgets';
    }

    /** A gadget was handed over: ask the member to confirm it and accept the agreement. */
    public static function issued($email, $name, $tag, $gadget) {
        $url = self::url();
        $html = '<p>' . CoreMail::greeting($name) . '</p>'
              . '<p>A DCW gadget has been handed over to you: <strong>' . CoreMail::e($gadget) . '</strong> (tag <strong>' . CoreMail::e($tag) . '</strong>).</p>'
              . '<p>Please sign in to confirm its condition and accept the loan agreement. Your loan starts once you do.</p>'
              . CoreMail::button($url, 'Open My gadgets');
        $alt = CoreMail::greeting($name, false) . "\n\nA DCW gadget has been handed over to you: $gadget (tag $tag).\n"
             . "Please sign in to confirm its condition and accept the loan agreement. Your loan starts once you do.\n$url\n";
        return CoreMail::send([
            'to' => $email, 'to_name' => $name,
            'subject' => 'A DCW gadget has been handed over to you',
            'html' => $html, 'alt' => $alt,
            'dev_result' => true, 'dev_log' => "Gadget issued email to $email ($tag): $url",
        ]);
    }

    /** The gadget was received back. */
    public static function returned($email, $name, $tag, $gadget) {
        $html = '<p>' . CoreMail::greeting($name) . '</p>'
              . '<p>DCW has received <strong>' . CoreMail::e($gadget) . '</strong> (tag <strong>' . CoreMail::e($tag) . '</strong>) back. Thank you for taking care of it and for your contributions.</p>'
              . '<p>You can see your loan history in My gadgets.</p>'
              . CoreMail::button(self::url(), 'Open My gadgets');
        $alt = CoreMail::greeting($name, false) . "\n\nDCW has received $gadget (tag $tag) back. Thank you.\n" . self::url() . "\n";
        return CoreMail::send([
            'to' => $email, 'to_name' => $name,
            'subject' => 'DCW has received your gadget back',
            'html' => $html, 'alt' => $alt,
            'dev_result' => true, 'dev_log' => "Gadget returned email to $email ($tag)",
        ]);
    }
}
