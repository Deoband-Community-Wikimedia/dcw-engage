<?php
// includes/mail/membership_mailer.php Emails for the membership review flow.

require_once __DIR__ . '/CoreMail.php';
require_once __DIR__ . '/../../models/MemberModel.php';
require_once __DIR__ . '/../../models/MemberAuthModel.php';

class MembershipMailer {
    /** Full name of DCW, used wherever the applicant is joining DCW itself. */
    private const DCW_NAME = 'Deoband Community Wikimedia';

    /** Signing team for DCW itself (generic chapter / unknown chapter). */
    private const DCW_TEAM = 'Membership Coordinators';

    /** Signing team for a club (shown above the club's name). */
    private const CLUB_TEAM = 'Core Organising Team';

    /** Optional reply-to address per chapter key, for when each club has its own mailbox. */
    private const CONTACT_EMAILS = [];

    /** Display name of a separate club ('amu' -> 'Wiki Club AMU'). */
    private static function club($chapter) {
        if (!$chapter || MemberModel::isDcw($chapter)) {
            return null;
        }
        return MemberModel::CHAPTER_NAMES[$chapter] ?? null;
    }

    /** What the applicant is joining: the club's name, or Deoband Community Wikimedia. */
    private static function org($chapter) {
        return self::club($chapter) ?? self::DCW_NAME;
    }

    /** [team, organisation] for the sign-off. */
    private static function signoff($chapter) {
        return self::club($chapter)
            ? [self::CLUB_TEAM, self::club($chapter)]
            : [self::DCW_TEAM, self::DCW_NAME];
    }

    /** HTML sign-off block. */
    private static function signHtml($chapter) {
        [$team, $org] = self::signoff($chapter);
        return "<p style='margin-bottom:0;'>Best regards,<br><strong>"
             . htmlspecialchars($team, ENT_QUOTES, 'UTF-8') . "</strong><br>"
             . htmlspecialchars($org, ENT_QUOTES, 'UTF-8') . "</p>";
    }

    /** Plain-text sign-off block. */
    private static function signText($chapter) {
        [$team, $org] = self::signoff($chapter);
        return "Best regards,\n$team\n$org";
    }

    /** One-line pointer to the DCW Engage dashboard for the approval email. */
    private static function dashboardLine($withUsernameTip = false, $afterSignIn = false) {
        $url  = CoreMail::appUrl() . '/member/dashboard';
        $safe = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        $has  = 'has your membership card, certificates, and profile. It also offers other support options.';
        $tip  = 'Please add your Wikimedia username under';

        $html = $afterSignIn
            ? "<p>Once signed in, your <a href='$safe' style='color:#106b9a;'>DCW Engage dashboard</a> $has"
            : "<p>Your <a href='$safe' style='color:#106b9a;'>DCW Engage dashboard</a> $has";
        $text = ($afterSignIn ? "\n\nOnce signed in, your DCW Engage dashboard $has" : "\n\nYour DCW Engage dashboard $has");
        if ($withUsernameTip) {
            $html .= " $tip <em>My profile</em>, as it is required for internet support.";
            $text .= " $tip My profile, as it is required for internet support.";
        }
        $html .= "</p>";
        $text .= "\n$url";
        return [$html, $text];
    }

    /** Optional "Join our WhatsApp group" block for the approval email. */
    private static function whatsappBlock($chapter) {
        $url = MemberModel::whatsappLinkFor($chapter);
        if ($url === null) return ['', ''];
        $safe = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        $html = "<p style='margin-top:24px;'><strong>Optional:</strong> connect with fellow members on WhatsApp.</p>"
              . "<div class='btn-wrapper'><a href='$safe' class='btn'>Join the WhatsApp group</a></div>"
              . "<p style='font-size:14px; color:#64748b;'>Please do not share the invite link outside the community.</p>";
        $text = "\n\nOPTIONAL: connect with fellow members on WhatsApp:\n$url\nPlease do not share the invite link outside the community.";
        return [$html, $text];
    }

