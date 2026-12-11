<?php
declare(strict_types=1);

use function Formstead\escape;
?>
<?php if (isset($_SESSION['smtp_saved'])): ?>
    <p class="notice" role="status"><?= $t($_SESSION['smtp_saved']) ?></p>
    <?php unset($_SESSION['smtp_saved']); ?>
<?php endif ?>
<p><?= $t('smtp.intro') ?></p>
<form method="post" action="/?view=smtp">
    <input type="hidden" name="csrf" value="<?= escape($_SESSION['csrf']) ?>">
    <fieldset>
        <legend><?= $t('smtp.connection') ?></legend>
        <label for="smtp-host"><?= $t('smtp.host') ?></label>
        <input id="smtp-host" name="host" required maxlength="253" value="<?= escape($smtpDraft['host']) ?>" placeholder="smtp.example.com" autocomplete="off">
        <label for="smtp-port"><?= $t('smtp.port') ?></label>
        <input id="smtp-port" name="port" type="number" min="1" max="65535" required value="<?= escape((string) $smtpDraft['port']) ?>">
        <label for="smtp-security"><?= $t('smtp.encryption') ?></label>
        <select id="smtp-security" name="security">
            <option value="starttls"<?= $smtpDraft['security'] === 'starttls' ? ' selected' : '' ?>>STARTTLS</option>
            <option value="smtps"<?= $smtpDraft['security'] === 'smtps' ? ' selected' : '' ?>><?= $t('smtp.tls') ?></option>
            <?php if (Formstead\localConnection()): ?>
                <option value="none"<?= $smtpDraft['security'] === 'none' ? ' selected' : '' ?>><?= $t('smtp.local_no_tls') ?></option>
            <?php endif ?>
        </select>
        <label for="smtp-username"><?= $t('smtp.username') ?></label>
        <input id="smtp-username" name="username" value="<?= escape($smtpDraft['username']) ?>" autocomplete="off">
        <label for="smtp-password"><?= $t('smtp.password') ?></label>
        <input id="smtp-password" name="password" type="password" autocomplete="new-password" aria-describedby="smtp-password-help">
        <p id="smtp-password-help" class="hint"><?= $t('smtp.password_hint') ?></p>
        <label for="smtp-from"><?= $t('smtp.sender') ?></label>
        <input id="smtp-from" name="from" type="email" required maxlength="254" value="<?= escape($smtpDraft['from']) ?>">
        <label for="smtp-to"><?= $t('smtp.recipient') ?></label>
        <input id="smtp-to" name="to" type="email" required maxlength="254" value="<?= escape($smtpDraft['to']) ?>">
        <p class="hint"><?= $t('smtp.recipient_hint') ?></p>
        <button type="submit" name="action" value="save_smtp"><?= $t('smtp.save') ?></button>
    </fieldset>
</form>
<?php if ($smtpConfigured): ?>
    <section aria-labelledby="smtp-test-title">
        <h2 id="smtp-test-title"><?= $t('smtp.test') ?></h2>
        <p><?= $t('smtp.test_hint') ?></p>
        <?php if (($smtpTest['status'] ?? '') === 'sent'): ?>
            <p class="notice" role="status"><?= $t('smtp.test_sent') ?></p>
        <?php elseif (($smtpTest['error'] ?? '') === 'result_unknown'): ?>
            <p class="notice error" role="alert"><?= $t('smtp.test_unknown') ?></p>
        <?php elseif (($smtpTest['status'] ?? '') === 'failed'): ?>
            <p class="notice error" role="alert"><?= $t('smtp.test_failed') ?> <?= escape(Formstead\notificationErrorMessage($smtpTest['error'] ?? null, $language)) ?></p>
        <?php elseif (Formstead\smtpTestWaiting($smtpTest)): ?>
            <p role="status"><?= $t('smtp.test_waiting') ?> <a href="/?view=smtp"><?= $t('smtp.test_check') ?></a>.</p>
        <?php endif ?>
        <?php if (isset($smtpTest['updated_at'])): ?>
            <p class="hint"><?= $t('smtp.test_updated', $smtpTest['updated_at']) ?></p>
        <?php endif ?>
        <?php if (!Formstead\smtpTestWaiting($smtpTest)): ?>
            <form method="post" action="/?view=smtp">
                <input type="hidden" name="csrf" value="<?= escape($_SESSION['csrf']) ?>">
                <button type="submit" class="secondary" name="action" value="request_smtp_test"><?= $t('smtp.test_send') ?></button>
            </form>
        <?php endif ?>
    </section>
<?php endif ?>
<section aria-labelledby="smtp-delivery-title">
    <h2 id="smtp-delivery-title"><?= $t('smtp.delivery') ?></h2>
    <p><?= $smtpEnabled ? $t('smtp.delivery_enabled') : $t('smtp.delivery_paused') ?></p>
    <?php if ($smtpConfigured || $smtpEnabled): ?>
        <form method="post" action="/?view=smtp">
            <input type="hidden" name="csrf" value="<?= escape($_SESSION['csrf']) ?>">
            <button type="submit" class="secondary" name="action" value="<?= $smtpEnabled ? 'pause_smtp' : 'enable_smtp' ?>">
                <?= $smtpEnabled ? $t('smtp.pause') : $t('smtp.enable') ?>
            </button>
        </form>
    <?php else: ?>
        <p class="hint"><?= $t('smtp.save_hint') ?></p>
    <?php endif ?>
</section>
