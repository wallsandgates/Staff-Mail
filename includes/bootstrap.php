<?php

declare(strict_types=1);

$configPath = dirname(__DIR__) . '/config.php';
if (!is_file($configPath)) {
    http_response_code(500);
    exit('Missing config.php. Copy config.sample.php to config.php and edit it.');
}

$CONFIG = require $configPath;

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

require __DIR__ . '/db.php';
require __DIR__ . '/auth.php';
require __DIR__ . '/wire.php';
require __DIR__ . '/attachments.php';
require __DIR__ . '/signature.php';
require __DIR__ . '/mailbox.php';

function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function config(string $key, $default = null)
{
    global $CONFIG;
    return $CONFIG[$key] ?? $default;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

function csrf_check(): void
{
    $sent = (string) ($_POST['csrf'] ?? '');
    $known = (string) ($_SESSION['csrf'] ?? '');
    if ($known === '' || !hash_equals($known, $sent)) {
        http_response_code(400);
        exit('This form expired. Go back and try again.');
    }
}

function flash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function take_flash(): ?array
{
    if (empty($_SESSION['flash'])) {
        return null;
    }
    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $flash;
}

function redirect(string $path): void
{
    header('Location: ' . $path);
    exit;
}

function require_login(): array
{
    $user = current_user();
    if (!$user) {
        redirect('login.php');
    }
    return $user;
}

function initials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $letters = '';
    foreach (array_slice($parts, 0, 2) as $part) {
        $letters .= strtoupper(substr($part, 0, 1));
    }
    return $letters !== '' ? $letters : 'U';
}

function format_bytes(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    if ($bytes < 1024 * 1024) {
        return round($bytes / 1024, 1) . ' KB';
    }
    return round($bytes / (1024 * 1024), 1) . ' MB';
}

function format_mail_date(string $value): string
{
    $time = strtotime($value);
    if ($time === false) {
        return '';
    }
    if (date('Y-m-d', $time) === date('Y-m-d')) {
        return date('g:i A', $time);
    }
    return date('M j', $time);
}

try {
    db_boot();
} catch (Throwable $bootError) {
    http_response_code(503);
    $detail = $bootError->getMessage();
    if ($bootError instanceof PDOException) {
        $detail = db_mysql_connection_hint($bootError, (string) config('mysql')['host'] ?? 'localhost');
    }
    header('Content-Type: text/html; charset=utf-8');
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Setup required</title>
  <style>
    body { font-family: system-ui, sans-serif; max-width: 560px; margin: 48px auto; padding: 0 16px; color: #1e293b; line-height: 1.5; }
    h1 { font-size: 1.35rem; margin: 0 0 12px; }
    .box { background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px; padding: 14px 16px; margin: 16px 0; color: #991b1b; }
    ol { padding-left: 1.25rem; }
    code { background: #f1f5f9; padding: 2px 6px; border-radius: 4px; font-size: 0.9em; }
  </style>
</head>
<body>
  <h1>Mail app is not configured yet</h1>
  <div class="box"><?= htmlspecialchars($detail, ENT_QUOTES, 'UTF-8') ?></div>
  <p>On shared hosting, edit <code>config.php</code> on the server:</p>
  <ol>
    <li>Create a MySQL database and user in cPanel, then set <code>mysql.name</code>, <code>mysql.user</code>, and <code>mysql.pass</code>.</li>
    <li>If connection fails with “No such file or directory”, set <code>mysql.host</code> to <code>127.0.0.1</code>.</li>
    <li>Or set <code>db_driver</code> to <code>sqlite</code> and make the <code>data/</code> folder writable (chmod 775).</li>
    <li>See <code>INSTALL.txt</code> in the upload folder.</li>
  </ol>
</body>
</html>
    <?php
    exit;
}
