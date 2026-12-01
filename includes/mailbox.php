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
    }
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

function list_messages(array $user, string $folder, string $query = ''): array
{
    if (config('demo_mode')) {
        seed_demo_mailbox($user['email']);
        return demo_list($user['email'], $folder, $query);
    }
    return mailbox_list_messages($user, $folder, $query);
}

function get_message(array $user, string $folder, string $id): ?array
{
    if (config('demo_mode')) {
        $message = demo_get($user['email'], $folder, $id);
        if ($message) {
            $stmt = db()->prepare('UPDATE demo_messages SET seen = 1 WHERE id = ? AND owner_email = ?');
            $stmt->execute([(int) $id, $user['email']]);
            $message['seen'] = 1;
        }
        return $message;
    }
    return imap_get($user, $folder, $id);
}

function send_message(array $user, array $to, array $cc, string $subject, string $body, array $attachments = [], array $bcc = []): void
{
    $allStaff = in_array('all', array_map('strtolower', $to), true);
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
    }

    $subject = trim($subject) !== '' ? trim($subject) : '(no subject)';
    $body = trim($body);

    $signed = apply_signature_to_body($user, $body);
    $plainBody = $signed['plain'];
    $htmlBody = $signed['html'];
    $inlineSignature = $signed['inline'];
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

    if (config('demo_mode')) {
        demo_deliver($user, $displayTo, $toEmails, $ccEmails, $bccEmails, $subject, $snippet, $plainBody, $attachmentMeta);
    }

    $shouldSendSmtp = (bool) config('smtp_enabled', false) || !config('demo_mode');
    if (!$shouldSendSmtp) {
        return;
    }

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

        $fromEmail = (string) (config('smtp_from_email') ?: $user['email']);
        $fromName = (string) (config('smtp_from_name') ?: $user['name']);

        $formatRecipient = static function (string $email) use ($directory): string {
            $key = strtolower($email);
            if (isset($directory[$key])) {
                return mailbox_format((string) $directory[$key]['name'], $email);
            }
            return $email;
        };
        $toHeader = implode(', ', array_map($formatRecipient, $toEmails));

        $headers = [
            'From: ' . mailbox_format($fromName, $fromEmail),
            'To: ' . $toHeader,
            'Subject: ' . $subject,
            'Date: ' . date('r'),
        ];
        if (strtolower($fromEmail) !== strtolower($user['email'])) {
            $headers[] = 'Reply-To: ' . mailbox_format($user['name'], $user['email']);
        }
        if ($ccEmails) {
            $headers[] = 'Cc: ' . implode(', ', array_map($formatRecipient, $ccEmails));
        }
        // BCC addresses are envelope-only: never listed in visible headers.

        $recipients = array_values(array_unique(array_merge($toEmails, $ccEmails, $bccEmails)));
        $mimeFiles = $attachments;
        $payload = build_mime_message($headers, $plainBody, $mimeFiles, $htmlBody, $inlineSignature);

        $smtp->send(
            $fromEmail,
            $recipients,
            $payload
        );
    } finally {
        $smtp->close();
    }
}

function set_star(array $user, string $folder, string $id, bool $starred): void
{
    if (config('demo_mode')) {
        $stmt = db()->prepare('UPDATE demo_messages SET starred = ? WHERE id = ? AND owner_email = ?');
        $stmt->execute([$starred ? 1 : 0, (int) $id, $user['email']]);
        return;
    }
    with_imap($user, $folder, function (ImapClient $client, string $mailbox) use ($id, $starred) {
        $client->select($mailbox);
        $client->storeFlag($id, '\\Flagged', $starred);
    });
}

function delete_message(array $user, string $folder, string $id): void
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
    with_imap($user, $folder, function (ImapClient $client, string $mailbox) use ($user, $folder, $id) {
        $client->select($mailbox);
        if ($folder === 'trash') {
            $client->deleteForever($id);
            return;
        }
        $trash = find_mailbox($client, 'trash');
        $client->moveTo($id, $trash);
    });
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
    $name = trim(str_replace(['"', "\r", "\n"], '', $name));
    return '"' . $name . '" <' . $email . '>';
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
}

function demo_insert(string $owner, array $message): void
{
    $attachmentsJson = json_encode($message['attachments'] ?? []);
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

function demo_list(string $owner, string $folder, string $query): array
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
        if ($needle !== '') {
            $haystack = strtolower($row['subject'] . ' ' . $row['from_name'] . ' ' . $row['from_email'] . ' ' . $row['body']);
            if (strpos($haystack, $needle) === false) {
                continue;
            }
        }
        $rows[] = $row;
    }
    return $rows;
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
    $row['attachments'] = decode_message_attachments($row);
    return $row;
}

function demo_matches_folder(array $row, string $folder): bool
{
    if ($folder === 'starred') {
        return (int) $row['starred'] === 1 && $row['folder'] !== 'trash';
    }
    return $row['folder'] === $folder;
}

function demo_deliver(array $user, array $displayTo, array $toEmails, array $ccEmails, array $bccEmails, string $subject, string $snippet, string $body, array $attachments = []): void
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

function with_imap(array $user, string $folder, callable $fn)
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
        $mailbox = find_mailbox($client, $folder === 'starred' ? 'inbox' : $folder);
        return $fn($client, $mailbox);
    } finally {
        $client->close();
    }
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

