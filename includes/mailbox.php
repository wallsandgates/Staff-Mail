<?php

declare(strict_types=1);

function mail_user_error(Throwable $error): string
{
    $message = trim($error->getMessage());
    if ($message === 'Could not reach the mail server.') {
        return $message . ' Check imap_host (try localhost or mail.yourdomain.com), imap_port (993), and imap_secure in config.php.';
    }
    if ($message === 'The mail server closed the connection.') {
        return $message . ' The host may block outbound IMAP from PHP; confirm settings with your host.';
    }
    if (stripos($message, 'authentication failed') !== false
        || stripos($message, 'invalid credentials') !== false
        || preg_match('/^A\d+ NO/i', $message)) {
        return 'Could not open your mailbox. Sign out, then sign in with your real webmail password (demo passwords do not work when demo_mode is off).';
    }
    return $message !== '' ? $message : 'Could not load mail from the server.';
}

function folder_label(string $id): string
{
    return [
        'inbox' => 'Inbox',
        'starred' => 'Starred',
        'sent' => 'Sent',
        'drafts' => 'Drafts',
        'trash' => 'Trash',
    ][$id] ?? 'Inbox';
}

function mail_folders(array $user): array
{
    if (config('demo_mode')) {
        seed_demo_mailbox($user['email']);
        $ids = ['inbox', 'starred', 'sent', 'drafts', 'trash'];
        $folders = [];
        foreach ($ids as $id) {
            $folders[] = [
                'id' => $id,
                'label' => folder_label($id),
                'unread' => count_unread($user, $id),
            ];
        }
        return $folders;
    }
    return imap_mail_folders($user);
}

function count_unread(array $user, string $folder): int
{
    if (!config('demo_mode')) {
        return 0;
    }
    if ($folder === 'starred') {
        $stmt = db()->prepare('SELECT COUNT(*) FROM demo_messages WHERE owner_email = ? AND starred = 1 AND folder != ? AND seen = 0');
        $stmt->execute([$user['email'], 'trash']);
        return (int) $stmt->fetchColumn();
    }
    $stmt = db()->prepare('SELECT COUNT(*) FROM demo_messages WHERE owner_email = ? AND folder = ? AND seen = 0');
    $stmt->execute([$user['email'], $folder]);
    return (int) $stmt->fetchColumn();
}

function imap_mail_folders(array $user): array
{
    $ids = ['inbox', 'starred', 'sent', 'drafts', 'trash'];
    $client = new ImapClient();
    $client->connect(
        (string) config('imap_host'),
        (int) config('imap_port'),
        (bool) config('imap_secure'),
        (bool) config('allow_bad_cert')
    );
    try {
        $client->login($user['email'], (string) $user['mailbox_password']);
        $folders = [];
        foreach ($ids as $id) {
            $unread = 0;
            try {
                if ($id === 'starred') {
                    foreach (['inbox', 'sent', 'drafts'] as $source) {
                        try {
                            $box = find_mailbox($client, $source);
                            $client->select($box);
                            $unread += count($client->search('UNSEEN FLAGGED'));
                        } catch (Throwable $ignore) {
                            // Folder may not exist on every host.
                        }
                    }
                } else {
                    $box = find_mailbox($client, $id);
                    $client->select($box);
                    $unread = count($client->search('UNSEEN'));
                }
            } catch (Throwable $ignore) {
                $unread = 0;
            }
            $folders[] = [
                'id' => $id,
                'label' => folder_label($id),
                'unread' => $unread,
            ];
        }
        return $folders;
    } finally {
        $client->close();
    }
}

/**
 * @return array{messages:list<array>,total:int,page:int,per_page:int,pages:int}
 */
function list_messages(array $user, string $folder, string $query = '', int $page = 1, int $perPage = 50): array
{
    $page = max(1, $page);
    $perPage = max(10, min(100, $perPage));
    if (config('demo_mode')) {
        seed_demo_mailbox($user['email']);
        return demo_list($user['email'], $folder, $query, $page, $perPage);
    }
    return mailbox_list_messages($user, $folder, $query, $page, $perPage);
}

if (!function_exists('mail_page_size')) {
    function mail_page_size(): int
    {
        return 50;
    }
}

function get_message(array $user, string $folder, string $id, bool $markSeen = true, ?string $sourceFolder = null): ?array
{
    if (config('demo_mode')) {
        $message = demo_get($user['email'], $folder, $id);
        if ($message && $markSeen) {
            $stmt = db()->prepare('UPDATE demo_messages SET seen = 1 WHERE id = ? AND owner_email = ?');
            $stmt->execute([(int) $id, $user['email']]);
            $message['seen'] = 1;
        }
        return $message;
    }
    return imap_get($user, $folder, $id, $markSeen, $sourceFolder);
}

/**
 * @param array{
 *   all_staff?:bool,
 *   in_reply_to?:string,
 *   references?:string,
 *   draft_id?:string,
 *   draft_folder?:string
 * } $options
 */
