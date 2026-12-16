#!/usr/bin/env python3
"""Upgrade the published 0.1.0 ZIP through the original browser updater."""

import hashlib
from io import BytesIO
import json
import os
from pathlib import Path
import re
import signal
import subprocess
import tempfile
import zipfile

from support import archive, browser, check, checks, csrf, fresh_form, php_environment, php_sql, serve, sql, upload, visit

original = Path(os.environ['FORMSTEAD_TEST_ORIGINAL_ARCHIVE'])
transition = archive.with_name(archive.name.replace('-install.zip', '-update-from-0.1.0.zip'))
regular = archive.with_name(archive.name.replace('-install.zip', '-update.zip'))
engine_path = 'formstead/updater.php'
launcher_path = 'public_html/update.php'
with zipfile.ZipFile(original) as package:
    original_engine = package.read(engine_path)
    original_launcher = package.read(launcher_path)
with zipfile.ZipFile(regular) as package:
    new_engine = package.read(engine_path)
transition_zip = transition.read_bytes()
regular_zip = regular.read_bytes()
restore = php_sql[:php_sql.index('$q =')] + '$p->exec(file_get_contents($argv[1]));'


def interrupted_transition():
    helper = 'formstead/src/update-from-0-1-0.php'
    with zipfile.ZipFile(transition) as package:
        contents = {name: package.read(name) for name in package.namelist()}
    point = b'    \\FormsteadUpdate\\writeFile($path, $contents, 0644);'
    fault = b"""    if (!is_file(STORAGE . '/test-transition-paused')) {
        \\FormsteadUpdate\\writeFile(STORAGE . '/test-transition-paused', '1');
        http_response_code(503);
        exit;
    }
"""
    assert point in contents[helper]
    contents[helper] = contents[helper].replace(point, fault + point, 1)
    manifest = json.loads(contents['manifest.json'])
    manifest['files'][helper] = hashlib.sha256(contents[helper]).hexdigest()
    contents['manifest.json'] = json.dumps(manifest).encode()
    bundle = BytesIO()
    with zipfile.ZipFile(bundle, 'w', zipfile.ZIP_DEFLATED) as package:
        for name, data in contents.items():
            package.writestr(name, data)
    return bundle.getvalue()


if sql('SHOW TABLES'):
    raise SystemExit('Updater transition acceptance requires a dedicated empty MariaDB database.')

