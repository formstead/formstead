# Changelog

## 0.1.1

- Added support for MySQL 8.0 and 8.4 alongside MariaDB 11.4 and later. Retention and updater SQL backups work on both database engines.
- Added a one-time transition ZIP for the original 0.1.0 release. Install it through ZIP update to replace the updater automatically. Use the regular update ZIP for subsequent releases.
- Hardened interrupted update recovery. The updater checks the job record and file backup checksums before rollback, and can resume from the staged package.
- Clarified shared-hosting requirements, added a cPanel example with private files outside the document root, and made the installer and cron instructions independent of the hosting panel.

## 0.1.0

First public release of the standalone Formstead application.
