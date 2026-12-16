<?php
declare(strict_types=1);

// This independent engine remains available while application files are replaced.
// ZIP updates must contain an identical copy of this engine.
namespace FormsteadUpdate;

const PROTOCOL = 1;
const BASE = __DIR__ . '/..';
const STORE = __DIR__ . '/storage';
const ORIGINAL_UPDATER_HASH = '93a3e32cd2f5dfb91559754f99ac7242d253cd465d3d4f333dfae8a78ec75b33';
const PHPMAILER_FILES = [
    'formstead/vendor/phpmailer/LICENSE',
    'formstead/vendor/phpmailer/src/Exception.php',
    'formstead/vendor/phpmailer/src/PHPMailer.php',
    'formstead/vendor/phpmailer/src/SMTP.php',
];

final class UpdateInputError extends \InvalidArgumentException
{
}

function updateText(string $language, string $key, string|int ...$values): string
{
    // Keep both languages in the engine so the updater can run independently of application files.
    static $messages = [
        'pair_mismatch' => [
            'Finish replacing both Formstead updater files.',
            'Dokończ wymianę obu plików aktualizatora Formstead.',
        ],
        'title' => [
            'Update',
            'Aktualizacja',
        ],
        'heading' => [
            'ZIP update',
            'Aktualizacja z ZIP-a',
        ],
        'email' => [
            'Administrator email',
            'E-mail administratora',
        ],
        'password' => [
            'Password',
            'Hasło',
        ],
        'sign_in' => [
            'Sign in',
            'Zaloguj się',
        ],
        'pending' => [
            'The update is waiting to be completed. The admin panel remains in maintenance mode.',
            'Aktualizacja oczekuje na dokończenie. Panel pozostaje w trybie serwisowym.',
        ],
        'resume' => [
            'Resume update',
            'Wznów aktualizację',
        ],
        'rollback' => [
            'Restore previous files',
            'Przywróć poprzednie pliki',
        ],
        'version' => [
            'Current version %s.',
            'Aktualna wersja %s.',
        ],
        'protocol' => [
            'Updater protocol %d.',
            'Protokół aktualizatora %d.',
        ],
        'unknown_version' => [
            'unknown',
            'nieznana',
        ],
        'archive_hint' => [
            'Choose a trusted Formstead update ZIP. The updater creates a private backup of the files and database and preserves the storage directory.',
            'Wybierz zaufany ZIP aktualizacji Formstead. Powstanie prywatna kopia plików i bazy. Katalog storage zostanie zachowany.',
        ],
        'manifest_hint' => [
            'The manifest checks that the package is complete and intact. Use packages from the project author. Backups in formstead/storage/updates also contain database data.',
            'Manifest sprawdza kompletność i integralność paczki. Wgrywaj paczki otrzymane od autora projektu. Kopie w formstead/storage/updates zawierają również dane z bazy.',
        ],
        'package' => [
            'Update ZIP (up to 16 MiB)',
            'Paczka aktualizacji ZIP (do 16 MiB)',
        ],
        'upload' => [
            'Upload and update',
            'Wgraj i zaktualizuj',
        ],
        'back' => [
            'Back to the admin panel or installer',
            'Wróć do panelu lub instalatora',
        ],
        'restored' => [
            'Previous files restored.',
            'Przywrócono poprzednie pliki.',
        ],
        'completed' => [
            'Update completed. You can return to the admin panel.',
            'Aktualizacja zakończona. Możesz wrócić do panelu.',
        ],
        'error.path' => [
            'The package contains a path that is not allowed.',
            'Paczka zawiera niedozwoloną ścieżkę.',
        ],
        'error.symlink' => [
            'The update requires regular files and directories.',
            'Aktualizacja wymaga zwykłych plików i katalogów.',
        ],
        'error.incompatible_state' => [
            'Restore the previous pair of updater files and finish the update already in progress.',
            'Przywróć poprzednią parę plików aktualizatora i dokończ rozpoczętą aktualizację.',
        ],
        'error.zip_extension' => [
            'Enable the ZIP extension for web PHP.',
            'Włącz rozszerzenie ZIP dla PHP WWW.',
        ],
        'error.zip_read' => [
            'The ZIP file could not be read.',
            'Nie można odczytać ZIP-a.',
        ],
        'error.manifest_missing' => [
            'The update manifest is missing or invalid.',
            'Brak poprawnego manifestu aktualizacji.',
        ],
        'error.manifest_required' => [
            'Use a Formstead update package with a manifest.',
            'Użyj paczki aktualizacji Formstead z manifestem.',
        ],
        'error.manifest_unsupported' => [
            'Unsupported update manifest.',
            'Nieobsługiwany manifest aktualizacji.',
        ],
        'error.package_incomplete' => [
            'The package is incomplete.',
            'Paczka jest niekompletna.',
        ],
        'error.schema_unsupported' => [
            'The package does not support the current database schema.',
            'Paczka nie obsługuje aktualnego schematu bazy.',
        ],
        'error.unsafe_entries' => [
            'The ZIP contains unsafe or oversized files.',
            'ZIP zawiera niebezpieczne lub zbyt duże pliki.',
        ],
        'error.checksum' => [
            'A file checksum does not match the manifest.',
            'Suma kontrolna pliku nie zgadza się z manifestem.',
        ],
        'error.permissions' => [
            'PHP needs permission to create and replace files in the application code directories.',
            'PHP musi mieć prawo tworzenia i zastępowania plików w katalogach kodu aplikacji.',
        ],
        'error.updater_version' => [
            'The package requires a different version of the updater.',
            'Paczka wymaga innej wersji mechanizmu aktualizacji.',
        ],
        'error.rollback_schema' => [
            'The database schema has changed. Restore the matching files and database from a private backup to roll back.',
            'Schemat bazy się zmienił. Odtwórz zgodne pliki i bazę z prywatnej kopii, aby cofnąć aktualizację.',
        ],
        'error.https' => [
            'Open the updater over HTTPS.',
            'Otwórz aktualizator przez HTTPS.',
        ],
        'error.connect_database' => [
            'Connect the database in the installer on the home page first.',
            'Najpierw podłącz bazę w instalatorze na stronie głównej.',
        ],
        'error.installation_mismatch' => [
            'The configuration does not match this installation\'s database.',
            'Konfiguracja nie odpowiada bazie tej instalacji.',
        ],
        'error.csrf' => [
            'Reload the page and try again.',
            'Odśwież stronę i spróbuj ponownie.',
        ],
        'error.login_rate' => [
            'Too many attempts. Try again in 15 minutes.',
            'Zbyt wiele prób. Spróbuj za 15 minut.',
        ],
        'error.credentials' => [
            'Incorrect email or password.',
            'Niepoprawny e-mail lub hasło.',
        ],
        'error.sign_in' => [
            'Sign in as an administrator.',
            'Zaloguj się jako administrator.',
        ],
        'error.busy' => [
            'Another update or migration is running. Try again later.',
            'Inna aktualizacja lub migracja trwa. Spróbuj później.',
        ],
        'error.session_expired' => [
            'The session expired. Sign in again.',
            'Sesja wygasła. Zaloguj się ponownie.',
        ],
        'error.upload' => [
            'Choose an update ZIP up to 16 MiB and check the PHP upload limits.',
            'Wybierz ZIP aktualizacji do 16 MiB. Sprawdź też limity wysyłki PHP.',
        ],
        'error.action' => [
            'Invalid update action.',
            'Niepoprawna operacja aktualizacji.',
        ],
        'error.failure' => [
            'The operation failed. Check disk space, permissions and PHP extensions. Reference %s. You can resume an update that is already in progress.',
            'Operacja nie powiodła się. Sprawdź miejsce, uprawnienia i rozszerzenia PHP. Numer zdarzenia %s. Jeśli aktualizacja już trwa, możesz ją wznowić.',
        ],
    ];
    $message = $messages[$key][$language === 'pl' ? 1 : 0];
    return $values === [] ? $message : sprintf($message, ...$values);
}

