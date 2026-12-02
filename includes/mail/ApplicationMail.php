<?php
// includes/mail/ApplicationMail.php
// Emails for event applications (tracking IDs start "DCW-"): verification code,
// magic link, confirmation, status updates, "sent back for more information",
// a new resume link for a draft, committee-written decision letters, swag dispatch notices,
// and the organizer alert.
//
// Emails to the applicant name the event only (CoreMail::eventTitle()), e.g. "Train-a-Wikipedian"
// rather than "Scholarship Application Form: Train-a-Wikipedian, 4th Edition". The organizer
// alert and the dev logs keep the full form title.
require_once __DIR__ . '/CoreMail.php';
require_once __DIR__ . '/../wikitext.php';

class ApplicationMail {
    /** Name as it should appear in a greeting: age removed, "Applicant" when nothing usable is left. */
    private static function displayName($name) {
        $clean = CoreMail::cleanName($name);
        return $clean !== '' ? $clean : 'Applicant';
    }

    /**
     * The verification code that opens an application form (#67). Callers must not let the result change what the visitor sees.
     * $code is the raw 8-character code from EmailVerificationModel::request(); it is shown as ABCD-EFGH.
     * $name is the applicant's name from the gate form; when empty the greeting falls back to "Applicant".
     * The subject deliberately does not contain the code.
     */
    public static function emailVerification($email, $formTitle, $code, $expiresAt, $name = '') {
        $e = fn($s) => CoreMail::e($s);
        $expiresTime = CoreMail::formatExpiryIST($expiresAt);
        $shownCode = substr((string) $code, 0, 4) . '-' . substr((string) $code, 4);
        // Event name only; form titles are organizer-typed, so never drop them into HTML raw.
        $formTitle = CoreMail::eventTitle($formTitle);
        $safeTitle = $e($formTitle);

        // Greet by name when we have one; fall back to the generic greeting otherwise.
        $name = CoreMail::cleanName($name);   // drops an age typed after the name
        $greetName = $name !== '' ? $name : 'Applicant';
        $greetHtml = $name !== '' ? '<strong>' . $e($name) . '</strong>' : 'Applicant';

        $inner = "
            <p>Dear $greetHtml,</p>
            <p>Please use the verification code below to initiate your application for <strong>$safeTitle</strong>. Kindly enter it on the page where you provided your email address.</p>
            <div style='background:#f1f7fb; border-left:4px solid #106b9a; padding:16px 18px; margin:0 0 20px; text-align:center;'>
                <span style='font-family:Menlo,Consolas,monospace; font-size:28px; font-weight:bold; letter-spacing:4px; color:#0f172a;'>" . $e($shownCode) . "</span>
            </div>
            <p><strong>Note: This code is valid until $expiresTime</strong> and can be used only once. Please do not share it with anyone.</p>
            <p style='margin-bottom:0;'>If you did not initiate this request, you may kindly ignore this email. No further action will be taken and no application will be created.</p>";

        $alt = "Dear $greetName,\n\nPlease use the verification code below to initiate your application for $formTitle. Kindly enter it on the page where you provided your email address.\n\nVerification code: $shownCode\n\nNote: This code is valid until $expiresTime and can be used only once. Please do not share it with anyone.\n\nIf you did not initiate this request, you may kindly ignore this email. No further action will be taken.\n\nDeoband Community Wikimedia";

        $mail = [
            'to' => $email, 'subject' => 'Your verification code - DCW Engage',
            'html' => $inner, 'alt' => $alt,
            // Dev mode sends nothing, so the code is written to the dev log only so it can be tested.
            'dev_result' => false, 'dev_log' => "Email verification code for $email: $shownCode",
        ];
        if ($name !== '') {
            $mail['to_name'] = $name;   // shows the person's name on the To: line
        }

        return CoreMail::send($mail);
    }