function send_message(array $user, array $to, array $cc, string $subject, string $body, array $attachments = [], array|bool $bcc = [], array $options = []): void
{
    // Back-compat: older callers passed include_signature as the 7th argument (bool).
    if (is_bool($bcc)) {
        $options['include_signature'] = $bcc;
        $bcc = [];
    }

    $allStaff = !empty($options['all_staff'])
        || in_array('all', array_map('strtolower', $to), true);
    if ($allStaff && !can_send_all_staff($user)) {
        throw new RuntimeException('Only admins and secretaries can send to all staff.');
    }
    $directory = [];
    foreach (list_employees(true) as $person) {
        $directory[strtolower($person['email'])] = $person;
    }

    if ($allStaff) {
        $toEmails = [];
        foreach ($directory as $email => $person) {
            if ($email !== strtolower($user['email'])) {
                $toEmails[] = $email;
            }
        }
        $displayTo = ['All staff'];
    } else {
        $toEmails = filter_recipients($to, $directory);
        $displayTo = $toEmails;
    }
    $ccEmails = array_values(array_diff(filter_recipients($cc, $directory), $toEmails));
    $bccEmails = array_values(array_diff(
        filter_recipients($bcc, $directory),
        array_merge($toEmails, $ccEmails)
    ));
    if (!$toEmails) {
        throw new RuntimeException('Choose at least one recipient.');
    }

    $otherStaffEmails = [];
    foreach ($directory as $email => $person) {
        if ($email !== strtolower($user['email'])) {
            $otherStaffEmails[] = $email;
        }
    }
    sort($otherStaffEmails);
    $selectedTo = $toEmails;
    sort($selectedTo);
    if (!$allStaff && $otherStaffEmails && $selectedTo === $otherStaffEmails && !$ccEmails && !$bccEmails) {
        $displayTo = ['All staff'];
        $allStaff = true;
    }

    $subject = trim($subject) !== '' ? trim($subject) : '(no subject)';
    $body = trim($body);
    $attachments = normalize_outbound_attachments($attachments);

    $includeSignature = array_key_exists('include_signature', $options)
        ? !empty($options['include_signature'])
        : true;
    if ($includeSignature) {
        $signed = apply_signature_to_body($user, $body);
        $plainBody = $signed['plain'];
        $htmlBody = $signed['html'];
        $inlineSignature = $signed['inline'];
    } else {
        $plainBody = $body;
        $htmlBody = plain_body_to_html($body);
        $inlineSignature = null;
    }
    $snippet = substr(preg_replace('/\s+/', ' ', $plainBody) ?? '', 0, 140);

    // In demo mode, keep the signature image as a regular attachment so recipients can open it.
    // Stay within the configured attachment cap (signature uses one slot when needed).
    $demoAttachments = $attachments;
    if ($inlineSignature) {
        $maxFiles = (int) config('attachment_max_files', 5);
        if (count($demoAttachments) >= $maxFiles) {
            array_pop($demoAttachments);
        }
        $demoAttachments[] = [
            'name' => $inlineSignature['name'],
            'mime' => $inlineSignature['mime'],
            'content' => $inlineSignature['content'],
            'size' => strlen($inlineSignature['content']),
        ];
    }

    $attachmentMeta = [];
    if ($demoAttachments) {
        $batchId = bin2hex(random_bytes(8));
        $attachmentMeta = persist_attachments($batchId, $demoAttachments);
    }

    // Always show the signed-in user as the visible From sender.
    $fromEmail = (string) $user['email'];
    $fromName = (string) $user['name'];
    // Optional SMTP envelope override (MAIL FROM) when the host requires a fixed relay address.
    $envelopeFrom = trim((string) config('smtp_from_email', ''));
    if ($envelopeFrom === '' || !filter_var($envelopeFrom, FILTER_VALIDATE_EMAIL)) {
        $envelopeFrom = $fromEmail;
    }
    $formatRecipient = static function (string $email) use ($directory): string {
        $key = strtolower($email);
        if (isset($directory[$key])) {
            return mailbox_format((string) $directory[$key]['name'], $email);
        }
        return $email;
    };
    $toHeader = implode(', ', array_map($formatRecipient, $toEmails));
    $messageId = mailbox_make_message_id($fromEmail);

    $headers = [
        'From: ' . mailbox_format($fromName, $fromEmail),
        'To: ' . $toHeader,
        'Subject: ' . mailbox_encode_header($subject),
        'Date: ' . date('r'),
        'Message-ID: <' . $messageId . '>',
    ];
    if (strtolower($envelopeFrom) !== strtolower($fromEmail)) {
        $headers[] = 'Sender: ' . mailbox_format(
            (string) (config('smtp_from_name') ?: $fromName),
            $envelopeFrom
        );
        $headers[] = 'Reply-To: ' . mailbox_format($fromName, $fromEmail);
    }
    if ($ccEmails) {
        $headers[] = 'Cc: ' . implode(', ', array_map($formatRecipient, $ccEmails));
    }
    $inReplyTo = trim((string) ($options['in_reply_to'] ?? ''));
    $references = trim((string) ($options['references'] ?? ''));
    if ($inReplyTo !== '') {
        $headers[] = 'In-Reply-To: ' . $inReplyTo;
        if ($references === '') {
            $references = $inReplyTo;
        } elseif (stripos($references, $inReplyTo) === false) {
            $references = trim($references . ' ' . $inReplyTo);
        }
    }
    if ($references !== '') {
        $headers[] = 'References: ' . $references;
    }

    $recipients = array_values(array_unique(array_merge($toEmails, $ccEmails, $bccEmails)));
    $mimeFiles = $attachments;
    $payload = build_mime_message($headers, $plainBody, $mimeFiles, $htmlBody, $inlineSignature);

    // Send via SMTP first so a failed delivery does not leave orphan demo/Sent copies.
    $shouldSendSmtp = (bool) config('smtp_enabled', false) || !config('demo_mode');
    if ($shouldSendSmtp) {
        $smtp = new SmtpClient();
        $encryption = config('smtp_secure', 'ssl');
        if (is_bool($encryption)) {
            $encryption = $encryption ? 'ssl' : 'none';
        }
        $smtp->connect(
            (string) config('smtp_host', 'localhost'),
            (int) config('smtp_port', 465),
            $encryption,
            (bool) config('allow_bad_cert', true)
        );

        try {
            $smtpUser = (string) (config('smtp_user') ?: $user['email']);
            $smtpPass = (string) (config('smtp_pass') ?: ($user['mailbox_password'] ?? ''));
            $shouldAuth = (bool) config('smtp_auth', true);
            if ($shouldAuth && $smtpUser !== '') {
                $smtp->auth($smtpUser, $smtpPass);
            }
            $smtp->send($envelopeFrom, $recipients, $payload);
        } finally {
            $smtp->close();
        }

        if (!config('demo_mode')) {
            imap_append_sent($user, $payload);
        }
    }

    if (config('demo_mode')) {
        demo_deliver($user, $displayTo, $toEmails, $ccEmails, $bccEmails, $subject, $snippet, $plainBody, $attachmentMeta, $payload);
    }

    $draftId = trim((string) ($options['draft_id'] ?? ''));
    $draftFolder = (string) ($options['draft_folder'] ?? 'drafts');
    if ($draftId !== '') {
        try {
            delete_message($user, $draftFolder === 'starred' ? 'drafts' : $draftFolder, $draftId);
        } catch (Throwable $ignore) {
            // Sending succeeded; draft cleanup is best-effort.
        }
    }
}

function imap_append_sent(array $user, string $payload): void
{
    try {
        with_imap($user, 'sent', function (ImapClient $client, string $mailbox) use ($payload) {
            $client->append($mailbox, $payload, ['\\Seen']);
        });
    } catch (Throwable $error) {
        // Delivery already succeeded; missing Sent copy is non-fatal.
    }
}

function mark_unread(array $user, string $folder, string $id, ?string $sourceFolder = null): void
{
    if (config('demo_mode')) {
        $stmt = db()->prepare('UPDATE demo_messages SET seen = 0 WHERE id = ? AND owner_email = ?');
        $stmt->execute([(int) $id, $user['email']]);
        return;
    }
    with_imap($user, $folder, function (ImapClient $client, string $mailbox) use ($id) {
        $client->select($mailbox);
        $client->storeFlag($id, '\\Seen', false);
    }, $sourceFolder);
}

