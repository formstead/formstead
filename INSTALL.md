# Install Formstead

## Prepare the host

- Use a dedicated domain or subdomain with HTTPS. Point its document root to the real `public_html/` directory from the package. Configure Apache to honour the supplied `.htaccess` files and enable mod_rewrite, or configure equivalent protections and routing on your server. Requests to `/f/<code>` must reach `public_html/index.php`.
- Select PHP 8.5 or later for both web requests and CLI, with PDO MySQL (`pdo_mysql`), sessions, OpenSSL, mbstring and ZIP. Check the CLI version separately with the PHP executable your host supplies for cron.
- Create a separate, empty database on MariaDB 11.4 or later, MySQL 8.0, or MySQL 8.4. Use a dedicated database user with permission to create the InnoDB schema, including indexes and foreign keys, and to read and write its data. Check your database server with `SELECT VERSION();`. For new MySQL deployments, prefer [MySQL 8.4 LTS](https://dev.mysql.com/doc/refman/8.4/en/which-version.html).
- Keep `formstead/` beside `public_html/` and outside every public document root and alias, including any preview hostname. Web PHP must be able to load code from `formstead/` and write to `formstead/storage/` and `formstead/storage/sessions/`. If your host sets `open_basedir`, check that it allows those private paths. Restrict storage access to the hosting account where possible.
- For browser-based ZIP updates, PHP also needs permission to replace package files in both directories and to write the included documentation and license files in their common parent. Keep the package directory names and use physical directories for the update paths.

## Install the package

1. Download the install ZIP and its matching checksum file from the same Formstead release. In the download directory run `shasum -a 256 -c formstead-VERSION-install.zip.sha256` (or use `sha256sum -c`), replacing `VERSION` with the release version.
2. Extract the ZIP locally. Upload `public_html/` and `formstead/` as siblings, including hidden files. Keep the license and third-party notices with the installation. Confirm that the domain serves `public_html/` over HTTPS. On a DirectAdmin host that exposes a separate `private_html` setting for HTTPS, confirm that HTTPS serves the same `public_html/`.
3. Open the HTTPS site, choose a language, enter the database credentials and set the administrator email and password (12–72 bytes). Complete setup as soon as the site becomes accessible. The installer closes after it writes the private configuration. If setup is interrupted, retry with the same database, administrator credentials and private files.
4. Sign in, open **Installation status** and copy the CLI command shown there. Replace `php` with the absolute path to your host's PHP 8.5 or later CLI executable. Schedule the command once every five minutes (`*/5 * * * *`). After its first run, check the timestamp in the panel. Generate a password recovery code and store it in a password manager.

## cPanel example

Use the primary domain of a dedicated cPanel account. In **File Manager**, open **Home Directory** and enable **Show Hidden Files (dotfiles)**. Upload both folders into that home directory. If cPanel already created `public_html/`, place the package's public files directly in that directory.

```text
/home/account/
├── public_html/        # the primary domain's HTTPS document root
│   ├── .htaccess
│   ├── index.php
│   ├── update.php
│   └── assets/
└── formstead/          # private sibling, outside public_html
    ├── bin/formstead
    └── storage/
```

Check the primary domain's document root in **Domains** and the web PHP version in **MultiPHP Manager** or your host's PHP selector. Configure the schedule in **Cron Jobs** using the CLI path supplied by your provider and the private script path, for example `/home/account/formstead/bin/formstead`. For an addon domain or subdomain, the same layout requires an installation parent outside the primary domain's public directory. Some providers restrict additional document roots to `public_html/`, in which case use a dedicated account for this layout.

## Local preview

Extract the ZIP and run `php -S 127.0.0.1:8085 -t public_html` from its root. Open <http://127.0.0.1:8085/>.

## Receive the first submission

Create an active form. Add the exact origin of the page that will send it, including its scheme and any non-default port. Configure the fields and save. Under **Integration**, copy the embed code into the page. Submit from that page and open **Submissions** to verify the field values.

The generated endpoint is `/f/<code>`. API messages use the form’s language or inherit the installation language. The embed includes button and status text in the language selected when you copied it. After changing fields or embed language, copy the updated HTML to the website. A successful request returns HTTP 201 and a receipt. Repeating the same payload with the same idempotency key within 24 hours returns that receipt.

## Connect with a coding agent

On the saved form, open **Integration → Instructions for an AI agent**. Review the submission URL, allowed origins (including development hosts) and field labels before choosing **Copy AI instructions**. You can also select the text manually. Formstead generates the instructions locally. Pasting them into your coding agent shares the displayed information with that tool.

The instructions follow the panel language and specify the language of the form. Copy them again after changing the form, its status or language. Ask the agent to test with synthetic data first. A real submission can trigger email. Check the saved entry yourself in **Submissions**.

## Reuse a form definition

If your panel offers **Import a form from JSON** under **Create form**, paste a definition or choose one UTF-8 JSON file (up to 48 KiB). Previewing replaces unsaved editor changes. It does not write to the database. Check the normalized origins and fields, then choose **Create form**. This creates a separate form with a new submission URL. It starts disabled unless you change that setting. Review the notification recipient before enabling submissions. A blank recipient can use the installation default. Copy the new code or instructions from **Integration**.

Under **Settings**, choose **Download formstead.json** to export the saved revision. Review domain names and field labels before sharing. The file excludes IDs, activity status, notification recipients, submissions and the endpoint. It is not a backup. A null language inherits the destination installation language.

## SMTP notifications

Under **SMTP settings**, enter the server, port, encryption mode, credentials, approved sender address and default recipient. Use STARTTLS or implicit TLS as specified by your mail provider. Save the configuration and request a test email. The next cron run makes one delivery attempt, including while notifications are paused. Check its result in the panel and the recipient’s mailbox before enabling notifications.

New submissions enqueue notifications while delivery is enabled. Each message links to the private inbox. Set a recipient on an individual form to override the default. Pending deliveries use the current settings at the next attempt. Pausing delivery also pauses creation of new jobs. After a temporary SMTP failure, retries become eligible after 5 and 15 minutes. A failed delivery can be retried in the submission details.

## Export and retention

Use **Submissions → Export CSV** to select a form and an inclusive UTC date range. Import the file as UTF-8 with a semicolon delimiter. Each field occupies one row. The export has fixed Polish headers and status values. A literal text prefix protects cells that might otherwise be interpreted as spreadsheet formulas. Use a smaller date range if the result exceeds 1,000 submissions or 16 MiB.

Automatic deletion starts paused. In the retention settings, save the number of days and calculate a preview. The preview covers existing submissions from **all forms**, including associated queued deliveries. Enable deletion only after reviewing that scope. The next eligible cron run can delete matching records immediately. Changing the period pauses automatic deletion again.

Cron checks eligibility daily and removes up to 2,000 submissions per run. Deleting a submission also deletes its delivery job. Backups, downloaded exports, hosting logs and delivered email each have their own retention period.

## Maintenance

The scheduled command checks the installation, prunes expired submission keys and limits, runs due retention and processes notifications. For diagnostics, `--status` reports database and schema information. Record any event ID shown by the panel and look for it in the PHP error log.

Back up the database and private files together. For password recovery, interrupted updates or loss of configuration, follow the [recovery procedures](UPGRADE.md).
