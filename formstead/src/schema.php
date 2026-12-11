<?php
declare(strict_types=1);

namespace Formstead;

const PUBLIC_ID_ALPHABET = '0123456789abcdefghjkmnpqrstvwxyz';

class SchemaException extends \RuntimeException
{
}

function installationState(\PDO $pdo, array $configuration): array
{
    $state = $pdo->query('SELECT installation_id, schema_version, completed_at FROM fs_installation WHERE id = 1')->fetch();
    if (!$state || !hash_equals($configuration['installation_id'], $state['installation_id']) || $state['completed_at'] === null) {
        throw new SchemaException('Database ownership or installation status does not match the configuration.');
    }
    return $state;
}

function applicationTables(): array
{
    return [
        'fs_forms' => [
            'columns' => [
                'id' => 'bigint unsigned NOT NULL AUTO_INCREMENT',
                'public_id' => 'char(8) NOT NULL',
                'notification_recipient' => 'varchar(254) NULL DEFAULT NULL',
                'embed_language' => 'varchar(2) NULL DEFAULT NULL',
                'name' => 'varchar(200) NOT NULL',
                'active' => 'tinyint unsigned NOT NULL DEFAULT 1',
                'definition' => 'longtext NOT NULL',
                'allowed_origins' => 'longtext NOT NULL',
                'revision' => 'int unsigned NOT NULL DEFAULT 1',
                'created_at' => 'datetime NOT NULL',
                'updated_at' => 'datetime NOT NULL',
            ],
            'indexes' => ['PRIMARY' => [true, ['id']], 'public_id' => [true, ['public_id']]],
        ],
        'fs_submissions' => [
            'columns' => [
                'id' => 'bigint unsigned NOT NULL AUTO_INCREMENT',
                'form_id' => 'bigint unsigned NOT NULL',
                'receipt' => 'char(32) NOT NULL',
                'values_json' => 'longtext NOT NULL',
                'fields_snapshot' => 'longtext NOT NULL',
                'form_revision' => 'int unsigned NOT NULL',
                'created_at' => 'datetime NOT NULL',
                'read_at' => 'datetime NULL',
            ],
            'indexes' => [
                'PRIMARY' => [true, ['id']], 'receipt' => [true, ['receipt']],
                'retention_age' => [false, ['created_at', 'id']],
                'form_page' => [false, ['form_id', 'id']],
            ],
        ],
        'fs_submission_keys' => [
            'columns' => [
                'form_id' => 'bigint unsigned NOT NULL',
                'request_key' => 'varchar(128) NOT NULL',
                'payload_hash' => 'char(64) NOT NULL',
                'receipt' => 'char(32) NOT NULL',
                'expires_at' => 'datetime NOT NULL',
            ],
            'indexes' => ['PRIMARY' => [true, ['form_id', 'request_key']], 'expires_at' => [false, ['expires_at']]],
        ],
        'fs_submission_limits' => [
            'columns' => [
                'bucket' => 'char(64) NOT NULL',
                'attempts' => 'int unsigned NOT NULL',
                'window_started' => 'bigint unsigned NOT NULL',
                'expires_at' => 'datetime NOT NULL',
            ],
            'indexes' => ['PRIMARY' => [true, ['bucket']], 'expires_at' => [false, ['expires_at']]],
        ],
        'fs_notification_jobs' => [
            'columns' => [
                'submission_id' => 'bigint unsigned NOT NULL',
                'status' => 'varchar(16) NOT NULL',
                'attempts' => 'tinyint unsigned NOT NULL',
                'available_at' => 'datetime NOT NULL',
                'locked_until' => 'datetime NULL',
                'lock_token' => 'char(32) NULL',
                'finished_at' => 'datetime NULL',
                'last_error' => 'varchar(64) NULL',
            ],
            'indexes' => [
                'PRIMARY' => [true, ['submission_id']],
                'ready' => [false, ['status', 'available_at', 'submission_id']],
                'lease' => [false, ['status', 'locked_until', 'submission_id']],
            ],
            'cascade_delete' => [
                'notification_submission' => ['submission_id', 'fs_submissions', 'id'],
            ],
        ],
    ];
}

function executeWithNewPublicId(\PDOStatement $statement, array $parameters): void
{
    for ($attempt = 1; ; $attempt++) {
        $publicId = '';
        foreach (str_split(random_bytes(8)) as $byte) {
            $publicId .= PUBLIC_ID_ALPHABET[ord($byte) & 31];
        }
        try {
            $statement->execute([$publicId, ...$parameters]);
            return;
        } catch (\PDOException $error) {
            if (($error->errorInfo[1] ?? null) !== 1062 || $attempt === 5) {
                throw $error;
            }
        }
    }
}

function installationLockName(array $configuration): string
{
    return 'formstead-install-' . substr(hash('sha256', $configuration['database']['name']), 0, 40);
}

function acquireInstallationLock(\PDO $pdo, string $name): bool
{
    $statement = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $statement->execute([$name]);
    return (int) $statement->fetchColumn() === 1;
}