function set_star(array $user, string $folder, string $id, bool $starred, ?string $sourceFolder = null): void
{
    if (config('demo_mode')) {
        $stmt = db()->prepare('UPDATE demo_messages SET starred = ? WHERE id = ? AND owner_email = ?');
        $stmt->execute([$starred ? 1 : 0, (int) $id, $user['email']]);
        return;
    }
    with_imap($user, $folder, function (ImapClient $client, string $mailbox) use ($id, $starred) {
        $client->select($mailbox);
        $client->storeFlag($id, '\\Flagged', $starred);
    }, $sourceFolder);
}

function delete_message(array $user, string $folder, string $id, ?string $sourceFolder = null): void
{
    if (config('demo_mode')) {
        $message = demo_get($user['email'], $folder === 'starred' ? 'starred' : $folder, $id);
        if (!$message) {
            return;
        }
        if ($message['folder'] === 'trash') {
            $stmt = db()->prepare('DELETE FROM demo_messages WHERE id = ? AND owner_email = ?');
            $stmt->execute([(int) $id, $user['email']]);
            return;
        }
        $stmt = db()->prepare('UPDATE demo_messages SET folder = ? WHERE id = ? AND owner_email = ?');
        $stmt->execute(['trash', (int) $id, $user['email']]);
        return;
    }
    with_imap($user, $folder, function (ImapClient $client, string $mailbox) use ($folder, $id) {
        $client->select($mailbox);
        if ($folder === 'trash') {
            $client->deleteForever($id);
            return;
        }
        $trash = find_mailbox($client, 'trash');
        $client->moveTo($id, $trash);
    }, $sourceFolder);
}

/**
 * Accept both mail.php upload shape {name,type,data} and internal {name,mime,content,size}.
 *
 * @param list<array<string,mixed>> $attachments
 * @return list<array{name:string,mime:string,content:string,size:int}>
 */
function normalize_outbound_attachments(array $attachments): array
{
    $out = [];
    foreach ($attachments as $file) {
        if (!is_array($file)) {
            continue;
        }
        $name = sanitize_attachment_name((string) ($file['name'] ?? 'attachment'));
        $content = (string) ($file['content'] ?? $file['data'] ?? '');
        if ($name === '' || $content === '') {
            continue;
        }
        $mime = (string) ($file['mime'] ?? $file['type'] ?? 'application/octet-stream');
        $out[] = [
            'name' => $name,
            'mime' => $mime !== '' ? $mime : 'application/octet-stream',
            'content' => $content,
            'size' => (int) ($file['size'] ?? strlen($content)),
        ];
    }
    return $out;
}

function filter_recipients(array $emails, array $directory): array
{
    $clean = [];
    foreach ($emails as $email) {
        $email = strtolower(trim((string) $email));
        if ($email === '' || $email === 'all') {
            continue;
        }
        if (isset($directory[$email]) || filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $clean[$email] = $email;
        }
    }
    return array_values($clean);
}

function filter_staff(array $emails, array $directory): array
{
    return filter_recipients($emails, $directory);
}

function mailbox_format(string $name, string $email): string
{
    $name = trim(str_replace(["\r", "\n"], '', $name));
    if ($name === '') {
        return $email;
    }
    if (preg_match('/^[\x20-\x7E]*$/', $name)) {
        return '"' . str_replace('"', '', $name) . '" <' . $email . '>';
    }
    return mailbox_encode_header($name) . ' <' . $email . '>';
}

function mailbox_encode_header(string $value): string
{
    $value = str_replace(["\r", "\n"], '', $value);
    if ($value === '' || preg_match('/^[\x20-\x7E]*$/', $value)) {
        return $value;
    }
    if (function_exists('mb_encode_mimeheader')) {
        return mb_encode_mimeheader($value, 'UTF-8', 'B', "\r\n");
    }
    return '=?UTF-8?B?' . base64_encode($value) . '?=';
}

function mailbox_make_message_id(string $email): string
{
    $domain = 'localhost';
    if (strpos($email, '@') !== false) {
        $domain = substr($email, strrpos($email, '@') + 1) ?: 'localhost';
    }
    return bin2hex(random_bytes(12)) . '.' . time() . '@' . $domain;
}

function seed_demo_mailbox(string $email): void
{
    $stmt = db()->prepare('SELECT COUNT(*) FROM demo_messages WHERE owner_email = ?');
    $stmt->execute([$email]);
    if ((int) $stmt->fetchColumn() > 0) {
        return;
    }
    $now = time();
    demo_insert($email, [
        'folder' => 'inbox',
        'from_name' => 'Jane Mensah',
        'from_email' => 'jane@office.local',
        'to' => [$email],
        'cc' => [],
        'subject' => 'Monday standup notes',
        'snippet' => 'Can we keep the client update to 10 minutes so the rest of the team can join late?',
        'body' => "Hi,\n\nCan we keep the client update to 10 minutes so the rest of the team can join late?\n\nThanks,\nJane",
        'date' => date('c', $now - 42 * 60),
        'seen' => $email === 'admin@office.local' ? 0 : 1,
        'starred' => 0,
    ]);
    demo_insert($email, [
        'folder' => 'inbox',
        'from_name' => 'Kofi Asante',
        'from_email' => 'kofi@office.local',
        'to' => [$email],
        'cc' => [],
        'subject' => 'Invoice pack for review',
        'snippet' => "Attached is the draft wording for this week's supplier emails.",
        'body' => "Hello,\n\nPlease review the wording for this week's supplier emails and send if it looks right.\n\nKofi",
        'date' => date('c', $now - 5 * 3600),
        'seen' => 1,
        'starred' => 1,
    ]);
    demo_insert($email, [
        'folder' => 'sent',
        'from_name' => 'You',
        'from_email' => $email,
        'to' => ['jane@office.local'],
        'cc' => [],
        'subject' => 'Re: Office closed Friday',
        'snippet' => "Confirmed — I'll put the auto-reply on Thursday evening.",
        'body' => "Confirmed — I'll put the auto-reply on Thursday evening.\n\nThanks",
        'date' => date('c', $now - 26 * 3600),
        'seen' => 1,
        'starred' => 0,
    ]);
    demo_insert($email, [
        'folder' => 'drafts',
        'from_name' => 'You',
        'from_email' => $email,
        'to' => ['kofi@office.local'],
        'cc' => [],
        'subject' => 'Draft: supplier follow-up',
        'snippet' => 'Just checking whether the shipment left on schedule…',
        'body' => "Hi Kofi,\n\nJust checking whether the shipment left on schedule.\n\n",
        'date' => date('c', $now - 90 * 60),
        'seen' => 1,
        'starred' => 0,
    ]);
}

