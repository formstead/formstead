#!/usr/bin/env python3
"""Verify the administrator's SMTP test from the installed panel to Mailpit."""
from pathlib import Path
from urllib import request
import json
import os
import re
import signal
import socket
import subprocess
import tempfile
import zipfile

from support import archive, browser, check, checks, csrf, fresh_form, serve, sql, visit


def mailpit(path):
    endpoint = f"http://127.0.0.1:{os.environ['FORMSTEAD_TEST_MAILPIT_PORT']}/api/v1/{path}"
    with request.urlopen(endpoint, timeout=8) as response:
        return json.load(response)


def messages():
    return mailpit('messages')['messages'] or []


if sql('SHOW TABLES') or messages():
    raise SystemExit('SMTP test acceptance requires a dedicated empty database and mailbox.')

processes, logs = [], []
with tempfile.TemporaryDirectory(prefix='formstead-smtp-test-') as directory:
    folder = Path(directory)
    with zipfile.ZipFile(archive) as package:
        package.extractall(folder)
    try:
        base = serve(folder, processes, logs)
        client = browser()
        setup = fresh_form(client, base)
        assert visit(client, base, setup)[0] == 303
        _, body, _ = visit(client, base)
        assert visit(client, base, {'action': 'login', 'csrf': csrf(body),
                                    'email': setup['email'], 'password': setup['password']})[0] == 303

        path = '/?view=smtp'
        _, body, _ = visit(client, base, path=path)
        token = csrf(body)
        test_action = {'action': 'request_smtp_test', 'csrf': token}
        state_path = folder / 'formstead/storage/smtp-test.json'
        worker = ['php', str(folder / 'formstead/bin/formstead')]

        def run(command='--send-notifications'):
            result = subprocess.run([*worker, command], check=True, text=True, capture_output=True, timeout=22)
            assert not re.search(r'PHP (Warning|Fatal error|Deprecated|Parse error)', result.stderr), result.stderr
            return json.loads(result.stdout)

        def state():
            return json.loads(state_path.read_text())

        check('test requires administrator, CSRF and previously saved settings',
              'Send test email' not in body and visit(browser(), base, test_action, path=path)[0] == 403
              and visit(client, base, {**test_action, 'csrf': 'wrong'}, path=path)[0] == 403
              and visit(client, base, test_action, path=path)[0] == 422 and not state_path.exists())
        settings = {'csrf': token, 'action': 'save_smtp', 'host': '127.0.0.1',
                    'port': os.environ['FORMSTEAD_TEST_SMTP_PORT'], 'security': 'none',
                    'username': '', 'password': '', 'from': 'sender@example.test', 'to': 'default@example.test'}
        assert visit(client, base, settings, path=path)[0] == 303
        assert visit(client, base, {'csrf': token, 'action': 'enable_smtp'}, path=path)[0] == 303
        assert visit(client, base, {
            'csrf': token, 'action': 'form_save', 'revision': '0', 'name': 'Kontakt', 'active': '1',
            'origins': 'https://site.example.test', 'notification_recipient': 'form@example.test',
            'fields[0][name]': 'message', 'fields[0][label]': 'Wiadomość', 'fields[0][type]': 'text',
            'fields[0][required]': '1', 'fields[0][max_length]': '100',
        }, path='/?view=edit')[0] == 303
        form = sql('SELECT public_id FROM fs_forms')[0]
        submission = request.Request(f"{base}/f/{form['public_id']}",
                                     data=b'{"fields":{"message":"private submission"}}',
                                     headers={'Content-Type': 'application/json', 'Idempotency-Key': 'normal-job',
                                              'Origin': 'https://site.example.test'})
        with request.urlopen(submission, timeout=8) as response:
            assert response.status == 201
        queue = sql('SELECT * FROM fs_notification_jobs')
        submissions = sql('SELECT * FROM fs_submissions')
        assert len(queue) == len(submissions) == 1
        assert visit(client, base, {'csrf': token, 'action': 'pause_smtp'}, path=path)[0] == 303

        _, body, _ = visit(client, base, path=path)
        check('button is available for saved settings while notifications are paused',
              'Send test email' in body and 'Delivery is paused.' in body)
        assert visit(client, base, test_action, path=path)[0] == 303
        pending = state()
        _, body, _ = visit(client, base, path=path)
        check('request remains pending until cron and suppresses duplicate requests',
              pending['status'] == 'pending' and not messages() and 'Waiting for the test result.' in body
              and visit(client, base, test_action, path=path)[0] == 409 and state() == pending)

        completed = run()
        mail = messages()
        check('same cron sends a test to the default address with ordinary notifications paused',
              completed['notification_run'] == 'disabled' and completed['smtp_test'] == 'sent'
              and len(mail) == 1 and mail[0]['To'][0]['Address'] == 'default@example.test'
              and mail[0]['Subject'] == 'Formstead — test email' and state()['status'] == 'sent')
        english_message = mailpit(f"message/{mail[0]['ID']}")
        check('English test email links to SMTP settings and omits submission content',
              'This is a test email from Formstead.' in english_message['Text']
              and f'{base}/?view=smtp' in english_message['Text'] and 'private submission' not in english_message['Text'])
        _, body, _ = visit(client, base, path=path)
        check('test confirms SMTP acceptance in the panel and leaves inbox and queue intact',
              'The SMTP server accepted the test email.' in body and sql('SELECT * FROM fs_submissions') == submissions
              and sql('SELECT * FROM fs_notification_jobs') == queue and state_path.stat().st_mode & 0o777 == 0o600)
        check('later cron does not resend the same test',
              'smtp_test' not in run() and len(messages()) == 1)

        assert visit(client, base, test_action, path=path)[0] == 303
        assert visit(client, base, {**settings, 'to': 'changed@example.test'}, path=path)[0] == 303
        check('changing saved settings invalidates a queued test',
              'smtp_test' not in run() and len(messages()) == 1 and state()['error'] == 'smtp_config_changed')
        _, body, _ = visit(client, base, path=path)
        check('result from prior settings is not shown as current', 'The SMTP server accepted the test email.' not in body
              and 'Send test email' in body)

        with socket.socket() as unavailable:
            unavailable.bind(('127.0.0.1', 0))
            assert visit(client, base, {**settings, 'port': unavailable.getsockname()[1]}, path=path)[0] == 303
            assert visit(client, base, test_action, path=path)[0] == 303
            result = run()
            _, body, _ = visit(client, base, path=path)
            check('failed connection reports a safe error and does not retry automatically',
                  result['smtp_test'] == 'failed' and result['smtp_test_error'] == 'smtp_unavailable'
                  and 'The SMTP connection failed.' in body and 'smtp_test' not in run())

        assert visit(client, base, settings, path=path)[0] == 303
        assert visit(client, base, test_action, path=path)[0] == 303
        state_path.write_text(json.dumps({**state(), 'status': 'sending'}))
        result = run()
        _, body, _ = visit(client, base, path=path)
        check('interrupted test reports an unknown result without repeating the transmission',
              result['smtp_test_error'] == 'result_unknown' and len(messages()) == 1
              and 'The test result could not be confirmed.' in body
              and visit(browser(), base, path='/formstead/storage/smtp-test.json')[0] == 404)

        assert visit(client, base, test_action, path=path)[0] == 303
        pending = state()
        check('switching to Polish keeps the queued SMTP test valid',
              visit(client, base, {'action': 'save_language', 'csrf': token, 'language': 'pl'})[0] == 303
              and state() == pending)
        result = run('--run-cron')['tasks']['notifications']
        polish_messages = [message for message in messages() if pending['id'] in message['MessageID']]
        check('the combined cron sends the queued test in Polish',
              result['smtp_test'] == 'sent' and result['notification_run'] == 'disabled'
              and len(polish_messages) == 1 and polish_messages[0]['Subject'] == 'Formstead — e-mail testowy'
              and polish_messages[0]['To'][0]['Address'] == 'default@example.test')
        polish_message = mailpit(f"message/{polish_messages[0]['ID']}")
        check('Polish test email contains the panel link without submission content',
              'To wiadomość testowa wysłana przez Formstead.' in polish_message['Text']
              and f'{base}/?view=smtp' in polish_message['Text'] and 'private submission' not in polish_message['Text']
              and sql('SELECT * FROM fs_submissions') == submissions and sql('SELECT * FROM fs_notification_jobs') == queue)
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
