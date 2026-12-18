# Changelog

## 0.2.0

- Form imports and the editor now apply the same origin validation. Exports convert legacy multiline names and labels to single-line text.
- Generated forms now keep the entered values and retry key when HTTP 201 lacks a valid receipt. Refresh previously copied embeds to pick up this change.
- Added guided hosting setup, local trials and form migration to the offline skill.
- Added an optional Formstead skill for coding agents in the source distribution.
- Added portable form definitions. Preview JSON from a file or pasted text before creating a new form, and export saved settings without submissions or notification recipients.
- Added English and Polish instructions for coding agents under Integration. Review the saved form configuration and copy the instructions without granting panel access.

## 0.1.1

- Added support for MySQL 8.0 and 8.4 alongside MariaDB 11.4 and later. Retention and updater SQL backups work on both database engines.
- Added a one-time transition ZIP for the original 0.1.0 release. Install it through ZIP update to replace the updater automatically. Use the regular update ZIP for subsequent releases.
- Hardened interrupted update recovery. The updater checks the job record and file backup checksums before rollback, and can resume from the staged package.
- Clarified shared-hosting requirements, added a cPanel example with private files outside the document root, and made the installer and cron instructions independent of the hosting panel.

## 0.1.0

First public release of the standalone Formstead application.
