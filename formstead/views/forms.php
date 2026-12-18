<?php
use function Formstead\escape;
use function Formstead\post;
?>
<?php if ($view === 'forms'): ?>
    <?php if ($forms === []): ?><p><?= $t('forms.empty') ?></p><?php endif ?>
    <ul class="form-list">
        <?php foreach (array_slice($forms, 0, 25) as $form): ?>
            <li>
                <div>
                    <a href="/?view=edit&amp;id=<?= (int) $form['id'] ?>"><?= escape($form['name']) ?></a>
                    <span class="hint"><?= $t('forms.revision', (int) $form['revision']) ?></span>
                </div>
                <span class="form-state<?= $form['active'] ? ' is-active' : '' ?>"><?= $t($form['active'] ? 'forms.active' : 'forms.inactive') ?></span>
            </li>
        <?php endforeach ?>
    </ul>
    <?php if ($page > 1): ?><a href="/?view=forms&amp;page=<?= $page - 1 ?>"><?= $t('panel.previous') ?></a><?php endif ?>
    <?php if (count($forms) > 25): ?><a href="/?view=forms&amp;page=<?= $page + 1 ?>"><?= $t('panel.next') ?></a><?php endif ?>
<?php else: ?>
    <?php if (!empty($_SESSION['form_saved'])): unset($_SESSION['form_saved']); ?>
        <p class="notice" role="status"><?= $t('forms.saved') ?></p>
    <?php endif ?>
    <?php if ($formSection === 'integration' && $record !== null): ?>
        <?php require __DIR__ . '/integration.php' ?>
    <?php else: ?>
        <?php
        $editorSection = $record === null ? '' : $formTab;
        $actionUrl = '/?view=edit&id=' . (int) $formId . ($editorSection === '' ? '' : '&tab=' . $editorSection);
        ?>
        <?php if ($record !== null && $editorSection === 'settings'): ?>
            <p><?= $t('forms.public_id') ?> <code><?= escape($record['public_id']) ?></code></p>
        <?php endif ?>
        <?php if ($record === null && !$importPreview): ?>
            <details class="definition-import"<?= $importRequested ? ' open' : '' ?>>
                <summary><?= $t('definition.import') ?></summary>
                <form method="post" enctype="multipart/form-data" action="/?view=edit">
                    <input type="hidden" name="csrf" value="<?= escape($_SESSION['csrf']) ?>">
                    <p class="hint"><?= $t('definition.help') ?></p>
                    <?php if (ini_get('file_uploads')): ?>
                        <label for="definition-file"><?= $t('definition.file') ?></label>
                        <input id="definition-file" type="file" name="definition_file" accept=".json,application/json">
                    <?php else: ?>
                        <p class="hint"><?= $t('definition.no_upload') ?></p>
                    <?php endif ?>
                    <label for="definition-text"><?= $t('definition.text') ?></label>
                    <textarea id="definition-text" name="definition" rows="6" spellcheck="false" dir="ltr"><?= $importRequested ? escape(post('definition')) : '' ?></textarea>
                    <button type="submit" name="action" value="form_import_preview"><?= $t('definition.preview') ?></button>
                </form>
            </details>
        <?php elseif ($importPreview): ?>
            <div class="notice" role="status">
                <?= $t('definition.review') ?>
                <a href="/?view=edit"><?= $t('definition.cancel') ?></a>
            </div>
        <?php endif ?>
        <form class="form-editor" method="post" action="<?= escape($actionUrl) ?>">
            <input type="hidden" name="csrf" value="<?= escape($_SESSION['csrf']) ?>">
            <?php if ($importPreview): ?><input type="hidden" name="import_preview" value="1"><?php endif ?>
            <input type="hidden" name="revision" value="<?= escape($draft['revision']) ?>">
            <?php if ($editorSection !== 'fields'): ?>
                <label for="form-name"><?= $t('forms.name') ?></label>
                <input id="form-name" name="name" required maxlength="200" value="<?= escape($draft['name']) ?>">
                <label for="form-active"><?= $t('forms.accepting') ?></label>
                <select id="form-active" name="active">
                    <option value="1" <?= $draft['active'] === '1' ? 'selected' : '' ?>><?= $t('forms.accepting_on') ?></option>
                    <option value="0" <?= $draft['active'] === '0' ? 'selected' : '' ?>><?= $t('forms.accepting_off') ?></option>
                </select>
                <label for="form-origins"><?= $t('forms.origins') ?></label>
                <textarea id="form-origins" name="origins" rows="3" required aria-describedby="origins-help"><?= escape($draft['origins']) ?></textarea>
                <p id="origins-help" class="hint"><?= $t('forms.origins_help') ?></p>
                <label for="form-embed-language"><?= $t('forms.embed_language') ?></label>
                <select id="form-embed-language" name="embed_language" aria-describedby="form-embed-language-help">
                    <option value=""<?= $draft['embed_language'] === '' ? ' selected' : '' ?>><?= $t('forms.embed_language_default', Formstead\LANGUAGES[$language]) ?></option>
                    <?php foreach (Formstead\LANGUAGES as $code => $name): ?>
                        <option value="<?= $code ?>" lang="<?= $code ?>"<?= $draft['embed_language'] === $code ? ' selected' : '' ?>><?= escape($name) ?></option>
                    <?php endforeach ?>
                </select>
                <p id="form-embed-language-help" class="hint"><?= $t('forms.embed_language_hint') ?></p>
                <label for="form-notification-recipient"><?= $t('forms.recipient') ?></label>
                <input id="form-notification-recipient" name="notification_recipient" type="email" maxlength="254"
                       value="<?= escape($draft['notification_recipient']) ?>" aria-describedby="notification-recipient-help">
                <p id="notification-recipient-help" class="hint"><?= $t('forms.recipient_help') ?></p>
            <?php endif ?>
            <?php if ($editorSection !== 'settings'): ?>
                <h2><?= $t('forms.fields') ?></h2>
                <?php if ($record !== null && $editorSection === 'fields'): ?>
                    <p class="hint"><?= $t('forms.saved_revision', (int) $record['revision']) ?></p>
                <?php endif ?>
                <p class="hint"><?= $t('forms.fields_help') ?></p>
                <?php foreach ($draft['fields'] as $index => $field): $prefix = 'fields[' . $index . ']'; ?>
                    <fieldset class="field-editor">
                        <legend><?= $t('forms.field_number', $index + 1) ?></legend>
                        <label for="field-name-<?= $index ?>"><?= $t('forms.field_name') ?></label>
                        <input id="field-name-<?= $index ?>" name="<?= $prefix ?>[name]" required maxlength="64" pattern="[a-z][a-z0-9_]*" value="<?= escape($field['name']) ?>">
                        <label for="field-label-<?= $index ?>"><?= $t('forms.field_label') ?></label>
                        <input id="field-label-<?= $index ?>" name="<?= $prefix ?>[label]" required maxlength="120" value="<?= escape($field['label']) ?>">
                        <label for="field-type-<?= $index ?>"><?= $t('forms.field_type') ?></label>
                        <select id="field-type-<?= $index ?>" name="<?= $prefix ?>[type]">
                            <?php foreach (['text' => 'forms.type_text', 'email' => 'account.email', 'textarea' => 'forms.type_textarea'] as $type => $key): ?>
                                <option value="<?= $type ?>" <?= $field['type'] === $type ? 'selected' : '' ?>><?= $t($key) ?></option>
                            <?php endforeach ?>
                        </select>
                        <label for="field-limit-<?= $index ?>"><?= $t('forms.field_limit') ?></label>
                        <input id="field-limit-<?= $index ?>" name="<?= $prefix ?>[max_length]" type="number" min="1" max="10000" required value="<?= escape($field['max_length']) ?>">
                        <label class="checkbox"><input name="<?= $prefix ?>[required]" type="checkbox" value="1" <?= $field['required'] === '1' ? 'checked' : '' ?>> <?= $t('forms.field_required') ?></label>
                        <button class="secondary" type="submit" name="action" value="form_remove_<?= $index ?>" formnovalidate><?= $t('forms.field_remove', $index + 1) ?></button>
                    </fieldset>
                <?php endforeach ?>
            <?php endif ?>
            <div class="panel-actions">
                <button type="submit" name="action" value="form_save"><?= $t($importPreview ? 'definition.create' : 'forms.save') ?></button>
                <?php if ($editorSection !== 'settings'): ?>
                    <button type="submit" class="secondary" name="action" value="form_add" formnovalidate><?= $t('forms.field_add') ?></button>
                <?php endif ?>
            </div>
        </form>
        <?php if ($record !== null && $editorSection === 'settings'): ?>
            <form class="definition-export" method="post" action="<?= escape($actionUrl) ?>">
                <input type="hidden" name="csrf" value="<?= escape($_SESSION['csrf']) ?>">
                <p class="hint"><?= $t('definition.export_help', (int) $record['revision']) ?></p>
                <button class="secondary" type="submit" name="action" value="form_export"><?= $t('definition.export') ?></button>
            </form>
        <?php endif ?>
    <?php endif ?>
<?php endif ?>
