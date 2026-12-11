<?php
declare(strict_types=1);

namespace Formstead;

const SMTP_TEST_FILE = STORAGE . '/smtp-test.json';

function smtpTestState(): array
{
    $contents = @file_get_contents(SMTP_TEST_FILE);
    $test = $contents === false ? null : json_decode($contents, true, 8);
    if (!is_array($test) || !is_string($test['id'] ?? null) || !preg_match('/\A[a-f0-9]{32}\z/', $test['id'])
        || !is_string($test['settings'] ?? null) || !is_string($test['updated_at'] ?? null)
        || !in_array($test['status'] ?? null, ['pending', 'sending', 'sent', 'failed'], true)) {
        return [];
    }
    return $test;
}

function smtpTestFingerprint(array $settings, array $configuration): string
{
    ksort($settings);
    return hash_hmac('sha256', serialize($settings), $configuration['installation_id']);
}

function smtpTestForSettings(?array $settings, array $configuration): array
{
    $test = smtpTestState();
    return $settings !== null && smtpTestMatches($test, $settings, $configuration) ? $test : [];
}

function smtpTestMatches(array $test, array $settings, array $configuration): bool
{
    return isset($test['settings']) && hash_equals($test['settings'], smtpTestFingerprint($settings, $configuration));
}

function smtpTestWaiting(array $test): bool
{
    return in_array($test['status'] ?? null, ['pending', 'sending'], true);
}

function writeSmtpTest(array $test, string $status, ?string $error = null): void
{
    $test['status'] = $status;
    $test['error'] = $error;
    $test['updated_at'] = gmdate('Y-m-d H:i:s');
    atomicWrite(SMTP_TEST_FILE, json_encode($test, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n");
}

function requestSmtpTest(?array $settings, array $configuration): void
{
    $language = installationLanguage($configuration);
    if ($settings === null) {
        throw new \InvalidArgumentException(translate($language, 'error.smtp_save_first'));
    }
    if (smtpTestWaiting(smtpTestForSettings($settings, $configuration))) {
        http_response_code(409);
        throw new \InvalidArgumentException(translate($language, 'error.smtp_test_waiting'));
    }
    writeSmtpTest([
        'id' => bin2hex(random_bytes(16)),
        'settings' => smtpTestFingerprint($settings, $configuration),
    ], 'pending');
}
