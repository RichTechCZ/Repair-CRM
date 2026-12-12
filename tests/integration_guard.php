<?php

function crmIntegrationTarget(): array
{
    $host = getenv('DB_HOST');
    $port = filter_var(getenv('DB_PORT') ?: '3306', FILTER_VALIDATE_INT);
    $name = getenv('DB_NAME');
    $user = getenv('DB_USER');
    if (!in_array($host, ['127.0.0.1', '::1'], true)
        || !$port || $port < 1 || $port > 65535
        || !preg_match('/^[a-zA-Z0-9_]+_(test|ci|audit)\z/', (string)$name)
        || !preg_match('/^[a-zA-Z0-9_]+\z/', (string)$user)
        || in_array(strtolower($user), ['root', 'admin', 'administrator'], true)
        || $user === getenv('DB_MIGRATION_USER') || !getenv('DB_PASS')) {
        throw new RuntimeException('Refusing integration test: supply a local disposable DB and dedicated runtime account.');
    }
    return compact('host', 'port', 'name', 'user');
}

function crmAssertIntegrationConnection(PDO $pdo, array $expected): void
{
    $actual = $pdo->query("SELECT DATABASE() AS db_name, @@port AS port,
        SUBSTRING_INDEX(CURRENT_USER(), '@', 1) AS account")->fetch(PDO::FETCH_ASSOC);
    if (DB_HOST !== $expected['host'] || DB_NAME !== $expected['name'] || DB_USER !== $expected['user']
        || $actual['db_name'] !== $expected['name'] || (int)$actual['port'] !== $expected['port']
        || $actual['account'] !== $expected['user']) {
        throw new RuntimeException('Refusing integration test: unexpected database connection.');
    }

    $hasSchemaGrant = false;
    $schema = preg_quote('`' . $expected['name'] . '`' . '.*', '/');
    foreach ($pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
        if (str_starts_with($grant, 'GRANT USAGE ON *.* TO ')) {
            continue;
        }
        if (!preg_match('/^GRANT (SELECT|INSERT|UPDATE|DELETE)(, (SELECT|INSERT|UPDATE|DELETE))* ON ' .
            $schema . ' TO /', str_replace('\\_', '_', $grant))
            || str_contains($grant, 'WITH GRANT OPTION')) {
            throw new RuntimeException('Refusing integration test: use DML privileges on the test schema only.');
        }
        $hasSchemaGrant = true;
    }
    if (!$hasSchemaGrant) {
        throw new RuntimeException('Refusing integration test: no test schema grant.');
    }
}