function demo_insert(string $owner, array $message): void
{
    $attachmentsJson = json_encode($message['attachments'] ?? []);
    $rawMime = (string) ($message['raw_mime'] ?? '');
    if (db_has_column('demo_messages', 'raw_mime')) {
        $stmt = db()->prepare(
            'INSERT INTO demo_messages
            (owner_email, folder, from_name, from_email, to_json, cc_json, bcc_json, subject, snippet, body, message_date, seen, starred, attachments_json, raw_mime)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $owner,
            $message['folder'],
            $message['from_name'],
            $message['from_email'],
            json_encode($message['to']),
            json_encode($message['cc'] ?? []),
            json_encode($message['bcc'] ?? []),
            $message['subject'],
            $message['snippet'],
            $message['body'],
            $message['date'],
            $message['seen'],
            $message['starred'],
            $attachmentsJson,
            $rawMime !== '' ? $rawMime : null,
        ]);
        return;
    }
    $stmt = db()->prepare(
        'INSERT INTO demo_messages
        (owner_email, folder, from_name, from_email, to_json, cc_json, bcc_json, subject, snippet, body, message_date, seen, starred, attachments_json)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $owner,
        $message['folder'],
        $message['from_name'],
        $message['from_email'],
        json_encode($message['to']),
        json_encode($message['cc'] ?? []),
        json_encode($message['bcc'] ?? []),
        $message['subject'],
        $message['snippet'],
        $message['body'],
        $message['date'],
        $message['seen'],
        $message['starred'],
        $attachmentsJson,
    ]);
}

/**
 * @return array{messages:list<array>,total:int,page:int,per_page:int,pages:int}
 */
function demo_list(string $owner, string $folder, string $query, int $page = 1, int $perPage = 50): array
{
    $stmt = db()->prepare('SELECT * FROM demo_messages WHERE owner_email = ? ORDER BY message_date DESC');
    $stmt->execute([$owner]);
    $rows = [];
    $needle = strtolower(trim($query));
    foreach ($stmt->fetchAll() as $row) {
        if (!demo_matches_folder($row, $folder)) {
            continue;
        }
        $row['to'] = json_decode($row['to_json'], true) ?: [];
        $row['cc'] = json_decode($row['cc_json'], true) ?: [];
        $row['bcc'] = json_decode($row['bcc_json'] ?? '[]', true) ?: [];
        $row['attachments'] = decode_message_attachments($row);
        $row['source_folder'] = $row['folder'];
        $row['html_body'] = '';
        if ($needle !== '') {
            $haystack = strtolower($row['subject'] . ' ' . $row['from_name'] . ' ' . $row['from_email'] . ' ' . $row['body']);
            if (strpos($haystack, $needle) === false) {
                continue;
            }
        }
        $rows[] = $row;
    }
    return paginate_message_rows($rows, $page, $perPage);
}

/**
 * @param list<array> $rows
 * @return array{messages:list<array>,total:int,page:int,per_page:int,pages:int}
 */
function paginate_message_rows(array $rows, int $page, int $perPage): array
{
    $total = count($rows);
    $pages = max(1, (int) ceil($total / $perPage));
    $page = min(max(1, $page), $pages);
    $offset = ($page - 1) * $perPage;
    return [
        'messages' => array_slice($rows, $offset, $perPage),
        'total' => $total,
        'page' => $page,
        'per_page' => $perPage,
        'pages' => $pages,
    ];
}

function demo_get(string $owner, string $folder, string $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM demo_messages WHERE owner_email = ? AND id = ? LIMIT 1');
    $stmt->execute([$owner, (int) $id]);
    $row = $stmt->fetch();
    if (!$row || !demo_matches_folder($row, $folder)) {
        return null;
    }
    $row['to'] = json_decode($row['to_json'], true) ?: [];
    $row['cc'] = json_decode($row['cc_json'], true) ?: [];
    $row['bcc'] = json_decode($row['bcc_json'] ?? '[]', true) ?: [];
    // Keep persisted attachments (with storage paths) so attachment.php can serve them.
    $row['attachments'] = decode_message_attachments($row);
    $row['message_id'] = '<demo-' . (int) $row['id'] . '@office.local>';
    $row['references'] = '';
    $row['in_reply_to'] = '';
    $row['source_folder'] = $row['folder'];
    $rawMime = trim((string) ($row['raw_mime'] ?? ''));
    if ($rawMime !== '' && function_exists('mime_parse')) {
        $parsed = mime_parse($rawMime);
        $html = trim((string) ($parsed['html'] ?? ''));
        if ($html !== '') {
            $html = mime_inline_images($html, $parsed['inline'] ?? []);
            $row['html_body'] = sanitize_email_html($html, false);
            $row['html'] = $row['html_body'];
            return $row;
        }
    }
    // Plain-text demo rows: present a safe HTML view for consistent reader UX.
    $row['html_body'] = plain_body_to_html((string) ($row['body'] ?? ''));
    $row['html'] = $row['html_body'];
    return $row;
}

function demo_matches_folder(array $row, string $folder): bool
{
    if ($folder === 'starred') {
        return (int) $row['starred'] === 1 && $row['folder'] !== 'trash';
    }
    return $row['folder'] === $folder;
}

function demo_deliver(array $user, array $displayTo, array $toEmails, array $ccEmails, array $bccEmails, string $subject, string $snippet, string $body, array $attachments = [], string $rawMime = ''): void
{
    $sent = [
        'folder' => 'sent',
        'from_name' => $user['name'],
        'from_email' => $user['email'],
        'to' => $displayTo,
        'cc' => $ccEmails,
        'bcc' => $bccEmails,
        'subject' => $subject,
        'snippet' => $snippet,
        'body' => $body,
        'date' => date('c'),
        'seen' => 1,
        'starred' => 0,
        'attachments' => $attachments,
        'raw_mime' => $rawMime,
    ];
    demo_insert($user['email'], $sent);

    // Visible recipients see To/Cc only — never the BCC list.
    foreach (array_unique(array_merge($toEmails, $ccEmails)) as $recipient) {
        seed_demo_mailbox($recipient);
        demo_insert($recipient, [
            'folder' => 'inbox',
            'from_name' => $user['name'],
            'from_email' => $user['email'],
            'to' => $displayTo,
            'cc' => $ccEmails,
            'bcc' => [],
            'subject' => $subject,
            'snippet' => $snippet,
            'body' => $body,
            'date' => date('c'),
            'seen' => 0,
            'starred' => 0,
            'attachments' => $attachments,
            'raw_mime' => $rawMime,
        ]);
    }

    // Blind recipients get the same visible headers, without exposing other BCC addresses.
    foreach ($bccEmails as $recipient) {
        seed_demo_mailbox($recipient);
        demo_insert($recipient, [
            'folder' => 'inbox',
            'from_name' => $user['name'],
            'from_email' => $user['email'],
            'to' => $displayTo,
            'cc' => $ccEmails,
            'bcc' => [],
            'subject' => $subject,
            'snippet' => $snippet,
            'body' => $body,
            'date' => date('c'),
            'seen' => 0,
            'starred' => 0,
            'attachments' => $attachments,
        ]);
    }
}

