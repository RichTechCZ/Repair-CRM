<?php
require_once __DIR__ . '/../includes/api_bootstrap.php';

api_bootstrap([
    'auth' => true,
    'post' => false,
    'csrf' => false,
    'permission' => 'admin_access',
    'rate' => ['action' => 'download_backup', 'max' => 20, 'window' => 60],
    'json' => false,
]);

// Keep authenticated legacy GET links working. Settings uses POST to keep CSRF out of URLs.
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['POST', 'GET'], true)) {
    header('Allow: GET, POST');
    http_response_code(405);
    exit;
}
$input = $method === 'POST' ? $_POST : $_GET;
if (!validateCsrfToken($input['csrf_token'] ?? '')) {
    http_response_code(403);
    exit(__('csrf_token_invalid'));
}

$filename = $input['file'] ?? '';
if (!is_string($filename) || !preg_match('/^backup_[A-Za-z0-9_.-]+_\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}\.sql\z/', $filename)) {
    http_response_code(400);
    exit('Invalid backup name');
}

$backupDir = crmBackupDirectory(false);
$base = realpath($backupDir);
// realpath() fails when the directory was just created or path is not yet resolved;
// fall back to the logical directory when it already exists.
if ($base === false && is_dir($backupDir)) {
    $base = realpath(rtrim($backupDir, "/\\"));
}
$path = $base !== false ? realpath($base . DIRECTORY_SEPARATOR . $filename) : false;

if (!$base || !$path || strpos($path, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($path)) {
    http_response_code(404);
    exit('Backup not found');
}

header('Content-Type: application/sql');
header('Content-Disposition: attachment; filename="' . basename($path) . '"');
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, max-age=0');
readfile($path);
exit;
