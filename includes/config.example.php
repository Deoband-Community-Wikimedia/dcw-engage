<?php
/** Copy to includes/config.php and fill in. Never commit config.php. */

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
        // REQUIRED, and left empty on purpose: generate with php -r "echo base64_encode(random_bytes(32));"
        'field_encryption_key'    => '',
        // Two-factor for owners and finance. Set false only as an emergency way out.
        'two_factor_required'     => true,
        // Content-Security-Policy (includes/csp.php).
        'csp_mode'                => 'report-only',
        // New passwords are checked against Have I Been Pwned (only 5 characters of a hash are sent).
        'breached_password_check' => true,
        'otp_secret'              => 'replace-with-a-long-random-string',
        // Behind a proxy only: the header carrying the real client IP (forgeable if the host does not set it).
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
        // Deletes permanently: run php cron/scrub_pii.php --dry-run before setting true.
        'retention_rules' => false,
    ],

    'whatsapp' => [
        'generic'       => '',   // DCW Generic Community
        'amu'           => '',   // Wiki Club AMU
        'jamia'         => '',   // Wiki Club Jamia
        'photographers' => '',   // DCW Photographers Club
    ]
];
