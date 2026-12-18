#!/usr/bin/env python3
"""Check portable definitions against the schema and a disposable installation."""
from html import unescape
from pathlib import Path
from urllib import error, parse, request
import json
import os
import re
import signal
import tempfile
import uuid
import zipfile

from jsonschema import Draft202012Validator

from support import archive, browser, check, checks, csrf, fresh_form, serve, sql, visit

root = Path(__file__).resolve().parents[1]
fixtures = root / 'tests/fixtures/form-definitions'
schema = json.loads((root / 'docs/schemas/formstead-form-v1.schema.json').read_text())
Draft202012Validator.check_schema(schema)
validator = Draft202012Validator(schema)
example = json.loads((root / 'docs/examples/formstead.json').read_text())
minimal = json.loads((fixtures / 'minimal.json').read_text())
maximum = {
    'schemaVersion': 1, 'language': 'en', 'name': '🌱' * 200,
    'allowedOrigins': ['https://' + ('a' * 60 + '.') * 4 + f'x{i}.test:65535' for i in range(20)],
    'fields': [{'name': 'f' + str(i).zfill(63), 'label': '🌱' * 120, 'type': 'textarea',
                'required': True, 'maxLength': 10000} for i in range(20)],
}
for valid in [example, minimal, maximum]:
    validator.validate(valid)
invalid_type = json.loads((fixtures / 'invalid-structure.json').read_text())
duplicate = json.loads((fixtures / 'invalid-semantic.json').read_text())
check('schema distinguishes structural and semantic checks',
      not validator.is_valid(invalid_type) and validator.is_valid(duplicate))


def preview(content=None, text='', path='/?view=edit'):
    boundary = uuid.uuid4().hex
    parts = []
    for name, value in [('csrf', token), ('action', 'form_import_preview'), ('definition', text)]:
        parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="{name}"\r\n\r\n{value}\r\n'.encode())
    if content is not None:
        parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="definition_file"; '
                     'filename="formstead.json"\r\nContent-Type: application/json\r\n\r\n'.encode() + content + b'\r\n')
    parts.append(f'--{boundary}--\r\n'.encode())
    req = request.Request(base + path, data=b''.join(parts),
                          headers={'Content-Type': 'multipart/form-data; boundary=' + boundary})
    try:
        response = client.open(req, timeout=10)
    except error.HTTPError as failure:
        response = failure
    with response:
        return response.status, response.read().decode()


def editor(body):
    section = body.split('<form class="form-editor"', 1)[1].split('</form>', 1)[0]
    data = {'action': 'form_save'}
    for tag in re.findall(r'<input [^>]+>', section):
        if 'type="checkbox"' in tag and 'checked' not in tag:
            continue
        name = re.search(r'name="([^"]+)"', tag)[1]
        data[name] = unescape(re.search(r'value="([^"]*)"', tag)[1])
    for name, options in re.findall(r'<select [^>]*name="([^"]+)"[^>]*>(.*?)</select>', section, re.S):
        data[name] = re.search(r'value="([^"]*)"[^>]* selected', options)[1]
    data['origins'] = unescape(re.search(r'<textarea [^>]*name="origins"[^>]*>(.*?)</textarea>', section, re.S)[1])
    return data


def export(form_id):
    path = f'/?view=edit&id={form_id}&tab=settings'
    status, body, headers = visit(client, base, {'action': 'form_export', 'csrf': token}, path)
    assert status == 200 and headers.get_content_type() == 'application/json'
    assert headers['Content-Disposition'] == 'attachment; filename="formstead.json"'
    assert headers['Cache-Control'] == 'no-store' and len(body.encode()) <= 48 * 1024
    definition = json.loads(body)
    validator.validate(definition)
    return definition


def create(draft):
    size = len(parse.urlencode(draft).encode())
    assert size <= 65536, size
    status, _, headers = visit(client, base, draft, '/?view=edit')
    assert status == 303, status
    return int(re.search(r'id=(\d+)', headers['Location'])[1])


if sql('SHOW TABLES'):
    raise SystemExit('Definition acceptance requires its own empty database.')

