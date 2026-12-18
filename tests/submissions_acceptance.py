#!/usr/bin/env python3
"""Verify the public fetch contract on a clean install or panel ZIP update."""
from concurrent.futures import ThreadPoolExecutor
from html import unescape
from pathlib import Path
from urllib import error, request
import hashlib
import hmac
import json
import os
import re
import signal
import subprocess
import tempfile
import time
import zipfile

from support import archive, browser, check, checks, csrf, fresh_form, serve, sql, visit


def submit(url, *, fields=None, key='attempt', origin='https://site.example.test', method='POST',
           content_type='application/json', raw=None, preflight_headers='Content-Type, Idempotency-Key',
           accept_language=None):
    headers = {'Content-Type': content_type, 'Idempotency-Key': key}
    if origin is not None:
        headers['Origin'] = origin
    if accept_language is not None:
        headers['Accept-Language'] = accept_language
    if method == 'OPTIONS':
        headers.update({'Access-Control-Request-Method': 'POST', 'Access-Control-Request-Headers': preflight_headers})
    data = None
    if method == 'POST':
        data = raw if raw is not None else json.dumps({'fields': fields}).encode()
    try:
        response = request.urlopen(request.Request(url, data=data, headers=headers, method=method), timeout=10)
    except error.HTTPError as failure:
        response = failure
    with response:
        body = response.read()
        return response.status, json.loads(body) if body else {}, response.headers


def count(table):
    return sql(f'SELECT COUNT(*) AS total FROM {table}')[0]['total']


