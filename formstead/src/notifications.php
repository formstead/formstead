<?php
declare(strict_types=1);

namespace Formstead;

function notificationsEnabled(): bool
{
    $contents = @file_get_contents(STORAGE . '/notifications.json');
    if ($contents === false) {
        return false;
    }
    $settings = json_decode($contents, true, 4);
    return is_array($settings) && ($settings['enabled'] ?? false) === true;
}

function notificationCronReport(): array
{
    $contents = @file_get_contents(STORAGE . '/notifications-cron.json');
    $report = $contents === false ? null : json_decode($contents, true, 8);
    return is_array($report) ? $report : [];
}

function notificationErrorMessage(mixed $error, string $language): string
{
    $key = match ($error) {
        'smtp_auth' => 'smtp.error_auth',
        'smtp_rejected' => 'smtp.error_rejected',
        'smtp_temporary' => 'smtp.error_temporary',
        'smtp_unavailable' => 'smtp.error_unavailable',
        'result_unknown' => 'smtp.error_unknown',
        default => null,
    };
    return $key === null ? '' : translate($language, $key);
}

function notificationOverview(\PDO $pdo): array
{
    $counts = $pdo->query("SELECT status, COUNT(*) FROM fs_notification_jobs
        WHERE status IN ('pending', 'sending', 'failed') GROUP BY status")->fetchAll(\PDO::FETCH_KEY_PAIR);
    return [
        'enabled' => notificationsEnabled(),
        'waiting' => (int) ($counts['pending'] ?? 0) + (int) ($counts['sending'] ?? 0),
        'failed' => (int) ($counts['failed'] ?? 0),
        'cron' => notificationCronReport(),
    ];
}

function retryFailedNotification(\PDO $pdo, int $submissionId): bool
{
    $statement = $pdo->prepare("UPDATE fs_notification_jobs
        SET status = 'pending', attempts = 0, available_at = UTC_TIMESTAMP(),
            locked_until = NULL, lock_token = NULL, finished_at = NULL, last_error = NULL
        WHERE submission_id = ? AND status = 'failed'");
    $statement->execute([$submissionId]);
    return $statement->rowCount() === 1;
}
