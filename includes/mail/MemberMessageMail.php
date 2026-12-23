<?php
// includes/mail/MemberMessageMail.php
//
// A message typed by a support reviewer or owner on /admin/email-member and sent to one member,
// optionally with one PDF attached (for example a support letter).
//
// Rules this class keeps:
//   * No Reply-To is set, so no staff address ever reaches the member. The email ends with a support block telling
//     the member to sign in and write to DCW Support (/member/talk), with a button to it.
//   * The standard footer ("This is an automated message; please do not reply.") is added by CoreMail, as before.
//   * The attachment is read from the path given (PHP's own temporary upload file) while the email is sent.
//     Nothing is copied or stored by this class.
//   * The attachment is always named "<Member name> - <Document name>.pdf". The uploaded file's own name is ignored.
//   * The message may use a few Markdown-style marks, written by the reviewer in plain text: **bold**, *italic*,
//     "- " or "* " bullet lines, "1. " numbered lines and [text](https://...) links (https: and mailto: only).
//     Everything is escaped before any mark is turned into HTML, so typed HTML or script can never reach the member.
//     The plain-text part of the email and the inbox preview line show the same text without the marks.
//   * Returns true only when a message really went out. dev_result is false, so the caller tells the reviewer it
//     was not sent in dev mode instead of reporting a send that never happened.

require_once __DIR__ . '/CoreMail.php';

class MemberMessageMail {

    const BRAND   = '#106b9a';
    const TEXT    = '#1e293b';
    const MUTED   = '#64748b';
    const BORDER  = '#e2e8f0';
    const PANEL   = '#f1f5f9';

    /** Choices for the admin dropdown: key => label. "other" lets the reviewer type a name. */
    public static function documentTypes(): array {
        return [
            'support_letter' => 'Support Letter',
            'certificate'    => 'Certificate',
            'statement'      => 'Statement',
            'other'          => 'Other',
        ];
    }

    /**
     * The attachment's final file name, exactly as the member receives it ("<Member name> - <Document>.pdf").
     * The controller uses this for the audit log, so the log and the email can never disagree.
     */
    public static function attachmentName($memberName, array $attachment): string {
        return self::fileName((string) $memberName, self::documentLabel($attachment));
    }