umask(0077);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

if (!defined('FORMSTEAD_UPDATE_PROTOCOL') || \FORMSTEAD_UPDATE_PROTOCOL !== PROTOCOL) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    header('Content-Language: en, pl');
    exit(updateText('en', 'pair_mismatch') . "\n" . updateText('pl', 'pair_mismatch'));
}

function esc(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function input(string $key): string { return is_string($_POST[$key] ?? null) ? $_POST[$key] : ''; }

function sessionAdministrator(\PDO $pdo): ?int
{
    if (!isset($_SESSION['admin_id']) || !is_string($_SESSION['admin_credential'] ?? null)) {
        return null;
    }
    $statement = $pdo->prepare('SELECT password_hash FROM fs_admins WHERE id = ?');
    $statement->execute([$_SESSION['admin_id']]);
    $hash = $statement->fetchColumn();
    return is_string($hash) && hash_equals(hash('sha256', $hash), $_SESSION['admin_credential'])
        ? (int) $_SESSION['admin_id'] : null;
}

function writeFile(string $path, string $data, int $mode = 0600): void
{
    $temp = tempnam(dirname($path), '.update-');
    if ($temp === false) { throw new \RuntimeException('Brak miejsca na plik tymczasowy.'); }
    try {
        if (file_put_contents($temp, $data) !== strlen($data) || !chmod($temp, $mode) || !rename($temp, $path)) {
            throw new \RuntimeException('Nie udało się zapisać pliku.');
        }
    } finally {
        if (is_file($temp)) { unlink($temp); }
    }
}

function allowedPath(string $name): bool
{
    if (str_contains($name, '..')) { return false; }
    return in_array($name, ['LICENSE', 'THIRD-PARTY.md', 'INSTALL.md', 'UPGRADE.md', 'formstead/.htaccess', 'formstead/updater.php', 'public_html/.htaccess', 'public_html/index.php', 'public_html/update.php'], true)
        || in_array($name, PHPMAILER_FILES, true)
        || preg_match('~\Aformstead/(src|views)/[a-z0-9_-]+\.php\z~', $name) === 1
        || preg_match('~\Aformstead/bin/[a-z0-9_-]+\z~', $name) === 1
        || preg_match('~\Apublic_html/assets/[a-z0-9_-]+\.(css|js|svg|png|woff2)\z~', $name) === 1;
}

function target(string $name): string
{
    if (!allowedPath($name)) { throw new UpdateInputError('error.path'); }
    $current = realpath(BASE);
    foreach (explode('/', $name) as $part) {
        $current .= '/' . $part;
        if (is_link($current)) { throw new UpdateInputError('error.symlink'); }
    }
    return $current;
}

function folder(string $directory, int $mode = 0700): void
{
    if (!is_dir($directory) && !mkdir($directory, $mode, true)) { throw new \RuntimeException('Nie można utworzyć katalogu.'); }
}

function state(): ?array
{
    $file = STORE . '/update-state.json';
    clearstatcache(true, $file);
    if (!is_file($file)) {
        return null;
    }
    $record = file_get_contents($file);
    $job = json_decode($record, true, 64, JSON_THROW_ON_ERROR);
    $id = $job['job'] ?? null;
    if (($job['engine'] ?? null) !== PROTOCOL || !is_string($id) || !preg_match('/\A[0-9a-f]{24}\z/', $id)
        || !is_array($job['files'] ?? null) || $job['files'] === [] || !is_int($job['schema'] ?? null)) {
        http_response_code(503);
        throw new UpdateInputError('error.incompatible_state');
    }
    $journal = STORE . '/updates/' . $id . '/job.json';
    if (!is_file($journal) || file_get_contents($journal) !== $record) {
        throw new \RuntimeException('The update marker and job record differ.');
    }
    return $job;
}

function currentVersion(): string
{
    $bootstrap = @file_get_contents(__DIR__ . '/src/bootstrap.php');
    return $bootstrap !== false && preg_match("/const VERSION = '([^']+)'/", $bootstrap, $match) ? $match[1] : 'unknown';
}

function prepare(string $upload, \PDO $pdo): array
{
    if (!class_exists(\ZipArchive::class)) { throw new UpdateInputError('error.zip_extension'); }
    $zip = new \ZipArchive();
    if ($zip->open($upload) !== true) { throw new UpdateInputError('error.zip_read'); }
    try {
        $manifestEntry = $zip->statName('manifest.json');
        if (!$manifestEntry || $manifestEntry['size'] > 262144) { throw new UpdateInputError('error.manifest_missing'); }
        $manifestText = $zip->getFromName('manifest.json');
        if ($manifestText === false || strlen($manifestText) > 262144 || $zip->numFiles > 1024) {
            throw new UpdateInputError('error.manifest_required');
        }
        $manifest = json_decode($manifestText, true, 32, JSON_THROW_ON_ERROR);
        if (($manifest['format'] ?? null) !== 'formstead-release-v1' || ($manifest['engine'] ?? null) !== PROTOCOL
            || !is_string($manifest['version'] ?? null) || !preg_match('/\A[0-9a-z.-]{1,80}\z/', $manifest['version'])
            || !is_int($manifest['php'] ?? null) || $manifest['php'] > PHP_VERSION_ID
            || !is_array($manifest['files'] ?? null) || count($manifest['files']) < 5
            || $zip->numFiles !== count($manifest['files']) + 1) {
            throw new UpdateInputError('error.manifest_unsupported');
        }
        $requiredFiles = [
            'LICENSE', 'THIRD-PARTY.md',
            'public_html/index.php', 'formstead/src/bootstrap.php', 'formstead/src/schema.php',
            'formstead/updater.php', 'public_html/update.php', ...PHPMAILER_FILES,
        ];
        foreach ($requiredFiles as $required) {
            if (!isset($manifest['files'][$required])) { throw new UpdateInputError('error.package_incomplete'); }
        }
        $schema = (int) $pdo->query('SELECT schema_version FROM fs_installation WHERE id=1')->fetchColumn();
        if (!is_int($manifest['schema'] ?? null) || $manifest['schema'] < $schema) {
            throw new UpdateInputError('error.schema_unsupported');
        }
        $seen = [];
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->statIndex($i);
            $name = $entry['name'];
            $zip->getExternalAttributesIndex($i, $system, $attributes);
            $total += $entry['size'];
            if (isset($seen[$name]) || $entry['size'] > 8388608 || $total > 67108864
                || (($attributes >> 16) & 0170000) === 0120000
                || ($name !== 'manifest.json' && (!allowedPath($name) || !isset($manifest['files'][$name])))) {
                throw new UpdateInputError('error.unsafe_entries');
            }
            $seen[$name] = true;
        }
        // Validate every checksum before creating a maintenance marker or replacing files.
        foreach ($manifest['files'] as $name => $hash) {
            if (!is_string($name) || !allowedPath($name) || !is_string($hash) || !preg_match('/\A[a-f0-9]{64}\z/', $hash)
                || !isset($seen[$name]) || hash('sha256', $zip->getFromName($name)) !== $hash) {
                throw new UpdateInputError('error.checksum');
            }
            $path = target($name);
            $directory = dirname($path);
            while (!file_exists($directory)) {
                $directory = dirname($directory);
            }
            if (!is_dir($directory) || !is_writable($directory) || (file_exists($path) && !is_file($path))) {
                throw new UpdateInputError('error.permissions');
            }
        }
        foreach (['formstead/updater.php', 'public_html/update.php'] as $immutable) {
            if (hash_file('sha256', target($immutable)) !== $manifest['files'][$immutable]) {
                throw new UpdateInputError('error.updater_version');
            }
        }
        $job = bin2hex(random_bytes(12));
        $directory = STORE . '/updates/' . $job;
        folder($directory . '/stage');
        $files = [];
        $backupChecksums = [];
        foreach ($manifest['files'] as $name => $hash) {
            $path = target($name);
            folder(dirname($directory . '/stage/' . $name));
            writeFile($directory . '/stage/' . $name, $zip->getFromName($name));
            $files[$name] = ['hash' => $hash, 'existed' => is_file($path)];
            if ($files[$name]['existed']) {
                folder(dirname($directory . '/backup/' . $name));
                $contents = file_get_contents($path);
                writeFile($directory . '/backup/' . $name, $contents);
                $backupChecksums[$name] = hash('sha256', $contents);
            }
        }
        $state = ['job' => $job, 'engine' => PROTOCOL, 'version' => $manifest['version'], 'previous_version' => currentVersion(),
            'schema' => (int) $pdo->query('SELECT schema_version FROM fs_installation WHERE id = 1')->fetchColumn(), 'files' => $files];
        writeFile($directory . '/backup-checksums.json', json_encode($backupChecksums, JSON_THROW_ON_ERROR));
        writeFile($directory . '/job.json', json_encode($state, JSON_THROW_ON_ERROR));
        // Maintenance is durable before the snapshot and the first replacement.
        writeFile(STORE . '/update-state.json', json_encode($state, JSON_THROW_ON_ERROR));
        return $state;
    } finally { $zip->close(); }
}

