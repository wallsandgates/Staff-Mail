<?php

declare(strict_types=1);

require __DIR__ . '/includes/bootstrap.php';

$user = require_login();
$signature = employee_signature($user);
if (empty($signature['image'])) {
    http_response_code(404);
    exit('No signature image.');
}

$path = signature_image_path($signature['image']);
if (!is_file($path)) {
    http_response_code(404);
    exit('Signature image missing.');
}

$mime = (string) $signature['image']['mime'];
$name = (string) $signature['image']['name'];

header('Content-Type: ' . $mime);
header('Content-Disposition: inline; filename="' . str_replace('"', '', $name) . '"');
header('Content-Length: ' . (string) filesize($path));
header('Cache-Control: private, max-age=3600');
readfile($path);
exit;
