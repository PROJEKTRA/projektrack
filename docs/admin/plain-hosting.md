# Installing Projektrack on plain hosting

For operators of shared or plain AMP hosting (S-0925): Apache, PHP, MySQL or MariaDB and one cron entry. No Docker, Redis, Composer or Node on the server. CI installs the same ZIP this way before every release (`tests/amp/install.sh`).

## Requirements

- PHP 8.4 or newer, for the web and on the command line, with the extensions bcmath, ctype, curl, dom, fileinfo, gd, intl, mbstring, openssl, pdo, pdo_mysql, session, sodium, tokenizer, xml, xmlreader, xmlwriter and zip. The installation names a missing one. `intl` needs its data of all languages (some small images of Alpine Linux leave them out, the package is `icu-data-full`): without them amounts and dates are written the English way, and the system check says so.
- MySQL 8.4 or MariaDB 11.4 with an empty database and an account that may create tables in it. A database on another server is reached over TLS: set `MYSQL_ATTR_SSL_CA` in `.env` to the CA file of the database server (PostgreSQL: `DB_SSLMODE=verify-full`). The system check warns when it is missing.
- Apache with `mod_rewrite` and `AllowOverride`. The domain must point to a subfolder (`public/`).
- A cron entry every minute, set in the hosting panel. Shell access (SSH) is not needed to install; updates and some tasks below still use the command line.
- A host name of its own (not a subfolder of a site) with a certificate. With `APP_URL` set to `https://` the application sends plain HTTP to HTTPS itself; "force HTTPS" in the hosting panel does no harm. Behind a TLS proxy of the host, set `TRUSTED_PROXIES` to it, else the application does not know the connection is secure. The system check warns when plain HTTP is not sent to HTTPS and when the pages link to `http://` because the proxy is not in `TRUSTED_PROXIES`.
- A mail server account. The first administrator gets the setup link by mail.

## Get the ZIP

## Install on the page

No command line is needed. Have the values of the database and of a mail account from the hosting panel at hand.

1. Unpack the ZIP into a folder outside every other web root and point the domain to its `public` folder, never to the folder itself. Switch on a certificate for the domain first: over `http://` the page asks for nothing.
2. Open the address. The page asks for a code. It is in the file `storage/app/install-code.txt`; open it in the file manager of the hosting or over FTP. So only who can reach the files can install. The code is valid for a day. After five wrong codes the page waits 15 minutes; delete the file and there is a new code at once. If you may not read the file, web server and FTP account are different users: ask the hosting, or use the command below.
3. The page names what the server lacks. Switch it on in the panel and choose "Check again".
4. Enter database and mail server. Both are tried before `.env` is written with a new key, readable by its owner only. If a database holds a company already, nothing is changed: put its old `.env` back. A database on another server that needs TLS: use the command, or add `MYSQL_ATTR_SSL_CA` to `.env` afterwards.
5. The tables are made in several short steps. Leave the page open. You can close it at any time and go on later with the code.
6. Make the keys for backups and keep the downloaded file in the password vault, never on the server, together with a copy of `.env`: without `APP_KEY` encrypted data is lost.
7. Copy the line for cron into the panel. The page says when it has run for the first time.
8. Enter your company and yourself. The page shows the link to set your password once; the same link comes by mail when cron runs. If you lose it, choose "Forgot your password?" on the sign-in page.
9. Sign in, turn on two-factor sign-in (required for administrators), then open "System check" and run it.

From then on the page is closed for good and its address is unknown like any other, also when `.env` is lost: the file `storage/app/installed` says so. It goes along with `storage/app` to the folder of a newer release and into every backup. Delete it only to begin again with an empty database.

Behind a TLS proxy of the hosting, set `TRUSTED_PROXIES` in `.env` afterwards (see Requirements). The 30 days of Business start on the License page.

Check that `https://<host>/.env` and `https://<host>/composer.json` answer 403 or 404.

## Install by command

