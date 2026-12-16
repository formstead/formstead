<?php
declare(strict_types=1);

namespace Formstead;

require_once __DIR__ . '/retention.php';

const RETENTION_BATCH_SIZE = 250;
const RETENTION_MAX_BATCHES = 8;
const RETENTION_BUDGET_NS = 10_000_000_000;

function runRetention(\PDO $pdo, array $configuration, bool $scheduled = false): array
{
    $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    $summary = ['checked_at' => $now->format('Y-m-d H:i:s'), 'deleted' => 0, 'batches' => 0];
    if (installationInMaintenance()) {
        return $summary + ['retention_run' => 'maintenance'];
    }
    $lockName = installationLockName($configuration);
    if (!acquireInstallationLock($pdo, $lockName)) {
        return $summary + ['retention_run' => 'busy'];
    }
    $mysqlTimeouts = null;
    try {
        if (installationInMaintenance()) {
            return $summary + ['retention_run' => 'maintenance'];
        }
        $previous = retentionReport();
        $lastStartedAt = $previous['last_started_at'] ?? null;
        $lastStarted = is_string($lastStartedAt)
            ? \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $lastStartedAt, $now->getTimezone())
            : false;
        if ($lastStarted !== false) {
            $summary['last_started_at'] = $lastStartedAt;
        }
        requireCurrentSchema($pdo, $configuration);
        $settings = retentionSettings();
        if (!$settings['enabled']) {
            $summary['retention_run'] = 'paused';
            return $scheduled ? $summary : writeRetentionReport($summary);
        }
        if ($scheduled && $lastStarted !== false && $now->getTimestamp() - $lastStarted->getTimestamp() < SECONDS_PER_DAY) {
            return $summary + ['retention_run' => 'not_due'];
        }

        $days = parseRetentionDays((string) $settings['days'], $now, installationLanguage($configuration));
        $summary['cutoff'] = retentionCutoff($days, $now);
        // Persist the daily boundary before deleting, including for a run interrupted mid-batch.
        $summary['last_started_at'] = $summary['checked_at'];
        $summary['retention_run'] = 'running';
        writeRetentionReport($summary);

        $batchSize = RETENTION_BATCH_SIZE;
        // Each batch commits independently. The foreign key deletes associated notification jobs.
        $deleteSql = "DELETE FROM fs_submissions WHERE created_at < ? ORDER BY created_at, id LIMIT $batchSize";
        if (str_contains($pdo->getAttribute(\PDO::ATTR_SERVER_VERSION), 'MariaDB')) {
            $deleteSql = 'SET STATEMENT max_statement_time = 3, innodb_lock_wait_timeout = 2 FOR ' . $deleteSql;
        } else {
            // MySQL's statement execution timeout only applies to read-only SELECT.
            $mysqlTimeouts = $pdo->query('SELECT @@SESSION.innodb_lock_wait_timeout, @@SESSION.lock_wait_timeout')
                ->fetch(\PDO::FETCH_NUM);
            $pdo->exec('SET SESSION innodb_lock_wait_timeout = 2, SESSION lock_wait_timeout = 3');
        }
        $delete = $pdo->prepare($deleteSql);
        $deadline = hrtime(true) + RETENTION_BUDGET_NS;
        for ($batch = 0; $batch < RETENTION_MAX_BATCHES && hrtime(true) < $deadline; $batch++) {
            $delete->execute([$summary['cutoff']]);
            $deleted = $delete->rowCount();
            $summary['deleted'] += $deleted;
            if ($deleted > 0) {
                $summary['batches']++;
            }
            if ($deleted < $batchSize) {
                $summary['retention_run'] = 'completed';
                return writeRetentionReport($summary);
            }
            writeRetentionReport($summary);
        }
        $summary['retention_run'] = 'limited';
        return writeRetentionReport($summary);
    } catch (\Throwable $error) {
        reportFailure($error);
        $summary['retention_run'] = 'failed';
        $summary['error_code'] = match (true) {
            $error instanceof SchemaException => 'retention_schema',
            $error instanceof \PDOException => 'retention_database',
            $error instanceof \InvalidArgumentException, $error instanceof \JsonException => 'retention_settings',
            default => 'retention_storage',
        };
        try {
            return writeRetentionReport($summary);
        } catch (\Throwable $reportError) {
            reportFailure($reportError);
            return $summary + ['report_error' => 'retention_storage'];
        }
    } finally {
        if ($mysqlTimeouts !== null) {
            try {
                $pdo->exec(sprintf('SET SESSION innodb_lock_wait_timeout = %d, SESSION lock_wait_timeout = %d', ...$mysqlTimeouts));
            } catch (\PDOException $error) {
                reportFailure($error);
            }
        }
        try {
            releaseInstallationLock($pdo, $lockName);
        } catch (\PDOException $error) {
            // The database releases advisory locks when the connection is lost.
            reportFailure($error);
        }
    }
}

function writeRetentionReport(array $summary): array
{
    atomicWrite(RETENTION_REPORT, json_encode($summary, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n");
    return $summary;
}