def test_submission_contract(base, public_id, folder):
    url = f'{base}/f/{public_id}'
    docs = Path(__file__).resolve().parents[1] / 'docs'
    example = json.loads((docs / 'examples/contact.json').read_text())
    contract = (docs / 'submissions.md').read_text()
    messages = example['responses']
    check('published API examples match the fixture',
          [json.loads(block) for block in re.findall(r'```json\n(.*?)\n```', contract)] == list(messages.values())
          and json.loads(re.search(r'\n({.*})\n```', contract)[1]) == example['request'])
    valid = example['request']['fields']
    origin = 'https://site.example.test'
    sessions = folder / 'formstead/storage/sessions'
    before_sessions = set(sessions.iterdir())

    status, _, headers = submit(url, method='OPTIONS')
    check('preflight allows fetch headers without starting a session', status == 204
          and headers['Access-Control-Allow-Origin'] == origin
          and headers['Access-Control-Allow-Methods'] == 'POST'
          and 'Idempotency-Key' in headers['Access-Control-Allow-Headers']
          and 'Access-Control-Request-Headers' in headers['Vary']
          and count('fs_submission_limits') == 0
          and 'Set-Cookie' not in headers and set(sessions.iterdir()) == before_sessions)
    status, _, headers = submit(url, method='OPTIONS', origin='https://other.example.test')
    check('unlisted preflight has no CORS access', status == 403 and 'Access-Control-Allow-Origin' not in headers)
    check('preflight rejects extra headers', submit(url, method='OPTIONS', preflight_headers='X-Other')[0] == 400)
    check('missing, null and unlisted origins are denied', all(
        submit(url, fields=valid, origin=blocked)[0] == 403
        for blocked in [None, 'null', 'https://other.example.test', 'https://site.example.test:8443']
    ))
    check('unknown form and unsupported method', submit(url.replace(public_id, '0' * 32), fields=valid)[0] == 404
          and submit(url, method='GET')[0] == 405)

    status, body, headers = submit(url, raw=json.dumps(example['request']).encode())
    check('documented response shape', {**body, 'receipt': messages['201']['receipt']} == messages['201'])
    receipt = body.get('receipt', '')
    check('201 persists values, revision and field snapshots without echoing data', status == 201
          and re.fullmatch('[a-f0-9]{32}', receipt)
          and set(body) == {'ok', 'receipt'}
          and headers['Access-Control-Allow-Origin'] == origin and 'Set-Cookie' not in headers
          and set(sessions.iterdir()) == before_sessions)
    record = sql('SELECT * FROM fs_submissions')[0]
    check('database contains the response receipt and historical label', record['receipt'] == receipt
          and json.loads(record['values_json']) == valid and record['form_revision'] == 1
          and json.loads(record['fields_snapshot'])[0]['label'] == 'Imię')
    check('retry returns the same receipt with fields in a different order',
          submit(url, fields=dict(reversed(list(valid.items()))))[:2] == (201, body) and count('fs_submissions') == 1)
    check('changing the response language preserves the idempotency receipt',
          submit(url, fields=valid)[:2] == (201, body) and count('fs_submissions') == 1)
    check('changed content under a live key conflicts', submit(url, fields={**valid, 'name': 'Inne'})[:2] == (409, messages['409']))
    check('documented invalid email', submit(url, fields={**valid, 'email': 'bad'}, key='bad-email')[:2] == (422, messages['422']))
    sql('UPDATE fs_forms SET definition = REPLACE(definition, \'"name":"name"\', \'"name":"new_name"\'), revision = 2')
    check('retry still works after revision change', submit(url, fields=valid)[:2] == (201, body))
    sql('UPDATE fs_forms SET definition = REPLACE(definition, \'"name":"new_name"\', \'"name":"name"\')')
    sql("UPDATE fs_forms SET allowed_origins = '[\"https://replacement.example.test\"]'")
    check('revoked origin blocks replay', submit(url, fields=valid)[0] == 403)
    sql("UPDATE fs_forms SET allowed_origins = '[\"https://site.example.test\",\"http://127.0.0.1:5173\"]', active=0")
    check('disabled form rejects replay', submit(url, fields=valid)[0] == 404)
    sql('UPDATE fs_forms SET active=1')

    sql('DELETE FROM fs_submission_limits')
    bad_inputs = [
        (b'{', 400),
        (b'{"fields":[]}', 400),
        (b'{"fields":{"name":"\xff"}}', 400),
        (b'{"fields":{"name":{"inner":"x"}}}', 400),
        (b'{"fields":{},"extra":true}', 400),
        (b'{"fields":{}}' + b' ' * (65537 - len(b'{"fields":{}}')), 413),
    ]
    for raw, expected in bad_inputs:
        check('reject malformed, oversized or unsupported JSON payload', submit(url, raw=raw)[0] == expected)
    status, body, headers = submit(url, fields={'name': '\u00a0', 'email': 'broken', 'unexpected': 'private string'}, key='invalid')
    check('422 includes named errors and CORS without echoing submitted content', status == 422
          and set(body['errors']) == {'name', 'email'}
          and 'private string' not in json.dumps(body) and headers['Access-Control-Allow-Origin'] == origin)
    check('content type and idempotency key are required', submit(url, fields=valid, content_type='text/plain')[0] == 415
          and submit(url, fields=valid, key='bad key')[0] == 400)
    check('only the successful submission and its key remain', count('fs_submissions') == 1 and count('fs_submission_keys') == 1)

    sql('DELETE FROM fs_submission_limits')
    exact = {'name': 'ą' * 10, 'email': 's.example@example.test'}
    encoded = json.dumps({'fields': exact}).encode()
    check('exact byte boundary and UTF-8 character limit accepted',
          submit(url, raw=encoded + b' ' * (65536 - len(encoded)), key='boundary')[0] == 201)
    check('character over limit rejected', submit(url, fields={**exact, 'name': exact['name'] + 'ą'}, key='long')[0] == 422)
    status, _, _ = submit(url, raw=b'{"fields":{},"website":"bot"}', key='honeypot')
    check('honeypot returns success without adding a record or key',
          status == 201 and count('fs_submissions') == 2 and count('fs_submission_keys') == 2)
    sql("UPDATE fs_submission_keys SET expires_at=UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE request_key='attempt'")
    renewed = submit(url, fields=valid)
    check('expired key can be reused atomically before pruning', renewed[0] == 201
          and renewed[1]['receipt'] != receipt and count('fs_submissions') == 3 and count('fs_submission_keys') == 2)

    sql("CREATE TRIGGER test_reject_key BEFORE INSERT ON fs_submission_keys FOR EACH ROW "
        "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'synthetic failure'")
    try:
        status, body, headers = submit(url, fields=valid, key='rollback')
        check('transaction rolls back the submission on failure to save its key',
              status == 503 and body['code'] == 'unavailable' and body['reference']
              and headers['Access-Control-Allow-Origin'] == origin and count('fs_submissions') == 3
              and count('fs_submission_keys') == 2)
    finally:
        sql('DROP TRIGGER test_reject_key')

    sql('DELETE FROM fs_submission_limits')
    with ThreadPoolExecutor(max_workers=8) as executor:
        results = list(executor.map(lambda _: submit(url, fields=valid, key='parallel'), range(8)))
    check('parallel retry stores one submission and returns one receipt', all(result[0] == 201 for result in results)
          and len({result[1]['receipt'] for result in results}) == 1 and count('fs_submissions') == 4)

    if time.time() % 60 > 54:
        time.sleep(61 - time.time() % 60)
    sql('DELETE FROM fs_submission_limits')
    with ThreadPoolExecutor(max_workers=12) as executor:
        results = list(executor.map(lambda index: submit(url, raw=b'{', key=f'limited-{index}'), range(12)))
    limited = [result for result in results if result[0] == 429]
    check('documented rate limit', all(r[1] == messages['429'] for r in limited))
    check('concurrent invalid attempts exhaust exactly ten IP slots',
          sorted(result[0] for result in results) == [400] * 10 + [429] * 2
          and all(1 <= int(result[2]['Retry-After']) <= 60
                  and result[2]['Access-Control-Expose-Headers'] == 'Retry-After' for result in limited))
    installation = sql('SELECT installation_id FROM fs_installation')[0]['installation_id']
    row = sql('SELECT id FROM fs_forms')[0]
    window = sql('SELECT DISTINCT window_started FROM fs_submission_limits')[0]['window_started']
    bucket = hmac.new(installation.encode(), f"submission:{row['id']}:{window}:all".encode(), hashlib.sha256).hexdigest()
    sql(f"UPDATE fs_submission_limits SET attempts=IF(bucket='{bucket}', 100, 0)")
    check('form-wide ceiling applies independently of the IP ceiling',
          submit(url, fields=valid, key='form-wide', origin='http://127.0.0.1:5173')[0] == 429)
    sql("UPDATE fs_submission_keys SET expires_at=UTC_TIMESTAMP() - INTERVAL 1 SECOND WHERE request_key='boundary'")
    sql('UPDATE fs_submission_limits SET expires_at=UTC_TIMESTAMP() - INTERVAL 1 SECOND')
    result = subprocess.run(['php', str(folder / 'formstead/bin/formstead'), '--prune-submissions'],
                            capture_output=True, text=True, timeout=10, check=True)
    stats = json.loads(result.stdout)
    check('prune deletes only expired state', stats['expired_keys_removed'] == 1 and stats['expired_limits_removed'] == 2
          and count('fs_submissions') == 4 and count('fs_submission_keys') == 2 and count('fs_submission_limits') == 0)

    marker = folder / 'formstead/storage/update-state.json'
    marker.write_text('{}')
    try:
        status, body, headers = submit(url, fields=valid)
        panel_status, panel_body, panel_headers = visit(browser(), base)
        check('maintenance returns JSON with retry guidance and no unverified CORS',
              status == 503 and body['code'] == 'unavailable' and headers['Retry-After'] == '60'
              and 'Access-Control-Allow-Origin' not in headers)
        check('maintenance page links to the updater in the installation language',
              panel_status == 503 and panel_headers['Content-Language'] == 'en'
              and '<a href="/update.php">Open the updater</a>' in panel_body)
        status, body, headers = submit(url, fields=valid, accept_language='pl')
        check('maintenance response uses the installation language without loading the application',
              status == 503 and body == {'ok': False, 'code': 'unavailable', 'message': 'The form is temporarily unavailable.'}
              and headers['Content-Language'] == 'en' and headers['Retry-After'] == '60'
              and 'Access-Control-Allow-Origin' not in headers)
    finally:
        marker.unlink()


