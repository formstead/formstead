<?php
use function Formstead\escape;

$scheme = Formstead\secureConnection() ? 'https' : 'http';
try {
    $origin = Formstead\normalizedOrigin($scheme . '://' . ($_SERVER['HTTP_HOST'] ?? ''), $language);
} catch (InvalidArgumentException) {
    $origin = null;
}
?>
<section class="integration" aria-labelledby="integration-title">
    <h2 id="integration-title"><?= $t('integration.title') ?></h2>
    <?php if ($origin === null): ?>
        <p><?= $t('integration.open') ?></p>
    <?php else: ?>
        <p class="hint"><?= $t('integration.revision', (int) $record['revision']) ?></p>
        <?php if (!$record['active']): ?><p class="notice"><?= $t('integration.enable') ?></p><?php endif ?>
        <?php
        $fields = json_decode($record['definition'], true, 32, JSON_THROW_ON_ERROR);
        $embedLanguage = Formstead\supportedLanguage($record['embed_language']) ?? $language;
        $endpoint = $origin . '/f/' . $record['public_id'];
        ob_start();
        require __DIR__ . '/integration-example.php';
        $snippet = ob_get_clean();
        ?>
        <div data-integration-copy>
            <label for="integration-endpoint"><?= $t('integration.endpoint') ?></label>
            <div class="integration-endpoint">
                <input id="integration-endpoint" type="text" value="<?= escape($endpoint) ?>" dir="ltr" readonly spellcheck="false">
                <button type="button" data-copy-success="<?= $t('integration.endpoint_copied') ?>"
                        data-copy-fallback="<?= $t('integration.endpoint_fallback') ?>" hidden><?= $t('integration.copy_endpoint') ?></button>
            </div>
            <p class="copy-status hint" role="status"></p>
        </div>
        <div data-integration-copy class="integration-snippet">
            <div class="snippet-heading">
                <label for="integration-code"><?= $t('integration.html_js') ?></label>
                <button type="button" class="secondary" data-copy-success="<?= $t('integration.copied') ?>"
                        data-copy-fallback="<?= $t('integration.copy_fallback') ?>" hidden><?= $t('integration.copy') ?></button>
            </div>
            <textarea id="integration-code" lang="<?= $embedLanguage ?>" rows="12" readonly spellcheck="false"><?= escape($snippet) ?></textarea>
            <p class="copy-status hint" role="status"></p>
        </div>
        <script src="/assets/integration-copy.js?v=<?= escape(Formstead\VERSION) ?>" defer></script>
    <?php endif ?>
</section>
