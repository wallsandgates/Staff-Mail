<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

$user = require_login();
$folder = (string) ($_GET['folder'] ?? 'inbox');
if (!in_array($folder, ['inbox', 'starred', 'sent', 'drafts', 'trash'], true)) {
    $folder = 'inbox';
}
$query = trim((string) ($_GET['q'] ?? ''));
$openId = (string) ($_GET['id'] ?? '');
$page = max(1, (int) ($_GET['page'] ?? 1));
$limits = upload_limits();

/** Reads the files picked in the compose window. */
function collect_attachments(array $limits): array
{
    $files = $_FILES['attachments'] ?? null;
    if (!$files || !is_array($files['name'] ?? null)) {
        return [];
    }
    $out = [];
    $total = 0;
    foreach ($files['name'] as $i => $name) {
        $error = (int) ($files['error'][$i] ?? UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        $name = mime_safe_filename((string) $name);
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new RuntimeException($name . ' is too large. Each file can be up to ' . format_bytes($limits['file']) . '.');
        }
        if ($error !== UPLOAD_ERR_OK || !is_uploaded_file((string) $files['tmp_name'][$i])) {
            throw new RuntimeException('Could not upload ' . $name . '. Please attach it again.');
        }
        $data = (string) file_get_contents((string) $files['tmp_name'][$i]);
        $total += strlen($data);
        if ($total > $limits['total']) {
            throw new RuntimeException('Attachments are too large. The total limit is ' . format_bytes($limits['total']) . '.');
        }
        $type = (string) ($files['type'][$i] ?? '');
        if (function_exists('finfo_buffer')) {
            $detected = finfo_buffer(finfo_open(FILEINFO_MIME_TYPE), $data);
            if (is_string($detected) && $detected !== '') {
                $type = $detected;
            }
        }
        $out[] = ['name' => $name, 'type' => $type ?: 'application/octet-stream', 'data' => $data];
    }
    return $out;
}

function compose_fields_from_post(): array
{
    return [
        'to' => isset($_POST['to']) && is_array($_POST['to']) ? $_POST['to'] : [],
        'cc' => isset($_POST['cc']) && is_array($_POST['cc']) ? $_POST['cc'] : [],
        'custom_to' => (string) ($_POST['custom_to'] ?? ''),
        'custom_cc' => (string) ($_POST['custom_cc'] ?? ''),
        'all_staff' => !empty($_POST['all_staff']),
        'subject' => (string) ($_POST['subject'] ?? ''),
        'body' => (string) ($_POST['body'] ?? ''),
    ];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // When a request is bigger than post_max_size PHP drops the whole form, so say so plainly.
    if (!$_POST && !$_FILES && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        flash('error', 'That message was too large to send. Attachments can total up to ' . format_bytes($limits['total']) . '.');
        redirect('mail.php?folder=drafts');
    }
    csrf_check();
    $backFolder = (string) ($_POST['folder'] ?? $folder);
    $backId = (string) ($_POST['id'] ?? '');
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'send') {
            $fields = compose_fields_from_post();
            $draftId = (int) ($_POST['draft_id'] ?? 0);
            try {
                $to = $fields['to'];
                if (trim($fields['custom_to']) !== '') {
                    $to = array_merge($to, array_filter(array_map('trim', preg_split('/[,;\s]+/', $fields['custom_to']) ?: [])));
                }
                if ($fields['all_staff']) {
                    if (!can_send_all_staff($user)) {
                        throw new RuntimeException('Only admins and secretaries can send to all staff.');
                    }
                    $to = ['all'];
                }
                $cc = $fields['cc'];
                if (trim($fields['custom_cc']) !== '') {
                    $cc = array_merge($cc, array_filter(array_map('trim', preg_split('/[,;\s]+/', $fields['custom_cc']) ?: [])));
                }
                send_message(
                    $user,
                    $to,
                    $cc,
                    $fields['subject'],
                    $fields['body'],
                    collect_attachments($limits),
                    [],
                    [
                        'all_staff' => !empty($fields['all_staff']),
                        'include_signature' => !empty($_POST['include_signature']),
                    ]
                );
            } catch (Throwable $sendError) {
                // Keep what was typed: reopen it as a draft instead of losing it.
                $draftId = save_draft($user['email'], $draftId, $fields) ?: save_draft($user['email'], 0, $fields);
                $note = !empty($_FILES['attachments']['name'][0]) ? ' Your text was kept as a draft; please attach the files again.' : ' Your message was kept as a draft.';
                flash('error', $sendError->getMessage() . $note);
                redirect($draftId ? 'mail.php?folder=drafts&draft=' . $draftId : 'mail.php?folder=' . urlencode($backFolder));
            }
            if ($draftId > 0) {
                delete_draft($user['email'], $draftId);
            }
            flash('ok', 'Message sent.');
            redirect('mail.php?folder=sent');
        } elseif ($action === 'star') {
            set_star($user, $backFolder, $backId, empty($_POST['starred']));
        } elseif ($action === 'delete') {
            delete_message($user, $backFolder, $backId);
            flash('ok', 'Message moved.');
            redirect('mail.php?folder=' . urlencode($backFolder));
        } elseif ($action === 'password') {
            change_own_password(
                $user,
                (string) ($_POST['current_password'] ?? ''),
                (string) ($_POST['new_password'] ?? ''),
                (string) ($_POST['confirm_password'] ?? ''),
                (string) ($_POST['recovery'] ?? '')
            );
            flash('ok', 'Password and recovery answer saved.');
        } elseif ($action === 'signature') {
            $text = trim(str_replace(["\r\n", "\r"], "\n", (string) ($_POST['signature_text'] ?? '')));
            if (mb_strlen($text) > 2000) {
                throw new RuntimeException('Keep the signature text under 2000 characters.');
            }
            $upload = $_FILES['signature_image'] ?? null;
            $uploadError = $upload ? (int) $upload['error'] : UPLOAD_ERR_NO_FILE;
            if ($uploadError !== UPLOAD_ERR_NO_FILE) {
                if ($uploadError !== UPLOAD_ERR_OK || !is_uploaded_file((string) $upload['tmp_name'])) {
                    throw new RuntimeException('Could not upload the signature image. Use a PNG, JPG or GIF under 500 KB.');
                }
                $data = (string) file_get_contents((string) $upload['tmp_name']);
                if (strlen($data) > 512000) {
                    throw new RuntimeException('The signature image must be under 500 KB.');
                }
                $info = @getimagesizefromstring($data);
                $types = [IMAGETYPE_PNG => 'image/png', IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_GIF => 'image/gif'];
                if (!$info || !isset($types[$info[2]])) {
                    throw new RuntimeException('The signature image must be a PNG, JPG or GIF.');
                }
                set_signature($user['email'], $text, base64_encode($data), $types[$info[2]], false);
            } elseif (!empty($_POST['remove_image'])) {
                set_signature($user['email'], $text, null, null, false);
            } else {
                set_signature($user['email'], $text, null, null, true);
            }
            flash('ok', 'Signature saved. It will be added to the messages you send.');
        }
    } catch (Throwable $exception) {
        flash('error', $exception->getMessage());
    }
    $target = 'mail.php?folder=' . urlencode($backFolder);
    if ($backId !== '' && $action !== 'delete') {
        $target .= '&id=' . urlencode($backId);
    }
    redirect($target);
}

