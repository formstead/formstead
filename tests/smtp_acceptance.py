#!/usr/bin/env python3
"""Verify the installed SMTP worker against Mailpit and controlled local SMTP failures."""
from contextlib import contextmanager
from pathlib import Path
from urllib import request
import json
import os
import re
import signal
import socket
import socketserver
import subprocess
import tempfile
import threading
import zipfile

from support import archive, browser, check, checks, csrf, fresh_form, serve, sql, visit


def submit(endpoint, key):
    data = json.dumps({'fields': {'message': 'Treść poufna żółć — wyłącznie w skrzynce'}}).encode()
    req = request.Request(endpoint, data=data, headers={
        'Content-Type': 'application/json', 'Origin': 'https://site.example.test', 'Idempotency-Key': key,
    })
    with request.urlopen(req, timeout=10) as response:
        assert response.status == 201
        receipt = json.load(response)['receipt']
    return sql(f"SELECT id, receipt FROM fs_submissions WHERE receipt='{receipt}'")[0]


def job(row):
    rows = sql(f"SELECT * FROM fs_notification_jobs WHERE submission_id={row['id']}")
    return rows[0] if rows else None


def make_ready(row):
    sql(f"UPDATE fs_notification_jobs SET available_at=UTC_TIMESTAMP() WHERE submission_id={row['id']}")


def mailpit(path='messages'):
    with request.urlopen(f"http://127.0.0.1:{os.environ['FORMSTEAD_TEST_MAILPIT_PORT']}/api/v1/{path}", timeout=5) as response:
        return json.load(response)


def messages_for(row):
    message_id = f"formstead-{row['receipt']}@formstead.invalid"
    return [message for message in mailpit()['messages'] if message_id in message['MessageID']]


def run(worker, exit_code=0):
    result = subprocess.run(worker, text=True, capture_output=True, timeout=25)
    assert result.returncode == exit_code, (result.returncode, result.stdout, result.stderr)
    assert not re.search(r'PHP (Warning|Fatal error|Deprecated|Parse error)', result.stderr), result.stderr
    assert 'receiver@example.test' not in result.stderr and 'Treść poufna' not in result.stderr
    return json.loads(result.stdout) if result.stdout else {}


def smtp_settings(storage, base, port, *, host='127.0.0.1'):
    entries = {'panel_url': base, 'port': port, 'host': host, 'security': 'none',
               'from': 'sender@example.test', 'to': 'receiver@example.test'}
    (storage / 'smtp.json').write_text(json.dumps(entries))


class ControlledSmtp(socketserver.StreamRequestHandler):
    def handle(self):
        self.request.settimeout(5)
        self.server.connected.set()
        self.server.resume.wait(timeout=4)
        self.wfile.write(b'220 local SMTP fixture\r\n')
        while line := self.rfile.readline():
            command = line.split(maxsplit=1)[0].upper()
            if command == b'QUIT':
                self.wfile.write(b'221 bye\r\n')
                return
            if command == b'RCPT' and self.server.rejection is not None:
                self.wfile.write(f'{self.server.rejection} deliberate rejection\r\n'.encode())
            elif command == b'DATA':
                self.wfile.write(b'354 content follows\r\n')
                while part := self.rfile.readline():
                    if part == b'.\r\n':
                        break
                if self.server.drop_result:
                    return
                self.wfile.write(b'250 accepted\r\n')
            else:
                self.wfile.write(b'250 OK\r\n')


@contextmanager
def controlled_smtp(*, rejection=None, wait=False, drop_result=False):
    with socketserver.ThreadingTCPServer(('127.0.0.1', 0), ControlledSmtp) as server:
        server.daemon_threads = True
        server.rejection = rejection
        server.drop_result = drop_result
        server.connected = threading.Event()
        server.resume = threading.Event()
        if not wait:
            server.resume.set()
        thread = threading.Thread(target=server.serve_forever, daemon=True)
        thread.start()
        try:
            yield server
        finally:
            server.resume.set()
            server.shutdown()
            thread.join(timeout=3)


if sql('SHOW TABLES') or mailpit()['total']:
    raise SystemExit('SMTP acceptance requires a dedicated empty database and Mailpit inbox.')

