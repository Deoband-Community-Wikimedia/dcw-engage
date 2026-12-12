<?php
// includes/mail/AssetMail.php
//
// Gadget loan emails to members. Same pattern as PointsMail / MemberSupportMail: wording here, sending in CoreMail.
// They never contain an address or the staff member's name, and send the member to their dashboard to act.
// Called through the Mailer facade (sendAssetIssued, sendAssetReturned, sendAssetAckReminder, sendAssetRecall,
// sendAssetChatNotice, sendAssetPickupUpdate ...), see includes/mailer.php.

require_once __DIR__ . '/CoreMail.php';

class AssetMail {
    private static function url(): string {
        return CoreMail::appUrl() . '/member/gadgets';
    }

    /** The default policy in one sentence, for loans accepted under agreement v3 or later. Returns [html, text]. $dueLabel is 'j M Y'. */
    private static function defaultWarning($dueLabel): array {
        $by = date('j M Y', strtotime($dueLabel . ' +3 days'));
        $past = strtotime($by . ' 23:59:59 +0530') < time();
        $t = ($past ? 'The loan is now past the 3-day grace window, so the DCW team may mark it as being in default under the loan agreement. '
                    : 'If the gadget is still not handed over by ' . $by . ', the DCW team may mark the loan as being in default under the loan agreement. ')
           . 'While a default stands, you will not be able to borrow other DCW gadgets, and the mark will stay on your record until you write to DCW Support and explain what happened.';
        return [CoreMail::e($t), $t];
    }

    /** A gadget was handed over: ask the member to confirm it and accept the agreement. */
    public static function issued($email, $name, $tag, $gadget) {
        $url = self::url();
        $html = '<p>' . CoreMail::greeting($name) . '</p>'
              . '<p>A DCW gadget has been handed over to you: <strong>' . CoreMail::e($gadget) . '</strong> (Tag: <strong>' . CoreMail::e($tag) . '</strong>).</p>'
              . '<p>Kindly sign in to check its condition and accept the loan agreement. Your loan will begin once you confirm.</p>'
              . CoreMail::button($url, 'Open My Gadgets');
        $alt = CoreMail::greeting($name, false) . "\n\nA DCW gadget has been handed over to you: $gadget (Tag: $tag).\n"
             . "Kindly sign in to check its condition and accept the loan agreement. Your loan will begin once you confirm.\n$url\n";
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
              . '<p>This is a gentle reminder that <strong>' . CoreMail::e($gadget) . '</strong> (Tag: <strong>' . CoreMail::e($tag) . '</strong>) was handed over to you on <strong>' . CoreMail::e($issuedLabel) . '</strong>, but the loan agreement has not yet been accepted.</p>'
              . '<p>Kindly sign in to confirm the gadget\'s condition and accept the agreement. Your loan will begin only after you do so.</p>'
              . CoreMail::button($url, 'Open My Gadgets');
        $alt = CoreMail::greeting($name, false) . "\n\nThis is a gentle reminder that $gadget (Tag: $tag) was handed over to you on $issuedLabel, but the loan agreement has not yet been accepted.\n"
             . "Kindly sign in to confirm the gadget's condition and accept the agreement. Your loan will begin only after you do so.\n$url\n";
        return CoreMail::send([
            'to' => $email, 'to_name' => $name,
            'subject' => 'Reminder: Please Accept Your Gadget Loan Agreement',
            'html' => $html, 'alt' => $alt,
            'dev_result' => true, 'dev_log' => "Gadget agreement reminder to $email ($tag): $url",
        ]);
    }

