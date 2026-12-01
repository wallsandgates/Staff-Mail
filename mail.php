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
$replyAll = isset($_GET['reply_all']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $backFolder = (string) ($_POST['folder'] ?? $folder);
    $backId = (string) ($_POST['id'] ?? '');
    try {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'send') {
            $rawTo = $_POST['to'] ?? [];
            $to = is_array($rawTo)
                ? $rawTo
                : array_filter(array_map('trim', explode(',', (string) $rawTo)));
            if (!empty($_POST['custom_to'])) {
                $customTo = array_filter(array_map('trim', preg_split('/[,;\s]+/', (string) $_POST['custom_to'])));
                $to = array_merge($to, $customTo);
            }
            $cc = isset($_POST['cc']) && is_array($_POST['cc']) ? $_POST['cc'] : [];
            if (!empty($_POST['custom_cc'])) {
                $customCc = array_filter(array_map('trim', preg_split('/[,;\s]+/', (string) $_POST['custom_cc'])));
                $cc = array_merge($cc, $customCc);
            }
            $bcc = isset($_POST['bcc']) && is_array($_POST['bcc']) ? $_POST['bcc'] : [];
            if (!empty($_POST['custom_bcc'])) {
                $customBcc = array_filter(array_map('trim', preg_split('/[,;\s]+/', (string) $_POST['custom_bcc'])));
                $bcc = array_merge($bcc, $customBcc);
            }

            $forwarded = [];
            $forwardId = trim((string) ($_POST['forward_id'] ?? ''));
            $forwardFolder = (string) ($_POST['forward_folder'] ?? $folder);
            if (!in_array($forwardFolder, ['inbox', 'starred', 'sent', 'drafts', 'trash'], true)) {
                $forwardFolder = 'inbox';
            }
            if ($forwardId !== '') {
                $source = get_message($user, $forwardFolder, $forwardId);
                if (!$source) {
                    throw new RuntimeException('The message you are forwarding could not be found.');
                }
                $forwardIndices = isset($_POST['forward_attach']) && is_array($_POST['forward_attach'])
                    ? $_POST['forward_attach']
                    : [];
                $forwarded = collect_forward_attachments($source, $forwardIndices);
            }

            $uploaded = collect_uploaded_attachments($_FILES['attachments'] ?? []);
            $attachments = merge_message_attachments($forwarded, $uploaded);
            send_message(
                $user,
                $to,
                $cc,
                (string) ($_POST['subject'] ?? ''),
                (string) ($_POST['body'] ?? ''),
                $attachments,
                $bcc
            );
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
            save_employee_signature(
                $user,
                (string) ($_POST['signature_text'] ?? ''),
                !empty($_POST['signature_enabled']),
                $_FILES['signature_image'] ?? null,
                !empty($_POST['remove_signature_image'])
            );
            flash('ok', 'Signature saved. It will be added to messages you send.');
        } elseif ($action === 'save_draft') {
            // Auto-save draft functionality
            header('Content-Type: application/json');
            try {
                $draftId = trim((string) ($_POST['draft_id'] ?? ''));
                $subject = trim((string) ($_POST['subject'] ?? ''));
                $body = trim((string) ($_POST['body'] ?? ''));
                
                if ($subject === '' && $body === '') {
                    echo json_encode(['success' => false, 'message' => 'Nothing to save']);
                    exit;
                }
                
                $savedDraftId = save_draft($user, $draftId, $subject, $body);
                echo json_encode(['success' => true, 'draft_id' => $savedDraftId]);
            } catch (Throwable $error) {
                echo json_encode(['success' => false, 'message' => $error->getMessage()]);
            }
            exit;
        }
    } catch (Throwable $exception) {
        flash('error', $exception->getMessage());
    }
    $target = 'mail.php?folder=' . urlencode($backFolder);
    if ($backId !== '' && ($_POST['action'] ?? '') !== 'delete') {
        $target .= '&id=' . urlencode($backId);
    }
    redirect($target);
}

$flash = take_flash();
$folders = mail_folders($user);
$mailError = '';
$messages = [];
$message = null;
$replyTo = null;
$forwardFrom = null;
$composeMode = 'new';
$composeOpen = isset($_GET['compose']) || isset($_GET['reply']) || isset($_GET['forward']);
try {
    $messages = list_messages($user, $folder, $query);
    if ($openId !== '') {
        $message = get_message($user, $folder, $openId);
    }
    if (isset($_GET['forward'])) {
        $forwardFrom = get_message($user, $folder, (string) $_GET['forward']);
        if ($forwardFrom) {
            $composeMode = 'forward';
            $composeOpen = true;
        }
    } elseif (isset($_GET['reply']) || isset($_GET['reply_all'])) {
        $replyId = (string) ($_GET['reply'] ?? $_GET['reply_all'] ?? '');
        $replyTo = get_message($user, $folder, $replyId);
        if ($replyTo) {
            $composeMode = isset($_GET['reply_all']) ? 'reply_all' : 'reply';
            $composeOpen = true;
        }
    }
} catch (Throwable $exception) {
    $mailError = mail_user_error($exception);
}
$staff = list_employees(true);

// Prepare reply/reply-all recipients
$prefillTo = [];
$prefillCc = [];
if (($composeMode === 'reply' || $composeMode === 'reply_all') && $replyTo) {
    // Always reply to the sender (unless it's the current user)
    if (strtolower($replyTo['from_email']) !== strtolower($user['email'])) {
        $prefillTo[] = strtolower($replyTo['from_email']);
    }
    
    // For reply-all, include all other recipients
    if ($composeMode === 'reply_all') {
        $currentUserEmail = strtolower($user['email']);
        
        // Add original To recipients (except current user and sender)
        foreach ($replyTo['to'] as $email) {
            $email = strtolower(trim($email));
            if ($email !== '' && $email !== $currentUserEmail && $email !== strtolower($replyTo['from_email'])) {
                $prefillTo[] = $email;
            }
        }
        
        // Add original Cc recipients to Cc (except current user)
        foreach ($replyTo['cc'] as $email) {
            $email = strtolower(trim($email));
            if ($email !== '' && $email !== $currentUserEmail) {
                $prefillCc[] = $email;
            }
        }
    }
}

