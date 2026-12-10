# Release notes 0.11.3

State: 09.12.2026, approved, not released yet.

0.11.3 is the first release after 0.9. It brings everything built since then: the repairs of 0.9.3, release 0.10 and release 0.11. 0.9.3 and 0.10 were not released on their own. 0.11.0, 0.11.1 and 0.11.2 were built but never released; 0.11.3 is 0.11.0 plus seven repairs.

## What is new in 0.11

| Area          | Content                                                                                                                                                                                                                        |
| ------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Contracts     | Time counts at the contract its work package had when the time was booked. A package that moves to another contract no longer takes its history along. Rates, rounding, budget alerts and service reports follow the same rule |
| Work packages | A package with sub-packages shows its own figures and the figures including everything below it                                                                                                                                |
| Audit log     | Admin > Audit log: browse, filter by period, person and action, export as CSV or XLSX, check the chain with "Check now". Also over the API                                                                                     |
| Users         | Admin > Users shows a sign-in lock with the minutes left. An administrator can lift it; the audit log records who did                                                                                                          |
| Sessions      | Settings > Security lists your sessions with browser, system and last activity. Sign out one at a time                                                                                                                         |
| API tokens    | Tokens expired more than 30 days ago are deleted daily                                                                                                                                                                         |
| Brand         | The authenticator app lists the code under your company brand. Password reset and e-mail verification mails sign with your brand                                                                                               |
| Right to left | Settings have the gap between menu and content on the correct side                                                                                                                                                             |
| Releases      | Releases are signed. The release keys and the license key are in the build, so updates can be verified and licenses installed                                                                                                  |
| Operation     | Server guide in `bs`, `en`, `de`: prepare a rented server for production, with live and staging instance, mail over port 587 and updates                                                                                       |

## What is new in 0.10

| Area            | Content                                                                                                                                                                                            |
| --------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Getting started | Steps of the first-steps list can be skipped                                                                                                                                                       |
| Work packages   | Owner and assignees. Planned cost with plan against approved time, value and cost                                                                                                                  |
| Contract totals | On the project page and over the API: approved time against the hour budget, billable time, sales value, cost, invoiced and not yet invoiced. Values only for people who may see rates or invoices |
| Time            | Day view with timer                                                                                                                                                                                |
| Rates           | Screens to set the rate of a single entry and to end a job role. The margin per entry shows where each rate comes from                                                                             |
| Service reports | Presets per work package, contract and person of a project. Periods week and quarter. Contract and hour budget in the header. Arabic texts. Creation over the API                                  |
| Currency        | The currency of a project is locked once it has approved time, a planned cost, a budget amount or an invoice                                                                                       |
| Operation       | Docker edge mode: several applications on one server behind one shared proxy                                                                                                                       |

## What is new from 0.9.3

| Area         | Content                                                                                                                                                                                                                                                                      |
| ------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Users        | Deactivate users. Their sessions, API tokens and shared links end at once                                                                                                                                                                                                    |
| Time         | Correct the end of a forgotten timer. Rounding and the billable flag are frozen at approval. A month being closed blocks approvals                                                                                                                                           |
| Rates        | Job role rates inside a contract or project rate, rate per entry, end of a job role, margin per entry                                                                                                                                                                        |
| Invoices     | Own number prefix and first number. Nightly check for gaps and changed documents. Word copy of an issued invoice, marked as a copy. Warnings when the tax country differs from the billing address or time on the invoice was corrected. Draft language follows the customer |
| Credit notes | E-invoice type 381, take back a wrong credit note with its own reason, status "Credited in full"                                                                                                                                                                             |
| Backup       | Backups on plain hosting are signed. The system check warns about a missed or unsigned backup and about tables without transactions                                                                                                                                          |
| Updates      | No update runs without a backup. A database of a newer release is refused                                                                                                                                                                                                    |

## Repairs

- **First administrator.** A new administrator could not set up two-factor sign-in, so the installation could not be used. Repaired.
- **Amounts in some currencies.** For some currencies the browser showed amounts a hundred times too large and stored typed amounts wrong. Repaired: the browser uses the decimals the server stores.
- **Values match the invoice.** Sales values are rounded once per work package and rate, as the invoice line is.
- **Approved service reports.** A report is marked outdated when a correction changes time it holds, also after its work package moved. Reports of a person who left the project can still be approved and versioned.
- **Contract parts add up.** When the time of a package or an invoice line is split over several contracts, the parts always add up to the whole.
- **System check.** No false warning about an unencrypted database connection in the Docker stack.
- **Quick bookings on SQLite.** On plain hosting with SQLite, two entries of the timesheet saved right after each other could fail with a server error. The second now waits for the first.
- **Clean logs.** Containers of the Docker stack no longer write ownership warnings to the log at every start.
- **Mail.** With `MAIL_REQUIRE_TLS=true`, mail over port 587 refuses a server that offers no encryption, so passwords and setup links never travel readable.