function with_imap(array $user, string $folder, callable $fn, ?string $sourceFolder = null)
{
    $client = new ImapClient();
    $client->connect(
        (string) config('imap_host'),
        (int) config('imap_port'),
        (bool) config('imap_secure'),
        (bool) config('allow_bad_cert')
    );
    try {
        $client->login($user['email'], (string) $user['mailbox_password']);
        $lookup = $folder;
        if ($folder === 'starred') {
            $lookup = $sourceFolder && in_array($sourceFolder, ['inbox', 'sent', 'drafts', 'trash'], true)
                ? $sourceFolder
                : 'inbox';
        }
        $mailbox = find_mailbox($client, $lookup);
        return $fn($client, $mailbox);
    } finally {
        $client->close();
    }
}

function normalize_mail_source(?string $source): ?string
{
    $source = strtolower(trim((string) $source));
    return in_array($source, ['inbox', 'sent', 'drafts', 'trash'], true) ? $source : null;
}

function find_mailbox(ImapClient $client, string $folder): string
{
    if ($folder === 'inbox') {
        return 'INBOX';
    }
    $wanted = ['sent' => '\\Sent', 'drafts' => '\\Drafts', 'trash' => '\\Trash'][$folder] ?? '';
    $names = [
        'sent' => ['sent', 'sent items', 'sent mail'],
        'drafts' => ['drafts', 'draft'],
        'trash' => ['trash', 'deleted items', 'deleted', 'bin'],
    ][$folder] ?? [];
    foreach ($client->listMailboxes() as $box) {
        if ($wanted !== '' && stripos($box['flags'], $wanted) !== false) {
            return $box['path'];
        }
        $path = strtolower($box['path']);
        foreach ($names as $name) {
            if ($path === $name || substr($path, -strlen($name) - 1) === '/' . $name || substr($path, -strlen($name) - 1) === '.' . $name) {
                return $box['path'];
            }
        }
    }
    throw new RuntimeException('Could not find the ' . $folder . ' folder on the mail server.');
}

/**
 * @return array{messages:list<array>,total:int,page:int,per_page:int,pages:int}
 */
function mailbox_list_messages(array $user, string $folder, string $query, int $page = 1, int $perPage = 50): array
{
    return with_imap($user, $folder, function (ImapClient $client, string $mailbox) use ($folder, $query, $page, $perPage) {
        $needle = trim($query);
        $empty = [
            'messages' => [],
            'total' => 0,
            'page' => 1,
            'per_page' => $perPage,
            'pages' => 1,
        ];

        if ($folder === 'starred') {
            $messages = [];
            foreach (['inbox', 'sent', 'drafts'] as $source) {
                try {
                    $box = find_mailbox($client, $source);
                    $client->select($box);
                    $uids = $client->search('FLAGGED');
                    if (!$uids) {
                        continue;
                    }
                    $raw = '';
                    foreach ($uids as $uid) {
                        $raw .= "\r\n" . $client->fetchUidHeader((string) $uid);
                    }
                    foreach (parse_fetch_messages($raw, 'starred') as $message) {
                        $message['source_folder'] = $source;
                        $messages[] = $message;
                    }
                } catch (Throwable $ignore) {
                    // Skip missing folders.
                }
            }
            usort($messages, static function ($a, $b) {
                return strcmp((string) ($b['message_date'] ?? ''), (string) ($a['message_date'] ?? ''));
            });
            if ($needle !== '') {
                $lower = strtolower($needle);
                $messages = array_values(array_filter($messages, static function ($message) use ($lower) {
                    $haystack = strtolower($message['subject'] . ' ' . $message['from_name'] . ' ' . $message['from_email']);
                    return strpos($haystack, $lower) !== false;
                }));
            }
            return paginate_message_rows($messages, $page, $perPage);
        }

        $exists = $client->select($mailbox);
        if ($exists < 1) {
            return $empty;
        }

        if ($needle !== '') {
            $criteria = mailbox_imap_search_criteria($needle);
            $uids = $client->search($criteria);
            if (!$uids) {
                return $empty;
            }
            // Newest first.
            $uids = array_reverse($uids);
            $pageData = paginate_message_rows(array_map(static fn ($uid) => ['id' => (string) $uid], $uids), $page, $perPage);
            $raw = '';
            foreach ($pageData['messages'] as $item) {
                $raw .= "\r\n" . $client->fetchUidHeader((string) $item['id']);
            }
            $messages = parse_fetch_messages($raw, $folder);
            $byId = [];
            foreach ($messages as $message) {
                $byId[(string) $message['id']] = $message;
            }
            $ordered = [];
            foreach ($pageData['messages'] as $item) {
                if (isset($byId[(string) $item['id']])) {
                    $ordered[] = $byId[(string) $item['id']];
                }
            }
            $pageData['messages'] = $ordered;
            return $pageData;
        }

        $pages = max(1, (int) ceil($exists / $perPage));
        $page = min(max(1, $page), $pages);
        $endSeq = $exists - (($page - 1) * $perPage);
        $startSeq = max(1, $endSeq - $perPage + 1);
        $messages = array_reverse(parse_fetch_messages($client->fetchHeaders($startSeq, $endSeq), $folder));
        return [
            'messages' => $messages,
            'total' => $exists,
            'page' => $page,
            'per_page' => $perPage,
            'pages' => $pages,
        ];
    });
}

function mailbox_imap_search_criteria(string $query): string
{
    $safe = trim(str_replace(['"', "\r", "\n"], '', $query));
    if ($safe === '') {
        return 'ALL';
    }
    $quoted = '"' . addcslashes($safe, '\\"') . '"';
    // OR OR SUBJECT x FROM x TEXT x — covers headers and body on most IMAP servers.
    return 'OR OR SUBJECT ' . $quoted . ' FROM ' . $quoted . ' TEXT ' . $quoted;
}

