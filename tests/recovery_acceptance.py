#!/usr/bin/env python3
"""Verify the one-time code and credential-bound sessions on an isolated installation."""

from concurrent.futures import ThreadPoolExecutor
from hashlib import sha256
from pathlib import Path
import json
import os
import re
import signal
import subprocess
import tempfile
import zipfile

from support import archive, browser, check, checks, csrf, fresh_form, package_manifest, php_environment, php_sql, serve, sql, upload, visit


if sql('SHOW TABLES'):
    raise SystemExit('Recovery acceptance requires a dedicated empty database.')

update = archive.with_name(archive.name.replace('-install.zip', '-update.zip'))
target = package_manifest(update)
processes, logs = [], []
account_path = '/?view=account'
recover_path = '/?view=recover'
update_path = '/update.php'
reset_password = 'Recovered-password-456'
replacement_pattern = r'<code id="recovery-code">([0-9A-F]{4}(?:-[0-9A-F]{4}){7})</code>'


def read_code(body):
    match = re.search(replacement_pattern, body)
    assert match, 'Recovery code not shown'
    return match[1]


def stored_recovery():
    return sql('SELECT HEX(recovery_code_hash) AS digest FROM fs_admins')[0]['digest']


def digest(code):
    return sha256(code.replace('-', '').upper().encode()).hexdigest().upper()


