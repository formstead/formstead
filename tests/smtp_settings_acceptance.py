#!/usr/bin/env python3
"""Exercise SMTP configuration through the installed administrator panel."""
from pathlib import Path
from urllib import request
import json
import os
import re
import signal
import subprocess
import tempfile
import zipfile

from support import archive, browser, check, checks, csrf, fresh_form, serve, sql, visit


if sql('SHOW TABLES'):
    raise SystemExit('SMTP settings acceptance requires a dedicated empty database.')

path = '/?view=smtp'
mailbox = 'same-mailbox@example.test'
secret = 'Synthetic-secret-for-settings'
smtp_port = os.environ['FORMSTEAD_TEST_SMTP_PORT']
processes, logs = [], []
with tempfile.TemporaryDirectory(prefix='formstead-smtp-settings-') as directory:
    folder = Path(directory)
    with zipfile.ZipFile(archive) as package:
        package.extractall(folder)
    try:
        base = serve(folder, processes, logs)
        client = browser()
        setup = fresh_form(client, base)
        assert visit(client, base, setup)[0] == 303
        _, body, _ = visit(client, base)
        assert visit(client, base, dict(action='login', csrf=csrf(body),
                                        email=setup['email'], password=setup['password']))[0] == 303

        storage = folder / 'formstead/storage'
        saved = storage / 'smtp.json'
        flag = storage / 'notifications.json'
        status, body, _ = visit(client, base, path=path)
        check('administrator opens settings with delivery paused and no credentials', status == 200
              and 'Save SMTP settings' in body and 'Delivery is paused.' in body
              and not saved.exists() and not flag.exists())
        token = csrf(body)
        local_settings = {'csrf': token, 'action': 'save_smtp', 'host': '127.0.0.1', 'port': smtp_port,
                          'security': 'none', 'username': '', 'password': '', 'from': mailbox, 'to': mailbox}
        check('anonymous GET and POST are forbidden', visit(browser(), base, path=path)[0] == 403
              and visit(browser(), base, local_settings, path=path)[0] == 403 and not saved.exists())
        check('bad CSRF leaves settings unchanged',
              visit(client, base, {**local_settings, 'csrf': 'bad'}, path=path)[0] == 403 and not saved.exists())
        check('delivery cannot be enabled before configuration',
              visit(client, base, {'csrf': token, 'action': 'enable_smtp'}, path=path)[0] == 422 and not flag.exists())
        check('plain SMTP rejects an external host',
              visit(client, base, {**local_settings, 'host': 'smtp.example.test'}, path=path)[0] == 422 and not saved.exists())

        saved.write_text(json.dumps(dict(panel_url='https://formstead.example.test', host='smtp.example.test',
                                         port=587, security='starttls', username=mailbox, password=secret,
                                         to=mailbox, **{'from': mailbox})))
        status, body, _ = visit(client, base, path=path)
        check('Saved SMTP settings load without exposing the password', status == 200
              and 'value="smtp.example.test"' in body and secret not in body
              and not re.search(r'<input[^>]*id="smtp-password"[^>]*value=', body))
        auth_settings = {**local_settings, 'host': 'smtp.example.test', 'port': '587', 'security': 'starttls', 'username': mailbox}
        status, _, _ = visit(client, base, auth_settings, path=path)
        check('blank password preserves the old credential for the same server', status == 303
              and json.loads(saved.read_text())['password'] == secret and saved.stat().st_mode & 0o777 == 0o600)
        status, body, _ = visit(client, base, {**auth_settings, 'host': 'other.example.test'}, path=path)
        check('blank password cannot reuse a credential at a new host', status == 422 and secret not in body
              and json.loads(saved.read_text())['host'] == 'smtp.example.test')
        status, body, _ = visit(client, base, {**auth_settings, 'host': 'invalid:host', 'password': secret}, path=path)
        check('invalid form never re-renders a submitted password', status == 422 and secret not in body)
        status, _, _ = visit(client, base, {**auth_settings, 'password': secret + '-rotated'}, path=path)
        _, body, _ = visit(client, base, path=path)
        check('rotation stores new data only in private storage', status == 303 and secret not in body
              and json.loads(saved.read_text())['password'] == secret + '-rotated'
              and visit(browser(), base, path='/formstead/storage/smtp.json')[0] == 404)

        saved.unlink()
        check('settings saved from the panel accept the same sender and recipient', visit(client, base, local_settings, path=path)[0] == 303
              and json.loads(saved.read_text())['from'] == json.loads(saved.read_text())['to'] == mailbox
              and json.loads(saved.read_text())['panel_url'] == base and not flag.exists())
        status, _, _ = visit(client, base, {'csrf': token, 'action': 'enable_smtp'}, path=path)
        check('administrator enables notifications using the panel', status == 303 and json.loads(flag.read_text())['enabled'] is True)
        _, body, _ = visit(client, base, path='/?view=edit')
        form = {'action': 'form_save', 'csrf': csrf(body), 'name': 'Kontakt', 'origins': 'https://site.example.test',
                'active': '1', 'revision': '0', 'fields[0][name]': 'message', 'fields[0][label]': 'Wiadomość',
                'fields[0][type]': 'text', 'fields[0][required]': '1', 'fields[0][max_length]': '100'}
        assert visit(client, base, form, path='/?view=edit')[0] == 303
        public_id = sql('SELECT public_id FROM fs_forms')[0]['public_id']
        req = request.Request(f'{base}/f/{public_id}',
                              data=b'{"fields":{"message":"syntetyczne"}}', headers={
                                  'Content-Type': 'application/json', 'Origin': 'https://site.example.test',
                                  'Idempotency-Key': 'smtp-panel-test',
                              })
        with request.urlopen(req, timeout=8) as response:
            assert response.status == 201
        output = subprocess.run(['php', str(folder / 'formstead/bin/formstead'), '--send-notifications'],
                                check=True, capture_output=True, text=True, timeout=20)
        mailpit = f"http://127.0.0.1:{os.environ['FORMSTEAD_TEST_MAILPIT_PORT']}/api/v1/messages"
        with request.urlopen(mailpit, timeout=8) as response:
            messages = json.load(response)['messages']
        check('worker delivers using the panel configuration', json.loads(output.stdout)['sent'] == 1
              and len(messages) == 1 and messages[0]['To'][0]['Address'] == mailbox)
        check('administrator pauses delivery using the panel',
              visit(client, base, {'csrf': token, 'action': 'pause_smtp'}, path=path)[0] == 303
              and json.loads(flag.read_text())['enabled'] is False)
    finally:
        for process in processes:
            os.killpg(process.pid, signal.SIGTERM)
            process.wait(timeout=5)
        for log in logs:
            log.seek(0)
            contents = log.read()
            log.close()
            assert not re.search(r'PHP (Warning|Fatal error|Deprecated|Parse error)', contents), contents

print(json.dumps({'passed': len(checks)}))