function releaseInstallationLock(\PDO $pdo, string $name): void
{
    $statement = $pdo->prepare('SELECT RELEASE_LOCK(?)');
    $statement->execute([$name]);
}

function createSchemaTable(\PDO $pdo, string $name, array $table): void
{
    $parts = [];
    foreach ($table['columns'] as $column => $definition) {
        $parts[] = "`$column` $definition";
    }
    foreach ($table['indexes'] as $index => [$unique, $columns]) {
        $prefix = $index === 'PRIMARY' ? 'PRIMARY KEY' : ($unique ? 'UNIQUE KEY' : 'KEY') . " `$index`";
        $parts[] = $prefix . ' (`' . implode('`, `', $columns) . '`)';
    }
    foreach ($table['cascade_delete'] ?? [] as $constraint => [$column, $parent, $parentColumn]) {
        $parts[] = "CONSTRAINT `$constraint` FOREIGN KEY (`$column`) REFERENCES `$parent` (`$parentColumn`) ON DELETE CASCADE";
    }
    // Identifiers and definitions come exclusively from applicationTables().
    $pdo->exec("CREATE TABLE IF NOT EXISTS `$name` (" . implode(', ', $parts) . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin');
}

function verifySchemaTable(\PDO $pdo, string $name, array $table): void
{
    $statement = $pdo->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $statement->execute([$name]);
    if ($statement->fetchColumn() !== 'InnoDB') {
        throw new SchemaException("Table $name is incomplete. Check the installation or restore a matching backup.");
    }
    $columns = $pdo->query("SHOW FULL COLUMNS FROM `$name`")->fetchAll(\PDO::FETCH_UNIQUE);
    foreach ($table['columns'] as $column => $definition) {
        preg_match('/^([a-z]+(?:\(\d+\))?(?: unsigned)?)/', $definition, $match);
        $actual = $columns[$column] ?? [];
        $type = preg_replace('/\b(tinyint|int|bigint)\(\d+\)/', '$1', $actual['Type'] ?? '');
        $nullable = str_contains($definition, 'NOT NULL') ? 'NO' : 'YES';
        $increment = str_contains($definition, 'AUTO_INCREMENT');
        if ($type !== $match[1] || ($actual['Null'] ?? '') !== $nullable
            || str_contains($actual['Extra'] ?? '', 'auto_increment') !== $increment
            || (str_ends_with($definition, 'DEFAULT NULL') && !in_array($actual['Default'] ?? null, [null, 'NULL'], true))
            || (isset($actual['Collation']) && $actual['Collation'] !== 'utf8mb4_bin')) {
            throw new SchemaException("Unexpected definition for column $name.$column.");
        }
    }
    $indexes = [];
    foreach ($pdo->query("SHOW INDEX FROM `$name`") as $index) {
        $indexes[$index['Key_name']]['columns'][(int) $index['Seq_in_index']] = $index['Column_name'];
        $indexes[$index['Key_name']]['unique'] = (int) $index['Non_unique'] === 0;
        if ($index['Sub_part'] !== null) {
            throw new SchemaException("Unexpected partial index on $name.");
        }
    }
    foreach ($table['indexes'] as $index => [$unique, $expectedColumns]) {
        $actual = $indexes[$index] ?? ['columns' => [], 'unique' => null];
        ksort($actual['columns']);
        if ($actual['unique'] !== $unique || array_values($actual['columns']) !== $expectedColumns) {
            throw new SchemaException("Unexpected definition for index $name.$index.");
        }
    }
    foreach ($table['cascade_delete'] ?? [] as $constraint => [$column, $parent, $parentColumn]) {
        $statement = $pdo->prepare('SELECT k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE
            FROM information_schema.KEY_COLUMN_USAGE k
            JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.TABLE_NAME = k.TABLE_NAME AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
            WHERE k.CONSTRAINT_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_SCHEMA = DATABASE()
                AND k.TABLE_NAME = ? AND k.CONSTRAINT_NAME = ?');
        $statement->execute([$name, $constraint]);
        if ($statement->fetchAll(\PDO::FETCH_NUM) !== [[$column, $parent, $parentColumn, 'CASCADE']]) {
            throw new SchemaException("Unexpected definition for foreign key $name.$constraint.");
        }
    }
}

function requireCurrentSchema(\PDO $pdo, array $configuration): array
{
    $state = installationState($pdo, $configuration);
    $version = (int) $state['schema_version'];
    if ($version !== SCHEMA_VERSION) {
        throw new SchemaException('The database schema does not match this release. Restore matching files and database.');
    }
    verifySchemaTable($pdo, 'fs_admins', [
        'columns' => ['recovery_code_hash' => 'binary(32) NULL DEFAULT NULL'],
        'indexes' => [],
    ]);
    foreach (applicationTables() as $name => $table) {
        verifySchemaTable($pdo, $name, $table);
    }
    return $state;
}
