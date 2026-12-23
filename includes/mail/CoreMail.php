<?php
require_once __DIR__ . '/../dates.php';

// includes/mail/CoreMail.php
//
// The one place that knows how to talk to SMTP and how an email looks.
// Every subject class (ApplicationMail, ReimbursementMail, MembershipMailer, ...) builds its
// own wording and hands it to CoreMail::send(); none of them touch PHPMailer.
//
// Note: ensure `composer install` has been run for PHPMailer.
if (file_exists(__DIR__ . '/../../vendor/autoload.php')) {
    require_once __DIR__ . '/../../vendor/autoload.php';
}
require_once __DIR__ . '/../app_log.php';

class CoreMail {
    /** HTML-escape for anything that lands inside an email body. Never use on a Subject line. */
    public static function e($s) {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }

    /**
     * Name for a salutation, with any age the applicant typed after it removed.
     * Some forms ask for the age, and people put it in the name field:
     *   "Name, 20"   "Name (20)"   "Name (20 years)"   "Name [20 yrs old]"   "Name - 20"
     *   "Name 20"    "Name 20 years"   "Name, age 20"   "Name aged 20"   "20, Name"
     *   "Name and 21 years"   "Name & 21"   "Name, and 21"   "Name and I am 21"
     *   "Name, 20, Male"  (everything from the age onwards is dropped)
     * A field label typed before the name is removed too: "Name: Aafi Khan, Age: 21" -> "Aafi Khan".
     * Names that legitimately contain a comma ("Khan, Mohammad") or other text ("Ali and Sara") are left alone.
     * Returns '' when nothing usable is left (callers then use their own fallback greeting).
     * Use this only for what goes into an email; never to change what is stored.
     */
    public static function cleanName($name) {
        $n = trim((string) $name);
        if ($n === '') {
            return '';
        }
        // "Name: XYZ ABC", "Full name - XYZ ABC": a field label typed in front of the name.
        $n = preg_replace('/^\s*(?:(?:full|first|your|applicant(?:\'s)?)\s+)?name\s*[:\-–—]\s*/iu', '', $n);
        // "(20)", "[20 yrs]", "(age: 20)": any bracketed group that contains a digit.
        $n = preg_replace('/\s*[\(\[][^\)\]]*\d[^\)\]]*[\)\]]/u', '', $n);
        // "Name, 20", "Name - 20", "Name, age 20, Male": a separator followed by the age, to the end.
        $n = preg_replace('/(?:\s*[,;|\/:]\s*|\s+[-–—]\s*)(?:aged?\s*[:\-]?\s*)?\d.*$/isu', '', $n);
        // "Name aged 20", "Name age 20"
        $n = preg_replace('/\s+aged?\s*[:\-]?\s*\d.*$/isu', '', $n);
        // "Name and 21", "Name & 21 years", "Name, and 21", "Name and I am 21", "Name and aged 21":
        // "and" (or "&") joining the name to an age. Needs a digit after it, so "Ali and Sara" is left alone.
        $n = preg_replace('/(?:\s*,\s*|\s+)(?:and\s+|&\s*)(?:(?:i\s*am|i\'m|aged?)\s*[:\-]?\s*)?\d.*$/isu', '', $n);
        // "20, Name": age first.
        $n = preg_replace('/^\d{1,3}\s*[,;:|\/\-–—]\s*/u', '', $n);
        // "Name 20", "Name 20 years", "Name 20 yrs old".
        $n = preg_replace('/\s+\d{1,3}(?:\s*(?:years?|yrs?|y\.?\s?o\.?|y))?(?:\s+old)?\.?$/iu', '', $n);

        $n = trim(preg_replace('/\s+/u', ' ', $n), " \t\n\r,;:-–—|/");

        // Only digits left (they typed just an age): not a name.
        return preg_match('/^\d+$/', $n) ? '' : $n;
    }

