import { test } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { runInNewContext } from 'node:vm';

test('the generated embed waits for a valid receipt before clearing the form', async () => {
  const html = execFileSync('php', ['-r', String.raw`
    require 'formstead/src/bootstrap.php';
    $record = ['public_id' => 'test1234'];
    $embedLanguage = 'en';
    $endpoint = 'https://forms.example.test/f/test1234';
    $fields = [['name' => 'message', 'label' => 'Message', 'type' => 'text', 'required' => true]];
    require 'formstead/views/integration-example.php';
  `], { encoding: 'utf8', cwd: new URL('../', import.meta.url) });
  const script = html.match(/<script is:inline>([\s\S]+?)<\/script>/)[1];
  const button = { disabled: true };
  const status = { textContent: '' };
  const honeypot = { value: '' };
  const input = { name: 'message', value: 'Synthetic message' };
  const calls = [];
  const replies = [
    { ok: true }, { ok: true, receipt: 'bad' }, { ok: true, receipt: 'a'.repeat(32) + '\n' },
    { ok: true, receipt: 'a'.repeat(32) }, { ok: true, receipt: 'b'.repeat(32) },
  ];
  let submit;
  let keys = 0;
  const form = {
    querySelector: selector => ({
      button, '[role="status"]': status, '[data-honeypot]': honeypot,
    })[selector],
    querySelectorAll: selector => selector === '[name]' ? [input] : [],
    getAttribute: () => 'https://forms.example.test/f/test1234',
    addEventListener: (event, handler) => { assert.equal(event, 'submit'); submit = handler; },
  };
  runInNewContext(script, {
    document: { currentScript: { previousElementSibling: form } },
    HTMLFormElement: { prototype: { reset() { assert.equal(this, form); input.value = ''; } } },
    FormData: function () { return [[input.name, input.value]]; },
    crypto: { randomUUID: () => 'key-' + ++keys },
    setTimeout, clearTimeout, AbortController,
    fetch: async (url, options) => {
      calls.push([url, options.headers['Idempotency-Key'], options.body]);
      return Response.json(replies.shift(), { status: 201 });
    },
  });
  for (let i = 0; i < 3; i++) {
    await submit({ preventDefault() {} });
    assert.equal(input.value, 'Synthetic message');
    assert.match(status.textContent, /could not confirm/i);
    assert.equal(button.disabled, false);
    assert.deepEqual(calls.at(-1), calls[0]);
  }
  await submit({ preventDefault() {} });
  assert.deepEqual(calls.at(-1), calls[0]);
  assert.equal(input.value, '');
  assert.match(status.textContent, /was sent/i);
  input.value = 'Another synthetic message';
  await submit({ preventDefault() {} });
  assert.notEqual(calls.at(-1)[1], calls[0][1]);
});
