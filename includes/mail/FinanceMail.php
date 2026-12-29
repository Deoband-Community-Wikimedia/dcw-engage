<?php
// includes/mail/FinanceMail.php
// Tells an organiser what happened to their request for activity money.
require_once __DIR__ . '/CoreMail.php';

class FinanceMail {
    /** $reserved is in paise, or null when the request was declined. True only when the message went out. */
    public static function fundDecision(string $email, string $activity, string $project, ?int $reserved, string $plannedOn, string $note) {
        $done = $reserved !== null;
        $lead = $done
            ? 'Rs ' . number_format($reserved / 100, 2) . " has been reserved for \"$activity\" ($project), planned on " . date('j M Y', strtotime($plannedOn)) . '.'
            : "Your request for \"$activity\" ($project) was declined.";
        $extra = $note === '' ? '' : ($done ? 'Note: ' : 'Reason: ') . $note;
        return CoreMail::send([
            'to' => $email, 'subject' => ($done ? 'Money reserved: ' : 'Fund request declined: ') . $activity,
            'html' => '<p>Hello,</p><p>' . CoreMail::e($lead) . '</p>' . ($extra === '' ? '' : '<p>' . nl2br(CoreMail::e($extra)) . '</p>'),
            'alt' => "Hello,\n\n$lead\n\n" . ($extra === '' ? '' : "$extra\n\n") . 'Deoband Community Wikimedia',
            'dev_result' => false, 'dev_log' => "Fund request decision for $email",
        ]);
    }
}
