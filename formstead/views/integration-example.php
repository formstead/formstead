<?php
use function Formstead\escape;
use function Formstead\translate;

$prefix = 'fs-' . $record['public_id'] . '-' . $embedLanguage . '-';
$embedText = static fn(string $key): string => escape(translate($embedLanguage, 'embed.' . $key));
$messages = [];
foreach (['https', 'sending', 'rate_wait', 'rate_limited', 'unavailable', 'invalid_response', 'sent',
    'validation', 'failed', 'timeout', 'uncertain'] as $key) {
    $messages[$key] = translate($embedLanguage, 'embed.' . $key);
}
?>
<form method="post" lang="<?= $embedLanguage ?>" data-endpoint="<?= escape($endpoint) ?>">
<?php foreach ($fields as $field):
    $name = escape($field['name']);
    $id = escape($prefix . $field['name']);
    $label = strtr(escape($field['label']), ['{' => '&#123;', '}' => '&#125;']);
    $required = $field['required'] ? ' required' : '';
?>
  <div>
    <label for="<?= $id ?>"><?= $label ?></label>
<?php if ($field['type'] === 'textarea'): ?>
    <textarea id="<?= $id ?>" name="<?= $name ?>" rows="5" aria-describedby="<?= $id ?>-error"<?= $required ?>></textarea>
<?php else: ?>
    <input id="<?= $id ?>" name="<?= $name ?>" type="<?= $field['type'] === 'email' ? 'email' : 'text' ?>" aria-describedby="<?= $id ?>-error"<?= $required ?>>
<?php endif ?>
    <p id="<?= $id ?>-error" data-field-error="<?= $name ?>" hidden></p>
  </div>
<?php endforeach ?>
  <div hidden>
    <label><?= $embedText('website') ?> <input type="text" data-honeypot tabindex="-1" autocomplete="off"></label>
  </div>
  <button type="submit" disabled><?= $embedText('submit') ?></button>
  <p role="status" aria-atomic="true"></p>
  <noscript><?= $embedText('javascript') ?></noscript>
</form>
<script is:inline>
(() => {
  const form = document.currentScript.previousElementSibling;
  const button = form.querySelector('button');
  const status = form.querySelector('[role="status"]');
  const honeypot = form.querySelector('[data-honeypot]');
  const errorSlots = [...form.querySelectorAll('[data-field-error]')];
  const controls = new Map([...form.querySelectorAll('[name]')].map((field) => [field.name, field]));
  const endpoint = form.getAttribute('data-endpoint');
  const messages = <?= json_encode($messages, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_PRETTY_PRINT) ?>;
  let attempt;

  if (typeof globalThis.crypto?.randomUUID !== 'function') {
    status.textContent = messages.https;
    return;
  }
  button.disabled = false;
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (button.disabled) return;

    for (const slot of errorSlots) {
      slot.textContent = '';
      slot.hidden = true;
      controls.get(slot.dataset.fieldError).removeAttribute('aria-invalid');
    }

    const fields = Object.fromEntries(new FormData(form));
    const body = JSON.stringify({ fields, website: honeypot.value });
    if (attempt?.body !== body) attempt = { body, key: crypto.randomUUID() };

    const controller = new AbortController();
    const timeout = setTimeout(() => controller.abort(), 15000);
    button.disabled = true;
    status.textContent = messages.sending;

    try {
      const response = await fetch(endpoint, {
        method: 'POST',
        credentials: 'omit',
        headers: { 'Content-Type': 'application/json', 'Idempotency-Key': attempt.key },
        body,
        signal: controller.signal,
      });
      if (response.status === 429) {
        const wait = Number(response.headers.get('Retry-After'));
        status.textContent = wait > 0
          ? messages.rate_wait.replace('{seconds}', String(wait))
          : messages.rate_limited;
        return;
      }
      if (response.status === 503) {
        status.textContent = messages.unavailable;
        return;
      }

      const result = await response.json().catch((error) => {
        if (error instanceof SyntaxError) return null;
        throw error;
      });
      if (result === null || typeof result !== 'object') {
        status.textContent = messages.invalid_response;
      } else if (response.status === 201) {
        if (result.ok !== true || typeof result.receipt !== 'string' || result.receipt.length !== 32 || !/^[0-9a-f]{32}$/.test(result.receipt)) {
          status.textContent = messages.uncertain;
          return;
        }
        HTMLFormElement.prototype.reset.call(form);
        attempt = undefined;
        status.textContent = messages.sent;
      } else if (response.status === 422) {
        let firstInvalid;
        for (const slot of errorSlots) {
          const name = slot.dataset.fieldError;
          const message = result.errors?.[name];
          if (typeof message !== 'string') continue;
          const field = controls.get(name);
          slot.textContent = message;
          slot.hidden = false;
          field.setAttribute('aria-invalid', 'true');
          firstInvalid ??= field;
        }
        status.textContent = result.message || messages.validation;
        firstInvalid?.focus();
      } else {
        status.textContent = result.message || messages.failed;
      }
    } catch {
      status.textContent = controller.signal.aborted
        ? messages.timeout
        : messages.uncertain;
    } finally {
      clearTimeout(timeout);
      button.disabled = false;
    }
  });
})();
</script>
