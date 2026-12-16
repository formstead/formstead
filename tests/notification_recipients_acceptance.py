#!/usr/bin/env python3
"""Verify private form-specific recipient settings from the panel through SMTP."""
from pathlib import Path
from urllib import request, error
import html
import json
import os
import re
import signal
import subprocess
import tempfile
import zipfile

from support import archive, browser, check, checks, csrf, fresh_form, serve, sql, visit


def form_data(token, name, revision='0'):
    return {
        'csrf': token, 'action': 'form_save', 'revision': revision, 'name': name,
        'origins': 'https://site.example.test', 'active': '1', 'fields[0][name]': 'message',
        'fields[0][label]': 'Wiadomość', 'fields[0][type]': 'text', 'fields[0][required]': '1',
        'fields[0][max_length]': '100',
    }


def submit(base, form, key, body=b'{"fields":{"message":"syntetyczne"}}'):
    public_id = form['public_id']
    path = f'/f/{public_id}'
    req = request.Request(f"{base}{path}", data=body, headers={
        'Content-Type': 'application/json', 'Origin': 'https://site.example.test', 'Idempotency-Key': key,
    })
    try:
        response = request.urlopen(req, timeout=8)
    except error.HTTPError as failure:
        response = failure
    with response:
        return response.status, json.load(response)


def mailbox_api():
    with request.urlopen(f"http://127.0.0.1:{os.environ['FORMSTEAD_TEST_MAILPIT_PORT']}/api/v1/messages", timeout=8) as response:
        return json.load(response)


if sql('SHOW TABLES') or mailbox_api()['total']:
    raise SystemExit('Notification routing acceptance requires a fresh disposable database and Mailpit.')

processes, logs = [], []
with tempfile.TemporaryDirectory(prefix='formstead-recipients-') as directory:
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
        _, body, _ = visit(client, base, path='/?view=smtp')
        token = csrf(body)
        default_address = 'central@example.test'
        assert visit(client, base, {'csrf': token, 'action': 'save_smtp', 'host': '127.0.0.1',
                                   'port': os.environ['FORMSTEAD_TEST_SMTP_PORT'], 'security': 'none',
                                   'username': '', 'password': '', 'from': 'sender@example.test',
                                   'to': default_address}, path='/?view=smtp')[0] == 303
        assert visit(client, base, {'csrf': token, 'action': 'enable_smtp'}, path='/?view=smtp')[0] == 303
        assert visit(client, base, form_data(token, 'Default recipient'), path='/?view=edit')[0] == 303
        original = sql('SELECT * FROM fs_forms')[0]
        old_status, old_body = submit(base, original, 'old-default')
        assert old_status == 201

        _, body, _ = visit(client, base, path='/?view=edit')
        token = csrf(body)
        addresses = {'First': 'first@example.test', 'Second': 'second@example.test'}
        for name, address in addresses.items():
            status, _, _ = visit(client, base, {**form_data(token, name), 'notification_recipient': address}, path='/?view=edit')
            assert status == 303
        rows = {form['name']: form for form in sql('SELECT * FROM fs_forms')}
        first, second = rows['First'], rows['Second']
        check('each form stores a separate recipient', first['notification_recipient'] == addresses['First']
              and second['notification_recipient'] == addresses['Second'])
        first_path = f"/?view=edit&id={first['id']}"
        _, body, _ = visit(client, base, path=first_path)
        status, settings, _ = visit(client, base, path=first_path + '&tab=settings')
        source = re.search(r'<textarea id="integration-code"[^>]*>(.*?)</textarea>', body, re.S)
        check('recipient is private and absent from copied integration code', status == 200
              and addresses['First'] in settings and addresses['First'] not in body and source
              and addresses['First'] not in html.unescape(source[1]) and visit(browser(), base, path=first_path)[0] == 403)
        check('public endpoint rejects a recipient override in the request',
              submit(base, first, 'bad-route', b'{"fields":{"message":"syntetyczne"},"notification_recipient":"other@example.test"}')[0] == 400)

        old_editor = form_data(token, 'First', revision=str(first['revision']))
        check('editor submission without the recipient preserves the saved address',
              visit(client, base, old_editor, path=first_path)[0] == 303
              and sql(f"SELECT notification_recipient FROM fs_forms WHERE id={first['id']}")[0]['notification_recipient'] == addresses['First'])
        edit = {**old_editor, 'revision': str(first['revision'] + 1)}
        for invalid in ('adres', 'one@example.test,two@example.test', 'first@example.test\r\nBcc: other@example.test'):
            status, _, _ = visit(client, base, {**edit, 'notification_recipient': invalid}, path=first_path)
            assert status == 422
        check('invalid and multiple recipients do not mutate the definition', sql(f"SELECT notification_recipient FROM fs_forms "
                                                                                  f"WHERE id={first['id']}")[0]['notification_recipient'] == addresses['First'])

        first_status, first_body = submit(base, first, 'first-address')
        second_status, second_body = submit(base, second, 'second-address')
        assert first_status == second_status == 201
        new_destination = 'new-first@example.test'
        check('address edit applies to pending attempts and is protected by revision',
              visit(client, base, {**edit, 'notification_recipient': new_destination}, path=first_path)[0] == 303
              and visit(client, base, {**edit, 'notification_recipient': 'stale@example.test'}, path=first_path)[0] == 409)
        command = ['php', str(folder / 'formstead/bin/formstead'), '--send-notifications']
        result = json.loads(subprocess.check_output(command, text=True, timeout=20))
        messages = mailbox_api()['messages']
        observed = {re.search(r'formstead-([0-9a-f]{32})', message['MessageID'])[1]:
                    (message['From']['Address'], [address['Address'] for address in message['To']])
                    for message in messages}
        check('real SMTP delivers to distinct form addresses and the default fallback', result['sent'] == 3 and observed == {
            old_body['receipt']: ('sender@example.test', [default_address]),
            first_body['receipt']: ('sender@example.test', [new_destination]),
            second_body['receipt']: ('sender@example.test', [addresses['Second']]),
        })

        check('clearing the recipient restores default routing',
              visit(client, base, {**edit, 'revision': str(first['revision'] + 2), 'notification_recipient': ''}, path=first_path)[0] == 303
              and sql(f"SELECT notification_recipient FROM fs_forms WHERE id={first['id']}")[0]['notification_recipient'] is None)
        code, payload = submit(base, first, 'restored-default')
        assert code == 201
        result = json.loads(subprocess.check_output(command, text=True, timeout=20))
        check('next notification after clearing reaches the default recipient', result['sent'] == 1
              and any(payload['receipt'] in message['MessageID'] and message['To'][0]['Address'] == default_address
                      for message in mailbox_api()['messages']))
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
