#!/usr/bin/env python3
"""Exercise the CSV export on a fresh installation and disposable database."""

from pathlib import Path
from urllib import request
import csv
import io
import json
import os
import re
import signal
import tempfile
import zipfile

from support import archive, browser, check, checks, csrf, fixture_sequence, fresh_form, package_manifest, serve, sql, visit


def fixture_json(value):
    return "CONVERT(0x" + json.dumps(value, ensure_ascii=False).encode().hex() + " USING utf8mb4)"


def fields(body):
    assert body.startswith('\ufeff')
    return list(csv.reader(io.StringIO(body[1:], newline=''), delimiter=';'))


if sql('SHOW TABLES'):
    raise SystemExit('CSV acceptance requires a dedicated empty database.')

sample = os.getenv('FORMSTEAD_EXPORT_TEST_SAMPLE')
target = package_manifest(archive)
processes, logs = [], []
inbox = '/?view=inbox'
origin = 'https://site.example.test'
message = 'Zażółć gęślą; "jaźń"\r\nDrugi wiersz'
headers_row = ['ID zgłoszenia', 'Otrzymano (UTC)', 'Rewizja formularza', 'Nazwa pola', 'Etykieta pola',
               'Wartość', 'Stan pola']

with tempfile.TemporaryDirectory(prefix='formstead-export-') as directory:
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

        _, body, _ = visit(client, base, path='/?view=edit')
        form = {'action': 'form_save', 'csrf': csrf(body), 'revision': '0', 'active': '1', 'origins': origin}
        for i, (name, label) in enumerate([('message', 'Wiadomość pierwotna'), ('empty', 'Pusta'),
                                           ('omitted', 'Opcjonalna'), ('text_value', '=1+1')]):
            form.update({f'fields[{i}][{key}]': val for key, val in
                         {'name': name, 'label': label, 'type': 'textarea', 'max_length': '10000'}.items()})
        assert visit(client, base, {**form, 'name': 'Kontakt'}, path='/?view=edit')[0] == 303
        assert visit(client, base, {**form, 'name': 'Inny formularz'}, path='/?view=edit')[0] == 303
        public_id = sql('SELECT public_id FROM fs_forms WHERE id=1')[0]['public_id']

        def submit(key, data):
            path = f'/f/{public_id}'
            submission = request.Request(base + path,
                                         data=json.dumps({'fields': data}).encode(),
                                         headers={'Origin': origin, 'Idempotency-Key': key,
                                                  'Content-Type': 'application/json'})
            with request.urlopen(submission, timeout=8) as response:
                assert response.status == 201

        submit('before-edit', {'message': message, 'empty': '', 'text_value': '=1+1'})
        assert visit(client, base, {**form, 'name': 'Kontakt', 'revision': '1',
                                    'fields[0][label]': 'Wiadomość po zmianie'}, path='/?view=edit&id=1')[0] == 303
        submit('after-edit', {'message': 'Po zmianie', 'text_value': '\u00a0\ufeff＋1+1'})
        sql("UPDATE fs_submissions SET created_at = CASE id WHEN 1 THEN '2026-12-01 00:00:00' "
            "ELSE '2026-12-02 23:59:59' END")

        def seed(form_id, date, values):
            sql("INSERT INTO fs_submissions (form_id, receipt, values_json, fields_snapshot, form_revision, created_at) "
                f"VALUES ({form_id}, REPLACE(UUID(),'-',''), {fixture_json(values)}, '[]', 1, '{date}')")

        seed(1, '2026-12-01 00:00:01', {'legacy': 'Stara wartość', 'legacy_control': '\t1', 'legacy_signed': '-123'})
        seed(1, '2026-12-01 00:00:02', {})
        seed(1, '2026-11-30 23:59:59', {'message': 'Przed zakresem'})
        seed(1, '2026-12-03 00:00:00', {'message': 'Po zakresie'})
        seed(2, '2026-12-02 12:00:00', {'message': 'Inny formularz'})
        before = sql('SELECT * FROM fs_submissions ORDER BY id')
        forms_before = sql('SELECT * FROM fs_forms ORDER BY id')
        jobs_before = sql('SELECT * FROM fs_notification_jobs')


        status, body, _ = visit(client, base, path=inbox + '&form=1')
        check('installed inbox shows preselected form, date controls and the CSV action',
              status == 200 and target['version'] in body and '<option value="1" selected>Kontakt</option>' in body
              and 'name="from" required' in body and 'name="to" required' in body and 'value="export_csv"' in body
              and sql('SELECT schema_version FROM fs_installation')[0]['schema_version'] == target['schema'])
        export = {'action': 'export_csv', 'csrf': csrf(body), 'form': '1', 'from': '2026-12-01', 'to': '2026-12-02'}

        def download(**changes):
            return visit(client, base, {**export, **changes}, path=inbox)

        status, body, response = download()
        check('CSV attachment uses UTF-8, no-store and the requested form and dates in the filename',
              status == 200 and response['Content-Type'] == 'text/csv; charset=UTF-8'
              and response['Cache-Control'] == 'no-store'
              and response['Content-Disposition'] == 'attachment; filename="formstead-zgloszenia-1-2026-12-01-2026-12-02.csv"')
        rows = fields(body)
        check('CSV schema, UTC inclusive day boundaries, and selected form',
              rows[0] == headers_row and {row[0] for row in rows[1:]} == {'1', '2', '3', '4'}
              and rows[1][1] == '2026-12-01 00:00:00' and rows[5][1] == '2026-12-02 23:59:59')
        check('original and edited revision labels, Polish characters, separator, quotes and newlines survive',
              rows[1][2:] == ['1', 'message', 'Wiadomość pierwotna', message, 'Przesłane']
              and rows[5][2:] == ['2', 'message', 'Wiadomość po zmianie', 'Po zmianie', 'Przesłane'])
        check('blank, omitted and legacy fields are distinguishable, including a legacy fieldless submission',
              rows[2][3:] == ['empty', 'Pusta', '', 'Przesłane']
              and rows[3][3:] == ['omitted', 'Opcjonalna', '', 'Pominięte']
              and rows[9][3:] == ['legacy', 'legacy', 'Stara wartość', 'Przesłane']
              and rows[12][3:] == ['', '', '', 'Brak pól'])
        check('formula-like historical labels and values get a literal prefix',
              rows[4][4:6] == ['Tekst: =1+1', 'Tekst: =1+1']
              and rows[8][5] == 'Tekst: \u00a0\ufeff＋1+1'
              and rows[10][5] == 'Tekst: \t1' and rows[11][5] == 'Tekst: -123')
        if sample:
            Path(sample).write_bytes(body.encode())

        status, body, _ = download(**{'from': '2026-12-02'})
        check('single day includes its last second', status == 200 and {row[0] for row in fields(body)[1:]} == {'2'})
        status, body, _ = download(**{'from': '2026-12-05', 'to': '2026-12-05'})
        check('no results gives only the header row', status == 200 and fields(body) == [headers_row])
        check('export leaves forms, read status, values and notification jobs intact',
              sql('SELECT * FROM fs_forms ORDER BY id') == forms_before
              and sql('SELECT * FROM fs_submissions ORDER BY id') == before and sql('SELECT * FROM fs_notification_jobs') == jobs_before)

        def rejected(result, code, message=''):
            status, body, response = result
            return status == code and response['Content-Disposition'] is None and not body.startswith('\ufeff') and message in body

        for label, changes, code in [
            ('missing form', {'form': ''}, 422),
            ('unknown form', {'form': '123456'}, 404),
            ('missing date', {'from': ''}, 422),
            ('nonexistent date', {'to': '2026-11-31'}, 422),
            ('reversed dates', {'from': '2026-12-03'}, 422),
            ('malformed form selection', {'form': '1,2'}, 422),
        ]:
            check(label + ' rejected before download', rejected(download(**changes), code))
        check('anonymous and bad CSRF requests cannot download CSV',
              rejected(visit(browser(), base, export, path=inbox), 403) and rejected(download(csrf='wrong'), 403))
        status, _, response = visit(client, base, path=inbox + '&action=export_csv&form=1&from=2026-12-01&to=2026-12-02')
        check('GET parameters never produce a CSV attachment', status == 200 and response['Content-Disposition'] is None)

        sql("INSERT INTO fs_submissions (form_id, receipt, values_json, fields_snapshot, form_revision, created_at) "
            f"SELECT 1, REPLACE(UUID(),'-',''), '{{}}', '[]', 1, '2026-12-08' FROM {fixture_sequence(1000)}")
        status, body, _ = download(**{'from': '2026-12-08', 'to': '2026-12-08'})
        check('exactly 1000 submissions are allowed', status == 200 and len(fields(body)) == 1001)
        seed(1, '2026-12-08', {})
        check('1001 submissions get an HTML error before attachment headers',
              rejected(download(**{'from': '2026-12-08', 'to': '2026-12-08'}), 422, 'more than 1,000 submissions'))
        sql("INSERT INTO fs_submissions (form_id, receipt, values_json, fields_snapshot, form_revision, created_at) "
            "SELECT 1, REPLACE(UUID(),'-',''), JSON_OBJECT('legacy', REPEAT('ą', 10000)), '[]', 1, '2026-12-09' "
            f"FROM {fixture_sequence(840)}")
        check('over 16 MiB gets an HTML error below the submission count limit',
              rejected(download(**{'from': '2026-12-09', 'to': '2026-12-09'}), 422, 'exceeds 16 MiB'))
        status, english_csv, _ = download()
        check('successful export still works after both limit errors', status == 200)
        _, status_page, _ = visit(client, base)
        assert visit(client, base, {'action': 'save_language', 'csrf': csrf(status_page), 'language': 'pl'})[0] == 303
        status, polish_csv, _ = download()
        check('changing the interface to Polish preserves the CSV bytes',
              status == 200 and polish_csv == english_csv)

        session_folder = folder / 'formstead/storage/sessions'
        signed_in = next(session for session in session_folder.iterdir() if 'admin_id|' in session.read_text())
        signed_in.write_text(re.sub(r'last_seen\|i:\d+;', 'last_seen|i:1;', signed_in.read_text()))
        check('expired session with previously valid CSRF cannot download CSV', rejected(download(), 403))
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
