<?php
// includes/mail/ContestMail.php
// Email to a contest winner.
require_once __DIR__ . '/CoreMail.php';

class ContestMail {
    /** $link is '' when nothing is needed from the winner. Returns true only when the message went out. */
    public static function winner($email, $name, $contest, $place, $link) {
        $e = fn($s) => CoreMail::e($s);
        $days = 30;
        $inner = '<p>Dear ' . $e($name) . ',</p><p>Warm congratulations! You have secured <strong>' . $e($place) . '</strong> in <strong>' . $e($contest) . '</strong>.</p>';
        $alt = "Dear $name,\n\nWarm congratulations! You have secured $place in $contest.\n\n";
        if ($link !== '') {
            $inner .= "<p>Please share your prize details using the private link below. Signing in is not required.</p>"
                . "<div class='btn-wrapper'><a href='" . $e($link) . "' class='btn'>Submit prize details</a></div>"
                . "<p>This link will remain valid for $days days. Please do not forward or share it publicly.</p>";
            $alt .= "Please share your prize details using the private link below (no sign-in required):\n$link\n\nThis link will remain valid for $days days. Please do not forward or share it publicly.\n\n";
        }
        $alt .= 'Deoband Community Wikimedia';
        return CoreMail::send([
            'to' => $email, 'subject' => 'Congratulations: You have won a prize in ' . $contest,
            'html' => $inner, 'alt' => $alt,
            'dev_result' => false, 'dev_log' => "Contest winner email for $email",
        ]);
    }
}
