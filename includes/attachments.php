<?php

declare(strict_types=1);

function attachment_storage_dir(): string
{
    return dirname(__DIR__) . '/data/attachments';
}

function ensure_attachment_storage_dir(): void
{
    $dir = attachment_storage_dir();
    if (is_dir($dir)) {
        return;
    }
    if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not create the attachments folder. Make the data/ directory writable.');
    }
}

function ensure_attachments_schema(): void
{
    ensure_demo_message_column('attachments_json');
    ensure_demo_message_column('bcc_json');
}

function ensure_demo_message_column(string $column): void
{
    $driver = (string) config('db_driver', 'sqlite');
    if ($driver === 'mysql') {
        $stmt = db()->query("SHOW COLUMNS FROM demo_messages LIKE " . db()->quote($column));
        if (!$stmt->fetch()) {
            db()->exec('ALTER TABLE demo_messages ADD COLUMN `' . str_replace('`', '``', $column) . '` TEXT NULL');
        }
        return;
    }
    $cols = db()->query('PRAGMA table_info(demo_messages)')->fetchAll();
    foreach ($cols as $col) {
        if (($col['name'] ?? '') === $column) {
            return;
        }
    }
    db()->exec('ALTER TABLE demo_messages ADD COLUMN ' . $column . ' TEXT');
}

/**
 * @return list<array{name:string,mime:string,content:string,size:int}>
 */
function collect_uploaded_attachments(array $fileField): array
{
    if (empty($fileField['name']) || !is_array($fileField['name'])) {
        return [];
    }

    $maxFiles = (int) config('attachment_max_files', 5);
    $maxBytes = (int) config('attachment_max_bytes', 10 * 1024 * 1024);
    $blocked = ['php', 'phtml', 'phar', 'exe', 'sh', 'bat', 'cmd', 'js'];
    $attachments = [];

    foreach ($fileField['name'] as $index => $name) {
        if (count($attachments) >= $maxFiles) {
            throw new RuntimeException('You can attach up to ' . $maxFiles . ' files.');
        }
        $error = (int) ($fileField['error'][$index] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($error !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Could not upload one of the files.');
        }
        $tmp = (string) ($fileField['tmp_name'][$index] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            throw new RuntimeException('Invalid upload.');
        }
        $size = (int) ($fileField['size'][$index] ?? 0);
        if ($size <= 0 || $size > $maxBytes) {
            throw new RuntimeException('Each attachment must be under ' . round($maxBytes / 1024 / 1024) . ' MB.');
        }
        $name = sanitize_attachment_name((string) $name);
        if ($name === '') {
            throw new RuntimeException('Invalid file name.');
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext !== '' && in_array($ext, $blocked, true)) {
            throw new RuntimeException('That file type is not allowed.');
        }
        $mime = detect_upload_mime($tmp);
        $content = file_get_contents($tmp);
        if ($content === false) {
            throw new RuntimeException('Could not read uploaded file.');
        }
        $attachments[] = [
            'name' => $name,
            'mime' => $mime,
            'content' => $content,
            'size' => $size,
        ];
    }

    return $attachments;
}

function detect_upload_mime(string $path): string
{
    if (function_exists('mime_content_type')) {
        $mime = mime_content_type($path);
        if (is_string($mime) && $mime !== '') {
            return $mime;
        }
    }
    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($path);
        if (is_string($mime) && $mime !== '') {
            return $mime;
        }
    }
    return 'application/octet-stream';
}

function sanitize_attachment_name(string $name): string
{
    $name = basename(str_replace(["\0", '\\'], '', $name));
    $name = preg_replace('/[^\w.\- ()]/u', '_', $name) ?? '';
    return trim($name);
}

/**
 * @param list<array{name:string,mime:string,content:string,size:int}> $attachments
 * @return list<array{name:string,mime:string,size:int,storage:string}>
 */
function persist_attachments(string $batchId, array $attachments): array
{
    if (!$attachments) {
        return [];
    }
    $base = attachment_storage_dir() . '/' . $batchId;
    if (!is_dir($base) && !mkdir($base, 0775, true) && !is_dir($base)) {
        throw new RuntimeException('Could not store attachments.');
    }
    $stored = [];
    foreach ($attachments as $index => $file) {
        $safe = sanitize_attachment_name($file['name']);
        $storage = $batchId . '/' . ($index + 1) . '_' . $safe;
        $path = attachment_storage_dir() . '/' . $storage;
        if (file_put_contents($path, $file['content']) === false) {
            throw new RuntimeException('Could not save attachment.');
        }
        $item = [
            'name' => $safe,
            'mime' => $file['mime'],
            'size' => $file['size'],
            'storage' => $storage,
        ];
        if (!empty($file['cid'])) {
            $item['cid'] = trim((string) $file['cid'], " \t<>\"'");
        }
        $stored[] = $item;
    }
    return $stored;
}

