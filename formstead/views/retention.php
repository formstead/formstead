<?php
use function Formstead\escape;
?>
<p><a href="/?view=inbox"><?= $t('page.back_to_inbox') ?></a></p>
<p class="notice"><?= $retentionSettings['enabled'] ? $t('retention.enabled') : $t('retention.paused') ?></p>
<?php if (is_string($retentionSaved) && $error === null): ?>
    <p role="status"><?= $t($retentionSaved) ?></p>
<?php endif ?>
<?php if ($retentionSettings['enabled']): ?>
    <form method="post" action="/?view=retention">
        <input type="hidden" name="csrf" value="<?= escape($_SESSION['csrf']) ?>">
        <button class="secondary" type="submit" name="action" value="pause_retention"><?= $t('retention.pause') ?></button>
    </form>
<?php endif ?>
<form method="post" action="/?view=retention" class="inbox-filter">
    <input type="hidden" name="csrf" value="<?= escape($_SESSION['csrf']) ?>">
    <label for="retention-days"><?= $t('retention.days') ?></label>
    <input id="retention-days" name="days" type="number" min="1" step="1" required
           value="<?= escape($retentionDays) ?>" aria-describedby="retention-scope">
    <p class="hint" id="retention-scope"><?= $t('retention.scope') ?></p>
    <?php if ($retentionSettings['enabled']): ?>
        <p class="hint"><?= $t('retention.change_pauses') ?></p>
    <?php endif ?>
    <button type="submit" name="action" value="preview_retention"><?= $t('retention.preview') ?></button>
    <button class="secondary" type="submit" name="action" value="save_retention"><?= $t('retention.save') ?></button>
</form>
<?php if (isset($retentionPreview)): ?>
    <h2><?= $t('retention.preview_title') ?></h2>
    <dl>
        <dt><?= $t('retention.calculated') ?></dt><dd><?= escape($retentionPreview['calculated_at']) ?> UTC</dd>
        <dt><?= $t('retention.cutoff') ?></dt><dd><?= escape($retentionPreview['cutoff']) ?> UTC</dd>
        <dt><?= $t('retention.submissions') ?></dt><dd><?= (int) $retentionPreview['submissions'] ?></dd>
        <dt><?= $t('retention.deliveries') ?></dt><dd><?= (int) $retentionPreview['deliveries'] ?></dd>
    </dl>
    <p class="hint"><?= $t('retention.preview_hint') ?></p>
    <?php if (isset($retentionToken)): ?>
        <form method="post" action="/?view=retention">
            <input type="hidden" name="csrf" value="<?= escape($_SESSION['csrf']) ?>">
            <input type="hidden" name="preview_token" value="<?= escape($retentionToken) ?>">
            <p id="retention-enable-scope"><?= $t('retention.enable_scope', $retentionSettings['days']) ?></p>
            <button type="submit" name="action" value="enable_retention" aria-describedby="retention-enable-scope"><?= $t('retention.enable') ?></button>
        </form>
    <?php elseif (!$retentionSettings['enabled']): ?>
        <p class="hint"><?= $t('retention.enable_hint') ?></p>
    <?php endif ?>
<?php endif ?>
<h2><?= $t('retention.last_run') ?></h2>
<?php if ($retentionReport === []): ?>
    <p><?= $t('retention.no_report') ?></p>
<?php else: ?>
    <dl>
        <dt><?= $t('retention.started') ?></dt><dd><?= escape((string) ($retentionReport['checked_at'] ?? '')) ?> UTC</dd>
        <dt><?= $t('retention.result') ?></dt>
        <dd><?= match ($retentionReport['retention_run'] ?? '') {
            'paused' => $t('retention.run_paused'),
            'running' => $t('retention.run_running'),
            'completed' => $t('retention.run_completed'),
            'limited' => $t('retention.run_limited'),
            'failed' => $t('retention.run_failed'),
            default => $t('retention.run_unknown'),
        } ?></dd>
        <dt><?= $t('retention.deleted_count') ?></dt><dd><?= (int) ($retentionReport['deleted'] ?? 0) ?></dd>
        <?php if (isset($retentionReport['error_code'])): ?>
            <dt><?= $t('retention.error_code') ?></dt><dd><?= escape((string) $retentionReport['error_code']) ?></dd>
        <?php endif ?>
    </dl>
<?php endif ?>
