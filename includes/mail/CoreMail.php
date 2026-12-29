<?php
require_once __DIR__ . '/../dates.php';

// includes/mail/CoreMail.php
if (file_exists(__DIR__ . '/../../vendor/autoload.php')) {
    require_once __DIR__ . '/../../vendor/autoload.php';
}
require_once __DIR__ . '/../app_log.php';

class CoreMail {
    /** HTML-escape for anything that lands inside an email body. Never use on a Subject line. */
    public static function e($s) {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }

    /** Name for a salutation, with any age the applicant typed after it removed. */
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
        // "Name and 21", "Name & 21 years", "Name, and 21", "Name and I am 21", "Name and aged 21".
        $n = preg_replace('/(?:\s*,\s*|\s+)(?:and\s+|&\s*)(?:(?:i\s*am|i\'m|aged?)\s*[:\-]?\s*)?\d.*$/isu', '', $n);
        // "20, Name": age first.
        $n = preg_replace('/^\d{1,3}\s*[,;:|\/\-–—]\s*/u', '', $n);
        // "Name 20", "Name 20 years", "Name 20 yrs old".
        $n = preg_replace('/\s+\d{1,3}(?:\s*(?:years?|yrs?|y\.?\s?o\.?|y))?(?:\s+old)?\.?$/iu', '', $n);

        $n = trim(preg_replace('/\s+/u', ' ', $n), " \t\n\r,;:-–—|/");

        // Only digits left (they typed just an age): not a name.
        return preg_match('/^\d+$/', $n) ? '' : $n;
    }

    /** Short event name from a form title, for wording aimed at the respondent/applicant. */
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

    /** Salutation for member emails: "Dear <strong>Name</strong>," or "Dear Member," when no name is available. */
    public static function greeting($name, $html = true) {
        $name = self::cleanName($name);
        if ($name === '') {
            return 'Dear Member,';
        }
        return $html ? 'Dear <strong>' . self::e($name) . '</strong>,' : "Dear $name,";
    }

    /** Formats a database timestamp (stored in UTC) for people in India, e.g. "28 Sep 2026, 6:55 PM IST". */
    public static function formatExpiryIST($utcDatetime) {
        $text = ist_label($utcDatetime);
        return $text !== '' ? $text : (string) $utcDatetime . ' UTC';   // unreadable: show it as stored, labelled UTC
    }

    /** Sends one email. */
    public static function send(array $o) {
        $config = self::config();
        $mailConfig = $config['mail'];
        $to = (array) $o['to'];
        $devResult = (bool) ($o['dev_result'] ?? false);
        $devLog = $o['dev_log'] ?? ('Email to ' . implode(', ', $to) . ': ' . $o['subject']);

        if (!class_exists('PHPMailer\PHPMailer\PHPMailer') || $mailConfig['host'] === 'smtp.example.com') {
            // The full dev_log line is only written when app.debug is on, i.e. on a developer's machine.
            if (!empty($config['app']['debug'])) {
                app_log("DEV MODE: $devLog", false);   // unredacted: the developer needs the code or link
            } else {
                app_log('Email not sent (mailer not configured): ' . $o['subject']);
            }
            return $devResult;
        }

        $mail = new PHPMailer\PHPMailer\PHPMailer(true);
        // PHPMailer defaults to ISO-8859-1, which mislabels our UTF-8 subject and body.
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
            $secure = $mailConfig['secure'] ?? ((int) $mailConfig['port'] === 465 ? 'ssl' : 'tls');
            if (!empty($secure)) {
                $mail->SMTPSecure = $secure;
            }

            // Same mailbox as always (that is what the SMTP account may send as); only the display name can change.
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

            // Attachments are read straight from the given path. addAttachment throws when the file is missing or unreadable.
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

    /** The look shared by every DCW Engage email. */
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