    /** The gadget was received back. */
    public static function returned($email, $name, $tag, $gadget) {
        $html = '<p>' . CoreMail::greeting($name) . '</p>'
              . '<p>DCW has received <strong>' . CoreMail::e($gadget) . '</strong> (Tag: <strong>' . CoreMail::e($tag) . '</strong>) back. Thank you for taking good care of it and for your contributions to the community.</p>'
              . '<p>You can view your loan history anytime in My Gadgets.</p>'
              . CoreMail::button(self::url(), 'Open My Gadgets');
        $alt = CoreMail::greeting($name, false) . "\n\nDCW has received $gadget (Tag: $tag) back. Thank you for taking good care of it and for your contributions to the community.\n" . self::url() . "\n";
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
            'approved' => ['Your Gadget Request Has Been Approved', 'Your request <strong>%s</strong> has been approved. The DCW team will coordinate the handover with you, and we will send another email once the gadget is handed over.'],
            'rejected' => ['Update on Your Gadget Request', 'Your request <strong>%s</strong> could not be approved at this time. Kindly sign in to view the reason.'],
            'info'     => ['Clarification Needed on Your Gadget Request', 'The DCW team has a question about your request <strong>%s</strong>. Kindly sign in and share your reply so we can take this forward.'],
            'expired'  => ['Your Gadget Request Has Closed', 'Your request <strong>%s</strong> has been closed as there was no response or handover within the stipulated time. The gadget is now open to other members again, and you are welcome to raise a fresh request whenever needed.'],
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
            'open' => ['Your Quarterly Gadget Report Is Now Open', 'It is time to submit your quarterly usage report for <strong>%1$s</strong>. It takes only a few minutes and is due on or before <strong>%2$s</strong>.'],
            'soon' => ['Your Gadget Report Is Due Soon', 'This is a gentle reminder that your quarterly report for <strong>%1$s</strong> is due on or before <strong>%2$s</strong>.'],
            'due'  => ['Your Gadget Report Is Due Today', 'Your quarterly report for <strong>%1$s</strong> is due today, <strong>%2$s</strong>. Kindly submit it at your earliest convenience.'],
            'late' => ['Your Gadget Report Is Overdue', 'Your quarterly report for <strong>%1$s</strong> was due on <strong>%2$s</strong> and has not yet come in. Kindly submit it at the earliest, as overdue reports can lead to the gadget being recalled.'],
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
    public static function recallNotice($email, $name, $tag, $gadget, $dueLabel, $reasonLabel, $policy = false) {
        $url = self::url();
        $w = $policy ? self::defaultWarning($dueLabel) : ['', ''];
        $html = '<p>' . CoreMail::greeting($name) . '</p>'
              . '<p>DCW has requested the return of <strong>' . CoreMail::e($gadget) . '</strong> (Tag: <strong>' . CoreMail::e($tag) . '</strong>). Reason: ' . CoreMail::e($reasonLabel) . '.</p>'
              . '<p>Kindly return it, along with all accessories, on or before <strong>' . CoreMail::e($dueLabel) . '</strong>. Sign in to let us know when and where you can hand it over. DCW may ask another member to collect it on its behalf; if so, please coordinate with them in the message thread—you remain responsible for the gadget until they confirm collection.</p>'
              . ($w[0] !== '' ? '<p>' . $w[0] . '</p>' : '')
              . CoreMail::button($url, 'Open My Gadgets');
        $alt = CoreMail::greeting($name, false) . "\n\nDCW has requested the return of $gadget (Tag: $tag). Reason: $reasonLabel.\n"
             . "Kindly return it, along with all accessories, on or before $dueLabel. Sign in to let us know when and where you can hand it over.\n" . ($w[1] !== '' ? $w[1] . "\n" : '') . "$url\n";
        return CoreMail::send([
            'to' => $email, 'to_name' => $name, 'subject' => 'DCW Has Requested the Return of Your Gadget',
            'html' => $html, 'alt' => $alt,
            'dev_result' => true, 'dev_log' => "Gadget recall email to $email ($tag), due $dueLabel",
        ]);
    }

    /** Recall reminder. $kind: soon | late | final. */
    public static function recallReminder($email, $name, $tag, $kind, $dueLabel, $policy = false) {
        $text = [
            'soon'  => ['Reminder: Please Return Your Gadget Soon', 'This is a gentle reminder that <strong>%1$s</strong> is due back with DCW on or before <strong>%2$s</strong>. Kindly sign in to confirm when and where you can hand it over.'],
            'late'  => ['Your Gadget Return Is Overdue', '<strong>%1$s</strong> was due back with DCW on <strong>%2$s</strong>. Kindly return it at the earliest and sign in to let us know when and where you can hand it over.'],
            'final' => ['Final Notice: Please Return Your Gadget', 'This is a final notice. <strong>%1$s</strong> was due back with DCW on <strong>%2$s</strong> and has still not been returned. Kindly reach out to DCW Support and return it right away. %3$s'],
        ][$kind] ?? null;
        if (!$text) return false;
        $url = self::url();
        $w = $policy ? self::defaultWarning($dueLabel) : ['', ''];
        $old = 'Future loan requests may not be approved if it is not returned.';
        $extraH = $kind === 'final' ? ($policy ? $w[0] : $old) : '';
        $extraT = $kind === 'final' ? ($policy ? $w[1] : $old) : '';
        $warnH = ($kind === 'late' && $policy) ? ' ' . $w[0] : '';
        $warnT = ($kind === 'late' && $policy) ? ' ' . $w[1] : '';
        $html = '<p>' . CoreMail::greeting($name) . '</p><p>' . sprintf($text[1], CoreMail::e($tag), CoreMail::e($dueLabel), $extraH) . $warnH . '</p>' . CoreMail::button($url, 'Open My Gadgets');
        $alt = CoreMail::greeting($name, false) . "\n\n" . strip_tags(sprintf($text[1], $tag, $dueLabel, $extraT)) . $warnT . "\n$url\n";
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
        $html = '<p>The following recalled gadgets are now 7 days past their return date, and the members concerned have been sent a final notice:</p><ul>' . $li . '</ul>'
              . '<p>Kindly follow up with the members directly.</p>' . CoreMail::button($url, 'View Loans');
        return CoreMail::send([
            'to' => (array) $emails, 'subject' => count($rows) . ' Recalled Gadget(s) Not Returned',
            'html' => $html, 'alt' => "The following recalled gadgets are now 7 days past their return date:\n$alt\n$url\n",
            'dev_result' => true, 'dev_log' => 'Gadget owner recall alert: ' . count($rows),
        ]);
    }

    /** Staff reminded a holder whose recalled gadget is overdue. $policy: the loan is under agreement v3+, so the default warning applies. */
    public static function overdueReminder($email, $name, $tag, $dueLabel, $daysLate, $policy = false) {
        $url = self::url();
        $w = $policy ? self::defaultWarning($dueLabel) : ['', ''];
        $days = (int) $daysLate . ' day' . ((int) $daysLate === 1 ? '' : 's');
        $html = '<p>' . CoreMail::greeting($name) . '</p>'
              . '<p>Gadget <strong>' . CoreMail::e($tag) . '</strong> was due back with DCW on <strong>' . CoreMail::e($dueLabel) . '</strong> and is now ' . $days . ' overdue. '
              . 'Kindly sign in and let us know when and where you can hand it over.</p>'
              . ($w[0] !== '' ? '<p>' . $w[0] . '</p>' : '') . CoreMail::button($url, 'Open My Gadgets');
        $alt = CoreMail::greeting($name, false) . "\n\nGadget $tag was due back with DCW on $dueLabel and is now $days overdue. Kindly sign in and let us know when and where you can hand it over.\n"
             . ($w[1] !== '' ? $w[1] . "\n" : '') . "$url\n";
        return CoreMail::send([
            'to' => $email, 'to_name' => $name, 'subject' => 'Reminder: Your DCW Gadget Is Overdue', 'html' => $html, 'alt' => $alt,
            'dev_result' => true, 'dev_log' => "Gadget overdue reminder to $email ($tag)",
        ]);
    }

    /** Ask a holder to review and accept the updated loan agreement. Nothing changes for them if they do not. */
    public static function agreementUpdate($email, $name, $tag) {
        $url = self::url();
        $t = 'DCW has updated the loan agreement for gadget %s. The main addition is a new clause on overdue recalls and default. '
           . 'Kindly sign in, go through the updated agreement and accept it. Until you accept it, the new clause does not apply to your loan.';
        $html = '<p>' . CoreMail::greeting($name) . '</p><p>' . sprintf(CoreMail::e($t), '<strong>' . CoreMail::e($tag) . '</strong>') . '</p>' . CoreMail::button($url, 'Review the Agreement');
        $alt = CoreMail::greeting($name, false) . "\n\n" . sprintf($t, $tag) . "\n$url\n";
        return CoreMail::send([
            'to' => $email, 'to_name' => $name, 'subject' => 'DCW Gadget Loan Agreement Updated', 'html' => $html, 'alt' => $alt,
            'dev_result' => true, 'dev_log' => "Gadget agreement update to $email ($tag)",
        ]);
    }

    /** The DCW team recorded a default. Says what it means and how to have it lifted. */
    public static function defaultNotice($email, $name, $tag) {
        $url = CoreMail::appUrl() . '/member/talk';
        $t = 'Gadget %s was not handed over within 3 days after its return date, so the DCW team has marked the loan as being in default under the loan agreement. '
           . 'While this stands, you will not be able to request or collect DCW gadgets, and it is also noted on your member profile (visible only to the DCW team). '
           . 'To have it lifted, please write to DCW Support and explain what happened. Kindly hand over the gadget as well if it is still with you.';
        $html = '<p>' . CoreMail::greeting($name) . '</p><p>' . sprintf(CoreMail::e($t), '<strong>' . CoreMail::e($tag) . '</strong>') . '</p>' . CoreMail::button($url, 'Write to DCW Support');
        $alt = CoreMail::greeting($name, false) . "\n\n" . sprintf($t, $tag) . "\n$url\n";
        return CoreMail::send([
            'to' => $email, 'to_name' => $name, 'subject' => 'Your DCW Gadget Loan Is in Default', 'html' => $html, 'alt' => $alt,
            'dev_result' => true, 'dev_log' => "Gadget default notice to $email ($tag)",
        ]);
    }

    /** The DCW team lifted a default. */
    public static function defaultCleared($email, $name, $tag) {
        $url = self::url();
        $t = 'The DCW team has removed the default mark on gadget %s. You can request DCW gadgets again now. Thank you for reaching out.';
        $html = '<p>' . CoreMail::greeting($name) . '</p><p>' . sprintf(CoreMail::e($t), '<strong>' . CoreMail::e($tag) . '</strong>') . '</p>' . CoreMail::button($url, 'Open My Gadgets');
        $alt = CoreMail::greeting($name, false) . "\n\n" . sprintf($t, $tag) . "\n$url\n";
        return CoreMail::send([
            'to' => $email, 'to_name' => $name, 'subject' => 'Your DCW Gadget Default Has Been Lifted', 'html' => $html, 'alt' => $alt,
            'dev_result' => true, 'dev_log' => "Gadget default cleared to $email ($tag)",
        ]);
    }

    /**
     * Generic "new message" notice for a recall chat. No message text and no names: the member reads it signed in.
     * Throttled by the model (one per 6 hours while unread).
     */
    public static function chatNotice($email, $name, $tag) {
        $url = self::url() . '#recall';
        $html = '<p>' . CoreMail::greeting($name) . '</p>'
              . '<p>You have a new message about gadget <strong>' . CoreMail::e($tag) . '</strong>. Kindly sign in to read it.</p>'
              . CoreMail::button($url, 'Open My Gadgets');
        $alt = CoreMail::greeting($name, false) . "\n\nYou have a new message about gadget $tag. Kindly sign in to read it.\n$url\n";
        return CoreMail::send([
            'to' => $email, 'to_name' => $name, 'subject' => 'New Message About a DCW Gadget',
            'html' => $html, 'alt' => $alt,
            'dev_result' => true, 'dev_log' => "Gadget chat notice to $email ($tag)",
        ]);
    }

    /** The member asked to collect a gadget on DCW's behalf changed state. $kind: assigned | cleared | cancelled | delivered. */
    public static function pickupUpdate($email, $name, $tag, $kind, $dueLabel = '') {
        $due = $dueLabel !== '' ? ' It is due back with DCW on or before <strong>' . CoreMail::e($dueLabel) . '</strong>.' : '';
        $text = [
            'assigned'  => ['DCW Has Asked You to Collect a Gadget', 'DCW has requested you to collect gadget <strong>%1$s</strong> from another member on DCW\'s behalf.%2$s Kindly sign in to accept or decline, and coordinate the handover in the message thread. No email addresses are shared.'],
            'cleared'   => ['Gadget Collection Cancelled', 'You no longer need to collect gadget <strong>%1$s</strong>, as DCW has made another arrangement. Thank you for offering to help out.'],
            'cancelled' => ['Gadget Collection Cancelled', 'The return request for gadget <strong>%1$s</strong> has been cancelled, so you no longer need to collect it. Thank you for offering to help out.'],
            'delivered' => ['Thank You: Gadget Delivered to DCW', 'DCW has received gadget <strong>%1$s</strong> from you. Thank you for helping with the return.'],
        ][$kind] ?? null;
        if (!$text) return false;
        $url = self::url();
        $html = '<p>' . CoreMail::greeting($name) . '</p><p>' . sprintf($text[1], CoreMail::e($tag), $due) . '</p>' . CoreMail::button($url, 'Open My Gadgets');
        $alt = CoreMail::greeting($name, false) . "\n\n" . strip_tags(sprintf($text[1], $tag, $dueLabel !== '' ? " It is due back with DCW on or before $dueLabel." : '')) . "\n$url\n";
        return CoreMail::send([
            'to' => $email, 'to_name' => $name, 'subject' => $text[0], 'html' => $html, 'alt' => $alt,
            'dev_result' => true, 'dev_log' => "Gadget pickup update ($kind) to $email ($tag)",
        ]);
    }

    /** Alert to support reviewers and owners: recalls needing attention (pickups, unanswered holders, default flags). $rows: tag, gadget, issue. */
    public static function staffChatAlert($emails, array $rows) {
        $li = ''; $alt = '';
        foreach ($rows as $r) {
            $li  .= '<li><strong>' . CoreMail::e($r['tag']) . '</strong>, ' . CoreMail::e($r['gadget']) . ' — ' . CoreMail::e($r['issue']) . '</li>';
            $alt .= '- ' . $r['tag'] . ', ' . $r['gadget'] . ' — ' . $r['issue'] . "\n";
        }
        $url = CoreMail::appUrl() . '/admin/assets?view=loans';
        $html = '<p>These gadget recalls need the DCW team\'s attention:</p><ul>' . $li . '</ul>' . CoreMail::button($url, 'View Loans');
        return CoreMail::send([
            'to' => (array) $emails, 'subject' => count($rows) . ' Gadget Recall(s) Need Attention',
            'html' => $html, 'alt' => "These gadget recalls need the DCW team's attention:\n$alt\n$url\n",
            'dev_result' => true, 'dev_log' => 'Gadget staff chat alert: ' . count($rows),
        ]);
    }
}