processes, logs = [], []
with tempfile.TemporaryDirectory(prefix='formstead-definition-') as directory:
    folder = Path(directory)
    with zipfile.ZipFile(archive) as package:
        package.extractall(folder)
    try:
        base = serve(folder, processes, logs)
        client = browser()
        setup = fresh_form(client, base)
        assert visit(client, base, setup)[0] == 303
        _, login, _ = visit(client, base)
        assert visit(client, base, {'action': 'login', 'csrf': csrf(login), 'email': setup['email'],
                                    'password': setup['password']})[0] == 303
        _, body, _ = visit(client, base, path='/?view=edit')
        token = csrf(body)
        for action in ['form_import_preview', 'form_export']:
            payload = {'action': action, 'csrf': 'invalid'}
            check(action + ' requires login and CSRF',
                  all(visit(c, base, payload, '/?view=edit')[0] == 403 for c in (client, browser())))
        check('no export for new or missing form',
              [visit(client, base, {'action': 'form_export', 'csrf': token}, '/?view=edit&id=' + i)[0]
               for i in ('0', '999')] == [422, 404])
        check('exactly one nonempty source required',
              all(preview(*args)[0] == 422 for args in [(), (b'',), (b'{}', '{}'), (b'\xff',)]))
        check('definition and request byte limits enforced',
              preview(b' ' * 49153)[0] == 413 and preview(text='x' * 65536)[0] == 413)
        invalid = [
            invalid_type, duplicate, [], {}, {**example, 'fields': {}}, {**example, 'fields': []},
            {**example, 'fields': maximum['fields'] + example['fields'][:1]},
            {**example, 'language': 'de'}, {k: v for k, v in example.items() if k != 'language'},
            {**example, 'schemaVersion': 2}, {**example, 'active': True},
            {**example, 'notification_recipient': 'private@example.test'}, {**example, 'id': 1},
            {**example, 'allowedOrigins': []}, {**example, 'allowedOrigins': ['http://public.example']},
            {**example, 'allowedOrigins': ['https://example.com/']},
            {**example, 'allowedOrigins': ['https://example.com:80foo']},
            {**example, 'allowedOrigins': ['https://example.com:']},
            {**example, 'allowedOrigins': ['https://example.com:65536']},
            {**example, 'allowedOrigins': ['https://a.test\nhttps://b.test']},
            {**example, 'allowedOrigins': ['https://a.test\u2028https://b.test']},
        ]
        for change in [{'maxLength': 0}, {'maxLength': 10001}, {'maxLength': '2'}, {'type': 'file'},
                       {'label': ' '}, {'required': 1}, {'name': '1foo'}, {'extra': True}]:
            invalid.append({**example, 'fields': [{**example['fields'][0], **change}]})
        for item in invalid:
            raw = json.dumps(item)
            assert preview(text=raw)[0] == 422 and preview(raw.encode())[0] == 422, item
        check('malformed input and trailing bytes rejected', preview(b'{')[0] == 422
              and preview(json.dumps(example).encode() + b'!')[0] == 422)
        status, invalid_page = preview(text=json.dumps(invalid_type))
        check('field error identifies the path and keeps the editable JSON',
              status == 422 and 'fields[0].required' in invalid_page
              and json.dumps(invalid_type) in unescape(invalid_page) and '</html>' in invalid_page)
        status, body = preview(text=json.dumps(minimal))
        draft = editor(body)
        check('editable normalized preview with safe defaults',
              status == 200 and draft['origins'] == 'https://example.test\nhttp://localhost:4321'
              and draft['active'] == '0' and draft['revision'] == '0' and draft['notification_recipient'] == ''
              and draft['embed_language'] == 'pl' and 'fields[0][required]' not in draft
              and draft['fields[0][label]'] == minimal['fields'][0]['label'] and '<pytania>' not in body)
        check('errors, preview and cancel do not create records',
              visit(client, base, path='/?view=edit')[0] == 200 and not sql('SELECT * FROM fs_forms'))
        check('save revalidates modified preview',
              visit(client, base, {**draft, 'fields[0][max_length]': '0'}, '/?view=edit')[0] == 422
              and not sql('SELECT * FROM fs_forms'))
        a = create({**draft, 'active': '1', 'notification_recipient': 'private@example.test'})
        original = sql('SELECT * FROM fs_forms')[0]
        check('cannot import into existing record', preview(text=json.dumps(example), path=f'/?view=edit&id={a}')[0] == 422)
        definition = export(a)
        check('export limited to normalized portable properties',
              definition == {**minimal, 'allowedOrigins': draft['origins'].splitlines()})
        serialized = json.dumps(definition, ensure_ascii=False).encode()
        status, body = preview(serialized + b' ' * (49152 - len(serialized)))
        check('48 KiB file accepted without writing', status == 200 and sql('SELECT * FROM fs_forms') == [original])
        b = create(editor(body))
        copy = sql(f'SELECT * FROM fs_forms WHERE id={b}')[0]
        check('round trip preserves definition and creates an independent inactive form',
              export(b) == definition and b != a and original['public_id'] != copy['public_id']
              and copy['active'] == 0 and copy['notification_recipient'] is None
              and sql(f'SELECT * FROM fs_forms WHERE id={a}') == [original])
        check('inactive copy cannot accept submissions',
              visit(client, base, {}, '/f/' + copy['public_id'], {'Origin': 'https://example.test'})[0] == 404)
        # Simulate text saved by previous versions and verify the export remains portable.
        sql("UPDATE fs_forms SET name = CONCAT('Legacy', CHAR(10 USING utf8mb4), 'form'), definition = "
            "JSON_SET(definition, '$[0].label', CONCAT('Old', CHAR(13, 10 USING utf8mb4), 'label')) "
            f"WHERE id={a}")
        legacy = sql(f'SELECT * FROM fs_forms WHERE id={a}')[0]
        portable = export(a)
        status, body = preview(text=json.dumps(portable))
        check('legacy multiline names and labels export as importable single-line text',
              portable['name'] == 'Legacy form' and portable['fields'][0]['label'] == 'Old label'
              and status == 200 and export(create(editor(body))) == portable
              and sql(f'SELECT * FROM fs_forms WHERE id={a}') == [legacy])
        check('editor and importer reject malformed origins',
              all(visit(client, base, {**draft, 'origins': origin}, '/?view=edit')[0] == 422
                  for origin in ['https://example.com:80foo', 'https://example.com:', 'https://example.com:65536']))
        for item in [example, maximum]:
            status, body = preview(text=json.dumps(item, ensure_ascii=False))
            assert status == 200
            check('round trip including language ' + str(item['language']), export(create(editor(body))) == item)
        assert visit(client, base, {'action': 'save_language', 'csrf': token, 'language': 'pl'})[0] == 303
        check('Polish errors preserve field paths', 'fields[0].required — Brak wartości' in preview(text=json.dumps(invalid_type))[1])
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