    /**
     * Private nudge for a LOGGED-OUT visitor who typed an email address that belongs to a member.
     * No code is issued. The visitor sees the same neutral screen as everyone else; this email is the
     * only place the membership is mentioned, and it goes to the owner of the address.
     *
     * $memberName comes from the member record, NOT from the gate form: the gate name is typed by
     * whoever entered the address, so it must never be echoed into this email.
     * $signInUrl is the member sign-in URL carrying a return path back to the form (built by the caller;
     * the sign-in page accepts only paths that MemberSession::isSafeNext() allows).
     * $forgotUrl is the set/reset password page (optional): members who never set a password need it.
     * The link carries no token, so a forwarded copy gives nothing away.
     * dev_result is false for the same reason as emailVerification(): the caller must not let the
     * result change what the visitor sees.
     */
    public static function memberSignInNudge($email, $memberName, $formTitle, $signInUrl, $forgotUrl = '') {
        $e = fn($s) => CoreMail::e($s);
        $name = CoreMail::cleanName($memberName);
        $greetName = $name !== '' ? $name : 'Member';
        $event = CoreMail::eventTitle($formTitle);
        $url = $e($signInUrl);

        $forgotHtml = $forgotUrl !== ''
            ? "<p>First-time signing in, or forgot your password? <a href='" . $e($forgotUrl) . "' style='color:#106b9a;'>Set or reset it here</a>.</p>"
            : '';

        $inner = "
            <p>Dear <strong>" . $e($greetName) . "</strong>,</p>
            <p>Someone, hopefully you, started an application for <strong>" . $e($event) . "</strong> using this email address. This address already belongs to a DCW member account, so no verification code was sent. Please sign in with your Member ID instead, and you may continue your application from there.</p>
            " . CoreMail::button($signInUrl, 'Sign in to continue') . "
            <p>If the button does not work, kindly copy this link into your browser:<br><a href='$url' style='color:#106b9a; word-break:break-all;'>$url</a></p>
            $forgotHtml
            <p style='margin-bottom:0;'>If you did not start this application, you may kindly ignore this email. Nothing has been created.</p>";

        $alt = "Dear $greetName,\n\nSomeone, hopefully you, started an application for $event using this email address. This address already belongs to a DCW member account, so no verification code was sent. Please sign in with your Member ID instead, and you may continue your application from there:\n$signInUrl\n"
             . ($forgotUrl !== '' ? "\nFirst-time signing in, or forgot your password? Set or reset it here: $forgotUrl\n" : '')
             . "\nIf you did not start this application, you may kindly ignore this email. Nothing has been created.\n\nDeoband Community Wikimedia";

        $mail = [
            'to' => $email,
            'subject' => 'Sign in to continue your application - DCW Engage',
            'html' => $inner, 'alt' => $alt,
            'dev_result' => false,
            'dev_log' => "Member sign-in nudge for $email ($formTitle): $signInUrl",
        ];
        if ($name !== '') {
            $mail['to_name'] = $name;
        }

        return CoreMail::send($mail);
    }

    /** Magic link so an applicant can return and edit a saved application. */
    public static function magicLink($email, $applicantName, $token) {
        $e = fn($s) => CoreMail::e($s);
        $appUrl = CoreMail::appUrl() . '/resume/' . $token;
        $url = $e($appUrl);
        $applicantName = self::displayName($applicantName);   // no age, "Applicant" if empty
        $name = $e($applicantName);

        $inner = "
            <p>Dear <strong>$name</strong>,</p>
            <p>Your application draft has been saved successfully. We have generated a secure access link for you to resume and update your application prior to the deadline.</p>
            <div class='btn-wrapper'><a href='$url' class='btn'>Access My Application</a></div>
            <p>If the button above does not work, please copy and paste the following link into your browser:<br><br><a href='$url' style='color: #106b9a; word-break: break-all;'>$url</a></p>
            <p style='margin-bottom:0;'>For security purposes, this link will expire automatically. Kindly do not share this link with anyone.</p>";

        $alt = "Dear $applicantName,\n\nYour application draft has been saved successfully. Please use the link below to resume your application:\n$appUrl\n\nFor security purposes, this link will expire automatically. Kindly do not share this link with anyone.\n\nWarm regards,\nDeoband Community Wikimedia";

        return CoreMail::send([
            'to' => $email, 'to_name' => $applicantName,
            'subject' => 'Access link to resume your application - DCW Engage',
            'html' => $inner, 'alt' => $alt,
            'dev_result' => true, 'dev_log' => "Magic link token generated for $email: $token",
        ]);
    }

