# E14: Platform (release 0.31, and rules for 0.33)

Format and Definition of Done as in `E02-owner-requests-21-12-2026.md`; what holds for every story stands in `E12-documents-money-0.27.md`. Scope: part 3 of `E09-rest-0.25.md`, the row 0.31 and the older entries that `E07-way-to-1.0.md` gives to it. The code was read on 26.12.2026.

The program runs on plain hosting without Node, Composer, Redis or Docker. Nothing here changes that. What an installation finds in addition it may use, and nothing asks for it.

## What exists

Much of part 3 was built after it was written.

- **API.** People, roles, departments, modules, connections, addresses, data of the company, views, audit log, samples and external sharing (`routes/api.php`). Contracts, quotas, templates, copy, plan, status reports and portfolio (`modules/Projects/Http/routes.php`). Handing in and approving time, booking, timer, recurring bookings (`modules/Timesheets/Http/routes.php`). Quotes, service reports, expenses, workflows, rules, reminders and signatures are complete. An app is kept away from everything whose page asks for a fresh password (`GuardApiRequest::needsPerson()`).
- **Installing and updating.** `projektrack:install` checks the server, writes `.env`, makes a backup, migrates and creates the company (`app/Console/Commands/Install.php`). It needs a shell. An update on plain hosting is done by hand in a new folder (`docs/admin/plain-hosting.md`). The Docker stack updates and goes back by itself (`deploy/docker/projektrack`). Signatures are checked by `App\Release\ReleaseVerifier`. Notes of a version are shown under About (`AboutController::releases()`).
- **System check.** `App\Doctor\Doctor`, with a banner for critical findings; "Check now" is done by the scheduler within a minute.
- **Rules.** Sources for tasks, invoices, absences, time, projects (budget only) and reports (`AutomationSource`), conditions on amounts, hours, days, clients and projects (`Conditions`), and the steps of the Business edition: clock, branch, wait, approval, mail, webhook, invoice draft (`ProSteps`).
- **Brand.** Name, color, logo, icon and sender (`App\Branding\Brand`, `BrandController`). The line of the maker is always on (`Brand`, `poweredBy`) and stands under About.
- **Keys.** The audit chain keeps checking with earlier keys (`App\Audit\ChainKeys`, `APP_PREVIOUS_KEYS`).

Missing: the stories below. Three things stand out. The first two are in no list so far:

1. **A bank account is not found again after the key of the application was changed.** `BankAccount::hash()` uses the current key only. The guide for changing the key (`docs/admin/plain-hosting.md`) does not say so. See S-1882.
2. **Quotes and invoices have no approval at all.** `E07-way-to-1.0.md` says each has one of its own; that is true for time, expenses, absences and service reports only. A rule cannot hold anything back, since it runs after the event. See S-1890 and S-1891.
3. **There is no threat model for the bank.** Part 3 names it under PRD-SEC-02. The command window stands in `ai.md`. The security review of S-1872 writes it, before 0.31 goes out; it is no work of the developer of that story.

## Release 0.31: API, installing, updating, keys

Size: S is up to one day, M is up to two days for one developer. No story is larger.

| Story  | Title                                                 | Requirement                 | Priority | Size | Security review | Finance review |
| ------ | ----------------------------------------------------- | --------------------------- | -------- | ---- | --------------- | -------------- |
| S-1867 | Projects by API                                       | PRD-CORE-12                 | Must     | M    | yes             | yes            |
| S-1868 | Work packages and the plan as a file by API           | PRD-CORE-12                 | Must     | M    | yes             | yes            |
| S-1869 | Tasks, corrections and closed months by API           | PRD-CORE-12                 | Must     | M    | yes             | yes            |
| S-1870 | Settings, brand and languages by API                  | PRD-CORE-12                 | Must     | M    | yes             | yes            |
| S-1871 | Own account, notices, system check and license by API | PRD-CORE-12                 | Must     | M    | yes             | no             |
| S-1872 | Invoices, bank and the rest of money by API           | PRD-CORE-12                 | Must     | M    | yes             | yes            |
| S-1873 | No page without an endpoint                           | PRD-CORE-12, BL-156 (rest)  | Must     | S    | yes             | no             |
| S-1874 | Set up the server on a screen                         | PRD-AMP-04                  | Must     | M    | yes             | no             |
| S-1875 | Create the company on a screen                        | PRD-AMP-04                  | Must     | M    | yes             | no             |
| S-1876 | See new versions and security notices                 | PRD-SEC-09, PRD-AMP-06      | Must     | M    | yes             | no             |
| S-1877 | Check a release before it is used                     | PRD-AMP-06                  | Must     | M    | yes             | no             |
| S-1878 | A snapshot and the way back                           | PRD-AMP-06                  | Must     | M    | yes             | yes            |
| S-1879 | Update on the page                                    | PRD-AMP-06, PRD-NFR-PERF-05 | Must     | M    | yes             | no             |
| S-1880 | An update that fails takes itself back                | PRD-AMP-06                  | Must     | M    | yes             | yes            |
| S-1881 | Change the key of the application                     | PRD-SEC-05, BL-009          | Must     | M    | yes             | yes            |
| S-1882 | Bank accounts are found after the key was changed     | PRD-SEC-05                  | Must     | S    | yes             | yes            |
| S-1883 | Sign in only from allowed addresses                   | PRD-NFR-INV-09              | Must     | M    | yes             | no             |
| S-1884 | Links for help and law, and the line of the maker     | PRD-WL-01, PRD-WL-02        | Must     | M    | yes             | no             |

## 0.33: rules and approval

| Story  | Title                                           | Requirement                    | Priority | Size | Security review | Finance review |
| ------ | ----------------------------------------------- | ------------------------------ | -------- | ---- | --------------- | -------------- |
| S-1885 | Rules for quotes                                | PRD-AUTO-01, 02, 05            | Must     | M    | yes             | yes            |
| S-1886 | Rules for projects, and own fields of tasks     | PRD-AUTO-01, 02, 05            | Must     | M    | yes             | no             |
| S-1887 | More events of invoices, absences and time      | PRD-AUTO-01, 05                | Must     | M    | yes             | yes            |
| S-1888 | Conditions for working hours, contract and role | PRD-AUTO-02                    | Must     | M    | yes             | yes            |
| S-1889 | Keep a value, and go on after an approval       | PRD-AUTO-01, 04, BL-086 (part) | Must     | M    | yes             | no             |
| S-1890 | A second look before a quote goes out           | PRD-WF-01, PRD-WF-03           | Should   | M    | yes             | yes            |
| S-1891 | A second look before an invoice is issued       | PRD-WF-01, PRD-WF-03           | Should   | M    | yes             | yes            |
| S-1892 | Draft a quote as a step of a rule               | PRD-AUTO-03, BL-086 (part)     | Should   | M    | yes             | yes            |

## Proposed cut

26 stories are too much for one release. 0.31 takes S-1867 to S-1884: 18 stories in four groups that do not touch each other (API, installing and updating, keys and addresses, brand).

