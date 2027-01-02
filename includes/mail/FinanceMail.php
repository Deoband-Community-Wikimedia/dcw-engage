<?php
// includes/mail/FinanceMail.php Notifies an organiser of the decision on a funding request for an activity.
require_once __DIR__ . '/CoreMail.php';

class FinanceMail {
    /** Rupees with Indian digit grouping: 15000000 paise is "Rs 1,50,000.00". */
    public static function rupees(int $paise): string {
        [$whole, $part] = explode('.', number_format($paise / 100, 2, '.', ''));
        return 'Rs ' . preg_replace('/\B(?=(\d\d)*\d{3}$)/', ',', $whole) . '.' . $part;
    }

    /** Emails the decision on a fund request. */
    public static function fundDecision(string $email, string $name, string $project, array $r, bool $reserved) {
        $e = fn($s) => CoreMail::e($s);
        $greeting = 'Dear ' . ($name !== '' ? $name : 'Organiser') . ',';
        $rows = [
            'Activity' => $r['name'],
            'Project' => $project,
            'Budget head' => $r['category'],
            'Amount requested' => self::rupees((int) $r['amount_paise']),
        ];
        if ($reserved) $rows['Amount reserved'] = self::rupees((int) $r['reserved_paise']);
        [$from, $to] = !empty($r['approved_from']) ? [$r['approved_from'], $r['approved_to']] : [$r['planned_on'], $r['planned_to'] ?? null];
        $rows[!empty($r['approved_from']) ? 'Approved dates' : 'Planned dates'] = date('j F Y', strtotime($from)) . ($to && $to !== $from ? ' to ' . date('j F Y', strtotime($to)) : '');
        if ($r['decision_note'] !== '') $rows[$reserved ? 'Remarks from the Finance Team' : 'Reason'] = $r['decision_note'];

        if ($reserved) {
            $less = (int) $r['reserved_paise'] < (int) $r['amount_paise'];
            $before = [
                'Greetings from Deoband Community Wikimedia.',
                'We are pleased to inform you that funds have been reserved for your planned activity. The details are given below for your reference.',
            ];
            $after = array_merge(
                $less ? ['Please note that the reserved amount is less than the amount requested; kindly plan your expenses accordingly.'] : [],
                [
                    'This amount has been earmarked for the activity and has not been transferred to you.',
                    'Please keep expenses within the reserved amount, retain all bills and receipts, and share them with the Finance Team promptly after each expense.',
                    'If the date, scope or plan of the activity changes, or if it is cancelled, please inform the Finance Team at the earliest so the reservation can be updated.',
                    'Wishing you a smooth and successful activity.',
                ]
            );
        } else {
            $before = [
                'Greetings from Deoband Community Wikimedia.',
                'Thank you for submitting your funding request. Following review, we regret to inform you that it could not be approved at this stage. The details are given below for your reference.',
            ];
            $after = [
                'You are welcome to submit a fresh request once the reason noted above has been addressed. For any clarification, please contact the Finance Team.',
                'Thank you for your continued contributions to the community.',
            ];
        }

        $p = fn(array $lines) => implode('', array_map(fn($l) => '<p>' . $e($l) . '</p>', $lines));
        $table = '';
        foreach ($rows as $label => $value) $table .= '<p><strong>' . $e($label) . ':</strong> ' . $e($value) . '</p>';
        $text = implode("\n", array_map(fn($label, $value) => "$label: $value", array_keys($rows), $rows));

        return CoreMail::send([
            'to' => $email,
            'subject' => ($reserved ? 'Funds reserved for your activity: ' : 'Update on your funding request: ') . $r['name'],
            'html' => $p(array_merge([$greeting], $before)) . $table . $p($after) . '<p>Warm regards,<br>Finance Team<br>Deoband Community Wikimedia</p>',
            'alt' => implode("\n\n", array_merge([$greeting], $before, [$text], $after, ["Warm regards,\nFinance Team\nDeoband Community Wikimedia"])),
            'dev_result' => false,
            'dev_log' => "Funding request decision for $email",
        ]);
    }
}
