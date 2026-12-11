<?php
declare(strict_types=1);

namespace Formstead;

require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/smtp-test.php';

const NOTIFICATION_MAX_ATTEMPTS = 3;

function runNotifications(\PDO $pdo, array $configuration): array
{
    if (is_file(STORAGE . '/update-state.json')) {
        return ['notification_run' => 'maintenance'];
    }
    // Use the same lock as the updater so it can take a consistent snapshot.
    $lockName = installationLockName($configuration);
    $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute([$lockName]);
    if ((int) $lock->fetchColumn() !== 1) {
        return ['notification_run' => 'busy'];
    }
    try {
        clearstatcache(true, STORAGE . '/update-state.json');
        if (is_file(STORAGE . '/update-state.json')) {
            return ['notification_run' => 'maintenance'];
        }
        $enabled = notificationsEnabled();
        $test = smtpTestState();
        if (!$enabled && !smtpTestWaiting($test)) {
            return recordNotificationRun(['notification_run' => 'disabled']);
        }
        require_once __DIR__ . '/smtp-settings.php';
        $settings = notificationSmtpSettings();
        if ($settings === null) {
            if (smtpTestWaiting($test)) {
                writeSmtpTest($test, 'failed', 'smtp_config');
            }
            return recordNotificationRun(['notification_run' => 'configuration_error', 'error_code' => 'smtp_config']);
        }

        require_once __DIR__ . '/notification-smtp.php';
        $language = installationLanguage($configuration);
        $deadline = hrtime(true) + 40_000_000_000;
        $testOutcome = runSmtpTest($test, $settings, $configuration, $language);
        if (!$enabled) {
            return recordNotificationRun(['notification_run' => 'disabled'] + $testOutcome);
        }
        $summary = ['notification_run' => 'completed', 'sent' => 0, 'retried' => 0, 'failed' => 0, 'recovered' => 0];
        $summary += $testOutcome;
        $summary['recovered'] = recoverNotificationJobs($pdo);
        for ($i = 0; $i < 8 && $deadline - hrtime(true) >= 12_000_000_000; $i++) {
            if (!notificationsEnabled()) {
                break;
            }
            $job = claimNotification($pdo);
            if ($job === null) {
                break;
            }

            $delivery = claimedNotificationDelivery($pdo, $job);
            if ($delivery === null) {
                continue;
            }
            $recipient = $delivery['notification_recipient'] ?? $settings['to'];
            $error = sendNotification(
                [...$settings, 'to' => $recipient],
                (string) $job['submission_id'],
                $delivery['receipt'],
                $language,
                hrtime(true) + 12_000_000_000,
            );
            $transient = in_array($error, ['smtp_temporary', 'smtp_unavailable', 'result_unknown'], true);
            $result = $error === null ? 'sent'
                : ($transient && $job['attempts'] < NOTIFICATION_MAX_ATTEMPTS ? 'pending' : 'failed');
            if (finishNotification($pdo, $job, $result, $error)) {
                $summary[$result === 'pending' ? 'retried' : $result]++;
            }
        }
        return recordNotificationRun($summary);
    } finally {
        $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
    }
}

function runSmtpTest(array $test, array $settings, array $configuration, string $language): array
{
    if (!smtpTestWaiting($test)) {
        return [];
    }
    if (!smtpTestMatches($test, $settings, $configuration)) {
        writeSmtpTest($test, 'failed', 'smtp_config_changed');
        return [];
    }
    $error = 'result_unknown';
    if ($test['status'] === 'pending') {
        writeSmtpTest($test, 'sending');
        $error = sendNotificationMail(
            $settings,
            'formstead-test-' . $test['id'],
            translate($language, 'mail.test_subject'),
            translate($language, 'mail.test_body', $settings['panel_url'] . '/?view=smtp'),
            hrtime(true) + 12_000_000_000,
        );
    }
    // A previous process may have sent the message before it stopped. Do not send it again.
    $status = $error === null ? 'sent' : 'failed';
    writeSmtpTest($test, $status, $error);
    return ['smtp_test' => $status, 'smtp_test_error' => $error];
}

function recordNotificationRun(array $summary): array
{
    $summary['checked_at'] = gmdate('Y-m-d H:i:s');
    $summary['last_success_at'] = $summary['notification_run'] === 'completed'
        ? $summary['checked_at'] : (notificationCronReport()['last_success_at'] ?? null);
    atomicWrite(STORAGE . '/notifications-cron.json', json_encode($summary, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n");
    return $summary;
}

function recoverNotificationJobs(\PDO $pdo): int
{
    $statement = $pdo->prepare("UPDATE fs_notification_jobs
        SET status = IF(attempts >= ?, 'failed', 'pending'),
            available_at = IF(attempts < ?, DATE_ADD(locked_until, INTERVAL IF(attempts = 1, 5, 15) MINUTE), available_at),
            finished_at = IF(attempts >= ?, UTC_TIMESTAMP(), NULL),
            last_error = 'result_unknown', locked_until = NULL, lock_token = NULL
        WHERE status = 'sending' AND locked_until <= UTC_TIMESTAMP()
        ORDER BY locked_until LIMIT 100");
    $statement->execute([NOTIFICATION_MAX_ATTEMPTS, NOTIFICATION_MAX_ATTEMPTS, NOTIFICATION_MAX_ATTEMPTS]);
    return $statement->rowCount();
}

function claimNotification(\PDO $pdo): ?array
{
    $pdo->beginTransaction();
    try {
        $next = $pdo->prepare("SELECT submission_id, attempts FROM fs_notification_jobs
            WHERE status = 'pending' AND available_at <= UTC_TIMESTAMP() AND attempts < ?
            ORDER BY available_at, submission_id LIMIT 1 FOR UPDATE");
        $next->execute([NOTIFICATION_MAX_ATTEMPTS]);
        $job = $next->fetch();
        if (!$job) {
            $pdo->commit();
            return null;
        }

        $job['lock_token'] = bin2hex(random_bytes(16));
        $job['attempts'] = (int) $job['attempts'] + 1;
        $update = $pdo->prepare("UPDATE fs_notification_jobs
            SET status = 'sending', attempts = ?, lock_token = ?, locked_until = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 MINUTE)
            WHERE submission_id = ?");
        $update->execute([$job['attempts'], $job['lock_token'], $job['submission_id']]);
        $pdo->commit();
        return $job;
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}

function claimedNotificationDelivery(\PDO $pdo, array $job): ?array
{
    $statement = $pdo->prepare("SELECT s.receipt, f.notification_recipient FROM fs_notification_jobs j
        JOIN fs_submissions s ON s.id = j.submission_id
        LEFT JOIN fs_forms f ON f.id = s.form_id
        WHERE j.submission_id = ? AND j.status = 'sending' AND j.lock_token = ? AND j.locked_until > UTC_TIMESTAMP()");
    $statement->execute([$job['submission_id'], $job['lock_token']]);
    return $statement->fetch() ?: null;
}

function finishNotification(\PDO $pdo, array $job, string $status, ?string $error): bool
{
    $delay = $job['attempts'] === 1 ? 5 : 15;
    $statement = $pdo->prepare("UPDATE fs_notification_jobs
        SET status = ?, last_error = ?, locked_until = NULL, lock_token = NULL,
            available_at = IF(? = 'pending', DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? MINUTE), available_at),
            finished_at = IF(? = 'pending', NULL, UTC_TIMESTAMP())
        WHERE submission_id = ? AND status = 'sending' AND lock_token = ?");
    $statement->execute([$status, $error, $status, $delay, $status, $job['submission_id'], $job['lock_token']]);
    return $statement->rowCount() === 1;
}
