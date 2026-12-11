<ul class="checks">
    <?php foreach ($checks as $key => $passed): ?>
        <li><strong><?= $passed ? 'OK' : $t('check.failed') ?></strong> <?= $t($key) ?></li>
    <?php endforeach ?>
</ul>