    /**
     * Plain confirmation once an applicant finishes an application (a saved
     * draft gets the magic link instead). No edit token here: returning
     * applicants use the "Resend Magic Link" flow on the form page.
     *
     * $revised = true when staff sent the application back ("Needs information") and the
     * applicant has now resubmitted it: the wording says the revised application was received.
     */
    public static function received($email, $applicantName, $trackingId, $formTitle, $revised = false) {
        $e = fn($s) => CoreMail::e($s);
        $applicantName = self::displayName($applicantName);
        $fullTitle = $formTitle;                         // for the dev log
        $formTitle = CoreMail::eventTitle($formTitle);   // what the applicant sees

        if ($revised) {
            $line      = "Thank you for resubmitting your application for <strong>" . $e($formTitle) . "</strong>. We have successfully received your revised application.";
            $linePlain = "Thank you for resubmitting your application for $formTitle. We have successfully received your revised application.";
            $closing   = "The reviewers will look at it again, and we will notify you via email once a decision has been made.";
            $subject   = "Revised Application Received - $formTitle";
            $devLabel  = "Revised application confirmation";
        } else {
            $line      = "Thank you for submitting your application for <strong>" . $e($formTitle) . "</strong>. We have successfully received your details.";
            $linePlain = "Thank you for submitting your application for $formTitle. We have successfully received your details.";
            $closing   = "We will notify you via email once a decision has been made. We appreciate your interest and participation.";
            $subject   = "Application Received - $formTitle";
            $devLabel  = "Confirmation email";
        }

        $inner = "
            <p>Dear <strong>" . $e($applicantName) . "</strong>,</p>
            <p>$line</p>
            <p><strong>Tracking ID:</strong> " . $e($trackingId) . "</p>
            <p style='margin-bottom:0;'>$closing</p>";

        $alt = "Dear $applicantName,\n\n$linePlain\nTracking ID: $trackingId\n\n$closing";

        return CoreMail::send([
            'to' => $email, 'to_name' => $applicantName,
            'subject' => $subject,
            'html' => $inner, 'alt' => $alt,
            'dev_result' => true, 'dev_log' => "$devLabel for $email ($trackingId, $fullTitle)",
        ]);
    }

    /**
     * Tells an applicant an organizer changed their application's status
     * (Under Review / Accepted / Rejected). $note is an optional one-off
     * message typed for this email only, distinct from the persisted
     * internal organizer notes thread (NotesModel).
     */
    public static function statusUpdate($email, $applicantName, $status, $trackingId, $formTitle, $note = '') {
        $e = fn($s) => CoreMail::e($s);
        $applicantName = self::displayName($applicantName);
        $fullTitle = $formTitle;                         // for the dev log
        $formTitle = CoreMail::eventTitle($formTitle);   // what the applicant sees
        $noteHtml = $note !== ''
            ? "<p><strong>Remarks / Reviewer Notes:</strong><br>" . nl2br($e($note)) . "</p>"
            : '';

        $inner = "
            <p>Dear <strong>" . $e($applicantName) . "</strong>,</p>
            <p>The status of your application for <strong>" . $e($formTitle) . "</strong> (Tracking ID: " . $e($trackingId) . ") has been updated to: <strong>" . $e($status) . "</strong>.</p>
            $noteHtml";

        $alt = "Dear $applicantName,\n\nThe status of your application for $formTitle (Tracking ID: $trackingId) has been updated to: $status." . ($note ? "\n\nRemarks / Reviewer Notes:\n$note" : '');

        return CoreMail::send([
            'to' => $email, 'to_name' => $applicantName,
            'subject' => "Update regarding your $formTitle application - $status",
            'html' => $inner, 'alt' => $alt,
            'dev_result' => true,
            'dev_log' => "Status update email for $email: $trackingId ($fullTitle) is now '$status'" . ($note ? " | note: $note" : ''),
        ]);
    }

    /**
     * An organizer sent the application back ("Needs information"). Emails the
     * applicant what is needed, plus the one-time /resume/<token> link they use
     * to edit and resubmit. $message is required text typed by the organizer.
     *
     * dev_result is false on purpose: the caller (application review) shows the
     * link on screen when this returns false, so an unsent email in dev mode
     * or after an SMTP failure never leaves the organizer without the link.
     */
    public static function sentBack($email, $applicantName, $trackingId, $formTitle, $message, $token) {
        $e = fn($s) => CoreMail::e($s);
        $applicantName = self::displayName($applicantName);
        $fullTitle = $formTitle;                         // for the dev log
        $formTitle = CoreMail::eventTitle($formTitle);   // what the applicant sees
        $appUrl = CoreMail::appUrl() . '/resume/' . $token;
        $url = $e($appUrl);

        $inner = "
            <p>Dear <strong>" . $e($applicantName) . "</strong>,</p>
            <p>The reviewers require additional information regarding your application for <strong>" . $e($formTitle) . "</strong> (Tracking ID: " . $e($trackingId) . ").</p>
            <p><strong>Required Information:</strong><br>" . nl2br($e($message)) . "</p>
            <p>Please use the secure link below to update your application and resubmit it at your earliest convenience.</p>
            <div class='btn-wrapper'><a href='$url' class='btn'>Update My Application</a></div>
            <p>If the button above does not work, please copy and paste the following link into your browser:<br><br><a href='$url' style='color: #106b9a; word-break: break-all;'>$url</a></p>
            <p style='margin-bottom:0;'>For security purposes, this link will expire automatically. Kindly do not share this link with anyone.</p>";

        $alt = "Dear $applicantName,\n\nThe reviewers require additional information regarding your application for $formTitle (Tracking ID: $trackingId).\n\nRequired Information:\n$message\n\nPlease update and resubmit your application here:\n$appUrl\n\nFor security purposes, this link will expire automatically. Kindly do not share this link with anyone.\n\nDeoband Community Wikimedia";

        return CoreMail::send([
            'to' => $email, 'to_name' => $applicantName,
            'subject' => "Additional information required for your $formTitle application",
            'html' => $inner, 'alt' => $alt,
            'dev_result' => false,
            'dev_log' => "Send-back email for $email ($trackingId, $fullTitle): $appUrl",
        ]);
    }