The other way, with shell access (SSH). Both do the same, and one refuses while the other runs. Commands run in the folder with the file `artisan`. If the hosting calls PHP 8.4 differently (for example `php8.4`), use that name everywhere. An IP or password restriction belongs into the hosting panel; `public/.htaccess` opens its folder and is replaced by updates.

1. Unpack the ZIP into a folder outside every other web root and point the domain to its `public` folder, never to the folder itself.
2. First run. It writes `.env`, readable by you only, with a generated key:

   ```
   php artisan projektrack:install
   ```

3. Edit `.env`: replace every `CHANGE-ME`. Put a copy of `.env` into the password vault: without `APP_KEY` encrypted data is lost.
4. Second run, with your own values:

   ```
   php artisan projektrack:install --slug=acme --name="Acme d.o.o." --admin-email=admin@example.com --admin-name="First Last"
   ```

Add `--trial` to try the Business functions for 30 days (once per installation, nothing is sent).

   Defaults: Bosnian, BA, BAM, Europe/Sarajevo (`--locale`, `--country`, `--currency`, `--timezone`). If something is missing the command says what and changes nothing.
5. Cron, every minute. It runs all background jobs, so without it no mail is sent:

   ```
   * * * * * php /path/to/projektrack/artisan schedule:run >/dev/null 2>&1
   ```

6. Open the link in the mail, set the password, sign in, turn on two-factor sign-in (required for administrators).
7. Open "System check" and run it.

The log files in `storage/logs` are readable by their owner only; `projektrack:install` also takes older log files away from other accounts. Web server and cron must therefore run as the same user. If they run as different users of one group, set `LOG_PERMISSION=0660` in `.env` (values that let other accounts read count as 0600). A new file gets the main group of the user who writes it first, so `storage/logs` must belong to the shared group and pass it on to new files (`chgrp <group> storage/logs; chmod g+s storage/logs`). The system check reports a log file the web server cannot write.

Check that `https://<host>/.env` and `https://<host>/composer.json` answer 403 or 404.

## Test machine without HTTPS and mail server

Only for a machine that is not reachable from the internet. In `.env`:

```
APP_ENV=staging
APP_URL=http://test.localhost
MAIL_MAILER=log
LOG_LEVEL=debug
```

Remaining `CHANGE-ME` values of the mail server do not matter then. After cron ran once (`php artisan schedule:run`), the setup link is in the newest file of `storage/logs/`. That log holds sign-in links: never use these values on a reachable server.

## Sample data

On a test installation (`APP_ENV=staging`), for an empty company:

```
php artisan projektrack:demo <slug>
```

Everything in it is synthetic; nobody can sign in as a sample person, and no invoice is issued.

## What can be tested today

| Area | State |
|---|---|
| Password setup, sign-in, two-factor, sessions, profile | ready |
| Languages and own wording (bs, en, de), right to left | ready |
| Brand, settings, light and dark mode | ready |
| License screen (works without a license as Community) | ready |
| System check, audit log, notifications, API tokens | ready |
| Users and roles, dashboard | ready |
| Customers, projects, contracts, work packages | ready |
| Weekly timesheet, approval, corrections, month close | ready |
| Hourly rates, service reports (PDF, CSV) | ready |
| Invoices for sellers in DE and BA, cancellation, payments (PDF) | ready; legal notices must be confirmed by an accountant |
| Timer, XLSX, DOCX, invoices by email, ZUGFeRD and XRechnung (CII, UBL) | ready; samples are checked with the official validators (KoSIT, veraPDF) before each release |
| Absences with approval, public holidays and team calendar | ready |
| Quotes with versions, costing (XLSX), PDF, Word, online acceptance and the project from an accepted quote | ready |
| Expenses with receipts, approval and billing to the customer | ready |
| Down payments | not built yet |
| Encrypted backup and restore on plain hosting | ready |
| Installing on a page, without a command line | ready |
| Nginx sample | not built yet |

