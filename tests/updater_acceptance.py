#!/usr/bin/env python3
"""Verify recovery after storage loss and HTTP ZIP updates on a disposable DB."""
from support import archive, sql, check, checks, serve, browser, fresh_form, visit, csrf, php_sql, php_environment, upload
from pathlib import Path
import hashlib
import json
import os
import re
import shutil
import signal
import subprocess
import tempfile
import zipfile
import io
import warnings

if sql('SHOW TABLES'):
    raise SystemExit('Updater acceptance requires a dedicated empty database.')


with zipfile.ZipFile(archive.with_name(archive.name.replace('-install.zip', '-update.zip'))) as package:
    entries = {name: package.read(name) for name in package.namelist()}

candidate_version = json.loads(entries['manifest.json'])['version'] + '-acceptance'


def package(changes=None, invalid_hash=False):
    data = dict(entries)
    data.update(changes or {})
    manifest = json.loads(data['manifest.json'])
    manifest['version'] = candidate_version
    data['formstead/src/bootstrap.php'] = re.sub(
        rb"const VERSION = '[^']+';", f"const VERSION = '{candidate_version}';".encode(), data['formstead/src/bootstrap.php'], count=1,
    )
    manifest['files'] = {name: hashlib.sha256(value).hexdigest() for name, value in data.items() if name != 'manifest.json'}
    if invalid_hash:
        manifest['files']['public_html/index.php'] = '0' * 64
    data['manifest.json'] = json.dumps(manifest).encode()
    output = io.BytesIO()
    with zipfile.ZipFile(output, 'w', compression=zipfile.ZIP_DEFLATED) as archive_file:
        for name, content in data.items():
            archive_file.writestr(name, content)
    return output.getvalue()


def unsafe_zip(kind):
    source = io.BytesIO(package())
    output = io.BytesIO()
    with zipfile.ZipFile(source) as original, zipfile.ZipFile(output, 'w', compression=zipfile.ZIP_DEFLATED) as modified:
        for name in original.namelist():
            if kind == 'symlink' and name == 'public_html/index.php':
                info = zipfile.ZipInfo(name)
                info.create_system = 3
                info.external_attr = 0o120777 << 16
                modified.writestr(info, original.read(name))
            else:
                modified.writestr(name, original.read(name))
        if kind == 'duplicate':
            with warnings.catch_warnings():
                warnings.simplefilter('ignore', UserWarning)
                modified.writestr('manifest.json', original.read('manifest.json'))
    return output.getvalue()