$folders = mail_folders($user);
$listError = '';
$pager = ['messages' => [], 'total' => 0, 'page' => 1, 'per_page' => mail_page_size(), 'pages' => 1];
try {
    $pager = list_messages($user, $folder, $query, $page, mail_page_size());
    // Defensive: older callers may still get a flat list.
    if (!isset($pager['messages']) || !is_array($pager['messages'])) {
        $pager = [
            'messages' => is_array($pager) ? $pager : [],
            'total' => is_array($pager) ? count($pager) : 0,
            'page' => 1,
            'per_page' => mail_page_size(),
            'pages' => 1,
        ];
    }
} catch (Throwable $error) {
    $pager = ['messages' => [], 'total' => 0, 'page' => 1, 'per_page' => mail_page_size(), 'pages' => 1];
    $listError = $error->getMessage();
}
$messages = $pager['messages'];
$page = (int) ($pager['page'] ?? 1);
$message = $openId !== '' ? get_message($user, $folder, $openId) : null;
$flash = take_flash();
$staff = list_employees(true);
$signature = user_signature($user);
$signatureImage = $signature['image'] !== null ? 'data:' . $signature['type'] . ';base64,' . base64_encode($signature['image']) : '';
$hasSignature = $signature['text'] !== '' || $signatureImage !== '';

$composeOpen = isset($_GET['compose']) || isset($_GET['reply']) || isset($_GET['draft']);
$prefill = ['to' => [], 'cc' => [], 'custom_to' => '', 'custom_cc' => '', 'all_staff' => false, 'subject' => '', 'body' => ''];
$draftId = 0;
if (isset($_GET['reply'])) {
    $replyTo = get_message($user, $folder, (string) $_GET['reply']);
    if ($replyTo) {
        if (strtolower($replyTo['from_email']) !== strtolower($user['email'])) {
            $prefill['to'] = [strtolower($replyTo['from_email'])];
        }
        $prefill['subject'] = 'Re: ' . preg_replace('/^Re:\s*/i', '', $replyTo['subject']);
        $prefill['body'] = "\n\nOn " . date('M j, Y g:i A', strtotime($replyTo['message_date'])) . ', ' . $replyTo['from_name'] . " wrote:\n" . $replyTo['body'];
    }
}
if (isset($_GET['draft'])) {
    $draft = get_draft($user['email'], (int) $_GET['draft']);
    if ($draft) {
        $draftId = (int) $draft['id'];
        $prefill = [
            'to' => array_map('strtolower', $draft['to']),
            'cc' => array_map('strtolower', $draft['cc']),
            'custom_to' => (string) $draft['custom_to'],
            'custom_cc' => (string) $draft['custom_cc'],
            'all_staff' => (bool) $draft['all_staff'],
            'subject' => (string) $draft['subject'],
            'body' => (string) $draft['body'],
        ];
    } else {
        $composeOpen = false;
    }
}
// Staff picked in a reply or draft who are not external addresses.
$staffEmails = array_map(function ($person) { return strtolower($person['email']); }, $staff);
$externalTo = array_diff($prefill['to'], $staffEmails);
if ($externalTo) {
    $prefill['custom_to'] = trim(implode(', ', $externalTo) . ($prefill['custom_to'] !== '' ? ', ' . $prefill['custom_to'] : ''), ', ');
}

