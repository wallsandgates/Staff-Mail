<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

$user = require_login();
$messageId = trim((string) ($_GET['message'] ?? $_GET['id'] ?? ''));
$index = (int) ($_GET['i'] ?? $_GET['n'] ?? -1);
$folder = (string) ($_GET['folder'] ?? 'inbox');
$sourceFolder = normalize_mail_source($_GET['source'] ?? null);

if (!in_array($folder, ['inbox', 'starred', 'sent', 'drafts', 'trash'], true)) {
    $folder = 'inbox';
}

if ($messageId === '' || $index < 0) {
    http_response_code(400);
    exit('Invalid attachment link.');
}

// Do not mark the message Seen just for downloading a file.
$message = get_message($user, $folder, (string) $messageId, false, $sourceFolder);
if (!$message) {
    http_response_code(404);
    exit('Message not found.');
}

$attachments = $message['attachments'] ?? [];
if (!isset($attachments[$index]) || !is_array($attachments[$index])) {
    http_response_code(404);
    exit('Attachment not found.');
}

$item = $attachments[$index];
$name = (string) ($item['name'] ?? 'attachment');
$mime = (string) ($item['mime'] ?? $item['type'] ?? 'application/octet-stream');
$content = null;

$storage = str_replace('\\', '/', (string) ($item['storage'] ?? ''));
$storage = ltrim($storage, '/');
if ($storage !== '' && !str_contains($storage, '..')) {
    $base = realpath(attachment_storage_dir());
    $path = realpath(attachment_storage_dir() . '/' . $storage);
    if ($base !== false && $path !== false && str_starts_with($path, $base . DIRECTORY_SEPARATOR) && is_file($path)) {
        $bytes = file_get_contents($path);
        if ($bytes !== false && $bytes !== '') {
            $content = $bytes;
        }
    }
}

if ($content === null) {
    $rawMime = trim((string) ($message['raw_mime'] ?? ''));
    if ($rawMime === '' && !config('demo_mode')) {
        try {
            $rawMime = with_imap($user, $folder, static function (ImapClient $client, string $mailbox) use ($messageId): string {
                $client->select($mailbox);
                return (string) $client->fetchBody($messageId);
            }, $sourceFolder);
        } catch (Throwable $ignore) {
            $rawMime = '';
        }
    }
    if ($rawMime !== '') {
        $parsed = function_exists('mime_parse') ? mime_parse($rawMime) : parse_rfc822_message($rawMime);
        $files = [];
        if (isset($parsed['attachments']) && is_array($parsed['attachments'])) {
            foreach ($parsed['attachments'] as $file) {
                if (!is_array($file)) {
                    continue;
                }
                // mime_parse uses type/data; parse_rfc822 uses mime/content.
                $cid = (string) ($file['cid'] ?? '');
                $type = (string) ($file['type'] ?? $file['mime'] ?? '');
                if ($cid !== '' && !empty($parsed['inline'][$cid]) && str_starts_with($type, 'image/')) {
                    continue;
                }
                $files[] = $file;
            }
        }
        if (isset($files[$index]) && is_array($files[$index])) {
            $file = $files[$index];
            $bytes = (string) ($file['content'] ?? $file['data'] ?? '');
            if ($bytes !== '') {
                $content = $bytes;
                $name = (string) ($file['name'] ?? $name);
                $mime = (string) ($file['mime'] ?? $file['type'] ?? $mime);
            }
        }
    }
}

if ($content === null || $content === '') {
    http_response_code(404);
    exit('File missing.');
}

$safeName = str_replace(['"', "\r", "\n"], '', $name);
header('Content-Type: ' . ($mime !== '' ? $mime : 'application/octet-stream'));
header('Content-Disposition: attachment; filename="' . $safeName . '"');
header('Content-Length: ' . (string) strlen($content));
header('X-Content-Type-Options: nosniff');
echo $content;
exit;
