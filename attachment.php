<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

$user = require_login();
$messageId = (int) ($_GET['message'] ?? 0);
$index = (int) ($_GET['i'] ?? -1);
$folder = (string) ($_GET['folder'] ?? 'inbox');

if ($messageId <= 0 || $index < 0) {
    http_response_code(400);
    exit('Invalid attachment link.');
}

$message = get_message($user, $folder, (string) $messageId);
if (!$message) {
    http_response_code(404);
    exit('Message not found.');
}

$attachments = $message['attachments'] ?? [];
if (!isset($attachments[$index])) {
    http_response_code(404);
    exit('Attachment not found.');
}

$item = $attachments[$index];
$path = attachment_storage_dir() . '/' . ($item['storage'] ?? '');
if (!is_file($path)) {
    http_response_code(404);
    exit('File missing.');
}

$name = (string) ($item['name'] ?? 'attachment');
$mime = (string) ($item['mime'] ?? 'application/octet-stream');

header('Content-Type: ' . $mime);
header('Content-Disposition: attachment; filename="' . str_replace('"', '', $name) . '"');
header('Content-Length: ' . (string) filesize($path));
readfile($path);
exit;
