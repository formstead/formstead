# Set up Formstead on shared hosting or try it locally

Start with the owner's goal. Ask only for missing details. Give one step, its expected result and the next check. Wait for confirmation at steps only the owner can verify. Never ask for passwords, database connection strings, recovery codes, private files, raw logs or inbox contents. The owner enters secrets directly in the installer or panel.

| Situation | Start here |
| --- | --- |
| New hosting installation | Ask for the hosting panel, intended inbox hostname and whether it already serves a site. Start at step 1. |
| Formstead already runs | Skip installation. Check Installation status and reuse the saved form if one exists. Continue at step 6. |
| Local trial | Follow Local trial below. Keep test data and credentials separate from production. |
| Moving an existing website form | Inventory its current behavior under Migration below. If there is no inbox yet, choose hosting or a local trial before switching. |

## 1. Check the host before uploading

Use a dedicated HTTPS hostname such as `forms.example.com`. The website at `www.example.com` can stay where it is. Confirm the DNS destination with the provider and verify the certificate on the inbox hostname. Do not replace the existing website or change DNS without approval.

Check PHP 8.5+ for **both** the web server and scheduled commands. Ask for the PHP CLI executable path. Check its version with `php -v` and modules with `php -m` using that executable. Check web PHP separately in the hosting panel. Both need pdo_mysql, sessions, OpenSSL, mbstring and ZIP. Without shell access, ask the provider to confirm CLI support and the five-minute schedule.

The package needs two physical sibling directories under a private parent. Only `public_html/` may be served. Keep `formstead/` outside **every** document root, preview host and alias. Check PHP can read it and write to `formstead/storage/` and its sessions directory, including any open_basedir restrictions. Enable Apache rewrite and the supplied .htaccess rules or their equivalent for `/f/<code>` routing and file protection. If the layout or permissions are unclear, stop before upload. Ask the provider for a suitable root or a separate account.

## 2. Match the hosting panel

Use the controls available on the owner's plan. Names and paths vary. Ask for the visible menu names if needed.

