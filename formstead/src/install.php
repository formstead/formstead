<?php
declare(strict_types=1);

namespace Formstead;

function install(string $language): void
{
    if (array_key_exists('language', $_POST) && supportedLanguage(post('language')) === null) {
        throw new \InvalidArgumentException(translate($language, 'error.language'));
    }
    if (in_array(false, environmentChecks(), true)) {
        throw new \InvalidArgumentException(translate($language, 'error.install_checks'));
    }
    $email = strtolower(trim(post('email')));
    $password = post('password');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
        throw new \InvalidArgumentException(translate($language, 'error.install_email'));
    }
    validatedNewPassword($password, post('password_repeat'), $language);
    $host = trim(post('db_host'));
    $port = filter_var(post('db_port'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
    $name = trim(post('db_name'));
    $user = trim(post('db_user'));
    if (!preg_match('/\A[a-zA-Z0-9._-]{1,253}\z/', $host)
        || !$port || !preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/', $name)
        || $user === '' || strlen($user) > 128) {
        throw new \InvalidArgumentException(translate($language, 'error.install_database'));
    }

    $lock = fopen(STORAGE . '/install.lock', 'c');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new \InvalidArgumentException(translate($language, 'error.install_busy'));
    }
    try {
        if (configuration() !== null) {
            throw new \InvalidArgumentException(translate($language, 'error.install_complete'));
        }
        $identityFile = STORAGE . '/installation-id';
        if (!is_file($identityFile)) {
            atomicWrite($identityFile, bin2hex(random_bytes(32)));
        }
        $installationId = trim(file_get_contents($identityFile));
        $configuration = [
            'config_version' => 1,
            'language' => $language,
            'installation_id' => $installationId,
            'database' => [
                'host' => $host, 'port' => $port, 'name' => $name,
                'user' => $user, 'password' => post('db_password'),
            ],
        ];
        $pdo = database($configuration);
        $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
        $supported = str_contains($version, 'MariaDB')
            ? preg_match('/\A(\d+\.\d+\.\d+)/', $version, $matches) && version_compare($matches[1], '11.4.0', '>=')
            : preg_match('/\A8\.(?:0|4)\.\d+(?:[.-]|\z)/', $version) === 1;
        if (!$supported) {
            throw new \InvalidArgumentException(translate($language, 'error.install_database_version'));
        }

        // Claim the schema before DDL. A database-side lock also covers two
        // independent ZIP extractions accidentally pointed at the same database.
        $databaseLock = 'formstead-install-' . substr(hash('sha256', $name), 0, 40);
        $statement = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $statement->execute([$databaseLock]);
        if ((int) $statement->fetchColumn() !== 1) {
            throw new \InvalidArgumentException(translate($language, 'error.install_database_busy'));
        }
        try {
            if (post('install_mode') === 'recover') {
                $state = $pdo->query('SELECT installation_id, schema_version, completed_at FROM fs_installation WHERE id = 1')->fetch();
                if (!$state || $state['completed_at'] === null
                    || !preg_match('/\A[a-f0-9]{64}\z/', $state['installation_id'])
                    || (int) $state['schema_version'] !== SCHEMA_VERSION) {
                    throw new \InvalidArgumentException(translate($language, 'error.install_reconnect'));
                }
                $configuration['installation_id'] = $state['installation_id'];
                // Verify the existing account, including its database-backed rate limit.
                login($pdo, $configuration);
                requireCurrentSchema($pdo, $configuration);
                atomicWrite($identityFile, $state['installation_id']);
                writeConfiguration($configuration);
                return;
            }
            prepareSchema($pdo, $installationId, $language);
            $pdo->beginTransaction();
            try {
                $statement = $pdo->query('SELECT * FROM fs_installation WHERE id = 1 FOR UPDATE');
                $installation = $statement->fetch();
                if ($installation['completed_at'] === null) {
                    if ((int) $pdo->query('SELECT COUNT(*) FROM fs_admins')->fetchColumn() !== 0) {
                        throw new \InvalidArgumentException(translate($language, 'error.install_existing_account'));
                    }
                    $statement = $pdo->prepare('INSERT INTO fs_admins (email, password_hash) VALUES (?, ?)');
                    $statement->execute([$email, password_hash($password, PASSWORD_BCRYPT)]);
                    $pdo->exec('UPDATE fs_installation SET completed_at = UTC_TIMESTAMP() WHERE id = 1');
                } else {
                    // A crash between COMMIT and the config rename must be retryable
                    // without resetting the account that was already created.
                    $admin = $pdo->query('SELECT email, password_hash FROM fs_admins WHERE id = 1')->fetch();
                    if (!$admin || $admin['email'] !== $email || !password_verify($password, $admin['password_hash'])) {
                        throw new \InvalidArgumentException(translate($language, 'error.install_resume'));
                    }
                }
                $pdo->commit();
            } catch (\Throwable $error) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $error;
            }
            writeConfiguration($configuration);
        } finally {
            $statement = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $statement->execute([$databaseLock]);
        }
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function prepareSchema(\PDO $pdo, string $installationId, string $language): void
{
    $existing = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()")->fetchAll(\PDO::FETCH_COLUMN);
    if (in_array('fs_installation', $existing, true)) {
        $owner = $pdo->query('SELECT installation_id FROM fs_installation WHERE id = 1')->fetchColumn();
        if ($owner !== false && !hash_equals($installationId, (string) $owner)) {
            throw new \InvalidArgumentException(translate($language, 'error.install_other_owner'));
        }
        if ($owner === false && count($existing) > 1) {
            throw new \InvalidArgumentException(translate($language, 'error.install_nonempty_database'));
        }
    } elseif ($existing !== []) {
        throw new \InvalidArgumentException(translate($language, 'error.install_nonempty_database'));
    }
    // DDL commits implicitly. Create and claim the marker first so
    // interrupted DDL can be resumed by this installation only.
    $pdo->exec('CREATE TABLE IF NOT EXISTS fs_installation (
        id TINYINT UNSIGNED PRIMARY KEY,
        installation_id CHAR(64) NOT NULL,
        schema_version INT UNSIGNED NOT NULL,
        completed_at DATETIME NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $statement = $pdo->prepare('INSERT IGNORE INTO fs_installation (id, installation_id, schema_version) VALUES (1, ?, 1)');
    $statement->execute([$installationId]);
    $pdo->exec('CREATE TABLE IF NOT EXISTS fs_admins (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(254) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL,
        recovery_code_hash BINARY(32) NULL DEFAULT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $pdo->exec('CREATE TABLE IF NOT EXISTS fs_login_limits (
        ip_hash CHAR(64) PRIMARY KEY,
        attempts INT UNSIGNED NOT NULL,
        window_started BIGINT UNSIGNED NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    foreach (applicationTables() as $name => $table) {
        createSchemaTable($pdo, $name, $table);
        verifySchemaTable($pdo, $name, $table);
    }
}