function mail_html_document(string $html): string
{
    return '<!DOCTYPE html><html><head><meta charset="utf-8">'
        . '<meta http-equiv="Content-Security-Policy" content="script-src \'none\'; object-src \'none\'; frame-src \'none\'">'
        . '<base target="_blank">'
        . '<style>html,body{margin:0;padding:0}body{font-family:"Segoe UI",Arial,sans-serif;font-size:14px;line-height:1.6;color:#2a2a32;overflow-wrap:anywhere}img{max-width:100% !important;height:auto !important}table{max-width:100%}</style>'
        . '</head><body>' . $html . '</body></html>';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e(folder_label($folder)) ?> · <?= e((string) config('company_name')) ?> Mail</title>
  <link rel="icon" href="assets/logo.svg">
  <link rel="stylesheet" href="assets/app.css">
</head>
<body>
  <div class="shell">
    <aside class="sidebar" id="sidebar">
      <div class="side-brand">
        <img src="assets/logo.svg" alt="">
        <div>
          <span>Walls and Gates</span>
          <strong>Mail</strong>
        </div>
      </div>
      <a class="nav-btn compose-btn" href="mail.php?folder=<?= e($folder) ?>&compose=1">Compose</a>
      <?php foreach ($folders as $item): ?>
        <a class="folder-link <?= $item['id'] === $folder ? 'active' : '' ?>" href="mail.php?folder=<?= e($item['id']) ?>">
          <span><?= e($item['label']) ?></span>
          <?php if ($item['unread']): ?><span><?= (int) $item['unread'] ?></span><?php endif; ?>
        </a>
      <?php endforeach; ?>
      <?php if ($user['role'] === 'admin'): ?>
        <a class="folder-link" href="admin.php"><span>Admin</span></a>
      <?php endif; ?>
    </aside>
    <section class="main">
      <header class="topbar">
        <button class="menu-btn" type="button" data-open="sidebar">☰</button>
        <form class="search" method="get">
          <input type="hidden" name="folder" value="<?= e($folder) ?>">
          <input name="q" value="<?= e($query) ?>" placeholder="Search mail">
        </form>
        <div class="account">
          <button class="avatar" type="button" data-open="account"><?= e(initials($user['name'])) ?></button>
          <div class="menu" id="account" hidden>
            <p><?= e($user['email']) ?></p>
            <button type="button" data-open="signature">Signature</button>
            <button type="button" data-open="password">Change password</button>
            <a href="logout.php">Sign out</a>
          </div>
        </div>
      </header>
      <?php if ($flash): ?><p class="alert <?= $flash['type'] === 'error' ? 'error' : 'ok' ?>" style="margin:0 12px 8px"><?= e($flash['message']) ?></p><?php endif; ?>
      <?php if ($listError !== ''): ?><p class="alert error" style="margin:0 12px 8px"><?= e($listError) ?></p><?php endif; ?>
      <div class="content">
        <div class="list <?= $message ? 'hide' : '' ?>">
          <div class="list-head">
            <h2><?= e(folder_label($folder)) ?></h2>
            <span class="count"><?= (int) $pager['total'] ?> <?= (int) $pager['total'] === 1 ? 'message' : 'messages' ?></span>
          </div>
          <?php if (!$messages): ?>
            <p class="empty">No messages in this folder.</p>
          <?php endif; ?>
          <?php foreach ($messages as $item): ?>
            <?php
              if (!is_array($item)) {
                  continue;
              }
              $itemId = (string) ($item['id'] ?? $item['draft_id'] ?? '');
              if ($itemId === '') {
                  continue;
              }
              $href = isset($item['draft_id']) && !isset($item['id'])
                  ? 'mail.php?folder=drafts&draft=' . (int) $item['draft_id']
                  : 'mail.php?folder=' . urlencode($folder)
                      . '&id=' . urlencode($itemId)
                      . ($query !== '' ? '&q=' . urlencode($query) : '')
                      . ($page > 1 ? '&page=' . $page : '');
              $isActive = $itemId === (string) ($message['id'] ?? '');
            ?>
            <a class="msg <?= $isActive ? 'active' : '' ?>" href="<?= e($href) ?>">
              <span class="badge"><?= e(initials((string) ($item['from_name'] ?? 'U'))) ?></span>
              <span style="min-width:0;flex:1">
                <span style="display:flex;gap:8px">
                  <span class="who" style="<?= (int) ($item['seen'] ?? 1) ? '' : 'font-weight:700' ?>">
                    <?php if (isset($item['draft_id']) && !isset($item['folder'])): ?><span class="draft-tag">Draft</span><?php endif; ?>
                    <?= e(in_array($folder, ['sent', 'drafts'], true) ? (implode(', ', $item['to'] ?? []) ?: '(no recipients)') : (string) ($item['from_name'] ?? '')) ?>
                  </span>
                  <time><?= e(format_mail_date((string) ($item['message_date'] ?? ''))) ?></time>
                </span>
                <span class="sub" style="<?= (int) ($item['seen'] ?? 1) ? '' : 'font-weight:700' ?>"><?= e((string) ($item['subject'] ?? '(no subject)')) ?></span>
                <span class="snip"><?= e((string) ($item['snippet'] ?? '')) ?></span>
              </span>
              <span><?= (int) ($item['starred'] ?? 0) ? '★' : '☆' ?></span>
            </a>
          <?php endforeach; ?>
          <?php if ((int) $pager['pages'] > 1): ?>
            <?php
              $pagerBase = 'mail.php?folder=' . urlencode($folder);
              if ($query !== '') {
                  $pagerBase .= '&q=' . urlencode($query);
              }
            ?>
            <nav class="list-pager" aria-label="Message pages">
              <?php if ($page > 1): ?>
                <a href="<?= e($pagerBase . '&page=' . ($page - 1)) ?>">Newer</a>
              <?php else: ?>
                <span class="disabled">Newer</span>
              <?php endif; ?>
              <span class="pager-status">Page <?= (int) $page ?> of <?= (int) $pager['pages'] ?></span>
              <?php if ($page < (int) $pager['pages']): ?>
                <a href="<?= e($pagerBase . '&page=' . ($page + 1)) ?>">Older</a>
              <?php else: ?>
                <span class="disabled">Older</span>
              <?php endif; ?>
            </nav>
          <?php endif; ?>
        </div>
        <div class="reader <?= $message ? 'show' : '' ?>">
          <?php if ($message): ?>
            <div class="reader-head">
              <a href="mail.php?folder=<?= e($folder) ?>">Back</a>
              <form method="post" style="display:inline"><?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="folder" value="<?= e($folder) ?>">
                <input type="hidden" name="id" value="<?= e((string) $message['id']) ?>">
                <button type="submit">Delete</button>
              </form>
              <form method="post" style="display:inline"><?= csrf_field() ?>
                <input type="hidden" name="action" value="star">
                <input type="hidden" name="folder" value="<?= e($folder) ?>">
                <input type="hidden" name="id" value="<?= e((string) $message['id']) ?>">
                <?php if ((int) $message['starred']): ?><input type="hidden" name="starred" value="1"><?php endif; ?>
                <button type="submit"><?= (int) $message['starred'] ? 'Unstar' : 'Star' ?></button>
              </form>
              <a href="mail.php?folder=<?= e($folder) ?>&id=<?= e((string) $message['id']) ?>&reply=<?= e((string) $message['id']) ?>">Reply</a>
            </div>
            <article>
              <h1><?= e($message['subject']) ?></h1>
              <div class="meta">
                <span class="badge"><?= e(initials($message['from_name'])) ?></span>
                <div>
                  <p><strong><?= e($message['from_name']) ?></strong> <span class="muted">&lt;<?= e($message['from_email']) ?>&gt;</span></p>
                  <p class="muted">
                    to <?= e(implode(', ', $message['to']) ?: 'me') ?>
                    <?php if (!empty($message['cc'])): ?> · cc <?= e(implode(', ', $message['cc'])) ?><?php endif; ?>
                  </p>
                </div>
              </div>
              <?php
                $messageHtml = (string) ($message['html'] ?? $message['html_body'] ?? '');
              ?>
              <?php if ($messageHtml !== '' && $messageHtml !== plain_body_to_html((string) ($message['body'] ?? ''))): ?>
                <iframe class="mail-html" title="Message" sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox" srcdoc="<?= e(mail_html_document($messageHtml)) ?>"></iframe>
              <?php elseif ($messageHtml !== ''): ?>
                <div class="reader-body reader-html"><?= $messageHtml ?></div>
              <?php else: ?>
                <pre style="white-space:pre-wrap;font:inherit;line-height:1.6"><?= e($message['body']) ?></pre>
              <?php endif; ?>
              <?php if (!empty($message['attachments'])): ?>
                <div class="attach-received">
                  <p class="muted"><?= count($message['attachments']) ?> attachment<?= count($message['attachments']) === 1 ? '' : 's' ?></p>
                  <?php foreach ($message['attachments'] as $n => $file): ?>
                    <a class="attach-card" href="attachment.php?folder=<?= e($folder) ?>&message=<?= e((string) $message['id']) ?>&i=<?= (int) $n ?>">
                      <span class="attach-icon"><?= e(strtoupper(pathinfo($file['name'], PATHINFO_EXTENSION) ?: 'FILE')) ?></span>
                      <span class="attach-meta"><strong><?= e($file['name']) ?></strong><small><?= e(format_bytes((int) $file['size'])) ?> · Download</small></span>
                    </a>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
            </article>
          <?php else: ?>
            <div class="empty">Select a message to read it</div>
          <?php endif; ?>
        </div>
      </div>
    </section>
  </div>

  <div class="compose <?= $composeOpen ? 'open' : '' ?>" id="compose" role="dialog" aria-modal="true" aria-labelledby="compose-title" <?= $composeOpen ? '' : 'hidden' ?>>
    <div class="compose-backdrop" id="compose-backdrop" tabindex="-1"></div>
    <form method="post" enctype="multipart/form-data" class="compose-panel" id="compose-form"
          data-file-limit="<?= (int) $limits['file'] ?>" data-total-limit="<?= (int) $limits['total'] ?>" data-count-limit="<?= (int) $limits['count'] ?>"
          data-back="mail.php?folder=<?= e($folder) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="send">
      <input type="hidden" name="folder" value="<?= e($folder) ?>">
      <input type="hidden" name="draft_id" value="<?= $draftId ?: '' ?>">

      <header class="compose-head">
        <div class="compose-head-copy">
          <span class="compose-kicker"><?= $draftId ? 'Draft' : (isset($_GET['reply']) ? 'Reply' : 'New message') ?></span>
          <strong id="compose-title"><?= $draftId ? e((string) ($prefill['subject'] ?: 'Edit draft')) : 'Compose' ?></strong>
        </div>
        <div class="compose-head-actions">
          <button type="button" class="compose-icon-btn compose-size-toggle" id="compose-size-toggle" aria-pressed="false" aria-label="Expand compose" title="Expand">
            <svg class="icon-expand" width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M14 4h6v6M10 20H4v-6M20 4l-7 7M4 20l7-7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
            <svg class="icon-contract" width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M20 4l-6 6M14 4v6h6M4 20l6-6M10 20v-6H4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
          </button>
          <button type="button" class="compose-icon-btn" id="compose-close" aria-label="Close compose" title="Close">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
          </button>
        </div>
      </header>

      <div class="compose-body" id="compose-body">
        <div class="compose-recipients">
          <div class="to-row">
            <span class="compose-field-label">To</span>
            <?php if (can_send_all_staff($user)): ?>
            <label class="compose-check">
              <input type="checkbox" name="all_staff" value="1" <?= $prefill['all_staff'] ? 'checked' : '' ?>>
              <span>All staff</span>
            </label>
            <?php endif; ?>
            <div class="compose-copy-toggles">
              <button class="compose-cc-toggle" type="button" id="cc-toggle" aria-expanded="<?= ($prefill['cc'] || $prefill['custom_cc'] !== '') ? 'true' : 'false' ?>" aria-controls="ccbox">Cc</button>
            </div>
          </div>

          <div id="tobox">
            <div class="compose-external">
              <input name="custom_to" type="text" value="<?= e($prefill['custom_to']) ?>" placeholder="External addresses, comma-separated" autocomplete="email">
            </div>
            <div class="cc-tools">
              <input id="to-filter" type="search" placeholder="Search staff by name or email" autocomplete="off">
            </div>
            <div class="chips" id="to-chips"></div>
            <ul class="cc-list" id="to-list">
              <?php foreach ($staff as $person): ?>
                <?php if (strtolower($person['email']) === strtolower($user['email'])) continue; ?>
                <li>
                  <label data-name="<?= e(strtolower($person['name'] . ' ' . $person['email'])) ?>">
                    <input type="checkbox" name="to[]" value="<?= e($person['email']) ?>" <?= in_array(strtolower($person['email']), $prefill['to'], true) ? 'checked' : '' ?>>
                    <span class="badge"><?= e(initials($person['name'])) ?></span>
                    <span class="who"><?= e($person['name']) ?><br><small><?= e($person['email']) ?></small></span>
                  </label>
                </li>
              <?php endforeach; ?>
              <li class="no-match" hidden>No staff match your search.</li>
            </ul>
          </div>

          <div id="ccbox" <?= ($prefill['cc'] || $prefill['custom_cc'] !== '') ? '' : 'hidden' ?>>
            <div class="cc-tools">
              <strong>Cc</strong>
              <input id="cc-filter" type="search" placeholder="Search staff to copy" autocomplete="off">
              <button class="linkish" type="button" id="cc-all">Select all</button>
              <button class="linkish" type="button" id="cc-clear">Clear</button>
            </div>
            <div class="compose-external">
              <input name="custom_cc" type="text" value="<?= e($prefill['custom_cc']) ?>" placeholder="External CC addresses, comma-separated" autocomplete="email">
            </div>
            <p class="compose-hint">You can also Cc yourself.</p>
            <div class="chips" id="cc-chips"></div>
            <ul class="cc-list" id="cc-list">
              <?php foreach ($staff as $person): ?>
                <?php
                  $isSelf = strtolower($person['email']) === strtolower($user['email']);
                  $personLabel = $isSelf ? $person['name'] . ' (you)' : $person['name'];
                ?>
                <li>
                  <label data-name="<?= e(strtolower($person['name'] . ' ' . $person['email'] . ($isSelf ? ' you me self' : ''))) ?>">
                    <input type="checkbox" name="cc[]" value="<?= e($person['email']) ?>" <?= in_array(strtolower($person['email']), $prefill['cc'], true) ? 'checked' : '' ?>>
                    <span class="badge"><?= e(initials($person['name'])) ?></span>
                    <span class="who"><?= e($personLabel) ?><br><small><?= e($person['email']) ?></small></span>
                  </label>
                </li>
              <?php endforeach; ?>
              <li class="no-match" hidden>No staff match your search.</li>
            </ul>
          </div>
        </div>

        <div class="compose-editor">
          <input name="subject" type="text" placeholder="Subject" value="<?= e($prefill['subject']) ?>" autocomplete="off">
          <textarea name="body" placeholder="Write your message…"><?= e($prefill['body']) ?></textarea>
          <?php if ($hasSignature): ?>
            <div class="compose-signature-preview" id="sig-preview" aria-label="Signature preview">
              <div class="compose-signature-label">
                <span>Signature</span>
                <label class="compose-check" style="background:transparent;padding:0">
                  <input type="checkbox" name="include_signature" value="1" checked>
                  <span>Include</span>
                </label>
              </div>
              <?php if ($signature['text'] !== ''): ?>
                <pre class="compose-signature-text"><?= e($signature['text']) ?></pre>
              <?php endif; ?>
              <?php if ($signatureImage !== ''): ?>
                <img class="compose-signature-image" src="<?= e($signatureImage) ?>" alt="Signature image">
              <?php endif; ?>
            </div>
          <?php else: ?>
            <div class="compose-signature-empty">
              <span class="muted">No signature yet.</span>
              <button type="button" class="linkish" data-open="signature">Add one</button>
            </div>
          <?php endif; ?>
        </div>

        <div class="compose-attachments" id="attachment-drop">
          <div class="compose-attach-row">
            <label class="file-picker" id="attachment-label" for="attach-input">
              <input type="file" name="attachments[]" id="attach-input" multiple>
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M21.4 11.6l-8.5 8.5a5 5 0 01-7.1-7.1l8.5-8.5a3.2 3.2 0 014.5 4.5l-8.1 8.1a1.4 1.4 0 01-2-2l7.4-7.4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
              Attach files
            </label>
            <span class="muted compose-attach-limit">Up to <?= (int) $limits['count'] ?> files · <?= e(format_bytes((int) $limits['file'])) ?> each</span>
            <button class="linkish" type="button" id="attach-btn" hidden>Attach</button>
          </div>
          <div class="attach-list attachment-list" id="attach-list"></div>
          <p class="attach-warning" id="attach-warning" hidden></p>
        </div>
      </div>

      <footer class="compose-foot">
        <button class="btn compose-send" type="submit" id="send-btn">
          <span>Send</span>
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 12h14M13 6l6 6-6 6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
        </button>
        <span class="muted draft-status" id="draft-status"><?= $draftId ? 'Draft saved' : '' ?></span>
        <button class="linkish compose-discard" type="button" id="compose-discard">Discard</button>
      </footer>
    </form>
  </div>

  <div class="modal preview-modal" id="attach-preview">
    <div class="preview-box">
      <header>
        <strong id="preview-title">Preview</strong>
        <button type="button" data-close="attach-preview" aria-label="Close preview">×</button>
      </header>
      <div class="preview-body" id="preview-body"></div>
    </div>
  </div>

  <div class="modal" id="signature">
    <form method="post" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="signature">
      <input type="hidden" name="folder" value="<?= e($folder) ?>">
      <header>
        <strong>Email signature</strong>
        <button type="button" data-close="signature">×</button>
      </header>
      <div class="body">
        <p class="muted" style="margin-top:0">Added to the end of every message you send. The image is sent inside the email, so recipients see the picture itself.</p>
        <label>Signature text
          <textarea name="signature_text" rows="4" style="min-height:90px" placeholder="Jane Mensah&#10;Accounts Officer, Walls and Gates&#10;+233 20 000 0000"><?= e($signature['text']) ?></textarea>
        </label>
        <label>Signature image (PNG, JPG or GIF, up to 500 KB)
          <input type="file" name="signature_image" id="sig-file" accept="image/png,image/jpeg,image/gif" style="margin-top:6px">
        </label>
        <div class="sig-preview" id="sig-modal-preview" <?= $signatureImage === '' ? 'hidden' : '' ?>>
          <img id="sig-modal-img" src="<?= e($signatureImage) ?>" alt="Signature image preview">
        </div>
        <?php if ($signatureImage !== ''): ?>
          <label style="display:flex;gap:8px;align-items:center;margin-top:8px"><input type="checkbox" name="remove_image" value="1" style="width:auto;margin:0"> Remove the current image</label>
        <?php endif; ?>
      </div>
      <footer>
        <button class="btn" type="submit">Save signature</button>
        <button class="linkish" type="button" data-close="signature">Cancel</button>
      </footer>
    </form>
  </div>

  <div class="modal" id="password">
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="password">
      <input type="hidden" name="folder" value="<?= e($folder) ?>">
      <header>
        <strong>Change password</strong>
        <button type="button" data-close="password">×</button>
      </header>
      <div class="body">
        <p class="muted">Set a recovery answer, such as a childhood pet name, so you can reset the password later.</p>
        <label>Current password<input type="password" name="current_password" required></label>
        <label>New password<input type="password" name="new_password" minlength="8" required></label>
        <label>Confirm new password<input type="password" name="confirm_password" minlength="8" required></label>
        <label>Recovery answer<input type="text" name="recovery" required placeholder="e.g. Bella" autocomplete="off"></label>
      </div>
      <footer>
        <button class="btn" type="submit">Update password</button>
        <button class="linkish" type="button" data-close="password">Cancel</button>
      </footer>
    </form>
  </div>

  <script>
  (function () {
    function $(sel, root) { return (root || document).querySelector(sel); }
    function $$(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }
    function formatBytes(n) {
      if (n >= 1048576) return (n / 1048576).toFixed(1) + " MB";
      if (n >= 1024) return Math.round(n / 1024) + " KB";
      return n + " B";
    }

    /* ---------- open / close panels ---------- */
    $$("[data-open]").forEach(function (button) {
      button.addEventListener("click", function () {
        var el = document.getElementById(button.getAttribute("data-open"));
        if (!el) return;
        if (el.classList.contains("compose") || el.classList.contains("modal") || el.classList.contains("sidebar")) {
          el.classList.add("open");
        }
        el.hidden = false;
        var menu = document.getElementById("account");
        if (menu && button.closest("#account")) menu.hidden = true;
      });
    });
    $$("[data-close]").forEach(function (button) {
      button.addEventListener("click", function () {
        var el = document.getElementById(button.getAttribute("data-close"));
        if (!el) return;
        el.classList.remove("open");
        if (el.classList.contains("menu")) el.hidden = true;
        if (el.id === "attach-preview") clearPreview();
      });
    });

    /* ---------- received HTML mail: size the frame to its content ---------- */
    $$("iframe.mail-html").forEach(function (frame) {
      function fit() {
        try {
          var doc = frame.contentDocument;
          if (doc && doc.documentElement) frame.style.height = (doc.documentElement.scrollHeight + 8) + "px";
        } catch (e) { /* ignore */ }
      }
      function watch() {
        fit();
        try {
          $$("img", frame.contentDocument).forEach(function (img) { img.addEventListener("load", fit); });
          if (window.ResizeObserver) new ResizeObserver(fit).observe(frame.contentDocument.body);
        } catch (e) { /* ignore */ }
      }
      frame.addEventListener("load", watch);
      // The frame may already have loaded before this script ran.
      try {
        if (frame.contentDocument && frame.contentDocument.readyState === "complete" && frame.contentDocument.body) watch();
      } catch (e) { /* ignore */ }
      window.addEventListener("resize", fit);
    });

    var form = document.getElementById("compose-form");
    if (!form) return;

    /* ---------- recipients: search, chips, To/Cc sync ---------- */
    // Pressing Enter in a one-line field must not send the message.
    $$("input", form).forEach(function (input) {
      if (input.type === "file" || input.type === "checkbox" || input.type === "hidden") return;
      input.addEventListener("keydown", function (event) {
        if (event.key === "Enter") event.preventDefault();
      });
    });

    function setupFilter(inputId, listId) {
      var input = document.getElementById(inputId);
      var list = document.getElementById(listId);
      if (!input || !list) return;
      function apply() {
        var q = input.value.trim().toLowerCase();
        var shown = 0;
        $$("label[data-name]", list).forEach(function (label) {
          var match = q === "" || label.getAttribute("data-name").indexOf(q) !== -1;
          label.parentElement.style.display = match ? "" : "none";
          if (match) shown++;
        });
        var none = $(".no-match", list);
        if (none) none.hidden = shown > 0;
      }
      input.addEventListener("input", apply);
      input.addEventListener("search", apply);
      // Enter picks the first match, then clears the search for the next name.
      input.addEventListener("keydown", function (event) {
        if (event.key !== "Enter") return;
        var first = $$("label[data-name]", list).filter(function (label) {
          var box = $("input", label);
          return label.parentElement.style.display !== "none" && !box.disabled && !box.checked;
        })[0];
        if (first && input.value.trim() !== "") {
          $("input", first).checked = true;
          input.value = "";
          apply();
          syncRecipients();
          scheduleSave();
        }
      });
    }
    setupFilter("to-filter", "to-list");
    setupFilter("cc-filter", "cc-list");

    function renderChips(containerId, boxes) {
      var chips = document.getElementById(containerId);
      if (!chips) return;
      chips.innerHTML = "";
      boxes.forEach(function (box) {
        var chip = document.createElement("span");
        chip.className = "chip";
        chip.textContent = box.value;
        var x = document.createElement("button");
        x.type = "button";
        x.textContent = "×";
        x.setAttribute("aria-label", "Remove " + box.value);
        x.addEventListener("click", function () { box.checked = false; syncRecipients(); scheduleSave(); });
        chip.appendChild(x);
        chips.appendChild(chip);
      });
    }

    var allStaffBox = $("input[name=all_staff]", form);
    var toStaffBoxes = $$("#to-list input[type=checkbox]");
    var toList = document.getElementById("to-list");
    var toBox = document.getElementById("tobox");
    var syncingAllStaff = false;

    function lockToList(locked) {
      if (toBox) toBox.classList.toggle("all-staff-locked", !!locked);
      if (toList) toList.setAttribute("aria-disabled", locked ? "true" : "false");
      toStaffBoxes.forEach(function (box) {
        box.checked = locked ? true : box.checked;
        box.disabled = !!locked;
        if (box.parentElement) box.parentElement.style.opacity = locked ? "0.55" : "";
      });
    }

    function setAllStaffRecipients(on) {
      syncingAllStaff = true;
      lockToList(!!on);
      syncingAllStaff = false;
    }

    function syncAllStaffToggle() {
      if (!allStaffBox || !toStaffBoxes.length || syncingAllStaff) return;
      // Only auto-check All staff when every person is selected; never unlock via individual clicks while All staff is on.
      if (allStaffBox.checked) {
        lockToList(true);
        return;
      }
      var everyChecked = toStaffBoxes.every(function (box) { return box.checked; });
      if (everyChecked && toStaffBoxes.length) {
        allStaffBox.checked = true;
        lockToList(true);
      }
    }

    function syncRecipients() {
      var taken = {};
      if (allStaffBox && allStaffBox.checked) {
        lockToList(true);
        toStaffBoxes.forEach(function (box) {
          taken[box.value.toLowerCase()] = true;
        });
      } else {
        lockToList(false);
        toStaffBoxes.forEach(function (box) {
          if (box.checked) taken[box.value.toLowerCase()] = true;
        });
      }

      $$("#cc-list input[type=checkbox]").forEach(function (box) {
        var inTo = !!taken[box.value.toLowerCase()];
        // Sender may stay on Cc even when All staff is selected (self is not in To).
        box.disabled = inTo;
        if (inTo) box.checked = false;
        if (box.parentElement) box.parentElement.style.opacity = inTo ? "0.45" : "";
      });

      renderChips("to-chips", allStaffBox && allStaffBox.checked ? [] : $$("#to-list input:checked"));
      renderChips("cc-chips", $$("#cc-list input:checked"));
    }

    // Block clicks on the staff list while All staff is on (labels can still receive clicks in some browsers).
    if (toList) {
      toList.addEventListener("click", function (event) {
        if (!allStaffBox || !allStaffBox.checked) return;
        event.preventDefault();
        event.stopPropagation();
      }, true);
    }

    if (allStaffBox) {
      allStaffBox.addEventListener("change", function () {
        setAllStaffRecipients(allStaffBox.checked);
        syncRecipients();
        scheduleSave();
      });
    }
    toStaffBoxes.forEach(function (box) {
      box.addEventListener("click", function (event) {
        if (allStaffBox && allStaffBox.checked) {
          event.preventDefault();
          box.checked = true;
        }
      });
      box.addEventListener("change", function () {
        if (syncingAllStaff) return;
        if (allStaffBox && allStaffBox.checked) {
          box.checked = true;
          return;
        }
        syncAllStaffToggle();
        syncRecipients();
        scheduleSave();
      });
    });
    $$("#ccbox input[type=checkbox]").forEach(function (box) {
      box.addEventListener("change", function () {
        syncRecipients();
        scheduleSave();
      });
    });
    syncRecipients();

    var ccAll = document.getElementById("cc-all");
    var ccClear = document.getElementById("cc-clear");
    if (ccAll) ccAll.addEventListener("click", function () {
      $$("#cc-list input[type=checkbox]").forEach(function (box) {
        if (!box.disabled && box.closest("li").style.display !== "none") box.checked = true;
      });
      syncRecipients();
      scheduleSave();
    });
    if (ccClear) ccClear.addEventListener("click", function () {
      $$("#cc-list input[type=checkbox]").forEach(function (box) { box.checked = false; });
      syncRecipients();
      scheduleSave();
    });

    /* ---------- attachments with preview ---------- */
    var fileInput = document.getElementById("attach-input");
    var list = document.getElementById("attach-list");
    var warning = document.getElementById("attach-warning");
    var fileLimit = +form.getAttribute("data-file-limit");
    var totalLimit = +form.getAttribute("data-total-limit");
    var countLimit = +form.getAttribute("data-count-limit");
    var picked = [];
    var canEditFiles = typeof DataTransfer !== "undefined";

    var attachBtn = document.getElementById("attach-btn");
    if (attachBtn) attachBtn.addEventListener("click", function () { fileInput.click(); });

    var ccToggle = document.getElementById("cc-toggle");
    var ccBoxEl = document.getElementById("ccbox");
    if (ccToggle && ccBoxEl) {
      ccToggle.addEventListener("click", function () {
        var open = ccBoxEl.hidden;
        ccBoxEl.hidden = !open;
        ccToggle.setAttribute("aria-expanded", open ? "true" : "false");
        ccToggle.classList.toggle("is-active", open);
      });
      if (!ccBoxEl.hidden) ccToggle.classList.add("is-active");
    }

    function syncInput() {
      if (!canEditFiles) return;
      try {
        var dt = new DataTransfer();
        picked.forEach(function (file) { dt.items.add(file); });
        fileInput.files = dt.files;
      } catch (e) { canEditFiles = false; }
    }

    function problems() {
      var total = 0;
      var issues = [];
      picked.forEach(function (file) {
        total += file.size;
        if (file.size > fileLimit) issues.push(file.name + " is larger than " + formatBytes(fileLimit) + ".");
      });
      if (total > totalLimit) issues.push("Attachments total " + formatBytes(total) + "; the limit is " + formatBytes(totalLimit) + ".");
      if (picked.length > countLimit) issues.push("You can attach up to " + countLimit + " files.");
      return issues;
    }

    function renderFiles() {
      list.innerHTML = "";
      picked.forEach(function (file, index) {
        var card = document.createElement("div");
        card.className = "attach-card";
        var thumb;
        if (/^image\//.test(file.type)) {
          thumb = document.createElement("img");
          thumb.className = "attach-thumb";
          thumb.alt = "";
          thumb.src = URL.createObjectURL(file);
          thumb.onload = function () { URL.revokeObjectURL(thumb.src); };
        } else {
          thumb = document.createElement("span");
          thumb.className = "attach-icon";
          var ext = (file.name.split(".").pop() || "file");
          thumb.textContent = (ext === file.name ? "FILE" : ext).slice(0, 4).toUpperCase();
        }
        var meta = document.createElement("span");
        meta.className = "attach-meta";
        var name = document.createElement("strong");
        name.textContent = file.name;
        var size = document.createElement("small");
        size.textContent = formatBytes(file.size);
        meta.appendChild(name);
        meta.appendChild(size);
        var view = document.createElement("button");
        view.type = "button";
        view.className = "linkish";
        view.textContent = "Preview";
        view.addEventListener("click", function () { openPreview(file); });
        card.appendChild(thumb);
        card.appendChild(meta);
        card.appendChild(view);
        if (canEditFiles) {
          var remove = document.createElement("button");
          remove.type = "button";
          remove.className = "attach-remove";
          remove.textContent = "×";
          remove.setAttribute("aria-label", "Remove " + file.name);
          remove.addEventListener("click", function () {
            picked.splice(index, 1);
            syncInput();
            renderFiles();
          });
          card.appendChild(remove);
        }
        thumb.addEventListener("click", function () { openPreview(file); });
        list.appendChild(card);
      });
      var issues = problems();
      warning.hidden = issues.length === 0;
      warning.textContent = issues.join(" ");
    }

    fileInput.addEventListener("change", function () {
      var incoming = Array.prototype.slice.call(fileInput.files || []);
      if (!canEditFiles) {
        picked = incoming; // older browsers replace the selection each time
      } else {
        incoming.forEach(function (file) {
          var dup = picked.some(function (f) { return f.name === file.name && f.size === file.size && f.lastModified === file.lastModified; });
          if (!dup) picked.push(file);
        });
      }
      syncInput();
      renderFiles();
    });

    var previewUrl = null;
    function clearPreview() {
      if (previewUrl) URL.revokeObjectURL(previewUrl);
      previewUrl = null;
      document.getElementById("preview-body").innerHTML = "";
    }
    function openPreview(file) {
      clearPreview();
      var body = document.getElementById("preview-body");
      document.getElementById("preview-title").textContent = file.name + " · " + formatBytes(file.size);
      var type = file.type || "";
      var lower = file.name.toLowerCase();
      if (/^image\//.test(type)) {
        previewUrl = URL.createObjectURL(file);
        var img = document.createElement("img");
        img.src = previewUrl;
        img.alt = file.name;
        body.appendChild(img);
      } else if (type === "application/pdf" || /\.pdf$/.test(lower)) {
        previewUrl = URL.createObjectURL(new Blob([file], { type: "application/pdf" }));
        var frame = document.createElement("iframe");
        frame.src = previewUrl;
        frame.title = file.name;
        body.appendChild(frame);
      } else if (/^video\//.test(type) || /^audio\//.test(type)) {
        previewUrl = URL.createObjectURL(file);
        var media = document.createElement(/^video\//.test(type) ? "video" : "audio");
        media.controls = true;
        media.src = previewUrl;
        body.appendChild(media);
      } else if (/^text\//.test(type) || /\.(txt|csv|json|md|log|xml)$/.test(lower)) {
        var pre = document.createElement("pre");
        pre.textContent = "Loading…";
        body.appendChild(pre);
        file.slice(0, 200000).text().then(function (text) {
          pre.textContent = text + (file.size > 200000 ? "\n\n… (only the beginning is shown)" : "");
        });
      } else {
        var note = document.createElement("div");
        note.className = "preview-none";
        note.innerHTML = "<strong></strong><p>This type of file can't be previewed in the browser. It will be sent as an attachment.</p>";
        note.querySelector("strong").textContent = file.name;
        body.appendChild(note);
      }
      document.getElementById("attach-preview").classList.add("open");
    }

    /* ---------- drafts: save automatically while typing ---------- */
    var draftInput = form.querySelector("input[name=draft_id]");
    var statusEl = document.getElementById("draft-status");
    var compose = document.getElementById("compose");
    if (compose && compose.classList.contains("open")) {
      document.body.classList.add("compose-open");
      document.documentElement.classList.add("compose-open");
      compose.hidden = false;
    }
    var backdrop = document.getElementById("compose-backdrop");
    if (backdrop) {
      backdrop.addEventListener("click", function () {
        var closeBtn = document.getElementById("compose-close");
        if (closeBtn) closeBtn.click();
      });
    }
    var timer = null;
    var dirty = false;
    var sending = false;
    var chain = Promise.resolve();

    function draftData() {
      var data = new FormData(form);
      data.delete("attachments[]");
      data.set("action", "save");
      return data;
    }
    //****** start compose
    
      // Expand / contract the compose panel.
      
      var composeForm = document.getElementById("compose-form");
      var sizeToggle = document.getElementById("compose-size-toggle");
      function setComposeExpanded(expanded) {
        if (!compose || !sizeToggle) return;
        compose.classList.toggle("is-expanded", expanded);
        sizeToggle.setAttribute("aria-pressed", expanded ? "true" : "false");
        sizeToggle.setAttribute("aria-label", expanded ? "Contract compose" : "Expand compose");
        sizeToggle.setAttribute("title", expanded ? "Contract" : "Expand");
        try { localStorage.setItem("staffmail.composeExpanded", expanded ? "1" : "0"); } catch (e) {}
      }
      if (sizeToggle && compose) {
        var savedExpanded = false;
        try { savedExpanded = localStorage.getItem("staffmail.composeExpanded") === "1"; } catch (e) {}
        setComposeExpanded(savedExpanded);
        sizeToggle.addEventListener("click", function (event) {
          event.preventDefault();
          event.stopPropagation();
          setComposeExpanded(!compose.classList.contains("is-expanded"));
        });
      }

      // Keep mouse-wheel / touch scrolling inside the compose panel instead of the page.
      if (compose) {
        var stopPageScroll = function (event) {
          var scroller = event.target.closest && event.target.closest(".compose-body, .cc-list, textarea");
          if (!scroller) { event.preventDefault(); return; }
          if (event.type !== "wheel") return;
          var atTop = scroller.scrollTop <= 0 && event.deltaY < 0;
          var atBottom = scroller.scrollTop + scroller.clientHeight >= scroller.scrollHeight - 1 && event.deltaY > 0;
          if ((atTop || atBottom) && scroller !== event.target.closest(".compose-body")) {
            var body = document.getElementById("compose-body");
            if (body && body.scrollHeight > body.clientHeight) {
              body.scrollTop += event.deltaY;
            }
            event.preventDefault();
          } else if (atTop || atBottom) {
            event.preventDefault();
          }
        };
        compose.addEventListener("wheel", stopPageScroll, { passive: false });
        compose.addEventListener("touchmove", function (event) {
          if (!(event.target.closest && event.target.closest(".compose-body, .cc-list, textarea"))) event.preventDefault();
        }, { passive: false });
      }
    //****** end compose
    function setStatus(text) { if (statusEl) statusEl.textContent = text; }
    function doSave() {
      if (sending) return;
      setStatus("Saving…");
      return fetch("draft.php", { method: "POST", body: draftData(), credentials: "same-origin" })
        .then(function (response) { if (!response.ok) throw new Error("save failed"); return response.json(); })
        .then(function (data) {
          if (sending) return;
          draftInput.value = data.id ? String(data.id) : "";
          setStatus(data.id ? "Draft saved " + new Date().toLocaleTimeString([], { hour: "numeric", minute: "2-digit" }) : "");
        })
        .catch(function () { dirty = true; setStatus("Couldn't save draft — will retry"); timer = setTimeout(saveDraft, 10000); });
    }
    function saveDraft() {
      clearTimeout(timer);
      if (!dirty) return chain;
      dirty = false;
      chain = chain.then(doSave, doSave);
      return chain;
    }
    function scheduleSave() {
      if (sending) return;
      dirty = true;
      clearTimeout(timer);
      timer = setTimeout(saveDraft, 1500);
    }
    form.addEventListener("input", function (event) {
      if (event.target.id === "to-filter" || event.target.id === "cc-filter" || event.target.type === "file") return;
      scheduleSave();
    });
    form.addEventListener("change", function (event) {
      if (event.target.type === "checkbox") scheduleSave();
    });

    form.addEventListener("submit", function (event) {
      event.preventDefault();
      if (sending) return;
      var issues = problems();
      if (issues.length) {
        warning.hidden = false;
        warning.textContent = issues.join(" ");
        return;
      }
      if (!canEditFiles && picked.length) syncInput();
      sending = true;
      clearTimeout(timer);
      var send = document.getElementById("send-btn");
      send.disabled = true;
      send.textContent = "Sending…";
      // Let any save already on its way finish, so the draft id is known and removed after sending.
      chain.then(function () { HTMLFormElement.prototype.submit.call(form); });
    });

    document.getElementById("compose-close").addEventListener("click", function () {
      saveDraft().then(function () { location.href = form.getAttribute("data-back"); });
    });
    document.getElementById("compose-discard").addEventListener("click", function () {
      var hasDraft = draftInput.value !== "";
      if (hasDraft && !confirm("Discard this draft? It will be deleted.")) return;
      sending = true;
      clearTimeout(timer);
      chain.then(function () {
        if (!draftInput.value) return;
        var data = new FormData();
        data.set("action", "delete");
        data.set("draft_id", draftInput.value);
        data.set("csrf", form.querySelector("input[name=csrf]").value);
        return fetch("draft.php", { method: "POST", body: data, credentials: "same-origin" }).catch(function () {});
      }).then(function () { location.href = form.getAttribute("data-back"); });
    });
    // Leaving the page another way (closing the tab, clicking a folder) still keeps the draft.
    window.addEventListener("pagehide", function () {
      if (dirty && !sending && compose.classList.contains("open") && navigator.sendBeacon) {
        navigator.sendBeacon("draft.php", draftData());
      }
    });

    /* ---------- signature image preview in the settings dialog ---------- */
    var sigFile = document.getElementById("sig-file");
    if (sigFile) sigFile.addEventListener("change", function () {
      var file = sigFile.files && sigFile.files[0];
      if (!file) return;
      document.getElementById("sig-modal-img").src = URL.createObjectURL(file);
      document.getElementById("sig-modal-preview").hidden = false;
    });
  })();
  </script>
</body>
</html>
