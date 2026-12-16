<?php
declare(strict_types=1);

use function Formstead\escape;
use function Formstead\post;

$titleKey = 'page.checks';
if ($ready) {
    $titleKey = $configuration === null ? 'page.install' : 'page.login';
    if ($configuration !== null && $view === 'recover') {
        $titleKey = 'page.recover';
    }
}
if ($admin !== null) {
    $titleKey = match ($view) {
        'forms' => 'page.forms',
        'edit' => $formId > 0 ? 'page.form_edit' : 'page.form_new',
        'inbox' => isset($inboxData['submission']) ? 'page.submission' : 'page.inbox',
        'retention' => 'page.retention',
        'smtp' => 'page.smtp',
        'account' => 'page.account',
        'recover' => 'page.recover',
        default => 'page.status',
    };
}
$panel = $admin !== null && !$fatal;
$compactEntry = !$panel && $configuration !== null && !$fatal;
$formSection = $view === 'inbox' ? 'submissions' : ($formTab ?: ($isPost ? '' : 'integration'));
$workspace = $panel && $workspaceForm !== null;
?>
<!doctype html>
<html lang="<?= $language ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?= $workspace ? escape($workspaceForm['name']) : $t($titleKey) ?> · Formstead</title>
    <link rel="stylesheet" href="/assets/app.css?v=<?= escape(Formstead\VERSION) ?>">
</head>
<body class="app-theme <?= $panel ? 'panel' : 'entry' ?>">
<header class="panel-header">
    <a href="<?= $panel ? '/?view=forms' : '/' ?>" class="brand"><span class="panel-mark" aria-hidden="true">F</span>Formstead</a>
    <?php if ($panel): ?>
        <nav aria-label="<?= $t('page.panel') ?>">
            <a href="/?view=forms"<?= $view === 'forms' || $view === 'edit' ? ' aria-current="' . ($view === 'forms' ? 'page' : 'true') . '"' : '' ?>><?= $t('page.forms') ?></a>
            <a href="/?view=inbox"<?= $view === 'inbox' ? ' aria-current="' . ($workspace ? 'true' : 'page') . '"' : '' ?>><?= $t('page.inbox') ?></a>
            <a href="/"<?= in_array($view, ['status', 'smtp', 'account', 'retention'], true) ? ' aria-current="' . ($view === 'status' ? 'page' : 'true') . '"' : '' ?>><?= $t('page.installation_status') ?></a>
        </nav>
    <?php else: ?>
        <small><?= $t('page.package') ?> <?= escape(Formstead\VERSION) ?></small>
    <?php endif ?>
</header>
<?php if ($panel): ?>
    <div class="panel-layout">
        <aside class="panel-sidebar">
            <div class="sidebar-heading">
                <strong><?= $t('page.forms') ?></strong>
                <a class="panel-button" href="/?view=edit"<?= $view === 'edit' && $record === null ? ' aria-current="page"' : '' ?>><span aria-hidden="true">+</span> <?= $t('forms.create') ?></a>
            </div>
            <?php if ($workspace && !in_array((int) $workspaceForm['id'], array_map('intval', array_column($sidebarForms, 'id')), true)): ?>
                <?php $sidebarForms[] = $workspaceForm; ?>
            <?php endif ?>
            <?php if ($sidebarForms !== []): ?>
                <nav class="sidebar-forms" aria-label="<?= $t('page.forms') ?>">
                    <?php foreach ($sidebarForms as $sidebarForm): ?>
                        <a href="/?view=edit&amp;id=<?= (int) $sidebarForm['id'] ?>"<?= $workspace && (int) $workspaceForm['id'] === (int) $sidebarForm['id'] ? ' aria-current="true"' : '' ?>><?= escape($sidebarForm['name']) ?></a>
                    <?php endforeach ?>
                </nav>
            <?php endif ?>
        </aside>
