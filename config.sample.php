<?php
/**
 * Copy this file to config.php on the server and edit the values below.
 */
return [
    'company_name' => 'Walls and Gates',
    'admin_email' => 'admin@yourdomain.com',
    'admin_name' => 'Office Admin',

    'demo_mode' => false,
    'demo_password' => 'password',

    // Use "sqlite" for a quick test (data/ must be writable). Use "mysql" on cPanel.
    'db_driver' => 'sqlite',
    'sqlite_path' => __DIR__ . '/data/office-mail.sqlite',
    'mysql' => [
        'host' => '127.0.0.1',
        'name' => 'your_cpanel_db_name',
        'user' => 'your_cpanel_db_user',
        'pass' => 'your_cpanel_db_password',
        'port' => 3306,
    ],

    'imap_host' => 'localhost',
    'imap_port' => 993,
    'imap_secure' => true,

    'smtp_enabled' => true,
    'smtp_host' => 'mail.yourdomain.com',
    'smtp_port' => 465,
    'smtp_secure' => 'ssl',
    'smtp_auth' => true,
    'smtp_user' => '',
    'smtp_pass' => '',
    // Envelope-only override; visible From is always the signed-in user.
    'smtp_from_email' => '',
    'smtp_from_name' => '',

    'allow_bad_cert' => true,

    'attachment_max_files' => 5,
    'attachment_max_mb' => 10,
    'attachment_max_bytes' => 10 * 1024 * 1024,

    // Signature image upload limit (text + image supported).
    'signature_max_bytes' => 2 * 1024 * 1024,
];