0.33 takes S-1885 to S-1892, before its rules for SLA and mail, which build on them: no story of 0.31 needs them, they need none of 0.31, and they carry the open question of the owner on approvals. No other release moves.

If 0.31 is still too large, S-1874 and S-1875 move first, then S-1884, which leaves 15: the shell stays a way to install, and an installation is made once. S-1877 to S-1880 go out together or not at all: an update without a way back is not delivered.

Order of building: S-1867 to S-1873; S-1876, S-1877, S-1878, S-1879, S-1880; S-1881 and S-1882; the others at any time.

## Rules for all of them

1. An endpoint calls the same action as the page, with the same rights and checks. It has a scope, stands in the OpenAPI description, and shows and takes a field only from a person who may see it.
2. What asks for a fresh password on its page is closed to apps, and secrets are never given out.
3. Whatever concerns the whole installation belongs to the operator (`DoctorAccess::operatorTenant()`). With several companies, the others do not see that the page exists.
4. Nothing calls outside before the operator has switched it on. What is called gets no name, number or version of the installation.
5. No page before the sign-in names the product or a version.
6. Nothing of a new release runs before its signature is checked.
7. All stories are for the Community edition. Where a part belongs to Business, the story says so. No file outside `ee` names a class of it.

Booking time stays within three interactions and a service report within one click: no story adds a step to them.

## S-1867 Projects by API

Persona: Emir, who connects the order list of his company with the program.

User story: As a developer, I want to create and change projects and their people by API, so that an order becomes a project without typing.

What exists: reading, contracts, quotas, fields, copy, templates (`ProjectApiController`, `ContractController::apiStore()` as the pattern). The checks stand in `ProjectInput`, the actions in `Projects::create()`, `Projects::update()`, `Members` and `KickoffList::begin()`.

New: `POST api/v1/projects`, `PUT api/v1/projects/{project}`, `POST` and `DELETE api/v1/projects/{project}/members`, `POST api/v1/projects/{project}/kickoff`. Rights as on the page: `projects.create`, `projects.manage`, `projects.members.manage`.

```gherkin
Scenario: Create a project
  Given a token of Selma with the scope projects:write, and Selma may create projects
  When it sends the name "Website", the customer "Demo d.o.o.", BAM and the start 1.3.2027
  Then the answer is 201 with id and number of the project, and Selma is its lead, as on the page

Scenario: Own fields that must be filled
  Given the company asks for the own field "Cost center" of a project
  When the request leaves it out
  Then the answer is 422 and names the field

Scenario: A budget one may not see
  Given the person of the token may manage the project but not see its budget
  When the request changes the name and sends a budget
  Then the answer is 403 as on the page, nothing is changed, and no answer ever shows the budget

Scenario: People
  When Emir is added to the project and later taken out
  Then the same checks hold as on the page, and somebody who is deactivated or already there is refused with 422

Scenario: Close a project
  When the status is set to closed
  Then the day is kept and the audit log has it, as on the page
```

Finance review: budgets and currency.

## S-1868 Work packages and the plan as a file by API

Persona: Emir, who builds the breakdown from a list.

User story: As a developer, I want to create and change single work packages by API, so that the breakdown need not be typed.

What exists: people, dates, moving, pasting and own fields of a package have endpoints. Creating and changing do not (`WorkPackageController::store()` and `update()`), nor does the plan as a file (`plan/export`).

New: `POST api/v1/projects/{project}/work-packages`, `PUT api/v1/projects/{project}/work-packages/{package}`, `GET api/v1/projects/{project}/plan/export`. Right: `projects.wbs.manage`; for the file the right of the page.

```gherkin
Scenario: Create a package below another one
  Given the project "Website" with the package "Design"
  When a request creates "Sketches" below "Design" with 16 hours, billable
  Then it has the next number below "Design", and 960 minutes are kept

Scenario: Hours that cannot be
  When the hours are -1 or "many"
  Then the answer is 422 and names the field

Scenario: Costs one may not see
  Given the person may not see costs
  Then planned costs are neither in an answer nor taken from a request

Scenario: A package of another project
  Then the answer is 404

Scenario: The plan as a file
  When the plan is asked for as a file
  Then it is the same file as on the page, for the same person
```

Finance review: planned hours, costs, whether time is billed.

## S-1869 Tasks, corrections and closed months by API

Persona: Selma, whose payroll program closes the month.

User story: As a project lead, I want the last things of tasks and time by API, so that a connected program does the whole work.

What exists: `PeriodController::correct()`, `index()` and `update()` for corrections and months; watching, changing a comment and reading a file of a task on the page (`modules/Work/Http/routes.php`). In the API a file of a task can be added and removed, but not read.

New: `POST api/v1/timesheets/entries/{entry}/corrections`, `GET` and `POST api/v1/timesheets/periods`, `PUT api/v1/tasks/{issue}/watch`, `PUT api/v1/tasks/{issue}/comments/{comment}`, `GET api/v1/tasks/{issue}/files/{file}`.

```gherkin
Scenario: Correct approved time
  Given an approved entry of Emir of 8:00 hours and a token of Selma, who may correct time
  When 7:30 hours are sent with a reason
  Then a correction entry of -0:30 hours is made and the approved entry stays as it was

Scenario: Own approved time
  Given the entry is Selma's own, and others could correct it
  Then the answer is the refusal of the page

Scenario: Close and open a month
  Given a token of a person with the right to close months
  When January 2027 is closed
  Then nobody books in January any more, and the audit log names the token

Scenario: A file of a task
  Then the file comes as a download with its name, and only for who may see the task
  And a file that is locked by the virus scan answers as on the page

Scenario: A comment of somebody else
  Then changing it is refused, as on the page

Scenario: An app
  Given closing a month asks for a fresh password on its page, now or later
  Then an app is refused at that endpoint
```

Finance review: corrections and months; hours that were already invoiced stay as they are.

## S-1870 Settings, brand and languages by API

Persona: Emir, who sets up ten installations the same way.

User story: As an administrator, I want to write settings, brand and own words by API, so that a second installation is set up like the first.

What exists: reading a component (`GET api/v1/settings/{component}`), the setup data of the company (`PATCH api/v1/company`), and settings of single modules. Rules and kinds of values stand in the definitions of `App\Settings\Settings`. Pages: `SettingsController`, `BrandController`, and the page of the languages under `admin/languages`.

New: `PUT api/v1/settings/{component}`, `GET` and `PUT api/v1/brand`, `POST` and `DELETE api/v1/brand/logo` and `icon`, `GET`, `POST` and `PATCH api/v1/languages`, `GET` and `POST` for own words as a file. Scope `core:admin`.

