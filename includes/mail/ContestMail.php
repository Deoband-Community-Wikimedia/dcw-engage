<?php
// includes/mail/ContestMail.php
// Email to a contest winner.
require_once __DIR__ . '/CoreMail.php';

class ContestMail {
    /** $link is '' when nothing is needed from the winner. Returns true only when the message went out. */
    public static function winner($email, $name, $contest, $place, $link) {
        $e = fn($s) => CoreMail::e($s);
        $days = 30;
        $inner = '<p>Hello ' . $e($name) . ',</p><p>Congratulations! You won <strong>' . $e($place) . '</strong> in <strong>' . $e($contest) . '</strong>.</p>';
        $alt = "Hello $name,\n\nCongratulations! You won $place in $contest.\n\n";
        if ($link !== '') {
            $inner .= "<p>Send us your prize details with this private link. You do not need to sign in.</p>"
                . "<div class='btn-wrapper'><a href='" . $e($link) . "' class='btn'>Send prize details</a></div>"
                . "<p>The link works for $days days. Do not forward or post it.</p>";
            $alt .= "Send us your prize details with this private link (no sign-in needed):\n$link\n\nIt works for $days days. Do not forward or post it.\n\n";
        }
        $alt .= 'Deoband Community Wikimedia';
        return CoreMail::send([
            'to' => $email, 'subject' => 'You won a prize in ' . $contest,
            'html' => $inner, 'alt' => $alt,
            'dev_result' => false, 'dev_log' => "Contest winner email for $email",
        ]);
    }
}
