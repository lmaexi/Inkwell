<?php
// Shows one reader's ID file. Admin only, because uploads/ids is closed to the web.
session_start();
require '../database/connection.php';

$me = $_SESSION['user'] ?? null;
$db = null;
if ($me) {
    $s = $pdo->prepare("SELECT role, status, session_version FROM users WHERE user_id = ?");
    $s->execute([$me['id']]);
    $db = $s->fetch();
}
if (!$me || !$db || $db['role'] !== 'admin' || $db['status'] !== 'active'
    || (isset($me['version']) && (int)$me['version'] !== (int)$db['session_version'])) {
    http_response_code(403);
    exit('Not allowed.');
}

$s = $pdo->prepare(
    "SELECT cv.id_file
     FROM customer_verifications cv
     JOIN users u ON u.user_id = cv.customer_id
     WHERE cv.verification_id = ? AND u.role = 'customer'"
);
$s->execute([(int)($_GET['id'] ?? 0)]);
$row = $s->fetch();

$path = $row && $row['id_file'] ? __DIR__ . '/../uploads/ids/' . basename($row['id_file']) : '';
if (!$path || !is_file($path)) {
    http_response_code(404);
    exit('File not found.');
}

$mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
if (!in_array($mime, ['image/jpeg', 'image/png', 'application/pdf'], true)) {
    http_response_code(415);
    exit('Unsupported file.');
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
header('Content-Disposition: inline; filename="id-' . (int)$_GET['id'] . '"');
readfile($path);