```gherkin
Scenario: Change one setting
  When a token with the scope core:admin sends one key of a component
  Then only this key is changed, checked as on the page, and the audit log names the key and the token

Scenario: A key that does not exist
  Then the answer is 422, and nothing of the request is kept

Scenario: A secret
  Given a setting that is kept encrypted
  Then an answer says only whether it is set
  And it can be neither read nor written by API; the page is named

Scenario: A setting that asks for a confirmation of its own
  Given "I approve my own time and expenses" is off
  Then switching it on by API answers 422, as decided for S-1822, and switching it off works

Scenario: The logo
  When a picture is sent
  Then size, kind and virus scan are checked as on the page

Scenario: An app
  Then writing settings answers 403 for an app, since that page asks for a password
  And brand and languages, whose pages do not ask today, follow their pages if that changes
```

Security: `ONE_PAGE` in `GuardApiRequest` gets the new name for the settings, with a test. Finance review: settings for tax, rounding and bank data.

## S-1871 Own account, notices, system check and license by API

Persona: Emir, who watches his installations from one place.

User story: As an operator, I want to read the state of an installation by API, so that I see a problem before somebody calls.

What exists: `DoctorController`, `LicenseController`, the pages for the profile and the settings of notices, `NotificationController` (list and read all have endpoints), `UserController::destroy()`.

New: `GET` and `POST api/v1/doctor` (last result, ask for a new run), `GET api/v1/license`, `PATCH api/v1/me` (language, time zone, format, look), `GET` and `PUT api/v1/me/notifications`, `POST api/v1/notifications/{notification}/read`, `DELETE api/v1/users/{user}`.

```gherkin
Scenario: The system check
  Given a token with the scope core:admin of the operator
  When it asks for a new run
  Then the answer is 202, and within a minute the result is there with check, severity and state

Scenario: Another company of the installation
  Given a token of a company that is not the operator
  Then the system check answers 404

Scenario: The license
  Then edition, last day, users allowed and users counted are given, never the key itself

Scenario: My own settings
  When Amra sends the language "de"
  Then her pages are in German, and nobody else is changed
  And her e-mail address and password cannot be changed here

Scenario: Delete a person
  Given a person with booked time
  Then the answer is the refusal of the page, and says that the person can be deactivated
```

Not in this story: installing a license, starting the trial, passwords, second factor. They stay on their pages.

## S-1872 Invoices, bank and the rest of money by API

Persona: Amra's accountant, whose program fetches everything once a month.

User story: As an accountant, I want the last files and actions of money by API, so that I need not click through pages every month.

What exists on pages only: the XML of an e-invoice (`invoices/{invoice}/xml`), the fiscal number of a draft (`draft-fiscal`), taking out a rate of a sales tax, the export of the accounting as a file, a new bank account and the original of a statement (`modules/Bank/Http/routes.php`), hours valued later (`rates/margin/value`), overtime as a file, logo and tax certificate of a customer.

New: one endpoint for each, below the address of its module, with the same rights. The names of the routes match those of the pages, so `needsPerson()` finds them.

```gherkin
Scenario: The XML
  Given an issued e-invoice
  Then the API gives the archived file, byte for byte, checked against its hash
  And a draft and an invoice without XML answer 404

Scenario: A new bank account
  When a token of a person who may manage accounts sends a name, EUR and an example IBAN
  Then the account is there, answers show the last four characters only, and the same IBAN a second time answers 422

Scenario: The original of a statement
  Then it comes for a person who may see the bank, and never for an app

Scenario: A file for payments
  Then there is no endpoint for it: the page says who paid what to whom, and asks for the password

Scenario: Costs without a value
  Given the person may see costs and manage rates
  Then valuing the missing hours does the same as on the page, also when it is sent twice

Scenario: Read only
  Given a token with the scope bank:read or invoices:read only
  Then it can fetch files and change nothing
```

Finance review: all of it. Security review: with it the threat model `docs/security/threat-models/bank.md` (PRD-SEC-02): statements, matching, payments and these endpoints.

## S-1873 No page without an endpoint

Persona: Emir, who adds an action in half a year and forgets the API.

User story: As a developer, I want a test that says when an action has no endpoint, so that the API stays complete.

What exists: routes with names on both sides, `projektrack:api:openapi --check`, and guard tests that walk through all routes.

```gherkin
Scenario: Something is missing
  Given a new action on a page without an endpoint
  When the tests run
  Then they fail and name the route

Scenario: On purpose
  Given a route that stands in the list of exceptions with a reason
  Then the test passes
  But an exception for a route that does not exist fails

Scenario: A body that may be left out
  Given an endpoint whose fields are all optional
  Then the OpenAPI description does not say that the body is required

Scenario: A link without a receiver
  Given code that makes a shared link without saying for whom it is
  Then the receiver has to be named, or said to be unknown, so that no new caller forgets it
```

The exceptions, all with a reason in the list: sign-in, passwords, passkeys, second factor, sessions and accounts of other providers; making tokens and consent for apps; looking as another person; setting the password of somebody and links for it; the primary address; installing a license and the trial; secrets of connections, providers of AI, webhooks for chat and mailboxes where the API does not take them today; the file for payments; wiping data (S-1743); changing the allowed addresses (S-1883); sign-up; installing and updating (S-1874 to S-1880); helpers of pages that are no action (offline copies, suggestions while typing, tiles).

What is left of BL-156 is done here. Its first point is done already: a mail that is tried again makes its link with the receiver, for quotes (`SendQuote`) and for signatures (`Signoffs`).

## S-1874 Set up the server on a screen

Persona: Amra, who rents a web space and has no shell.

User story: As an owner, I want to enter the database and the mail server on a page, so that I can install without a command line.

What exists: `Install::problems()` with all checks, `writeEnvironment()`, `deploy/amp/env.example`. They move into a class that the command and the page both use.

```gherkin
Scenario: Only who can reach the files
  Given the ZIP is unpacked, the domain points to "public", and there is no `.env`
  When I open the address
  Then a page without any name asks for a code
  And the code stands in a file in the folder "storage" that a browser cannot open
  And after five wrong codes it waits, and a new code is made after a day

Scenario: What the server lacks
  Given the code was right and the extension "intl" is missing
  Then the page says what is missing in plain words, where to switch it on, and checks again on demand

Scenario: Database and mail
  When I enter the database and the mail server
  Then both are tried before anything is kept
  And a wrong one is said without the answer of the server, which may hold the account
  And `.env` is written with a new key, readable by the owner only, and never over an existing one

Scenario: Without HTTPS
  Given the address is http and not a test address
  Then no password is asked for, and the page says how to get a certificate

Scenario: The database holds a company already
  Given I enter the database of an existing installation
  Then nothing is written and nothing is changed, since a new key could not read what is encrypted there
  And the page says that the old `.env` has to be put back

Scenario: The page breaks off
  When the browser is closed after the database was entered
  Then the same code leads back to the next open step, and no password is shown again
```

Security: whoever gets to the page first would own the installation, so the code comes before everything. When the installation is finished, a mark in `storage` closes the installer for good (S-1875), also when `.env` is lost later. An installation made by the command gets the same mark, at its next run or update. The page has no session, runs no script from elsewhere and has the headers of every other page. No API: there is no person yet.

## S-1875 Create the company on a screen

Persona: Amra, on the next page.

User story: As an owner, I want to create my company and my own access on the page, so that I am working after ten minutes.

