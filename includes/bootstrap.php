<?php

declare(strict_types=1);

$configPath = dirname(__DIR__) . '/config.php';
if (!is_file($configPath)) {
    http_response_code(500);
    exit('Missing config.php. Upload config.php next to index.php and edit it.');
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
foreach (['mime.php', 'attachments.php', 'signature.php', 'mailbox.php'] as $includeFile) {
    $includePath = __DIR__ . '/' . $includeFile;
    if (!is_file($includePath)) {
        http_response_code(500);
        exit('Missing includes/' . $includeFile . '. Upload the full staffmail folder (not only mail.php).');
    }
    require $includePath;
}
if (!function_exists('mail_page_size')) {
    function mail_page_size(): int
    {
        return 50;
    }
}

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

function initials(?string $name): string
{
    $parts = preg_split('/\s+/', trim((string) $name)) ?: [];
    $letters = '';
    foreach (array_slice($parts, 0, 2) as $part) {
        $letters .= strtoupper(substr($part, 0, 1));
    }
    return $letters !== '' ? $letters : 'U';
}


/** Converts php.ini sizes such as "8M" to bytes. */
function ini_bytes(string $key): int
{
    $value = trim((string) ini_get($key));
    if ($value === '' || $value === '0' || $value === '-1') {
        return PHP_INT_MAX;
    }
    $number = (int) $value;
    switch (strtolower(substr($value, -1))) {
        case 'g': return $number * 1073741824;
        case 'm': return $number * 1048576;
        case 'k': return $number * 1024;
    }
    return $number;
}

/** Attachment limits: per file (server upload limit) and per message (20 MB, or less if the server allows less). */
function upload_limits(): array
{
    $file = ini_bytes('upload_max_filesize');
    $post = ini_bytes('post_max_size');
    $total = min(20 * 1048576, $post === PHP_INT_MAX ? PHP_INT_MAX : max(0, $post - 262144));
    return ['file' => min($file, $total), 'total' => $total, 'count' => max(1, (int) ini_get('max_file_uploads') ?: 20)];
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

db_boot();
