<?php
/** Content-Security-Policy. */
class Csp {
    public const MODES = ['report-only', 'enforce', 'off'];
    public const DEFAULT_MODE = 'report-only';
    public const REPORT_PATH = '/csp-report';

    private static ?string $nonce = null;

    /** The nonce for this response. Made on first use and the same for the rest of the request. */
    public static function nonce(): string {
        if (self::$nonce === null) {
            self::$nonce = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
        }
        return self::$nonce;
    }

    /** The policy text for a nonce. Pure, so a test can check it. */
    public static function policy(string $nonce, ?string $reportUri = self::REPORT_PATH, bool $inlineStyles = false): string {
        // A nonce in style-src makes browsers ignore 'unsafe-inline', so it is one or the other.
        $style = $inlineStyles ? "'unsafe-inline'" : "'nonce-$nonce'";
        $parts = [
            "default-src 'self'",
            "script-src 'self' 'nonce-$nonce'",
            "style-src 'self' $style https://fonts.googleapis.com",
            "img-src 'self' data: https:",
            "font-src 'self' https://fonts.gstatic.com data:",
            "connect-src 'self'",
            "frame-ancestors 'self'",
            "base-uri 'self'",
            "form-action 'self'",
            "object-src 'none'",
        ];
        if ($reportUri !== null && $reportUri !== '') {
            $parts[] = 'report-uri ' . $reportUri;
        }
        return implode('; ', $parts);
    }

    /** 'report-only', 'enforce' or 'off'. Anything else, or no config, is the default (report-only). */
    public static function mode(?string $configured = null): string {
        if ($configured === null) {
            $file = __DIR__ . '/config.php';
            if (is_file($file)) {
                $config = require $file;
                $configured = is_array($config) ? ($config['security']['csp_mode'] ?? null) : null;
            }
        }
        $configured = is_string($configured) ? strtolower(trim($configured)) : '';
        return in_array($configured, self::MODES, true) ? $configured : self::DEFAULT_MODE;
    }

    /** The header name for a mode, or null when there is none. */
    public static function headerName(string $mode): ?string {
        if ($mode === 'enforce')     return 'Content-Security-Policy';
        if ($mode === 'report-only') return 'Content-Security-Policy-Report-Only';
        return null;
    }

    private static bool $inlineStyles = false;

    /** For the few responses that show inline-styled HTML. Call before any output; replaces the header already set. */
    public static function allowInlineStyles(): void {
        self::$inlineStyles = true;
        self::send();
    }

    /** Sends the header for this response. Does nothing for the command line, after output has started, or when off. */
    public static function send(): void {
        if (PHP_SAPI === 'cli' || headers_sent()) return;
        $name = self::headerName(self::mode());
        if ($name === null) return;
        header($name . ': ' . self::policy(self::nonce(), self::REPORT_PATH, self::$inlineStyles));
    }

    /** One short, safe log line for a violation report, or null when the report is unusable. */
    public static function summarizeReport($data): ?string {
        if (!is_array($data)) return null;
        $r = null;
        if (isset($data['csp-report']) && is_array($data['csp-report'])) {
            $r = $data['csp-report'];
        } elseif (isset($data[0]) && is_array($data[0])) {
            $body = $data[0]['body'] ?? null;
            if (is_array($body)) $r = $body;
        } elseif (isset($data['body']) && is_array($data['body'])) {
            $r = $data['body'];
        }
        if ($r === null) return null;

        $pick = static fn(array $keys) => (function () use ($r, $keys) {
            foreach ($keys as $k) if (isset($r[$k]) && is_scalar($r[$k])) return (string) $r[$k];
            return '';
        })();

        $directive = $pick(['effective-directive', 'effectiveDirective', 'violated-directive', 'violatedDirective']);
        if ($directive === '') return null;
        $blocked = $pick(['blocked-uri', 'blockedURL', 'blockedUri']);
        $doc     = $pick(['document-uri', 'documentURL', 'documentUri']);
        $source  = $pick(['source-file', 'sourceFile']);
        $line    = $pick(['line-number', 'lineNumber']);

        $clean = static function (string $s, int $max): string {
            $s = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s) ?? '';
            return mb_substr(trim($s), 0, $max);
        };
        $url = static function (string $u) use ($clean): string {
            if ($u === '' || in_array($u, ['inline', 'eval', 'data', 'blob', 'self', 'about'], true)) return $clean($u, 20);
            $u = preg_replace('/[?#].*$/', '', $u) ?? '';
            return $clean($u, 160);
        };

        $out = 'CSP violation: ' . $clean($directive, 40) . ' blocked=' . $url($blocked) . ' page=' . $url($doc);
        if ($source !== '') $out .= ' source=' . $url($source) . ($line !== '' ? ':' . $clean($line, 8) : '');
        return $out;
    }
}