function imap_get(array $user, string $folder, string $id, bool $markSeen = true, ?string $sourceFolder = null): ?array
{
    return with_imap($user, $folder, function (ImapClient $client, string $mailbox) use ($user, $folder, $id, $markSeen, $sourceFolder) {
        $client->select($mailbox);
        $raw = $client->fetchBody($id);
        $parsed = parse_rfc822_message($raw);
        $headers = $parsed['headers'];

        $flags = '';
        if (preg_match('/FLAGS \(([^)]*)\)/i', $raw, $flagMatch)) {
            $flags = $flagMatch[1];
        }
        $isStarred = stripos($flags, '\\Flagged') !== false;
        $wasSeen = stripos($flags, '\\Seen') !== false;

        if ($markSeen && !$wasSeen) {
            $client->storeFlag($id, '\\Seen', true);
            $wasSeen = true;
        }

        $from = parse_address_list(header_value($headers, 'From'));

        $attachmentMeta = [];
        if (!empty($parsed['attachments'])) {
            $batchId = 'imap_' . substr(sha1(strtolower($user['email']) . '|' . $folder . '|' . $id), 0, 20);
            $attachmentMeta = persist_attachments($batchId, $parsed['attachments']);
        }

        $messageId = header_value($headers, 'Message-ID');
        $references = header_value($headers, 'References');
        $resolvedSource = $sourceFolder ?: ($folder === 'starred' ? 'inbox' : $folder);

        return [
            'id' => $id,
            'folder' => $folder,
            'from_name' => $from[0]['name'] ?? 'Unknown',
            'from_email' => $from[0]['email'] ?? '',
            'to' => array_column(parse_address_list(header_value($headers, 'To')), 'email'),
            'cc' => array_column(parse_address_list(header_value($headers, 'Cc')), 'email'),
            'bcc' => [],
            'subject' => header_value($headers, 'Subject') ?: '(no subject)',
            'snippet' => '',
            'body' => $parsed['body'],
            'html_body' => $parsed['html'],
            'html' => $parsed['html'],
            'message_date' => date('c', strtotime(header_value($headers, 'Date')) ?: time()),
            'seen' => $wasSeen || $markSeen ? 1 : 0,
            'starred' => $isStarred ? 1 : 0,
            'attachments' => $attachmentMeta,
            'message_id' => $messageId,
            'references' => $references,
            'in_reply_to' => header_value($headers, 'In-Reply-To'),
            'source_folder' => $resolvedSource,
        ];
    });
}

function format_forward_subject(string $subject): string
{
    $subject = trim($subject);
    if ($subject === '') {
        $subject = '(no subject)';
    }
    if (preg_match('/^(Fwd|Fw|Forward):\s*/i', $subject)) {
        return preg_replace('/^(Fwd|Fw|Forward):\s*/i', 'Fwd: ', $subject) ?? ('Fwd: ' . $subject);
    }
    return 'Fwd: ' . $subject;
}

function format_forward_body(array $message): string
{
    $date = date('D, M j, Y g:i A', strtotime((string) ($message['message_date'] ?? '')) ?: time());
    $fromName = trim((string) ($message['from_name'] ?? ''));
    $fromEmail = trim((string) ($message['from_email'] ?? ''));
    $from = $fromName !== ''
        ? ($fromEmail !== '' ? $fromName . ' <' . $fromEmail . '>' : $fromName)
        : ($fromEmail !== '' ? $fromEmail : 'Unknown');
    $to = implode(', ', array_filter(array_map('strval', $message['to'] ?? [])));
    $cc = implode(', ', array_filter(array_map('strval', $message['cc'] ?? [])));
    $subject = trim((string) ($message['subject'] ?? '(no subject)'));
    $body = (string) ($message['body'] ?? '');

    $lines = [
        '',
        '',
        '---------- Forwarded message ---------',
        'From: ' . $from,
        'Date: ' . $date,
        'Subject: ' . $subject,
        'To: ' . ($to !== '' ? $to : '(none)'),
    ];
    if ($cc !== '') {
        $lines[] = 'Cc: ' . $cc;
    }
    $lines[] = '';
    $lines[] = $body;

    return implode("\n", $lines);
}

function parse_fetch_messages(string $raw, string $folder): array
{
    $messages = [];
    foreach (preg_split('/(?=\* \d+ FETCH )/i', $raw) ?: [] as $part) {
        if (!preg_match('/\* \d+ FETCH/i', $part)) {
            continue;
        }
        if (!preg_match('/UID (\d+)/', $part, $uidMatch)) {
            continue;
        }
        $flags = '';
        if (preg_match('/FLAGS \(([^)]*)\)/', $part, $flagMatch)) {
            $flags = $flagMatch[1];
        }
        $header = '';
        if (preg_match('/\{(\d+)\}\r?\n/', $part, $sizeMatch, PREG_OFFSET_CAPTURE)) {
            $start = $sizeMatch[0][1] + strlen($sizeMatch[0][0]);
            $header = substr($part, $start, (int) $sizeMatch[1][0]);
        }
        $from = parse_address_list(header_value($header, 'From'));
        $messages[] = [
            'id' => $uidMatch[1],
            'folder' => $folder,
            'from_name' => $from[0]['name'] ?? ($from[0]['email'] ?? 'Unknown'),
            'from_email' => $from[0]['email'] ?? '',
            'to' => array_column(parse_address_list(header_value($header, 'To')), 'email'),
            'cc' => array_column(parse_address_list(header_value($header, 'Cc')), 'email'),
            'subject' => header_value($header, 'Subject') ?: '(no subject)',
            'snippet' => '',
            'body' => '',
            'message_date' => date('c', strtotime(header_value($header, 'Date')) ?: time()),
            'seen' => stripos($flags, '\\Seen') !== false ? 1 : 0,
            'starred' => stripos($flags, '\\Flagged') !== false ? 1 : 0,
        ];
    }
    return $messages;
}

function header_value(string $headers, string $name): string
{
    if (!preg_match('/^' . preg_quote($name, '/') . ':\s*(.*(?:\r?\n[ \t].*)*)/mi', $headers, $match)) {
        return '';
    }
    $value = preg_replace("/\r?\n[ \t]+/", ' ', $match[1]) ?? $match[1];
    if (function_exists('mb_decode_mimeheader')) {
        return trim(mb_decode_mimeheader($value));
    }
    if (function_exists('iconv_mime_decode')) {
        $decoded = iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
        if (is_string($decoded)) {
            return trim($decoded);
        }
    }
    return trim($value);
}

