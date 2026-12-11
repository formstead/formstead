# Install Formstead

## Prepare the host

Use a dedicated domain or subdomain with HTTPS. Select PHP 8.5 or later for both the web server and CLI, with PDO MySQL, sessions, OpenSSL, mbstring and ZIP. Create a separate, empty MariaDB 11.4 or later database. Its user needs permission to create the schema and read and write its data. Configure Apache to honour the supplied `.htaccess` files and enable mod_rewrite, or configure equivalent routing on your server.

1. Download the install ZIP and its matching checksum file from the same Formstead release. In the download directory run `shasum -a 256 -c formstead-0.1.0-install.zip.sha256` (or use `sha256sum -c`).
2. Extract the ZIP locally. Upload `public_html/` and `formstead/` as siblings, including hidden files. Keep the license and third-party notices with the installation.
3. Set the document root to `public_html/`. The private `formstead/` directory must be outside **every** public document root and alias. Requests to `/f/<code>` must reach `public_html/index.php`. PHP needs write access to `formstead/storage/` and `formstead/storage/sessions/`. Restrict these directories to the hosting account where possible.
4. Open the HTTPS site, choose a language, enter the database credentials and set the administrator email and password (12–72 bytes). Complete setup as soon as the site becomes accessible. The installer closes after it writes the private configuration. If setup is interrupted, retry with the same database, administrator credentials and private files.
5. Sign in, open **Installation status** and copy the CLI command shown there. Schedule it once every five minutes (`*/5 * * * *`). After its first run, check the timestamp in the panel. Generate a password recovery code and store it in a password manager.

On a DirectAdmin host, confirm which directory serves HTTPS and use the PHP 8.5 CLI path supplied by your host. For a local preview, extract the ZIP and run `php -S 127.0.0.1:8085 -t public_html` from its root. Open <http://127.0.0.1:8085/>.

## Receive the first submission

Create an active form. Add the exact origin of the page that will send it, including its scheme and any non-default port. Configure the fields and save. Under **Integration**, copy the embed code into the page. Submit from that page and open **Submissions** to verify the field values.

The generated endpoint is `/f/<code>`. API messages use the form’s language or inherit the installation language. The embed includes button and status text in the language selected when you copied it. After changing fields or embed language, copy the updated HTML to the website. A successful request returns HTTP 201 and a receipt. Repeating the same payload with the same idempotency key within 24 hours returns that receipt.

## SMTP notifications

Under **SMTP settings**, enter the server, port, encryption mode, credentials, approved sender address and default recipient. Use STARTTLS or implicit TLS as specified by your mail provider. Save the configuration and request a test email. The next cron run makes one delivery attempt, including while notifications are paused. Check its result in the panel and the recipient’s mailbox before enabling notifications.

New submissions enqueue notifications while delivery is enabled. Each message links to the private inbox. Set a recipient on an individual form to override the default. Pending deliveries use the current settings at the next attempt. Pausing delivery also pauses creation of new jobs. After a temporary SMTP failure, retries become eligible after 5 and 15 minutes. A failed delivery can be retried in the submission details.

## Export and retention

Use **Submissions → Export CSV** to select a form and an inclusive UTC date range. Import the file as UTF-8 with a semicolon delimiter. Each field occupies one row. The export has fixed Polish headers and status values. A literal text prefix protects cells that might otherwise be interpreted as spreadsheet formulas. Use a smaller date range if the result exceeds 1,000 submissions or 16 MiB.

Automatic deletion starts paused. In the retention settings, save the number of days and calculate a preview. The preview covers existing submissions from **all forms**, including associated queued deliveries. Enable deletion only after reviewing that scope. The next eligible cron run can delete matching records immediately. Changing the period pauses automatic deletion again.

Cron checks eligibility daily and removes up to 2,000 submissions per run. Deleting a submission also deletes its delivery job. Backups, downloaded exports, hosting logs and delivered email each have their own retention period.

## Maintenance

Use the single scheduled command `php /path/to/formstead/bin/formstead --run-cron`. It checks the installation, prunes expired submission keys and limits, runs due retention and processes notifications. For diagnostics, `--status` reports database and schema information. Record any event ID shown by the panel and look for it in the PHP error log.

Back up the database and private files together. For password recovery, interrupted updates or loss of configuration, follow the [recovery procedures](UPGRADE.md).
