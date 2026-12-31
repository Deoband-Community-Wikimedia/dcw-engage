<?php
// includes/mail/MemberMessageMail.php

require_once __DIR__ . '/CoreMail.php';
require_once __DIR__ . '/../wikitext.php';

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

    /** The attachment's final file name, exactly as the member receives it ("<Member name> - <Document>.pdf"). */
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

    /** What the member will see, for the Preview button. */
    public static function preview($name, $subject, $message, ?array $attachment = null, ?string $unsubscribeUrl = null): array {
        [, $html, , $fileName] = self::build($name, $subject, $message, $attachment, $unsubscribeUrl);
        return ['html' => CoreMail::template($html, 'A message from the DCW team'), 'file' => $fileName];
    }

    /** $subject, $message  typed by the reviewer. */
    public static function send($email, $name, $subject, $message, ?array $attachment = null, ?string $unsubscribeUrl = null) {
        return CoreMail::send(self::outgoing($email, $name, $subject, $message, $attachment, $unsubscribeUrl));
    }

    /** Everything send hands to CoreMail::send, without sending it. */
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

    // ---- Message formatting: the same wikitext as the forms (includes/wikitext.php) -------------------------

    /** The typed message as email HTML (inline styles only). */
    public static function renderMessage($message): string {
        $blocks = self::blocks((string) $message);
        $html = '';
        $last = count($blocks) - 1;
        foreach ($blocks as $i => [$type, $items]) {
            $gap = $i === $last ? '0' : '14px';
            if ($type === 'p') {
                $html .= "<p style='margin:0 0 $gap 0;'>" . implode('<br>', array_map([self::class, 'inline'], $items)) . '</p>';
            } elseif ($type === 'h') {
                [$level, $text] = $items[0];
                $html .= "<p style='margin:0 0 $gap 0; font-weight:bold; font-size:" . ($level === 2 ? '20px' : '17px') . ";'>" . self::inline($text) . '</p>';
            } elseif ($type === 'indent') {
                foreach ($items as $n => [$level, $text]) {
                    $html .= "<p style='margin:0 0 " . ($n === count($items) - 1 ? $gap : '0') . ' ' . ($level * MiniWikiText::INDENT_STEP_PX) . "px;'>" . self::inline($text) . '</p>';
                }
            } else {   // 'ul' or 'ol'
                $html .= "<$type style='margin:0 0 $gap 0; padding-left:24px;'>";
                foreach ($items as $t) $html .= "<li style='margin:0 0 6px 0;'>" . self::inline($t) . '</li>';
                $html .= "</$type>";
            }
        }
        return $html;
    }

    /** The same message as plain text, for the text part of the email. */
    public static function plainMessage($message): string {
        // Links keep their address; MiniWikiText::stripToPlainText() alone would drop it.
        $plain = fn($t) => MiniWikiText::stripToPlainText(preg_replace_callback('~\[((?:https?://|mailto:)[^\s\]]+)\s+([^\]]+)\]~',
            fn($m) => $m[2] . ' (' . preg_replace('/^mailto:/', '', $m[1]) . ')', $t));
        $out = [];
        foreach (self::blocks((string) $message) as [$type, $items]) {
            $lines = [];
            foreach ($items as $n => $item) {
                if ($type === 'h') $lines[] = $plain($item[1]);
                elseif ($type === 'indent') $lines[] = str_repeat('    ', $item[0]) . $plain($item[1]);
                elseif ($type === 'ul') $lines[] = '- ' . $plain($item);
                elseif ($type === 'ol') $lines[] = ($n + 1) . '. ' . $plain($item);
                else $lines[] = $plain($item);
            }
            $out[] = implode("\n", $lines);
        }
        return implode("\n\n", $out);
    }

    /** Splits the message into blocks: ['p'|'ul'|'ol'|'h'|'indent', [line, ...]]. */
    private static function blocks(string $message): array {
        $message = (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/u', '', str_replace(["\r\n", "\r"], "\n", $message));
        $blocks = [];
        $cur = null;   // [type, items]
        foreach (explode("\n", trim($message)) as $line) {
            if (trim($line) === '') {
                if ($cur) { $blocks[] = $cur; $cur = null; }
                continue;
            }
            if (preg_match('/^([*#])\s*(.*)$/u', $line, $m)) {
                $type = $m[1] === '*' ? 'ul' : 'ol'; $item = $m[2];
            } elseif (preg_match('/^(={2,3})\s+(.*?)\s+\1\s*$/u', $line, $m)) {
                $type = 'h'; $item = [strlen($m[1]), $m[2]];
            } elseif (preg_match('/^(:+)\s*(.*)$/u', $line, $m)) {
                $type = 'indent'; $item = [min(strlen($m[1]), MiniWikiText::MAX_INDENT_LEVEL), $m[2]];
            } else {
                $type = 'p'; $item = trim($line);
            }
            if ($cur && ($cur[0] !== $type || $type === 'h')) { $blocks[] = $cur; $cur = null; }
            if (!$cur) $cur = [$type, []];
            $cur[1][] = $item;
        }
        if ($cur) $blocks[] = $cur;
        return $blocks;
    }

    /** One line's bold, italic and links, styled for email. */
    private static function inline(string $text): string {
        $escaped = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        // Email links may also be mailto:, which forms have no use for.
        $mail = [];
        $escaped = (string) preg_replace_callback('~\[(mailto:[^\s\]@]+@[^\s\]]+)\s+([^\]]+)\]~', function ($m) use (&$mail) {
            $mail[] = '<a href="' . $m[1] . '">' . MiniWikiText::inline($m[2]) . '</a>';
            return "\x01" . (count($mail) - 1) . "\x02";
        }, $escaped);
        $html = (string) preg_replace_callback('/\x01(\d+)\x02/', fn($m) => $mail[(int) $m[1]] ?? '', MiniWikiText::inline($escaped));
        return str_replace('<a href="', '<a style="color:' . self::BRAND . '; text-decoration:underline;" href="', $html);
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
