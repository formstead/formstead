<?php
declare(strict_types=1);

use function Formstead\escape;
?>
<?php if (isset($recoveryCode)): ?>
    <?php if ($view === 'recover'): ?>
        <p class="notice" role="status"><?= $t('account.password_changed') ?></p>
    <?php endif ?>
    <h2><?= $t('account.new_code') ?></h2>
    <pre><code id="recovery-code"><?= escape($recoveryCode) ?></code></pre>
    <p><?= $t('account.store_code') ?></p>
    <p><a href="/"><?= $view === 'recover' ? $t('account.go_to_sign_in') : $t('account.back_to_panel') ?></a></p>
<?php elseif ($view === 'account'): ?>
    <p><?= $t('account.code_intro') ?></p>
    <form method="post" action="/?view=account">
        <input type="hidden" name="csrf" value="<?= escape($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="generate_recovery_code">
        <label for="current-password"><?= $t('account.current_password') ?></label>
        <input id="current-password" name="password" type="password" required maxlength="72" autocomplete="current-password">
        <button type="submit"><?= $t('account.generate_code') ?></button>
    </form>
<?php else: ?>
    <form method="post" action="/?view=recover">
        <input type="hidden" name="csrf" value="<?= escape($_SESSION['csrf']) ?>">
        <input type="hidden" name="action" value="recover_password">
        <label for="recovery-code-input"><?= $t('account.recovery_code') ?></label>
        <input id="recovery-code-input" name="recovery_code" type="text" required maxlength="64" autocomplete="off" autocapitalize="characters" spellcheck="false">
        <label for="new-password"><?= $t('account.new_password') ?></label>
        <input id="new-password" name="password" type="password" required minlength="12" maxlength="72" autocomplete="new-password" aria-describedby="password-help">
        <p class="hint" id="password-help"><?= $t('account.password_hint') ?></p>
        <label for="password-repeat"><?= $t('account.repeat_new_password') ?></label>
        <input id="password-repeat" name="password_repeat" type="password" required minlength="12" maxlength="72" autocomplete="new-password">
        <button type="submit"><?= $t('account.change_password') ?></button>
    </form>
    <p><a href="/"><?= $t('account.back_to_sign_in') ?></a></p>
<?php endif ?>