    /** Decision for the applicant. */
    public static function sendDecision($email, $name, $decision, $memberId = null, $detail = '', $chapter = null, $renewal = false, $passwordToken = null, $sharedId = false) {
        $n = htmlspecialchars((string) $name, ENT_QUOTES, 'UTF-8');
        $org = self::org($chapter);
        $safeOrg = htmlspecialchars($org, ENT_QUOTES, 'UTF-8');
        $hasDetail = ($detail !== '' && $detail !== null);

        // Opening line for the rejection email, as plain text with the club name left to be escaped by each version.
        $thanks = $renewal
            ? 'Thank you for renewing your membership with %s'
            : 'Thank you for your interest in joining %s';

        if ($decision === 'approved') {
            $until = $hasDetail ? date('j M Y', strtotime($detail)) : '';
            $id = htmlspecialchars((string) $memberId, ENT_QUOTES, 'UTF-8');
            $subject = $renewal
                ? "Your $org membership renewal is confirmed"
                : "Welcome to $org: your membership is confirmed";

            // 1. Confirmation, two lines at most. [html, text]
            if ($renewal) {
                $good     = "Your <strong>$safeOrg</strong> membership renewal has been approved. Thank you for continuing with us!";
                $goodText = "Your $org membership renewal has been approved. Thank you for continuing with us!";
            } elseif ($sharedId) {
                $good     = "Welcome to <strong>$safeOrg</strong>! Your membership has been approved and linked to your existing Member ID.";
                $goodText = "Welcome to $org! Your membership has been approved and linked to your existing Member ID.";
            } else {
                $good     = "Welcome to <strong>$safeOrg</strong>! Your membership has been approved.";
                $goodText = "Welcome to $org! Your membership has been approved.";
            }

            // 2. Member ID card.
            $unchanged     = $renewal ? " <em>(unchanged)</em>" : '';
            $unchangedText = $renewal ? " (unchanged)" : '';

            // 3. ONE call to action. New members (token given) set a password; everyone else signs in.
            if ($passwordToken) {
                $url = CoreMail::appUrl() . '/member/set-password/' . $passwordToken;
                $safeUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
                $ctaHtml = "
                <p><strong>Set your password to activate your account, then sign in with your Member ID.</strong></p>
                <div class='btn-wrapper'><a href='$safeUrl' class='btn'>Set my password</a></div>
                <p style='font-size:14px; color:#64748b;'>Button not working? Use this link: <a href='$safeUrl' style='color:#106b9a; word-break:break-all;'>$safeUrl</a><br>
                   This link is meant for you only, can be used once, and will expire shortly.</p>";
                $ctaText = "\n\nSet your password to activate your account, then sign in with your Member ID:\n$url\nThis link is meant for you only, can be used once, and will expire shortly.";
            } else {
                $login = CoreMail::appUrl() . '/member/login';
                $safeLogin = htmlspecialchars($login, ENT_QUOTES, 'UTF-8');
                $ctaHtml = "
                <p>Sign in using your Member ID and existing password.</p>
                <div class='btn-wrapper'><a href='$safeLogin' class='btn'>Go to sign in</a></div>
                <p style='font-size:14px; color:#64748b;'>Forgot your password? Click \"Forgot password\" on the sign-in page.</p>";
                $ctaText = "\n\nSign in using your Member ID and existing password:\n$login\nForgot your password? Click \"Forgot password\" on the sign-in page.";
            }

            // 4. One-line dashboard pointer. The username tip is for brand-new members only.
            [$dashHtml, $dashText] = self::dashboardLine((bool) $passwordToken, (bool) $passwordToken);

            // 5. WhatsApp invitation.
            [$waHtml, $waText] = $renewal ? ['', ''] : self::whatsappBlock($chapter);

            $inner = "
                <p>Hello <strong>$n</strong>,</p>
                <p>$good</p>
                <div style='background:#f1f7fb; border-left:4px solid #106b9a; padding:14px 18px; margin:0 0 20px; line-height:1.7;'>
                    <strong>Member ID:</strong> <span style='font-family:Menlo,Consolas,monospace; letter-spacing:1px;'>$id</span>$unchanged" . ($until ? "<br><strong>Valid until:</strong> $until" : '') . "
                </div>
                $ctaHtml
                $dashHtml
                $waHtml
                " . self::signHtml($chapter);
            $alt = "Hello $name,\n\n$goodText\n\nMember ID: $memberId$unchangedText"
                 . ($until ? "\nValid until: $until" : '')
                 . $ctaText . $dashText . $waText . "\n\n" . self::signText($chapter);
        } else {
            $subject = $renewal
                ? "Update regarding your $org membership renewal"
                : "Update regarding your $org membership application";
            $sorry = $renewal
                ? "and for taking the time to submit your renewal. After careful review, we regret to inform you that we are unable to approve your renewal at this juncture."
                : "and for taking the time to submit your application. After careful review, we regret to inform you that we are unable to approve your membership at this juncture.";
            $close = $renewal
                ? "We sincerely appreciate your ongoing support and look forward to your continued participation in future community initiatives."
                : "We sincerely appreciate your interest in our initiatives and hope our paths cross again in future open knowledge endeavours.";
            $reason = $hasDetail
                ? "<p><strong>Reviewer feedback:</strong><br>" . nl2br(htmlspecialchars((string) $detail, ENT_QUOTES, 'UTF-8')) . "</p>" : '';
            $inner = "
                <p>Hello <strong>$n</strong>,</p>
                <p>" . sprintf($thanks, "<strong>$safeOrg</strong>") . ", $sorry</p>
                $reason
                <p>$close</p>
                " . self::signHtml($chapter);
            $alt = "Hello $name,\n\n" . sprintf($thanks, $org) . ", $sorry"
                 . ($hasDetail ? "\n\nReviewer feedback:\n$detail" : '')
                 . "\n\n$close\n\n" . self::signText($chapter);
        }

        return self::send($email, $name, $subject, $inner, $alt, $chapter);
    }

