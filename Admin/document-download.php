<?php
require_once __DIR__ . '/../includes/app.php';
app_require_permission('documents.review');

$documentId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$stmt = mysqli_prepare($conn, 'SELECT original_name, storage_name, mime_type FROM portal_documents WHERE id = ? LIMIT 1');
if (!$stmt) {
    error_log('Could not prepare private document lookup: ' . mysqli_error($conn));
    http_response_code(500);
    exit('The document is currently unavailable.');
}
$stmt->bind_param('i', $documentId);
$stmt->execute();
$document = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$document || !preg_match('/^[a-f0-9]{32}\.(pdf|jpg|png)$/', $document['storage_name'])) {
    http_response_code(404);
    exit('Document not found.');
}

$filePath = app_private_storage_directory() . DIRECTORY_SEPARATOR . $document['storage_name'];
if (!is_file($filePath) || !is_readable($filePath)) {
    error_log('Private student document is missing or unreadable: ' . $document['storage_name']);
    http_response_code(404);
    exit('Document not found.');
}

$fileInfo = new finfo(FILEINFO_MIME_TYPE);
$mimeType = $fileInfo->file($filePath);
if (!in_array($mimeType, array('application/pdf', 'image/jpeg', 'image/png'), true)) {
    error_log('Private student document has an unsupported detected type: ' . $document['storage_name']);
    http_response_code(415);
    exit('This document type cannot be served.');
}

$downloadName = basename((string) $document['original_name']);
header('Content-Type: ' . $mimeType);
header('Content-Length: ' . filesize($filePath));
header('Content-Disposition: attachment; filename="student-document"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
header('X-Content-Type-Options: nosniff');
readfile($filePath);
