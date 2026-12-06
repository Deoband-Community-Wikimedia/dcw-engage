<?php
// includes/mail/AssetMail.php
//
// Gadget loan emails to members. Same pattern as PointsMail / MemberSupportMail: wording here, sending in CoreMail.
// They never contain an address or the staff member's name, and send the member to their dashboard to act.
// Called through the Mailer facade (sendAssetIssued, sendAssetReturned, sendAssetAckReminder ...), see includes/mailer.php.

require_once __DIR__ . '/CoreMail.php';

class AssetMail {
    private static function url(): string {
        return CoreMail::appUrl() . '/member/gadgets';
    }

    /** A gadget was handed over: ask the member to confirm it and accept the agreement. */
    public static function issued($email, $name, $tag, $gadget) {
        $url = self::url();
        $html = '<p>' . CoreMail::greeting($name) . '</p>'
              . '<p>A DCW gadget has been handed over to you: <strong>' . CoreMail::e($gadget) . '</strong> (Tag: <strong>' . CoreMail::e($tag) . '</strong>).</p>'
              . '<p>Kindly sign in to confirm its condition and accept the loan agreement. Your loan will begin once confirmed.</p>'
              . CoreMail::button($url, 'Open My Gadgets');
        $alt = CoreMail::greeting($name, false) . "\n\nA DCW gadget has been handed over to you: $gadget (Tag: $tag).\n"
             . "Kindly sign in to confirm its condition and accept the loan agreement. Your loan will begin once confirmed.\n$url\n";
        return CoreMail::send([
            'to' => $email, 'to_name' => $name,
            'subject' => 'DCW Gadget Handed Over to You',
            'html' => $html, 'alt' => $alt,
            'dev_result' => true, 'dev_log' => "Gadget issued email to $email ($tag): $url",
        ]);
    }

    /**
     * Reminder sent by staff to a member who has not yet accepted the loan agreement.
     * $issuedLabel is a plain date like "14 Jan 2027" (the day the gadget was handed over).
     * Never contains the staff member's name.
     */
    public static function ackReminder($email, $name, $tag, $gadget, $issuedLabel) {
        $url = self::url();
        $html = '<p>' . CoreMail::greeting($name) . '</p>'
              . '<p>A gentle reminder that <strong>' . CoreMail::e($gadget) . '</strong> (Tag: <strong>' . CoreMail::e($tag) . '</strong>) was handed over to you on <strong>' . CoreMail::e($issuedLabel) . '</strong>, but the loan agreement has not been accepted yet.</p>'
              . '<p>Kindly sign in to confirm the gadget\'s condition and accept the agreement. Your loan will start only once you have done so.</p>'
              . CoreMail::button($url, 'Open My Gadgets');
        $alt = CoreMail::greeting($name, false) . "\n\nA gentle reminder that $gadget (Tag: $tag) was handed over to you on $issuedLabel, but the loan agreement has not been accepted yet.\n"
             . "Kindly sign in to confirm the gadget's condition and accept the agreement. Your loan will start only once you have done so.\n$url\n";
        return CoreMail::send([
            'to' => $email, 'to_name' => $name,
            'subject' => 'Reminder: Kindly Accept Your Gadget Loan Agreement',
            'html' => $html, 'alt' => $alt,
            'dev_result' => true, 'dev_log' => "Gadget agreement reminder to $email ($tag): $url",
        ]);
    }

    /** The gadget was received back. */
    public static function returned($email, $name, $tag, $gadget) {
        $html = '<p>' . CoreMail::greeting($name) . '</p>'
              . '<p>DCW has received <strong>' . CoreMail::e($gadget) . '</strong> (Tag: <strong>' . CoreMail::e($tag) . '</strong>) back. Thank you for taking good care of it and for your contributions.</p>'
              . '<p>You can check your loan history anytime under My Gadgets.</p>'
              . CoreMail::button(self::url(), 'Open My Gadgets');
        $alt = CoreMail::greeting($name, false) . "\n\nDCW has received $gadget (Tag: $tag) back. Thank you for taking good care of it and for your contributions.\n" . self::url() . "\n";
        return CoreMail::send([
            'to' => $email, 'to_name' => $name,
            'subject' => 'DCW Has Received Your Gadget Back',
            'html' => $html, 'alt' => $alt,
            'dev_result' => true, 'dev_log' => "Gadget returned email to $email ($tag)",
        ]);
    }

