for (const variant of document.querySelectorAll('[data-integration-copy]')) {
  const copy = variant.querySelector('button');
  const code = variant.querySelector('input, textarea');
  const status = variant.querySelector('[role="status"]');

  copy.hidden = false;
  copy.addEventListener('click', async () => {
    try {
      await navigator.clipboard.writeText(code.value);
      status.textContent = copy.dataset.copySuccess;
    } catch {
      code.focus();
      code.select();
      status.textContent = copy.dataset.copyFallback;
    }
  });
}
