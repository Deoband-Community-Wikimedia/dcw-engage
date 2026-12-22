<?php
/**
 * DCW Engage - Configuration Template
 *
 * Duplicate this file to `includes/config.php` and update the values.
 * NEVER COMMIT `config.php` TO VERSION CONTROL.
 */

return [
    'app' => [
        'name' => 'DCW Engage',
        'url'  => 'http://localhost:8000', // Update for production. The contest sign-in callback is built from this.
        'env'  => 'development', // 'development' or 'production'
        'debug' => false,
        'log_file' => '',
    ],
    'db' => [
        'host'     => '127.0.0.1',
        'name'     => 'dcw_engage',
        'user'     => 'root',
        'password' => '',
        'charset'  => 'utf8mb4'
    ],
    'mail' => [
        'host' => 'smtp.example.com',
        'user' => 'no-reply@dcwwiki.org',
        'pass' => 'your_password',
        'port' => 587,
        'src_reply_to' => 'scholarships@dcwwiki.org',
        'src_name'     => 'DCW Scholarship Review Committee',
    ],
    'security' => [
        'magic_link_expiry_draft' => '+7 days',
        'magic_link_expiry_edit'  => '+2 hours',
        'invite_expiry'           => '+7 days',
        'email_verify_expiry'     => '+10 minutes',
        // REQUIRED, and left empty on purpose: a key published in this file would be shared by everyone who
        // copies it. It MUST be base64 of exactly 32 random bytes, or the first bank-detail save fails
        // (/admin/tech-diagnostics shows whether the key is usable).
        // Generate one with:  php -r "echo base64_encode(random_bytes(32)), PHP_EOL;"
        // Never reuse a key between environments and never commit the real one.
        'field_encryption_key'    => '',
        // Two-factor sign-in (an authenticator app) is required for owners and finance. It needs the key above and
        // migrations/2026_12_21_admin_2fa.sql; without either it simply does not run. Set this to false ONLY as an
        // emergency way out if two-factor itself is broken (for example, nobody can get past the code step):
        // it turns the code step and the set-up requirement off for everyone until you set it back to true.
        // Individual lost phones are fixed from the Team page ("Reset two-factor") or  php bin/reset_2fa.php.
        'two_factor_required'     => true,
        // Content-Security-Policy (includes/csp.php). 'report-only' blocks nothing: browsers send what WOULD be blocked
        // to /csp-report, which writes "CSP violation: ..." lines to app_errors.log. Read those for a while (a week of
        // normal use, every role), fix what shows up, then set 'enforce'. 'off' sends no header at all (an emergency
        // way out if enforcing ever breaks a page).
        'csp_mode'                => 'report-only',
        // New passwords are checked against Have I Been Pwned (only 5 characters of a hash are sent).
        'breached_password_check' => true,
        'otp_secret'              => 'replace-with-a-long-random-string',
        // Rate limits (admin login, /track, Member ID recovery) are counted per IP address. Leave this unset
        // unless the host puts every visitor behind a proxy or CDN, so REMOTE_ADDR is the proxy's address.
        // Then name the server variable that carries the real client IP, for example 'HTTP_CF_CONNECTING_IP'.
        // Set it ONLY if the host really sets that header: anyone can forge it otherwise.
        // 'trusted_ip_header'    => 'HTTP_CF_CONNECTING_IP',
        'feedback_retention_months' => 12
    ],

    'card' => [
       'signer_name'    => 'XYZ',
       'signer_title'   => 'Designation',
       'signature_file' => 'svg file path',
    ],

    'wikimedia_oauth' => [
        'client_id'     => '',
        'client_secret' => '',
        'redirect'      => '',
    ],

    'privacy' => [
        // Auto-reject applications awaiting the applicant for over 30 days, and scrub old drafts, discarded
        // and auto-rejected applications (includes/retention.php). Deletion is permanent: read
        // `php cron/scrub_pii.php --dry-run` before setting this to true.
        'retention_rules' => false,
    ],

    'whatsapp' => [
        'generic'       => '',   // DCW Generic Community
        'amu'           => '',   // Wiki Club AMU
        'jamia'         => '',   // Wiki Club Jamia
        'photographers' => '',   // DCW Photographers Club
    ]
];
