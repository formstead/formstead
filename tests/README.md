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
