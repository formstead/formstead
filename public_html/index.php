<?php
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$isSubmission = is_string($path) && str_starts_with($path, '/f/');
$updating = is_file(dirname(__DIR__) . '/formstead/storage/update-state.json');

if ($updating || PHP_VERSION_ID < 80500) {
    $language = 'en';
    $configFile = dirname(__DIR__) . '/formstead/storage/config.php';
    try {
        // The private configuration remains available while the application is replaced.
        $config = is_readable($configFile) ? @require $configFile : null;
        $language = ($config['language'] ?? null) === 'pl' ? 'pl' : 'en';
    } catch (Throwable) {
        // The recovery link must also work after configuration loss or damage.
    }
    http_response_code(503);
    if ($isSubmission) {
        header('Content-Type: application/json; charset=UTF-8');
        header('Content-Language: ' . $language);
        header('Cache-Control: no-store');
        header('Vary: Origin');
        if ($updating) {
            header('Retry-After: 60');
        }
        exit(json_encode([
            'ok' => false,
            'code' => 'unavailable',
            'message' => $language === 'pl' ? 'Formularz jest chwilowo niedostępny.' : 'The form is temporarily unavailable.',
        ], JSON_UNESCAPED_UNICODE));
    }
    header('Content-Type: text/html; charset=UTF-8');
    header('Content-Language: ' . $language);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; style-src 'self'; frame-ancestors 'none'; base-uri 'none'");
    if ($updating) {
        header('Retry-After: 60');
        $title = $language === 'pl' ? 'Trwa aktualizacja' : 'Update in progress';
        $message = $language === 'pl'
            ? 'Trwa aktualizacja Formstead. <a href="/update.php">Otwórz aktualizator</a>.'
            : 'Formstead is being updated. <a href="/update.php">Open the updater</a>.';
    } else {
        $title = $language === 'pl' ? 'Wymagania PHP' : 'PHP requirements';
        $message = $language === 'pl'
            ? 'Formstead wymaga PHP 8.5 lub nowszego. Zmień wersję PHP w panelu hostingu.'
            : 'Formstead requires PHP 8.5 or later. Change the PHP version in your hosting control panel.';
    }
    exit(<<<HTML
        <!doctype html>
        <html lang="$language">
        <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <meta name="robots" content="noindex, nofollow">
            <title>$title · Formstead</title>
            <link rel="stylesheet" href="/assets/app.css">
        </head>
        <body class="app-theme entry">
            <header class="panel-header">
                <a href="/" class="brand"><span class="panel-mark" aria-hidden="true">F</span>Formstead</a>
            </header>
            <main class="entry-compact">
                <h1>$title</h1>
                <p>$message</p>
            </main>
        </body>
        </html>
        HTML);
}

require dirname(__DIR__) . '/formstead/src/bootstrap.php';
if ($isSubmission) {
    require \Formstead\ROOT . '/src/forms.php';
    require \Formstead\ROOT . '/src/submissions.php';
    \Formstead\serveSubmission(substr($path, 3));
}

require \Formstead\ROOT . '/src/install.php';
require \Formstead\ROOT . '/src/auth.php';
require \Formstead\ROOT . '/src/forms.php';

use function Formstead\escape;
use function Formstead\post;
use function Formstead\translate;

header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

if (!in_array($path, ['/', '/index.php'], true)) {
    http_response_code(404);
    exit('Page not found.');
}

$error = null;
$configuration = null;
$admin = null;
$checks = Formstead\environmentChecks();
$ready = !in_array(false, $checks, true);
$fatal = false;
$view = is_string($_GET['view'] ?? null) ? $_GET['view'] : 'status';
$inbox = $view === 'inbox';
$formTab = match ($_GET['tab'] ?? '') {
    'fields' => 'fields',
    'settings' => 'settings',
    default => '',
};
$formId = 0;
$importPreview = false;
$importRequested = false;
$record = null;
$forms = [];
$sidebarForms = [];
$workspaceForm = null;
$page = max(1, min(1000000, (int) (is_scalar($_GET['page'] ?? 1) ? ($_GET['page'] ?? 1) : 1)));
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$showLanguagePicker = !is_file(Formstead\STORAGE . '/config.php');
$installerLanguage = $isPost && post('action') === 'install'
    ? Formstead\supportedLanguage($_POST['language'] ?? null)
    : Formstead\supportedLanguage($_GET['language'] ?? null);
$language = $showLanguagePicker ? ($installerLanguage ?? Formstead\DEFAULT_LANGUAGE) : Formstead\DEFAULT_LANGUAGE;
$suggestPolish = $showLanguagePicker && !$isPost && $installerLanguage === null
    && Formstead\browserLanguage($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '') === 'pl';
$schemaError = false;