## Backup

1. `php artisan projektrack:backup:key`. Put the lines `BACKUP_PUBLIC_KEY` and `BACKUP_SIGNING_KEY` into `.env`. Put the secret key and the verify key into the password vault, never on the server.
2. From then on cron writes an encrypted, signed backup every night into `storage/backups` (kept 14 days). `php artisan projektrack:backup` writes one at once. Without `BACKUP_SIGNING_KEY` the backup is not signed; the command and the system check warn about that.
3. Copy the backups off the server regularly, together with one copy of `.env`: a backup does not hold it, and without `APP_KEY` encrypted values are lost.

### Nobody gets in after the office got a new address

A company can let people in from its own networks only (**Admin** > **Sign-in networks**). When its address changes, set `SIGN_IN_ADDRESSES=off` in `.env`. Everybody then gets in again, in every company of this installation. Correct the list, take the line out again, and the lists count as before; the system check warns until then. Behind a proxy the lists work only when exactly this proxy is named in `TRUSTED_PROXIES`.

### When somebody else knows `APP_KEY`

Make a backup, then run `php artisan projektrack:key:rotate` as the user the files belong to. It puts a new key into `.env`, keeps the old one in `APP_PREVIOUS_KEYS`, and writes every encrypted value and the hashes of bank accounts anew, while people work.

- Ten minutes later run it once more with `--values-only`. It takes what was being saved at the moment of the change.
- When it is stopped, run it again: it goes on without another new key. Everything can be read at any time.
- With `--sign-out` everybody signs in again, and open invitations and links for a new password end. Use it when `.env` was in the wrong hands.
- Leave the old key in `APP_PREVIOUS_KEYS`. The audit log and approved status reports of before are checked with it.
- Put a copy of the new `.env` into the password vault, and keep the older copies as long as the backups of their days: each backup needs the `.env` of its day.
- It counts failed jobs with texts that the old key still opens, for example an e-mail that could not be sent. Try them again with `php artisan queue:retry all`, or remove all failed jobs with `php artisan queue:flush`.
- When it says that remembered payers stay as they are, an earlier key is missing in `APP_PREVIOUS_KEYS`. Add it and run the command once more with `--values-only`.
- It names tables with values no key opens. Enter these again, for example the password of a mailbox.
- A right to wipe the data of the company that was given with `projektrack:data-reset:grant` ends. Give it again if you need it.
- The database and mail passwords in `.env` are not changed by this. Change them at your host when somebody else knew the file.

Without a shell, add the command to the scheduler of your host for one single time today, for example `php /path/to/projektrack/artisan projektrack:key:rotate`, and delete the entry when it has run: each run makes a new key.

If you changed `APP_KEY` by hand earlier, put the old one into `APP_PREVIOUS_KEYS` (comma separated) and run the command with `--values-only`. Before 0.31, bank accounts and remembered payers were no longer found after such a change; this repairs it.

The system check warns when the newest backup is older than 26 hours or not signed, and on MySQL or MariaDB when a table does not support transactions (MyISAM): a failed restore or update cannot be taken back there.

Restore, into an empty installation of the same version (`.env` of the old one, `php artisan migrate --force`, not `projektrack:install`): `php artisan projektrack:restore <file> --key-file=<file with the secret key> --verify-key=<verify key>`, then delete the key file. The restore checks the signature before it reads anything, so a backup that someone else wrote with your public key is refused. A backup made before signing keys needs `--unsigned` instead of `--verify-key`; while `BACKUP_SIGNING_KEY` is set, also `--accept-unsigned`. The audit log records whether a restore was signed. The signature helps only when the public key got out without `.env`: whoever has `.env` (or the server) has the signing key too. Backups of the Docker stack are not signed yet. Mails that were queued when the backup was made are marked as failed; send them again from the invoice. Not on PostgreSQL. Try a restore once before you rely on it.

## Archive of issued invoices