with tempfile.TemporaryDirectory(prefix='formstead-recovery-') as directory:
    folder = Path(directory)
    with zipfile.ZipFile(archive) as package:
        package.extractall(folder)
    try:
        base = serve(folder, processes, logs)

        client = browser()
        setup = fresh_form(client, base)
        assert visit(client, base, setup)[0] == 303

        def log_in(client, password, path='/'):
            _, body, _ = visit(client, base, path=path)
            return visit(client, base, {'action': 'login', 'csrf': csrf(body), 'email': setup['email'],
                                         'password': password}, path=path)[0]

        assert log_in(client, setup['password']) == 303
        storage = folder / 'formstead/storage'
        sql("INSERT INTO fs_forms (public_id, name, definition, allowed_origins, created_at, updated_at) "
            f"VALUES (REPEAT('a',8), 'Historia testowa', '[]', '[]', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
        sql("INSERT INTO fs_submissions (form_id, receipt, values_json, fields_snapshot, form_revision, created_at) "
            "VALUES (1, REPEAT('b',32), '{}', '[]', 1, UTC_TIMESTAMP())")
        (storage / 'retention.json').write_text(json.dumps({'days': 30, 'enabled': False, 'revision': '1' * 32}))

        def protected_data():
            return (sql('SELECT * FROM fs_forms'), sql('SELECT * FROM fs_submissions'),
                    (storage / 'retention.json').read_bytes(), (storage / 'config.php').read_bytes())


        before = protected_data()
        code_session = browser()
        assert log_in(code_session, setup['password']) == 303
        updater_session = browser()
        assert log_in(updater_session, setup['password'], update_path) == 303
        _, body, _ = visit(updater_session, base, path=update_path)
        updater_csrf = csrf(body)
        status, body, _ = visit(code_session, base, path=account_path)
        check('panel exposes recovery setup and a new installation starts without a code',
              status == 200 and target['version'] in body and stored_recovery() is None
              and sql('SELECT schema_version FROM fs_installation')[0]['schema_version'] == target['schema']
              and visit(browser(), base, path=account_path)[0] == 403)
        generation = {'action': 'generate_recovery_code', 'csrf': csrf(body), 'password': setup['password']}
        check('code generation requires valid CSRF and the current password',
              visit(code_session, base, {**generation, 'csrf': 'bad'}, path=account_path)[0] == 403
              and visit(code_session, base, {**generation, 'password': 'Incorrect-password'}, path=account_path)[0] == 422
              and stored_recovery() is None)

        status, body, headers = visit(code_session, base, generation, path=account_path)
        first = read_code(body)
        check('generation displays a 128-bit code once and stores its digest only',
              status == 200 and headers['Cache-Control'] == 'no-store' and stored_recovery() == digest(first)
              and first not in visit(code_session, base, path=account_path)[1]
              and visit(code_session, base, generation, path=account_path)[0] == 403)
        _, body, _ = visit(code_session, base, path=account_path)
        status, body, _ = visit(code_session, base, {**generation, 'csrf': csrf(body)}, path=account_path)
        current = read_code(body)
        check('regeneration replaces the previous code',
              status == 200 and current != first and stored_recovery() == digest(current))

        saved_sessions = []
        for active in (code_session, updater_session):
            cookie, = [cookie for handler in active.handlers if hasattr(handler, 'cookiejar')
                       for cookie in handler.cookiejar if cookie.name == 'formstead_session']
            old_browser = browser()
            jar, = [handler.cookiejar for handler in old_browser.handlers if hasattr(handler, 'cookiejar')]
            jar.set_cookie(cookie)
            session = storage / 'sessions' / f'sess_{cookie.value}'
            saved_sessions.append((session, session.read_bytes(), old_browser))
        old_panel, old_updater = [saved[2] for saved in saved_sessions]
        snapshots = set((storage / 'updates').glob('*/database.sql'))
        status, body = upload(updater_session, base, updater_csrf, update.read_bytes())
        check('same-protocol update creates a snapshot while a recovery code is active',
              status == 200 and 'Update completed.' in body)
        status, body, _ = visit(updater_session, base)
        check('the panel defaults to English after a ZIP update',
              status == 200 and '<html lang="en">' in body and '<h1>Installation ready</h1>' in body)
        snapshot, = set((storage / 'updates').glob('*/database.sql')) - snapshots

        def prepare_reset(client, code):
            status, body, _ = visit(client, base, path=recover_path)
            assert status == 200
            return {'action': 'recover_password', 'csrf': csrf(body), 'recovery_code': code,
                    'password': reset_password, 'password_repeat': reset_password}

        recovery_client = browser()
        stale_reset = prepare_reset(recovery_client, first)
        old_code, old_body, _ = visit(recovery_client, base, stale_reset, path=recover_path)
        check('replaced, unknown and malformed codes give the same failure and leave the current code intact',
              old_code == 422 and 'The recovery code is invalid or has already been revoked.' in old_body
              and all(visit(recovery_client, base, {**stale_reset, 'recovery_code': unknown}, path=recover_path)[1] == old_body
                      for unknown in ('0' * 32, 'invalid')) and stored_recovery() == digest(current))
        real_reset = {**stale_reset, 'recovery_code': current.lower().replace('-', ' ')}
        check('bad CSRF and mismatched passwords do not consume the code',
              visit(recovery_client, base, {**real_reset, 'csrf': 'bad'}, path=recover_path)[0] == 403
              and visit(recovery_client, base, {**real_reset, 'password_repeat': 'different'}, path=recover_path)[0] == 422
              and stored_recovery() == digest(current))
        other_recovery = browser()
        second_reset = prepare_reset(other_recovery, current)
        with ThreadPoolExecutor(max_workers=2) as pool:
            pending = [pool.submit(visit, recovery_client, base, real_reset, recover_path),
                       pool.submit(visit, other_recovery, base, second_reset, recover_path)]
            results = [future.result() for future in pending]
        good = [outcome for outcome in results if outcome[0] == 200]
        check('only one of two concurrent attempts can use the code without SMTP',
              len(good) == 1 and any(result[0] in (409, 422) for result in results) and not (storage / 'smtp.json').exists())
        replacement = read_code(good[0][1])
        check('successful reset issues a replacement code without creating an admin session',
              replacement != current and stored_recovery() == digest(replacement)
              and good[0][2]['Cache-Control'] == 'no-store'
              and all(visit(visitor, base, path=account_path)[0] == 403 for visitor in (recovery_client, other_recovery))
              and replacement not in visit(recovery_client, base, path=recover_path)[1])
        check('reset revokes the old panel and updater sessions, including an updater POST',
              visit(code_session, base, path='/?view=inbox')[0] == 403
              and upload(updater_session, base, updater_csrf, update.read_bytes())[0] == 403
              and 'Upload and update' not in visit(updater_session, base, path=update_path)[1])
        check('ordinary login rejects the old password and accepts the new one on both routes',
              log_in(browser(), setup['password']) == 422 and log_in(browser(), setup['password'], update_path) == 422
              and log_in(browser(), reset_password) == 303 and log_in(browser(), reset_password, update_path) == 303
              and protected_data() == before)

        fresh = browser()
        used = prepare_reset(fresh, current)
        status, body, _ = visit(fresh, base, used, path=recover_path)
        check('used code receives the same failure as a replaced code',
              status == 422 and 'The recovery code is invalid or has already been revoked.' in body)
        status, body, _ = visit(fresh, base, {**used, 'recovery_code': replacement}, path=recover_path)
        newest = read_code(body)
        check('the issued replacement is usable once and receives its own replacement',
              status == 200 and newest != replacement and stored_recovery() == digest(newest))
        used = prepare_reset(fresh, current)
        for _ in range(14):
            status, _, headers = visit(fresh, base, used, path=recover_path)
            if status == 429:
                break
        check('recovery attempts are rate limited separately from valid login',
              status == 429 and headers['Retry-After'] == '900'
              and stored_recovery() == digest(newest) and log_in(browser(), reset_password) == 303)


        restore = php_sql[:php_sql.index('$q =')] + '$p->exec(file_get_contents($argv[1]));'
        subprocess.run(['php', '-r', restore, str(snapshot)], env=php_environment, check=True)
        check('restoring the snapshot restores credentials from the time of the backup',
              stored_recovery() == digest(current) and protected_data() == before)
        for session, data, _ in saved_sessions:
            session.write_bytes(data)
        for session in (storage / 'sessions').glob('sess_*'):
            session.unlink()
        restore_client = browser()
        assert log_in(restore_client, setup['password']) == 303
        _, body, _ = visit(restore_client, base, path=account_path)
        status, body, _ = visit(restore_client, base, {**generation, 'csrf': csrf(body)}, path=account_path)
        assert status == 200
        temporary = read_code(body)
        fresh = browser()
        reset = prepare_reset(fresh, temporary)
        rotated_password = 'Restored-and-rotated-789'
        status, body, _ = visit(fresh, base, {**reset, 'password': rotated_password,
                                              'password_repeat': rotated_password}, path=recover_path)
        assert status == 200
        rotated_code = read_code(body)
        stale = prepare_reset(fresh, current)
        check('restore procedure invalidates restored and temporary codes, old password and old sessions',
              stored_recovery() == digest(rotated_code)
              and all(visit(fresh, base, {**stale, 'recovery_code': code}, path=recover_path)[0] == 422
                      for code in (current, temporary))
              and log_in(browser(), setup['password']) == 422 and log_in(browser(), rotated_password) == 303
              and visit(old_panel, base, path=account_path)[0] == 403
              and 'Upload and update' not in visit(old_updater, base, path=update_path)[1])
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