def test_embedded_languages(client, base, saved):
    edit_path = '/?view=edit&id=' + str(saved['id'])
    status, panel, _ = visit(client, base, path=edit_path)
    endpoint = f"{base}/f/{saved['public_id']}"
    assert status == 200
    english = unescape(re.search(r'<textarea id="integration-code"[^>]*>(.*?)</textarea>', panel, re.S)[1])
    check('an inherited language generates English code with the saved field labels',
          f'lang="en" data-endpoint="{endpoint}"' in english
          and f'id="fs-{saved["public_id"]}-en-name"' in english
          and 'Imię</label>' in english and 'Email &#123;address&#125;</label>' in english
          and '<button type="submit" disabled>Send</button>' in english
          and 'Thank you. Your message was sent.' in english)
    status, installation, _ = visit(client, base)
    assert status == 200 and visit(client, base, {'csrf': csrf(installation), 'action': 'save_language', 'language': 'pl'})[0] == 303
    _, panel, _ = visit(client, base, path=edit_path)
    polish = unescape(re.search(r'<textarea id="integration-code"[^>]*>(.*?)</textarea>', panel, re.S)[1])
    check('an inherited language follows the Polish panel without editing the saved form',
          f'lang="pl" data-endpoint="{endpoint}"' in polish
          and f'id="fs-{saved["public_id"]}-pl-name"' in polish
          and 'Imię</label>' in polish and 'Email &#123;address&#125;</label>' in polish
          and '<button type="submit" disabled>Wyślij</button>' in polish
          and 'Dziękujemy. Wiadomość została wysłana.' in polish
          and sql('SELECT definition, revision FROM fs_forms WHERE id = ' + str(saved['id']))[0]
          == {key: saved[key] for key in ('definition', 'revision')})

    fields = {'name': 'Przykładowa za długa nazwa', 'email': 'invalid'}
    for configured, expected_language, expected_message, expected_errors in [
        (None, 'pl', 'Sprawdź wskazane pola.',
         {'name': 'Wartość przekracza limit 10 znaków.', 'email': 'Podaj poprawny adres e-mail.'}),
        ('en', 'en', 'Check the highlighted fields.',
         {'name': 'The value exceeds the 10-character limit.', 'email': 'Enter a valid email address.'}),
    ]:
        if configured:
            sql("UPDATE fs_forms SET embed_language='en'")
        status, payload, headers = submit(endpoint + '?lang=de', fields=fields, key='localized-validation',
                                          accept_language='en' if expected_language == 'pl' else 'pl')
        check('localized field errors follow the saved language or installation default: ' + expected_language,
              status == 422 and headers['Content-Language'] == expected_language
              and headers['Access-Control-Allow-Origin'] == 'https://site.example.test'
              and payload == {'ok': False, 'code': 'validation_failed', 'message': expected_message, 'errors': expected_errors})
    status, payload, headers = submit(endpoint, method='OPTIONS')
    check('short address allows ordinary browser preflight',
          status == 204 and payload == {} and headers['Access-Control-Allow-Origin'] == 'https://site.example.test')