function parse_address_list(string $value): array
{
    if (trim($value) === '') {
        return [];
    }
    $people = [];
    foreach (preg_split('/,(?=(?:[^"]*"[^"]*")*[^"]*$)/', $value) ?: [] as $piece) {
        $piece = trim($piece);
        if (preg_match('/^(.*)<([^>]+)>$/', $piece, $match)) {
            $people[] = ['name' => trim($match[1], " \"'"), 'email' => strtolower(trim($match[2]))];
        } elseif (preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $piece, $match)) {
            $people[] = ['name' => $match[0], 'email' => strtolower($match[0])];
        }
    }
    return $people;
}

function extract_message_text(string $raw): array
{
    $parsed = parse_rfc822_message($raw);
    return ['raw' => $parsed['raw'], 'body' => $parsed['body']];
}

/**
 * Parse a raw RFC822 / IMAP FETCH body into text + binary attachments.
 *
 * @return array{raw:string,headers:string,body:string,html:string,attachments:list<array{name:string,mime:string,content:string,size:int,cid?:string}>}
 */
function parse_rfc822_message(string $raw): array
{
    $source = $raw;
    if (preg_match('/\{(\d+)\}\r?\n/', $raw, $match, PREG_OFFSET_CAPTURE)) {
        $start = $match[0][1] + strlen($match[0][0]);
        $source = substr($raw, $start, (int) $match[1][0]);
    }

    $parts = preg_split("/\r?\n\r?\n/", $source, 2);
    $headers = $parts[0] ?? '';
    $body = $parts[1] ?? '';
    $parsed = parse_mime_entity($headers, $body);

    $plain = $parsed['plain'] !== ''
        ? $parsed['plain']
        : trim(html_entity_decode(strip_tags($parsed['html'])));

    return [
        'raw' => $source,
        'headers' => $headers,
        'body' => trim(decode_mime_text_body($plain, $headers)),
        'html' => trim($parsed['html']),
        'attachments' => $parsed['attachments'],
    ];
}

/**
 * Sanitize HTML email for safe display and rewrite cid: images to local attachment URLs.
 *
 * @param list<array{cid?:string,name?:string}> $attachments
 */
function prepare_message_html(
    string $html,
    array $attachments,
    string $folder,
    string $messageId,
    ?string $sourceFolder = null,
    bool $allowRemoteImages = false
): string {
    $html = trim($html);
    if ($html === '') {
        return '';
    }

    $cidMap = [];
    foreach ($attachments as $index => $file) {
        $cid = strtolower(trim((string) ($file['cid'] ?? ''), " \t<>"));
        if ($cid !== '') {
            $url = 'attachment.php?folder=' . rawurlencode($folder)
                . '&message=' . rawurlencode($messageId)
                . '&i=' . (int) $index;
            if ($sourceFolder) {
                $url .= '&source=' . rawurlencode($sourceFolder);
            }
            $cidMap[$cid] = $url;
        }
    }

    $html = preg_replace_callback('/\bcid:([^"\'\s>]+)/i', static function ($match) use ($cidMap) {
        $key = strtolower(trim($match[1], " \t<>"));
        return $cidMap[$key] ?? '#';
    }, $html) ?? $html;

    return sanitize_email_html($html, $allowRemoteImages);
}

function sanitize_email_html(string $html, bool $allowRemoteImages = false): string
{
    $html = preg_replace('#<!--.*?-->#s', '', $html) ?? $html;
    $html = preg_replace('#<(script|iframe|object|embed|form|link|meta|base|svg|math|video|audio|source|frame|frameset)[^>]*>.*?</\1>#is', '', $html) ?? $html;
    $html = preg_replace('#<(script|iframe|object|embed|form|link|meta|base|svg|math|video|audio|source|frame|frameset)[^>]*/?>#is', '', $html) ?? $html;
    $html = preg_replace('/\son[a-z]+\s*=\s*("|\').*?\1/is', '', $html) ?? $html;
    $html = preg_replace('/\son[a-z]+\s*=\s*[^\s>]+/is', '', $html) ?? $html;
    $html = preg_replace('/(href|src|xlink:href)\s*=\s*("|\')\s*javascript:[^"\']*\2/is', '$1="#"', $html) ?? $html;

    if (!$allowRemoteImages) {
        $html = preg_replace_callback('/<img\b[^>]*>/i', static function ($match) {
            $tag = $match[0];
            if (!preg_match('/\bsrc\s*=\s*("|\'|)([^"\'>\s]+)\1/i', $tag, $src)) {
                return '';
            }
            $url = trim($src[2]);
            if (stripos($url, 'attachment.php') === 0 || str_starts_with($url, 'data:image/')) {
                return $tag;
            }
            // Hide remote trackers/images until the user opts in.
            return '';
        }, $html) ?? $html;
    }

    $allowed = '<a><b><br><blockquote><code><div><em><h1><h2><h3><h4><h5><h6><hr><i><img><li><ol><p><pre><span><strong><table><tbody><td><tfoot><th><thead><tr><u><ul>';
    $clean = strip_tags($html, $allowed);

    // Drop remaining dangerous attributes from anchors/images.
    $clean = preg_replace_callback('/<(a|img)\b([^>]*)>/i', static function ($match) use ($allowRemoteImages) {
        $tag = strtolower($match[1]);
        $attrs = $match[2];
        $keep = [];
        if ($tag === 'a' && preg_match('/\bhref\s*=\s*("|\')([^"\']*)\1/i', $attrs, $href)) {
            $url = trim($href[2]);
            if ($url !== '' && !preg_match('/^(https?:|mailto:|#)/i', $url)) {
                $url = '#';
            }
            $keep[] = 'href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '"';
            $keep[] = 'rel="noopener noreferrer"';
            $keep[] = 'target="_blank"';
        }
        if ($tag === 'img' && preg_match('/\bsrc\s*=\s*("|\')([^"\']*)\1/i', $attrs, $src)) {
            $url = trim($src[2]);
            $ok = str_starts_with($url, 'attachment.php')
                || str_starts_with($url, 'data:image/')
                || ($allowRemoteImages && preg_match('#^https?://#i', $url));
            if ($ok) {
                $keep[] = 'src="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '"';
                $keep[] = 'alt=""';
            } else {
                return '';
            }
        }
        if (preg_match('/\bstyle\s*=\s*("|\')([^"\']*)\1/i', $attrs, $style)) {
            $safeStyle = sanitize_inline_style($style[2]);
            if ($safeStyle !== '') {
                $keep[] = 'style="' . htmlspecialchars($safeStyle, ENT_QUOTES, 'UTF-8') . '"';
            }
        }
        return '<' . $tag . ($keep ? ' ' . implode(' ', $keep) : '') . '>';
    }, $clean) ?? $clean;

    return $clean;
}