What exists: `Install::install()` with lock, migrations, rights and words, `projektrack:tenant:create`, the trial, the setup guide after the first sign-in (country, holidays, VAT status, working hours, sample data: `SetupController`, `SampleController`), `projektrack:backup:key`.

```gherkin
Scenario: The database is filled
  When I go on
  Then the tables are made in steps that each end before the time limit of a web page, with a bar
  And a step that fails says so and can be tried again

Scenario: Company and administrator
  When I enter the company, country, language, currency, my name and my address
  Then the company exists, and a link to set my password is sent to me and shown once on the page

Scenario: The key for backups
  Then the page offers a pair of keys for backups: the open one is kept, the secret one is given to me once as a file and never kept
  And it says that without the secret one no backup can be read

Scenario: The scheduler
  Then the page shows the one line for it to copy, with the right folder and PHP
  And it says when the line has run for the first time

Scenario: Installed
  Given a company exists
  Then the pages of the installer answer 404 like any other unknown address, for ever, also when `.env` is gone, because the mark in `storage` says so

Scenario: The command
  Then `projektrack:install` works as before, and both refuse while the other one runs
```

Country rules, holidays and sample data stay in the setup guide, where they are today.

## S-1876 See new versions and security notices

Persona: Amra, who does not know that a repair is out.

User story: As an operator, I want to see that there is a new version and whether mine has a hole, so that I act in time.

What exists: `ReleaseVerifier` (Ed25519), notes in every language (`resources/release-notes`), the banner of the system check, findings of modules (`FindingSource`), notices by e-mail.

A file, signed with the key of the releases, holds the versions with their day and the security notices: number, severity, versions concerned, repaired in, text. It is made with each release by a script in `deploy/release`.

```gherkin
Scenario: Off until wanted
  Given a new installation
  Then nothing is asked anywhere, and Admin > Updates offers to look once a day and says what is sent: nothing but the request itself

Scenario: A new version
  Given it is on, and 0.31.1 is out while 0.31.0 runs
  Then the page shows 0.31.1 with its notes in my language, and its day

Scenario: A hole in my version
  Given a notice of high severity for all versions before 0.31.1
  Then the system check has a critical finding, the banner shows it to the administrators of the operator, and they get one e-mail
  And nobody else learns the version or the notice

Scenario: Not signed, or old
  Given the file is changed, signed by another key, or older than the one seen before
  Then it is not used, and the page says so

Scenario: Without a way outside
  When I put the file into the folder for releases by hand
  Then the page reads it in the same way

Scenario: It has not answered for 14 days
  Then the page says since when it knows nothing new, and does not say that all is well
```

The Docker stack shows the same page; for the update itself it names the command (`./projektrack update`).

Waits for the owner in one point: the address of the file. Until it is set, the file is put there by hand and all scenarios can be tested.

## S-1877 Check a release before it is used

Persona: Amra, who has put a ZIP into the folder.

User story: As an operator, I want to know before the update whether it will work, so that I do not find out in the middle.

What exists: `ReleaseVerifier` with the check of name and version, `MigrationState`, the checks of the installer.

The files are put into `storage/releases` with the file manager of the host, or fetched by the program where S-1876 is on. That folder is not part of a backup. Uploading in the browser is left out: the limit of most hosts is far below the size of the ZIP.

```gherkin
Scenario: All is well
  Given projektrack-0.31.1.zip with its list of hashes and its signature in the folder
  When I choose "Check"
  Then the page says that the maker signed it, from which version to which, how long it will take at most, and what will change

Scenario: Not from the maker
  Given one byte of the ZIP was changed
  Then it is refused, named as not genuine, and nothing of it was unpacked

Scenario: The wrong one
  Then an older or the same version is refused
  And a ZIP of the Community edition is refused where modules of a commercial edition are installed

Scenario: Something on the server is missing
  Given too little space, an old PHP, a folder that cannot be changed, a PHP that may not start a process, or a database that is not of the kinds this can put back
  Then each is named with what to do
  And the way by hand is linked

Scenario: PostgreSQL
  Then the page says that the update on the page is not possible there, and links the way by hand

Scenario: Files were changed by hand
  Given a file of the running version differs from its release
  Then the page names it and says that the change will be lost

Scenario: It is checked again
  Given the ZIP was changed after the check
  Then the update itself checks once more, from a copy nobody else can change
```

Note for the reviewer: how the running files are compared needs a list of hashes inside the ZIP, which `deploy/release/build-zip.sh` does not write today.

## S-1878 A snapshot and the way back

Persona: Amra, whose update went wrong.

User story: As an operator, I want one step that brings back version and data from before the update, so that a bad update costs minutes and not a day.

What exists: `App\Backup\Backups` writes and reads the whole database without tools of the host, encrypted for a key pair; its secret key is not on the server, so it cannot help here. The Docker stack makes a snapshot of its own.

A snapshot is the same file, without the uploaded files, made for a key pair of its own that is written beside it for this one update.

```gherkin
Scenario: Make one
  When an update begins
  Then the data of all companies is in a snapshot in `storage/snapshots`, readable by the owner of the files only
  And it is read back and counted before the update goes on

Scenario: Go back
  Given the version before is kept in its folder
  When `projektrack:update:back` is run
  Then its files are back, its tables are made anew and filled from the snapshot
  And numbers of invoices, hash of the audit chain, approved time and issued documents are the same as before, which the command checks and says

Scenario: Something new was entered
  Given people have worked with the new version since
  Then the command says since when, that this work will be lost, and asks to type the version it goes back to
  And the snapshot can be used for that for 24 hours at most

Scenario: It is gone afterwards
  When the update is confirmed as good, or 24 hours are over
  Then the snapshot and its key are deleted, and so is the folder of the version before
  And the system check warns when a snapshot is older

Scenario: Without a shell
  Then the guide says how the command is run once by the scheduler of the host
```

Finance review: numbers without gaps, issued documents and approved time after going back. Security review: the snapshot holds everything, and its key lies beside it for a day.

## S-1879 Update on the page

Persona: Amra, on a quiet evening.

User story: As an operator, I want to update with one button, so that I need no shell and nobody's help.

What exists: the order of steps in `deploy/docker/projektrack`, "Check now" as a request that the scheduler takes up (`DoctorController`), the page for maintenance without a name, the lock of the installer.

```gherkin
Scenario: Start
  Given the check of S-1877 has passed
  When I press "Update now" and confirm with my password
  Then the scheduler starts it within a minute, and the page says so

Scenario: What happens
  Then running jobs end, everybody sees the page for maintenance, a backup and the snapshot are made, the files are exchanged, the database is changed, and the new version is asked whether it is well
  And folder, address and the line of the scheduler stay as they are
  And `.env`, `storage` and what was uploaded are not touched

Scenario: Without a key for backups
  Given no key for backups is set
  Then the update does not start, as `projektrack:install` refuses today, and the page offers to make the key at once and gives me the secret one as a file
  And there is no way around it on the page; the command keeps `--without-backup` with its entry in the audit log

Scenario: Done
  Then I sign in, see the notes of the new version, and the page lists version, day, who, how long and the result
  And the audit log has start and end

Scenario: How long
  Given a company with 100,000 entries of time on the test installation for plain hosting in the CI
  Then a small update takes less than 5 minutes, and people cannot work for less than 3 of them

Scenario: Old code in the memory of the web server
  Given the web server goes on with the old files for a while
  Then the check asks over the web which version answers, with a code that holds for this update only, and waits for the new one before it opens the pages

Scenario: Two at once
  Then a second update, the installer and the nightly backup wait or are refused

Scenario: Only the operator
  Then the page answers 404 for every other company, and there is no API for it
```