## Security

- Lifting a sign-in lock works only for users who hold no more rights than you, never for your own account. Repeated locks still grow longer after a lift.
- "Check now" no longer reports a broken audit chain while new entries are written.
- Check and export of the audit log are limited: one check per company at a time, at most one a minute, and export limits per person.
- The audit export on the web starts only from the page itself. Every manual check is recorded in the audit log.
- Sessions in the list are named with a key made for this purpose only.
- No response names the proxy software before sign-in.
- Over the API, sales values and cost need the scope `rates:read`, invoiced figures need `invoices:read`, and setting a planned cost needs `rates:write`.
- A password reset link is valid for 60 minutes and only once. A link that has expired or was used says so at once and offers a new one, instead of showing a form that then fails. Probing the reset pages for accounts is slowed down and limited.

## Before you update

- **Backup.** The update takes an encrypted backup before it changes the database: `./projektrack update` on Docker, `php artisan projektrack:install` on plain hosting. Copy the backup off the server as well.
- **Contract of existing time.** Every time entry now remembers its contract. The update fills it for all existing entries, approved ones included, with the contract their work package has on the day of the update. Nothing else in the entries changes. Approved service reports stay exactly as they are. Contract totals and new report versions count old time at that contract from then on. If a package changed its contract before the update, they can differ from a report approved earlier.
- **Time without a contract** stays without a contract, also when its work package gets one later. Budgets and alerts do not jump.
- **Authenticator apps.** Codes set up before keep their old label in the app. Rename the entry in the app, or set up two-factor sign-in again.
- **API tokens.** A token with only `projects:read` no longer receives sales values, cost or invoiced figures. Create a token with the scopes `rates:read` or `invoices:read` where needed.
- **Docker.** The update does not change the files in `deploy/docker/`. Take them from the verified release ZIP: the proxy headers, the database setting and `MAIL_REQUIRE_TLS=true` are new.
- **Plain hosting.** Add `MAIL_REQUIRE_TLS=true` to `.env`.

## Known limitations

### Before you issue real invoices

- **Legal notices need an accountant.** Invoices with a notice stay blocked until you confirm in the settings that an accountant checked them. The wording of the Word copy and of the credit note take-back needs the same check.
- The open questions for the accountant from 0.9 are still open.
- Fiscalization in the Federation of BiH is not confirmed. An external fiscal reference can be recorded.
- **E-invoices are not checked while you work.** The test samples pass KoSIT and veraPDF in every build. Check your own with the official validators before you send them.
- A correction after an invoice is not credited from time yet. The project page shows "Invoiced too much, to be credited"; create the credit note yourself.

### Not tested yet

- Two people changing the same data at the same moment was tested with one database connection only.
- Installation at a real hosting provider, restore at a customer, and the edge proxy with a public certificate.
- The Arabic texts of service reports wait for a review by a native speaker.
- No usability test took place yet.

### Functions

- Plain hosting: no web installer and no automatic update.
- A person with the right to override rates can set the rate of their own entries. The approval list does not show it yet.
- The session list works with the database session driver, the default. Other drivers keep "Sign out other sessions".
- The XLSX export of the audit log holds at most 10,000 entries. Use CSV for more.
- Down payment and final invoices are not built.
- Exchange rates may be at most 31 days old. This limit is not confirmed.
- Service reports have built-in templates only.

## Still planned

Targets are not fixed yet.

| Planned                                                       | Target                          |
| ------------------------------------------------------------- | ------------------------------- |
| One-click update in the browser, web installer                | not fixed                       |
| Upload of report templates                                    | not fixed                       |
| Down payment and final invoices                               | not fixed, needs the accountant |
| Credit notes from corrected time                              | not fixed, needs the accountant |
| Role quotas, tax case preview, sample data from the interface | not fixed                       |
| Off-site copy of Docker backups, as an option at installation | not fixed                       |

Not in 0.11: service desk, automation, Gantt, roadmaps, wiki, optional AI features, self-signup, incoming e-invoices.

## Install and update

`docs/admin/plain-hosting.md`, `docs/admin/docker.md` or `docs/admin/server.md`. Verify a release first: `docs/admin/releases.md`. First steps: `docs/user/en/`.
