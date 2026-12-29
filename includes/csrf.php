<?php
/** CSRF Protection */

class CSRF {
    /** Generate a new token and store in session. */
    public static function generate() {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    /** Validate a token provided in a request against the session token. */
    public static function validate($token) {
        if (empty($_SESSION['csrf_token']) || empty($token)) {
            return false;
        }
        return hash_equals($_SESSION['csrf_token'], $token);
    }

    /** Helper to output a hidden input field for forms. */
    public static function getInputField() {
        $token = self::generate();
        return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '">';
    }

    /** Single-use submit tokens. */

    public static function issueSubmitToken() {
        $id = bin2hex(random_bytes(16));
        return $id . '.' . self::signSubmitId($id);
    }

    private static function signSubmitId($id) {
        if (empty($_SESSION['submit_key'])) $_SESSION['submit_key'] = bin2hex(random_bytes(32));
        return hash_hmac('sha256', $id, $_SESSION['submit_key']);
    }

    /** Returns true exactly once per issued token. */
    public static function consumeSubmitToken($token) {
        if (!is_string($token) || substr_count($token, '.') !== 1) return false;
        [$id, $sig] = explode('.', $token);
        if (!hash_equals(self::signSubmitId($id), $sig)) return false;
        if (isset($_SESSION['used_submit_tokens'][$id])) return false;
        $_SESSION['used_submit_tokens'][$id] = true;
        return true;
    }

    /** Hidden input carrying a fresh single-use token. */
    public static function getSubmitField() {
        $token = self::issueSubmitToken();
        return '<input type="hidden" name="submit_token" value="'
            . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '">';
    }
}