A note for the builder: the process that exchanges the files must not load a class after that. It is a small script of its own, copied out of the running version, that starts the new version as a new process.

## S-1880 An update that fails takes itself back

Persona: Amra, who has gone home after pressing the button.

User story: As an operator, I want a failed update to undo itself, so that my people can work the next morning.

Built on S-1878 and S-1879; the order is the one of `rollback()` in `deploy/docker/projektrack`.

```gherkin
Scenario: The database cannot be changed
  Given a change of the database fails in the middle
  Then the version before runs again with the data of before, without anybody doing something
  And the operator gets an e-mail with the step that failed, without data or passwords

Scenario: The new version does not answer
  Given the files are exchanged and the new version answers with an error
  Then the same happens

Scenario: The host ends the process, or the power fails
  Given the update stopped at any step
  Then the next run of the scheduler finds it and goes back, without needing the code of the new version for it

Scenario: Going back fails as well
  Then the page for maintenance stays, the snapshot stays for as long as it takes, and the file with the state says what to do
  And nobody can write into a half changed database

Scenario: Before anything was changed
  Given the snapshot or the backup fails
  Then the pages open again at once with the running version

Scenario: Tried in the CI
  Then an update that is broken on purpose at each step ends with the version before, with the same data, on MySQL and MariaDB
```

Finance review: the same checks as in S-1878 after going back.

## S-1881 Change the key of the application

Persona: Emir, whose former colleague knew the file `.env`.

User story: As an operator, I want to change the key of the application with one command, so that a key somebody else knows opens nothing any more.

What exists: `APP_PREVIOUS_KEYS`, with which old values can still be read; `ChainKeys` and `SealCheck`, which check old entries with old keys. What was encrypted before stays encrypted with the old key.

```gherkin
Scenario: Change it
  When `projektrack:key:rotate` is run
  Then a new key stands in `.env`, the old one among the earlier keys, and `.env` is never left half written
  And every encrypted value is written anew in small steps, while people work

Scenario: It stops in the middle
  Then running it again goes on where it was, and every value can be read at any time

Scenario: Nothing is forgotten
  Given a module gets a new encrypted field
  When it does not say so to the command
  Then a test fails and names the field

Scenario: Values that cannot be read
  Given a value that no key opens
  Then it stays as it is, and the command names table and number of them, never the value

Scenario: What was sealed before
  Then the audit log and the sealed status reports verify as before
  And the command says that the old key is needed for checking and has to stay among the earlier keys

Scenario: Everybody signs in again
  When it is run with `--sign-out`
  Then all sessions, open links for passwords and known devices end

Scenario: Without a shell
  Then the guide says how it is run once by the scheduler of the host, and that a backup needs the `.env` of its day
```

Fields found in the code: secrets in the settings, of sign-in providers, webhooks, chat, connections, mailboxes and providers of AI; the second factor and its recovery codes; notes of absences and corrections of time; IBANs of the company, of statements and of people; notes of payments, incoming mail and invoices; comments and addresses of signatures; the state of waiting rules. `DataResetRight` compares the second factor as it is stored: writing it anew ends a right that was given to wipe data, which is right and is said.

Not in this story: another method of encryption (rest of BL-009). The one in use is sound, and a change would touch every value without a gain. Finance review: IBANs and sealed records.

## S-1882 Bank accounts are found after the key was changed

Persona: Amra, whose payments are no longer matched since the key was changed.

User story: As an accountant, I want accounts and learned payers to be found after a change of the key, so that I do not teach the program everything again.

What exists: `BankAccount::hash()` is made with the current key; `BankAccount` and `BankRule` are looked up by it. After a change of the key the same account can be entered twice, and no rule is found any more.

```gherkin
Scenario: After the change
  Given an account and a learned payer "Demo d.o.o."
  When the key is changed by S-1881
  Then the same IBAN is still refused as a second account
  And the next payment of this payer is proposed as before

Scenario: The key was changed by hand earlier
  Given the hashes were made with an earlier key that is among the earlier keys
  When `projektrack:key:rotate` is run, also without a new key
  Then they are written anew

Scenario: A rule whose payer is not in any statement
  Then it cannot be written anew, is deleted, and the command says how many there were
```

The IBAN of an account is known, encrypted; that of a payer is found through the payments (`BankTransaction`). Until this is delivered the guide must warn; that is a repair for the version that runs today.

## S-1883 Sign in only from allowed addresses

Persona: Emir, whose company works from two offices only.

User story: As an administrator, I want people to get in only from our networks, so that a stolen password is of no use elsewhere.

What exists: the list of the health check with ranges (`HealthController`, `HEALTH_ALLOWED_IPS`) as the pattern, `TRUSTED_PROXIES`, the warning of the system check for a proxy that is not named.

```gherkin
Scenario: Switch it on
  Given my address is 203.0.113.7
  When I enter 203.0.113.0/24 and 2001:db8:10::/48 with a name for each and confirm with my password
  Then only these get in, and the audit log has it

Scenario: Not locking oneself out
  When I save a list in which my own address is missing
  Then it is refused, and the page shows my address as the server sees it

Scenario: From elsewhere
  Given Emir signs in from 198.51.100.20
  Then he gets the same answer as for a wrong password, also with the right one, with a passkey and by another provider
  And the audit log says that the address was the reason, and his account is not locked by it

Scenario: Already signed in
  Given Emir has signed in at the office and goes home with his laptop
  Then his next page asks him to sign in again

Scenario: Tokens and apps
  Then the list holds for the API as well, for own tokens and for apps
  And a token of a program with an address of its own needs that address in the list

Scenario: Customers
  Then shared links, signatures, the answer to a quote and incoming webhooks work from everywhere
  And people of a customer with an account for the portal are not held by the list; guests of the company are

Scenario: The proxy is not named
  Given the server sees every visitor with one and the same address of its own network
  Then it cannot be switched on, and the page says that `TRUSTED_PROXIES` is missing

Scenario: The office gets a new address
  When the operator sets `SIGN_IN_ADDRESSES=off` in `.env`
  Then everybody gets in again, and the system check warns until it is taken out
```

The API: a token with the scope `core:admin` reads the list. There is no endpoint to change it, since the page asks for a confirmation of its own; this stands in the list of S-1873.

Off by default, one list for each company. Not in this story: a hidden path for the sign-in, a certificate for each device.