    /**
     * Short event name from a form title, for wording aimed at the respondent/applicant:
     *   "Scholarship Application Form: Train-a-Wikipedian, 4th Edition" -> "Train-a-Wikipedian"
     *   "Community Input: AI, Composition, Pedagogy, and Wiki Panel (January 2027)" -> "AI, Composition, Pedagogy, and Wiki Panel"
     *   "Call for Fellows: Heritage Lens Fellowship (9th Iteration)" -> "Heritage Lens Fellowship"
     * Strips, in this order:
     *   1. a leading form-type label up to the first colon: either one that ends in form / application /
     *      feedback / input / survey / registration / rsvp, or one that starts with "Call for"
     *      ("Call for Fellows:", "Call for Applications:"). "Wikimedia Hackathon: Delhi" is left alone;
     *   2. a trailing bracket that contains a digit, e.g. "(January 2027)" ("(AMU)" survives);
     *   3. a trailing "4th Edition" or "9th Iteration" (with or without a comma or dash before it).
     * Falls back to the full title if nothing would be left.
     * Use this only for what goes into an email to the respondent/applicant; organizer alerts and
     * dev logs keep the full title, and it must never be used to change what is stored.
     */
    public static function eventTitle($formTitle) {
        $full = trim((string) $formTitle);
        $t = $full;
        if (preg_match('/^(?:call\s+for\b[^:]*|[^:]*\b(?:form|application|feedback|input|survey|registration|rsvp)s?)\s*:\s*(\S.*)$/isu', $t, $m)) {
            $t = trim($m[1]);
        }
        // Trailing "(January 2027)" or "(2027)" or "(9th Iteration)": only brackets containing a digit, so "(AMU)" survives.
        $t = preg_replace('/\s*\([^()]*\d[^()]*\)\s*$/u', '', $t);
        // Trailing ", 4th Edition" / " - 9th Iteration".
        $t = preg_replace('/\s*[,\-–—:]?\s*\b\d+(?:st|nd|rd|th)\s+(?:edition|iteration)\s*$/iu', '', $t);
        $t = trim($t, " \t\n\r,;:-–—");
        return $t !== '' ? $t : $full;
    }

    public static function config() {
        return require __DIR__ . '/../config.php';
    }

    /** Site base URL without a trailing slash. */
    public static function appUrl() {
        $config = self::config();
        return rtrim($config['app']['url'], '/');
    }

    /** Link to one internet support / reimbursement request on the member side (sign-in required). */
    public static function memberRequestUrl($trackingId) {
        return self::appUrl() . '/member/request?id=' . rawurlencode((string) $trackingId);
    }

    /**
     * Salutation for member emails: "Dear <strong>Name</strong>," or "Dear Member," when no name
     * is available. $html = false gives the plain-text version (no escaping, no tags).
     * Any age typed after the name is dropped (see cleanName()).
     */
    public static function greeting($name, $html = true) {
        $name = self::cleanName($name);
        if ($name === '') {
            return 'Dear Member,';
        }
        return $html ? 'Dear <strong>' . self::e($name) . '</strong>,' : "Dear $name,";
    }

    /**
     * Formats a database timestamp (stored in UTC) for people in India,
     * e.g. "28 Sep 2026, 6:55 PM IST". Always labelled, and uses explicit
     * zones so it doesn't depend on the server's default PHP time zone.
     */
    public static function formatExpiryIST($utcDatetime) {
        $text = ist_label($utcDatetime);
        return $text !== '' ? $text : (string) $utcDatetime . ' UTC';   // unreadable: show it as stored, labelled UTC
    }

