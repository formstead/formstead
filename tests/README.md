# Acceptance tests

Build the release ZIPs with `python3 scripts/build.py` from the repository root. The tests exercise extracted packages through HTTP and PHP CLI. Use Python 3, PHP 8.5 or later with the extensions listed in the [installation guide](../INSTALL.md), and MariaDB 11.4 or later, MySQL 8.0, or MySQL 8.4. The tests use a multi-worker PHP development server on loopback and POSIX process groups.

Give **each** `tests/*_acceptance.py` script its own empty, disposable database. Some scenarios change credentials, create triggers, delete rows or restore snapshots. The test account needs full privileges on its test database. If binary logging is enabled on a disposable MySQL test server, enable `log_bin_trust_function_creators` there so the test account can create fixture triggers. Set the following variables for your environment:

| Variable | Value |
| --- | --- |
| `FORMSTEAD_TEST_DB_HOST`, `FORMSTEAD_TEST_DB_PORT` | Local database host and port (defaults: 127.0.0.1 and 13385) |
| `FORMSTEAD_TEST_DB_NAME` | Empty database for this scenario |
| `FORMSTEAD_TEST_DB_USER`, `FORMSTEAD_TEST_DB_PASSWORD` | Disposable database credentials |
| `FORMSTEAD_TEST_SMTP_PORT`, `FORMSTEAD_TEST_MAILPIT_PORT` | Loopback SMTP and HTTP API ports on an empty Mailpit instance for mail-related scenarios |

For example, with the database credentials already exported:

```sh
FORMSTEAD_TEST_DB_NAME=formstead_test_install python3 tests/installer_acceptance.py
FORMSTEAD_TEST_DB_NAME=formstead_test_forms python3 tests/forms_acceptance.py
```

The SMTP, SMTP settings, SMTP test, notification recipients and cron suites also require Mailpit. Use a fresh mailbox for each. The updater suite builds its candidate package from the current release. A passing script prints its assertion count and exits with status zero.

For `updater_transition_acceptance.py`, also build with `--from-0.1.0`, set `FORMSTEAD_TEST_ORIGINAL_ARCHIVE` to the original published install ZIP, and use a disposable MariaDB database. Run this suite separately from the ordinary acceptance tests.

## Portable form definitions

The schema validator is a development dependency only. From the repository root, set up a disposable Python environment and run the HTTP suite with a fresh database and the credentials above.

```sh
python3 -m venv /tmp/formstead-schema-venv
/tmp/formstead-schema-venv/bin/pip install 'jsonschema>=4.18,<5'
FORMSTEAD_TEST_DB_NAME=formstead_test_definition /tmp/formstead-schema-venv/bin/python tests/form_definition_acceptance.py
```

The suite checks the published example, structural and semantic errors, uploads and pasted JSON, authorization, preview without writes, cancellation, revalidation, saved settings, and export/import with a new endpoint. It generates the maximum fixture in memory, including 20 long Unicode labels and 20 origins, and validates each exported document with JSON Schema 2020-12. Formstead itself validates locally in PHP without downloading the schema.

## Standalone agent skill

After editing the hosting guide, example, schema or submission API, run `python3 scripts/sync_skill.py`. Run `python3 scripts/sync_skill.py --check` and `python3 tests/skill.py` to reproduce the CI checks for byte equality and the isolated folder. The HTTP definition suite above validates the canonical example against the full schema and the panel. For a manual test copy only `skills/formstead` into a clean website project following [the skill guide](../docs/skill.md). Check the owner handoff before connecting a local mock. Keep the skill out of both hosting ZIPs.

## Generated embed

Run the JavaScript emitted by the PHP template against simulated HTTP responses with
\`node --test tests/embed.test.mjs\`. This check uses PHP and Node.js 22+.