    /** Decision email built from the application row, so callers cannot forget the chapter or the renewal flag. */
    public static function sendDecisionFor(array $app, $decision, $memberId = null, $detail = '', $sharedId = false) {
        $chapter = MemberModel::chapterOf($app);

        $token = null;
        if ($decision === 'approved' && $memberId) {
            // The Generic Community row holds the password.
            $link = (new MemberAuthModel())->setLinkIfNeeded((string) $memberId);
            $token = $link['token'] ?? null;
        }

        // Joining a club under an existing ID counts as joining, not renewing.
        $renewal = MemberModel::isRenewal($app) && !$sharedId;

        return self::sendDecision($app['email'], $app['applicant_name'], $decision, $memberId, $detail,
                                  $chapter, $renewal, $token, (bool) $sharedId);
    }

    /** Info-request email built from the application row (chapter and renewal wording handled for you). */
    public static function sendInfoRequestFor(array $app, $message, $token) {
        return self::sendInfoRequest($app['email'], $app['applicant_name'], $message, $token,
                                     MemberModel::chapterOf($app), MemberModel::isRenewal($app));
    }

    /** Sends an application back with the coordinator's message and a fresh link to edit and resubmit it. */
    public static function sendInfoRequest($email, $name, $message, $token, $chapter = null, $renewal = false) {
        $url = CoreMail::appUrl() . '/resume/' . $token;
        $safeUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        $n = htmlspecialchars((string) $name, ENT_QUOTES, 'UTF-8');
        $m = nl2br(htmlspecialchars((string) $message, ENT_QUOTES, 'UTF-8'));
        $org = self::org($chapter);
        $safeOrg = htmlspecialchars($org, ENT_QUOTES, 'UTF-8');

        $thanks = $renewal
            ? 'Thank you for renewing your membership with %s'
            : 'Thank you for your interest in joining %s';
        $looked = $renewal
            ? "We have gone through your renewal details and need a few additional clarifications before we can proceed further:"
            : "We have gone through your application details and need a few additional clarifications before we can proceed further:";
        $subject = $renewal
            ? "Action required: additional details for your $org renewal"
            : "Action required: additional details for your $org application";

        $inner = "
            <p>Hello <strong>$n</strong>,</p>
            <p>" . sprintf($thanks, "<strong>$safeOrg</strong>") . ". $looked</p>
            <p style='border-left:3px solid #106b9a; padding-left:14px;'>$m</p>
            <div class='btn-wrapper'><a href='$safeUrl' class='btn'>Update my application</a></div>
            <p>If the button does not work, copy and paste this link into your browser:<br><br>
               <a href='$safeUrl' style='color: #106b9a; word-break: break-all;'>$safeUrl</a></p>
            <p>This private link will expire shortly, so please update your details promptly and do not share this link.</p>
            " . self::signHtml($chapter);

        $alt = "Hello $name,\n\n" . sprintf($thanks, $org) . ". $looked\n\n$message\n\nPlease update your application here:\n$url\n\nThis private link will expire shortly, so please update your details promptly and do not share this link.\n\n" . self::signText($chapter);

        return self::send($email, $name, $subject, $inner, $alt, $chapter);
    }