    /**
     * A reviewer created a new one-time link for an application that is waiting on the applicant (Draft).
     * Emails the link, with an optional note typed by the reviewer. The wording is neutral on purpose: the
     * draft may be one the applicant saved themselves, or one that was sent back for more information.
     * No message is required. $originalRequest is what the reviewers asked for when they sent it back (the latest
     * stored one, if any); it is added below the typed note.
     *
     * dev_result is false for the same reason as sentBack(): the caller shows the link on screen when this
     * returns false, so the organizer is never left without it.
     */
    public static function resumeLink($email, $applicantName, $trackingId, $formTitle, $message, $token, $originalRequest = '') {
        $e = fn($s) => CoreMail::e($s);
        $applicantName = self::displayName($applicantName);
        $fullTitle = $formTitle;                         // for the dev log
        $formTitle = CoreMail::eventTitle($formTitle);   // what the applicant sees
        $appUrl = CoreMail::appUrl() . '/resume/' . $token;
        $url = $e($appUrl);
        $message = trim((string) $message);
        $originalRequest = trim((string) $originalRequest);

        $noteHtml = $message !== ''
            ? "<p><strong>Message from the reviewers:</strong><br>" . nl2br($e($message)) . "</p>"
            : '';
        // What the reviewers asked for when they sent the application back, so the applicant is reminded without
        // the reviewer retyping it. It goes below a note typed now.
        if ($originalRequest !== '') {
            $noteHtml .= "<p><strong>Required Information:</strong><br>" . nl2br($e($originalRequest)) . "</p>";
        }

        $inner = "
            <p>Dear <strong>" . $e($applicantName) . "</strong>,</p>
            <p>Please find below your access link to continue your application for <strong>" . $e($formTitle) . "</strong> (Tracking ID: " . $e($trackingId) . ").</p>
            $noteHtml
            <div class='btn-wrapper'><a href='$url' class='btn'>Access Your Application</a></div>
            <p>If the button above does not work, please copy and paste the following link into your browser:<br><br><a href='$url' style='color: #106b9a; word-break: break-all;'>$url</a></p>
            <p style='margin-bottom:0;'>For security purposes, this link will expire automatically. Please do not share this link with anyone.</p>";

        $alt = "Dear $applicantName,\n\nPlease find below your access link to continue your application for $formTitle (Tracking ID: $trackingId).\n\n"
             . ($message !== '' ? "Message from the reviewers:\n$message\n\n" : '')
             . ($originalRequest !== '' ? "Required Information:\n$originalRequest\n\n" : '')
             . "Access your application here:\n$appUrl\n\nFor security purposes, this link will expire automatically. Please do not share this link with anyone.\n\nDeoband Community Wikimedia";

        return CoreMail::send([
            'to' => $email, 'to_name' => $applicantName,
            'subject' => "Your link to continue your $formTitle application",
            'html' => $inner, 'alt' => $alt,
            'dev_result' => false,
            'dev_log' => "Resume link email for $email ($trackingId, $fullTitle): $appUrl",
        ]);
    }