    /**
     * Sends one email. Options:
     *   to          string|array  recipient address(es)
     *   to_name     string        display name (single recipient only)
     *   subject     string        plain text, never HTML-escaped
     *   html        string        INNER html; already escaped by the caller
     *   alt         string        plain-text body
     *   from_name   string        optional. Display name on the From line (default 'DCW Engage').
     *                             The address is always the SMTP account's own mailbox.
     *   reply_to    array         optional. [address, name] for a Reply-To header.
     *   header_sub  string        optional. Small line under the title in the header
     *                             (e.g. a club name). Plain text; escaped here.
     *   footer_note string        optional. Leave it out for the default footer line
     *   headers     array         optional. [name => value] extra headers (for example List-Unsubscribe). A name with
     *                             anything but letters, digits and hyphens, or a value with a line break, is skipped.
     *                             "This is an automated message; please do not reply."
     *                             Pass '' to drop that line (emails people can reply to), or
     *                             any plain text to show that instead. Escaped here.
     *   attachments array         optional. A list of ['path' => file on disk, 'name' => file name shown to
     *                             the recipient, 'type' => MIME type]. The file is read from 'path' while the
     *                             email is sent and nothing is copied or stored, so 'path' may be PHP's own
     *                             temporary upload file. If a file cannot be attached the email is NOT sent
     *                             (false is returned), so a message that promises a document never goes out
     *                             without it.
     *   dev_result  bool          what to return when nothing is really sent
     *                             (PHPMailer missing, or the placeholder host
     *                             smtp.example.com). Senders whose callers show
     *                             a fallback link when mail fails pass false;
     *                             the rest pass true. This matches how each
     *                             sender behaved before the split.
     *   dev_log     string        line written to the error log in that case
     *
     * Returns true only when a message really went out, except for the
     * dev_result case above.
     */
    public static function send(array $o) {
        $config = self::config();
        $mailConfig = $config['mail'];
        $to = (array) $o['to'];
        $devResult = (bool) ($o['dev_result'] ?? false);
        $devLog = $o['dev_log'] ?? ('Email to ' . implode(', ', $to) . ': ' . $o['subject']);

        if (!class_exists('PHPMailer\PHPMailer\PHPMailer') || $mailConfig['host'] === 'smtp.example.com') {
            // The full dev_log line (recipient, codes, links) is only written when app.debug is on, i.e. on a
            // developer's machine. Otherwise a short line without personal data still shows that mail is off.
            if (!empty($config['app']['debug'])) {
                app_log("DEV MODE: $devLog", false);   // unredacted: the developer needs the code or link
            } else {
                app_log('Email not sent (mailer not configured): ' . $o['subject']);
            }
            return $devResult;
        }

        $mail = new PHPMailer\PHPMailer\PHPMailer(true);
        // PHPMailer defaults to ISO-8859-1, which mislabels our UTF-8 subject and body
        // (an en dash showed up as "â€“", and ₹ would break too). Must be set before
        // Subject/Body/AltBody are used.
        $mail->CharSet  = 'UTF-8';
        $mail->Encoding = 'base64';
        try {
            $mail->isSMTP();
            $mail->Host       = $mailConfig['host'];
            $mail->SMTPAuth   = true;
            $mail->Username   = $mailConfig['user'];
            $mail->Password   = $mailConfig['pass'];
            $mail->Port       = $mailConfig['port'];
            // Encryption: port 465 uses implicit SSL, otherwise STARTTLS (e.g. 587).
            // Set 'secure' in the mail config to override.
            $secure = $mailConfig['secure'] ?? ((int) $mailConfig['port'] === 465 ? 'ssl' : 'tls');
            if (!empty($secure)) {
                $mail->SMTPSecure = $secure;
            }

            // Same mailbox as always (that is what the SMTP account may send as);
            // only the display name can change.
            $mail->setFrom($mailConfig['user'], $o['from_name'] ?? 'DCW Engage');
            if (!empty($o['reply_to'][0])) {
                $mail->addReplyTo($o['reply_to'][0], (string) ($o['reply_to'][1] ?? ''));
            }
            $name = count($to) === 1 ? (string) ($o['to_name'] ?? '') : '';
            foreach ($to as $address) {
                $mail->addAddress($address, $name);
            }

            $mail->isHTML(true);
            $mail->Subject = $o['subject'];   // plain text: never HTML-escape a subject line
            $mail->Body    = self::template($o['html'], $o['header_sub'] ?? null, $o['footer_note'] ?? null);
            $mail->AltBody = $o['alt'];
            foreach ((array) ($o['headers'] ?? []) as $hName => $hValue) {
                if (preg_match('/^[A-Za-z0-9-]+$/', (string) $hName) && !preg_match('/[\r\n]/', (string) $hValue)) {
                    $mail->addCustomHeader((string) $hName, (string) $hValue);
                }
            }

            // Attachments are read straight from the given path. addAttachment() throws when the file is
            // missing or unreadable, which is caught below and makes this return false.
            foreach ((array) ($o['attachments'] ?? []) as $att) {
                $mail->addAttachment((string) ($att['path'] ?? ''), (string) ($att['name'] ?? ''), 'base64', (string) ($att['type'] ?? ''));
            }

            $mail->send();
            return true;
        } catch (Exception $e) {
            app_log("Email could not be sent ({$o['subject']}). Mailer Error: {$mail->ErrorInfo}");
            return false;
        }
    }

