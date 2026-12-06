<?php

declare(strict_types=1);

function signature_storage_dir(): string
{
    return dirname(__DIR__) . '/data/signatures';
}

function ensure_signature_schema(): void
{
    ensure_employee_column('signature_text', 'TEXT NULL');
    ensure_employee_column('signature_image', 'TEXT NULL');
    ensure_employee_column('signature_enabled', 'TINYINT NOT NULL DEFAULT 1', 'INTEGER NOT NULL DEFAULT 1');
}

function ensure_employee_column(string $column, string $mysqlType, ?string $sqliteType = null): void
{
    $driver = (string) config('db_driver', 'sqlite');
    if ($driver === 'mysql') {
        $stmt = db()->query('SHOW COLUMNS FROM employees LIKE ' . db()->quote($column));
        if (!$stmt->fetch()) {
            db()->exec('ALTER TABLE employees ADD COLUMN `' . str_replace('`', '``', $column) . '` ' . $mysqlType);
        }
        return;
    }
    $cols = db()->query('PRAGMA table_info(employees)')->fetchAll();
    foreach ($cols as $col) {
        if (($col['name'] ?? '') === $column) {
            return;
        }
    }
    db()->exec('ALTER TABLE employees ADD COLUMN ' . $column . ' ' . ($sqliteType ?? $mysqlType));
}

/**
 * @return array{
 *   text:string,
 *   image:?array{name:string,mime:string,size:int,storage?:string,content?:string},
 *   enabled:bool
 * }
 */
function employee_signature(array $user): array
{
    $text = trim((string) ($user['signature_text'] ?? ''));
    $enabled = !isset($user['signature_enabled']) || (int) $user['signature_enabled'] === 1;
    $image = null;
    $raw = $user['signature_image'] ?? null;
    if (is_string($raw) && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded) && !empty($decoded['storage']) && is_safe_signature_storage((string) $decoded['storage'])) {
            $path = signature_storage_dir() . '/' . $decoded['storage'];
            if (is_file($path)) {
                $image = [
                    'name' => (string) ($decoded['name'] ?? 'signature'),
                    'mime' => (string) ($decoded['mime'] ?? 'image/png'),
                    'size' => (int) ($decoded['size'] ?? filesize($path)),
                    'storage' => (string) $decoded['storage'],
                ];
            }
        } else {
            // Legacy / compose UI: image stored as base64 in employees.signature_image.
            $binary = base64_decode($raw, true);
            if ($binary !== false && $binary !== '') {
                $mime = trim((string) ($user['signature_image_type'] ?? 'image/png'));
                if ($mime === '' || !str_starts_with($mime, 'image/')) {
                    $mime = 'image/png';
                }
                $ext = match ($mime) {
                    'image/jpeg' => 'jpg',
                    'image/gif' => 'gif',
                    'image/webp' => 'webp',
                    default => 'png',
                };
                $image = [
                    'name' => 'signature.' . $ext,
                    'mime' => $mime,
                    'size' => strlen($binary),
                    'content' => $binary,
                ];
            }
        }
    }

    return [
        'text' => $text,
        'image' => $image,
        'enabled' => $enabled,
    ];
}

/** Load signature image bytes from file storage or in-row base64 content. */
function signature_image_bytes(array $image): ?string
{
    if (isset($image['content']) && is_string($image['content']) && $image['content'] !== '') {
        return $image['content'];
    }
    if (empty($image['storage'])) {
        return null;
    }
    try {
        $path = signature_image_path($image);
    } catch (Throwable $ignore) {
        return null;
    }
    $content = @file_get_contents($path);
    return ($content !== false && $content !== '') ? $content : null;
}

function signature_has_content(array $signature): bool
{
    return $signature['text'] !== '' || !empty($signature['image']);
}

function is_safe_signature_storage(string $storage): bool
{
    $storage = str_replace('\\', '/', $storage);
    return $storage !== ''
        && !str_contains($storage, '..')
        && !str_starts_with($storage, '/')
        && preg_match('/^\d+\/signature\.(jpg|jpeg|png|gif|webp)$/i', $storage) === 1;
}