When an invoice, cancellation or credit note is issued, its PDF (and the XML of an e-invoice) is stored unchanged in `storage/app/private/invoices/<tenant id>/` with its SHA-256 hash and the last day it must be kept. Every download and every mail uses exactly this file. The day is counted from the end of the calendar year of issue: 8 years for a seller in Germany (section 14b UStG, section 147 AO), 10 years in Bosnia and Herzegovina (provisional until the accountant confirms it, BL-034), 10 years elsewhere.

- `php artisan projektrack:archive:verify` checks every stored file against its hash and names each changed or missing file; the exit code is then not 0. `--tenant=<slug>` checks one company. Run it after a restore or a move to a new folder.
- Invoices issued before this version have no stored file yet. The check lists them as "no original yet" without failing; the file is stored on the next download.
- Projektrack never deletes these files and refuses to delete a record before its last day. A company with stored originals cannot be deleted from the database. Deleting after the last day is a documented, logged step by the operator, never automatic.
- Keep `storage/app` in the backup and copy it on every move (see above).

## New versions and security notices

**Administration** > **Updates** shows which version runs, newer versions with their notes, and security notices that concern yours. Only administrators of the operator see the page.

- Off by default. When you switch it on, the program asks once a day for one signed file at `RELEASE_LIST_URL`. The request holds nothing about your installation: no name, no number, no version. The other side sees the address of your server, as with every request.
- Without `RELEASE_LIST_URL`, or on a server without a way outside, put `versions.json` and `versions.json.sig` into `storage/releases` with the file manager. They are read in the same way.
- A file that is not signed by the maker, or older than the one seen before, is not used, and the page says so. When nothing new came for 14 days, the page says since when.
- A notice of high severity is a critical finding of the system check and goes to the administrators by e-mail, once.

## Check a release

Put `projektrack-X.Y.Z.zip`, `SHA256SUMS` and `SHA256SUMS.sig` into `storage/releases` with the file manager, without renaming them. Where looking for new versions is switched on and the list names the files, the program fetches them itself. **Administration** > **Updates** > **Check** lets the scheduler look at them; `php artisan projektrack:update:check` does the same in a shell. It says

- whether the maker signed the release and nothing was changed since; nothing is unpacked before that,
- whether it is newer than the version that runs and holds the modules of your edition,
- what is missing on the server, each with what to do: space, the version and extensions of PHP for the web and for the scheduler, functions of PHP that the host took away (such as `proc_open`), folders that cannot be changed, the kind of database, a key for backups, the way of the server to its own address,
- which files of the program were changed or added by hand; the update replaces them. A version before 0.31 has no list of its files, so the page says that it does not know.

On PostgreSQL the update on the page is not possible; use the way by hand below.

## Update

### On the page

From 0.31 on, for MySQL, MariaDB and SQLite. Folder, address and cron line stay as they are; no shell is needed. The database must belong to this program alone: the way back makes every table in it anew. A SQLite file must not lie in a folder of the program other than `storage`, for example not in `database/`: the folders change places. The check says so.

1. Check the release (above). Solve what the page names.
2. Is no key for backups set, the page offers to make it once. It writes the public half into `.env` and shows the secret half a single time: save the file and keep it away from the server. Without it nobody can read a backup.
3. **Update now**, with your password. The scheduler begins within a minute:

   | Step | What happens | Can people work? |
   |---|---|---|
   | prepare | The release is copied where nobody else can change it, checked once more and unpacked beside the program. | yes |
   | backup | A backup as every night, into `storage/backups`. | yes |
   | close | Everybody sees the page for maintenance, which names neither product nor version. | no |
   | snapshot | The whole database goes into `storage/snapshots`, encrypted, is read back and counted. | no |
   | exchange | The files of the version before move to `storage/update/old`, the new ones take their place. `.env`, `storage` and what you put beside the program (such as `public/.well-known`) stay. | no |
   | migrate | The new version changes the database. | no |
   | check | The update asks your address over the web until the new version answers, twice in a row. | no |

   Then the pages open. Leave the page open: it goes on by itself.
