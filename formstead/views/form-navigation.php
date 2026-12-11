<?php
use function Formstead\escape;

$workspaceId = (int) $workspaceForm['id'];
$editUrl = "/?view=edit&id=$workspaceId";
?>
<p class="form-context"><?= $t('page.forms') ?> / <?= $t('forms.revision', (int) $workspaceForm['revision']) ?></p>
<div class="workspace-heading">
    <h1><?= escape($workspaceForm['name']) ?></h1>
    <span class="form-state<?= $workspaceForm['active'] ? ' is-active' : '' ?>"><?= $t($workspaceForm['active'] ? 'forms.active' : 'forms.inactive') ?></span>
</div>
<nav class="panel-tabs" aria-label="<?= $t('forms.navigation') ?>">
    <a href="<?= escape($editUrl) ?>"<?= $formSection === 'integration' ? ' aria-current="page"' : '' ?>><?= $t('forms.integration') ?></a>
    <a href="<?= escape($editUrl . '&tab=fields') ?>"<?= $formSection === 'fields' ? ' aria-current="page"' : '' ?>><?= $t('forms.fields_tab') ?></a>
    <a href="<?= escape($editUrl . '&tab=settings') ?>"<?= $formSection === 'settings' ? ' aria-current="page"' : '' ?>><?= $t('forms.settings') ?></a>
    <a href="/?view=inbox&amp;form=<?= $workspaceId ?>"<?= $formSection === 'submissions' ? ' aria-current="page"' : '' ?>><?= $t('page.inbox') ?></a>
</nav>
