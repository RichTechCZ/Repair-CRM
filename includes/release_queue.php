<?php

require_once __DIR__ . '/env_loader.php';
require_once __DIR__ . '/release_info.php';

const CRM_RELEASE_QUEUE_KEY = 'github_release_request';
const CRM_RELEASE_LEASE_SECONDS = 1800;
const CRM_RELEASE_METADATA_KEY = 'github_release_check_v3';

function crmReleaseWorkerHash(): string
{
    $hash = (string)crmEnv('CRM_UPDATE_WORKER_TOKEN_HASH');
    return preg_match('/^[a-f0-9]{64}$/D', $hash) ? $hash : '';
}

function crmReleaseWorkerAuthorized(string $token): bool
{
    $hash = crmReleaseWorkerHash();
    return $hash !== '' && preg_match('/^[a-f0-9]{64}$/D', $token)
        && hash_equals($hash, hash('sha256', $token));
}

function crmReadReleaseRequest(PDO $pdo, bool $lock = false): ?array
{
    $stmt = $pdo->prepare('SELECT setting_value FROM system_settings WHERE setting_key = ?' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([CRM_RELEASE_QUEUE_KEY]);
    $row = json_decode((string)$stmt->fetchColumn(), true);
    return is_array($row) && crmReleaseRevision($row['revision'] ?? null) !== ''
        && is_string($row['id'] ?? null) && preg_match('/^[a-f0-9]{32}$/D', $row['id'])
        && in_array($row['state'] ?? null, ['queued', 'running', 'succeeded', 'failed'], true)
        && is_int($row['updated_at'] ?? null) ? $row : null;
}

function crmPublicReleaseRequest(?array $request): ?array
{
    return $request === null ? null : [
        'id' => $request['id'],
        'revision' => $request['revision'],
        'state' => $request['state'],
    ];
}

function crmReleaseRequestAvailable(?array $request, int $now): bool
{
    return $request !== null && (
        $request['state'] === 'queued'
        || ($request['state'] === 'running' && $request['updated_at'] <= $now - CRM_RELEASE_LEASE_SECONDS)
    );
}

function crmChangeReleaseRequest(PDO $pdo, callable $change): ?array
{
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO system_settings (setting_key, setting_value) VALUES (?, NULL)
             ON DUPLICATE KEY UPDATE setting_key = setting_key'
        );
        $stmt->execute([CRM_RELEASE_QUEUE_KEY]);
        $current = crmReadReleaseRequest($pdo, true);
        $next = $change($current);
        if ($next !== null && $next !== $current) {
            $stmt = $pdo->prepare('UPDATE system_settings SET setting_value = ? WHERE setting_key = ?');
            $stmt->execute([json_encode($next, JSON_THROW_ON_ERROR), CRM_RELEASE_QUEUE_KEY]);
        }
        $pdo->commit();
        return $next;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function crmQueueRelease(PDO $pdo, string $revision): array
{
    return crmChangeReleaseRequest($pdo, static function (?array $current) use ($revision): array {
        if ($current !== null && in_array($current['state'], ['queued', 'running'], true)) {
            return $current;
        }
        return [
            'id' => bin2hex(random_bytes(16)),
            'revision' => $revision,
            'state' => 'queued',
            'updated_at' => time(),
        ];
    });
}

function crmUpdateReleaseRequest(PDO $pdo, string $id, string $state, string $lease): ?array
{
    return crmChangeReleaseRequest($pdo, static function (?array $current) use ($id, $state, $lease): ?array {
        if ($current === null || $current['id'] !== $id) {
            return null;
        }
        if ($state === 'running' && $lease !== '') {
            if ($current['state'] !== 'running' || !hash_equals((string)($current['lease'] ?? ''), $lease)
                || crmReleaseRequestAvailable($current, time())) {
                return null;
            }
        } elseif ($state === 'running' && crmReleaseRequestAvailable($current, time())) {
            $current['lease'] = bin2hex(random_bytes(16));
        } elseif (in_array($state, ['succeeded', 'failed'], true) && $current['state'] === 'running'
            && $lease !== '' && !crmReleaseRequestAvailable($current, time())
            && hash_equals((string)($current['lease'] ?? ''), $lease)) {
            unset($current['lease']);
        } else {
            return null;
        }
        $current['state'] = $state;
        $current['updated_at'] = time();
        return $current;
    });
}