function snapshot(\PDO $pdo, string $directory): void
{
    if (is_file($directory . '/database.sql')) { return; }
    $buffered = $pdo->getAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY);
    $handle = fopen($directory . '/database.sql.part', 'wb');
    if ($handle === false) { throw new \RuntimeException('Nie można utworzyć kopii bazy.'); }
    try {
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->beginTransaction();
        $write = static function (string $text) use ($handle): void {
            if (fwrite($handle, $text) !== strlen($text)) { throw new \RuntimeException('Zapis kopii bazy nie powiódł się.'); }
        };
        $write("SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
        $metadata = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME");
        $tables = $metadata->fetchAll(\PDO::FETCH_COLUMN);
        $metadata->closeCursor();
        $pdo->setAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, false);
        foreach ($tables as $table) {
            if (!preg_match('/\Afs_[a-z0-9_]+\z/', $table)) { continue; }
            $metadata = $pdo->query("SHOW CREATE TABLE `$table`");
            $ddl = $metadata->fetch(\PDO::FETCH_NUM)[1];
            $metadata->closeCursor();
            $write("DROP TABLE IF EXISTS `$table`;\n$ddl;\n");
            $rows = $pdo->query("SELECT * FROM `$table`");
            try {
                while ($row = $rows->fetch(\PDO::FETCH_ASSOC)) {
                    // UNHEX returns a binary string even when the destination column is numeric.
                    $values = array_map(static fn ($value) => $value === null ? 'NULL' : "UNHEX('" . bin2hex((string) $value) . "')", array_values($row));
                    $columns = '`' . implode('`,`', array_keys($row)) . '`';
                    $write("INSERT INTO `$table` ($columns) VALUES (" . implode(',', $values) . ");\n");
                }
            } finally {
                $rows->closeCursor();
            }
        }
        $write("SET FOREIGN_KEY_CHECKS=1;\n");
        $pdo->commit();
        fclose($handle);
        $handle = null;
        if (!rename($directory . '/database.sql.part', $directory . '/database.sql')) { throw new \RuntimeException('Nie można zakończyć kopii bazy.'); }
    } finally {
        if (is_resource($handle)) { fclose($handle); }
        $pdo->setAttribute(\Pdo\Mysql::ATTR_USE_BUFFERED_QUERY, $buffered);
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
    }
}