## S-1884 Links for help and law, and the line of the maker

Persona: Lena, whose company in Germany has to name its legal notice.

User story: As an administrator, I want our own links for help, legal notice, privacy and terms, so that people and customers find ours.

What exists: the page of the brand (`BrandController`), `brand_profiles.show_powered_by` (never used), the line under About (`resources/js/pages/About.vue`), the add-ons in a license (`License::$addons`; ADR-0003 names `white_label`). `SIGNUP_TERMS_URL` is another thing: what a new company accepts from the operator.

```gherkin
Scenario: Enter the links
  When I enter an address for each of the four, all of them optional
  Then only addresses with https are taken, and "help" may be an e-mail address

Scenario: Where they stand
  Then legal notice, privacy and terms stand at the foot of the sign-in and of every page a customer opens by a link, and in the menu of the person
  And the address for help stands in the help of the program beside its own guide
  And without an address nothing is shown

Scenario: Nothing is given away
  Then they open without telling where the visitor comes from, and nothing is loaded from there

Scenario: With the right license
  Given a valid license of the Enterprise edition, or one with the add-on "white_label"
  When I switch off the line of the maker
  Then it is gone from every page and document

Scenario: Without it
  Then the switch is not there, and the API answers 422 with the reason
  And when the license has ended, and its time of grace is over, the line is back

Scenario: What stays
  Then the names of the licenses of the program and of its parts stay under About, in every edition
```

Business and Enterprise: only the switch for the line. The rest is Community.

## S-1885 Rules for quotes

Persona: Amra, who forgets to ask after a quote.

User story: As an owner, I want rules about quotes, so that nobody waits for an answer without anybody noticing.

What exists: `Quotes::send()` and `Quotes::decide()`, where the events happen; `InvoiceAutomation` as the pattern, also for a daily look at dates (`overdue()`).

New: a source of the module Quotes. Events: sent, accepted, declined, ends in three days without an answer, ended without an answer. Fields for conditions: net amount with currency, client. Words: number, client, amount, last day, name of who decided.

```gherkin
Scenario: Accepted
  Given a rule "when a quote is accepted, tell Selma"
  When a customer accepts the quote over 10,000.00 BAM through the link
  Then Selma is told once, also when the page is sent twice

Scenario: Only large ones
  Given the condition "at least 5,000.00 BAM"
  When a quote over 4,999.99 BAM, or one in EUR, is accepted
  Then the rule does not run, and the log says why

Scenario: No answer yet
  Given a quote that is valid until 15.3.2027 and has no answer
  Then on 12.3.2027 in the time of the company the event happens once
  And a new version of the quote starts anew

Scenario: Who may know
  Given the owner of the rule may no longer see quotes
  Then the rule does not run

Scenario: Templates
  Then two are offered: "Ask after a quote before it ends" and "Tell the project lead when a quote is accepted"
  And they are off until a person switches them on
```

A quote of one company never sets off a rule of another. The rule does not change the quote. Finance review: amounts in conditions.

## S-1886 Rules for projects, and own fields of tasks

Persona: Selma, who wants the same start for each project.

User story: As a project lead, I want rules about projects and about our own fields, so that a new project starts without a list on paper.

What exists: `ProjectAutomation` with the two events for budgets; `Project::STATUSES`; `Projects::create()` and `update()`. For tasks the event "changed" names the fields it knows in a fixed list (`WorkAutomation::FIELDS`), without own fields.

New events: project created, put on hold or taken up again, closed. Fields: client, kind of billing. In "changed" of a task the own fields of the project can be chosen.

```gherkin
Scenario: A new project
  Given a rule of the company "when a project is created for Demo d.o.o., create the task Kickoff in it"
  When the project "Website" is created for Demo d.o.o.
  Then the task is there once, also when the project comes from a quote or a template

Scenario: Closed
  When the project is closed
  Then the rule for that runs, and saving the project again does not run it a second time

Scenario: An own field
  Given the own field "Origin" and a rule "when Origin changes"
  When Emir changes Origin
  Then the rule runs, and a change of the title does not run it

Scenario: The field is taken away
  Then the rule stays, says that the field is missing, and does not run

Scenario: Budget
  Then no word and no condition of these events tells a budget

Scenario: Template
  Then "Create the first tasks of a new project" is offered
```

No loop: what a rule creates counts as set off by that rule, as today (`Causation`).

## S-1887 More events of invoices, absences and time

Persona: Amra, who wants to know when time is sent back.

User story: As an owner, I want rules to start at every decision, so that nothing gets stuck.

What exists: invoices issued, paid and overdue; absences requested and approved; weeks handed in. `Absences::decide()` and `cancel()`, `Timesheets::approve()` and `reject()`, `Invoices::cancel()`.

New events: invoice draft made, invoice cancelled; absence refused, absence cancelled; time approved, time sent back. Fields and words as for the events that are there.

```gherkin
Scenario: Time is sent back
  Given a rule "when time is sent back, tell Amra"
  When Selma sends back four entries of Emir
  Then the event happens once for Emir, with the hours of all four

Scenario: Why an absence was refused
  Then the reason and the kind are never a word of the rule, unless its owner may see reasons

Scenario: A draft
  When a draft is made by hand, from time, from a quote, by a repeated invoice or by a rule
  Then the event happens once
  And a rule that makes drafts on this event does not start itself

Scenario: Cancelled
  When an invoice is cancelled
  Then the rule gets the number of the invoice and of the cancellation, and nothing issued is changed

Scenario: Templates
  Then "Tell somebody when an absence is refused" and "Look at open drafts" are offered
```

Finance review: events of invoices and of time.

## S-1888 Conditions for working hours, contract and role

Persona: Emir, whose rules wake him at night.

User story: As a project lead, I want a rule to ask about the time of day, the contract and who did it, so that it runs only when it should.

What exists: `Conditions` with amounts, numbers and choices; the contract `PublicHolidays` of the module Timesheets, which the clock of the Business edition uses as well. The PRD gives conditions to Business; those on fields have been in the Community module since S-1760, and these stay beside them. Nothing of `ee` is used.

New fields for every event: "at this time" (days of the week, from and to, holidays or not), "set off by a person with the role". New field where a project is known: contract of the project.

```gherkin
Scenario: Inside and outside
  Given the condition "Monday to Friday, 08:00 to 16:00, not on a holiday"
  When a task is created on Monday at 07:59, or on 1 May
  Then the rule does not run
  When it is created on Monday at 08:00
  Then it runs, and at 16:00 it does not

Scenario: Whose time
  Then the time zone and the holidays of the company count, also in the night the clocks change

Scenario: Not at this time
  Given the condition is turned around
  Then the rule runs outside of these hours only

Scenario: The time of the event counts
  Given the rule starts late because many are waiting
  Then the condition looks at when it happened, not at when it runs

Scenario: The role
  Given "only when somebody with the role Guest did it"
  When Mia, a guest, creates a task
  Then it runs, and for an event without a person, for example a date, it does not

Scenario: The contract
  Given a project with two contracts
  Then the condition holds when one of them is chosen, and only contracts the owner may see are offered

Scenario: Rules kept before
  Then they work as before
```

