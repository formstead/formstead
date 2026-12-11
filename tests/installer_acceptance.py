#!/usr/bin/env python3
"""Exercise the extracted clean-install ZIP against a dedicated MariaDB database."""
from support import archive, sql, check, checks, serve, browser, fresh_form, visit, csrf
from pathlib import Path
import concurrent.futures
import tempfile
import zipfile
import subprocess
import json
import os
import signal
import re

if sql('SHOW TABLES'):
    raise SystemExit('Acceptance requires a dedicated, initially empty database.')

processes = []
logs = []
with tempfile.TemporaryDirectory(prefix='formstead-zip-acceptance-') as directory:
    folder = Path(directory) / 'installed'
    other = Path(directory) / 'other'
    with zipfile.ZipFile(archive) as package:
        package.extractall(folder)
        package.extractall(other)
        names = package.namelist()
    check('package excludes local configuration, tests and notes',
          'formstead/storage/config.php' not in names
          and not any(name.startswith(('tests/', 'notes/')) for name in names))
    try:
        base = serve(folder, processes, logs)
        client = browser()
        form = fresh_form(client, base)
        status, body, headers = visit(client, base)
        check('installer loads in English by default from extracted ZIP over local HTTP',
              status == 200 and '<html lang="en">' in body and '<h1>Install Formstead</h1>' in body)
        check('both language catalogs are shipped',
              {'formstead/src/messages-en.php', 'formstead/src/messages-pl.php'} <= set(names))
        polish_headers = {'Accept-Language': 'en-GB;q=0.7,pl-PL;q=0.9'}
        _, body, _ = visit(client, base, headers=polish_headers)
        check('browser preference is a suggestion while English stays selected',
              'Your browser prefers Polish.' in body and 'name="language" value="en"' in body)
        for preference in ('en-GB,pl-PL;q=0.6', 'pl-PL;q=0,en;q=0.1', 'fr,*;q=0.8'):
            _, body, _ = visit(client, base, headers={'Accept-Language': preference})
            check('Polish is not suggested for ' + preference, 'Your browser prefers Polish.' not in body)
        _, body, _ = visit(client, base, path='/?language=en', headers=polish_headers)
        check('explicit English takes precedence over the suggestion',
              '<h1>Install Formstead</h1>' in body and 'Your browser prefers Polish.' not in body)
        _, body, _ = visit(client, base, path='/?language=pl', headers={'Accept-Language': 'en-GB'})
        check('Polish installer is available with an English browser',
              '<html lang="pl">' in body and '<h1>Zainstaluj Formstead</h1>' in body and 'name="language" value="pl"' in body)
        status, body, _ = visit(client, base, {**form, 'language': 'pl', 'password_repeat': 'different'})
        check('installer retains Polish after a validation error',
              status == 422 and 'Powtórzone hasło jest inne.' in body and 'name="language" value="pl"' in body)
        status, body, _ = visit(client, base, {**form, 'language': 'de'})
        check('unsupported installer language is rejected before DDL',
              status == 422 and 'Choose English or Polish.' in body and sql('SHOW TABLES') == [])
        check('response protections',
              headers['Cache-Control'] == 'no-store' and "frame-ancestors 'none'" in headers['Content-Security-Policy'])
        check('installer requires no key file or form field',
              'setup_key' not in form and 'name="setup_key"' not in body)
        status, _, _ = visit(client, base, {**form, 'csrf': 'wrong'})
        check('CSRF rejected before DDL', status == 403 and sql('SHOW TABLES') == [])
        status, _, _ = visit(client, base, {**form, 'db_host': 'localhost;dbname=other'})
        check('DSN injection rejected', status == 422 and sql('SHOW TABLES') == [])
        status, body, _ = visit(client, base, {**form, 'db_password': 'wrong-secret-database-password'})
        check('database failure does not disclose credentials or exception details',
              status == 503 and 'wrong-secret' not in body and 'SQLSTATE' not in body)

        # Competing browser sessions exercise the completed-installation guard.
        second_client = browser()
        second_form = fresh_form(second_client, base)
        with concurrent.futures.ThreadPoolExecutor(max_workers=2) as pool:
            first = pool.submit(visit, client, base, form)
            second = pool.submit(visit, second_client, base, second_form)
            statuses = sorted([first.result()[0], second.result()[0]])
        check('concurrent installation requests create one account',
              statuses.count(303) == 1 and all(status in (303, 409, 422) for status in statuses)
              and sql('SELECT COUNT(*) AS n FROM fs_admins')[0]['n'] == 1)
        check('configuration written privately with restrictive permissions',
              (folder / 'formstead/storage/config.php').stat().st_mode & 0o777 == 0o600)
        status, body, headers = visit(client, base)
        check('installer replaced with login after success',
              status == 200 and 'name="install_mode"' not in body and '<h1>Sign in</h1>' in body)
        anonymous = browser()
        _, anonymous_body, _ = visit(anonymous, base)
        status, _, _ = visit(anonymous, base, {'action': 'save_language', 'csrf': csrf(anonymous_body), 'language': 'pl'})
        check('anonymous requests cannot change installation language', status == 403)
        _, _, cookie_headers = visit(browser(), base)
        check('private session cookie', 'HttpOnly' in cookie_headers.get('Set-Cookie', '') and 'SameSite=Strict' in cookie_headers.get('Set-Cookie', ''))
        login_form = {'action': 'login', 'csrf': csrf(body), 'email': form['email'], 'password': form['password']}
        status, _, _ = visit(client, base, login_form)
        status, body, _ = visit(client, base)
        check('administrator login reaches private installation status', status == 200 and '<h1>Installation ready</h1>' in body and form['email'] in body)
        config_path = folder / 'formstead/storage/config.php'
        before_language = config_path.read_bytes()
        change_language = {'action': 'save_language', 'csrf': csrf(body), 'language': 'pl'}
        for invalid, expected in (({'csrf': 'wrong'}, 403), ({'language': 'de'}, 422)):
            status, _, _ = visit(client, base, {**change_language, **invalid})
            check('invalid language change leaves private configuration intact',
                  status == expected and config_path.read_bytes() == before_language)
        status, _, _ = visit(client, base, change_language)
        _, body, _ = visit(client, base)
        check('administrator can save Polish for the installation',
              status == 303 and '<html lang="pl">' in body and 'Instalacja gotowa' in body
              and config_path.stat().st_mode & 0o777 == 0o600
              and config_path.read_bytes().replace(b"'language' => 'pl'", b"'language' => 'en'") == before_language)
        for private_path in ['/formstead/storage/config.php', '/formstead/storage/setup-key.txt', '/formstead/bin/formstead']:
            status, _, _ = visit(client, base, path=private_path)
            check('private path unavailable ' + private_path, status == 404)

        cron_path = folder / 'formstead/bin/formstead'
        output = json.loads(subprocess.check_output(['php', str(cron_path), '--check'], text=True))
        check('cron check writes PHP and MariaDB result', output['database'] == sql('SELECT VERSION() AS version')[0]['version'] and (folder / 'formstead/storage/cron-status.json').is_file())
        before = (folder / 'formstead/storage/cron-status.json').read_bytes()
        subprocess.check_output(['php', str(cron_path), '--status'], text=True)
        check('cron status leaves last check unchanged', before == (folder / 'formstead/storage/cron-status.json').read_bytes())
        status, body, _ = visit(client, base)
        check('private panel displays recorded cron result', 'Ostatnia poprawna kontrola crona' in body)
        status, _, _ = visit(client, base, {'action': 'logout', 'csrf': csrf(body)})
        _, body, _ = visit(client, base, path='/?language=en')
        check('logout revokes panel access and login keeps the installation language',
              status == 303 and '<html lang="pl">' in body and '<h1>Zaloguj się</h1>' in body)
        _, body, _ = visit(browser(), base, path='/?view=recover')
        check('password recovery uses the installation language in a new session',
              '<html lang="pl">' in body and '<h1>Odzyskaj hasło</h1>' in body)

        other_base = serve(other, processes, logs)
        other_client = browser()
        other_form = fresh_form(other_client, other_base)
        status, _, _ = visit(other_client, other_base, other_form)
        check('another extraction cannot take over installed database',
              status == 422 and not (other / 'formstead/storage/config.php').exists())

        # Emulate a crash after DB commit but before the atomic config rename.
        (folder / 'formstead/storage/config.php').unlink()
        recovery_client = browser()
        recovery_form = fresh_form(recovery_client, base)
        status, _, _ = visit(recovery_client, base, {**recovery_form, 'password': 'Different-password-123', 'password_repeat': 'Different-password-123'})
        check('recovery cannot replace existing administrator password', status == 422 and not (folder / 'formstead/storage/config.php').exists())
        status, _, _ = visit(recovery_client, base, recovery_form)
        check('commit-to-config interruption resumes without duplicate account',
              status == 303 and sql('SELECT COUNT(*) AS n FROM fs_admins')[0]['n'] == 1)

        # Reconnect the same database after losing private configuration.
        config_path.unlink()
        recovery_client = browser()
        recovery_form = fresh_form(recovery_client, base)
        status, _, _ = visit(recovery_client, base, {**recovery_form, 'install_mode': 'recover', 'language': 'pl'})
        _, body, _ = visit(browser(), base)
        check('reconnecting saves the selected language and preserves the administrator',
              status == 303 and '<html lang="pl">' in body and '<h1>Zaloguj się</h1>' in body
              and b"'language' => 'pl'" in config_path.read_bytes()
              and sql('SELECT COUNT(*) AS n FROM fs_admins')[0]['n'] == 1)

        # Emulate interrupted DDL after the ownership marker was committed.
        (folder / 'formstead/storage/config.php').unlink()
        sql('DROP TABLE fs_admins')
        sql('DROP TABLE fs_login_limits')
        sql('UPDATE fs_installation SET completed_at = NULL WHERE id = 1')
        recovery_client = browser()
        recovery_form = fresh_form(recovery_client, base)
        status, _, _ = visit(recovery_client, base, recovery_form)
        check('partial DDL resumes using durable ownership marker',
              status == 303 and sql('SELECT COUNT(*) AS n FROM fs_admins')[0]['n'] == 1)

        client = browser()
        _, body, _ = visit(client, base)
        login_form = {'action': 'login', 'csrf': csrf(body), 'email': form['email'], 'password': 'wrong-password'}
        statuses = [visit(client, base, login_form)[0] for _ in range(11)]
        check('database-backed login throttling survives new sessions', statuses[:10] == [422] * 10 and statuses[10] == 429)
        other_client = browser()
        _, body, _ = visit(other_client, base)
        status, _, _ = visit(other_client, base, {**login_form, 'csrf': csrf(body)})
        check('fresh session cannot bypass login limit', status == 429)
    finally:
        for process in processes:
            os.killpg(process.pid, signal.SIGTERM)
            process.wait(timeout=5)
        for log in logs:
            log.seek(0)
            contents = log.read()
            if re.search(r'PHP (Warning|Fatal error|Deprecated|Parse error)', contents):
                print(contents)
                raise AssertionError('PHP runtime warnings detected')
            log.close()

print(json.dumps({'passed': len(checks), 'database': sql('SELECT VERSION() AS version')[0]['version']}))
