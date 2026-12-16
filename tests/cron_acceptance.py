#!/usr/bin/env python3
"""Exercise the consolidated cron after updating a disposable retention installation."""

from contextlib import contextmanager
from datetime import datetime, timedelta, timezone
from pathlib import Path
from urllib import request
from html import unescape
import json
import os
import re
import shlex
import signal
import subprocess
import tempfile
import zipfile

from support import archive, browser, check, checks, csrf, fresh_form, package_manifest, serve, sql, visit


def messages():
    endpoint = f"http://127.0.0.1:{os.environ['FORMSTEAD_TEST_MAILPIT_PORT']}/api/v1/messages"
    with request.urlopen(endpoint, timeout=8) as response:
        return json.load(response)['messages'] or []


@contextmanager
def hold_lock(folder, purpose):
    code = r'''
require $argv[1] . '/formstead/src/bootstrap.php';
$configuration = Formstead\configuration();
$pdo = Formstead\database($configuration);
$name = $argv[2] === 'installation' ? Formstead\installationLockName($configuration)
    : 'formstead-submissions-' . substr(hash('sha256', $configuration['database']['name']), 0, 40);
$query = $pdo->prepare('SELECT GET_LOCK(?, 0)');
$query->execute([$name]);
if ((int) $query->fetchColumn() !== 1) {
    exit(1);
}
echo "ready\n";
fgets(STDIN);
'''
    with subprocess.Popen(['php', '-r', code, str(folder), purpose], stdin=subprocess.PIPE,
                          stdout=subprocess.PIPE, text=True) as process:
        assert process.stdout.readline().strip() == 'ready'
        try:
            yield
        finally:
            process.communicate('\n', timeout=6)


if sql('SHOW TABLES') or messages():
    raise SystemExit('Cron acceptance requires a dedicated empty database and mailbox.')