Finance review: time zones and the change of the clocks.

## S-1889 Keep a value, and go on after an approval

Persona: Selma, whose rules wait for days.

User story: As a project lead, I want a rule to remember what it was told, and another one to start when an approval is decided, so that nothing has to be typed twice.

Edition: Business, module `automation_pro`. What exists: the parts "yes" and "no" of an approval (`Approvals::close()`), words of a rule (`Definition::fill()`), the encrypted state of a run that waits (`Run`).

```gherkin
Scenario: Keep a value
  Given the step "Keep as order: {{hook.text}}"
  When a later step uses the word "order"
  Then it gets the same value, also after a wait of three days
  And at most 20 values of 500 characters are kept, and they are gone when the run has ended

Scenario: A kept value is a text, not an order
  Given it holds words in double braces
  Then they are not filled in a second time

Scenario: AI wrote it
  Given a kept value holds words written by AI
  Then it counts as written by AI in every later step, and a person says yes before it leaves the company

Scenario: Go on after an approval
  Given another rule asked for an approval
  When it is given, refused, or its time is over
  Then the event "approval decided" happens with its subject and the outcome
  And the words of the comment are given to nobody who could not read it before
```

Priority: Must, since the PRD names the result of an approval as an event (PRD-AUTO-01).

## S-1890 A second look before a quote goes out

Persona: Amra, whose two project leads write quotes.

User story: As an owner, I want large quotes to be looked at by a second person, so that no wrong price goes to a customer.

What exists: no approval of a quote. `Quotes::send()` checks what the sender has seen (`ensureSeen()`), which gives the mark for what was approved. Absences and expenses are the pattern for the page and the notices.

A setting, off by default: quotes from an amount on, in the currency of the company, need the yes of somebody with the new right `quotes.approve`.

```gherkin
Scenario: Below the amount
  Given the limit is 5,000.00 BAM
  When Selma sends a quote over 4,999.99 BAM
  Then it goes out as today, without one more click

Scenario: From the amount on
  Given a quote over 5,000.00 BAM
  Then "Send" is replaced by "Ask for approval", and the API refuses to send with the reason
  When Amra says yes
  Then Selma is told and can send it

Scenario: Changed after the yes
  When one price is changed after that
  Then the yes no longer holds, and it has to be asked for again

Scenario: Nobody approves their own
  Then Selma cannot approve what she wrote or changed last
  And in a company in which nobody else has the right, the setting cannot be switched on

Scenario: Another currency
  Given a quote in EUR and no rate of the day
  Then it needs the yes, whatever its amount

Scenario: No
  When Amra says no with a reason
  Then the quote stays a draft with the reason, and the history has both
```

The API: asking and deciding have endpoints; an app cannot decide. Finance review and security review: a rule of two people about money.

This is not built on the engine for workflows: the state of a quote is bound to money and to what the customer sees. Buildable without waiting; see the first decision below.

## S-1891 A second look before an invoice is issued

Persona: the accountant of Amra's company.

User story: As an owner, I want an invoice to be looked at by a second person before it gets its number, so that we need fewer cancellations.

What exists: `Invoices::finalize()` takes the mark of what was seen. S-1890 is built first, and this one uses its parts.

A setting, off by default, with a limit of its own and the new right `invoices.approve`.

```gherkin
Scenario: Asked and given
  Given the limit is 1,000.00 BAM and a draft over 1,200.00 BAM
  When Emir asks and Amra says yes
  Then Emir can issue it, and it gets its number only then

Scenario: Changed after the yes
  Then the yes no longer holds, also when only a text, a tax case or the day it is due was changed

Scenario: Repeated invoices and rules
  Given a repeated invoice would be issued by itself
  Then it waits as a draft, and who can approve is told once

Scenario: Several at once
  Given ten drafts of which three need a yes
  Then seven are issued, and the page names the three

Scenario: Cancellation and credit note
  Then they need the yes as well, by the amount without its sign

Scenario: Switched on later
  Then invoices issued before stay as they are
```

Finance review: numbers are given at the moment of issuing and in order, with and without the setting.

## S-1892 Draft a quote as a step of a rule

Persona: Selma, who gets the same order every quarter.

User story: As a project lead, I want a rule to prepare a quote, so that I only look at it and send it.

Edition: Business, module `automation_pro`. What exists: the draft of an invoice as a step (`ProSteps::invoice()` with the contract `InvoiceDrafts`) as the pattern. The module Quotes has no such contract yet; it is new here. The module for quotes written by AI (`ee/modules/QuoteDrafts`) fills a draft that is there and creates none.

```gherkin
Scenario: A draft
  Given a rule for the first day of each quarter
  When its step names Demo d.o.o., a title, one line, the quantity 10 and the price 80.00
  Then a draft of a quote over 800.00 in the currency of the client is there, made as the owner of the rule, and nothing is sent

Scenario: Without the right
  Given the owner of the rule may no longer write quotes
  Then the step fails, says why, and nothing is kept

Scenario: AI wrote it
  Given the line was written by AI
  Then a person says yes before it stands in a quote, as for the invoice today

Scenario: A trial run
  Then the log says what would be made, and no quote and no number is used

Scenario: The module Quotes is off
  Then the step is not offered, and a rule that has it says so
```

Finance review: amount, currency and rounding of the draft.

## The older entries of the backlog, checked against the code

