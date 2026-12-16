# Updates, backup and recovery

## Apply a release

1. Read the target release notes and take an off-host backup of the database, application files and private storage. Download the official update ZIP and verify its SHA-256 file.
2. Sign in and open **ZIP update** or visit `/update.php` over HTTPS. Select the `-update.zip` and submit it. PHP must be able to replace the application files and write the included documentation and license files at the installation root.
3. The updater checks the package manifest, file hashes and updater compatibility. It enters maintenance mode and creates a private code backup and SQL snapshot. Wait for the completion message.
4. Open the panel and check the installed version. Submit a test form from its website, verify the receipt in the inbox and check the next cron result.

### Upgrade from the original Formstead 0.1.0 package

Use the release's `-update-from-0.1.0.zip` and matching checksum file. Verify the checksum and upload the ZIP through **ZIP update**. The original updater checks the package and creates the backups, then the update installs the new updater. Use the regular `-update.zip` for subsequent updates. This transition keeps the existing database engine.

## Interrupted update

Open `/update.php` and choose **Resume update**. You can sign in there during maintenance. **Restore previous files** requires the previous schema and intact file backups. The new updater checks their recorded checksums before restoring any files. If a file backup is damaged, try resuming from the staged package. If neither action succeeds, restore matching application files, database and private configuration from your off-host backup.

Each update has a private directory under `formstead/storage/updates/`. It contains a `backup/` of replaced files, `database.sql` and `job.json`. The new updater and the transition record file backup checksums in `backup-checksums.json`. The SQL snapshot includes submissions and administrator password hashes. Store backups privately and remove obsolete snapshots after verifying the update.

## Lost administrator password

Generate a recovery code while signed in and save it before leaving the page. Generating another code revokes the old one. To reset a lost password, choose **Recover password** at sign-in, enter the saved code and set a new password. Save the replacement code immediately. The reset revokes existing panel and updater sessions and works independently of SMTP.

## Lost private configuration

Restore a matching backup of private storage if available. Otherwise, upload the matching install ZIP’s application files, preserving surviving private files. Ensure the storage and session directories are writable. Open the installer and choose **Reconnect an existing database after losing the configuration**. Enter the existing database credentials and the current administrator email and password. Reconnection preserves the database identity and account. Reconfigure any lost file-based settings, including SMTP and retention, and verify cron.

## Restore a database backup

1. Restrict access to the installation, pause its cron job and wait for the current run to finish.
2. Restore the matching application files, database and private configuration. If using the updater snapshot, restore its SQL and the matching files. Review SMTP and retention settings before re-enabling scheduled work.
3. Remove `sess_*` files from the restored private `formstead/storage/sessions/` directory, keeping the directory and permissions. A database restore can reactivate an earlier password and recovery code.
4. Sign in with the restored credentials, generate a temporary recovery code, sign out and use it to set a new password. Save the replacement code. Verify the new login, inbox, queued deliveries and retention preview before reopening the site and resuming cron.