function apply(array $job, \PDO $pdo, array $config): void
{
    $directory = STORE . '/updates/' . $job['job'];
    snapshot($pdo, $directory);
    foreach ($job['files'] as $name => $file) {
        $contents = file_get_contents($directory . '/stage/' . $name);
        if (hash('sha256', $contents) !== $file['hash']) { throw new \RuntimeException('Uszkodzony plik roboczy.'); }
        if (in_array($name, ['formstead/updater.php', 'public_html/update.php'], true)) { continue; }
        $path = target($name);
        folder(dirname($path), 0755);
        writeFile($path, $contents, 0644);
        if (function_exists('opcache_invalidate')) { opcache_invalidate($path, true); }
    }
    require_once __DIR__ . '/src/bootstrap.php';
    // Release code owns any schema changes required by a future update.
    if (function_exists('Formstead\migrate')) {
        \Formstead\migrate($pdo, $config);
    }
    \Formstead\requireCurrentSchema($pdo, $config);
    writeFile($directory . '/completed.json', json_encode(['version' => $job['version'], 'completed_at' => gmdate('c')], JSON_THROW_ON_ERROR));
    if (!unlink(STORE . '/update-state.json')) { throw new \RuntimeException('Nie można wyłączyć trybu aktualizacji.'); }
}