4. Look at the system check and at your work. Is all well, choose **All is well: delete the way back**. Otherwise it is deleted after 24 hours.

Cron runs once a minute; while an update runs, the scheduler starts nothing else, and the installer and a second update are refused. When it does not begin within some minutes, the scheduler does not run: **Withdraw** takes the request back.

Leave the folder `storage/snapshots` out of the backup that your host makes of the files: for a day it holds all data together with the key, and a copy of it would keep both for longer. When cron stops after the update, nothing deletes the folder or warns of it by itself; opening **Administration** > **Updates** does.

**When something fails** the update takes itself back: the version before runs again with the data from before, and the administrators of the operator get an e-mail with the step. The log `storage/logs/update.log` says why; it is deleted when you confirm an update, and otherwise a day after its last line. That also happens when the host ends the process or the power fails: the next run of the scheduler finds it.

**When going back fails as well**, three times, the pages stay closed, so nobody writes into a half changed database. `storage/update/state.json` says what to do. Remove the cause (a full disk, a database that does not answer) and run `php storage/update/run.php back` in the folder of the program, or once as a cron line. Delete nothing in `storage/update` and `storage/snapshots` before that.

### Go back afterwards

For 24 hours, until you confirm the update:

```bash
php artisan projektrack:update:back
```

It says since when the new version runs and asks you to type the version you go back to. **Everything that was entered in any company since then is lost**: time, invoices, payments. E-mails stay sent; jobs that waited are not run again.

- **Numbers are given again.** The documents issued since no longer exist in the data, so their numbers are free again. The administrators of each company get an e-mail with the numbers given since, and the audit log keeps the list: it shows which documents your clients already have. Enter these again first, in the order of the numbers and before anything new, so that each gets the same number.
- **Access stays closed.** Accounts closed since stay closed, and who changed the password since signs in with it and sets a new one. Tokens, shared links, connected programs, passkeys and invitations end for everybody; give them anew. Rights and authenticator apps that were changed since are as before: check them. When the program could not read what was done since, the command names the tables; look at accounts, passwords and numbers yourself then.

Afterwards the command names the entries of the audit log, the numbers, the issued invoices and the approved time, and says that they are the same as before the update.

Without a shell: add a second cron line in the panel of your host, a few minutes from now, with the path of PHP and of your folder as in the line you have, and remove it afterwards.

```text
45 21 * * * cd /path/to/projektrack && /usr/bin/php artisan projektrack:update:back --to=0.31.0
```

`--to` answers the question; with another version than the one before, nothing happens.

### By hand

The only way on PostgreSQL, and the one for an installation older than 0.31 or a server that the check refuses.

1. Verify a signed release from the old folder (`docs/admin/releases.md`), then `php artisan projektrack:backup` and copy the file off the server.
2. `php artisan down`
3. Unpack the new ZIP into a new folder. Copy `.env` (`cp -p`, so it stays readable by you only) and `storage/app` from the old one.
4. In the new folder: `php artisan projektrack:install`. It migrates and keeps the data. It runs once at a time and refuses a database of a newer release. To go back to an older version restore the backup; never roll migrations back by hand, for example the one of expenses forgets what was billed, and it could be billed twice. Before it migrates, it writes a backup with `projektrack:backup` into `storage/backups` and stops if `BACKUP_PUBLIC_KEY` is empty or the backup fails. After a backup of your own (on PostgreSQL, or a dump in the hosting panel) `--without-backup` skips it; the audit log of every company records that. While it backs up and migrates, the nightly backup skips its turn. A `php artisan migrate --force` by hand has the same lock and refuses a newer database; an existing database with pending migrations it refuses and points to `projektrack:install`, so no update runs without a backup. A company that existed before the modules: `php artisan projektrack:modules:enable <slug> service_reports` and the same with `invoices` (both bring what they need).
5. Point the domain and cron to the new folder.