processes, logs = [], []
target = package_manifest(archive)
with tempfile.TemporaryDirectory(prefix='formstead-cron-') as directory:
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
        storage = folder / 'formstead/storage'
        configuration = (storage / 'config.php').read_bytes()
        retention_report = storage / 'retention-cron.json'
        check_report = storage / 'cron-status.json'
        smtp_report = storage / 'notifications-cron.json'

        sql("INSERT INTO fs_forms (public_id, name, definition, allowed_origins, created_at, updated_at) "
            "VALUES (REPEAT('a',8), 'Kontakt', '[]', '[]', UTC_TIMESTAMP(), UTC_TIMESTAMP())")

        def submission(age, *, enqueue=True):
            sql("INSERT INTO fs_submissions (form_id, receipt, values_json, fields_snapshot, form_revision, created_at) "
                f"VALUES (1, REPLACE(UUID(),'-',''), '{{}}', '[]', 1, UTC_TIMESTAMP() - INTERVAL {age} DAY)")
            submission_id = sql('SELECT MAX(id) AS id FROM fs_submissions')[0]['id']
            if enqueue:
                sql("INSERT INTO fs_notification_jobs (submission_id, status, attempts, available_at) "
                    f"VALUES ({submission_id}, 'pending', 0, UTC_TIMESTAMP())")
            return submission_id

        def add_expired_state(key):
            sql("INSERT INTO fs_submission_keys (form_id, request_key, payload_hash, receipt, expires_at) "
                f"VALUES (1, '{key}', REPEAT('f',64), REPEAT('e',32), UTC_TIMESTAMP() - INTERVAL 1 DAY)")
            sql("INSERT INTO fs_submission_limits (bucket, attempts, window_started, expires_at) "
                f"VALUES (SHA2('{key}',256), 1, 1, UTC_TIMESTAMP() - INTERVAL 1 DAY)")

        def ids():
            return [row['id'] for row in sql('SELECT id FROM fs_submissions ORDER BY id')]

        old = submission(3)
        add_expired_state('initial-expired')
        sql("INSERT INTO fs_submission_keys (form_id, request_key, payload_hash, receipt, expires_at) "
            "VALUES (1, 'valid', REPEAT('f',64), REPEAT('e',32), UTC_TIMESTAMP() + INTERVAL 1 DAY)")
        status, body, _ = visit(client, base)
        command = re.search(r'<pre><code>([^<]+)</code></pre>', body)
        check('panel shows the one-command schedule and current version',
              status == 200 and target['version'] in body and 'every 5 minutes' in body
              and command and shlex.split(unescape(command[1])) == [
                  'php', str(folder.resolve() / 'formstead/bin/formstead'), '--run-cron'])
        token = csrf(body)

        def post(action, path='/?view=retention', **data):
            return visit(client, base, {'action': action, 'csrf': token, **data}, path=path)

        def run(command='--run-cron'):
            result = subprocess.run(['php', str(folder / 'formstead/bin/formstead'), command],
                                    capture_output=True, text=True, timeout=25)
            assert not re.search(r'PHP (Warning|Fatal error|Deprecated|Parse error)', result.stderr), result.stderr
            return result.returncode, json.loads(result.stdout)

        def enable_retention():
            status, body, _ = post('preview_retention', days='1')
            assert status == 200
            match = re.search(r'name="preview_token" value="([a-f0-9]+)"', body)
            assert match and post('enable_retention', preview_token=match[1])[0] == 303

        exit_code, result = run()
        tasks = result['tasks']
        check('combined cron reports every operation, preserves paused retention and removes only expired request state',
              exit_code == 0 and result['cron_run'] == 'completed'
              and tasks['check']['schema_version'] == target['schema'] and check_report.is_file()
              and tasks['prune_submissions'] == {'status': 'completed', 'expired_keys_removed': 1, 'expired_limits_removed': 1}
              and tasks['retention']['retention_run'] == 'paused' and not retention_report.exists()
              and tasks['notifications']['notification_run'] == 'disabled' and smtp_report.is_file()
              and ids() == [old] and sql('SELECT request_key FROM fs_submission_keys') == [{'request_key': 'valid'}])

        assert post('save_retention', days='1')[0] == 303
        enable_retention()
        now = datetime.now(timezone.utc)
        recent = now.strftime('%Y-%m-%d %H:%M:%S')
        old_date = (now - timedelta(hours=25)).strftime('%Y-%m-%d %H:%M:%S')

        def set_report(checked_at, state='completed'):
            retention_report.write_text(json.dumps({
                'retention_run': state, 'checked_at': checked_at, 'last_started_at': checked_at, 'cutoff': '2000-01-01 00:00:00', 'deleted': 0,
            }))

        set_report(recent)
        before = retention_report.read_bytes()
        check('recent manual retention run counts towards the daily interval',
              run()[1]['tasks']['retention']['retention_run'] == 'not_due'
              and retention_report.read_bytes() == before and ids() == [old])

        set_report(old_date)
        snapshots = {path: path.read_bytes() for path in (check_report, retention_report, smtp_report)}
        marker = storage / 'update-state.json'
        marker.write_text('{}')
        exit_code, result = run()
        marker.unlink()
        check('maintenance skips the entire cron without updating reports or deleting data',
              exit_code == 0 and result['cron_run'] == 'maintenance' and ids() == [old]
              and all(path.read_bytes() == content for path, content in snapshots.items()))
        with hold_lock(folder, 'installation'):
            exit_code, result = run()
        check('a busy installation lock leaves the due job eligible for the next invocation',
              exit_code == 0 and result['cron_run'] == 'busy' and ids() == [old]
              and all(path.read_bytes() == content for path, content in snapshots.items()))

        add_expired_state('smtp-failure')
        (storage / 'notifications.json').write_text('{"enabled":true}')
        exit_code, result = run()
        tasks = result['tasks']
        check('due retention, pruning and the check complete despite an SMTP configuration error',
              exit_code == 1 and result['cron_run'] == 'failed' and tasks['check']['status'] == 'completed'
              and tasks['prune_submissions']['expired_keys_removed'] == 1
              and tasks['notifications']['notification_run'] == 'configuration_error'
              and tasks['retention']['retention_run'] == 'completed' and tasks['retention']['deleted'] == 1
              and not ids() and sql('SELECT submission_id FROM fs_notification_jobs') == [])
        started = tasks['retention']['last_started_at']
        next_old = submission(3)
        before = retention_report.read_bytes()
        check('a second invocation in the same 24 hours leaves newly eligible fixtures and the report intact',
              run()[1]['tasks']['retention']['retention_run'] == 'not_due'
              and ids() == [next_old] and retention_report.read_bytes() == before)

        set_report(started, 'running')
        check('an interrupted run counts towards the daily interval',
              run()[1]['tasks']['retention']['retention_run'] == 'not_due' and ids() == [next_old])
        assert post('pause_retention')[0] == 303
        status, report = run('--apply-retention')
        check('a manual paused check preserves the recorded start time',
              status == 0 and report['retention_run'] == 'paused' and report['last_started_at'] == started)
        enable_retention()
        check('re-enabling retention retains the daily interval',
              run()[1]['tasks']['retention']['retention_run'] == 'not_due' and ids() == [next_old])

        smtp = '/?view=smtp'
        assert post('save_smtp', path=smtp, host='127.0.0.1', port=os.environ['FORMSTEAD_TEST_SMTP_PORT'],
                    security='none', username='', password='', **{'from': 'sender@example.test', 'to': 'inbox@example.test'})[0] == 303
        assert post('enable_smtp', path=smtp)[0] == 303
        active = submission(0)
        set_report(old_date)
        exit_code, result = run()
        tasks = result['tasks']
        received = messages()
        check('due retention cancels the old queued message before SMTP delivers the fresh one',
              exit_code == 0 and tasks['retention']['deleted'] == 1 and tasks['notifications']['sent'] == 1
              and ids() == [active] and len(received) == 1 and received[0]['Subject'] == f'Formstead — new submission #{active}')

        another = submission(0)
        with hold_lock(folder, 'prune'):
            exit_code, result = run()
        tasks = result['tasks']
        check('a failed prune is reported separately and the SMTP worker still delivers its message',
              exit_code == 1 and result['cron_run'] == 'failed' and tasks['prune_submissions']['status'] == 'failed'
              and tasks['retention']['retention_run'] == 'not_due' and tasks['notifications']['sent'] == 1
              and any(mail['Subject'] == f'Formstead — new submission #{another}' for mail in messages()))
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
