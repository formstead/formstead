<?php
declare(strict_types=1);

namespace Formstead;

function changeRecoveryAccount(\PDO $pdo, array $configuration, string $query, array $parameters): bool
{
    $language = installationLanguage($configuration);
    $lock = installationLockName($configuration);
    if (!acquireInstallationLock($pdo, $lock)) {
        http_response_code(409);
        throw new \InvalidArgumentException(translate($language, 'error.installation_busy'));
    }
    try {
        if (installationInMaintenance()) {
            http_response_code(503);
            throw new \InvalidArgumentException(translate($language, 'error.installation_unavailable'));
        }
        $statement = $pdo->prepare($query);
        $statement->execute($parameters);
        return $statement->rowCount() === 1;
    } finally {
        releaseInstallationLock($pdo, $lock);
    }
}

function generateRecoveryCode(\PDO $pdo, array $configuration, array $admin, string $password): string
{
    $language = installationLanguage($configuration);
    limitAuthentication($pdo, $configuration, translate($language, 'error.confirm_limit'), 'recovery-setup:');
    if (strlen($password) > 72 || str_contains($password, "\0") || !password_verify($password, $admin['password_hash'])) {
        throw new \InvalidArgumentException(translate($language, 'error.confirm_invalid'));
    }
    $code = strtoupper(bin2hex(random_bytes(16)));
    if (!changeRecoveryAccount($pdo, $configuration,
        'UPDATE fs_admins SET recovery_code_hash = ? WHERE id = ? AND BINARY password_hash = ?',
        [hash('sha256', $code, true), $admin['id'], $admin['password_hash']])) {
        http_response_code(409);
        throw new \InvalidArgumentException(translate($language, 'error.account_changed'));
    }
    return implode('-', str_split($code, 4));
}

function recoverPassword(\PDO $pdo, array $configuration, string $input, string $password, string $repeat): string
{
    $language = installationLanguage($configuration);
    limitAuthentication($pdo, $configuration, translate($language, 'error.recovery_limit'), 'recovery-reset:');
    validatedNewPassword($password, $repeat, $language);
    $code = strtoupper(str_replace(['-', ' ', "\t", "\r", "\n"], '', $input));
    $invalid = translate($language, 'error.recovery_invalid');
    if (!preg_match('/\A[0-9A-F]{32}\z/', $code)) {
        throw new \InvalidArgumentException($invalid);
    }
    $digest = hash('sha256', $code, true);
    $statement = $pdo->prepare('SELECT id FROM fs_admins WHERE recovery_code_hash = ? LIMIT 1');
    $statement->execute([$digest]);
    $adminId = $statement->fetchColumn();
    if ($adminId === false) {
        throw new \InvalidArgumentException($invalid);
    }

    $replacement = strtoupper(bin2hex(random_bytes(16)));
    $passwordHash = password_hash($password, PASSWORD_BCRYPT);
    // Recheck the digest when writing so only one request can consume the code.
    if (!changeRecoveryAccount($pdo, $configuration,
        'UPDATE fs_admins SET password_hash = ?, recovery_code_hash = ? WHERE id = ? AND recovery_code_hash = ?',
        [$passwordHash, hash('sha256', $replacement, true), $adminId, $digest])) {
        throw new \InvalidArgumentException($invalid);
    }
    return implode('-', str_split($replacement, 4));
}