If step 4 fails: restore the database, run `php artisan up` in the old folder and keep the domain on it.

### Before you update to 0.24

- **Deleted tasks and comments go for good.** From 0.24 on they are removed 90 days after they were deleted. The first run, in the night after the update, removes everything that was deleted more than 90 days ago, however old it is. That cannot be undone. Does somebody still need a deleted task or comment? Keep the backup from before the update; only there it still exists. Tasks with booked time keep their number and title, but lose description, comments and files.
- **A new right decides who may let rules send to the outside.** It is called `automation_pro.send` and covers the steps "Send an e-mail" and "Send to another system" of Advanced automation. The update gives it once to every role that may manage rules, so nothing stops working. By default these are administrators and project leads: check that only people who may write to the outside for the company hold these roles. A role it is taken from later does not get it back.

## Nightly check of invoices

Every night `php artisan projektrack:invoices:check` looks for gaps and doubles in the numbers of issued invoices, cancellations and credit notes, counted from the first number of each series and year, and for numbers above the last one drawn. It also finds issued documents whose content no longer matches its hash, whose number or amounts differ from the sealed content, and documents the audit log names that are missing or carry another hash. The result is kept in the database (table `check_results`), so clearing the cache does not lose it, and shows in the doctor. A finding is critical: never fill a gap by hand; restore the missing document from a backup or document the reason. When the check has not run for more than a day, the doctor shows that as critical too: check that the scheduler (cron) runs.

Where the module Bank is used, `php artisan projektrack:cash:check` checks the cash book every night as well: no number of the book is missing and every sealed month still says what was sealed. Run it by hand with the same command. A finding is critical and shows in the doctor; never fill a gap by hand, restore from a backup.

## E-invoices by the official rules

Before an e-invoice is issued, Projektrack checks it against the schema and its own rules. The official rules of EN 16931 and XRechnung need software that plain webspace does not have. On a server of your own you can run it beside Projektrack; every invoice issued as an e-invoice is then checked there as well, and one that breaks an official rule is not issued.

1. Install Java 11 or newer and download the KoSIT validator 1.6.3 (`validator-1.6.3-standalone.jar`) and the configuration for XRechnung of 2026-08-31 from their releases on GitHub (`itplr-kosit/validator` and `itplr-kosit/validator-configuration-xrechnung`). Unpack the configuration into the folder `rules`.

Compare both files with these SHA-256 sums before you use them (`sha256sum <file>`):

```text
799e64befca97d4080e03608c80b85dd5a5ecc5f4ae4f35d1116ec2855b9a7c9  validator-1.6.3-standalone.jar
2530cd107c414511c5d0462ec10f886910395abfca820db82e83d70bf01221a8  xrechnung-3.0.2-validator-configuration-2026-08-31.zip
```

2. Start it as a user of its own without further rights, as a service that comes back after a restart of the server:

```bash
java -jar validator-1.6.3-standalone.jar -s rules/scenarios.xml -r rules -D -H 127.0.0.1 -P 8081 --disable-gui
```

3. Set `KOSIT_VALIDATOR_URL=http://127.0.0.1:8081` in `.env`. Without the setting nothing changes, and the page of a draft says that the official rules are not checked.

The whole invoice goes to this address and to no other. The service asks for no password: let it listen on this server only, or on a network of your own that nobody else reaches. Never enter the address of a service on the internet. The system check (**Administration** > **System check**) says whether it answers. When it gives no answer within 10 seconds, it is not asked again for half a minute, and the invoice can still be issued after the own checks; its page then says, for your company only, that the official check is missing. Cancellations and credit notes are not asked, so what was issued can always be taken back. An XRechnung in the form UBL is checked against the schema in the form CII, from which it is made; only this service checks the UBL itself. New rules come out about twice a year; the new folder must still know the version of XRechnung that Projektrack writes (3.0), otherwise nothing is checked and the invoices say so: replace the folder and start the service again.