function sanitize_inline_style(string $style): string
{
    $allowed = ['color', 'background-color', 'font-size', 'font-weight', 'font-style', 'text-align', 'text-decoration', 'margin', 'margin-top', 'margin-bottom', 'padding', 'padding-left', 'border', 'border-collapse', 'width', 'max-width', 'height', 'line-height'];
    $parts = [];
    foreach (explode(';', $style) as $rule) {
        if (!str_contains($rule, ':')) {
            continue;
        }
        [$prop, $value] = array_map('trim', explode(':', $rule, 2));
        $prop = strtolower($prop);
        if (!in_array($prop, $allowed, true)) {
            continue;
        }
        if (preg_match('/expression|javascript|url\s*\(/i', $value)) {
            continue;
        }
        $parts[] = $prop . ': ' . $value;
    }
    return implode('; ', $parts);
}

function message_has_remote_images(string $html): bool
{
    if ($html === '') {
        return false;
    }
    return (bool) preg_match('/<img\b[^>]*\bsrc\s*=\s*("|\'|)https?:/i', $html);
}

/**
 * @return array{plain:string,html:string,attachments:list<array{name:string,mime:string,content:string,size:int}>}
 */
function parse_mime_entity(string $headers, string $body): array
{
    $result = ['plain' => '', 'html' => '', 'attachments' => []];
    $contentType = header_value($headers, 'Content-Type');
    $disposition = header_value($headers, 'Content-Disposition');
    $encoding = strtolower(header_value($headers, 'Content-Transfer-Encoding'));

    if (preg_match('/boundary="?([^";\r\n]+)"?/i', $contentType !== '' ? $contentType : $headers, $boundary)) {
        $chunks = explode('--' . $boundary[1], $body);
        foreach ($chunks as $chunk) {
            $chunk = ltrim($chunk, "\r\n");
            if ($chunk === '' || $chunk === '--' || str_starts_with($chunk, '--')) {
                continue;
            }
            $bit = preg_split("/\r?\n\r?\n/", $chunk, 2);
            $childHeaders = $bit[0] ?? '';
            $childBody = $bit[1] ?? '';
            $child = parse_mime_entity($childHeaders, $childBody);
            if ($result['plain'] === '' && $child['plain'] !== '') {
                $result['plain'] = $child['plain'];
            }
            if ($result['html'] === '' && $child['html'] !== '') {
                $result['html'] = $child['html'];
            }
            foreach ($child['attachments'] as $file) {
                $result['attachments'][] = $file;
            }
        }
        return $result;
    }

    $decoded = decode_transfer_encoding($body, $encoding);
    $mime = 'application/octet-stream';
    if (preg_match('/^([^;\s]+)/', $contentType, $mimeMatch)) {
        $mime = strtolower(trim($mimeMatch[1]));
    }

    $filename = mime_part_filename($headers, $disposition, $contentType);
    $cid = mime_part_content_id($headers);
    $explicitAttachment = $filename !== '' || stripos($disposition, 'attachment') !== false;
    $inlineImage = $cid !== '' && str_starts_with($mime, 'image/');

    if ($explicitAttachment || $inlineImage) {
        $file = [
            'name' => sanitize_attachment_name($filename !== '' ? $filename : ($inlineImage ? 'image' : 'attachment')),
            'mime' => $mime,
            'content' => $decoded,
            'size' => strlen($decoded),
        ];
        if ($cid !== '') {
            $file['cid'] = $cid;
        }
        $result['attachments'][] = $file;
        return $result;
    }

    if (str_starts_with($mime, 'text/plain')) {
        $result['plain'] = decode_mime_text_body($decoded, $headers);
        return $result;
    }
    if (str_starts_with($mime, 'text/html')) {
        $result['html'] = decode_mime_text_body($decoded, $headers);
        return $result;
    }

    // Non-text part without a filename still gets forwarded as a file.
    if ($mime !== 'message/rfc822') {
        $file = [
            'name' => 'attachment',
            'mime' => $mime,
            'content' => $decoded,
            'size' => strlen($decoded),
        ];
        if ($cid !== '') {
            $file['cid'] = $cid;
        }
        $result['attachments'][] = $file;
    }

    return $result;
}

function mime_part_content_id(string $headers): string
{
    $cid = header_value($headers, 'Content-ID');
    return trim($cid, " \t<>\"'");
}

function mime_part_filename(string $headers, string $disposition, string $contentType): string
{
    foreach ([$disposition, $contentType] as $value) {
        if (preg_match('/filename\*\s*=\s*(?:UTF-8|utf-8)\'\'([^;\r\n]+)/i', $value, $match)) {
            return rawurldecode(trim($match[1], " \t\"'"));
        }
        if (preg_match('/name\*\s*=\s*(?:UTF-8|utf-8)\'\'([^;\r\n]+)/i', $value, $match)) {
            return rawurldecode(trim($match[1], " \t\"'"));
        }
        if (preg_match('/filename\s*=\s*"([^"]+)"/i', $value, $match) || preg_match('/filename\s*=\s*([^;\s]+)/i', $value, $match)) {
            return trim($match[1], " \t\"'");
        }
        if (preg_match('/name\s*=\s*"([^"]+)"/i', $value, $match) || preg_match('/name\s*=\s*([^;\s]+)/i', $value, $match)) {
            return trim($match[1], " \t\"'");
        }
    }
    return '';
}

function decode_transfer_encoding(string $body, string $encoding): string
{
    $body = preg_replace("/\r?\n$/", '', $body) ?? $body;
    if ($encoding === 'base64') {
        $decoded = base64_decode(preg_replace('/\s+/', '', $body) ?? $body, true);
        return $decoded === false ? $body : $decoded;
    }
    if ($encoding === 'quoted-printable') {
        return quoted_printable_decode($body);
    }
    return $body;
}

function decode_mime_text_body(string $body, string $headers): string
{
    $charset = 'UTF-8';
    $contentType = header_value($headers, 'Content-Type');
    if (preg_match('/charset\s*=\s*"?([^";\s]+)"?/i', $contentType, $match)) {
        $charset = trim($match[1], "\"'");
    }
    if (strtoupper($charset) !== 'UTF-8' && function_exists('mb_convert_encoding')) {
        $converted = @mb_convert_encoding($body, 'UTF-8', $charset);
        if (is_string($converted) && $converted !== '') {
            return $converted;
        }
    }
    return $body;
}
