<?php
declare(strict_types=1);

namespace Formstead;

const VERSION = '0.1.0';
const SCHEMA_VERSION = 1;
const ROOT = __DIR__ . '/..';
const STORAGE = ROOT . '/storage';

date_default_timezone_set('UTC');
ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);
umask(0077);

function escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function atomicWrite(string $path, string $contents): void
{
    $temporary = tempnam(dirname($path), '.write-');
    if ($temporary === false) {
        throw new \RuntimeException('Nie można utworzyć pliku tymczasowego.');
    }
    try {
        if (!chmod($temporary, 0600)
            || file_put_contents($temporary, $contents) !== strlen($contents)
            || !rename($temporary, $path)) {
            throw new \RuntimeException('Nie można bezpiecznie zapisać pliku.');
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }
}

function installationInMaintenance(): bool
{
    $marker = STORAGE . '/update-state.json';
    clearstatcache(true, $marker);
    return is_file($marker);
}

function configuration(): ?array
{
    $path = STORAGE . '/config.php';
    if (!is_file($path)) {
        return null;
    }
    $configuration = require $path;
    if (!is_array($configuration)
        || ($configuration['config_version'] ?? null) !== 1
        || !is_string($configuration['installation_id'] ?? null)
        || !preg_match('/\A[a-f0-9]{64}\z/', $configuration['installation_id'])
        || !is_array($configuration['database'] ?? null)) {
        throw new \RuntimeException('Nieobsługiwana konfiguracja.');
    }
    return $configuration;
}

function writeConfiguration(array $configuration): void
{
    $path = STORAGE . '/config.php';
    atomicWrite($path, "<?php\nreturn " . var_export($configuration, true) . ";\n");
    if (function_exists('opcache_invalidate')) {
        opcache_invalidate($path, true);
    }
}

require_once __DIR__ . '/language.php';
require_once __DIR__ . '/schema.php';

function database(array $configuration): \PDO
{
    $database = $configuration['database'];
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
        $database['host'],
        $database['port'],
        $database['name'],
    );
    $pdo = new \PDO($dsn, $database['user'], $database['password'], [
        \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_EMULATE_PREPARES => false,
        \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        \PDO::ATTR_TIMEOUT => 5,
    ]);
    $pdo->exec("SET time_zone = '+00:00'");
    return $pdo;
}

function reportFailure(\Throwable $error): string
{
    $reference = bin2hex(random_bytes(6));
    // Exception messages can contain database credentials or submitted values.
    error_log('Formstead failure ' . $reference . ' (' . get_class($error) . ')');
    return $reference;
}

function secureConnection(): bool
{
    // Forwarded headers are intentionally not trusted without a proxy policy.
    return !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
}

function localConnection(): bool
{
    return PHP_SAPI === 'cli-server'
        && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
}

function environmentChecks(): array
{
    // A lost empty runtime directory can be recreated by the PHP account.
    foreach ([STORAGE, STORAGE . '/sessions'] as $directory) {
        if (!file_exists($directory)) {
            @mkdir($directory, 0700);
        }
    }
    return [
        'check.php' => PHP_VERSION_ID >= 80500,
        'check.pdo_mysql' => extension_loaded('pdo_mysql'),
        'check.session' => extension_loaded('session'),
        'check.openssl' => extension_loaded('openssl'),
        'check.mbstring' => extension_loaded('mbstring'),
        'check.zip' => extension_loaded('zip'),
        'check.connection' => secureConnection() || localConnection(),
        'check.storage' => is_writable(STORAGE),
        'check.session_storage' => is_writable(STORAGE . '/sessions'),
        'check.private_directory' => privateDirectory(),
    ];
}

function privateDirectory(): bool
{
    $public = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    $private = realpath(ROOT);
    return $public !== false && $private !== false
        && $private !== $public
        && !str_starts_with($private . '/', rtrim($public, '/') . '/');
}

function startSession(): void
{
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', '1800');
    session_save_path(STORAGE . '/sessions');
    session_name('formstead_session');
    session_cache_limiter('');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => secureConnection(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    if (!session_start()) {
        throw new \RuntimeException('Nie można uruchomić sesji.');
    }
    if (isset($_SESSION['last_seen']) && time() - $_SESSION['last_seen'] > 1800) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['last_seen'] = time();
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function post(string $key): string
{
    $value = $_POST[$key] ?? '';
    return is_string($value) ? $value : '';
}

function validatedNewPassword(string $password, string $repeat, string $language): void
{
    // Bcrypt uses at most 72 bytes.
    if (strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
        throw new \InvalidArgumentException(translate($language, 'error.password_length'));
    }
    if (!hash_equals($password, $repeat)) {
        throw new \InvalidArgumentException(translate($language, 'error.password_mismatch'));
    }
}

function redirect(): never
{
    header('Location: /', true, 303);
    exit;
}