processes, logs = [], []
with tempfile.TemporaryDirectory(prefix='formstead-0-1-0-transition-') as directory:
    folder = Path(directory)
    with zipfile.ZipFile(original) as package:
        package.extractall(folder)
    try:
        php_options = ()
        if os.getenv('FORMSTEAD_TEST_OPCACHE') == '1':
            php_options = ('-d', 'opcache.enable_cli=1', '-d', 'opcache.validate_timestamps=0',
                           '-d', 'opcache.file_update_protection=0')
        base = serve(folder, processes, logs, php_options=php_options)
        client = browser()
        setup = fresh_form(client, base)
        check('original package installs without replacing its updater', visit(client, base, setup)[0] == 303
              and (folder / engine_path).read_bytes() == original_engine)
        _, body, _ = visit(client, base)
        assert visit(client, base, {'action': 'login', 'csrf': csrf(body),
                                    'email': setup['email'], 'password': setup['password']})[0] == 303
        sql("INSERT INTO fs_forms (public_id,name,definition,allowed_origins,created_at,updated_at) "
            "VALUES (REPEAT('a',8),'Zażółć', '[]','[]',UTC_TIMESTAMP(),UTC_TIMESTAMP())")
        sql("INSERT INTO fs_submissions (form_id,receipt,values_json,fields_snapshot,form_revision,created_at) "
            "VALUES (1,REPEAT('b',32),'{}','[]',1,UTC_TIMESTAMP())")
        storage = folder / 'formstead/storage'
        marker = storage / 'update-state.json'
        config = (storage / 'config.php').read_bytes()
        forms = sql('SELECT * FROM fs_forms')
        submissions = sql('SELECT * FROM fs_submissions')

        def updater_token(visitor=client):
            return csrf(visit(visitor, base, path='/update.php')[1])

        guest = browser()
        check('only the administrator can upload the transition',
              upload(guest, base, updater_token(guest), transition_zip)[0] == 403)
        check('original engine rejects the ordinary update before maintenance',
              upload(client, base, updater_token(), regular_zip)[0] == 422 and not marker.exists()
              and (folder / engine_path).read_bytes() == original_engine)

        def upgrade():
            before = set((storage / 'updates').glob('*/job.json'))
            status, body = upload(client, base, updater_token(), transition_zip)
            assert status == 200 and 'Update completed.' in body, (status, body)
            new_job, = set((storage / 'updates').glob('*/job.json')) - before
            return new_job

        first_job = upgrade()
        check('one browser upload installs the new engine and leaves the launcher intact',
              (folder / engine_path).read_bytes() == new_engine
              and (folder / launcher_path).read_bytes() == original_launcher and not marker.exists())
        check('original engine backed up the database and its own file before the transition',
              (first_job.parent / 'backup' / engine_path).read_bytes() == original_engine
              and (first_job.parent / 'database.sql').stat().st_size > 0)
        check('the configuration, forms, submissions and administrator session stay intact',
              (storage / 'config.php').read_bytes() == config
              and sql('SELECT * FROM fs_forms') == forms and sql('SELECT * FROM fs_submissions') == submissions
              and 'Installation ready' in visit(client, base)[1])
        migration = folder / 'formstead/src/update-from-0-1-0.php'
        migration_source = migration.read_bytes()
        migration.unlink()
        check('a completed transition no longer needs its helper to serve the panel',
              'Installation ready' in visit(client, base)[1])
        migration.write_bytes(migration_source)

        # Model an interrupted request after the engine was replaced and before maintenance was cleared.
        job_record = first_job.read_bytes()
        marker.write_text(json.dumps({**json.loads(job_record), 'version': 'damaged'}))
        check('the updater preserves maintenance when the marker disagrees with the job record',
              visit(client, base, path='/update.php')[0] == 503 and marker.exists()
              and visit(client, base)[0] == 503)
        marker.write_bytes(job_record)
        index = folder / 'public_html/index.php'
        live_index = index.read_bytes()
        live_bootstrap = (folder / 'formstead/src/bootstrap.php').read_bytes()
        index_backup = first_job.parent / 'backup/public_html/index.php'
        original_index = index_backup.read_bytes()
        index_backup.write_bytes(b'synthetic backup corruption')
        refused, _, _ = visit(client, base, {'action': 'rollback', 'csrf': updater_token()}, path='/update.php')
        check('rollback rejects a corrupt backup before replacing live files',
              refused == 503 and marker.exists() and index.read_bytes() == live_index
              and (folder / 'formstead/src/bootstrap.php').read_bytes() == live_bootstrap
              and (folder / engine_path).read_bytes() == new_engine)
        index_backup.write_bytes(original_index)
        status, body, _ = visit(client, base, {
            'action': 'rollback', 'csrf': updater_token(),
        }, path='/update.php')
        check('rollback restores the original engine and app after promotion',
              status == 200 and 'Previous files restored.' in body and not marker.exists()
              and (folder / engine_path).read_bytes() == original_engine
              and not (folder / 'formstead/src/update-from-0-1-0.php').exists()
              and 'Installation ready' in visit(client, base)[1])

        interrupted = interrupted_transition()
        status, _ = upload(client, base, updater_token(), interrupted)
        check('stopping the request before promotion keeps the original updater and maintenance',
              status == 503 and marker.exists() and (folder / engine_path).read_bytes() == original_engine
              and 'Resume update' in visit(client, base, path='/update.php')[1])
        status, body, _ = visit(client, base, {'action': 'rollback', 'csrf': updater_token()}, path='/update.php')
        check('the original updater can roll back an interruption before promotion',
              status == 200 and 'Previous files restored.' in body and not marker.exists()
              and not migration.exists() and (folder / engine_path).read_bytes() == original_engine)

        (storage / 'test-transition-paused').unlink()
        status, _ = upload(client, base, updater_token(), interrupted)
        assert status == 503 and (folder / engine_path).read_bytes() == original_engine
        pending_record = marker.read_bytes()
        status, body, _ = visit(client, base, {'action': 'resume', 'csrf': updater_token()}, path='/update.php')
        check('the original updater can resume and promote the new engine after interruption',
              status == 200 and 'Update completed.' in body and not marker.exists()
              and (folder / engine_path).read_bytes() == new_engine)
        second_job = storage / 'updates' / json.loads(pending_record)['job'] / 'job.json'
        marker.write_bytes(second_job.read_bytes())
        (second_job.parent / 'backup' / engine_path).write_bytes(b'synthetic updater backup corruption')
        check('the promoted engine keeps both recovery actions available',
              'Resume update' in visit(client, base, path='/update.php')[1] and visit(client, base)[0] == 503)
        status, body, _ = visit(client, base, {
            'action': 'resume', 'csrf': updater_token(),
        }, path='/update.php')
        check('resume uses the verified staged package if the previous engine backup is damaged',
              status == 200 and 'Update completed.' in body and not marker.exists()
              and (folder / engine_path).read_bytes() == new_engine)

        before = set((storage / 'updates').glob('*/database.sql'))
        status, body = upload(client, base, updater_token(), regular_zip)
        check('regular ZIP updates work after the transition', status == 200 and 'Update completed.' in body)
        snapshot, = set((storage / 'updates').glob('*/database.sql')) - before
        subprocess.run(['php', '-r', restore, str(snapshot)], env=php_environment, check=True)
        check('the promoted engine creates a restorable snapshot with numeric and text data',
              'UNHEX(' in snapshot.read_text() and sql('SELECT * FROM fs_forms') == forms
              and sql('SELECT * FROM fs_submissions') == submissions)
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
