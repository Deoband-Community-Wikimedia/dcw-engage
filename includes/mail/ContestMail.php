<?php
// includes/mail/ContestMail.php
// Email to a contest winner, and questions to participants.
require_once __DIR__ . '/CoreMail.php';

class ContestMail {
    /** A question from the organisers or the jury. Replies go to $replyTo when one is given. */
    public static function inquiry($email, $name, $contest, $subject, $message, $staff, $replyTo) {
        $e = fn($s) => CoreMail::e($s);
        $from = 'the ' . ($staff ? 'organisers' : 'jury') . ' of ' . $contest;
        $close = $replyTo !== '' ? 'You can reply to this email.' : 'Please contact the organisers to reply.';
        return CoreMail::send([
            'to' => $email, 'subject' => '[' . $contest . '] ' . $subject, 'reply_to' => $replyTo !== '' ? [$replyTo] : null,
            'html' => '<p>Dear ' . $e($name) . ',</p><p>You have a message from ' . $e($from) . ':</p><p>' . nl2br($e($message)) . '</p><p>' . $e($close) . '</p>',
            'alt' => "Dear $name,\n\nYou have a message from $from:\n\n$message\n\n$close\n\nDeoband Community Wikimedia",
            'dev_result' => false, 'dev_log' => "Contest inquiry for $email",
        ]);
    }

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
            'to' => $email, 'subject' => 'Congratulations, you have won a prize in ' . $contest,
            'html' => $inner, 'alt' => $alt,
            'dev_result' => false, 'dev_log' => "Contest winner email for $email",
        ]);
    }
}