if ($composeMode === 'forward' && $forwardFrom) {
    $prefillSubject = format_forward_subject((string) ($forwardFrom['subject'] ?? ''));
    $prefillBody = format_forward_body($forwardFrom);
} elseif (($composeMode === 'reply' || $composeMode === 'reply_all') && $replyTo) {
    $prefillSubject = 'Re: ' . preg_replace('/^Re:\s*/i', '', (string) $replyTo['subject']);
    // Enhanced reply format with visual separation
    $originalDate = date('D, M j, Y \a\t g:i A', strtotime($replyTo['message_date']));
    $prefillBody = "\n\n" . str_repeat('_', 60) . "\n\n"
        . "On " . $originalDate . ", " . $replyTo['from_name'] . " <" . $replyTo['from_email'] . "> wrote:\n\n"
        . preg_replace('/^/m', '> ', trim($replyTo['body']));
} else {
    $prefillSubject = '';
    $prefillBody = '';
}
$forwardAttachments = ($composeMode === 'forward' && $forwardFrom)
    ? ($forwardFrom['attachments'] ?? [])
    : [];
// Refresh user so signature columns are present after schema migrate.
$user = current_user() ?: $user;
$signature = employee_signature($user);
$signatureOpen = isset($_GET['signature']);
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
  <?php
  $folderIcons = [
      'inbox' => '<svg class="folder-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 7.5A2.5 2.5 0 016.5 5h3.2c.5 0 1 .2 1.3.6L12 7h5.5A2.5 2.5 0 0120 9.5v7A2.5 2.5 0 0117.5 19h-11A2.5 2.5 0 014 16.5v-9z" stroke="currentColor" stroke-width="1.8"/><path d="M4 12h16" stroke="currentColor" stroke-width="1.8"/></svg>',
      'starred' => '<svg class="folder-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3.5l2.4 4.9 5.4.8-3.9 3.8.9 5.4L12 16l-4.8 2.4.9-5.4-3.9-3.8 5.4-.8L12 3.5z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>',
      'sent' => '<svg class="folder-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 11.5L20 4l-5.5 16-3.2-6.3L4 11.5z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>',
      'drafts' => '<svg class="folder-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 19h3.2L18 9.2 14.8 6 5 15.8V19z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><path d="M13.5 7.3l3.2 3.2" stroke="currentColor" stroke-width="1.8"/></svg>',
      'trash' => '<svg class="folder-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M5 8h14M9 8V6.5A1.5 1.5 0 0110.5 5h3A1.5 1.5 0 0115 6.5V8m-7 0l.7 10.2A1.5 1.5 0 0010.2 20h3.6a1.5 1.5 0 001.5-1.8L16 8" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>',
  ];
  ?>
  <button type="button" class="sidebar-backdrop" id="sidebar-backdrop" aria-label="Close menu" hidden></button>
  <div class="shell">
    <aside class="sidebar" id="sidebar">
      <div class="side-brand">
        <img src="assets/logo.svg" alt="">
        <div>
          <span>Walls and Gates</span>
          <strong>Mail</strong>
        </div>
      </div>
      <button class="nav-btn compose-btn" type="button" data-open="compose">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>
        Compose
      </button>
      <?php foreach ($folders as $item): ?>
        <a class="folder-link <?= $item['id'] === $folder ? 'active' : '' ?>" href="mail.php?folder=<?= e($item['id']) ?>">
          <span class="folder-meta">
            <?= $folderIcons[$item['id']] ?? '' ?>
            <span><?= e($item['label']) ?></span>
          </span>
          <?php if ($item['unread']): ?><span class="unread-pill"><?= (int) $item['unread'] ?></span><?php endif; ?>
        </a>
      <?php endforeach; ?>
      <?php if ($user['role'] === 'admin'): ?>
        <a class="folder-link" href="admin.php">
          <span class="folder-meta">
            <svg class="folder-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 3.5l7.5 4v9L12 20.5 4.5 16.5v-9L12 3.5z" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><circle cx="12" cy="12" r="2.2" stroke="currentColor" stroke-width="1.8"/></svg>
            <span>Admin</span>
          </span>
        </a>
      <?php endif; ?>
      <div class="sidebar-foot"><?= e((string) config('company_name')) ?></div>
    </aside>
    <section class="main">
      <header class="topbar">
        <button class="menu-btn" type="button" data-open="sidebar" aria-label="Open menu">☰</button>
        <form class="search" method="get">
          <svg class="search-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="11" cy="11" r="6.5" stroke="currentColor" stroke-width="1.8"/><path d="M16.5 16.5L20 20" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
          <input type="hidden" name="folder" value="<?= e($folder) ?>">
          <input name="q" value="<?= e($query) ?>" placeholder="Search <?= e(strtolower(folder_label($folder))) ?>">
        </form>
        <div class="account">
          <button class="avatar" type="button" data-open="account" aria-label="Account menu"><?= e(initials($user['name'])) ?></button>
          <div class="menu" id="account" hidden>
            <p><?= e($user['email']) ?></p>
            <button type="button" data-open="signature">Email signature</button>
            <button type="button" data-open="password">Change password</button>
            <a href="logout.php">Sign out</a>
          </div>
        </div>
      </header>
      <?php if ($mailError): ?><p class="alert error" style="margin:0 12px 8px"><?= e($mailError) ?></p><?php endif; ?>
      <?php if ($flash): ?><p class="alert <?= $flash['type'] === 'error' ? 'error' : 'ok' ?>" style="margin:0 12px 8px"><?= e($flash['message']) ?></p><?php endif; ?>
      <div class="content">
        <div class="list <?= $message ? 'hide' : '' ?>">
          <div class="list-head">
            <h2><?= e(folder_label($folder)) ?></h2>
            <span class="count"><?= count($messages) ?> <?= count($messages) === 1 ? 'message' : 'messages' ?></span>
          </div>
          <?php if (!$messages): ?>
            <div class="empty">
              <div class="empty-panel">
                <div class="empty-mark">
                  <svg width="28" height="28" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 7.5A2.5 2.5 0 016.5 5h11A2.5 2.5 0 0120 7.5v9A2.5 2.5 0 0117.5 19h-11A2.5 2.5 0 014 16.5v-9z" stroke="currentColor" stroke-width="1.8"/><path d="M5 8l7 5 7-5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                </div>
                <strong>Nothing here yet</strong>
                <span class="muted">No messages in <?= e(strtolower(folder_label($folder))) ?>.</span>
              </div>
            </div>
          <?php endif; ?>
          <?php foreach ($messages as $item): ?>
            <?php
              $isActive = (string) $item['id'] === (string) ($message['id'] ?? '');
              $isUnread = !(int) $item['seen'];
              $msgClasses = 'msg' . ($isActive ? ' active' : '') . ($isUnread ? ' unread' : '');
            ?>
            <a class="<?= e($msgClasses) ?>" href="mail.php?folder=<?= e($folder) ?>&id=<?= e((string) $item['id']) ?><?= $query !== '' ? '&q=' . urlencode($query) : '' ?>">
              <span class="badge"><?= e(initials($folder === 'sent' ? ($item['to'][0] ?? 'U') : $item['from_name'])) ?></span>
              <span class="msg-body">
                <span class="msg-top">
                  <span class="who">
                    <?= e($folder === 'sent' ? implode(', ', $item['to']) : $item['from_name']) ?>
                  </span>
                  <time><?= e(format_mail_date($item['message_date'])) ?></time>
                </span>
                <span class="sub"><?= e($item['subject']) ?></span>
                <span class="snip"><?= e(trim(preg_replace('/\s*\[Signature image: [^\]]*\]/', '', (string) $item['snippet']) ?? (string) $item['snippet'])) ?></span>
              </span>
              <span class="msg-star <?= (int) $item['starred'] ? 'on' : '' ?>" aria-hidden="true"><?= (int) $item['starred'] ? '★' : '☆' ?></span>
            </a>
          <?php endforeach; ?>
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
              <a href="mail.php?folder=<?= e($folder) ?>&id=<?= e((string) $message['id']) ?>&forward=<?= e((string) $message['id']) ?>">Forward</a>
              <a href="mail.php?folder=<?= e($folder) ?>&id=<?= e((string) $message['id']) ?>&reply=<?= e((string) $message['id']) ?>">Reply</a>
              <a class="reply-btn" href="mail.php?folder=<?= e($folder) ?>&id=<?= e((string) $message['id']) ?>&reply_all=<?= e((string) $message['id']) ?>">Reply All</a>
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
                    <?php if (!empty($message['bcc']) && $folder === 'sent'): ?> · bcc <?= e(implode(', ', $message['bcc'])) ?><?php endif; ?>
                  </p>
                </div>
              </div>
              <?php
              // Signatures arrive as "[Signature image: NAME]" in the text body plus the image
              // as a file. Swap the placeholder for the actual picture and hide that file from
              // the attachment list.
              $readerAttachments = $message['attachments'] ?? [];
              $findSignatureImage = static function (string $wanted) use ($readerAttachments): ?int {
                  $wantedSafe = strtolower(sanitize_attachment_name($wanted));
                  $wantedRaw = strtolower(trim($wanted));
                  foreach ($readerAttachments as $i => $att) {
                      if (!str_starts_with(strtolower((string) ($att['mime'] ?? '')), 'image/')) {
                          continue;
                      }
                      $name = strtolower((string) ($att['name'] ?? ''));
                      if ($name === $wantedSafe || $name === $wantedRaw) {
                          return (int) $i;
                      }
                  }
                  return null;
              };
              $bodyText = (string) $message['body'];
              $bodySegments = preg_split('/\[Signature image: ([^\]\r\n]+)\]/', $bodyText, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$bodyText];
              $signatureIndexes = [];
              foreach ($bodySegments as $k => $segment) {
                  if ($k % 2 === 1) {
                      $match = $findSignatureImage($segment);
                      if ($match !== null) {
                          $signatureIndexes[$match] = true;
                      }
                  }
              }
              // Fallback for older messages without a placeholder: an image named like "signature".
              $signatureAttachment = null;
              if (!$signatureIndexes) {
                  foreach ($readerAttachments as $i => $att) {
                      $name = strtolower((string) ($att['name'] ?? ''));
                      if (str_contains($name, 'signature') && str_contains((string) ($att['mime'] ?? ''), 'image')) {
                          $signatureAttachment = ['index' => $i, 'attachment' => $att];
                          $signatureIndexes[$i] = true;
                          break;
                      }
                  }
              }
              $visibleAttachments = array_diff_key($readerAttachments, $signatureIndexes);
              $signatureSrc = static function (int $index) use ($folder, $message): string {
                  return 'attachment.php?folder=' . rawurlencode((string) $folder)
                      . '&message=' . rawurlencode((string) $message['id'])
                      . '&i=' . $index;
              };
              ?>
              <?php if ($visibleAttachments): ?>
                <ul class="message-attachments">
                  <?php foreach ($visibleAttachments as $i => $file): ?>
                    <li>
                      <a href="attachment.php?folder=<?= e($folder) ?>&message=<?= e((string) $message['id']) ?>&i=<?= (int) $i ?>">
                        📎 <?= e((string) ($file['name'] ?? 'file')) ?>
                        <?php if (!empty($file['size'])): ?>
                          <small>(<?= e(format_bytes((int) $file['size'])) ?>)</small>
                        <?php endif; ?>
                      </a>
                    </li>
                  <?php endforeach; ?>
                </ul>
              <?php endif; ?>
              <pre class="reader-body"><?php
                foreach ($bodySegments as $k => $segment) {
                    if ($k % 2 === 0) {
                        echo e($segment);
                        continue;
                    }
                    $match = $findSignatureImage($segment);
                    if ($match === null) {
                        echo e('[Signature image: ' . $segment . ']');
                        continue;
                    }
                    echo '<img class="message-signature-image" src="' . e($signatureSrc($match)) . '" alt="' . e($segment) . '" loading="lazy">';
                }
              ?></pre>
              <?php if ($signatureAttachment): ?>
                <div class="message-signature-section">
                  <div class="message-signature-label">Signature</div>
                  <img class="message-signature-image"
                       src="<?= e($signatureSrc((int) $signatureAttachment['index'])) ?>"
                       alt="<?= e((string) ($signatureAttachment['attachment']['name'] ?? 'Signature')) ?>"
                       loading="lazy">
                </div>
              <?php endif; ?>
            </article>
          <?php else: ?>
            <div class="empty">
              <div class="empty-panel">
                <div class="empty-mark">
                  <svg width="28" height="28" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 7l8 6 8-6" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><rect x="3.5" y="5.5" width="17" height="13" rx="2.5" stroke="currentColor" stroke-width="1.8"/></svg>
                </div>
                <strong>Select a message</strong>
                <span class="muted">Choose a conversation from the list to read it here.</span>
              </div>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </section>
  </div>

  <div class="compose <?= $composeOpen ? 'open' : '' ?>" id="compose" role="dialog" aria-modal="true" aria-labelledby="compose-title" <?= $composeOpen ? '' : 'hidden' ?>>
    <div class="compose-backdrop" data-close="compose" tabindex="-1"></div>
    <form class="compose-panel" method="post" enctype="multipart/form-data" id="compose-form">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="send">
      <input type="hidden" name="folder" value="<?= e($folder) ?>">
      <?php if ($composeMode === 'forward' && $forwardFrom): ?>
        <input type="hidden" name="forward_id" id="forward-id" value="<?= e((string) $forwardFrom['id']) ?>">
        <input type="hidden" name="forward_folder" id="forward-folder" value="<?= e($folder) ?>">
      <?php endif; ?>
      <header class="compose-head">
        <div class="compose-head-copy">
          <span class="compose-kicker"><?= $composeMode === 'forward' ? 'Forward' : ($composeMode === 'reply_all' ? 'Reply All' : ($composeMode === 'reply' ? 'Reply' : 'New message')) ?></span>
          <strong id="compose-title"><?php
            if ($composeMode === 'forward' && $forwardFrom) {
                echo 'Fwd: ' . e((string) $forwardFrom['subject']);
            } elseif (($composeMode === 'reply' || $composeMode === 'reply_all') && $replyTo) {
                echo ($composeMode === 'reply_all' ? 'Reply All to ' : 'Reply to ') . e($replyTo['from_name']);
            } else {
                echo 'Compose';
            }
          ?></strong>
        </div>
        <div class="compose-head-actions">
          <button type="button" class="compose-icon-btn compose-size-toggle" id="compose-size-toggle" aria-pressed="false" aria-label="Expand compose" title="Expand">
            <svg class="icon-expand" width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M14 4h6v6M10 20H4v-6M20 4l-7 7M4 20l7-7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
            <svg class="icon-contract" width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M20 4l-6 6M14 4v6h6M4 20l6-6M10 20v-6H4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
          </button>
          <button type="button" class="compose-icon-btn" data-close="compose" aria-label="Close compose" title="Close">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
          </button>
        </div>
      </header>

      <div class="compose-body" id="compose-body">
      <div class="compose-recipients">
        <div class="to-row">
          <span class="compose-field-label">To</span>
          <label class="compose-check">
            <input type="checkbox" id="all-staff" name="all_staff" value="1">
            <span>All staff</span>
          </label>
          <div class="compose-copy-toggles">
            <button class="compose-cc-toggle" type="button" id="cc-toggle" aria-expanded="false" aria-controls="ccbox">Cc</button>
            <button class="compose-cc-toggle" type="button" id="bcc-toggle" aria-expanded="false" aria-controls="bccbox">Bcc</button>
          </div>
        </div>
        <div id="tobox" class="compose-people">
          <div class="compose-external">
            <input name="custom_to" type="text" placeholder="External addresses, comma-separated" autocomplete="email">
          </div>
          <p class="compose-hint">Or choose people from the directory</p>
          <ul class="cc-list">
            <?php foreach ($staff as $person): ?>
              <?php if (strtolower($person['email']) === strtolower($user['email'])) continue; ?>
              <li>
                <label>
                  <input type="checkbox" name="to[]" value="<?= e($person['email']) ?>" <?= in_array(strtolower($person['email']), $prefillTo, true) ? 'checked' : '' ?>>
                  <span class="badge"><?= e(initials($person['name'])) ?></span>
                  <span class="who"><?= e($person['name']) ?><br><small><?= e($person['email']) ?></small></span>
                </label>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
        <div id="ccbox" class="compose-cc" <?= !empty($prefillCc) ? '' : 'hidden' ?>>
          <div class="cc-tools">
            <strong>Cc</strong>
            <input id="cc-filter" placeholder="Search staff to copy" type="search">
            <button class="linkish" type="button" id="cc-all">Select all</button>
            <button class="linkish" type="button" id="cc-clear">Clear</button>
          </div>
          <div class="compose-external">
            <input name="custom_cc" type="text" placeholder="External CC addresses, comma-separated" autocomplete="email">
          </div>
          <div class="chips" id="cc-chips"></div>
          <ul class="cc-list">
            <?php foreach ($staff as $person): ?>
              <?php if (strtolower($person['email']) === strtolower($user['email'])) continue; ?>
              <li>
                <label data-name="<?= e(strtolower($person['name'] . ' ' . $person['email'])) ?>">
                  <input type="checkbox" name="cc[]" value="<?= e($person['email']) ?>" <?= in_array(strtolower($person['email']), $prefillCc, true) ? 'checked' : '' ?>>
                  <span class="badge"><?= e(initials($person['name'])) ?></span>
                  <span class="who"><?= e($person['name']) ?><br><small><?= e($person['email']) ?></small></span>
                </label>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
        <div id="bccbox" class="compose-cc" hidden>
          <div class="cc-tools">
            <strong>Bcc</strong>
            <input id="bcc-filter" placeholder="Search staff for blind copy" type="search">
            <button class="linkish" type="button" id="bcc-all">Select all</button>
            <button class="linkish" type="button" id="bcc-clear">Clear</button>
          </div>
          <div class="compose-external">
            <input name="custom_bcc" type="text" placeholder="External BCC addresses, comma-separated" autocomplete="email">
          </div>
          <p class="compose-hint">Blind recipients are hidden from To and Cc.</p>
          <div class="chips" id="bcc-chips"></div>
          <ul class="cc-list">
            <?php foreach ($staff as $person): ?>
              <?php if (strtolower($person['email']) === strtolower($user['email'])) continue; ?>
              <li>
                <label data-name="<?= e(strtolower($person['name'] . ' ' . $person['email'])) ?>">
                  <input type="checkbox" name="bcc[]" value="<?= e($person['email']) ?>">
                  <span class="badge"><?= e(initials($person['name'])) ?></span>
                  <span class="who"><?= e($person['name']) ?><br><small><?= e($person['email']) ?></small></span>
                </label>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
      </div>

      <div class="compose-editor">
        <input name="subject" placeholder="Subject" value="<?= e((string) $prefillSubject) ?>" autocomplete="off">
        <textarea name="body" placeholder="Write your message…"><?= e($prefillBody) ?></textarea>
        <?php if ($signature['enabled'] && signature_has_content($signature)): ?>
          <div class="compose-signature-preview" aria-label="Signature preview">
            <div class="compose-signature-label">
              <span>Signature</span>
              <button type="button" class="linkish" data-open="signature">Edit</button>
            </div>
            <?php if ($signature['text'] !== ''): ?>
              <pre class="compose-signature-text"><?= e($signature['text']) ?></pre>
            <?php endif; ?>
            <?php if (!empty($signature['image'])): ?>
              <img class="compose-signature-image" src="signature-image.php?v=<?= e((string) $signature['image']['size']) ?>" alt="Signature image">
            <?php endif; ?>
          </div>
        <?php else: ?>
          <div class="compose-signature-empty">
            <?php if (signature_has_content($signature) && !$signature['enabled']): ?>
              <span class="muted">Signature is turned off.</span>
              <button type="button" class="linkish" data-open="signature">Turn on</button>
            <?php else: ?>
              <span class="muted">No signature yet.</span>
              <button type="button" class="linkish" data-open="signature">Add one</button>
            <?php endif; ?>
          </div>
        <?php endif; ?>
      </div>

      <div class="compose-attachments" id="attachment-drop">
        <div class="compose-attach-row">
          <label class="file-picker" id="attachment-label">
            <input type="file" id="attachment-input" multiple style="display:none" accept="*/*">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M21.4 11.6l-8.5 8.5a5 5 0 01-7.1-7.1l8.5-8.5a3.2 3.2 0 014.5 4.5l-8.1 8.1a1.4 1.4 0 01-2-2l7.4-7.4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
            Attach files
          </label>
          <span class="muted compose-attach-limit">Up to <?= (int) config('attachment_max_files', 5) ?> files · <?= (int) round((int) config('attachment_max_mb', 10)) ?> MB each<?= $forwardAttachments ? ' · includes forwarded files' : '' ?></span>
        </div>
        <?php if ($forwardAttachments): ?>
          <p class="compose-hint" style="margin:8px 0 0">Forwarded attachments (remove any you do not want to send)</p>
          <ul class="attachment-list forward-attachment-list" id="forward-attachment-list">
            <?php foreach ($forwardAttachments as $i => $file): ?>
              <li class="attachment-chip is-forwarded" data-forward-index="<?= (int) $i ?>">
                <span class="attachment-chip-tag">Fwd</span>
                <span class="attachment-chip-name" title="<?= e((string) ($file['name'] ?? 'file')) ?>"><?= e((string) ($file['name'] ?? 'file')) ?></span>
                <?php if (!empty($file['size'])): ?>
                  <span class="attachment-chip-size"><?= e(format_bytes((int) $file['size'])) ?></span>
                <?php endif; ?>
                <input type="hidden" name="forward_attach[]" value="<?= (int) $i ?>">
                <button type="button" class="attachment-chip-remove" data-remove-forward="<?= (int) $i ?>" aria-label="Remove <?= e((string) ($file['name'] ?? 'file')) ?>">×</button>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>
        <ul class="attachment-list" id="attachment-list"></ul>
        <div id="attachment-inputs" hidden></div>
      </div>
      </div><!-- /.compose-body -->

      <footer class="compose-foot">
        <button class="btn compose-send" type="submit">
          <span>Send</span>
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 12h14M13 6l6 6-6 6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
        </button>
        <button class="linkish compose-discard" type="button" data-close="compose" data-discard="1">Discard</button>
      </footer>
    </form>
  </div>

  <div class="modal <?= $signatureOpen ? 'open' : '' ?>" id="signature">
    <form method="post" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="signature">
      <input type="hidden" name="folder" value="<?= e($folder) ?>">
      <header>
        <strong>Email signature</strong>
        <button type="button" data-close="signature">×</button>
      </header>
      <div class="body signature-modal-body">
        <p class="muted">This is added automatically at the bottom of every message you send. You can use text, an image, or both.</p>
        <label class="signature-enable">
          <input type="checkbox" name="signature_enabled" value="1" <?= $signature['enabled'] ? 'checked' : '' ?>>
          <span>Include signature on outgoing mail</span>
        </label>
        <label>Signature text
          <textarea name="signature_text" rows="5" maxlength="2000" placeholder="Best regards,&#10;<?= e($user['name']) ?>"><?= e($signature['text']) ?></textarea>
        </label>
        <div class="signature-image-field">
          <span class="signature-image-label">Signature image</span>
          <p class="muted" style="margin:4px 0 10px">JPG, PNG, GIF, or WebP · max <?= e((string) round(((int) config('signature_max_bytes', 2 * 1024 * 1024)) / 1024 / 1024, 1)) ?> MB</p>
          <?php if (!empty($signature['image'])): ?>
            <div class="signature-current">
              <img src="signature-image.php?v=<?= e((string) $signature['image']['size']) ?>" alt="Current signature">
              <label class="signature-remove">
                <input type="checkbox" name="remove_signature_image" value="1">
                <span>Remove image</span>
              </label>
            </div>
          <?php endif; ?>
          <label class="file-picker signature-upload">
            <input type="file" name="signature_image" accept="image/jpeg,image/png,image/gif,image/webp">
            <?= !empty($signature['image']) ? 'Replace image' : 'Upload image' ?>
          </label>
          <div class="signature-live-preview" id="signature-live-preview" hidden>
            <span class="muted">New image preview</span>
            <img alt="New signature preview">
          </div>
        </div>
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
      var compose = document.getElementById("compose");
      var composeForm = document.getElementById("compose-form");
      var ccBox = document.getElementById("ccbox");
      var ccToggle = document.getElementById("cc-toggle");
      var bccBox = document.getElementById("bccbox");
      var bccToggle = document.getElementById("bcc-toggle");

      // Expand / contract the compose panel.
      var sizeToggle = document.getElementById("compose-size-toggle");
      function setComposeExpanded(expanded) {
        if (!compose || !sizeToggle) return;
        compose.classList.toggle("is-expanded", expanded);
        sizeToggle.setAttribute("aria-pressed", expanded ? "true" : "false");
        sizeToggle.setAttribute("aria-label", expanded ? "Contract compose" : "Expand compose");
        sizeToggle.setAttribute("title", expanded ? "Contract" : "Expand");
        try { localStorage.setItem("staffmail.composeExpanded", expanded ? "1" : "0"); } catch (e) {}
      }
      if (sizeToggle) {
        var savedExpanded = false;
        try { savedExpanded = localStorage.getItem("staffmail.composeExpanded") === "1"; } catch (e) {}
        setComposeExpanded(savedExpanded);
        sizeToggle.addEventListener("click", function () {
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

      function wireCopyToggle(toggle, box) {
        if (!toggle || !box) return;
        toggle.addEventListener("click", function () {
          var open = box.hidden;
          box.hidden = !open;
          toggle.setAttribute("aria-expanded", open ? "true" : "false");
          toggle.classList.toggle("is-active", open);
        });
        if (!box.hidden) {
          toggle.setAttribute("aria-expanded", "true");
          toggle.classList.add("is-active");
        }
      }

      function collapseCopyBox(box, toggle) {
        if (!box) return;
        box.hidden = true;
        if (toggle) {
          toggle.setAttribute("aria-expanded", "false");
          toggle.classList.remove("is-active");
        }
      }

      function cleanComposeUrl() {
        try {
          var url = new URL(window.location.href);
          if (!url.searchParams.has("compose") && !url.searchParams.has("reply") && !url.searchParams.has("reply_all") && !url.searchParams.has("forward")) return;
          url.searchParams.delete("compose");
          url.searchParams.delete("reply");
          url.searchParams.delete("reply_all");
          url.searchParams.delete("forward");
          history.replaceState({}, "", url.pathname + url.search + url.hash);
        } catch (e) {}
      }

      function openCompose() {
        if (!compose) return;
        compose.hidden = false;
        compose.classList.add("open");
        document.body.classList.add("compose-open");
        document.documentElement.classList.add("compose-open");
        var subject = composeForm && composeForm.querySelector('input[name="subject"]');
        var body = composeForm && composeForm.querySelector("textarea[name='body']");
        var toCustom = composeForm && composeForm.querySelector('input[name="custom_to"]');
        window.setTimeout(function () {
          if (toCustom && <?= $composeMode === 'forward' ? 'true' : 'false' ?>) toCustom.focus();
          else if (subject && !subject.value) subject.focus();
          else if (body) body.focus();
        }, 180);
      }

      function closeCompose(discard) {
        if (!compose) return;
        var urlHasCompose = false;
        try {
          var current = new URL(window.location.href);
          urlHasCompose = current.searchParams.has("compose")
            || current.searchParams.has("reply")
            || current.searchParams.has("reply_all")
            || current.searchParams.has("forward");
        } catch (e) {}

        if (discard && urlHasCompose) {
          try {
            var next = new URL(window.location.href);
            next.searchParams.delete("compose");
            next.searchParams.delete("reply");
            next.searchParams.delete("reply_all");
            next.searchParams.delete("forward");
            window.location.href = next.pathname + next.search + next.hash;
          } catch (e) {
            window.location.href = "mail.php?folder=<?= e($folder) ?>";
          }
          return;
        }

        compose.classList.remove("open");
        document.body.classList.remove("compose-open");
        document.documentElement.classList.remove("compose-open");
        window.setTimeout(function () {
          if (!compose.classList.contains("open")) compose.hidden = true;
        }, 220);
        cleanComposeUrl();

        if (discard && composeForm) {
          composeForm.querySelectorAll('input[type="checkbox"]').forEach(function (box) {
            box.checked = false;
            box.disabled = false;
            if (box.parentElement) box.parentElement.style.opacity = "";
          });
          composeForm.querySelectorAll('input[name="custom_to"], input[name="custom_cc"], input[name="custom_bcc"], input[name="subject"], #cc-filter, #bcc-filter').forEach(function (input) {
            input.value = "";
          });
          var body = composeForm.querySelector('textarea[name="body"]');
          if (body) body.value = "";
          var title = document.getElementById("compose-title");
          var kicker = compose.querySelector(".compose-kicker");
          if (title) title.textContent = "Compose";
          if (kicker) kicker.textContent = "New message";
          var forwardId = document.getElementById("forward-id");
          var forwardFolder = document.getElementById("forward-folder");
          if (forwardId) forwardId.remove();
          if (forwardFolder) forwardFolder.remove();
          var forwardList = document.getElementById("forward-attachment-list");
          if (forwardList) forwardList.remove();
          if (window.__composeClearFiles) window.__composeClearFiles();
          collapseCopyBox(ccBox, ccToggle);
          collapseCopyBox(bccBox, bccToggle);
          syncCopyFields();
          syncAllStaffToggle();
        }
      }

      var sidebar = document.getElementById("sidebar");
      var sidebarBackdrop = document.getElementById("sidebar-backdrop");

      function openSidebar() {
        if (!sidebar) return;
        sidebar.classList.add("open");
        if (sidebarBackdrop) {
          sidebarBackdrop.hidden = false;
          requestAnimationFrame(function () {
            sidebarBackdrop.classList.add("show");
          });
        }
        document.body.classList.add("sidebar-open");
      }

      function closeSidebar() {
        if (!sidebar) return;
        sidebar.classList.remove("open");
        document.body.classList.remove("sidebar-open");
        if (sidebarBackdrop) {
          sidebarBackdrop.classList.remove("show");
          window.setTimeout(function () {
            if (!sidebar.classList.contains("open")) sidebarBackdrop.hidden = true;
          }, 220);
        }
      }

      if (sidebarBackdrop) {
        sidebarBackdrop.addEventListener("click", closeSidebar);
      }

      document.querySelectorAll("[data-open]").forEach(function (button) {
        button.addEventListener("click", function () {
          var id = button.getAttribute("data-open");
          if (id === "sidebar") {
            openSidebar();
            return;
          }
          var el = document.getElementById(id);
          if (!el) return;
          if (el.id === "compose") {
            closeSidebar();
            openCompose();
            return;
          }
          if (el.classList.contains("modal")) {
            el.classList.add("open");
            var accountMenu = document.getElementById("account");
            if (accountMenu) accountMenu.hidden = true;
          }
          el.hidden = false;
        });
      });

      document.querySelectorAll("[data-close]").forEach(function (button) {
        button.addEventListener("click", function () {
          var id = button.getAttribute("data-close");
          if (id === "compose") {
            closeCompose(button.getAttribute("data-discard") === "1");
            return;
          }
          if (id === "sidebar") {
            closeSidebar();
            return;
          }
          var el = document.getElementById(id);
          if (!el) return;
          el.classList.remove("open");
          if (el.classList.contains("menu")) el.hidden = true;
        });
      });

      // Close drawer when a folder/admin link is chosen on mobile.
      if (sidebar) {
        sidebar.querySelectorAll("a.folder-link").forEach(function (link) {
          link.addEventListener("click", closeSidebar);
        });
      }

      document.addEventListener("keydown", function (event) {
        if (event.key !== "Escape") return;
        if (compose && compose.classList.contains("open")) {
          closeCompose(false);
          return;
        }
        if (sidebar && sidebar.classList.contains("open")) {
          closeSidebar();
          return;
        }
        var signatureModal = document.getElementById("signature");
        if (signatureModal && signatureModal.classList.contains("open")) {
          signatureModal.classList.remove("open");
          return;
        }
        var password = document.getElementById("password");
        if (password && password.classList.contains("open")) {
          password.classList.remove("open");
        }
      });

      (function () {
        var input = document.querySelector('#signature input[name="signature_image"]');
        var preview = document.getElementById("signature-live-preview");
        if (!input || !preview) return;
        var img = preview.querySelector("img");
        input.addEventListener("change", function () {
          var file = input.files && input.files[0];
          if (!file || !img) {
            preview.hidden = true;
            img.removeAttribute("src");
            return;
          }
          var url = URL.createObjectURL(file);
          img.onload = function () { URL.revokeObjectURL(url); };
          img.src = url;
          preview.hidden = false;
        });
      })();

      wireCopyToggle(ccToggle, ccBox);
      wireCopyToggle(bccToggle, bccBox);

      function checkedEmails(selector) {
        var taken = {};
        document.querySelectorAll(selector).forEach(function (box) {
          if (box.checked) taken[box.value.toLowerCase()] = true;
        });
        return taken;
      }

      function syncCopyList(listSelector, chipId, blocked) {
        var chips = document.getElementById(chipId);
        if (chips) chips.innerHTML = "";
        document.querySelectorAll(listSelector).forEach(function (box) {
          var blockedHere = !!blocked[box.value.toLowerCase()];
          box.disabled = blockedHere;
          if (blockedHere) box.checked = false;
          if (box.parentElement) box.parentElement.style.opacity = blockedHere ? "0.45" : "";
          if (box.checked && chips) {
            var chip = document.createElement("span");
            chip.className = "chip";
            chip.textContent = box.value;
            chips.appendChild(chip);
          }
        });
      }

      function syncCopyFields() {
        var toTaken = checkedEmails("#tobox input[name='to[]']:checked");
        var ccTaken = checkedEmails("#ccbox input[type=checkbox]:checked");
        var bccTaken = checkedEmails("#bccbox input[type=checkbox]:checked");

        var blockCc = Object.assign({}, toTaken, bccTaken);
        var blockBcc = Object.assign({}, toTaken, ccTaken);

        syncCopyList("#ccbox input[type=checkbox]", "cc-chips", blockCc);
        syncCopyList("#bccbox input[type=checkbox]", "bcc-chips", blockBcc);
      }

      document.querySelectorAll("#tobox input, #ccbox input[type=checkbox], #bccbox input[type=checkbox]").forEach(function (box) {
        box.addEventListener("change", syncCopyFields);
      });
      syncCopyFields();

      function wireListFilter(inputId, listRoot) {
        var filter = document.getElementById(inputId);
        if (!filter) return;
        filter.addEventListener("input", function () {
          var q = filter.value.toLowerCase();
          document.querySelectorAll(listRoot + " .cc-list label").forEach(function (label) {
            label.parentElement.style.display = label.getAttribute("data-name").indexOf(q) === -1 ? "none" : "";
          });
        });
      }
      wireListFilter("cc-filter", "#ccbox");
      wireListFilter("bcc-filter", "#bccbox");

      function wireSelectAll(buttonId, listSelector) {
        var all = document.getElementById(buttonId);
        if (!all) return;
        all.addEventListener("click", function () {
          document.querySelectorAll(listSelector).forEach(function (box) {
            if (box.disabled) return;
            if (box.parentElement.parentElement.style.display !== "none") box.checked = true;
          });
          syncCopyFields();
        });
      }
      function wireClearAll(buttonId, listSelector) {
        var clear = document.getElementById(buttonId);
        if (!clear) return;
        clear.addEventListener("click", function () {
          document.querySelectorAll(listSelector).forEach(function (box) { box.checked = false; });
          syncCopyFields();
        });
      }
      wireSelectAll("cc-all", "#ccbox input[type=checkbox]");
      wireClearAll("cc-clear", "#ccbox input[type=checkbox]");
      wireSelectAll("bcc-all", "#bccbox input[type=checkbox]");
      wireClearAll("bcc-clear", "#bccbox input[type=checkbox]");

      var allStaff = document.getElementById("all-staff");
      var toStaffBoxes = document.querySelectorAll('#tobox input[name="to[]"]');
      function syncAllStaffToggle() {
        if (!allStaff || !toStaffBoxes.length) return;
        var everyChecked = true;
        toStaffBoxes.forEach(function (box) {
          if (!box.checked) everyChecked = false;
        });
        allStaff.checked = everyChecked;
      }
      if (allStaff && toStaffBoxes.length) {
        allStaff.addEventListener("change", function () {
          toStaffBoxes.forEach(function (box) {
            box.checked = allStaff.checked;
          });
          syncCopyFields();
        });
        toStaffBoxes.forEach(function (box) {
          box.addEventListener("change", function () {
            syncAllStaffToggle();
            syncCopyFields();
          });
        });
        syncAllStaffToggle();
      }

      // Multi-file attachment manager: one hidden input per file via DataTransfer
      (function () {
        var MAX_FILES = <?= (int) config('attachment_max_files', 5) ?>;
        var MAX_BYTES = <?= (int) config('attachment_max_bytes', 10 * 1024 * 1024) ?>;
        var picker = document.getElementById("attachment-input");
        var list = document.getElementById("attachment-list");
        var inputs = document.getElementById("attachment-inputs");
        var label = document.getElementById("attachment-label");
        var drop = document.getElementById("attachment-drop");
        var forwardList = document.getElementById("forward-attachment-list");
        if (!picker || !list || !inputs) return;

        var files = [];

        function formatBytes(n) {
          if (n < 1024) return n + " B";
          if (n < 1024 * 1024) return (n / 1024).toFixed(1) + " KB";
          return (n / 1024 / 1024).toFixed(1) + " MB";
        }

        function forwardCount() {
          if (!forwardList) return 0;
          return forwardList.querySelectorAll('input[name="forward_attach[]"]').length;
        }

        function totalCount() {
          return files.length + forwardCount();
        }

        function addHiddenInput(file) {
          var dt = new DataTransfer();
          dt.items.add(file);
          var inp = document.createElement("input");
          inp.type = "file";
          inp.name = "attachments[]";
          inp.multiple = false;
          try {
            inp.files = dt.files;
          } catch (e) {
            console.warn("Could not seed file input:", e);
            return null;
          }
          inputs.appendChild(inp);
          return inp;
        }

        function refresh() {
          list.innerHTML = "";
          files.forEach(function (entry, idx) {
            var file = entry.file;
            var li = document.createElement("li");
            li.className = "attachment-chip";

            var nameSpan = document.createElement("span");
            nameSpan.className = "attachment-chip-name";
            nameSpan.title = file.name;
            nameSpan.textContent = file.name;

            var sizeSpan = document.createElement("span");
            sizeSpan.className = "attachment-chip-size";
            sizeSpan.textContent = formatBytes(file.size);

            var removeBtn = document.createElement("button");
            removeBtn.type = "button";
            removeBtn.className = "attachment-chip-remove";
            removeBtn.title = "Remove";
            removeBtn.setAttribute("aria-label", "Remove " + file.name);
            removeBtn.textContent = "×";
            removeBtn.addEventListener("click", function () {
              if (files[idx] && files[idx].inputEl) files[idx].inputEl.remove();
              files.splice(idx, 1);
              refresh();
            });

            li.appendChild(nameSpan);
            li.appendChild(sizeSpan);
            li.appendChild(removeBtn);
            list.appendChild(li);
          });

          var full = totalCount() >= MAX_FILES;
          label.classList.toggle("is-full", full);
          label.title = full ? "Maximum number of attachments reached" : "";
          if (drop) drop.classList.toggle("has-files", totalCount() > 0);
        }

        function ingestFileList(fileList) {
          var errors = [];
          Array.prototype.forEach.call(fileList, function (file) {
            if (totalCount() >= MAX_FILES) {
              errors.push("Limit of " + MAX_FILES + " files reached — “" + file.name + "” was skipped.");
              return;
            }
            if (file.size > MAX_BYTES) {
              errors.push("“" + file.name + "” is too large and was skipped.");
              return;
            }
            var duplicate = files.some(function (e) {
              return e.file.name === file.name && e.file.size === file.size;
            });
            if (duplicate) return;
            var inp = addHiddenInput(file);
            if (inp) files.push({ file: file, inputEl: inp });
          });
          if (errors.length) alert(errors.join("\n"));
          refresh();
        }

        picker.addEventListener("change", function () {
          ingestFileList(picker.files);
          picker.value = "";
        });

        if (drop) {
          ["dragenter", "dragover"].forEach(function (type) {
            drop.addEventListener(type, function (event) {
              event.preventDefault();
              drop.classList.add("is-dragover");
            });
          });
          ["dragleave", "drop"].forEach(function (type) {
            drop.addEventListener(type, function (event) {
              event.preventDefault();
              drop.classList.remove("is-dragover");
            });
          });
          drop.addEventListener("drop", function (event) {
            if (event.dataTransfer && event.dataTransfer.files) {
              ingestFileList(event.dataTransfer.files);
            }
          });
        }

        if (forwardList) {
          forwardList.addEventListener("click", function (event) {
            var btn = event.target.closest("[data-remove-forward]");
            if (!btn) return;
            var chip = btn.closest(".attachment-chip");
            if (chip) chip.remove();
            if (!forwardList.querySelector(".attachment-chip")) {
              forwardList.remove();
              forwardList = null;
            }
            refresh();
          });
        }

        window.__composeClearFiles = function () {
          files.forEach(function (entry) {
            if (entry.inputEl) entry.inputEl.remove();
          });
          files = [];
          refresh();
        };

        refresh();
      }
      // -- Auto-save drafts ------------------------------------
      (function () {
        <?php if (!config('demo_mode')): ?>
        // Draft auto-save only works in demo mode
        return;
        <?php endif; ?>
        
        var draftSaveTimeout = null;
        var currentDraftId = "";
        var subjectInput = composeForm && composeForm.querySelector('input[name="subject"]');
        var bodyTextarea = composeForm && composeForm.querySelector('textarea[name="body"]');
        var draftStatus = null;
        
        function createDraftStatusIndicator() {
          if (draftStatus) return;
          var foot = compose && compose.querySelector(".compose-foot");
          if (!foot) return;
          draftStatus = document.createElement("span");
          draftStatus.className = "draft-status";
          draftStatus.style.cssText = "font-size:12px;color:var(--brand-muted);margin-left:12px;";
          foot.insertBefore(draftStatus, foot.firstChild);
        }
        
        function updateDraftStatus(message) {
          createDraftStatusIndicator();
          if (draftStatus) draftStatus.textContent = message;
        }
        
        function saveDraft() {
          if (!subjectInput || !bodyTextarea) return;
          
          var subject = subjectInput.value.trim();
          var body = bodyTextarea.value.trim();
          
          if (subject === "" && body === "") {
            updateDraftStatus("");
            return;
          }
          
          updateDraftStatus("Saving draft...");
          
          var formData = new FormData();
          formData.append("csrf", "<?= e(csrf_token()) ?>");
          formData.append("action", "save_draft");
          formData.append("draft_id", currentDraftId);
          formData.append("subject", subject);
          formData.append("body", body);
          
          fetch("mail.php", {
            method: "POST",
            body: formData
          })
          .then(function (response) { return response.json(); })
          .then(function (data) {
            if (data.success) {
              currentDraftId = data.draft_id || currentDraftId;
              var now = new Date();
              var timeStr = now.toLocaleTimeString([], { hour: "numeric", minute: "2-digit" });
              updateDraftStatus("Draft saved at " + timeStr);
            } else {
              updateDraftStatus("Could not save draft");
            }
          })
          .catch(function () {
            updateDraftStatus("Could not save draft");
          });
        }
        
        function scheduleDraftSave() {
          if (draftSaveTimeout) clearTimeout(draftSaveTimeout);
          draftSaveTimeout = setTimeout(saveDraft, 10000); // Save after 10 seconds of inactivity
        }
        
        if (subjectInput && bodyTextarea) {
          subjectInput.addEventListener("input", scheduleDraftSave);
          bodyTextarea.addEventListener("input", scheduleDraftSave);
        }
        
        // Clear draft ID when sending
        if (composeForm) {
          composeForm.addEventListener("submit", function () {
            currentDraftId = "";
          });
        }
      })();
)();

      <?php if ($composeOpen): ?>
      openCompose();
      <?php endif; ?>
    })();
  </script>
</body>
</html>
