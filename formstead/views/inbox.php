<?php
use function Formstead\escape;
use function Formstead\inboxFields;
use function Formstead\inboxUrl;

$inboxPage = $inboxData['page'];
$filter = $inboxData['formId'];
?>
<?php if (isset($inboxData['submission'])):
    $submission = $inboxData['submission'];
    $detailUrl = inboxUrl($inboxPage, $filter, (int) $submission['id']);
    $notificationStatus = $submission['notification_status'];
    $notificationError = Formstead\notificationErrorMessage($submission['notification_error'], $language);
?>
    <p><a href="<?= escape(inboxUrl($inboxPage, $filter)) ?>"><?= $t('page.back_to_inbox') ?></a></p>
    <dl class="inbox-meta">
        <dt><?= $t('inbox.form') ?></dt><dd><?= isset($submission['form_name']) ? escape($submission['form_name']) : $t('inbox.deleted_form') ?></dd>
        <dt><?= $t('inbox.received') ?></dt><dd><?= escape($submission['created_at']) ?> UTC</dd>
        <dt><?= $t('inbox.status') ?></dt><dd><?= $submission['read_at'] === null ? $t('inbox.unread') : $t('inbox.read') ?></dd>
        <dt><?= $t('inbox.notification') ?></dt>
        <dd><?= match ($notificationStatus) {
            'pending' => $t('inbox.notification_pending'),
            'sending' => $t('inbox.notification_sending'),
            'sent' => $t('inbox.notification_sent'),
            'failed' => $t('inbox.notification_failed'),
            default => $t('inbox.notification_none'),
        } ?></dd>
        <?php if ($notificationStatus !== null): ?>
            <dt><?= $t('inbox.attempts') ?></dt><dd><?= (int) $submission['notification_attempts'] ?></dd>
        <?php endif ?>
        <?php if ($notificationStatus === 'pending'): ?>
            <dt><?= $t('inbox.ready_since') ?></dt><dd><?= escape($submission['notification_available_at']) ?> UTC</dd>
        <?php endif ?>
        <?php if ($submission['notification_finished_at'] !== null): ?>
            <dt><?= $t('inbox.finished') ?></dt><dd><?= escape($submission['notification_finished_at']) ?> UTC</dd>
        <?php endif ?>
        <?php if ($notificationError !== ''): ?>
            <dt><?= $t('inbox.last_delivery_error') ?></dt><dd><?= escape($notificationError) ?></dd>
        <?php endif ?>
    </dl>
    <h2><?= $t('inbox.content') ?></h2>
    <dl class="inbox-fields">
        <?php foreach (inboxFields($submission) as $field): ?>
            <dt><?= escape($field['label']) ?></dt>
            <dd><?php if ($field['value'] === null || $field['value'] === ''): ?><span class="hint"><?= $t('inbox.no_answer') ?></span><?php else: ?><?= escape($field['value']) ?><?php endif ?></dd>
        <?php endforeach ?>
    </dl>
    <?php if ($inboxData['confirmDelete']): ?>
        <section class="notice error" aria-labelledby="confirm-delete">
            <h2 id="confirm-delete"><?= $t('inbox.confirm_delete') ?></h2>
            <p><?= $t('inbox.delete_hint') ?></p>
            <form method="post" action="<?= escape($detailUrl) ?>">
                <input type="hidden" name="csrf" value="<?= escape($_SESSION['csrf']) ?>">
                <button type="submit" name="action" value="delete_submission"><?= $t('inbox.delete') ?></button>
                <a href="<?= escape($detailUrl) ?>"><?= $t('panel.cancel') ?></a>
            </form>
        </section>
    <?php else: ?>
        <?php if ($notificationStatus === 'failed'): ?>
            <form method="post" action="<?= escape($detailUrl) ?>">
                <input type="hidden" name="csrf" value="<?= escape($_SESSION['csrf']) ?>">
                <button type="submit" name="action" value="retry_notification"><?= $t('inbox.retry') ?></button>
            </form>
        <?php endif ?>
        <?php if ($submission['read_at'] === null): ?>
            <form method="post" action="<?= escape($detailUrl) ?>">
                <input type="hidden" name="csrf" value="<?= escape($_SESSION['csrf']) ?>">
                <button type="submit" name="action" value="mark_read"><?= $t('inbox.mark_read') ?></button>
            </form>
        <?php endif ?>
        <p><a href="<?= escape($detailUrl . '&confirm=delete') ?>"><?= $t('inbox.delete_link') ?></a></p>
    <?php endif ?>