try {
    if (!$ready) {
        http_response_code(503);
    } else {
        Formstead\startSession();
        $configuration = Formstead\configuration();
        if ($configuration !== null) {
            $showLanguagePicker = false;
            $language = Formstead\installationLanguage($configuration);
        }
        $pdo = $configuration === null ? null : Formstead\database($configuration);
        if ($pdo !== null) {
            Formstead\requireCurrentSchema($pdo, $configuration);
        }
        if ($pdo !== null) {
            $admin = Formstead\authenticatedAdmin($pdo);
        }
        if ($admin !== null) {
            $sidebarForms = $pdo->query('SELECT id, name FROM fs_forms ORDER BY id DESC LIMIT 25')->fetchAll();
        }
        if (!in_array($view, ['status', 'recover'], true) && $admin === null) {
            http_response_code(403);
            throw new InvalidArgumentException(translate($language, 'error.sign_in_required'));
        }
        if ($admin !== null && $view === 'edit') {
            $formId = filter_var($_GET['id'] ?? '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($formId === false) {
                http_response_code(404);
                throw new InvalidArgumentException(translate($language, 'error.form_id'));
            }
            if ($formId > 0) {
                $record = Formstead\formRecord($pdo, $formId, $language);
                $workspaceForm = $record;
                $draft = Formstead\formDraft($record);
            } else {
                $draft = Formstead\defaultForm($language);
            }
        }
        if ($isPost) {
            if (strlen($_SERVER['CONTENT_LENGTH'] ?? '') > 8 || (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 65536) {
                http_response_code(413);
                throw new InvalidArgumentException(translate($language, 'error.request_size'));
            }
            if (!hash_equals($_SESSION['csrf'], post('csrf'))) {
                http_response_code(403);
                throw new InvalidArgumentException(translate($language, 'error.csrf'));
            }
        }
        if ($isPost && $view === 'status' && post('action') === 'save_language') {
            if ($admin === null) {
                http_response_code(403);
                throw new InvalidArgumentException(translate($language, 'error.sign_in_required'));
            }
            $selection = Formstead\supportedLanguage($_POST['language'] ?? null);
            if ($selection === null) {
                throw new InvalidArgumentException(translate($language, 'error.language'));
            }
            Formstead\saveInstallationLanguage($pdo, $configuration, $selection);
            Formstead\redirect();
        } elseif ($view === 'recover' && $pdo !== null) {
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                if (post('action') !== 'recover_password') {
                    throw new InvalidArgumentException(translate($language, 'error.recovery_action'));
                }
                require Formstead\ROOT . '/src/recovery.php';
                $recoveryCode = Formstead\recoverPassword($pdo, $configuration, post('recovery_code'),
                    post('password'), post('password_repeat'));
                $_SESSION = [];
                session_regenerate_id(true);
                $admin = null;
            }
        } elseif ($view === 'account') {
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                if (post('action') !== 'generate_recovery_code') {
                    throw new InvalidArgumentException(translate($language, 'error.account_action'));
                }
                require Formstead\ROOT . '/src/recovery.php';
                $recoveryCode = Formstead\generateRecoveryCode($pdo, $configuration, $admin, post('password'));
                $_SESSION['csrf'] = bin2hex(random_bytes(32));
            }
        } elseif ($inbox) {
            require Formstead\ROOT . '/src/inbox.php';
            if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('action') === 'export_csv') {
                require Formstead\ROOT . '/src/inbox-export.php';
                Formstead\exportInbox($pdo, post('form'), post('from'), post('to'), $language);
            }
            $inboxData = Formstead\inboxPage($pdo, $page, $language);
            $filterId = $inboxData['formId'];
            if ($filterId > 0) {
                $statement = $pdo->prepare('SELECT id, name, active, revision FROM fs_forms WHERE id = ?');
                $statement->execute([$filterId]);
                $workspaceForm = $statement->fetch() ?: null;
            }
        } elseif ($view === 'retention') {
            require Formstead\ROOT . '/src/retention.php';
            $retentionSettings = Formstead\retentionSettings();
            $retentionDays = (string) $retentionSettings['days'];
            $retentionReport = Formstead\retentionReport();
            $retentionSaved = $_SESSION['retention_saved'] ?? null;
            unset($_SESSION['retention_saved']);
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $action = post('action');
                $days = null;
                if (in_array($action, ['save_retention', 'preview_retention'], true)) {
                    $retentionDays = post('days');
                    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
                    $days = Formstead\parseRetentionDays($retentionDays, $now, $language);
                }
                if ($action === 'preview_retention') {
                    unset($_SESSION['retention_activation']);
                    $retentionPreview = Formstead\retentionPreview($pdo, $days, $now);
                    if (!$retentionSettings['enabled'] && $days === $retentionSettings['days']) {
                        $retentionToken = bin2hex(random_bytes(32));
                        $_SESSION['retention_activation'] = [
                            'days' => $days, 'revision' => $retentionSettings['revision'], 'token' => $retentionToken,
                        ];
                    }
                } else {
                    $_SESSION['retention_saved'] = Formstead\changeRetentionSettings($pdo, $configuration, $action, $days);
                    header('Location: /?view=retention', true, 303);
                    exit;
                }
            }
        } elseif ($view === 'smtp') {
            require Formstead\ROOT . '/src/smtp-settings.php';
            $smtpSettings = Formstead\notificationSmtpSettings();
            $smtpConfigured = $smtpSettings !== null;
            $smtpDraft = Formstead\smtpSettingsDraft($smtpSettings, $admin['email']);
            $smtpTest = Formstead\smtpTestForSettings($smtpSettings, $configuration);
            unset($smtpSettings);
            $smtpEnabled = Formstead\notificationsEnabled();
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                Formstead\submitSmtpSettings($pdo, $configuration, $smtpDraft);
            }
        } elseif ($isPost && $admin !== null && $view === 'edit'
            && in_array(post('action'), ['form_import_preview', 'form_export'], true)) {
            require Formstead\ROOT . '/src/form-definition.php';
            if (post('action') === 'form_export' && $record !== null) {
                Formstead\exportFormDefinition($record);
            }
            if (post('action') !== 'form_import_preview' || $formId !== 0) {
                throw new InvalidArgumentException(translate($language, 'error.form_action'));
            }
            $importRequested = true;
            $draft = Formstead\definitionDraft(Formstead\definitionInput($language), $language);
            $importPreview = true;
        } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
            if ($admin !== null && $view === 'edit') {
                $importPreview = $formId === 0 && post('import_preview') === '1';
                $draft = Formstead\formInput($language, $record === null ? '' : $formTab, $draft);
                $draft['notification_recipient'] ??= $record['notification_recipient'] ?? '';
                $action = post('action');
                if ($action === 'form_save') {
                    $savedId = Formstead\saveForm($pdo, $formId, $draft, $language);
                    $_SESSION['form_saved'] = true;
                    $tabQuery = $record !== null && $formTab !== '' ? '&tab=' . $formTab : '';
                    header('Location: /?view=edit&id=' . $savedId . $tabQuery, true, 303);
                    exit;
                }
                if ($record !== null && $formTab === 'settings') {
                    throw new InvalidArgumentException(translate($language, 'error.form_action'));
                }
                if ($action === 'form_add') {
                    if (count($draft['fields']) >= 20) {
                        throw new InvalidArgumentException(translate($language, 'error.form_add'));
                    }
                    $draft['fields'][] = ['name' => '', 'label' => '', 'type' => 'text', 'required' => '', 'max_length' => '200'];
                } elseif (preg_match('/\Aform_remove_(\d{1,2})\z/', $action, $match)) {
                    if (count($draft['fields']) < 2 || !isset($draft['fields'][(int) $match[1]])) {
                        throw new InvalidArgumentException(translate($language, 'error.form_remove'));
                    }
                    array_splice($draft['fields'], (int) $match[1], 1);
                } else {
                    throw new InvalidArgumentException(translate($language, 'error.form_action'));
                }
            } else {
                if ($configuration === null && post('action') === 'install') {
                    Formstead\install($language);
                    $_SESSION = [];
                    session_regenerate_id(true);
                    Formstead\redirect();
                }
                if ($configuration !== null && post('action') === 'login') {
                    Formstead\login($pdo, $configuration);
                    Formstead\redirect();
                }
                if ($configuration !== null && post('action') === 'logout') {
                    $_SESSION = [];
                    session_regenerate_id(true);
                    Formstead\redirect();
                }
                http_response_code(409);
                throw new InvalidArgumentException(translate($language, 'error.operation_unavailable'));
            }
        }
        if ($admin !== null && $view === 'forms') {
            $statement = $pdo->prepare('SELECT id, name, active, revision FROM fs_forms ORDER BY id DESC LIMIT 26 OFFSET ?');
            $statement->bindValue(1, ($page - 1) * 25, PDO::PARAM_INT);
            $statement->execute();
            $forms = $statement->fetchAll();
        } elseif ($admin !== null && $view === 'status') {
            require_once Formstead\ROOT . '/src/notifications.php';
            $notificationOverview = Formstead\notificationOverview($pdo);
        }
    }
} catch (Formstead\SchemaException $exception) {
    http_response_code(503);
    $fatal = true;
    $schemaError = true;
    $error = $exception->getMessage();
} catch (InvalidArgumentException $exception) {
    if (http_response_code() === 404) {
        $fatal = true;
    }
    if (http_response_code() === 200) {
        http_response_code(422);
    }
    $error = $exception->getMessage();
} catch (Throwable $exception) {
    http_response_code(503);
    $fatal = true;
    $reference = Formstead\reportFailure($exception);
    $error = translate($language, 'error.failure', $reference);
}

$t = static fn(string $key, string|int ...$values): string => escape(translate($language, $key, ...$values));
require Formstead\ROOT . '/views/page.php';