function rollback(array $job, \PDO $pdo): void
{
    $schema = (int) $pdo->query('SELECT schema_version FROM fs_installation WHERE id=1')->fetchColumn();
    if ($schema !== $job['schema']) { throw new UpdateInputError('error.rollback_schema'); }
    $directory = STORE . '/updates/' . $job['job'];
    $ledger = $directory . '/backup-checksums.json';
    $backups = is_file($ledger) ? json_decode(file_get_contents($ledger), true, 64, JSON_THROW_ON_ERROR) : null;
    if (!is_array($backups)) {
        throw new \RuntimeException('The backup checksums are missing.');
    }
    $restoreOriginalUpdater = isset($job['files']['formstead/src/update-from-0-1-0.php'])
        && ($job['files']['formstead/updater.php']['hash'] ?? null) === ORIGINAL_UPDATER_HASH;
    if ($restoreOriginalUpdater && ($backups['formstead/updater.php'] ?? null) !== ORIGINAL_UPDATER_HASH) {
        throw new \RuntimeException('The original updater backup does not match the update job.');
    }
    // Check every backup before replacing any live file.
    foreach ($job['files'] as $name => $file) {
        target($name);
        if ($file['existed']) {
            $path = $directory . '/backup/' . $name;
            $checksum = $backups[$name] ?? null;
            if (!is_string($checksum) || !is_file($path) || hash_file('sha256', $path) !== $checksum) {
                throw new \RuntimeException('An update backup is missing or has changed.');
            }
        }
    }
    foreach ($job['files'] as $name => $file) {
        if (in_array($name, ['formstead/updater.php', 'public_html/update.php'], true)) { continue; }
        $path = target($name);
        if ($file['existed']) { restoreBackup($path, $directory . '/backup/' . $name, $backups[$name]); }
        elseif (is_file($path) && !unlink($path)) { throw new \RuntimeException('Nie można usunąć nowego pliku.'); }
        if (function_exists('opcache_invalidate')) { opcache_invalidate($path, true); }
    }
    if ($restoreOriginalUpdater) {
        $path = target('formstead/updater.php');
        restoreBackup($path, $directory . '/backup/formstead/updater.php', ORIGINAL_UPDATER_HASH);
        if (function_exists('opcache_invalidate')) { opcache_invalidate($path, true); }
    }
    if (!unlink(STORE . '/update-state.json')) { throw new \RuntimeException('Nie można wyłączyć trybu aktualizacji.'); }
}