if sql('SHOW TABLES'):
    raise SystemExit('Submission acceptance requires a dedicated empty database.')

processes, logs = [], []
with tempfile.TemporaryDirectory(prefix='formstead-submissions-') as directory:
    folder = Path(directory)
    with zipfile.ZipFile(archive) as package:
        package.extractall(folder)
    try:
        base = serve(folder, processes, logs)
        client = browser()
        setup = fresh_form(client, base)
        check('install from extracted ZIP', visit(client, base, setup)[0] == 303)
        _, body, _ = visit(client, base)
        check('log in before configuring form',
              visit(client, base, {'action': 'login', 'csrf': csrf(body), 'email': setup['email'], 'password': setup['password']})[0] == 303)
        _, body, _ = visit(client, base, path='/?view=edit')
        form = {'csrf': csrf(body), 'action': 'form_save', 'revision': '0', 'name': 'Kontakt', 'active': '1',
                'origins': 'https://site.example.test\nhttp://127.0.0.1:5173'}
        for index, (name, label, kind, length) in enumerate([('name', 'Imię', 'text', '10'), ('email', 'Email {address}', 'email', '254')]):
            for prop, value in {'name': name, 'label': label, 'type': kind, 'required': '1', 'max_length': length}.items():
                form[f'fields[{index}][{prop}]'] = value
        check('configure form through the panel', visit(client, base, form, path='/?view=edit')[0] == 303)
        saved = sql('SELECT * FROM fs_forms')[0]
        public_id = saved['public_id']
        test_submission_contract(base, public_id, folder)
        latest = sql('SELECT * FROM fs_forms')[0]
        test_embedded_languages(client, base, latest)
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