- **cPanel** — Check the [document root](https://docs.cpanel.net/knowledge-base/cpanel-product/how-domains-serve-content/) in Domains. On a dedicated account, place the public files directly in the existing empty public_html and the private folder beside it in Home Directory. Show hidden files in File Manager. Check MultiPHP Manager and Cron Jobs. If an addon domain must live under another site's public_html, use a separate account or ask for an isolated parent.
- **DirectAdmin** — Check the domain's HTTP and HTTPS roots in Domain Setup. A typical parent is `domains/forms.example.com/`. Confirm that HTTPS serves the package's public_html even when [private_html is configured](https://docs.directadmin.com/directadmin/general-usage/directadmin-binary.html). Never use private_html for Formstead storage. Ask the host before changing an existing mapping. Confirm the PHP selector and Cron Jobs are available.
- **Plesk** — In Websites & Domains check Hosting Settings and PHP Settings. Point the document root at the package's public_html under a private parent, outside other sites' httpdocs. In [Scheduled Tasks](https://docs.plesk.com/en/administrator-documentation/website-management/customer-account-administration/scheduling-tasks/) use a command with the CLI argument from step 5. In a restricted shell, ask which paths the scheduler can see. Do not move private files into the web root to fix a path error.

## 3. Prepare an empty database and verify the package

In the hosting panel's database tools, create an empty database and a dedicated user. Assign that user to this database with permission to create InnoDB tables, indexes and foreign keys and to read and write data. Check `SELECT VERSION();` in the database console. Use MariaDB 11.4+ or MySQL 8.0 / 8.4. Keep the full database name, username including any account prefix, password and provider's database host and port private. Do not assume localhost or reuse the website's database.

Download the **install ZIP** and matching SHA-256 file from the same [release](https://github.com/formstead/formstead/releases). Keep both outside the public site. Replace VERSION with the release number and run one command in the download directory.

```sh
# macOS
shasum -a 256 -c formstead-VERSION-install.zip.sha256
# Linux
sha256sum -c formstead-VERSION-install.zip.sha256
```

On Windows compare the full output hash of `Get-FileHash .\formstead-VERSION-install.zip -Algorithm SHA256` with the checksum file. Stop on mismatch. Extract locally and follow the bundled INSTALL.md if requirements differ.

## 4. Finish installation over HTTPS

Prepare to complete setup before exposing the installer. Restrict access to the owner during setup where possible. Upload both folders with hidden files, license and notices in the package layout. Avoid nesting public_html inside public_html. Open the HTTPS inbox, choose a language, enter the database settings and set the administrator email and password (12–72 bytes). If setup is interrupted, retry with the same private files, database and administrator details. Never clear an existing database to restart.

Confirm the installer closes and the owner can sign in. Generate a recovery code and store it privately in a password manager. Back up private files and database together before future changes.

## 5. Check the scheduler and optional email

Open **Installation status** and copy the displayed command ending in `--run-cron`. Replace the leading php with the provider's PHP 8.5+ CLI path and keep the script path quoted. Schedule once every five minutes. In separate schedule fields use `*/5` for minutes and `*` for each remaining field. Put only the command in the command box. Confirm the last check advances after a scheduled run. If it does not, check CLI version, path visibility, permissions and the provider's minimum interval. Do not report cron as working based on a manual run alone.

If email is wanted, open **SMTP settings**. Enter the provider's host, port, STARTTLS or implicit TLS, credentials, approved sender and default recipient privately. Save with notifications paused. With the owner's approval request a test email. After the next cron run check both the panel result and delivery to the intended mailbox before enabling notifications. Check per-form recipient overrides. If mail fails, diagnose cron and SMTP separately without resubmitting the form.

## Local trial

Use a verified install ZIP, PHP and an empty disposable database as above. From the extracted package root, run `php -S 127.0.0.1:8085 -t public_html`. Open http://127.0.0.1:8085/ and complete the installer with test credentials. In another terminal at the same root run `php formstead/bin/formstead --status` and `php formstead/bin/formstead --run-cron` on this test installation only. Leave mail disabled or use a local mail catcher.

Serve the website over HTTP on a different loopback port. For example, from a directory containing only public test files run `php -S 127.0.0.1:8086 -t .`. Allow exactly `http://127.0.0.1:8086` if that is the page origin. Continue at step 6. Stop both servers with Ctrl+C. For production install afresh, replace test origins, import only reviewed form settings and get a fresh HTTPS endpoint. Never publish a loopback URL or copy the local database or private configuration to hosting.

## Migration

Record the current action, handlers, field names, validation, consent, redirects, spam protection and integrations. Keep a reversible copy of the original website code. Agree how to handle unsupported inputs such as files or multiple selections before changing anything. Preserve the design and accessibility. Test a separate local copy with a mock while the live form still works. Switch the action and handler together after approval, with only one destination. If verification fails, check for a saved entry before retrying and restore the prior handler if authorized. Existing submissions stay with the previous service.

## 6. Verify one submission

Confirm the exact website origin, including any non-default port. Reuse a saved form to keep its URL. For a new form, prepare a definition and use JSON import. Review notification defaults, save and enable submissions when ready. In **Integration**, review the URL, labels and allowed origins before choosing **Copy AI instructions**. If the control is missing, update Formstead before continuing. Refresh the instructions after changes.

Test locally first. Ask before deployment and before a real submission that may trigger email. Send one synthetic entry from the allowed page. Check for HTTP 201, ok=true and a receipt of 32 lowercase hexadecimal digits, then have the owner confirm exactly one matching entry in **Submissions**. If nothing arrives, check the active form, origin, empty honeypot and routing. If the receipt is missing or malformed, keep the form filled and stay on the page. Check the inbox first. If the entry exists, do not resend. Otherwise retry only with the same key and unchanged body within 24 hours. After a reload the key may be lost. Never assume that starting a new request will deduplicate it. Remove temporary origins. Report the tested URL environment, installation, cron, optional email and inbox result separately, marking anything unverified.