    /** One-time link to choose a password for the Member ID login. */
    public static function sendPasswordLink($email, $name, $memberId, $token, $purpose = 'set', $chapter = null) {
        $url = CoreMail::appUrl() . '/member/set-password/' . $token;
        $safeUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
        $n = htmlspecialchars((string) $name, ENT_QUOTES, 'UTF-8');
        $id = htmlspecialchars((string) $memberId, ENT_QUOTES, 'UTF-8');
        $org = self::org($chapter);
        $safeOrg = htmlspecialchars($org, ENT_QUOTES, 'UTF-8');

        if ($purpose === 'reset') {
            $subject = 'Reset your DCW Engage password';
            $intro = "We received a request to reset the password linked to Member ID <strong>$id</strong>. You can set a new password by clicking the button below.";
            $introText = "We received a request to reset the password linked to Member ID $memberId. You can set a new password here:";
            $button = 'Choose a new password';
            $ignore = "If you didn't request a password reset, you may safely ignore this email. Your existing account credentials will remain unaffected.";
        } else {
            $subject = 'Set your password for DCW Engage';
            $intro = "Welcome to <strong>$safeOrg</strong>! To complete your account setup, please set a password so you can sign in to DCW Engage using your Member ID <strong>$id</strong>.";
            $introText = "Welcome to $org! To complete your account setup, please set a password so you can sign in to DCW Engage using your Member ID $memberId. Set it here:";
            $button = 'Set my password';
            $ignore = "If you were not expecting this email, you may safely ignore it.";
        }

        $inner = "
            <p>Hello <strong>$n</strong>,</p>
            <p>$intro</p>
            <div class='btn-wrapper'><a href='$safeUrl' class='btn'>$button</a></div>
            <p>If the button does not work, copy and paste this link into your browser:<br><br>
               <a href='$safeUrl' style='color: #106b9a; word-break: break-all;'>$safeUrl</a></p>
            <p>This single-use link is meant exclusively for you and will expire shortly. $ignore</p>
            " . self::signHtml($chapter);

        $alt = "Hello $name,\n\n$introText\n$url\n\nThis single-use link is meant exclusively for you and will expire shortly. $ignore\n\n" . self::signText($chapter);

        return self::send($email, $name, $subject, $inner, $alt, $chapter);
    }

    /** "Forgot your Member ID?": emails the Member ID to the address on file. */
    public static function sendMemberIdReminder($email, $memberId, $name = '') {
        $e      = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
        $login  = CoreMail::appUrl() . '/member/login';
        $forgot = CoreMail::appUrl() . '/member/forgot';
        $hello  = trim((string) $name) !== '' ? (string) $name : 'there';

        $subject = 'Your DCW Engage Member ID';
        $inner = "
            <p>Hello <strong>" . $e($hello) . "</strong>,</p>
            <p>We received a request to remind you of your Member ID. Here it is:</p>
            <div style='background:#f1f7fb; border-left:4px solid #106b9a; padding:14px 18px; margin:0 0 20px; line-height:1.7;'>
                <strong>Member ID:</strong> <span style='font-family:Menlo,Consolas,monospace; letter-spacing:1px;'>" . $e($memberId) . "</span>
            </div>
            <p>Use it together with your password to sign in. If you have forgotten your password too, you can <a href='" . $e($forgot) . "' style='color:#106b9a;'>reset it here</a>.</p>
            <div class='btn-wrapper'><a href='" . $e($login) . "' class='btn'>Go to sign in</a></div>
            <p style='font-size:14px; color:#64748b;'>If you did not request this, you can safely ignore this email. Your account has not been changed.</p>"
            . self::signHtml(null);

        $alt = "Hello $hello,\n\nWe received a request to remind you of your Member ID:\n\nMember ID: $memberId\n\n"
             . "Sign in here: $login\nForgot your password too? $forgot\n\n"
             . "If you did not request this, you can safely ignore this email. Your account has not been changed.\n\n"
             . self::signText(null);

        return self::send($email, $hello, $subject, $inner, $alt, null);
    }

