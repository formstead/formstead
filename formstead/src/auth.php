<?php
declare(strict_types=1);

namespace Formstead;

function limitAuthentication(\PDO $pdo, array $configuration, string $message, string $prefix = ''): void
{
    $ipHash = hash_hmac('sha256', $prefix . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), $configuration['installation_id']);
    $now = time();
    $statement = $pdo->prepare('INSERT INTO fs_login_limits (ip_hash, attempts, window_started) VALUES (?, 1, ?)
        ON DUPLICATE KEY UPDATE
        attempts = IF(window_started < ?, 1, attempts + 1),
        window_started = IF(window_started < ?, VALUES(window_started), window_started)');
    $statement->execute([$ipHash, $now, $now - 900, $now - 900]);
    $statement = $pdo->prepare('SELECT attempts FROM fs_login_limits WHERE ip_hash = ?');
    $statement->execute([$ipHash]);
    if ((int) $statement->fetchColumn() > 10) {
        http_response_code(429);
        header('Retry-After: 900');
        throw new \InvalidArgumentException($message);
    }
    $pdo->prepare('DELETE FROM fs_login_limits WHERE window_started < ?')->execute([$now - 900]);
}

function authenticatedAdmin(\PDO $pdo): ?array
{
    if (!isset($_SESSION['admin_id'])) {
        return null;
    }
    $statement = $pdo->prepare('SELECT id, email, password_hash FROM fs_admins WHERE id = ?');
    $statement->execute([$_SESSION['admin_id']]);
    $admin = $statement->fetch();
    $credential = $_SESSION['admin_credential'] ?? null;
    if ($admin && is_string($credential) && hash_equals(hash('sha256', $admin['password_hash']), $credential)) {
        return $admin;
    }
    unset($_SESSION['admin_id'], $_SESSION['admin_credential']);
    return null;
}

function login(\PDO $pdo, array $configuration): void
{
    $language = installationLanguage($configuration);
    limitAuthentication($pdo, $configuration, translate($language, 'error.login_limit'));
    $statement = $pdo->prepare('SELECT id, password_hash FROM fs_admins WHERE email = ?');
    $statement->execute([strtolower(trim(post('email')))]);
    $admin = $statement->fetch();
    // A fixed dummy hash keeps unknown-account checks on the password path.
    $hash = $admin['password_hash'] ?? '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
    $password = post('password');
    if (strlen($password) > 72 || str_contains($password, "\0") || !password_verify($password, $hash) || !$admin) {
        throw new \InvalidArgumentException(translate($language, 'error.login_invalid'));
    }
    session_regenerate_id(true);
    $_SESSION = [
        'admin_id' => (int) $admin['id'],
        'admin_credential' => hash('sha256', $admin['password_hash']),
        'last_seen' => time(),
        'csrf' => bin2hex(random_bytes(32)),
    ];
}
