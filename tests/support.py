#!/usr/bin/env python3
"""Exercise the extracted ZIP against a dedicated, initially empty database."""

from pathlib import Path
from urllib import request, parse, error
import http.cookiejar
import json
import os
import re
import socket
import subprocess
import tempfile
import time
import zipfile
import uuid

root = Path(__file__).resolve().parent.parent
version = re.search(r"const VERSION = '([^']+)'", (root / 'formstead/src/bootstrap.php').read_text()).group(1)
archive = Path(os.environ.get('FORMSTEAD_TEST_ARCHIVE', root / f'dist/formstead-{version}-install.zip'))
database = {
    'host': os.environ.get('FORMSTEAD_TEST_DB_HOST', '127.0.0.1'),
    'port': os.environ.get('FORMSTEAD_TEST_DB_PORT', '13385'),
    'name': os.environ.get('FORMSTEAD_TEST_DB_NAME', 'formstead_test'),
    'user': os.environ.get('FORMSTEAD_TEST_DB_USER', 'formstead'),
    'password': os.environ.get('FORMSTEAD_TEST_DB_PASSWORD', 'formstead-local-test-only'),
}
php_environment = dict(os.environ, FORMSTEAD_ACCEPTANCE_DB=json.dumps(database))
php_sql = r'''
$c = json_decode(getenv('FORMSTEAD_ACCEPTANCE_DB'), true);
$p = new PDO("mysql:host={$c['host']};port={$c['port']};dbname={$c['name']};charset=utf8mb4", $c['user'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$q = $p->query($argv[1]);
echo json_encode($q->fetchAll(PDO::FETCH_ASSOC));
'''


def sql(query):
    return json.loads(subprocess.check_output(['php', '-r', php_sql, query], env=php_environment, text=True))


def fixture_sequence(count):
    numbers = json.dumps(list(range(1, count + 1)))
    return f"JSON_TABLE('{numbers}', '$[*]' COLUMNS (seq INT PATH '$')) AS fixture"


class NoRedirect(request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def browser():
    return request.build_opener(request.HTTPCookieProcessor(http.cookiejar.CookieJar()), NoRedirect())


def visit(client, base, data=None, path='/', headers=None):
    encoded = None if data is None else parse.urlencode(data).encode()
    req = request.Request(base + path, data=encoded, headers=headers or {})
    try:
        response = client.open(req, timeout=10)
    except error.HTTPError as response_error:
        response = response_error
    with response:
        return response.status, response.read().decode(), response.headers


def upload(client, base, token, content):
    boundary = uuid.uuid4().hex
    parts = []
    for name, value in [('csrf', token), ('action', 'upload')]:
        parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode())
    parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="package"; filename="update.zip"\r\nContent-Type: application/zip\r\n\r\n'.encode() + content + f'\r\n--{boundary}--\r\n'.encode())
    req = request.Request(base + '/update.php', data=b''.join(parts), headers={'Content-Type': f'multipart/form-data; boundary={boundary}'})
    try:
        response = client.open(req, timeout=20)
    except error.HTTPError as failure:
        response = failure
    with response:
        return response.status, response.read().decode()


def csrf(body):
    match = re.search(r'name="csrf" value="([a-f0-9]+)"', body)
    assert match, 'Missing CSRF token'
    return match[1]


def package_manifest(package):
    with zipfile.ZipFile(package) as delivery:
        return json.loads(delivery.read('manifest.json'))


def fresh_form(client, base):
    status, body, _ = visit(client, base)
    assert status == 200
    return {
        'action': 'install', 'csrf': csrf(body),
        'email': 'admin@example.test', 'password': 'Acceptance-password-123',
        'password_repeat': 'Acceptance-password-123',
        **{'db_' + key: value for key, value in database.items()},
    }


checks = []


def check(name, condition):
    assert condition, name
    checks.append(name)
    print('PASS ' + name, flush=True)


def serve(folder, processes, logs, php_options=()):
    with socket.socket() as listener:
        listener.bind(('127.0.0.1', 0))
        port = listener.getsockname()[1]
    log = tempfile.TemporaryFile(mode='w+')
    logs.append(log)
    process = subprocess.Popen(
        ['php', *php_options, '-S', f'127.0.0.1:{port}', '-t', str(folder / 'public_html')],
        stdout=log, stderr=log, start_new_session=True,
        env=dict(os.environ, PHP_CLI_SERVER_WORKERS='4'),
    )
    processes.append(process)
    base = f'http://127.0.0.1:{port}'
    for _ in range(50):
        try:
            visit(browser(), base)
            return base
        except error.URLError:
            time.sleep(0.1)
    raise AssertionError('PHP server did not start')
