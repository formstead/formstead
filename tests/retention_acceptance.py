#!/usr/bin/env python3
"""Verify retention settings, previews and bounded deletion on a disposable database."""

from datetime import datetime, timedelta
from pathlib import Path
from urllib import request
import json
import os
import re
import signal
import subprocess
import tempfile
import time
import zipfile

from support import archive, browser, check, checks, csrf, fixture_sequence, fresh_form, package_manifest, serve, sql, visit


def metric(body, label):
    match = re.search(r'<dt>' + re.escape(label) + r'</dt><dd>([^<]+)</dd>', body)
    assert match, label
    return match[1]


if sql('SHOW TABLES'):
    raise SystemExit('Retention acceptance requires a dedicated empty database.')

target = package_manifest(archive)
target_schema = target['schema']
processes, logs = [], []
retention = '/?view=retention'
paused = 'Retention is paused. Automatic deletion is disabled.'
deliveries_label = 'Related deliveries pending or in progress'

with tempfile.TemporaryDirectory(prefix='formstead-retention-') as directory:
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
        settings = storage / 'retention.json'
        settings_path = '/formstead/storage/retention.json'

        sql("INSERT INTO fs_forms (public_id, name, active, definition, allowed_origins, created_at, updated_at) "
            f"VALUES (REPEAT('a',8), 'Kontakt', 1, '[]', '[]', UTC_TIMESTAMP(), UTC_TIMESTAMP()), "
            f"(REPEAT('b',8), 'Archiwum', 0, '[]', '[]', UTC_TIMESTAMP(), UTC_TIMESTAMP())")

        def seed(form_id, date_sql, job=None):
            sql("INSERT INTO fs_submissions (form_id, receipt, values_json, fields_snapshot, form_revision, created_at) "
                f"VALUES ({form_id}, REPLACE(UUID(),'-',''), '{{\"legacy\":\"Prywatna treść testowa\"}}', '[]', 1, {date_sql})")
            if job:
                sql("INSERT INTO fs_notification_jobs (submission_id, status, attempts, available_at) "
                    f"SELECT MAX(id), '{job}', 1, UTC_TIMESTAMP() + INTERVAL 1 DAY FROM fs_submissions")

        seed(1, 'UTC_TIMESTAMP() - INTERVAL 31 DAY', 'pending')
        seed(2, 'UTC_TIMESTAMP() - INTERVAL 32 DAY', 'sending')
        seed(1, 'UTC_TIMESTAMP() - INTERVAL 33 DAY', 'sent')
        seed(1, 'UTC_TIMESTAMP() - INTERVAL 34 DAY', 'failed')
        seed(2, 'UTC_TIMESTAMP() - INTERVAL 35 DAY')
        seed(1, 'UTC_TIMESTAMP() - INTERVAL 3 DAY', 'pending')
        seed(2, 'UTC_TIMESTAMP() - INTERVAL 2 DAY')

        def database_state():
            return (sql('SELECT * FROM fs_submissions ORDER BY id'),
                    sql('SELECT * FROM fs_notification_jobs ORDER BY submission_id'),
                    sql('SELECT * FROM fs_forms ORDER BY id'))

        before = database_state()

        status, body, headers = visit(client, base, path=retention)
        check('retention starts paused',
              status == 200 and headers['Cache-Control'] == 'no-store' and paused in body and target['version'] in body
              and f'value="" aria-describedby="retention-scope"' in body
              and 'Preview results' not in body
              and sql('SELECT schema_version FROM fs_installation')[0]['schema_version'] == target_schema)

        def settings_unchanged():
            return not settings.exists()

        cron = ['php', str(folder / 'formstead/bin/formstead'), '--apply-retention']
        report_path = storage / 'retention-cron.json'
        def run():
            command = subprocess.run(cron, capture_output=True, text=True, timeout=18)
            return command.returncode, json.loads(command.stdout)
        check('cron is a no-op by default even with an old saved period and eligible rows',
              run()[1]['retention_run'] == 'paused' and settings_unchanged() and database_state() == before)
        index = sql("SHOW INDEX FROM fs_submissions WHERE Key_name='retention_age'")
        check('schema has the ordered retention index', [part['Column_name'] for part in index] == ['created_at', 'id'])
        token = csrf(body)
        status, body, _ = visit(client, base, path='/?view=inbox')
        check('existing inbox links to retention and still offers CSV export',
              status == 200 and 'href="/?view=retention">Submission retention' in body and 'Export CSV' in body)

        def post(action, days='30', **changes):
            return visit(client, base, {'csrf': token, 'action': action, 'days': days, **changes}, path=retention)

        check('anonymous and wrong-CSRF requests cannot preview or write retention settings',
              visit(browser(), base, path=retention)[0] == 403
              and all(visit(browser(), base, {'csrf': token, 'action': action, 'days': 30}, path=retention)[0] == 403
                      and post(action, csrf='wrong')[0] == 403 for action in ('save_retention', 'preview_retention'))
              and settings_unchanged())
        status, body, _ = visit(client, base, path=retention + '&action=save_retention&days=30')
        check('GET action parameters cannot save the period',
              status == 200 and settings_unchanged() and f'value="" aria-describedby="retention-scope"' in body)
        status, body, _ = post('preview_retention')
        calculated = datetime.strptime(metric(body, 'Calculated at'), '%Y-%m-%d %H:%M:%S UTC')
        cutoff = datetime.strptime(metric(body, 'Submissions received before'), '%Y-%m-%d %H:%M:%S UTC')
        check('preview date is exactly 30 days of 24 hours earlier in UTC',
              status == 200 and calculated - cutoff == timedelta(days=30))
        check('preview counts existing submissions across active and inactive forms and pending or sending jobs only',
              metric(body, 'Submissions subject to retention') == '5' and metric(body, deliveries_label) == '2'
              and 'Prywatna treść testowa' not in body)
        check('preview leaves the database and previous settings intact',
              database_state() == before and settings_unchanged())
        status, body, _ = post('preview_retention', '60')
        check('older cutoff can return a zero count for both submissions and deliveries',
              status == 200 and metric(body, 'Submissions subject to retention') == '0' and metric(body, deliveries_label) == '0')

        for value in ('', '0', '-1', '1.5', '1e2', '999999999999999999999'):
            check(f'invalid period {value!r} does not preview or save',
                  post('preview_retention', value)[0] == 422 and post('save_retention', value)[0] == 422
                  and settings_unchanged())
        check('array input cannot write retention settings',
              post('save_retention', **{'days[]': '30'}, days='')[0] == 422 and settings_unchanged())
        check('activation request without a matching preview is rejected',
              post('enable_retention')[0] == 422 and settings_unchanged())

        status, _, headers = post('save_retention')
        saved_settings = json.loads(settings.read_text())
        check('save stores the period with retention paused in a private file and redirects',
              status == 303 and headers['Location'] == retention and saved_settings['days'] == 30
              and not saved_settings.get('enabled')
              and settings.stat().st_mode & 0o777 == 0o600 and visit(client, base, path=settings_path)[0] == 404)
        status, body, _ = visit(client, base, path=retention)
        check('saved value persists while retention stays paused',
              status == 200 and paused in body and 'The retention period was saved.' in body
              and 'value="30" aria-describedby="retention-scope"' in body)
        previous = settings.read_bytes(), settings.stat().st_mtime_ns
        assert post('preview_retention', '60')[0] == 200
        _, body, _ = visit(client, base, path=retention)
        check('preview of a new period does not change the previously saved setting or any data',
              'value="30" aria-describedby="retention-scope"' in body
              and previous == (settings.read_bytes(), settings.stat().st_mtime_ns) and database_state() == before)

        seed(1, "'2000-01-01 11:59:59'", 'pending')
        seed(1, "'2000-01-01 12:00:00'", 'sending')
        seed(2, "'2000-01-01 12:00:01'", 'pending')
        before_boundary = database_state()
        fixed_clock = r'''
require $argv[1] . '/formstead/src/bootstrap.php';
require $argv[1] . '/formstead/src/retention.php';
$pdo = Formstead\database(Formstead\configuration());
$now = new DateTimeImmutable('2000-01-02T12:00:00Z');
echo json_encode(Formstead\retentionPreview($pdo, 1, $now), JSON_THROW_ON_ERROR);
'''
        result = json.loads(subprocess.check_output(['php', '-r', fixed_clock, str(folder)], text=True))
        check('second immediately before cutoff counts while exact cutoff and second after remain excluded',
              result == {'submissions': 1, 'deliveries': 1, 'calculated_at': '2000-01-02 12:00:00',
                         'cutoff': '2000-01-01 12:00:00'} and database_state() == before_boundary)
        def preview_token(days):
            status, body, _ = post('preview_retention', str(days))
            assert status == 200
            match = re.search(r'name="preview_token" value="([a-f0-9]+)"', body)
            return match[1] if match else None
        stale = preview_token(30)
        check('only a preview of the saved period offers the separate activation',
              stale is not None and preview_token(60) is None)
        stale = preview_token(30)
        another_client = browser()
        _, body, _ = visit(another_client, base)
        assert visit(another_client, base, {'action': 'login', 'csrf': csrf(body),
                                           'email': setup['email'], 'password': setup['password']})[0] == 303
        _, body, _ = visit(another_client, base, path=retention)
        another_token = csrf(body)
        for days in ('60', '30'):
            assert visit(another_client, base, {'action': 'save_retention', 'csrf': another_token, 'days': days},
                         path=retention)[0] == 303
        check('an earlier preview cannot activate a period that was edited and saved again',
              post('enable_retention', preview_token=stale)[0] == 422)
        activation = preview_token(30)
        check('activation rejects an invalid CSRF or preview token',
              post('enable_retention', csrf='wrong', preview_token=activation)[0] == 403
              and post('enable_retention', preview_token='0' * 64)[0] == 422)
        check('activation after preview changes only the setting and consumes confirmation',
              post('enable_retention', preview_token=activation)[0] == 303
              and json.loads(settings.read_text())['enabled'] is True
              and post('enable_retention', preview_token=activation)[0] == 422 and database_state() == before_boundary)
        marker = storage / 'update-state.json'
        marker.write_text('{}')
        report_before = report_path.read_bytes()
        check('maintenance skips an active run without replacing its last report',
              run()[1]['retention_run'] == 'maintenance'
              and report_path.read_bytes() == report_before and database_state() == before_boundary)
        marker.unlink()
        sql("""UPDATE fs_forms SET definition = '[{"name":"message","label":"Wiadomość","type":"text","required":true,"max_length":100}]',
             allowed_origins = '["https://site.example.test"]' WHERE id = 1""")
        code = sql('SELECT public_id FROM fs_forms WHERE id = 1')[0]['public_id']
        def public_submit():
            submitted = request.Request(base + '/f/' + code,
                                        data=b'{"fields":{"message":"Syntetyczna wartosc"}}',
                                        headers={'Content-Type': 'application/json', 'Idempotency-Key': 'retention-retry',
                                                 'Origin': 'https://site.example.test'})
            with request.urlopen(submitted, timeout=8) as response:
                return response.status, json.load(response)['receipt']
        first = public_submit()
        assert first[0] == 201
        sql(f"UPDATE fs_submissions SET created_at = '2000-01-01' WHERE receipt = '{first[1]}'")
        sql("INSERT INTO fs_submissions (form_id, receipt, values_json, fields_snapshot, form_revision, created_at) "
            "SELECT 1, REPLACE(UUID(),'-',''), '{}', '[]', 1, "
            f"TIMESTAMPADD(SECOND, seq - 20, UTC_TIMESTAMP() - INTERVAL 30 DAY) FROM {fixture_sequence(40)}")
        before_delete = database_state()
        exit_code, report = run()
        after_delete = database_state()
        keep = [row for row in before_delete[0] if row['created_at'] >= report['cutoff']]
        check('CLI applies one UTC cutoff, excludes the exact second, and keeps newer submissions',
              exit_code == 0 and report['retention_run'] == 'completed'
              and any(row['created_at'] == report['cutoff'] for row in keep)
              and report['deleted'] == len(before_delete[0]) - len(keep) and after_delete[0] == keep)
        kept_ids = {row['id'] for row in keep}
        check('removed submissions cancel their notification jobs while other jobs stay intact',
              after_delete[1] == [job for job in before_delete[1] if job['submission_id'] in kept_ids])
        check('retry with a still-valid idempotency key preserves the receipt without recreating the submission',
              public_submit() == first and database_state() == after_delete
              and sql("SELECT COUNT(*) AS n FROM fs_submission_keys WHERE request_key = 'retention-retry'")[0]['n'] == 1)
        _, body, _ = visit(client, base, path=retention)
        check('panel records last run and number deleted without showing submission content',
              'Automatic retention is enabled.' in body and 'Completed' in body
              and metric(body, 'Submissions deleted as last reported') == str(report['deleted'])
              and 'Prywatna treść testowa' not in body and report_path.stat().st_mode & 0o777 == 0o600
              and visit(client, base, path='/formstead/storage/retention-cron.json')[0] == 404)
        def bulk_seed(count, date):
            sql("INSERT INTO fs_submissions (form_id, receipt, values_json, fields_snapshot, form_revision, created_at) "
                f"SELECT 1, REPLACE(UUID(),'-',''), '{{}}', '[]', 1, '{date}' FROM {fixture_sequence(count)}")
            return [row['id'] for row in sql(f"SELECT id FROM fs_submissions WHERE created_at = '{date}' ORDER BY id")]
        old = bulk_seed(2101, '1999-12-31')
        exit_code, report = run()
        remaining = sql("SELECT id FROM fs_submissions WHERE created_at = '1999-12-31' ORDER BY id")
        check('batch cap leaves the last 101 of 2101 rows sharing the same timestamp',
              exit_code == 0 and report['retention_run'] == 'limited' and report['batches'] == 8
              and report['deleted'] == 2000 and [row['id'] for row in remaining] == old[2000:])
        check('next run continues from remaining rows after reaching the cap',
              run()[1]['retention_run'] == 'completed'
              and sql("SELECT id FROM fs_submissions WHERE created_at = '1999-12-31'") == [])
        interrupted = bulk_seed(300, '1999-12-30')
        sql(f"CREATE TRIGGER retention_test_gate BEFORE DELETE ON fs_submissions FOR EACH ROW "
            f"SET @gate_result = IF(OLD.id = {interrupted[250]}, GET_LOCK('formstead-retention-test-gate', 10), 0)")
        gate_code = r'''
require $argv[1] . '/formstead/src/bootstrap.php';
$pdo = Formstead\database(Formstead\configuration());
if ((int) $pdo->query("SELECT GET_LOCK('formstead-retention-test-gate', 0)")->fetchColumn() !== 1) {
    exit(1);
}
echo "ready\n";
fgets(STDIN);
'''
        with subprocess.Popen(['php', '-r', gate_code, str(folder)], stdin=subprocess.PIPE,
                              stdout=subprocess.PIPE, text=True) as gate:
            try:
                assert gate.stdout.readline().strip() == 'ready'
                with subprocess.Popen(cron, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True) as worker:
                    for _ in range(80):
                        current = json.loads(report_path.read_text())
                        if current['retention_run'] == 'running' and current['deleted'] == 250:
                            break
                        if worker.poll() is not None:
                            raise AssertionError('worker exited before the gate')
                        time.sleep(0.025)
                    else:
                        raise AssertionError('worker did not reach the gate')
                    lock = "CONCAT('formstead-install-', LEFT(SHA2(DATABASE(), 256), 40))"
                    connection = sql(f'SELECT IS_USED_LOCK({lock}) AS holder')[0]['holder']
                    check('concurrent retention and SMTP commands skip the shared lock and keep the active report',
                          run()[1]['retention_run'] == 'busy'
                          and json.loads(subprocess.check_output(
                              ['php', str(folder / 'formstead/bin/formstead'), '--send-notifications'], text=True
                          ))['notification_run'] == 'busy'
                          and post('pause_retention')[0] == 409
                          and json.loads(report_path.read_text()) == current)
                    sql(f'KILL CONNECTION {int(connection)}')
                    stdout, _ = worker.communicate(timeout=8)
                    failed = json.loads(stdout)
                    check('interrupted second batch rolls back while the first remains recorded',
                          worker.returncode == 1 and failed['retention_run'] == 'failed'
                          and failed['error_code'] == 'retention_database' and failed['deleted'] == 250
                          and sql("SELECT COUNT(*) AS n FROM fs_submissions WHERE created_at = '1999-12-30'")[0]['n'] == 50)
            finally:
                gate.stdin.write('\n')
                gate.stdin.flush()
        sql('DROP TRIGGER retention_test_gate')
        check('a subsequent cron run clears rows left by the interruption',
              run()[1]['retention_run'] == 'completed'
              and sql("SELECT id FROM fs_submissions WHERE created_at = '1999-12-30'") == [])
        check('saving a different period while enabled pauses new runs',
              post('save_retention', '45')[0] == 303 and json.loads(settings.read_text())['enabled'] is False)
        assert post('enable_retention', preview_token=preview_token(45))[0] == 303
        seed(1, "'1999-12-31'", 'pending')
        before_pause = database_state()
        check('explicit pause preserves the next eligible submission and its waiting job',
              post('pause_retention')[0] == 303 and run()[1]['retention_run'] == 'paused'
              and database_state() == before_pause)
        previous = settings.read_bytes(), settings.stat().st_mtime_ns

        session_id = next(cookie.value for handler in client.handlers if hasattr(handler, 'cookiejar')
                          for cookie in handler.cookiejar if cookie.name == 'formstead_session')
        signed_in = storage / 'sessions' / f'sess_{session_id}'
        signed_in.write_text(re.sub(r'last_seen\|i:\d+;', 'last_seen|i:1;', signed_in.read_text()))
        check('expired session cannot write even with the old CSRF token',
              post('save_retention', '90')[0] == 403 and previous == (settings.read_bytes(), settings.stat().st_mtime_ns))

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