function mailbox_list_messages(array $user, string $folder, string $query): array
{
    return with_imap($user, $folder, function (ImapClient $client, string $mailbox) use ($folder, $query) {
        if ($folder === 'starred') {
            $client->select('INBOX');
            $uids = $client->search('FLAGGED');
            if (!$uids) {
                return [];
            }
            $raw = '';
            foreach ($uids as $uid) {
                $raw .= "\r\n" . $client->fetchUidHeader((string) $uid);
            }
            $messages = parse_fetch_messages($raw, 'starred');
        } else {
            $exists = $client->select($mailbox);
            if ($exists < 1) {
                return [];
            }
            $start = max(1, $exists - 49);
            $messages = parse_fetch_messages($client->fetchHeaders($start, $exists), $folder);
        }
        $needle = strtolower(trim($query));
        if ($needle === '') {
            return array_reverse($messages);
        }
        return array_values(array_filter(array_reverse($messages), function ($message) use ($needle) {
            $haystack = strtolower($message['subject'] . ' ' . $message['from_name'] . ' ' . $message['from_email']);
            return strpos($haystack, $needle) !== false;
        }));
    });
}

function imap_get(array $user, string $folder, string $id): ?array
{
    return with_imap($user, $folder, function (ImapClient $client, string $mailbox) use ($user, $folder, $id) {
        $client->select($mailbox);
        $raw = $client->fetchBody($id);
        $parsed = parse_rfc822_message($raw);
        $headers = $parsed['headers'];
        $client->storeFlag($id, '\\Seen', true);
        $from = parse_address_list(header_value($headers, 'From'));

        $attachmentMeta = [];
        if (!empty($parsed['attachments'])) {
            $batchId = 'imap_' . substr(sha1(strtolower($user['email']) . '|' . $folder . '|' . $id), 0, 20);
            $attachmentMeta = persist_attachments($batchId, $parsed['attachments']);
        }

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
            'message_date' => date('c', strtotime(header_value($headers, 'Date')) ?: time()),
            'seen' => 1,
            'starred' => 0,
            'attachments' => $attachmentMeta,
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
 * @return array{raw:string,headers:string,body:string,attachments:list<array{name:string,mime:string,content:string,size:int}>}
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

    $text = $parsed['plain'] !== ''
        ? $parsed['plain']
        : trim(html_entity_decode(strip_tags($parsed['html'])));

    return [
        'raw' => $source,
        'headers' => $headers,
        'body' => trim(decode_mime_text_body($text, $headers)),
        'attachments' => $parsed['attachments'],
    ];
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
    $explicitAttachment = $filename !== '' || stripos($disposition, 'attachment') !== false;

    if ($explicitAttachment) {
        $result['attachments'][] = [
            'name' => sanitize_attachment_name($filename !== '' ? $filename : 'attachment'),
            'mime' => $mime,
            'content' => $decoded,
            'size' => strlen($decoded),
        ];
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
        $result['attachments'][] = [
            'name' => 'attachment',
            'mime' => $mime,
            'content' => $decoded,
            'size' => strlen($decoded),
        ];
    }

    return $result;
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


/**
 * Save or update a draft message.
 */
function save_draft(array $user, string $draftId, string $subject, string $body): string
{
    if (!config('demo_mode')) {
        // In production mode, drafts would need IMAP APPEND support
        // For now, we'll only support drafts in demo mode
        throw new RuntimeException('Draft auto-save is only available in demo mode.');
    }
    
    $subject = trim($subject) !== '' ? trim($subject) : '(no subject)';
    $snippet = substr(preg_replace('/\s+/', ' ', $body) ?? '', 0, 140);
    
    if ($draftId !== '') {
        // Update existing draft
        $stmt = db()->prepare('SELECT * FROM demo_messages WHERE id = ? AND owner_email = ? AND folder = ? LIMIT 1');
        $stmt->execute([(int) $draftId, $user['email'], 'drafts']);
        $existing = $stmt->fetch();
        
        if ($existing) {
            $stmt = db()->prepare('UPDATE demo_messages SET subject = ?, body = ?, snippet = ?, message_date = ? WHERE id = ? AND owner_email = ?');
            $stmt->execute([$subject, $body, $snippet, date('c'), (int) $draftId, $user['email']]);
            return $draftId;
        }
    }
    
    // Create new draft
    demo_insert($user['email'], [
        'folder' => 'drafts',
        'from_name' => $user['name'],
        'from_email' => $user['email'],
        'to' => [],
        'cc' => [],
        'subject' => $subject,
        'snippet' => $snippet,
        'body' => $body,
        'date' => date('c'),
        'seen' => 1,
        'starred' => 0,
    ]);
    
    return (string) db()->lastInsertId();
}

/**
 * Delete a draft after sending.
 */
function delete_draft(array $user, string $draftId): void
{
    if (!config('demo_mode') || $draftId === '') {
        return;
    }
    
    $stmt = db()->prepare('DELETE FROM demo_messages WHERE id = ? AND owner_email = ? AND folder = ?');
    $stmt->execute([(int) $draftId, $user['email'], 'drafts']);
}
