<?php
// includes/mail/FinanceMail.php
// Tells an organiser what happened to their request for activity money.
require_once __DIR__ . '/CoreMail.php';

class FinanceMail {
    /** Rupees with Indian digit grouping: 15000000 paise is "Rs 1,50,000.00". */
    public static function rupees(int $paise): string {
        [$whole, $part] = explode('.', number_format($paise / 100, 2, '.', ''));
        return 'Rs ' . preg_replace('/\B(?=(\d\d)*\d{3}$)/', ',', $whole) . '.' . $part;
    }

    /**
     * $r is the fund request as decided: name, category, amount_paise, planned_on, decision_note and, when money was
     * reserved, reserved_paise. $name is the organiser's name, or '' when not known. True only when the message went out.
     */
    public static function fundDecision(string $email, string $name, string $project, array $r, bool $reserved) {
        $e = fn($s) => CoreMail::e($s);
        $greeting = 'Dear ' . ($name !== '' ? $name : 'Organiser') . ',';
        $rows = [
            'Activity' => $r['name'], 'Project' => $project, 'Budget head' => $r['category'],
            'Amount requested' => self::rupees((int) $r['amount_paise']),
        ];
        if ($reserved) $rows['Amount reserved'] = self::rupees((int) $r['reserved_paise']);
        $rows['Planned date'] = date('j F Y', strtotime($r['planned_on']));
        if ($r['decision_note'] !== '') $rows[$reserved ? 'Remarks from the Finance Team' : 'Reason'] = $r['decision_note'];

        if ($reserved) {
            $less = (int) $r['reserved_paise'] < (int) $r['amount_paise'];
            $before = [
                'Greetings from Deoband Community Wikimedia.',
                'We are pleased to inform you that funds have been reserved for your planned activity. The details are given below for your reference.',
            ];
            $after = array_merge($less ? ['Kindly note that the amount reserved is less than the amount requested. We request you to plan your expenses accordingly.'] : [], [
                'The amount has been set aside for this activity. It has not been transferred to you.',
                'Kindly keep your expenses within the reserved amount, preserve all bills and receipts, and share them with the Finance Team soon after each expense.',
                'In case the date, scale or plan of the activity changes, or it is cancelled, please inform the Finance Team at the earliest so that the funds can be adjusted.',
                'We wish you all the best for the activity.',
            ]);
        } else {
            $before = [
                'Greetings from Deoband Community Wikimedia.',
                'Thank you for your fund request. After review, we regret to inform you that it has not been approved at this time. The details are given below for your reference.',
            ];
            $after = [
                'You are welcome to submit a fresh request after addressing the reason mentioned above. For any clarification, kindly get in touch with the Finance Team.',
                'We appreciate your efforts for the community.',
            ];
        }

        $p = fn(array $lines) => implode('', array_map(fn($l) => '<p>' . $e($l) . '</p>', $lines));
        $table = '';
        foreach ($rows as $label => $value) $table .= '<p><strong>' . $e($label) . ':</strong> ' . $e($value) . '</p>';
        $text = implode("\n", array_map(fn($label, $value) => "$label: $value", array_keys($rows), $rows));

        return CoreMail::send([
            'to' => $email,
            'subject' => ($reserved ? 'Funds reserved for your activity: ' : 'Update on your fund request: ') . $r['name'],
            'html' => $p(array_merge([$greeting], $before)) . $table . $p($after) . '<p>Warm regards,<br>Finance Team<br>Deoband Community Wikimedia</p>',
            'alt' => implode("\n\n", array_merge([$greeting], $before, [$text], $after, ["Warm regards,\nFinance Team\nDeoband Community Wikimedia"])),
            'dev_result' => false, 'dev_log' => "Fund request decision for $email",
        ]);
    }
}