    /** Standard call-to-action button. */
    public static function button($url, $label) {
        return "<div class='btn-wrapper'><a href='" . self::e($url) . "' class='btn'>" . self::e($label) . "</a></div>";
    }

    /**
     * The look shared by every DCW Engage email. $innerHtml must already be escaped by the caller.
     * $headerSub (plain text, optional) is shown under the title, e.g. a club name.
     * $footerNote (plain text, optional) controls the last footer line:
     *   null = the default "automated message; please do not reply" line (ordinary system emails);
     *   ''   = no extra line at all (emails people can reply to, e.g. scholarship decision letters);
     *   text = that text instead.
     */
    public static function template($innerHtml, $headerSub = null, $footerNote = null) {
        $subLine = ($headerSub !== null && $headerSub !== '')
            ? "<div style='margin-top:6px; font-size:15px; opacity:0.9;'>" . self::e($headerSub) . "</div>"
            : '';

        $footerLine = $footerNote === null
            ? '<br>This is an automated message; please do not reply.'
            : (trim((string) $footerNote) !== '' ? '<br>' . self::e(trim((string) $footerNote)) : '');

        return "
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset='UTF-8'>
            <style>
                body { font-family: 'Helvetica Neue', Helvetica, Arial, sans-serif; background-color: #f4f6f8; margin: 0; padding: 0; color: #1e293b; }
                .email-container { max-width: 600px; margin: 40px auto; background-color: #ffffff; border-radius: 8px; overflow: hidden; box-shadow: 0 4px 12px rgba(0,0,0,0.05); border: 1px solid #e2e8f0; }
                .header { background-color: #106b9a; padding: 30px 20px; text-align: center; color: #ffffff; }
                .header h1 { margin: 0; font-size: 24px; font-weight: 600; letter-spacing: -0.5px; }
                .body-content { padding: 40px 30px; }
                .body-content p { font-size: 16px; line-height: 1.6; margin-bottom: 20px; }
                .btn-wrapper { text-align: center; margin: 30px 0; }
                .btn { display: inline-block; background-color: #106b9a; color: #ffffff !important; text-decoration: none; padding: 14px 28px; border-radius: 6px; font-size: 16px; font-weight: 600; }
                .footer { background-color: #f8fafc; padding: 20px; text-align: center; font-size: 13px; color: #64748b; border-top: 1px solid #e2e8f0; }
            </style>
        </head>
        <body>
            <div class='email-container'>
                <div class='header'><h1>DCW Engage</h1>$subLine</div>
                <div class='body-content'>$innerHtml</div>
                <div class='footer'>
                    &copy; " . date('Y') . " Deoband Community Wikimedia. All rights reserved.$footerLine
                </div>
            </div>
        </body>
        </html>";
    }
}
