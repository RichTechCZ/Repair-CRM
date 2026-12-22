<?php
/**
 * Current CSRF token for a page that outlived its session. After signing in again in another
 * tab, the page refreshes its token here instead of reloading and losing typed data.
 */
require_once __DIR__ . '/../includes/api_bootstrap.php';
api_bootstrap([
    'post' => false,
    'csrf' => false,
    'rate' => ['action' => 'session_token', 'max' => 30, 'window' => 60],
]);

api_json_exit([
    'success' => true,
    'csrf_token' => (string)($_SESSION['csrf_token'] ?? ''),
    'account' => (string)$_SESSION['user_id'],
]);