| Entry          | Today                                                                                                                                                                                                       | What becomes of it                                                                                                                                   |
| -------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------- |
| BL-001         | Open. No key pair of the installation; the chain key comes from the key of the application (`ChainKeys`)                                                                                                    | Later, decision 6                                                                                                                                    |
| BL-002         | Open. A design stands in the entry                                                                                                                                                                          | Later, with BL-003, no need of somebody outside                                                                                                      |
| BL-003         | Docker done (rights of the database user). Plain hosting open                                                                                                                                               | Later, with BL-002                                                                                                                                   |
| BL-009         | Open                                                                                                                                                                                                        | S-1881 and S-1882; the other method of encryption is dropped                                                                                         |
| BL-011         | Done but for the files of a deleted company; a company cannot be deleted                                                                                                                                    | Close, and take it into the story that deletes a company                                                                                             |
| BL-013         | First half done: only proved addresses open a workspace (`App\Tenancy\Addresses::check()`), and the check uses the primary one. The second half, refusing private addresses, is not built (`Doctor::get()`) | Propose to close: an installation in the network of a company has a private address and has to be checked too. Needs the word of the security review |
| BL-014         | Open: the token stands in the path (`s/{token}`)                                                                                                                                                            | Decision 5                                                                                                                                           |
| BL-017         | Open. The owner has postponed it on 9.12.2026                                                                                                                                                               | Later, needs a storage outside: BL-232                                                                                                               |
| BL-018         | Scripts off and the scan of the image done (`Dockerfile`, `audit.yml`, `release.yml`). Digests of the base images open                                                                                      | Later: BL-238                                                                                                                                        |
| BL-019, BL-020 | Open (`deploy/docker/compose.yaml`)                                                                                                                                                                         | Later: BL-238                                                                                                                                        |
| BL-021         | Entries in the audit log done (`routes/console.php`). The crawl against the Docker stack open                                                                                                               | Later: BL-238                                                                                                                                        |
| BL-022         | Not checked. It needs a running stack, reading the file does not answer it                                                                                                                                  | Later: BL-238                                                                                                                                        |
| BL-023         | Tests for pinned actions, rights and injection done. A linter of its own open                                                                                                                               | Later: BL-238                                                                                                                                        |
| BL-027         | `pcntl` done (`Dockerfile`). `install` does not check the signature of the image; `update` does                                                                                                             | Later: BL-238                                                                                                                                        |
| BL-028         | Done but for a test of two installations of a license at once; the lock is there (`InstanceLicense::install()`)                                                                                             | Later: BL-238                                                                                                                                        |
| BL-029         | Counting and banner done (`LicenseSeats`, `LicenseWarning`)                                                                                                                                                 | Names of the add-ons with S-1884 as far as one is used; the support link needs the address of the owner                                              |
| BL-121         | Done: the finding when the scan is off (`Doctor`), releasing a locked file (`projektrack:files:locked`)                                                                                                     | Close; VS-10 stays as an accepted risk                                                                                                               |
| BL-124         | Done, as its notes say: hour budgets hidden by right (`BudgetAccess`, `Figures`), and the points of the security review                                                                                     | Close                                                                                                                                                |
| BL-156         | First point of the rest done for quotes and signatures (`SendQuote`, `Signoffs`)                                                                                                                            | S-1873                                                                                                                                               |
| BL-164         | Slice 1 of S-1743 done (`app/DataReset`)                                                                                                                                                                    | Slices 2 and 3 wait for the owner, decision 4                                                                                                        |
| WFL-5          | The limit of 30 a minute is done. Publishing a workflow still moves all tasks in one request (`modules/Workflow/Domain/Definitions.php`)                                                                    | Accept for now; as a job when a company with many thousand tasks needs it: BL-239                                                                    |

## Later, and why

Proposed for `docs/backlog.md`; not entered there by this file.

| Entry  | What                                                                                                                                                              | Requirement                                            | Why not now                                                                                                                                                          |
| ------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| BL-230 | Portal for licenses, activation by a code, daily check-in, 30 days of grace when there are more users than the license allows                                     | PRD-LIC-02, 03, 05, 06, 07, PRD-NFR-INV-11, PRD-AMP-06 | Needs a server of the licensor, a payment provider, prices and terms. The license as a file works without all of it                                                  |
| BL-231 | Sign-in by SAML, people by SCIM                                                                                                                                   | PRD-INT-06                                             | Cannot be tested without a real identity provider; Enterprise only. OpenID Connect works                                                                             |
| BL-232 | Object storage, copies of backups outside, search server, PDF service, live updates, Helm chart                                                                   | PRD-AMP-02, PRD-AMP-05, BL-017                         | Needs accounts and servers outside to test. All of it is optional and plain hosting gains nothing                                                                    |
| BL-233 | Switches for single functions, and the consent of the administrator to what a module may do                                                                       | PRD-CORE-10, PRD-CORE-11                               | No function needs a switch today, and there are no modules of others before 0.37. Together with the kit for modules                                                  |
| BL-234 | Hidden path for the sign-in, certificates for devices                                                                                                             | PRD-NFR-INV-09                                         | S-1883 protects better than a path one can learn. Certificates are a matter of the web server and Enterprise                                                         |
| BL-235 | One view of several installations for a partner                                                                                                                   | PRD-WL-02                                              | No partner yet; ADR-0006 gives it to 2.0                                                                                                                             |
| BL-236 | Channels Stable, LTS and Preview, small updates by themselves                                                                                                     | PRD-AMP-06                                             | There is one line of releases. By themselves only after S-1880 has proved itself for some months                                                                     |
| BL-237 | Rules: calendar entry, mail that starts a rule, SLA, reminder of a customer and closing by itself, texts of mails kept in one place, service account              | PRD-AUTO-01, 03, 05, BL-086                            | Calendars come with 0.36, mail and SLA with the service desk, and the reminder of a ticket with them. Overdue invoices have their reminders already (module Dunning) |
| BL-238 | Server and CI: digests, limits and read-only disks of the Docker stack, IPv6, crawl and header check against it, linter, budget for scripts, two licenses at once | BL-018 to BL-023, BL-027, BL-028, PRD-NFR-PERF-03      | Needs nobody outside. Left out only for size: hardening without an open hole. A good release of repairs after 0.31                                                   |
| BL-239 | Publishing a workflow as a job, with a bar                                                                                                                        | WFL-5                                                  | Matters only with many thousand tasks on one workflow. A change of an engine that works                                                                              |
| BL-240 | Settings that stand only in files: address for reports of holes, sign-up, official check of e-invoices, certificates                                              | PRD-CORE-06                                            | All of them belong to the operator of the server, not to an administrator, and some must not be changed from a page. Propose to write that into the PRD              |
| BL-241 | Offline for approvals and tickets                                                                                                                                 | PRD-NFR-UX-06, BL-122                                  | An approval on old data is a risk; tickets come with the service desk                                                                                                |

## Decisions of the owner

None of them stops the stories of 0.31; where one is touched, the story says so.

1. **Approval of quotes and invoices.** Recommended: S-1890 and S-1891, small, off by default, in 0.33, and not on the engine for workflows. Then PRD-WF-01 and PRD-WF-03 should say "tasks", with an approval of its own for quotes, invoices and absences. The other way, moving them to the engine, changes working code about money and is not recommended before 1.0.
2. **The split.** Recommended: 0.31 takes S-1867 to S-1884, the rules go into 0.33, and no release moves. Decided on 26.12.2026.
3. **Address of the file with versions and notices, and who signs it.** Recommended: a plain file on the website of the maker, signed with the key of the releases in the same step as a release. Looking is off by default. A security notice without a release needs a signature too, so somebody has to be reachable for it.
4. **Wiping data (S-1743).** Recommended as written there: when an issued invoice, approved time or a sealed report exists, it stays, with all it needs. Slices 2 and 3 then get a release of their own.
5. **Token of shared links (BL-014).** Recommended: stay with the address as it is. The logs of the web server leave it out where the guide is followed, links end by themselves, and a token behind "#" would not work without scripts and would break links that are out. If the owner wants it, only new links get it.
6. **Key pair for the audit log (BL-001).** Recommended: make one with BL-002 and BL-003, kept in a file beside `.env`, and let the operator take the signed state of the day away with the backup. It proves something only when the open key lies elsewhere.
7. **The line of the maker.** Recommended as in ADR-0006: Enterprise, or the add-on for Business. Name and price of the add-on are the owner's.
8. **Allowed addresses and the API.** Recommended: they hold for tokens and apps too, as S-1883 says. Otherwise a stolen token is a way around the list.