    /**
     * A borrow request moved. $kind: approved | rejected | info | expired.
     * The email never repeats the reviewer's words (the member reads them signed in) and never names a staff member.
     */
    public static function requestUpdate($email, $name, $tracking, $kind) {
        $text = [
            'approved' => ['Your Gadget Request Has Been Approved', 'Your request <strong>%s</strong> has been approved. The DCW team will coordinate the handover with you, and you will receive another email once the gadget is handed over.'],
            'rejected' => ['Update on Your Gadget Request', 'Your request <strong>%s</strong> could not be approved at this time. Kindly sign in to view the reason.'],
            'info'     => ['Clarification Needed on Your Gadget Request', 'The DCW team has a quick question regarding your request <strong>%s</strong>. Kindly sign in and share your response so we can take this forward.'],
            'expired'  => ['Your Gadget Request Has Closed', 'Your request <strong>%s</strong> has been closed as there was no response or handover within the stipulated time. The gadget is now available for others again, and you are welcome to submit a fresh request whenever needed.'],
        ][$kind] ?? null;
        if (!$text) return false;
        $url = self::url();
        $body = sprintf($text[1], CoreMail::e($tracking));
        $html = '<p>' . CoreMail::greeting($name) . '</p><p>' . $body . '</p>' . CoreMail::button($url, 'Open My Gadgets');
        $alt = CoreMail::greeting($name, false) . "\n\n" . strip_tags(sprintf($text[1], $tracking)) . "\n$url\n";
        return CoreMail::send([
            'to' => $email, 'to_name' => $name, 'subject' => $text[0], 'html' => $html, 'alt' => $alt,
            'dev_result' => true, 'dev_log' => "Gadget request $kind email to $email ($tracking)",
        ]);
    }

    /** Quarterly report reminder. $kind: open | soon | due | late. $dueLabel is a plain date like "14 Jan 2027". */
    public static function reportReminder($email, $name, $tag, $kind, $dueLabel) {
        $text = [
            'open' => ['Your Quarterly Gadget Report Is Now Open', 'It is time to submit your quarterly report for <strong>%1$s</strong>. It takes only a few minutes and is due by <strong>%2$s</strong>.'],
            'soon' => ['Your Gadget Report Is Due Soon', 'A gentle reminder that your quarterly report for <strong>%1$s</strong> is due by <strong>%2$s</strong>.'],
            'due'  => ['Your Gadget Report Is Due Today', 'Your quarterly report for <strong>%1$s</strong> is due today, <strong>%2$s</strong>. Kindly submit it at your earliest convenience.'],
            'late' => ['Your Gadget Report Is Overdue', 'Your quarterly report for <strong>%1$s</strong> was due on <strong>%2$s</strong> and has not yet been received. Kindly submit it as soon as possible, as pending reports may lead to the gadget being recalled.'],
        ][$kind] ?? null;
        if (!$text) return false;
        $url = self::url();
        $html = '<p>' . CoreMail::greeting($name) . '</p><p>' . sprintf($text[1], CoreMail::e($tag), CoreMail::e($dueLabel)) . '</p>' . CoreMail::button($url, 'Submit Report');
        $alt = CoreMail::greeting($name, false) . "\n\n" . strip_tags(sprintf($text[1], $tag, $dueLabel)) . "\n$url\n";
        return CoreMail::send([
            'to' => $email, 'to_name' => $name, 'subject' => $text[0], 'html' => $html, 'alt' => $alt,
            'dev_result' => true, 'dev_log' => "Gadget report reminder ($kind) to $email ($tag)",
        ]);
    }

    /** One alert to support reviewers and owners: reports 14 days overdue. $rows: tag, gadget, member_id, name, due. */
    public static function staffAlert($emails, array $rows) {
        $li = '';
        $alt = '';
        foreach ($rows as $r) {
            $who = trim(($r['name'] !== '' ? $r['name'] . ' ' : '') . '(' . $r['member_id'] . ')');
            $li  .= '<li><strong>' . CoreMail::e($r['tag']) . '</strong>, ' . CoreMail::e($r['gadget']) . ' — ' . CoreMail::e($who) . ', due ' . CoreMail::e($r['due']) . '</li>';
            $alt .= '- ' . $r['tag'] . ', ' . $r['gadget'] . ' — ' . $who . ', due ' . $r['due'] . "\n";
        }
        $url = CoreMail::appUrl() . '/admin/asset-reports';
        $html = '<p>The following quarterly gadget reports are now 14 days overdue:</p><ul>' . $li . '</ul>'
              . '<p>Kindly follow up with the members concerned and consider recalling any gadget that is not in active use.</p>' . CoreMail::button($url, 'View Reports');
        return CoreMail::send([
            'to' => (array) $emails, 'subject' => count($rows) . ' Gadget Report(s) Overdue by 14 Days',
            'html' => $html, 'alt' => "The following quarterly gadget reports are now 14 days overdue:\n$alt\n$url\n",
            'dev_result' => true, 'dev_log' => 'Gadget staff alert: ' . count($rows) . ' overdue report(s)',
        ]);
    }

