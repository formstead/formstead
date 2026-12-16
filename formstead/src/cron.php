<?php
declare(strict_types=1);

namespace Formstead;

function cronCheckStatus(\PDO $pdo, int $schemaVersion): array
{
    return [
        'checked_at' => gmdate('Y-m-d H:i:s'),
        'php' => PHP_VERSION,
        'database' => (string) $pdo->query('SELECT VERSION()')->fetchColumn(),
        'schema_version' => $schemaVersion,
    ];
}

function writeCronCheck(array $status): void
{
    atomicWrite(STORAGE . '/cron-status.json', json_encode($status, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n");
}

function runCron(\PDO $pdo, array $configuration): array
{
    $checkedAt = gmdate('Y-m-d H:i:s');
    if (installationInMaintenance()) {
        return ['cron_run' => 'maintenance', 'checked_at' => $checkedAt];
    }
    $lockName = installationLockName($configuration);
    if (!acquireInstallationLock($pdo, $lockName)) {
        return ['cron_run' => 'busy', 'checked_at' => $checkedAt];
    }
    try {
        if (installationInMaintenance()) {
            return ['cron_run' => 'maintenance', 'checked_at' => $checkedAt];
        }
        $state = requireCurrentSchema($pdo, $configuration);
        $schemaVersion = (int) $state['schema_version'];
        require_once __DIR__ . '/submissions.php';
        require_once __DIR__ . '/retention-runner.php';
        require_once __DIR__ . '/notification-runner.php';

        // Database locks are reentrant on this connection. Run due retention before dispatching mail.
        $tasks = [
            'check' => static function () use ($pdo, $schemaVersion): array {
                $status = cronCheckStatus($pdo, $schemaVersion);
                writeCronCheck($status);
                return ['status' => 'completed'] + $status;
            },
            'prune_submissions' => static fn (): array => ['status' => 'completed']
                + pruneSubmissionState($pdo, $configuration['database']['name']),
            'retention' => static fn (): array => runRetention($pdo, $configuration, scheduled: true),
            'notifications' => static fn (): array => runNotifications($pdo, $configuration),
        ];
        $results = [];
        foreach ($tasks as $name => $task) {
            try {
                $results[$name] = $task();
            } catch (\Throwable $error) {
                $results[$name] = ['status' => 'failed', 'reference' => reportFailure($error)];
            }
        }
        $failed = in_array('failed', array_column($results, 'status'), true)
            || ($results['retention']['retention_run'] ?? '') === 'failed'
            || ($results['notifications']['notification_run'] ?? '') === 'configuration_error';
        return ['cron_run' => $failed ? 'failed' : 'completed', 'checked_at' => $checkedAt, 'tasks' => $results];
    } finally {
        try {
            releaseInstallationLock($pdo, $lockName);
        } catch (\PDOException $error) {
            // A lost connection releases its locks. Keep the individual task results.
            reportFailure($error);
        }
    }
}
