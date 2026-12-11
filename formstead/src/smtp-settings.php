<?php
declare(strict_types=1);

namespace Formstead;

require_once __DIR__ . '/forms.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/smtp-test.php';

function notificationSmtpSettings(): ?array
{
    try {
        $path = STORAGE . '/smtp.json';
        if (!is_file($path)) {
            return null;
        }
        $contents = file_get_contents($path);
        if ($contents === false) {
            return null;
        }
        $settings = json_decode($contents, true, 8);
        return validateNotificationSmtpSettings($settings);
    } catch (\Throwable $error) {
        reportFailure($error);
        return null;
    }
}

function validateNotificationSmtpSettings(mixed $settings): ?array
{
    if (!is_array($settings)) {
        return null;
    }
    foreach (['panel_url', 'host', 'security', 'from', 'to'] as $key) {
        if (!is_string($settings[$key] ?? null) || $settings[$key] === '') {
            return null;
        }
    }
    try {
        $settings['panel_url'] = normalizedOrigin(rtrim($settings['panel_url'], '/'));
    } catch (\InvalidArgumentException) {
        return null;
    }
    $settings['host'] = strtolower($settings['host']);
    $settings['port'] = filter_var($settings['port'] ?? null, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1, 'max_range' => 65535],
    ]);
    if (!$settings['port'] || !filter_var($settings['host'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
        || !filter_var($settings['from'], FILTER_VALIDATE_EMAIL) || !filter_var($settings['to'], FILTER_VALIDATE_EMAIL)) {
        return null;
    }
    if ($settings['security'] === 'none') {
        $loopbackHosts = ['localhost', '127.0.0.1'];
        $panel = parse_url($settings['panel_url']);
        return $panel['scheme'] === 'http' && in_array($panel['host'], $loopbackHosts, true)
            && in_array($settings['host'], $loopbackHosts, true) ? $settings : null;
    }
    if (!in_array($settings['security'], ['starttls', 'smtps'], true) || !extension_loaded('openssl')
        || !str_starts_with($settings['panel_url'], 'https://')
        || !is_string($settings['username'] ?? null) || $settings['username'] === ''
        || !is_string($settings['password'] ?? null) || $settings['password'] === '') {
        return null;
    }
    return $settings;
}

function smtpSettingsDraft(?array $settings, string $adminEmail): array
{
    $defaults = [
        'host' => '', 'port' => 587, 'security' => 'starttls',
        'username' => '', 'from' => '', 'to' => $adminEmail,
    ];
    foreach ($defaults as $key => $default) {
        $value = $settings[$key] ?? null;
        if (is_string($value) || ($key === 'port' && is_int($value))) {
            $defaults[$key] = $value;
        }
    }
    return $defaults;
}

function submitSmtpSettings(\PDO $pdo, array $configuration, array &$draft): never
{
    $language = installationLanguage($configuration);
    $action = post('action');
    if ($action === 'save_smtp') {
        foreach (array_keys($draft) as $key) {
            $draft[$key] = trim(post($key));
        }
    }
    // Serialize changes with the worker and the ZIP updater.
    $lockName = installationLockName($configuration);
    $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute([$lockName]);
    if ((int) $lock->fetchColumn() !== 1) {
        http_response_code(409);
        throw new \InvalidArgumentException(translate($language, 'error.smtp_busy'));
    }
    try {
        clearstatcache(true, STORAGE . '/update-state.json');
        if (is_file(STORAGE . '/update-state.json')) {
            http_response_code(503);
            throw new \InvalidArgumentException(translate($language, 'error.installation_unavailable'));
        }
        $current = notificationSmtpSettings();
        if ($action === 'save_smtp') {
            $panelUrl = $current['panel_url'] ?? (secureConnection() ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '');
            $settings = $draft + ['panel_url' => $panelUrl, 'password' => post('password')];
            if ($settings['security'] === 'none') {
                if (!localConnection()) {
                    throw new \InvalidArgumentException(translate($language, 'error.smtp_encryption'));
                }
                $settings['username'] = '';
                $settings['password'] = '';
            } elseif ($settings['password'] === '') {
                if ($current === null || strtolower($settings['host']) !== $current['host']
                    || $settings['port'] !== (string) $current['port'] || $settings['security'] !== $current['security']
                    || $settings['username'] !== $current['username']) {
                    throw new \InvalidArgumentException(translate($language, 'error.smtp_password'));
                }
                $settings['password'] = $current['password'];
            }
            $validated = validateNotificationSmtpSettings($settings);
            if ($validated === null) {
                throw new \InvalidArgumentException(translate($language, 'error.smtp_invalid'));
            }
            atomicWrite(STORAGE . '/smtp.json', json_encode($validated, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n");
            $_SESSION['smtp_saved'] = 'smtp.saved';
        } elseif ($action === 'request_smtp_test') {
            requestSmtpTest($current, $configuration);
            $_SESSION['smtp_saved'] = 'smtp.test_queued';
        } elseif (in_array($action, ['enable_smtp', 'pause_smtp'], true)) {
            $enabled = $action === 'enable_smtp';
            if ($enabled && $current === null) {
                throw new \InvalidArgumentException(translate($language, 'error.smtp_save_first'));
            }
            atomicWrite(STORAGE . '/notifications.json', json_encode(['enabled' => $enabled], JSON_THROW_ON_ERROR) . "\n");
            $_SESSION['smtp_saved'] = $enabled ? 'smtp.enabled_notice' : 'smtp.paused_notice';
        } else {
            throw new \InvalidArgumentException(translate($language, 'error.smtp_action'));
        }
    } finally {
        $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
        $release->execute([$lockName]);
    }
    header('Location: /?view=smtp', true, 303);
    exit;
}