    /** Builds the email: [clean subject, html, plain text, attachment file name or '']. Sends nothing. */
    private static function build($name, $subject, $message, ?array $attachment, ?string $unsubscribeUrl = null): array {
        $subject = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $subject));
        $message = trim(str_replace(["\r\n", "\r"], "\n", (string) $message));
        $supportUrl = CoreMail::appUrl() . '/member/talk';

        // ---- Attachment: label, file name, sentence -------------------------------------------------------
        $fileName = '';
        $sentence = '';
        if ($attachment !== null) {
            $label    = self::documentLabel($attachment);
            $fileName = self::attachmentName($name, $attachment);
            $sentence = 'Your ' . self::sentenceLabel($attachment, $label) . ' is attached.';
        }

        // ---- HTML -------------------------------------------------------------------------------------------
        $preheader = self::preheader(self::plainMessage($message));

        $messageCard =
            "<table role='presentation' width='100%' cellpadding='0' cellspacing='0' style='margin:0 0 24px 0;'><tr>"
          . "<td style='border-left:4px solid " . self::BRAND . "; background:#ffffff; padding:4px 0 4px 18px; "
          . "font-size:16px; line-height:1.65; color:" . self::TEXT . ";'>"
          . self::renderMessage($message)
          . '</td></tr></table>';

        $attachmentBlock = '';
        if ($attachment !== null) {
            $attachmentBlock =
                "<p style='margin:0 0 12px 0; font-size:16px; line-height:1.6; color:" . self::TEXT . ";'>"
              . CoreMail::e($sentence) . '</p>'
              . "<table role='presentation' cellpadding='0' cellspacing='0' style='margin:0 0 28px 0; "
              . "border:1px solid " . self::BORDER . "; border-radius:8px; background:#ffffff;'><tr>"
              . "<td style='padding:12px 14px;' aria-hidden='true'>"
              . "<div style='background:" . self::BRAND . "; color:#ffffff; font-size:11px; font-weight:bold; "
              . "letter-spacing:0.5px; border-radius:4px; padding:6px 8px;'>PDF</div></td>"
              . "<td style='padding:12px 18px 12px 0; font-size:14px; color:" . self::TEXT . "; word-break:break-word;'>"
              . CoreMail::e($fileName) . '</td></tr></table>';
        }

        $supportPanel =
            "<table role='presentation' width='100%' cellpadding='0' cellspacing='0' style='margin:8px 0 0 0;'><tr>"
          . "<td style='background:" . self::PANEL . "; border-radius:10px; padding:24px 24px 0 24px; text-align:center;'>"
          . "<p style='margin:0 0 6px 0; font-size:17px; font-weight:bold; color:" . self::TEXT . ";'>Need further assistance?</p>"
          . "<p style='margin:0 0 18px 0; font-size:15px; line-height:1.55; color:" . self::TEXT . ";'>"
          . 'Sign in to your DCW account and write to DCW Support.</p>'
          . CoreMail::button($supportUrl, 'Write to DCW Support')
          . '</td></tr></table>';

        $finePrint =
            "<p style='margin:24px 0 0 0; font-size:13px; line-height:1.6; color:" . self::MUTED . "; text-align:center;'>"
          . "If the button does not work, copy and paste this link into your browser:<br>"
          . "<a href='" . CoreMail::e($supportUrl) . "' style='color:" . self::BRAND . "; word-break:break-all;'>"
          . CoreMail::e($supportUrl) . '</a></p>';

        // Bulk announcements only (the caller passes the link); one-to-one messages never have it.
        $unsubscribeBlock = '';
        if ($unsubscribeUrl !== null) {
            $unsubscribeBlock =
                "<p style='margin:18px 0 0 0; font-size:13px; line-height:1.6; color:" . self::MUTED . "; text-align:center;'>"
              . 'You are receiving this announcement as a DCW member. '
              . "<a href='" . CoreMail::e($unsubscribeUrl) . "' style='color:" . self::BRAND . ";'>Unsubscribe from announcements</a>. "
              . 'Account-related emails, such as sign-in codes, will continue to be sent.</p>';
        }

        $body =
            "<p style='margin:0 0 20px 0; font-size:18px; line-height:1.5; color:" . self::TEXT . ";'>"
          . CoreMail::greeting($name) . '</p>'
          . $messageCard
          . $attachmentBlock
          . "<hr style='border:0; border-top:1px solid " . self::BORDER . "; margin:0 0 24px 0;'>"
          . $supportPanel
          . $finePrint
          . $unsubscribeBlock;

        $html = self::preheaderHtml($preheader) . $body;   // CoreMail::template() adds header, card and footer

        // ---- Plain text -------------------------------------------------------------------------------------
        $rule = str_repeat('-', 40);
        $alt = CoreMail::greeting($name, false) . "\n\n"
             . self::plainMessage($message) . "\n\n"
             . ($attachment !== null ? "$sentence ($fileName)\n\n" : '')
             . "$rule\n\n"
             . "Need further assistance?\n"
             . "Sign in to your DCW account and write to DCW Support:\n$supportUrl\n\n"
             . "$rule\n"
             . "This message was sent to you by the DCW team via DCW Engage.\n"
             . ($unsubscribeUrl !== null
                 ? "\nTo unsubscribe from similar announcements, visit:\n$unsubscribeUrl\n"
                   . "Account-related emails, such as sign-in codes, will continue to be sent.\n"
                 : '');

        return [$subject, $html, $alt, $fileName];
    }

    /**
     * What the member will see, for the Preview button: ['html' => the whole email as it is sent,
     * 'file' => the attachment's file name or '']. Nothing is sent and no file is read.
     */
    public static function preview($name, $subject, $message, ?array $attachment = null, ?string $unsubscribeUrl = null): array {
        [, $html, , $fileName] = self::build($name, $subject, $message, $attachment, $unsubscribeUrl);
        return ['html' => CoreMail::template($html, 'A message from the DCW team'), 'file' => $fileName];
    }

    /**
     * ($email, $name, $subject, $message, $attachment = null)
     *   $subject, $message  typed by the reviewer; escaped here (the subject is never HTML-escaped, but control
     *                       characters are removed so it cannot carry extra headers)
     *   $attachment         null, or [
     *                         'path'      => temp file,
     *                         'doc_type'  => key from documentTypes() (unknown keys fall back to "Document"),
     *                         'doc_other' => text typed when doc_type is "other" (optional),
     *                         'type'      => MIME type (optional, default application/pdf)
     *                       ]
     *   $unsubscribeUrl     null, or the member's link from BulkUnsubscribe::url() (bulk announcements only)
     */
    public static function send($email, $name, $subject, $message, ?array $attachment = null, ?string $unsubscribeUrl = null) {
        return CoreMail::send(self::outgoing($email, $name, $subject, $message, $attachment, $unsubscribeUrl));
    }

    /**
     * Everything send() hands to CoreMail::send(), without sending it: recipient, subject, html, plain text and
     * the attachment (with its final file name). send() is exactly CoreMail::send(outgoing(...)), so a test can
     * read the file name the member will receive here and compare it with what the audit log records.
     */
    public static function outgoing($email, $name, $subject, $message, ?array $attachment = null, ?string $unsubscribeUrl = null): array {
        [$subject, $html, $alt, $fileName] = self::build($name, $subject, $message, $attachment, $unsubscribeUrl);

        $opts = [
            'to'         => $email,
            'to_name'    => (string) $name,
            'header_sub' => 'A message from the DCW team',
            'subject'    => $subject,
            'html'       => $html,
            'alt'        => $alt,
            'dev_result' => false,   // dev mode sends nothing, so the reviewer is told it was not sent
            'dev_log'    => "Member message to $email: $subject" . ($attachment !== null ? " (with $fileName)" : ''),
        ];
        if ($unsubscribeUrl !== null) {
            // Mail apps show their own "Unsubscribe" button from these; the POST header makes it one click (RFC 8058).
            $opts['headers'] = [
                'List-Unsubscribe'      => '<' . $unsubscribeUrl . '>',
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
                'Precedence'            => 'bulk',
            ];
        }
        if ($attachment !== null) {
            $opts['attachments'] = [[
                'path' => (string) $attachment['path'],
                'name' => $fileName,
                'type' => (string) ($attachment['type'] ?? 'application/pdf'),
            ]];
        }
        return $opts;
    }

    /** Hidden first line of the message, shown as the inbox preview. */
    private static function preheaderHtml(string $preheader): string {
        return "<div style='display:none; max-height:0; overflow:hidden; opacity:0; font-size:1px; line-height:1px;'>"
             . CoreMail::e($preheader) . '</div>';
    }

    // ---- Message formatting ---------------------------------------------------------------------------------

    /**
     * The typed message as email HTML (inline styles only). Supported: **bold**, *italic*, bullet lines
     * ("- item" or "* item"), numbered lines ("1. item") and [text](https://example.org) or [text](mailto:a@b.org)
     * links. A blank line starts a new paragraph; a single line break stays a line break.
     *
     * Safe by construction: the text is escaped first, and only then are marks turned into a fixed set of tags,
     * so no typed HTML survives. A link whose address is not https: or mailto: is left as the text typed.
     * Marks that are not closed (one lone "**", a "*" used as a multiplication sign) stay as typed.
     */
    public static function renderMessage($message): string {
        $blocks = self::blocks((string) $message);
        $html = '';
        $last = count($blocks) - 1;
        foreach ($blocks as $i => [$type, $items, $start]) {
            $gap = $i === $last ? '0' : '14px';
            if ($type === 'p') {
                $html .= "<p style='margin:0 0 $gap 0;'>" . implode('<br>', array_map(fn($t) => self::inline($t, true), $items)) . '</p>';
                continue;
            }
            $tag = $type; // 'ul' or 'ol'
            $startAttr = ($tag === 'ol' && $start > 1) ? " start='" . (int) $start . "'" : '';
            $html .= "<$tag$startAttr style='margin:0 0 $gap 0; padding-left:24px;'>";
            foreach ($items as $t) {
                $html .= "<li style='margin:0 0 6px 0;'>" . self::inline($t, true) . '</li>';
            }
            $html .= "</$tag>";
        }
        return $html;
    }

    /**
     * The same message as plain text, for the text part of the email: marks removed, a link shown as
     * "text (address)", bullets as "- ", numbers kept.
     */
    public static function plainMessage($message): string {
        $out = [];
        foreach (self::blocks((string) $message) as [$type, $items, $start]) {
            $lines = [];
            foreach ($items as $n => $t) {
                $text = self::inline($t, false);
                $lines[] = $type === 'ul' ? "- $text" : ($type === 'ol' ? ($start + $n) . ". $text" : $text);
            }
            $out[] = implode("\n", $lines);
        }
        return implode("\n\n", $out);
    }

    /**
     * Splits the message into blocks: ['p'|'ul'|'ol', [line, ...], first number (for 'ol')].
     * Control characters other than line breaks are dropped.
     */
    private static function blocks(string $message): array {
        $message = (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', str_replace(["\r\n", "\r"], "\n", $message));
        $blocks = [];
        $cur = null;   // [type, items, start]
        foreach (explode("\n", trim($message)) as $line) {
            if (trim($line) === '') {
                if ($cur) { $blocks[] = $cur; $cur = null; }
                continue;
            }
            if (preg_match('/^ {0,3}[-*•]\s+(\S.*)$/u', $line, $m)) {
                $type = 'ul'; $text = $m[1]; $num = 0;
            } elseif (preg_match('/^ {0,3}(\d{1,3})[.)]\s+(\S.*)$/u', $line, $m)) {
                $type = 'ol'; $text = $m[2]; $num = (int) $m[1];
            } else {
                $type = 'p'; $text = trim($line); $num = 0;
            }
            if ($cur && $cur[0] !== $type) { $blocks[] = $cur; $cur = null; }
            if (!$cur) $cur = [$type, [], $num];
            $cur[1][] = $text;
        }
        if ($cur) $blocks[] = $cur;
        return $blocks;
    }

    /**
     * One line with its marks applied. $html: escape, then produce tags; otherwise produce plain text.
     * Links are set aside first so their addresses are never touched by the bold and italic rules.
     */
    private static function inline(string $text, bool $html): string {
        if ($html) $text = CoreMail::e($text);
        $kept = [];
        $text = (string) preg_replace_callback(
            '/\[([^\[\]]+?)\]\(((?:https:\/\/|mailto:)[^\s()<>\[\]]+)\)/u',
            function ($m) use (&$kept, $html) {
                $label = trim($m[1]);
                $url   = $m[2];
                // A mailto: address needs an "@"; an https: address needs something after the slashes.
                if ($label === '' || (strpos($url, 'mailto:') === 0 && strpos($url, '@') === false)
                    || $url === 'https://') {
                    return $m[0];
                }
                $label = self::marks($label, $html);
                $kept[] = $html
                    ? "<a href='" . $url . "' style='color:" . self::BRAND . "; text-decoration:underline;'>" . $label . '</a>'
                    : $label . ' (' . preg_replace('/^mailto:/', '', $url) . ')';
                return "\x01" . (count($kept) - 1) . "\x02";
            },
            $text
        );
        $text = self::marks($text, $html);
        return (string) preg_replace_callback('/\x01(\d+)\x02/', fn($m) => $kept[(int) $m[1]], $text);
    }

    /** **bold** and *italic* only when the marks are closed and touch the words inside. */
    private static function marks(string $text, bool $html): string {
        $text = (string) preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*/us', $html ? '<strong>$1</strong>' : '$1', $text);
        return (string) preg_replace('/(?<![\w*])\*(?=[^\s*])(.+?)(?<=[^\s*])\*(?![\w*])/us', $html ? '<em>$1</em>' : '$1', $text);
    }

    // ---- Helpers --------------------------------------------------------------------------------------------

    /** Document name for the file name and the row: from the dropdown, or typed text for "other". */
    private static function documentLabel(array $attachment): string {
        $types = self::documentTypes();
        $key   = (string) ($attachment['doc_type'] ?? '');
        if ($key === 'other') {
            $typed = self::cleanPart((string) ($attachment['doc_other'] ?? ''));
            return $typed !== '' ? $typed : 'Document';
        }
        return $types[$key] ?? 'Document';
    }

    /** Presets are lower-cased in the sentence ("support letter"); typed text is left as typed. */
    private static function sentenceLabel(array $attachment, string $label): string {
        $isPreset = isset(self::documentTypes()[(string) ($attachment['doc_type'] ?? '')])
                    && ($attachment['doc_type'] ?? '') !== 'other';
        return $isPreset ? mb_strtolower($label) : $label;
    }

    /** "<Member name> - <Document name>.pdf", cleaned, at most 80 characters. */
    private static function fileName(string $memberName, string $label): string {
        $label  = preg_replace('/\.pdf$/iu', '', self::cleanPart($label));
        $label  = $label !== '' ? $label : 'Document';
        $member = self::cleanPart(CoreMail::cleanName($memberName));   // drops a typed age, as the greeting does

        $max = 80 - 4;   // room for ".pdf"
        if ($member === '') {
            $base = mb_substr($label, 0, $max);
        } else {
            $room = $max - mb_strlen(' - ' . $label);
            if ($room < 8) {                        // very long document name: keep a short member name
                $room  = 8;
                $label = mb_substr($label, 0, $max - 3 - $room);
            }
            $base = rtrim(mb_substr($member, 0, $room)) . ' - ' . $label;
        }
        return trim($base) . '.pdf';
    }

    /** Remove characters that break file names or headers; keep accents and non-Latin letters. */
    private static function cleanPart(string $s): string {
        $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s);
        $s = preg_replace('#[\\\\/:*?"<>|\']+#u', '', $s);
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    /** First line of the message, shortened, for the inbox preview. */
    private static function preheader(string $message): string {
        $first = trim((string) preg_replace('/\s+/u', ' ', $message));
        return mb_strlen($first) > 110 ? rtrim(mb_substr($first, 0, 110)) . '…' : $first;
    }
}