## Reports of security problems

Set `SECURITY_CONTACT` in `.env` to an e-mail address or an https page of your own, and `/.well-known/security.txt` tells whoever finds a security problem where to report it, and until when the address holds (always the next 30 days). It names neither product nor version. Without the setting the address is not found, like any other unknown one.

## Own addresses of organizations

An administrator can open the workspace at an address of the organization's own domain, under Admin > Address: they enter it, make two entries at the domain provider (TXT as the proof, CNAME to this server) and choose Check now. Only then does the address open the workspace.

On plain hosting add the domain in the panel of your provider as a further domain of the same folder, with its certificate, before or after the check. Nothing has to be set in `.env`. With a web server of your own that gets certificates on demand, set `CERTIFICATE_KEY` to a secret and let it ask `/certificate?key=<secret>&domain=<address>`: 200 means yes, 404 means no.

When the domain of an address changed hands, its new owner cannot enter it. Free it with `php artisan projektrack:tenant:release-address projects.example.com`.

Every Monday `php artisan projektrack:addresses:look` checks where the own addresses lead. When one leads elsewhere at two looks in a row, the administrators of that organization get a notice, once. Nothing is removed by itself. A protection service in front of the address looks the same and needs no action.

## Companies sign up by themselves (optional)

Off by default. When it is on, a company opens its workspace at `https://<domain>/signup`. It gets a mail with a link, and only the link opens the workspace, at a random address below the domain. What nobody confirms is deleted after 24 hours.

1. Set `DOCTOR_OPERATOR_TENANT` to the slug of your own workspace, so the system check and the license stay yours when there are others.
2. Choose a domain of its own, for example `start.example.com`, never the address of a workspace. Point `start.example.com` and `*.start.example.com` to this server.
3. Get a wildcard certificate for `*.start.example.com` and `start.example.com`, and point both to the `public` folder of the application. If your provider offers no wildcard, sign-up is not possible there.
4. Publish your terms of use and your data processing agreement, and set `SIGNUP_TERMS_URL` and `SIGNUP_PROCESSING_URL` to their addresses. Whoever signs up must accept them; the audit log of the workspace keeps which addresses were accepted. Until then the system check warns.
5. Set `SIGNUP_DOMAIN=start.example.com`.

A workspace opened this way holds three active people (`SIGNUP_PEOPLE` for new ones) and the Community modules, also when your installation has a license. To change that for one workspace:

```
php artisan projektrack:tenant:people abc123.start.example.com 10
```

`all` instead of a number removes the limit and gives the workspace the modules of your license.

As long as it has a limit of people, such a workspace has room for 1 GB of files. Set `UPLOAD_QUOTA_FREE_MB` in `.env` for another size, in MB (default 1024). Every other workspace has room for 10 GB (`UPLOAD_QUOTA_TENANT_MB`, default 10240); the smaller one never gets more than that. Files of customers in the service desk, by portal and by mail, take at most `UPLOAD_PORTAL_SHARE` per cent of it (default 50).

It writes to 50 addresses a day at most, in the name of your installation, so no stranger sends spam with your mail server. At most 20 workspaces open in a day (`SIGNUP_PER_DAY`); the system check says when the limit is reached.

## Virus scan of uploads (optional)

Uploads are not scanned until you name a ClamAV daemon. Plain hosting rarely allows one on the same machine; use a daemon you run yourself, on this host or on another one you trust.