    /** Sent from the join-form verification step when the address already belongs to a member. */
    public static function sendExistingAccount($email, array $held, $chapter, $formTitle, $code = null, $expiresAt = null, $applicantName = '') {
        $base  = CoreMail::appUrl();
        $login = $base . '/member/login';
        $renew = $base . '/membership?type=renewal';
        $e     = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');

        $name = CoreMail::cleanName($applicantName);
        if ($name === '') $name = (string) ($held[0]['full_name'] ?? '');
        if ($name === '') $name = 'there';
        $formTitle = CoreMail::eventTitle($formTitle);   // event name only, no form-type prefix or edition/date
        $ids  = array_values(array_unique(array_map(fn($r) => (string) $r['member_id'], $held)));

        $rowsHtml = $rowsText = '';
        foreach ($held as $r) {
            $club    = MemberModel::CHAPTER_NAMES[$r['chapter']] ?? $r['chapter'];
            $expired = $r['status'] !== 'active' || strtotime((string) $r['expires_at']) < time();
            $until   = date('j M Y', strtotime((string) $r['expires_at']));
            $note    = $expired ? "expired on $until" : "valid until $until";
            $rowsHtml .= "<li><strong>" . $e($club) . "</strong>: " . $e($note) . "</li>";
            $rowsText .= "- $club: $note\n";
        }

        $holdsThis = $code === null;
        $thisName  = self::org($chapter);
        $subject   = $holdsThis
            ? 'DCW Engage account details'
            : 'DCW Engage: your verification code';

        $idHtml = implode(', ', array_map($e, $ids));
        $idText = implode(', ', $ids);
        // The code's expiry is stored in UTC. formatExpiryIST converts it and already adds the " IST" label.
        $expiryText = $expiresAt ? CoreMail::formatExpiryIST((string) $expiresAt) : '';
        $shownCode  = $code !== null ? substr((string) $code, 0, 4) . '-' . substr((string) $code, 4) : '';

        $intro = $holdsThis
            ? "An application for <strong>" . $e($thisName) . "</strong> was initiated using this email address. Since you are already an active member, there is no requirement to submit another application."
            : "An application for <strong>" . $e($formTitle) . "</strong> was initiated using this email address. As you already hold a DCW account, joining an additional chapter will seamlessly connect to your existing Member ID.";
        $introText = $holdsThis
            ? "An application for $thisName was initiated using this email address. Since you are already an active member, there is no requirement to submit another application."
            : "An application for $formTitle was initiated using this email address. As you already hold a DCW account, joining an additional chapter will seamlessly connect to your existing Member ID.";

        $inner = "
            <p>Hello <strong>" . $e($name) . "</strong>,</p>
            <p>$intro</p>
            <div style='background:#f1f7fb; border-left:4px solid #106b9a; padding:14px 18px; margin:0 0 20px; line-height:1.7;'>
                <strong>Member ID:</strong> <span style='font-family:Menlo,Consolas,monospace; letter-spacing:1px;'>$idHtml</span>
                <ul style='margin:10px 0 0; padding-left:20px;'>$rowsHtml</ul>
            </div>
            <p><strong>To sign in:</strong> Enter your Member ID and password. If you haven't set a password yet or need to reset it, simply click on <em>Forgot password</em> on the sign-in page.</p>
            <div class='btn-wrapper'><a href='" . $e($login) . "' class='btn'>Go to sign in</a></div>"
            . ($holdsThis
                ? "<p>If your membership has expired, you can <a href='" . $e($renew) . "' style='color:#106b9a;'>renew it here</a>.</p>"
                : "<p>To proceed with your application, enter the verification code below on the page where you provided your email address. This single-use code will expire on " . $e($expiryText) . ". Please do not share it with anyone.</p>
                   <div style='background:#f1f7fb; border-left:4px solid #106b9a; padding:16px 18px; margin:0 0 20px; text-align:center;'>
                       <span style='font-family:Menlo,Consolas,monospace; font-size:28px; font-weight:bold; letter-spacing:4px; color:#0f172a;'>" . $e($shownCode) . "</span>
                   </div>")
            . "<p style='font-size:14px; color:#64748b;'>If you did not initiate this request, you may safely ignore this email. Your account remains secure and unchanged.</p>"
            . self::signHtml(null);

        $alt = "Hello $name,\n\n$introText\n\nMember ID: $idText\n$rowsText\n"
             . "To sign in, enter your Member ID and password. If you haven't set a password yet or need to reset it, click on \"Forgot password\" on the sign-in page:\n$login\n\n"
             . ($holdsThis
                ? "If your membership has expired, you can renew it here:\n$renew\n\n"
                : "To proceed with your application, enter this verification code on the page where you provided your email address (single-use, expires $expiryText). Please do not share it with anyone.\n\nVerification code: $shownCode\n\n")
             . "If you did not initiate this request, you may safely ignore this email. Your account remains secure and unchanged.\n\n" . self::signText(null);

        return self::send($email, $name, $subject, $inner, $alt, null);
    }

    /** Hands the finished message to CoreMail. */
    private static function send($email, $name, $subject, $innerHtml, $altBody, $chapter = null) {
        $club = self::club($chapter);
        $opts = [
            'to'         => $email,
            'to_name'    => (string) $name,
            'subject'    => $subject,
            'html'       => $innerHtml,
            'alt'        => $altBody,
            'from_name'  => $club ? $club . ' via DCW Engage' : 'DCW Engage',
            'header_sub' => $club,
            'dev_result' => false,
            'dev_log'    => "Membership email to $email: $subject\n$altBody",
        ];
        if ($chapter && !empty(self::CONTACT_EMAILS[$chapter])) {
            $opts['reply_to'] = [self::CONTACT_EMAILS[$chapter], self::signoff($chapter)[0]];
        }
        return CoreMail::send($opts);
    }
}