processes, logs = [], []
with tempfile.TemporaryDirectory(prefix='formstead-updater-') as directory:
    folder = Path(directory)
    with zipfile.ZipFile(archive) as z:
        z.extractall(folder)
    try:
        base = serve(folder, processes, logs)
        client = browser()
        setup = fresh_form(client, base)
        assert visit(client, base, setup)[0] == 303
        sql("INSERT INTO fs_forms (public_id,name,definition,allowed_origins,created_at,updated_at) VALUES (REPEAT('a',8),'', '[]','[]',UTC_TIMESTAMP(),UTC_TIMESTAMP())")
        original_admin = sql('SELECT * FROM fs_admins')
        original_forms = sql('SELECT * FROM fs_forms')
        owner = sql('SELECT installation_id FROM fs_installation')[0]['installation_id']
        shutil.rmtree(folder / 'formstead/storage')
        status, body, _ = visit(browser(), base)
        check('missing storage directories recreated for PHP', status == 200 and (folder / 'formstead/storage/sessions').is_dir())
        client = browser()
        recover = fresh_form(client, base)
        recover['install_mode'] = 'recover'
        bad = {**recover, 'password': 'Wrong-password-123', 'password_repeat': 'Wrong-password-123'}
        check('recovery refuses wrong administrator password', visit(client, base, bad)[0] == 422 and not (folder / 'formstead/storage/config.php').exists())
        check('recovery connects existing database', visit(client, base, recover)[0] == 303)
        check('recovery preserves account, password and forms', original_admin == sql('SELECT * FROM fs_admins') and original_forms == sql('SELECT * FROM fs_forms'))
        check('recovery restores original installation identity', (folder / 'formstead/storage/installation-id').read_text() == owner)
        _, body, _ = visit(client, base)
        assert visit(client, base, {'action':'login','csrf':csrf(body),'email':setup['email'],'password':setup['password']})[0] == 303
        _, body, _ = visit(client, base, path='/update.php')
        token = csrf(body)
        config = (folder / 'formstead/storage/config.php').read_bytes()
        guest = browser()
        status, guest_body, headers = visit(guest, base, path='/update.php', headers={'Accept-Language': 'pl'})
        check('updater defaults to English and uses the saved installation language',
              status == 200 and headers['Content-Language'] == 'en' and '<html lang="en">' in guest_body
              and 'Administrator email' in guest_body)
        check('ZIP upload requires administrator', upload(guest, base, csrf(guest_body), package())[0] == 403)
        status, error_body = upload(client, base, 'wrong', package())
        check('ZIP upload requires CSRF and displays an English validation error',
              status == 403 and 'Reload the page and try again.' in error_body)
        for name, content in [
            ('path traversal', package({'../escape.php': b'bad'})),
            ('private storage', package({'formstead/storage/config.php': b'bad'})),
            ('absolute path', package({'/tmp/evil': b'bad'})),
            ('checksum mismatch', package(invalid_hash=True)),
            ('immutable engine', package({'formstead/updater.php': b'bad'})),
            ('install ZIP', archive.read_bytes()),
            ('symlink', unsafe_zip('symlink')),
            ('duplicate filename', unsafe_zip('duplicate')),
            ('oversized entry', package({'public_html/assets/app.css': b'x' * (8388608 + 1)})),
        ]:
            status, _ = upload(client, base, token, content)
            check('reject ' + name, status == 422 and not (folder / 'formstead/storage/update-state.json').exists())
        status, body = upload(client, base, token, package({'public_html/assets/app.css': entries['public_html/assets/app.css'] + b'\n/* update test */'}))
        check('HTTP ZIP update finishes', status == 200 and 'Update completed.' in body)
        check('new code and assets installed', f"'{candidate_version}'" in (folder / 'formstead/src/bootstrap.php').read_text()
              and b'update test' in (folder / 'public_html/assets/app.css').read_bytes())
        check('private configuration and data unchanged', (folder / 'formstead/storage/config.php').read_bytes() == config and sql('SELECT * FROM fs_forms') == original_forms)
        backups = sorted((folder / 'formstead/storage/updates').iterdir())
        check('private code and database backup created', len(backups) == 1 and (backups[0] / 'database.sql').is_file() and (backups[0] / 'backup/public_html/index.php').is_file())
        # Restore the snapshot into this disposable database and verify its records.
        restore_code = php_sql[:php_sql.index('$q =')] + '$p->exec(file_get_contents($argv[1]));'
        subprocess.run(['php','-r',restore_code,str(backups[0] / 'database.sql')], env=php_environment, check=True)
        check('database snapshot restores including empty values', sql('SELECT * FROM fs_forms') == original_forms and sql('SELECT * FROM fs_admins') == original_admin)
        status, body, _ = visit(client, base)
        check('panel accessible after update', status == 200 and candidate_version in body)
        assert visit(client, base, {'action': 'save_language', 'csrf': csrf(body), 'language': 'pl'})[0] == 303
        status, body, headers = visit(client, base, path='/update.php')
        check('the saved Polish preference applies to the updater',
              status == 200 and headers['Content-Language'] == 'pl' and '<html lang="pl">' in body
              and 'Wgraj i zaktualizuj' in body and 'Protokół aktualizatora 1' in body)
        polish_config = (folder / 'formstead/storage/config.php').read_bytes()
        # Force a migration failure after file replacement, then test rollback.
        broken = entries['formstead/src/schema.php'] + b'\nthrow new \\RuntimeException("test migration interruption");\n'
        status, body = upload(client, base, token, package({'formstead/src/schema.php': broken}))
        check('failed update keeps the marker and displays safe Polish diagnostics',
              status == 503 and (folder / 'formstead/storage/update-state.json').exists()
              and 'Numer zdarzenia' in body and 'test migration interruption' not in body)
        for name in ('bootstrap.php', 'messages-en.php', 'messages-pl.php'):
            (folder / 'formstead/src' / name).unlink()
        status, body, headers = visit(client, base)
        check('maintenance page keeps its recovery link and locale with the app files absent',
              status == 503 and headers['Content-Language'] == 'pl' and headers['Retry-After'] == '60'
              and '<html lang="pl">' in body and '<a href="/update.php">Otwórz aktualizator</a>' in body)
        status, body, _ = visit(client, base, path='/update.php')
        check('independent updater offers Polish recovery actions without app files',
              status == 200 and 'Wznów aktualizację' in body and 'Przywróć poprzednie pliki' in body)
        active_job = json.loads((folder / 'formstead/storage/update-state.json').read_bytes())['job']
        index_backup = folder / f'formstead/storage/updates/{active_job}/backup/public_html/index.php'
        intact_backup = index_backup.read_bytes()
        index_backup.write_bytes(b'synthetic backup corruption')
        failed_rollback = visit(client, base, {'action':'rollback','csrf':csrf(body)}, path='/update.php')
        check('rollback with a damaged backup preserves maintenance and changes no files',
              failed_rollback[0] == 503 and (folder / 'formstead/storage/update-state.json').exists()
              and not (folder / 'formstead/src/bootstrap.php').exists())
        index_backup.write_bytes(intact_backup)
        rollback = visit(client, base, {'action':'rollback','csrf':csrf(body)}, path='/update.php')
        check('rollback restores previous code and clears maintenance',
              rollback[0] == 200 and 'Przywrócono poprzednie pliki.' in rollback[1] and visit(client, base)[0] == 200)
        # Persist an interrupted prepared job and resume with a fresh HTTP request.
        state_file = folder / 'formstead/storage/update-state.json'
        state_file.write_bytes((backups[0] / 'job.json').read_bytes())
        reconnect = browser()
        _, body, _ = visit(reconnect, base, path='/update.php')
        check('updater offers login while application is in maintenance', 'E-mail administratora' in body and visit(reconnect, base)[0] == 503)
        status, _, _ = visit(reconnect, base, {'action':'login','csrf':csrf(body),'email':setup['email'],'password':setup['password']}, path='/update.php')
        check('administrator can sign in during interrupted update', status == 303)
        _, body, _ = visit(reconnect, base, path='/update.php')
        status, body, _ = visit(reconnect, base, {'action':'resume','csrf':csrf(body)}, path='/update.php')
        check('resumed job completes in Polish and preserves the private settings',
              status == 200 and 'Aktualizacja zakończona.' in body and not state_file.exists()
              and (folder / 'formstead/storage/config.php').read_bytes() == polish_config)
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
