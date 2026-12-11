<?php
declare(strict_types=1);

namespace Formstead;

const DEFAULT_LANGUAGE = 'en';
const LANGUAGES = ['en' => 'English', 'pl' => 'Polski'];

function supportedLanguage(mixed $language): ?string
{
    return is_string($language) && isset(LANGUAGES[$language]) ? $language : null;
}

function installationLanguage(?array $configuration): string
{
    return supportedLanguage($configuration['language'] ?? null) ?? DEFAULT_LANGUAGE;
}

function browserLanguage(string $header): ?string
{
    $preferred = null;
    $highestWeight = 0.0;
    foreach (explode(',', $header) as $range) {
        if (!preg_match('/\A([a-z]{2,8})(?:-[a-z0-9]{1,8})*(?:\s*;\s*q=(0(?:\.[0-9]{0,3})?|1(?:\.0{0,3})?))?\z/i', trim($range), $parts)) {
            continue;
        }
        $language = supportedLanguage(strtolower($parts[1]));
        $weight = isset($parts[2]) ? (float) $parts[2] : 1.0;
        if ($language !== null && $weight > $highestWeight) {
            $preferred = $language;
            $highestWeight = $weight;
        }
    }
    return $preferred;
}

function translate(string $language, string $key, string|int ...$values): string
{
    static $messages = [];
    $messages['en'] ??= require __DIR__ . '/messages-en.php';
    if ($language === 'pl') {
        $messages['pl'] ??= require __DIR__ . '/messages-pl.php';
    }
    $message = $messages[$language][$key] ?? $messages['en'][$key] ?? $key;
    return $values === [] ? $message : sprintf($message, ...$values);
}

function saveInstallationLanguage(\PDO $pdo, array $configuration, string $language): void
{
    $lock = installationLockName($configuration);
    if (!acquireInstallationLock($pdo, $lock)) {
        http_response_code(409);
        throw new \InvalidArgumentException(translate(installationLanguage($configuration), 'error.installation_busy'));
    }
    try {
        $current = configuration();
        if (installationInMaintenance() || $current === null || $current['installation_id'] !== $configuration['installation_id']) {
            http_response_code(503);
            throw new \InvalidArgumentException(translate(installationLanguage($configuration), 'error.installation_unavailable'));
        }
        if (authenticatedAdmin($pdo) === null) {
            http_response_code(403);
            throw new \InvalidArgumentException(translate(installationLanguage($current), 'error.sign_in_required'));
        }
        $current['language'] = $language;
        writeConfiguration($current);
    } finally {
        releaseInstallationLock($pdo, $lock);
    }
}
