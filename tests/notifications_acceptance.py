#!/usr/bin/env python3
"""Exercise atomic notification enqueue on a disposable database."""
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from urllib import error, request
import json
import os
import re
import signal
import tempfile
import zipfile

from support import archive, browser, check, checks, csrf, fresh_form, serve, sql, visit


def submit(url, key, message='Zgłoszenie testowe', website=''):
    data = json.dumps({'fields': {'message': message}, 'website': website}).encode()
    req = request.Request(url, data=data, headers={
        'Content-Type': 'application/json', 'Idempotency-Key': key, 'Origin': 'https://site.example.test',
    }, method='POST')
    try:
        response = request.urlopen(req, timeout=12)
    except error.HTTPError as failure:
        response = failure
    with response:
        return response.status, json.load(response)


def totals():
    return tuple(sql(f'SELECT COUNT(*) AS total FROM {table}')[0]['total']
                 for table in ('fs_submissions', 'fs_submission_keys', 'fs_notification_jobs'))


if sql('SHOW TABLES'):
    raise SystemExit('Notification acceptance requires a dedicated empty database.')

processes, logs = [], []
with tempfile.TemporaryDirectory(prefix='formstead-notifications-') as directory:
    folder = Path(directory)
    with zipfile.ZipFile(archive) as package:
        package.extractall(folder)
    try:
        base = serve(folder, processes, logs)
        client = browser()
        setup = fresh_form(client, base)
        assert visit(client, base, setup)[0] == 303
        _, body, _ = visit(client, base)
        assert visit(client, base, {
            'action': 'login', 'csrf': csrf(body), 'email': setup['email'], 'password': setup['password'],
        })[0] == 303
        _, body, _ = visit(client, base, path='/?view=edit')
        assert visit(client, base, {
            'action': 'form_save', 'csrf': csrf(body), 'name': 'Kontakt', 'origins': 'https://site.example.test',
            'active': '1', 'revision': '0', 'fields[0][name]': 'message', 'fields[0][label]': 'Wiadomość',
            'fields[0][type]': 'textarea', 'fields[0][required]': '1', 'fields[0][max_length]': '200',
        }, path='/?view=edit')[0] == 303
        forms = sql('SELECT * FROM fs_forms')
        url = f"{base}/f/{forms[0]['public_id']}"
        historical = submit(url, 'historical')
        assert historical[0] == 201
        storage = folder / 'formstead/storage'
        check('delivery is off by default', totals() == (1, 1, 0))

        flag = storage / 'notifications.json'
        disabled = submit(url, 'absent')
        check('missing opt-in file accepts submissions with no job', disabled[0] == 201 and totals() == (2, 2, 0))
        flag.write_text(json.dumps({'enabled': 'true'}))
        check('non-boolean flag leaves notifications disabled', submit(url, 'bad-flag')[0] == 201 and totals() == (3, 3, 0))

        flag.write_text(json.dumps({'enabled': True}))
        check('old receipt is reused after enabling and gets no job', submit(url, 'historical') == historical and totals() == (3, 3, 0))
        check('honeypot after enabling leaves queues and keys untouched',
              submit(url, 'bot', website='https://bot.example.test')[0] == 201 and totals() == (3, 3, 0))
        first = submit(url, 'enabled')
        job = sql('SELECT j.*, s.receipt FROM fs_notification_jobs j JOIN fs_submissions s ON s.id = j.submission_id')[0]
        check('opt-in writes one pending job without loading SMTP credentials', first[0] == 201 and totals() == (4, 4, 1)
              and job['receipt'] == first[1]['receipt'] and job['status'] == 'pending' and job['attempts'] == 0
              and job['locked_until'] is None and job['finished_at'] is None and job['last_error'] is None)

        sql('DELETE FROM fs_submission_limits')
        with ThreadPoolExecutor(max_workers=6) as pool:
            responses = list(pool.map(lambda _: submit(url, 'parallel'), range(6)))
        check('parallel same-key sends share one receipt and one job',
              all(response == responses[0] for response in responses) and responses[0][0] == 201 and totals() == (5, 5, 2))

        sql("CREATE TRIGGER reject_notification BEFORE INSERT ON fs_notification_jobs FOR EACH ROW "
            "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic queue failure'")
        try:
            failed, body = submit(url, 'retry-after-failure')
            check('queue insert failure rolls back the submission and idempotency key',
                  failed == 503 and body['code'] == 'unavailable' and totals() == (5, 5, 2))
        finally:
            sql('DROP TRIGGER reject_notification')
        check('same key succeeds once after queue insert recovers',
              submit(url, 'retry-after-failure')[0] == 201 and totals() == (6, 6, 3))

        detail = f"/?view=inbox&id={job['submission_id']}"
        _, body, _ = visit(client, base, path=detail)
        status, _, _ = visit(client, base, {'action': 'delete_submission', 'csrf': csrf(body)}, path=detail)
        check('inbox deletion cascades to queue and keeps the idempotency key',
              status == 303 and totals() == (5, 6, 2) and submit(url, 'enabled') == first and totals() == (5, 6, 2))
        flag.write_text(json.dumps({'enabled': False}))
        sql('DELETE FROM fs_submission_limits')
        check('turning off notifications stops new jobs and preserves the backlog',
              submit(url, 'off')[0] == 201 and totals() == (6, 7, 2))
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
