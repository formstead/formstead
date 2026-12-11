<?php
declare(strict_types=1);

namespace Formstead;

const RETENTION_SETTINGS = STORAGE . '/retention.json';
const RETENTION_REPORT = STORAGE . '/retention-cron.json';
const SECONDS_PER_DAY = 86400;

function retentionSettings(): array
{
    if (!is_file(RETENTION_SETTINGS)) {
        return ['days' => null, 'enabled' => false, 'revision' => null];
    }
    $contents = file_get_contents(RETENTION_SETTINGS);
    if ($contents === false) {
        throw new \RuntimeException('Nie można odczytać okresu przechowywania.');
    }
    $settings = json_decode($contents, true, 4, JSON_THROW_ON_ERROR);
    $days = $settings['days'] ?? null;
    $enabled = $settings['enabled'] ?? null;
    $revision = $settings['revision'] ?? null;
    if (!is_int($days) || $days < 1 || !is_bool($enabled)
        || !is_string($revision) || !preg_match('/\A[a-f0-9]{32}\z/', $revision)) {
        throw new \RuntimeException('Niepoprawne ustawienia retencji.');
    }
    return ['days' => $days, 'enabled' => $enabled, 'revision' => $revision];
}

function parseRetentionDays(string $value, \DateTimeImmutable $now, string $language): int
{
    $earliest = new \DateTimeImmutable('1000-01-01T00:00:00Z');
    $maximum = intdiv($now->getTimestamp() - $earliest->getTimestamp(), SECONDS_PER_DAY);
    $days = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $maximum]]);
    if ($days === false) {
        throw new \InvalidArgumentException(translate($language, 'error.retention_days', $maximum));
    }
    return $days;
}

function writeRetentionSettings(int $days, bool $enabled): void
{
    $settings = ['days' => $days, 'enabled' => $enabled, 'revision' => bin2hex(random_bytes(16))];
    atomicWrite(RETENTION_SETTINGS, json_encode($settings, JSON_THROW_ON_ERROR) . "\n");
}

function changeRetentionSettings(\PDO $pdo, array $configuration, string $action, ?int $days): string
{
    $language = installationLanguage($configuration);
    $lockName = installationLockName($configuration);
    if (!acquireInstallationLock($pdo, $lockName)) {
        http_response_code(409);
        throw new \InvalidArgumentException(translate($language, 'error.installation_busy'));
    }
    try {
        if (installationInMaintenance()) {
            http_response_code(503);
            throw new \InvalidArgumentException(translate($language, 'error.installation_unavailable'));
        }
        $settings = retentionSettings();
        switch ($action) {
            case 'save_retention':
                if ($settings['days'] !== $days) {
                    writeRetentionSettings($days, false);
                }
                $messageKey = $settings['enabled'] && $settings['days'] !== $days
                    ? 'retention.saved_and_paused'
                    : 'retention.saved';
                break;
            case 'enable_retention':
                $preview = $_SESSION['retention_activation'] ?? null;
                if ($settings['enabled'] || $settings['days'] === null || $preview === null
                    || $preview['days'] !== $settings['days'] || $preview['revision'] !== $settings['revision']
                    || !hash_equals($preview['token'], post('preview_token'))) {
                    throw new \InvalidArgumentException(translate($language, 'error.retention_preview'));
                }
                writeRetentionSettings($settings['days'], true);
                $messageKey = 'retention.enabled_notice';
                break;
            case 'pause_retention':
                if ($settings['enabled']) {
                    writeRetentionSettings($settings['days'], false);
                }
                $messageKey = 'retention.paused_notice';
                break;
            default:
                throw new \InvalidArgumentException(translate($language, 'error.retention_action'));
        }
        unset($_SESSION['retention_activation']);
        return $messageKey;
    } finally {
        releaseInstallationLock($pdo, $lockName);
    }
}

function retentionCutoff(int $days, \DateTimeImmutable $now): string
{
    return $now->setTimestamp($now->getTimestamp() - $days * SECONDS_PER_DAY)->format('Y-m-d H:i:s');
}

function retentionPreview(\PDO $pdo, int $days, \DateTimeImmutable $now): array
{
    $cutoff = retentionCutoff($days, $now);
    // Match the inbox and count deliveries waiting for dispatch or already in progress.
    $statement = $pdo->prepare("SELECT COUNT(*) AS submissions, COUNT(j.submission_id) AS deliveries
        FROM fs_submissions s
        LEFT JOIN fs_notification_jobs j ON j.submission_id = s.id AND j.status IN ('pending', 'sending')
        WHERE s.created_at < ?");
    $statement->execute([$cutoff]);
    return $statement->fetch() + [
        'calculated_at' => $now->format('Y-m-d H:i:s'),
        'cutoff' => $cutoff,
    ];
}

function retentionReport(): array
{
    $contents = @file_get_contents(RETENTION_REPORT);
    $report = $contents === false ? null : json_decode($contents, true, 4);
    return is_array($report) ? $report : [];
}