    /**
     * Swag: tells an accepted applicant their parcel has been dispatched, with the courier and the courier's
     * consignment (AWB) number, and an optional tracking link the organizer pasted from the courier.
     *
     * The email NEVER contains the delivery address. It calls the courier's number "Consignment (AWB) number" and says
     * the application ID is a different number, so the two are not confused. The button opens the public status
     * page (/track), which needs the tracking ID and email.
     *
     * dev_result is false on purpose: the caller treats false as "not sent" and shows "Send dispatch email again".
     */
    public static function dispatched($email, $applicantName, $trackingId, $formTitle, $courier, $awb, $trackUrl = '') {
        $e = fn($s) => CoreMail::e($s);
        $name = self::displayName($applicantName);
        $event = CoreMail::eventTitle($formTitle);
        $page = CoreMail::appUrl() . '/track?id=' . rawurlencode((string) $trackingId);
        $link = $trackUrl !== ''
            ? "<p><strong>Track your parcel:</strong> <a href='" . $e($trackUrl) . "' style='color:#106b9a; word-break:break-all;'>" . $e($trackUrl) . "</a></p>"
            : '';

        $inner = "<p>Dear <strong>" . $e($name) . "</strong>,</p>"
               . "<p>Your swag for <strong>" . $e($event) . "</strong> has been dispatched to your provided address.</p>"
               . "<div style='background:#f1f7fb; border-left:4px solid #106b9a; padding:14px 18px; margin:0 0 20px; line-height:1.7;'>"
               . "<strong>Courier:</strong> " . $e($courier) . "<br>"
               . "<strong>Consignment (AWB) number:</strong> <span style='font-family:Menlo,Consolas,monospace;'>" . $e($awb) . "</span></div>"
               . $link
               . "<p style='font-size:14px; color:#64748b;'>Your application ID is " . $e($trackingId) . ". Please use the consignment number above when contacting the courier; note that your application ID is a distinct number.</p>"
               . CoreMail::button($page, 'View application status');

        $alt = "Dear $name,\n\nYour swag for $event has been dispatched to your provided address.\n\n"
             . "Courier: $courier\nConsignment (AWB) number: $awb\n"
             . ($trackUrl !== '' ? "Track your parcel: $trackUrl\n" : '')
             . "\nYour application ID is $trackingId. Please use the consignment number above when contacting the courier; note that your application ID is a distinct number.\n"
             . "Status page: $page";

        return CoreMail::send([
            'to' => $email, 'to_name' => $name,
            'subject' => "Your swag has been dispatched - $event",
            'html' => $inner, 'alt' => $alt,
            'dev_result' => false,
            'dev_log' => "Dispatch email for $email ($trackingId): $courier $awb",
        ]);
    }

    /**
     * Committee-written decision letter (scholarship award or decline). Replaces the standard status
     * email on programs that have scholarship letters switched on.
     *
     * Only the body is the committee's: the greeting ("Dear <name>,") and the signature are added here.
     * The system never writes an outcome word, so the email says only what the committee wrote.
     * "{event}" in the subject or body is replaced by the short event name (CoreMail::eventTitle()).
     * "{confirm_link}" in the body is replaced by $confirmUrl, the awardee's private confirmation link; write it as
     * [{confirm_link} Confirm your place]. With no $confirmUrl the placeholder (and a link around it) is dropped.
     * $body is the wikitext subset rendered by MiniWikiText.
     *
     * dev_result is false on purpose: the caller treats false as "not sent" and shows a resend button.
     */
    public static function decisionLetter($email, $applicantName, $formTitle, $subject, $body, $replyTo, $replyToName = '', $confirmUrl = '') {
        [$subj, $inner, $alt] = self::letterParts($applicantName, $formTitle, $subject, $body, (string) $confirmUrl);
        $name = self::displayName($applicantName);

        return CoreMail::send([
            'to' => $email, 'to_name' => $name,
            'from_name' => $replyToName !== '' ? $replyToName : 'DCW Scholarship Review Committee',
            'reply_to' => [$replyTo, (string) $replyToName],
            'footer_note' => '',   // people can reply (Reply-To is set), so no "automated message" line
            'subject' => $subj,
            'html' => $inner, 'alt' => $alt,
            'dev_result' => false,
            'dev_log' => "Decision letter for $email ($formTitle): $subj",
        ]);
    }

    /** The same email as a full HTML page, for the "Preview" buttons. Sends nothing. */
    public static function decisionLetterPreview($applicantName, $formTitle, $subject, $body, $replyTo, $replyToName = '') {
        // A sample link, so the preview shows where the confirmation link will sit. It goes nowhere.
        [$subj, $inner] = self::letterParts($applicantName, $formTitle, $subject, $body, CoreMail::appUrl() . '/confirm/preview-only');
        $e = fn($s) => CoreMail::e($s);
        $banner ="<p style='font-size:13px; color:#64748b; border-bottom:1px solid #e2e8f0; padding-bottom:12px;'>"
                . "Preview only. Nothing was sent.<br><strong>Subject:</strong> " . $e($subj)
                . "<br><strong>Reply-To:</strong> " . $e($replyTo !== '' ? $replyTo : 'not set (add mail.src_reply_to to config.php)') . "</p>";
        return CoreMail::template($banner . $inner, null, '');
    }

