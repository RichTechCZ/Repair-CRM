<?php
/** Queue a GitHub revision for the local updater. This endpoint never deploys files. */
$workerToken = (string)($_SERVER['HTTP_X_CRM_UPDATE_WORKER'] ?? '');
if ($workerToken !== '') {
    define('CRM_STATELESS', true);
}
require_once __DIR__ . '/../includes/api_bootstrap.php';
require_once __DIR__ . '/../includes/release_queue.php';

if ($workerToken !== '') {
    api_bootstrap(['auth' => false, 'post' => false]);
    if (!crmReleaseWorkerAuthorized($workerToken)) {
        api_json_exit(['success' => false], 403);
    }
    checkApiRateLimit('release_worker', 30, 60);
    try {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if ($method === 'GET') {
            $request = crmReadReleaseRequest($pdo);
            api_json_exit(['success' => true, 'request' => crmReleaseRequestAvailable($request, time())
                ? crmPublicReleaseRequest($request) : null]);
        }
        if ($method !== 'POST') {
            api_json_exit(['success' => false], 405);
        }
        $id = $_POST['id'] ?? null;
        $state = $_POST['state'] ?? null;
        $lease = $_POST['lease'] ?? '';
        if (!is_string($id) || !preg_match('/^[a-f0-9]{32}$/D', $id)
            || !in_array($state, ['running', 'succeeded', 'failed'], true) || !is_string($lease)) {
            api_json_exit(['success' => false], 422);
        }
        if ($state === 'succeeded') {
            $current = crmReadReleaseRequest($pdo);
            if ($current === null || $current['revision'] !== crmInstalledRevision(dirname(__DIR__))) {
                api_json_exit(['success' => false], 409);
            }
        }
        $request = crmUpdateReleaseRequest($pdo, $id, $state, $lease);
        if ($request === null) {
            api_json_exit(['success' => false], 409);
        }
        api_json_exit(['success' => true, 'request' => crmPublicReleaseRequest($request), 'lease' => $request['lease'] ?? null]);
    } catch (Throwable $error) {
        api_exception_exit($error, 500);
    }
}

api_bootstrap(['post' => true, 'csrf' => true, 'role' => 'admin',
    'rate' => ['action' => 'queue_github_release', 'max' => 8, 'window' => 300]]);

if (crmReleaseWorkerHash() === '') {
    api_json_exit(['success' => false, 'message' => __('release_worker_unavailable')], 503);
}

try {
    $revision = crmReleaseRevision($_POST['revision'] ?? null);
    $installed = crmInstalledRevision(dirname(__DIR__));
    $metadata = json_decode((string)get_setting(CRM_RELEASE_METADATA_KEY, ''), true);
    $requested = $metadata['remote_revision'] ?? null;
    if ($installed === '' || $revision === '' || $revision !== $requested || $revision === $installed
        || (int)($metadata['checked_at'] ?? 0) < time() - 300) {
        api_json_exit(['success' => false, 'message' => __('release_request_refresh')], 409);
    }
    if (($metadata['quality_ready'] ?? false) !== true) {
        api_json_exit(['success' => false, 'message' => __('release_waiting_quality')], 409);
    }
    $migrations = $metadata['remote_migrations'] ?? null;
    if (($metadata['installed_revision'] ?? '') !== $installed || ($metadata['changed_migrations'] ?? null) !== []
        || !is_array($migrations) || array_diff($migrations, crmAppliedMigrationNames($pdo))) {
        api_json_exit(['success' => false, 'message' => __('release_request_migrations')], 409);
    }
    $request = crmQueueRelease($pdo, $revision);
    if ($request['revision'] !== $revision) {
        api_json_exit(['success' => false, 'message' => __('release_request_busy')], 409);
    }
    api_json_exit(['success' => true, 'request' => crmPublicReleaseRequest($request)], 202);
} catch (Throwable $error) {
    api_exception_exit($error, 500);
}