1. In `.env` set `UPLOAD_CLAMD` to `tcp://host:3310` or, for a daemon on the same machine, `unix:///path/to/clamd.ctl`. `UPLOAD_CLAMD_TIMEOUT` (seconds, default 10) is the time limit for the whole exchange with the daemon. `UPLOAD_SCAN_BUDGET` (seconds, default 120) is the time one check of the mailbox of e-invoices, or one rescan run of a company, may take in all: what is left waits for the next run (a mail or file that has begun is finished first).
2. In the `clamd.conf` of the daemon set `AlertExceedsMax yes` and `StreamMaxLength 26M` (at least the largest upload, 25 MB). Without them clamd calls a file over its limits clean, which the application cannot see.
3. Keep the daemon reachable only for the application: clamd has no sign-in of its own. Do not open its port to the internet.
4. Open "System check" and run it. With `UPLOAD_CLAMD` set it asks the daemon PING and the EICAR test string and warns when it does not answer or does not find it.

From then on a file that is infected, and one the scanner cannot judge or reach, is refused before it is stored. Files stored earlier are scanned afterwards with `php artisan projektrack:files:rescan`. It takes 200 files per company in one run (`--limit=200`) and writes, for each company, how many were clean, infected, missing or not judged, and how many files stay unscanned in all (a file the scanner could not judge is not taken again and can still be downloaded; the system check warns with their number); run it again while it reports files, and again later if it stopped because the daemon did not answer. A file found infected is locked, not deleted: it can no longer be downloaded or mailed, and the audit log has an entry. Without `UPLOAD_CLAMD` the command refuses to run. It is not scheduled. `php artisan projektrack:files:locked` lists the locked files (id, place and type, no names). If a file was locked in error, update the signatures or the limits of the daemon and run `php artisan projektrack:files:locked --release=<id>`: the file is scanned again and unlocked only if it is found clean; the audit log records it. There is no way to unlock it without that. Keep `AlertExceedsMax yes`, and never lower limits or switch that alert off to get a file released. While `UPLOAD_CLAMD` is not set, the system check warns that uploads are stored unscanned. The Docker stack has the daemon as an optional profile: `docs/admin/docker.md`.

## Files without a record

A crash between writing an upload and saving its record leaves a file that no record knows of. `php artisan projektrack:files:orphans` lists them; with `--delete` it removes them. It looks only at files in the upload folder `tenants/` that are older than a day, so an upload that is still being saved is never taken for a leftover. If more than half of those files have no record, the database may be old, empty or the wrong one: the command then deletes nothing and says so, unless you add `--force`. After a restore from a backup, files uploaded after the backup have no record either: read the list before you delete. The command is not scheduled.

## Scheduled commands new in 0.16

Cron runs `schedule:run` every minute, and the scheduler starts these two once a day; each can also be run by hand. Other scheduled commands, such as the nightly backup and the check of invoices, are described where they belong. A company with the module switched off is skipped, and one that fails does not stop the others.

| Command | Time | Does |
|---|---|---|
| `php artisan projektrack:status-reports:prune` | 04:50 | Empties the notes of mailed status reports after 90 days and replaces the addresses they went to after 365 days. |
| `php artisan projektrack:invoices:clear-mails` | 04:55 | Deletes the texts and extra files of mailed invoices after the time each company chose; nothing where no time is chosen. |
| `php artisan projektrack:service-reports:prune` | 04:55 | Replaces the addresses mailed service reports went to after 365 days. |
| `php artisan projektrack:quotes:reminders` | 04:40 | Five days before a sent quote runs out without a decision, tells the person who created it and the one who sent it, once per version. Running it again sends nothing twice. |

## Scheduled commands new in 0.24

The scheduler starts these two as well; each can also be run by hand.

| Command | Time | Does |
|---|---|---|
| `php artisan projektrack:work:prune` | daily, 04:20 | Removes tasks and comments for good that were deleted more than 90 days ago, with their files. Tasks with booked time keep number and title. Runs also where the module Tasks is switched off. |
| `php artisan projektrack:addresses:look` | Mondays, 05:10 | Checks whether own addresses still lead to this server and tells the administrators when one leads elsewhere at two looks in a row. |
| `php artisan projektrack:servicedesk:clocks` (new in 0.32) | every minute | Tells who has a request of the service desk that its target is about to run out or has run out, once each. When the server was off, it counts from the moment the time ran out. |