    /** Subject, inner HTML and plain text of a decision letter. */
    private static function letterParts($applicantName, $formTitle, $subject, $body, $confirmUrl = '') {
        $e = fn($s) => CoreMail::e($s);
        $name = self::displayName($applicantName);
        $event = CoreMail::eventTitle($formTitle);

        $subject = str_replace('{confirm_link}', '', str_replace('{event}', $event, (string) $subject));
        $subject = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $subject));
        $body = trim(str_replace(["\r\n", "\r"], "\n", str_replace('{event}', $event, (string) $body)));
        if ($confirmUrl !== '') {
            $body = str_replace('{confirm_link}', $confirmUrl, $body);
        } else {
            // No link for this email: drop the placeholder, and a link written around it, instead of leaving "[ text]".
            $body = preg_replace('/\[\{confirm_link\}[^\]]*\]/', '', $body);
            $body = trim(str_replace('{confirm_link}', '', $body));
        }

        $inner = "<p>Dear <strong>" . $e($name) . "</strong>,</p>"
               . "<div style='font-size:16px; line-height:1.6;'>" . MiniWikiText::render($body) . "</div>"
               . self::signatureHtml();

        $alt = "Dear $name,\n\n" . self::wikiToPlain($body) . "\n\n--\nScholarship Review Committee\nDeoband Community Wikimedia\n";

        return [$subject, $inner, $alt];
    }

    /**
     * Signature: a short brand-colour rule, then the committee in bold and the organisation
     * in brand-colour small caps, so it reads as a sign-off and not as more body text.
     */
    private static function signatureHtml() {
        return "<div style='width:48px; height:3px; background:#106b9a; margin:32px 0 14px; line-height:3px; font-size:0;'> </div>"
             . "<p style='margin:0; font-size:17px; line-height:1.3; font-weight:bold; color:#0f172a;'>Scholarship Review Committee</p>"
             . "<p style='margin:3px 0 0; font-size:13px; line-height:1.3; font-weight:bold; letter-spacing:1px; text-transform:uppercase; color:#106b9a;'>Deoband Community Wikimedia</p>";
    }

    /**
     * Asks an awardee to confirm their scholarship (the first link for someone accepted before confirmation was
     * switched on, or a reminder). System wording, committee sign-off, sent with the committee Reply-To.
     * $deadlineLabel is the deadline already formatted in IST ('' when there is none).
     * dev_result is false: the caller treats false as "not sent".
     */
    public static function confirmReminder($email, $applicantName, $formTitle, $deadlineLabel, $url, $replyTo, $replyToName = '') {
        $e = fn($s) => CoreMail::e($s);
        $name = self::displayName($applicantName);
        $event = CoreMail::eventTitle($formTitle);
        $by = $deadlineLabel !== '' ? " by <strong>" . $e($deadlineLabel) . "</strong>" : '';
        $byPlain = $deadlineLabel !== '' ? " by $deadlineLabel" : '';

        $inner = "<p>Dear <strong>" . $e($name) . "</strong>,</p>"
               . "<p>We have not yet received your response regarding your scholarship for <strong>" . $e($event) . "</strong>. "
               . "Please confirm your participation and share your travel and accommodation details$by.</p>"
               . CoreMail::button($url, 'Confirm my scholarship')
               . "<p>If the button does not work, please copy this link into your browser:<br><a href='" . $e($url) . "' style='color:#106b9a; word-break:break-all;'>" . $e($url) . "</a></p>"
               . "<p style='margin-bottom:0;'>This link is strictly private to you. Please do not share it with anyone.</p>"
               . self::signatureHtml();

        $alt = "Dear $name,\n\nWe have not yet received your response regarding your scholarship for $event. Please confirm your participation and share your travel and accommodation details$byPlain.\n\n$url\n\nThis link is strictly private to you. Please do not share it with anyone.\n\n--\nScholarship Review Committee\nDeoband Community Wikimedia\n";

        return CoreMail::send([
            'to' => $email, 'to_name' => $name,
            'from_name' => $replyToName !== '' ? $replyToName : 'DCW Scholarship Review Committee',
            'reply_to' => [$replyTo, (string) $replyToName],
            'footer_note' => '',
            'subject' => "Please confirm your scholarship: $event",
            'html' => $inner, 'alt' => $alt,
            'dev_result' => false,
            'dev_log' => "Confirmation link for $email ($formTitle): $url",
        ]);
    }

    /**
     * Receipt for an awardee's response (confirmed or declined), with the same private link so they can update
     * their answers until the deadline. Failure to send never undoes the response: the caller only logs it.
     *
     * $previous is the response they had BEFORE this save ('pending', 'confirmed' or 'declined'), so the wording
     * can tell a first confirmation, an update of details, and a decline after confirming apart.
     * (The confirm page may choose not to call this for a plain update; the wording is kept for when it does.)
     */
    public static function awardReceipt($email, $applicantName, $formTitle, $response, $deadlineLabel, $url, $replyTo, $replyToName = '', $previous = '') {
        $e = fn($s) => CoreMail::e($s);
        $name = self::displayName($applicantName);
        $event = CoreMail::eventTitle($formTitle);
        $until = $deadlineLabel !== '' ? " You may update your responses until <strong>" . $e($deadlineLabel) . "</strong> using your private link." : '';
        $untilPlain = $deadlineLabel !== '' ? " You may update your responses until $deadlineLabel using your private link." : '';

        if ($response === 'confirmed' && $previous === 'confirmed') {
            // Already confirmed, now changed their details.
            $line = "We have received your updated travel and accommodation details for <strong>" . $e($event) . "</strong>. Your scholarship remains confirmed." . $until;
            $linePlain = "We have received your updated travel and accommodation details for $event. Your scholarship remains confirmed." . $untilPlain;
            $button = CoreMail::button($url, 'Review or update my answers');
            $subject = "Your details were updated: $event";
        } elseif ($response === 'confirmed') {
            $line = "Thank you for confirming. We have recorded your acceptance of the scholarship for <strong>" . $e($event) . "</strong>, along with your travel and accommodation details." . $until;
            $linePlain = "Thank you for confirming. We have recorded your acceptance of the scholarship for $event, along with your travel and accommodation details." . $untilPlain;
            $button = CoreMail::button($url, 'Review or update my answers');
            $subject = "Scholarship confirmed: $event";
        } else {
            $change = $previous === 'confirmed' ? ' This replaces your earlier confirmation.' : '';
            $line = "We have recorded that you are unable to accept the scholarship for <strong>" . $e($event) . "</strong>." . $change . " Thank you for informing us. If you made this selection by mistake, please reply directly to this email.";
            $linePlain = "We have recorded that you are unable to accept the scholarship for $event." . $change . " Thank you for informing us. If you made this selection by mistake, please reply directly to this email.";
            $button = '';
            $subject = "Scholarship declined: $event";
        }

        $inner = "<p>Dear <strong>" . $e($name) . "</strong>,</p><p>$line</p>" . $button . self::signatureHtml();
        $alt = "Dear $name,\n\n$linePlain" . ($response === 'confirmed' ? "\n\n$url" : '') . "\n\n--\nScholarship Review Committee\nDeoband Community Wikimedia\n";

        return CoreMail::send([
            'to' => $email, 'to_name' => $name,
            'from_name' => $replyToName !== '' ? $replyToName : 'DCW Scholarship Review Committee',
            'reply_to' => [$replyTo, (string) $replyToName],
            'footer_note' => '',
            'subject' => $subject,
            'html' => $inner, 'alt' => $alt,
            'dev_result' => true,
            'dev_log' => "Award $response receipt for $email ($formTitle)" . ($previous !== '' ? " (was $previous)" : ''),
        ]);
    }

    /**
     * Tells the program's organizers an awardee declined, so the place can be offered to someone else.
     * $notifyEmails is the form's comma-separated notify_emails. Returns true when there is nobody to tell.
     * The reason is the awardee's own words, so it is escaped here.
     */
    public static function awardDeclinedAlert($notifyEmails, $applicantName, $trackingId, $formTitle, $reason, $reviewUrl) {
        $e = fn($s) => CoreMail::e($s);
        $recipients = array_values(array_filter(array_map('trim', explode(',', (string) $notifyEmails))));
        if (!$recipients) return true;
        $name = self::displayName($applicantName);

        $reasonHtml = trim((string) $reason) !== '' ? "<p><strong>Reason given:</strong><br>" . nl2br($e($reason)) . "</p>" : '';
        $inner = "<p>Dear Organizer,</p>"
               . "<p><strong>" . $e($name) . "</strong> (" . $e($trackingId) . ") has declined their scholarship for <strong>" . $e($formTitle) . "</strong>, and their seat is now available.</p>"
               . $reasonHtml
               . "<p>You may accept another applicant from the review queue whenever you are ready.</p>"
               . CoreMail::button($reviewUrl, 'Open application');
        $alt = "Dear Organizer,\n\n$name ($trackingId) has declined their scholarship for $formTitle, and their seat is now available."
             . (trim((string) $reason) !== '' ? "\n\nReason given:\n$reason" : '')
             . "\n\nYou may accept another applicant from the review queue whenever you are ready.\n$reviewUrl";

        return CoreMail::send([
            'to' => $recipients,
            'subject' => "Scholarship declined: $formTitle ($trackingId)",
            'html' => $inner, 'alt' => $alt,
            'dev_result' => true,
            'dev_log' => "Award declined alert for $trackingId would be sent to: " . implode(', ', $recipients),
        ]);
    }

    /** Wikitext subset -> readable plain text: lists keep their markers, links show their address. */
    private static function wikiToPlain($text) {
        $out = [];
        $n = 0;
        foreach (preg_split('/\n/', (string) $text) as $line) {
            if (preg_match('/^#\s*(.*)$/', $line, $m)) {
                $n++;
                $line = $n . '. ' . $m[1];
            } else {
                $n = 0;
                if (preg_match('/^\*\s*(.*)$/', $line, $m)) {
                    $line = '- ' . $m[1];
                } else {
                    $line = preg_replace(['/^={2,3}\s+(.*?)\s+={2,3}$/', '/^:+\s*/'], ['$1', ''], $line);
                }
            }
            $out[] = $line;
        }
        $t = implode("\n", $out);
        $t = preg_replace('/\[(https?:\/\/[^\s\]]+)\s+([^\]]+)\]/', '$2 ($1)', $t);
        $t = preg_replace("/'{5}(.+?)'{5}/", '$1', $t);
        $t = preg_replace("/'{3}(.+?)'{3}/", '$1', $t);
        $t = preg_replace("/'{2}(.+?)'{2}/", '$1', $t);
        return trim($t);
    }

    /**
     * Alerts the organizer(s) in charge of a form that a new application
     * arrived. notify_emails may be comma-separated. Returns true when there
     * is nobody to notify.
     * Keeps the full form title: organizers may run several forms for one event.
     *
     * $revised = true when the applicant resubmitted an application that staff sent back
     * ("Needs information"): the subject and body then say a revised application arrived,
     * so organizers can tell a resubmission from a brand-new application.
     */
    public static function organizerAlert($form, $applicantEmail, $applicantName, $trackingId, $revised = false) {
        $e = fn($s) => CoreMail::e($s);
        $notifyEmails = trim($form['notify_emails'] ?? '');
        if ($notifyEmails === '') {
            return true;   // no organizer configured for this form yet
        }
        $recipients = array_values(array_filter(array_map('trim', explode(',', $notifyEmails))));
        if (!$recipients) {
            return true;
        }

        // Backward compatibility: an older caller may pass a numeric ID.
        if (is_numeric($trackingId)) {
            $trackingId = 'DCW-' . str_pad((string) $trackingId, 5, '0', STR_PAD_LEFT);
        }

        $formTitle = $form['title'] ?? $form['form_type'];
        $manageUrl = CoreMail::appUrl() . '/admin/form_manager?id=' . $form['id'];

        if ($revised) {
            $lineHtml  = "A <strong>revised application</strong> has been resubmitted for <strong>" . $e($formTitle) . "</strong>, following the request for additional information.";
            $linePlain = "A revised application has been resubmitted for $formTitle, following the request for additional information.";
            $subject   = "Revised Application Received: $formTitle ($trackingId)";
            $devLabel  = "Revised application alert";
        } else {
            $lineHtml  = "A new application has been submitted for <strong>" . $e($formTitle) . "</strong>.";
            $linePlain = "A new application has been submitted for $formTitle.";
            $subject   = "New Application Received: $formTitle ($trackingId)";
            $devLabel  = "Organizer alert";
        }

        $inner = "
            <p>Dear Organizer,</p>
            <p>$lineHtml</p>
            <p><strong>Tracking ID:</strong> " . $e($trackingId) . "<br>
            <strong>Applicant Name:</strong> " . $e($applicantName) . "<br>
            <strong>Email Address:</strong> " . $e($applicantEmail) . "</p>
            " . CoreMail::button($manageUrl, 'Review Application');

        $alt = "Dear Organizer,\n\n$linePlain\nTracking ID: $trackingId\nApplicant Name: $applicantName ($applicantEmail)\n\nKindly review it here: $manageUrl";

        return CoreMail::send([
            'to' => $recipients,
            'subject' => $subject,
            'html' => $inner, 'alt' => $alt,
            'dev_result' => true,
            'dev_log' => "$devLabel for form '{$form['form_type']}' ($trackingId) would be sent to: " . implode(', ', $recipients),
        ]);
    }
}