/**
 * @param list<array{name:string,mime:string,storage:string}> $meta
 * @return list<array{name:string,mime:string,content:string}>
 */
function load_attachment_contents(array $meta): array
{
    $files = [];
    $base = realpath(attachment_storage_dir());
    if ($base === false) {
        return [];
    }
    foreach ($meta as $item) {
        $storage = str_replace('\\', '/', (string) ($item['storage'] ?? ''));
        $storage = ltrim($storage, '/');
        if ($storage === '' || str_contains($storage, '..')) {
            continue;
        }
        $path = realpath(attachment_storage_dir() . '/' . $storage);
        if ($path === false || !str_starts_with($path, $base . DIRECTORY_SEPARATOR) || !is_file($path)) {
            continue;
        }
        $content = file_get_contents($path);
        if ($content === false) {
            continue;
        }
        $files[] = [
            'name' => (string) $item['name'],
            'mime' => (string) ($item['mime'] ?? 'application/octet-stream'),
            'content' => $content,
        ];
    }
    return $files;
}

/**
 * Build a MIME message with plain + HTML bodies, optional inline CID image, and file attachments.
 *
 * @param list<string> $headers
 * @param list<array{name:string,mime:string,content:string}> $attachments
 * @param array{name:string,mime:string,content:string,cid:string}|null $inlineImage
 */
function build_mime_message(
    array $headers,
    string $plainBody,
    array $attachments = [],
    ?string $htmlBody = null,
    ?array $inlineImage = null
): string {
    $htmlBody = $htmlBody ?? plain_body_to_html($plainBody);
    $needsRelated = $inlineImage !== null;
    $needsMixed = $attachments !== [];

    $buildAlternative = static function (string $plain, string $html) : array {
        $alt = '----=_StaffMail_alt_' . bin2hex(random_bytes(6));
        return [
            'boundary' => $alt,
            'lines' => [
                '--' . $alt,
                'Content-Type: text/plain; charset=UTF-8',
                'Content-Transfer-Encoding: 8bit',
                '',
                $plain,
                '--' . $alt,
                'Content-Type: text/html; charset=UTF-8',
                'Content-Transfer-Encoding: 8bit',
                '',
                wrap_email_html($html),
                '--' . $alt . '--',
            ],
        ];
    };

    $buildRelated = static function (string $plain, string $html, array $inline) use ($buildAlternative): array {
        $related = '----=_StaffMail_rel_' . bin2hex(random_bytes(6));
        $alt = $buildAlternative($plain, $html);
        $lines = [
            '--' . $related,
            'Content-Type: multipart/alternative; boundary="' . $alt['boundary'] . '"',
            '',
        ];
        foreach ($alt['lines'] as $line) {
            $lines[] = $line;
        }
        $lines[] = '--' . $related;
        $lines[] = 'Content-Type: ' . $inline['mime'];
        $lines[] = 'Content-Transfer-Encoding: base64';
        $lines[] = 'Content-ID: <' . $inline['cid'] . '>';
        $lines[] = 'Content-Disposition: inline; filename="' . addcslashes($inline['name'], '"\\') . '"';
        $lines[] = '';
        $lines[] = chunk_split(base64_encode($inline['content']), 76, "\r\n");
        $lines[] = '--' . $related . '--';
        return ['boundary' => $related, 'lines' => $lines];
    };

    if (!$needsMixed && !$needsRelated) {
        $alt = $buildAlternative($plainBody, $htmlBody);
        $headers[] = 'MIME-Version: 1.0';
        $headers[] = 'Content-Type: multipart/alternative; boundary="' . $alt['boundary'] . '"';
        return implode("\r\n", array_merge([implode("\r\n", $headers), ''], $alt['lines']));
    }

    if (!$needsMixed && $needsRelated) {
        $related = $buildRelated($plainBody, $htmlBody, $inlineImage);
        $headers[] = 'MIME-Version: 1.0';
        $headers[] = 'Content-Type: multipart/related; boundary="' . $related['boundary'] . '"';
        return implode("\r\n", array_merge([implode("\r\n", $headers), ''], $related['lines']));
    }

    $mixed = '----=_StaffMail_mix_' . bin2hex(random_bytes(6));
    $headers[] = 'MIME-Version: 1.0';
    $headers[] = 'Content-Type: multipart/mixed; boundary="' . $mixed . '"';
    $lines = [implode("\r\n", $headers), ''];

    if ($needsRelated) {
        $related = $buildRelated($plainBody, $htmlBody, $inlineImage);
        $lines[] = '--' . $mixed;
        $lines[] = 'Content-Type: multipart/related; boundary="' . $related['boundary'] . '"';
        $lines[] = '';
        foreach ($related['lines'] as $line) {
            $lines[] = $line;
        }
    } else {
        $alt = $buildAlternative($plainBody, $htmlBody);
        $lines[] = '--' . $mixed;
        $lines[] = 'Content-Type: multipart/alternative; boundary="' . $alt['boundary'] . '"';
        $lines[] = '';
        foreach ($alt['lines'] as $line) {
            $lines[] = $line;
        }
    }

    foreach ($attachments as $file) {
        $encodedName = addcslashes($file['name'], '"\\');
        $lines[] = '--' . $mixed;
        $lines[] = 'Content-Type: ' . $file['mime'] . '; name="' . $encodedName . '"';
        $lines[] = 'Content-Disposition: attachment; filename="' . $encodedName . '"';
        $lines[] = 'Content-Transfer-Encoding: base64';
        $lines[] = '';
        $lines[] = chunk_split(base64_encode($file['content']), 76, "\r\n");
    }
    $lines[] = '--' . $mixed . '--';

    return implode("\r\n", $lines);
}