function signature_image_path(array $image): string
{
    $storage = str_replace('\\', '/', (string) ($image['storage'] ?? ''));
    if (!is_safe_signature_storage($storage)) {
        throw new RuntimeException('Invalid signature image path.');
    }
    $base = realpath(signature_storage_dir());
    $path = signature_storage_dir() . '/' . $storage;
    $real = realpath($path);
    if ($real === false) {
        return $path;
    }
    if ($base === false || !str_starts_with($real, $base . DIRECTORY_SEPARATOR)) {
        throw new RuntimeException('Invalid signature image path.');
    }
    return $real;
}

/**
 * @return array{name:string,mime:string,size:int,storage:string}
 */
function store_signature_image(int $userId, array $upload): array
{
    $maxBytes = (int) config('signature_max_bytes', 2 * 1024 * 1024);
    $allowed = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    $error = (int) ($upload['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error === UPLOAD_ERR_NO_FILE) {
        throw new RuntimeException('Choose an image to upload.');
    }
    if ($error !== UPLOAD_ERR_OK) {
        throw new RuntimeException('Could not upload the signature image.');
    }
    $tmp = (string) ($upload['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        throw new RuntimeException('Invalid signature upload.');
    }
    $size = (int) ($upload['size'] ?? 0);
    if ($size <= 0 || $size > $maxBytes) {
        throw new RuntimeException('Signature image must be under ' . round($maxBytes / 1024 / 1024, 1) . ' MB.');
    }

    $mime = detect_upload_mime($tmp);
    if (!in_array($mime, $allowed, true)) {
        throw new RuntimeException('Use a JPG, PNG, GIF, or WebP image for your signature.');
    }

    $info = @getimagesize($tmp);
    if ($info === false) {
        throw new RuntimeException('That file does not look like a valid image.');
    }
    $width = (int) ($info[0] ?? 0);
    $height = (int) ($info[1] ?? 0);
    if ($width < 20 || $height < 10 || $width > 2400 || $height > 1200) {
        throw new RuntimeException('Signature image should be between 20×10 and 2400×1200 pixels.');
    }

    $ext = match ($mime) {
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        default => 'png',
    };
    $name = sanitize_attachment_name((string) ($upload['name'] ?? ('signature.' . $ext)));
    if ($name === '') {
        $name = 'signature.' . $ext;
    }

    $dir = signature_storage_dir() . '/' . $userId;
    if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not store the signature image.');
    }

    // Replace any previous files for this user.
    foreach (glob($dir . '/*') ?: [] as $old) {
        if (is_file($old)) {
            @unlink($old);
        }
    }

    $storage = $userId . '/signature.' . $ext;
    $path = signature_storage_dir() . '/' . $storage;
    if (!move_uploaded_file($tmp, $path)) {
        $content = file_get_contents($tmp);
        if ($content === false || file_put_contents($path, $content) === false) {
            throw new RuntimeException('Could not save the signature image.');
        }
    }

    return [
        'name' => $name,
        'mime' => $mime,
        'size' => (int) filesize($path),
        'storage' => $storage,
    ];
}

function delete_signature_image_files(int $userId): void
{
    $dir = signature_storage_dir() . '/' . $userId;
    if (!is_dir($dir)) {
        return;
    }
    foreach (glob($dir . '/*') ?: [] as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
    @rmdir($dir);
}

function save_employee_signature(array $user, string $text, bool $enabled, ?array $imageUpload, bool $removeImage): void
{
    $userId = (int) $user['id'];
    $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
    if (strlen($text) > 2000) {
        throw new RuntimeException('Signature text must be 2000 characters or fewer.');
    }

    $current = employee_signature($user);
    $imageJson = null;

    $hasNewUpload = $imageUpload && (int) ($imageUpload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    if ($hasNewUpload) {
        // A new upload wins over "remove" if both were submitted together.
        $stored = store_signature_image($userId, $imageUpload);
        $imageJson = json_encode($stored, JSON_UNESCAPED_SLASHES);
    } elseif ($removeImage) {
        delete_signature_image_files($userId);
    } elseif (!empty($current['image'])) {
        $imageJson = json_encode($current['image'], JSON_UNESCAPED_SLASHES);
    }

    if ($enabled && $text === '' && $imageJson === null) {
        throw new RuntimeException('Add signature text, an image, or turn the signature off.');
    }

    $stmt = db()->prepare(
        'UPDATE employees SET signature_text = ?, signature_image = ?, signature_enabled = ? WHERE id = ?'
    );
    $stmt->execute([
        $text !== '' ? $text : null,
        $imageJson,
        $enabled ? 1 : 0,
        $userId,
    ]);
}

/**
 * Build plain/HTML signature blocks and optional inline image payload.
 *
 * @return array{plain:string,html:string,inline:?array{name:string,mime:string,content:string,cid:string}}
 */
function build_signature_blocks(array $user): array
{
    $signature = employee_signature($user);
    if (!$signature['enabled'] || !signature_has_content($signature)) {
        return ['plain' => '', 'html' => '', 'inline' => null];
    }

    $plainParts = [];
    $htmlParts = [];
    $inline = null;

    if ($signature['text'] !== '') {
        $plainParts[] = $signature['text'];
        $htmlParts[] = nl2br(e($signature['text']), false);
    }

    if (!empty($signature['image'])) {
        $content = signature_image_bytes($signature['image']);
        if ($content !== null) {
            $cid = 'sig.' . bin2hex(random_bytes(6)) . '@staffmail';
            $inline = [
                'name' => $signature['image']['name'],
                'mime' => $signature['image']['mime'],
                'content' => $content,
                'cid' => $cid,
            ];
            $plainParts[] = '[Signature image: ' . $signature['image']['name'] . ']';
            $alt = e($signature['image']['name']);
            $htmlParts[] = '<img src="cid:' . e($cid) . '" alt="' . $alt . '" style="max-width:320px;height:auto;display:block;margin-top:8px;border:0;">';
        }
    }

    if (!$plainParts) {
        return ['plain' => '', 'html' => '', 'inline' => null];
    }

    return [
        'plain' => implode("\n", $plainParts),
        'html' => implode("\n", $htmlParts),
        'inline' => $inline,
    ];
}

/**
 * Append the user's signature unless the body already ends with it.
 *
 * @return array{
 *   plain:string,
 *   html:string,
 *   inline:?array{name:string,mime:string,content:string,cid:string}
 * }
 */
function apply_signature_to_body(array $user, string $body): array
{
    $body = rtrim(str_replace(["\r\n", "\r"], "\n", $body));
    $blocks = build_signature_blocks($user);
    if ($blocks['plain'] === '') {
        return [
            'plain' => $body,
            'html' => plain_body_to_html($body),
            'inline' => null,
        ];
    }

    // Skip re-append only when the body already ends with the delimiter + signature.
    $marker = "--\n" . $blocks['plain'];
    $already = str_ends_with($body, $marker) || $body === $blocks['plain'];

    if ($already) {
        $plain = $body;
        if ($body === $blocks['plain']) {
            $messageOnly = '';
        } else {
            $stripped = preg_replace('/\n\n--\n' . preg_quote($blocks['plain'], '/') . '$/s', '', $body);
            $messageOnly = is_string($stripped) ? rtrim($stripped) : $body;
        }
    } else {
        $messageOnly = $body;
        $plain = $body === ''
            ? $blocks['plain']
            : $body . "\n\n--\n" . $blocks['plain'];
    }

    $htmlBody = plain_body_to_html($messageOnly);
    $html = $htmlBody === ''
        ? $blocks['html']
        : $htmlBody . '<br><br><div style="color:#989b9d;border-top:1px solid #e6e7f4;padding-top:10px;margin-top:4px;">'
            . '<div style="font-size:12px;letter-spacing:0.08em;text-transform:uppercase;margin-bottom:6px;">Signature</div>'
            . $blocks['html']
            . '</div>';

    return [
        'plain' => $plain,
        'html' => $html,
        'inline' => $blocks['inline'],
    ];
}

function plain_body_to_html(string $body): string
{
    $body = str_replace(["\r\n", "\r"], "\n", $body);
    return nl2br(e($body), false);
}