<?php endif ?>
<main<?= $compactEntry ? ' class="entry-compact"' : '' ?>>
    <?php if ($workspace): ?>
        <?php require __DIR__ . '/form-navigation.php' ?>
    <?php else: ?>
        <h1><?= $t($titleKey) ?></h1>
    <?php endif ?>
    <?php if ($panel && in_array($view, ['status', 'smtp', 'retention', 'account'], true)): ?>
        <nav class="panel-tabs" aria-label="<?= $t('page.installation_status') ?>">
            <a href="/"<?= $view === 'status' ? ' aria-current="page"' : '' ?>><?= $t('page.installation_status') ?></a>
            <a href="/?view=smtp"<?= $view === 'smtp' ? ' aria-current="page"' : '' ?>><?= $t('page.smtp') ?></a>
            <a href="/?view=retention"<?= $view === 'retention' ? ' aria-current="page"' : '' ?>><?= $t('page.retention') ?></a>
            <a href="/?view=account"<?= $view === 'account' ? ' aria-current="page"' : '' ?>><?= $t('page.account') ?></a>
            <a href="/update.php"><?= $t('page.update') ?></a>
        </nav>
    <?php endif ?>
    <?php if ($error !== null): ?>
        <p class="notice error" role="alert"<?= $schemaError ? ' lang="pl"' : '' ?>><?= escape($error) ?></p>
    <?php endif ?>
    <?php if ($showLanguagePicker && !$fatal): ?>
        <nav class="entry-languages" aria-label="<?= $t('language.label') ?>">
            <?php foreach (Formstead\LANGUAGES as $code => $name): ?>
                <a href="/?language=<?= $code ?>" lang="<?= $code ?>"<?= $code === $language ? ' aria-current="page"' : '' ?>><?= escape($name) ?></a>
            <?php endforeach ?>
        </nav>
        <?php if ($suggestPolish): ?>
            <p class="hint"><?= $t('language.suggest_polish') ?></p>
        <?php endif ?>
    <?php endif ?>
    <?php if (!$ready): ?>
        <p><?= $t('install.fix_hosting') ?></p>
        <?php require __DIR__ . '/checks.php' ?>
    <?php elseif ($fatal): ?>
        <p><a href="/"><?= $t('page.back') ?></a></p>
    <?php elseif ($configuration === null): ?>
        <p><?= $t('install.intro') ?></p>
        <details><summary><?= $t('install.checks_passed') ?></summary><?php require __DIR__ . '/checks.php' ?></details>
        <form method="post" action="/">
            <input type="hidden" name="csrf" value="<?= escape($_SESSION['csrf']) ?>">
            <input type="hidden" name="action" value="install">
            <input type="hidden" name="language" value="<?= $language ?>">
            <label for="install-mode"><?= $t('install.mode') ?></label>
            <select id="install-mode" name="install_mode">
                <option value="new" <?= post('install_mode') !== 'recover' ? 'selected' : '' ?>><?= $t('install.new') ?></option>
                <option value="recover" <?= post('install_mode') === 'recover' ? 'selected' : '' ?>><?= $t('install.reconnect') ?></option>
            </select>
            <p class="hint"><?= $t('install.reconnect_hint') ?></p>
            <fieldset>
                <legend><?= $t('install.connection') ?></legend>
                <p class="hint"><?= $t('install.connection_hint') ?></p>
                <div class="database-address">
                    <div>
                        <label for="db-host"><?= $t('install.host') ?></label>
                        <input id="db-host" name="db_host" required maxlength="253" value="<?= escape(post('db_host') ?: 'localhost') ?>" autocomplete="off">
                    </div>
                    <div>
                        <label for="db-port"><?= $t('install.port') ?></label>
                        <input id="db-port" name="db_port" type="number" min="1" max="65535" required value="<?= escape(post('db_port') ?: '3306') ?>">
                    </div>
                </div>
                <label for="db-name"><?= $t('install.database') ?></label>
                <input id="db-name" name="db_name" required maxlength="64" value="<?= escape(post('db_name')) ?>" autocomplete="off">
                <label for="db-user"><?= $t('install.user') ?></label>
                <input id="db-user" name="db_user" required maxlength="128" value="<?= escape(post('db_user')) ?>" autocomplete="off">
                <label for="db-password"><?= $t('install.database_password') ?></label>
                <input id="db-password" name="db_password" type="password" required autocomplete="off">
            </fieldset>
            <fieldset>
                <legend><?= $t('page.account') ?></legend>
                <label for="email"><?= $t('install.email') ?></label>
                <input id="email" name="email" type="email" required maxlength="254" value="<?= escape(post('email')) ?>" autocomplete="username">
                <label for="password"><?= $t('account.password') ?></label>
                <input id="password" name="password" type="password" required minlength="12" maxlength="72" autocomplete="new-password" aria-describedby="password-help">
                <p class="hint" id="password-help"><?= $t('account.password_hint') ?></p>
                <label for="password-repeat"><?= $t('account.repeat_password') ?></label>
                <input id="password-repeat" name="password_repeat" type="password" required minlength="12" maxlength="72" autocomplete="new-password">
            </fieldset>
            <button type="submit"><?= $t('page.install') ?></button>
            <p class="hint"><?= $t('install.schema', Formstead\SCHEMA_VERSION) ?></p>
        </form>
    <?php elseif ($view === 'recover'): ?>
        <?php require __DIR__ . '/recovery.php' ?>
    <?php elseif ($admin === null): ?>
        <p><?= $t('account.login_intro') ?></p>
        <form method="post" action="/">
            <input type="hidden" name="csrf" value="<?= escape($_SESSION['csrf']) ?>">
            <input type="hidden" name="action" value="login">
            <label for="email"><?= $t('account.email') ?></label>
            <input id="email" name="email" type="email" required maxlength="254" autocomplete="username" value="<?= escape(post('email')) ?>">
            <label for="password"><?= $t('account.password') ?></label>
            <input id="password" name="password" type="password" required maxlength="72" autocomplete="current-password">
            <button type="submit"><?= $t('page.login') ?></button>
        </form>
        <p><a href="/?view=recover"><?= $t('page.recover') ?></a></p>
    <?php elseif ($view === 'account'): ?>
        <?php require __DIR__ . '/recovery.php' ?>
    <?php elseif ($view === 'forms' || $view === 'edit'): ?>
        <?php require __DIR__ . '/forms.php' ?>
    <?php elseif ($view === 'inbox'): ?>
        <?php if (isset($inboxData)): ?>
            <?php require __DIR__ . '/inbox.php' ?>
        <?php else: ?>
            <p><a href="/?view=inbox"><?= $t('page.back_to_inbox') ?></a></p>
        <?php endif ?>
    <?php elseif ($view === 'smtp'): ?>
        <?php if (isset($smtpDraft)): ?>
            <?php require __DIR__ . '/smtp.php' ?>
        <?php endif ?>
    <?php elseif ($view === 'retention'): ?>
        <?php if (isset($retentionDays)): ?>
            <?php require __DIR__ . '/retention.php' ?>
        <?php endif ?>
    <?php else: ?>
        <p><?= $t('status.signed_in_as') ?> <strong><?= escape($admin['email']) ?></strong>.</p>
        <p><a href="/?view=account"><?= $t('account.recovery_link') ?></a></p>
        <form method="post" action="/">
            <input type="hidden" name="csrf" value="<?= escape($_SESSION['csrf']) ?>">
            <input type="hidden" name="action" value="save_language">
            <label for="installation-language"><?= $t('language.label') ?></label>
            <select id="installation-language" name="language">
                <?php foreach (Formstead\LANGUAGES as $code => $name): ?>
                    <option value="<?= $code ?>" lang="<?= $code ?>"<?= $code === $language ? ' selected' : '' ?>><?= escape($name) ?></option>
                <?php endforeach ?>
            </select>
            <button type="submit" class="secondary"><?= $t('language.save') ?></button>
        </form>
        <p class="notice"><?= $t('status.installer_locked') ?></p>
        <dl>
            <dt><?= $t('status.web_php') ?></dt><dd><?= escape(PHP_VERSION) ?></dd>
            <dt><?= $t('status.database') ?></dt><dd><?= escape((string) $pdo->query('SELECT VERSION()')->fetchColumn()) ?></dd>
            <dt><?= $t('status.schema') ?></dt><dd><?= Formstead\SCHEMA_VERSION ?></dd>
        </dl>
        <h2><?= $t('status.cron') ?></h2>
        <p><?= $t('status.cron_setup') ?></p>
        <?php
        $cronScript = (realpath(Formstead\ROOT) ?: Formstead\ROOT) . '/bin/formstead';
        ?>
        <pre><code><?= escape('php ' . escapeshellarg($cronScript) . ' --run-cron') ?></code></pre>
        <?php
        $cronFile = Formstead\STORAGE . '/cron-status.json';
        $cron = is_readable($cronFile) ? json_decode(file_get_contents($cronFile), true) : null;
        ?>
        <?php if (is_array($cron)): ?>
            <p><?= $t('status.cron_last_check') ?> <strong><?= escape($cron['checked_at'] ?? '') ?> UTC</strong>. PHP <?= escape($cron['php'] ?? '') ?>.</p>
        <?php else: ?>
            <p><?= $t('status.cron_waiting') ?></p>
        <?php endif ?>
        <?php if (isset($notificationOverview)):
            $notificationCron = $notificationOverview['cron'];
        ?>
            <h2><?= $t('status.notifications') ?></h2>
            <dl>
                <dt><?= $t('status.delivery') ?></dt><dd><?= $notificationOverview['enabled'] ? $t('status.enabled') : $t('status.paused') ?></dd>
                <dt><?= $t('status.pending_delivery') ?></dt><dd><?= $notificationOverview['waiting'] ?></dd>
                <dt><?= $t('status.failed_delivery') ?></dt><dd><?= $notificationOverview['failed'] ?></dd>
                <dt><?= $t('status.last_delivery') ?></dt>
                <dd><?= isset($notificationCron['last_success_at']) ? escape($notificationCron['last_success_at']) . ' UTC' : $t('status.first_delivery') ?></dd>
            </dl>
            <?php if (($notificationCron['notification_run'] ?? '') === 'configuration_error'): ?>
                <p class="notice error"><a href="/?view=smtp"><?= $t('status.smtp_problem') ?></a></p>
            <?php endif ?>
        <?php endif ?>
        <p class="hint"><?= $t('status.forms_hint') ?></p>
        <form method="post" action="/">
            <input type="hidden" name="csrf" value="<?= escape($_SESSION['csrf']) ?>">
            <input type="hidden" name="action" value="logout">
            <button type="submit" class="secondary"><?= $t('account.logout') ?></button>
        </form>
    <?php endif ?>
    <footer><?= $t('page.footer') ?><?php if ($panel): ?> · <?= escape(Formstead\VERSION) ?><?php endif ?></footer>
</main>
<?php if ($panel): ?></div><?php endif ?>
</body>
</html>