function restoreBackup(string $path, string $backup, string $checksum): void
{
    $contents = file_get_contents($backup);
    if ($contents === false || hash('sha256', $contents) !== $checksum) {
        throw new \RuntimeException('An update backup changed during restoration.');
    }
    writeFile($path, $contents, 0644);
}

$error = null;
$message = null;
$admin = null;
$job = null;
$language = 'en';
try {
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $local = PHP_SAPI === 'cli-server' && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    if (!$secure && !$local) { throw new UpdateInputError('error.https'); }
    if (!is_file(STORE . '/config.php')) { throw new UpdateInputError('error.connect_database'); }
    $config = require STORE . '/config.php';
    $language = ($config['language'] ?? null) === 'pl' ? 'pl' : 'en';
    $db = $config['database'];
    $pdo = new \PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'], $db['port'], $db['name']), $db['user'], $db['password'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false]);
    $pdo->exec("SET time_zone='+00:00'");
    $installation = $pdo->query('SELECT installation_id, completed_at FROM fs_installation WHERE id=1')->fetch(\PDO::FETCH_ASSOC);
    if (!$installation || $installation['completed_at'] === null || !hash_equals($config['installation_id'], $installation['installation_id'])) { throw new UpdateInputError('error.installation_mismatch'); }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_name('formstead_session');
    session_cache_limiter('');
    session_save_path(STORE . '/sessions');
    session_set_cookie_params(['path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Strict']);
    if (!session_start()) { throw new \RuntimeException('Nie można otworzyć sesji.'); }
    if (time() - ($_SESSION['last_seen'] ?? time()) > 1800) { $_SESSION = []; session_regenerate_id(true); }
    $_SESSION['last_seen'] = time();
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    $job = state();
    $admin = sessionAdministrator($pdo);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hash_equals($_SESSION['csrf'], input('csrf'))) { http_response_code(403); throw new UpdateInputError('error.csrf'); }
        if (input('action') === 'login') {
            // Auth is a stable, independent entry point, including during maintenance.
            $ip = hash_hmac('sha256', $_SERVER['REMOTE_ADDR'] ?? '', $config['installation_id']);
            $now = time();
            $statement = $pdo->prepare('INSERT INTO fs_login_limits VALUES (?,1,?) ON DUPLICATE KEY UPDATE attempts=IF(window_started < ?,1,attempts+1), window_started=IF(window_started < ?,VALUES(window_started),window_started)');
            $statement->execute([$ip,$now,$now-900,$now-900]);
            $statement = $pdo->prepare('SELECT attempts FROM fs_login_limits WHERE ip_hash=?'); $statement->execute([$ip]);
            if ((int) $statement->fetchColumn() > 10) { http_response_code(429); throw new UpdateInputError('error.login_rate'); }
            $statement = $pdo->prepare('SELECT id,password_hash FROM fs_admins WHERE email=?'); $statement->execute([strtolower(trim(input('email')))]);
            $account = $statement->fetch(\PDO::FETCH_ASSOC);
            $password = input('password');
            if (!$account || strlen($password) > 72 || str_contains($password, "\0") || !password_verify($password, $account['password_hash'])) { throw new UpdateInputError('error.credentials'); }
            session_regenerate_id(true);
            $_SESSION = ['admin_id' => (int) $account['id'], 'admin_credential' => hash('sha256', $account['password_hash']),
                'last_seen' => $now, 'csrf' => bin2hex(random_bytes(32))];
            header('Location: /update.php', true, 303); exit;
        }
        if (!$admin) { http_response_code(403); throw new UpdateInputError('error.sign_in'); }
        $statement = $pdo->prepare('SELECT GET_LOCK(?,0)');
        $lockName = 'formstead-install-' . substr(hash('sha256', $db['name']), 0, 40);
        $statement->execute([$lockName]);
        if ((int) $statement->fetchColumn() !== 1) { throw new UpdateInputError('error.busy'); }
        try {
            if (sessionAdministrator($pdo) === null) {
                $admin = null;
                http_response_code(403);
                throw new UpdateInputError('error.session_expired');
            }
            $job = state();
            if (input('action') === 'upload' && $job === null) {
                $upload = $_FILES['package'] ?? [];
                if (($upload['error'] ?? null) !== UPLOAD_ERR_OK || ($upload['size'] ?? 0) > 16777216 || !is_uploaded_file($upload['tmp_name'] ?? '')) {
                    throw new UpdateInputError('error.upload');
                }
                $job = prepare($upload['tmp_name'], $pdo);
            } elseif (input('action') === 'rollback' && $job !== null) {
                rollback($job, $pdo); $job = null; $message = 'restored';
            } elseif (input('action') !== 'resume' || $job === null) { throw new UpdateInputError('error.action'); }
            if ($job !== null) {
                apply($job, $pdo, $config); $job = null; $message = 'completed';
            }
        } finally {
            $statement = $pdo->prepare('SELECT RELEASE_LOCK(?)'); $statement->execute([$lockName]);
        }
    }
} catch (UpdateInputError $exception) {
    if (http_response_code() === 200) { http_response_code(422); }
    $error = updateText($language, $exception->getMessage());
} catch (\Throwable $exception) {
    http_response_code(503);
    $reference = bin2hex(random_bytes(6));
    error_log('Formstead updater ' . $reference . ' (' . get_class($exception) . ')');
    $error = updateText($language, 'error.failure', $reference);
}
header('Content-Language: ' . $language);
$t = static fn(string $key, string|int ...$values): string => esc(updateText($language, $key, ...$values));
?>
<!doctype html>
<html lang="<?= $language ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title><?= $t('title') ?> · Formstead</title>
    <link rel="stylesheet" href="/assets/app.css">