    /** A gadget was recalled. $dueLabel like "14 Jan 2027"; $reasonLabel is one of the fixed recall reasons. */
    public static function recallNotice($email, $name, $tag, $gadget, $dueLabel, $reasonLabel) {
        $url = self::url();
        $html = '<p>' . CoreMail::greeting($name) . '</p>'
              . '<p>DCW has requested the return of <strong>' . CoreMail::e($gadget) . '</strong> (Tag: <strong>' . CoreMail::e($tag) . '</strong>). Reason: ' . CoreMail::e($reasonLabel) . '.</p>'
              . '<p>Kindly hand it over along with all accessories by <strong>' . CoreMail::e($dueLabel) . '</strong>. Please sign in to let us know when and where you can hand it over.</p>'
              . CoreMail::button($url, 'Open My Gadgets');
        $alt = CoreMail::greeting($name, false) . "\n\nDCW has requested the return of $gadget (Tag: $tag). Reason: $reasonLabel.\n"
             . "Kindly hand it over along with all accessories by $dueLabel. Please sign in to let us know when and where you can hand it over.\n$url\n";
        return CoreMail::send([
            'to' => $email, 'to_name' => $name, 'subject' => 'DCW Has Requested the Return of Your Gadget',
            'html' => $html, 'alt' => $alt,
            'dev_result' => true, 'dev_log' => "Gadget recall email to $email ($tag), due $dueLabel",
        ]);
    }

    /** Recall reminder. $kind: soon | late | final. */
    public static function recallReminder($email, $name, $tag, $kind, $dueLabel) {
        $text = [
            'soon'  => ['Reminder: Kindly Return Your Gadget Soon', 'A gentle reminder that <strong>%1$s</strong> is due back with DCW by <strong>%2$s</strong>. Kindly sign in to confirm when and where you can hand it over.'],
            'late'  => ['Your Gadget Return Is Overdue', '<strong>%1$s</strong> was due back with DCW on <strong>%2$s</strong>. Kindly hand it over at your earliest convenience and sign in to let us know when and where.'],
            'final' => ['Final Notice: Kindly Return Your Gadget', 'This is a final notice. <strong>%1$s</strong> was due back with DCW on <strong>%2$s</strong> and has not yet been returned. Kindly reach out to DCW Support and hand it over immediately. Further loans may be declined if it is not returned.'],
        ][$kind] ?? null;
        if (!$text) return false;
        $url = self::url();
        $html = '<p>' . CoreMail::greeting($name) . '</p><p>' . sprintf($text[1], CoreMail::e($tag), CoreMail::e($dueLabel)) . '</p>' . CoreMail::button($url, 'Open My Gadgets');
        $alt = CoreMail::greeting($name, false) . "\n\n" . strip_tags(sprintf($text[1], $tag, $dueLabel)) . "\n$url\n";
        return CoreMail::send([
            'to' => $email, 'to_name' => $name, 'subject' => $text[0], 'html' => $html, 'alt' => $alt,
            'dev_result' => true, 'dev_log' => "Gadget recall reminder ($kind) to $email ($tag)",
        ]);
    }

    /** Final notice to the owners only: recalls 7 days overdue. $rows: tag, gadget, member_id, name, due. */
    public static function staffRecallAlert($emails, array $rows) {
        $li = ''; $alt = '';
        foreach ($rows as $r) {
            $who = trim(($r['name'] !== '' ? $r['name'] . ' ' : '') . '(' . $r['member_id'] . ')');
            $li  .= '<li><strong>' . CoreMail::e($r['tag']) . '</strong>, ' . CoreMail::e($r['gadget']) . ' — ' . CoreMail::e($who) . ', was due back ' . CoreMail::e($r['due']) . '</li>';
            $alt .= '- ' . $r['tag'] . ', ' . $r['gadget'] . ' — ' . $who . ', was due back ' . $r['due'] . "\n";
        }
        $url = CoreMail::appUrl() . '/admin/assets?view=loans';
        $html = '<p>The following recalled gadgets are now 7 days past their return date, and the members have received a final notice:</p><ul>' . $li . '</ul>'
              . '<p>Kindly follow up with the members directly.</p>' . CoreMail::button($url, 'View Loans');
        return CoreMail::send([
            'to' => (array) $emails, 'subject' => count($rows) . ' Recalled Gadget(s) Not Returned',
            'html' => $html, 'alt' => "The following recalled gadgets are now 7 days past their return date:\n$alt\n$url\n",
            'dev_result' => true, 'dev_log' => 'Gadget owner recall alert: ' . count($rows),
        ]);
    }
}