smtp_port = int(os.environ['FORMSTEAD_TEST_SMTP_PORT'])
processes, logs = [], []
with tempfile.TemporaryDirectory(prefix='formstead-smtp-') as directory:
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
        _, body, _ = visit(client, base, path='/?view=edit')
        assert visit(client, base, {
            'action': 'form_save', 'csrf': csrf(body), 'name': 'Kontakt', 'origins': 'https://site.example.test',
            'active': '1', 'revision': '0', 'fields[0][name]': 'message', 'fields[0][label]': 'Wiadomość',
            'fields[0][type]': 'textarea', 'fields[0][required]': '1', 'fields[0][max_length]': '200',
        }, path='/?view=edit')[0] == 303
        public_id = sql('SELECT public_id FROM fs_forms')[0]['public_id']
        endpoint = f'{base}/f/{public_id}'
        storage = folder / 'formstead/storage'
        flag = storage / 'notifications.json'
        flag.write_text('{"enabled":true}')
        first = submit(endpoint, 'first')
        original_job = job(first)
        worker = ['php', str(folder / 'formstead/bin/formstead'), '--send-notifications']
        flag.write_text('{"enabled":false}')
        check('disabled cron preserves backlog and new submissions still work',
              run(worker)['notification_run'] == 'disabled' and job(first) == original_job
              and job(submit(endpoint, 'while-disabled')) is None)
        flag.write_text('{"enabled":true}')
        check('missing configuration reports its code without consuming attempts',
              run(worker, 1)['error_code'] == 'smtp_config' and job(first) == original_job)
        smtp_settings(storage, base, smtp_port, host='mail.example.test')
        check('plain SMTP configuration is confined to loopback',
              run(worker, 1)['notification_run'] == 'configuration_error' and job(first) == original_job)

        smtp_settings(storage, base, smtp_port)
        state = storage / 'update-state.json'
        state.write_text('{}')
        try:
            check('cron skips maintenance markers', run(worker)['notification_run'] == 'maintenance' and job(first) == original_job)
        finally:
            state.unlink()

        check('real Mailpit accepts a queued message', run(worker)['sent'] == 1 and job(first)['status'] == 'sent')
        captured = messages_for(first)
        assert len(captured) == 1
        mail = mailpit(f"message/{captured[0]['ID']}")
        check('worker sends an English notification with only the number and private link',
              mail['Subject'] == f"Formstead — new submission #{first['id']}"
              and f"Submission #{first['id']} was received." in mail['Text']
              and f"{base}/?view=inbox&id={first['id']}" in mail['Text']
              and 'Treść poufna' not in mail['Text'] and mail['To'][0]['Address'] == 'receiver@example.test')
        status, detail, _ = visit(client, base, path=f"/?view=inbox&id={first['id']}")
        _, overview, _ = visit(client, base)
        check('admin sees accepted state and last completed cron', status == 200 and 'Accepted by SMTP' in detail
              and 'Last successful delivery run' in overview and 'receiver@example.test' not in overview
              and json.loads((storage / 'notifications-cron.json').read_text())['sent'] == 1)

        down = submit(endpoint, 'offline')
        with socket.socket() as closed:
            closed.bind(('127.0.0.1', 0))
            smtp_settings(storage, base, closed.getsockname()[1])
            check('connection failure schedules a retry without losing the submission',
                  run(worker)['retried'] == 1 and job(down)['last_error'] == 'smtp_unavailable')
        delay = sql(f"SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), available_at) AS delay "
                    f"FROM fs_notification_jobs WHERE submission_id={down['id']}")[0]['delay']
        check('first transient failure waits five minutes', job(down)['attempts'] == 1 and 295 <= delay <= 300)
        smtp_settings(storage, base, smtp_port)
        check('future retry is skipped until eligible', run(worker)['sent'] == 0 and job(down)['attempts'] == 1)
        make_ready(down)
        check('restored SMTP completes the retry', run(worker)['sent'] == 1 and job(down)['attempts'] == 2 and len(messages_for(down)) == 1)

        rejected = submit(endpoint, 'rejected')
        with controlled_smtp(rejection=550) as mock:
            smtp_settings(storage, base, mock.server_address[1])
            check('SMTP 550 is final and displayed without raw reply',
                  run(worker)['failed'] == 1 and job(rejected)['last_error'] == 'smtp_rejected')
        path = f"/?view=inbox&id={rejected['id']}"
        _, body, _ = visit(client, base, path=path)
        post = {'csrf': csrf(body), 'action': 'retry_notification'}
        check('manual retry requires authentication and CSRF',
              'Retry notification' in body
              and visit(browser(), base, post, path=path)[0] == 403
              and visit(client, base, {**post, 'csrf': 'wrong'}, path=path)[0] == 403)
        check('manual retry requeues a failed delivery once',
              visit(client, base, post, path=path)[0] == 303
              and visit(client, base, post, path=path)[0] == 409
              and job(rejected)['status'] == 'pending' and job(rejected)['attempts'] == 0)
        smtp_settings(storage, base, smtp_port)
        assert run(worker)['sent'] == 1

        temporary = submit(endpoint, 'temporary')
        with controlled_smtp(rejection=450) as mock:
            smtp_settings(storage, base, mock.server_address[1])
            assert run(worker)['retried'] == 1
            make_ready(temporary)
            assert run(worker)['retried'] == 1
            delay = sql(f"SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), available_at) AS delay "
                        f"FROM fs_notification_jobs WHERE submission_id={temporary['id']}")[0]['delay']
            check('second SMTP 450 waits fifteen minutes', job(temporary)['last_error'] == 'smtp_temporary'
                  and job(temporary)['attempts'] == 2 and 895 <= delay <= 900)
            make_ready(temporary)
            check('third transient failure stops automatic retry', run(worker)['failed'] == 1
                  and job(temporary)['status'] == 'failed' and job(temporary)['attempts'] == 3)

        overlap = submit(endpoint, 'overlap')
        with controlled_smtp(wait=True) as mock:
            smtp_settings(storage, base, mock.server_address[1])
            active = subprocess.Popen(worker, text=True, stdout=subprocess.PIPE, stderr=subprocess.PIPE)
            try:
                assert mock.connected.wait(5)
                check('concurrent cron skips the running worker', run(worker)['notification_run'] == 'busy'
                      and job(overlap)['attempts'] == 1 and job(overlap)['status'] == 'sending')
            finally:
                mock.resume.set()
                out, err = active.communicate(timeout=15)
                assert active.returncode == 0 and json.loads(out)['sent'] == 1, (out, err)

        drop = submit(endpoint, 'dropped-after-data')
        with controlled_smtp(drop_result=True) as mock:
            smtp_settings(storage, base, mock.server_address[1])
            check('missing final DATA reply remains eligible with an unknown outcome',
                  run(worker)['retried'] == 1 and job(drop)['last_error'] == 'result_unknown')
        smtp_settings(storage, base, smtp_port)
        make_ready(drop)
        assert run(worker)['sent'] == 1

        uncertain = submit(endpoint, 'result-lost')
        sql("CREATE TRIGGER reject_notification_result BEFORE UPDATE ON fs_notification_jobs FOR EACH ROW "
            "BEGIN IF NEW.status = 'sent' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic persistence failure'; END IF; END")
        try:
            run(worker, 1)
            check('failure to record SMTP acceptance leaves a recoverable lease',
                  job(uncertain)['status'] == 'sending' and len(messages_for(uncertain)) == 1)
        finally:
            sql('DROP TRIGGER reject_notification_result')
        _, status_page, _ = visit(client, base)
        queued = job(uncertain)
        check('changing the installation language preserves the waiting notification job',
              visit(client, base, {'action': 'save_language', 'csrf': csrf(status_page), 'language': 'pl'})[0] == 303
              and job(uncertain) == queued)
        sql(f"UPDATE fs_notification_jobs SET locked_until = UTC_TIMESTAMP() - INTERVAL 20 MINUTE WHERE submission_id={uncertain['id']}")
        recovery = run(worker)
        captures = messages_for(uncertain)
        check('recovery reuses the original Message-ID after a lost state update',
              recovery['recovered'] == 1 and recovery['sent'] == 1 and job(uncertain)['attempts'] == 2
              and len(captures) == 2 and captures[0]['MessageID'] == captures[1]['MessageID']
              and uncertain['receipt'] in captures[0]['MessageID'])
        subjects = {capture['Subject']: capture['ID'] for capture in captures}
        polish_subject = f"Formstead — nowe zgłoszenie nr {uncertain['id']}"
        check('retry uses the new installation language without exposing submission details',
              set(subjects) == {f"Formstead — new submission #{uncertain['id']}", polish_subject})
        polish_mail = mailpit(f"message/{subjects[polish_subject]}")
        check('Polish notification includes only the submission number and private link',
              f"Otrzymano zgłoszenie nr {uncertain['id']}." in polish_mail['Text']
              and f"{base}/?view=inbox&id={uncertain['id']}" in polish_mail['Text']
              and 'Treść poufna' not in polish_mail['Text'])

        exhausted = submit(endpoint, 'crash-last-attempt')
        sql("UPDATE fs_notification_jobs SET status='sending', attempts=3, lock_token=REPEAT('0',32), "
            f"locked_until=UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE submission_id={exhausted['id']}")
        recovery = run(worker)
        check('expired final lease stops without sending again', recovery['recovered'] == 1
              and recovery['sent'] == 0 and job(exhausted)['status'] == 'failed'
              and job(exhausted)['last_error'] == 'result_unknown' and messages_for(exhausted) == [])

        sql('DELETE FROM fs_submission_limits')
        deleted = submit(endpoint, 'deleted')
        path = f"/?view=inbox&id={deleted['id']}"
        _, body, _ = visit(client, base, path=path)
        check('deleting a queued submission cancels delivery',
              visit(client, base, {'action': 'delete_submission', 'csrf': csrf(body)}, path=path)[0] == 303
              and job(deleted) is None and run(worker)['sent'] == 0 and messages_for(deleted) == [])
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