</head>
<body>
<main>
    <header><a href="/" class="brand">Formstead</a></header>
    <h1><?= $t('heading') ?></h1>
    <?php if ($error): ?><p role="alert" class="notice error"><?= esc($error) ?></p><?php endif ?>
    <?php if ($message): ?><p role="status" class="notice"><?= $t($message) ?></p><?php endif ?>
    <?php if (isset($_SESSION['csrf'])): ?>
        <form method="post" enctype="multipart/form-data" action="/update.php">
            <input type="hidden" name="csrf" value="<?= esc($_SESSION['csrf']) ?>">
            <?php if (!$admin): ?>
                <label for="email"><?= $t('email') ?></label>
                <input id="email" name="email" type="email" required autocomplete="username">
                <label for="password"><?= $t('password') ?></label>
                <input id="password" name="password" type="password" required autocomplete="current-password">
                <button name="action" value="login"><?= $t('sign_in') ?></button>
            <?php elseif ($job): ?>
                <p><?= $t('pending') ?></p>
                <button name="action" value="resume"><?= $t('resume') ?></button>
                <button name="action" value="rollback" class="secondary"><?= $t('rollback') ?></button>
            <?php else: ?>
                <?php $version = currentVersion(); ?>
                <p><?= $t('version', $version === 'unknown' ? updateText($language, 'unknown_version') : $version) ?> <?= $t('protocol', PROTOCOL) ?></p>
                <p><?= $t('archive_hint') ?></p>
                <p class="hint"><?= $t('manifest_hint') ?></p>
                <label for="package"><?= $t('package') ?></label>
                <input id="package" name="package" type="file" accept=".zip" required>
                <button name="action" value="upload"><?= $t('upload') ?></button>
            <?php endif ?>
        </form>
    <?php endif ?>
    <p><a href="/"><?= $t('back') ?></a></p>
</main>
</body>
</html>