<?php else: ?>
    <?php if ($inboxData['deleted']): ?><p class="notice" role="status"><?= $t('inbox.deleted') ?></p><?php endif ?>
    <p><a href="/?view=retention"><?= $t('page.retention') ?></a></p>
    <form method="get" action="/" class="inbox-filter">
        <input type="hidden" name="view" value="inbox">
        <label for="inbox-form"><?= $t('inbox.form') ?></label>
        <select id="inbox-form" name="form">
            <option value="0"><?= $t('inbox.all_forms') ?></option>
            <?php foreach ($inboxData['forms'] as $form): ?>
                <option value="<?= (int) $form['id'] ?>"<?= $filter === (int) $form['id'] ? ' selected' : '' ?>><?= escape($form['name']) ?></option>
            <?php endforeach ?>
        </select>
        <button class="secondary" type="submit"><?= $t('inbox.show') ?></button>
    </form>
    <?php if ($inboxData['forms'] !== []): ?>
        <details id="eksport-csv">
            <summary><?= $t('export.title') ?></summary>
            <form method="post" action="/?view=inbox" class="inbox-filter">
                <input type="hidden" name="csrf" value="<?= escape($_SESSION['csrf']) ?>">
                <label for="export-form"><?= $t('export.form') ?></label>
                <select id="export-form" name="form" required>
                    <option value=""><?= $t('export.select_form') ?></option>
                    <?php foreach ($inboxData['forms'] as $form): ?>
                        <option value="<?= (int) $form['id'] ?>"<?= $filter === (int) $form['id'] ? ' selected' : '' ?>><?= escape($form['name']) ?></option>
                    <?php endforeach ?>
                </select>
                <label for="export-from"><?= $t('export.from') ?></label>
                <input id="export-from" type="date" name="from" required min="1000-01-01" max="9999-12-30" aria-describedby="export-range">
                <label for="export-to"><?= $t('export.to') ?></label>
                <input id="export-to" type="date" name="to" required min="1000-01-01" max="9999-12-30" aria-describedby="export-range">
                <p class="hint" id="export-range"><?= $t('export.range') ?></p>
                <button class="secondary" type="submit" name="action" value="export_csv"><?= $t('export.download') ?></button>
            </form>
        </details>
    <?php endif ?>
    <?php if ($inboxData['rows'] === []): ?><p><?= $t('inbox.empty') ?></p><?php endif ?>
    <ul class="form-list">
        <?php foreach (array_slice($inboxData['rows'], 0, 25) as $row): ?>
            <li>
                <a href="<?= escape(inboxUrl($inboxPage, $filter, (int) $row['id'])) ?>"><?= isset($row['form_name']) ? escape($row['form_name']) : $t('inbox.deleted_form') ?></a>
                <span><?= escape($row['created_at']) ?> UTC · <?= $row['read_at'] === null ? $t('inbox.unread') : $t('inbox.read') ?></span>
            </li>
        <?php endforeach ?>
    </ul>
    <?php if ($inboxPage > 1 || count($inboxData['rows']) > 25): ?>
        <nav aria-label="<?= $t('inbox.pagination') ?>">
            <?php if ($inboxPage > 1): ?><a href="<?= escape(inboxUrl($inboxPage - 1, $filter)) ?>"><?= $t('panel.previous') ?></a><?php endif ?>
            <?php if (count($inboxData['rows']) > 25): ?><a href="<?= escape(inboxUrl($inboxPage + 1, $filter)) ?>"><?= $t('panel.next') ?></a><?php endif ?>
        </nav>
    <?php endif ?>
<?php endif ?>
