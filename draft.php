<?php

declare(strict_types=1);

// Autosave endpoint for the compose window.

require __DIR__ . '/includes/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$user = current_user();
if (!$user) {
    http_response_code(401);
    echo json_encode(['error' => 'Sign in required']);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'POST only']);
    exit;
}
csrf_check();

$action = (string) ($_POST['action'] ?? 'save');
$id = (int) ($_POST['draft_id'] ?? 0);

try {
    if ($action === 'delete') {
        if ($id > 0) {
            delete_draft($user['email'], $id);
        }
        echo json_encode(['ok' => true]);
        exit;
    }
    $newId = save_draft($user['email'], $id, [
        'to' => isset($_POST['to']) && is_array($_POST['to']) ? $_POST['to'] : [],
        'cc' => isset($_POST['cc']) && is_array($_POST['cc']) ? $_POST['cc'] : [],
        'custom_to' => (string) ($_POST['custom_to'] ?? ''),
        'custom_cc' => (string) ($_POST['custom_cc'] ?? ''),
        'all_staff' => can_send_all_staff($user) && !empty($_POST['all_staff']),
        'subject' => (string) ($_POST['subject'] ?? ''),
        'body' => (string) ($_POST['body'] ?? ''),
    ]);
    echo json_encode(['ok' => true, 'id' => $newId]);
} catch (Throwable $error) {
    http_response_code(500);
    echo json_encode(['error' => 'Could not save the draft.']);
}