function wrap_email_html(string $innerHtml): string
{
    return '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body style="font-family:Segoe UI,Arial,sans-serif;font-size:15px;line-height:1.55;color:#2a2a32;">'
        . $innerHtml
        . '</body></html>';
}

function decode_message_attachments(array $row): array
{
    $raw = $row['attachments_json'] ?? '[]';
    if (!is_string($raw) || $raw === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

/**
 * Load selected attachments from a source message for forwarding.
 *
 * @param list<int|string> $indices
 * @return list<array{name:string,mime:string,content:string,size:int}>
 */
function collect_forward_attachments(array $sourceMessage, array $indices): array
{
    $all = $sourceMessage['attachments'] ?? [];
    if (!$all || !$indices) {
        return [];
    }

    $maxFiles = (int) config('attachment_max_files', 5);
    $maxBytes = (int) config('attachment_max_bytes', 10 * 1024 * 1024);
    $blocked = ['php', 'phtml', 'phar', 'exe', 'sh', 'bat', 'cmd', 'js'];
    $selected = [];
    $seen = [];

    foreach ($indices as $index) {
        $i = (int) $index;
        if ($i < 0 || !isset($all[$i]) || isset($seen[$i])) {
            continue;
        }
        $seen[$i] = true;
        if (count($selected) >= $maxFiles) {
            throw new RuntimeException('You can attach up to ' . $maxFiles . ' files.');
        }

        $meta = $all[$i];
        $loaded = load_attachment_contents([$meta]);
        if (!$loaded) {
            throw new RuntimeException('Could not load a forwarded attachment. It may have been removed.');
        }
        $file = $loaded[0];
        $name = sanitize_attachment_name((string) ($file['name'] ?? 'file'));
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext !== '' && in_array($ext, $blocked, true)) {
            throw new RuntimeException('That file type is not allowed.');
        }
        $size = strlen($file['content']);
        if ($size <= 0 || $size > $maxBytes) {
            throw new RuntimeException('Each attachment must be under ' . round($maxBytes / 1024 / 1024) . ' MB.');
        }

        $selected[] = [
            'name' => $name,
            'mime' => (string) ($file['mime'] ?? 'application/octet-stream'),
            'content' => $file['content'],
            'size' => $size,
        ];
    }

    return $selected;
}

/**
 * Merge forwarded + newly uploaded attachments, enforcing shared limits.
 *
 * @param list<array{name:string,mime:string,content:string,size:int}> $forwarded
 * @param list<array{name:string,mime:string,content:string,size:int}> $uploaded
 * @return list<array{name:string,mime:string,content:string,size:int}>
 */
function merge_message_attachments(array $forwarded, array $uploaded): array
{
    $maxFiles = (int) config('attachment_max_files', 5);
    $merged = array_values(array_merge($forwarded, $uploaded));
    if (count($merged) > $maxFiles) {
        throw new RuntimeException('You can attach up to ' . $maxFiles . ' files (including forwarded ones).');
    }
    return $merged;
}
