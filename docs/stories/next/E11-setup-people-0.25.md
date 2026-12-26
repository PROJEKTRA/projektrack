# E11: Setup, people and first days (release 0.25 and the next number)

What is still open of part 1 of `E09-rest-0.25.md` after S-1785 and S-1786 (`E10-roles-people-setup-0.25.md`). Each story is built and tested by itself. The code was read on 25.12.2026; the line "What exists" names what to reuse.

Order: value for a small company that starts using the program. Size: S is one place in the program, M is several places or a new table, L is a new area or a change in many places.

## Release 0.25

| Story  | What a person can do                                | Requirement                  | Priority | Size | Builds on                                                        |
| ------ | --------------------------------------------------- | ---------------------------- | -------- | ---- | ---------------------------------------------------------------- |
| S-1787 | Set the basics of the company on one page           | PRD-ONB-01                   | Must     | M    | `SetupController`, `SettingsSchema`, `settings.schema.json`      |
| S-1788 | Set holidays and the usual working week             | PRD-ONB-01                   | Must     | M    | `WorkCalendar`, `WorkingTimes`, `Holidays` (Absences)            |
| S-1789 | Invite somebody together with their projects        | PRD-ONB-07                   | Must     | M    | `UserController`, `InvitationLink`, `MemberController`           |
| S-1790 | Check name, language and time zone at first sign-in | PRD-ONB-08                   | Must     | S    | `ProfileController`, `EnsureTwoFactorEnrolled`, `welcome.ts`     |
| S-1791 | See the tax case while entering a client            | PRD-ONB-04, PRD-CRM-02       | Must     | S    | `TaxEngine`, `Basis::tax()`, `CompanyDialog.vue`                 |
| S-1792 | Find invoices, quotes and contacts by the search    | PRD-CORE-08                  | Must     | M    | `GlobalSearch`, `SearchSource`, `InvoiceFilter`, `QuoteFilter`   |
| S-1793 | Manage users by the API                             | BL-071, QA-52                | Must     | M    | `UserController`, `RoleController` of the API                    |
| S-1794 | Bring back a deleted task                           | PRD-NFR-UX-04, BL-111 (part) | Must     | S    | `Issues::delete()`, `Issues::prune()`                            |
| S-1795 | Import clients from a spreadsheet file              | PRD-ONB-05                   | Should   | S    | `CompanyCsv`, `CompanyImport`, `ImportDialog.vue`                |
| S-1796 | Be kept from choosing a common password             | BL-007                       | Should   | S    | `NotCommonPassword`, `common-passwords.txt`                      |
| S-1797 | Keep the names of restricted own fields closed      | BL-104 (rest)                | Should   | S    | `ProjectFieldController`, `History`                              |
| S-1798 | Start with sample data and remove it again          | PRD-ONB-02                   | Should   | M    | `SetupController`, `DemoData` (names only), `DataAreas`          |
| S-1799 | Check a VAT number at the public register           | PRD-CRM-02                   | Should   | M    | `VatId`, `PublicAddress`, `data-model.md` (`vat_id_validations`) |
| S-1800 | See the total while entering invoice lines          | BL-126 (part)                | Should   | S    | `LinesEditor.vue`, `Basis`, draft preview of quotes              |
| S-1801 | Invite many people from a CSV file                  | PRD-ONB-07                   | Should   | M    | S-1789, `CompanyImport` (steps of an import)                     |

## The next number

| Story  | What a person can do                             | Requirement                | Priority | Size | Builds on                                                   |
| ------ | ------------------------------------------------ | -------------------------- | -------- | ---- | ----------------------------------------------------------- |
| S-1802 | Sign in with a passkey                           | PRD-ONB-08, PRD-SEC-03     | Should   | L    | S-0905, `FortifyServiceProvider`, `ConfirmIdentity`         |
| S-1803 | Say how a client gets invoices                   | PRD-CRM-03                 | Should   | S    | `CompanyDialog.vue`, `SendInvoice`, `CompanyImport::FIELDS` |
| S-1804 | Copy a project                                   | PRD-ONB-10                 | Should   | S    | `Templates::keepFrom()`, `Templates::start()`               |
| S-1805 | Work through a kickoff checklist                 | PRD-ONB-10                 | Should   | M    | `Templates`, `Checks` (as a pattern)                        |
| S-1806 | Keep the roles of a team in a template           | PRD-PROJ-08                | Should   | M    | `Templates`, `JobRoleCatalog`, `MemberController`           |
| S-1807 | Enter dates in the own format and calendar       | BL-179, BL-126 (part)      | Should   | L    | `Formats`, `TextField.vue`                                  |
| S-1808 | Save a board view with its rows and cards        | PRD-VIEW-01                | Could    | S    | `Filters::LOOK`, `board.ts`, `BoardController::shareView()` |
| S-1809 | Save views of the portfolio, invoices and quotes | PRD-VIEW-01, BL-053 (rest) | Could    | M    | `Filters`, `ListFilters.vue`, `PortfolioView`               |
| S-1810 | See what happened in the own projects            | BL-105                     | Could    | M    | `History`, `Dashboard`, `Dashboard.vue`                     |
| S-1811 | Use own fields on work packages                  | BL-052 (part)              | Could    | M    | `ProjectFields`, `ProjectFieldController`                   |
| S-1812 | Use own fields on contracts                      | BL-052 (part)              | Could    | M    | S-1811                                                      |
| S-1813 | Note skills and languages of a person            | PRD-ONB-07                 | Could    | M    | `UserController`, `Users.vue`                               |
| S-1814 | See the keys of every page                       | PRD-HELP-03                | Could    | S    | `ShortcutHelp.vue`, `shortcuts.ts`                          |
| S-1815 | Read a hint at an advanced field                 | PRD-HELP-03                | Could    | M    | `TextField.vue`, `SelectField.vue`                          |
| S-1816 | Choose a compact display                         | PRD-NFR-UX-07              | Could    | M    | `Appearance.vue`, `HandleAppearance`, `tokens.css`          |
| S-1817 | Read the help without a network                  | PRD-HELP-01                | Could    | S    | `HelpPanel.vue`, `HelpLibrary`, `offline.ts`                |
| S-1818 | Follow a tutorial on the documentation website   | PRD-HELP-05                | Could    | M    | `BuildDocs`, `docs/user`                                    |
| S-1819 | Read how to build on the program                 | PRD-HELP-05                | Could    | S    | `BuildDocs`, `docs/architecture`, `docs/api/openapi.json`   |
| S-1820 | See the company logo clearly on the sidebar      | BL-024 (rest)              | Could    | S    | `AppLogo.vue`, `BrandController`, `Brand`                   |
| S-1821 | Read Arabic words well inside other languages    | BL-025 (rest)              | Could    | S    | `tokens.css`, `accessibility.spec.ts`                       |

## Proposed cut

35 stories are too much for one release: 0.25 takes S-1787 to S-1801, what a company needs in its first days (set up, invite, first client, first invoice), and the next number takes S-1802 to S-1821. Passkeys need a security review of their own and the rest makes the program nicer but stops nobody from starting, so waiting costs little and the first release stays small enough to be tested in full.

No other release is renumbered here; `E07-way-to-1.0.md` already says that a theme that is too large is split and the numbers go on.

## Holds for every story

Each story is done only when these pass as well. They are not repeated below.

```gherkin
Scenario: Only who may
  Given a person without the right named in the story
  Then the button is not there, and the page and the API answer 403

Scenario: Another company
  Given a record of another company
  Then the page and the API answer as if it did not exist

Scenario: The API
  Then everything the screen can do has an endpoint with the same checks, and it stands in the OpenAPI description
  But where a story names an exception, the exception counts

Scenario: Languages and tablets
  Then every text is there in all languages the program ships
  And the page works from left to right and from right to left, and at 768 px nothing is cut off and the page does not scroll sideways

Scenario: Audit
  When something of the administration changes
  Then the audit log has who, when and the names of the fields, never passwords, links or tax numbers
```

Booking time stays within three interactions and a service report within one click: no story adds a step to them.

## S-1787 The basics of the company on one page

Persona: Amra, owner of a small company, opens the program for the first time.

User story: As an owner, I want to answer the basic questions about my company in one place, so that dates, amounts and taxes are right from the first day.

Requirement: PRD-ONB-01.

What exists: `/setup` lists links to pages, each can be skipped and taken up again (`SetupController`, `Setup.vue`, `Dashboard::step()`). Language and time zone are settings of the core, the VAT status is a setting of invoices. Country and base currency are chosen only when the workspace is opened (`Workspaces`, `SignUps`) and no screen changes them. The API reads settings but does not change them.

```gherkin
Scenario: One page with what is known
  Given a person with the right core.settings.manage
  When they open the first step of the setup
  Then country, language, time zone, currency and VAT status stand on one page, filled with what was chosen at the sign-up

Scenario: The country suggests
  When Amra chooses another country
  Then currency and time zone are suggested for it, and nothing is saved before she says so

Scenario: Later
  When she skips the step or closes the page
  Then the step stays open in the setup and she goes on where she stopped

Scenario: The currency is fixed once there are amounts
  Given a rate, a contract with an amount, a quote, an invoice or an expense
  Then the currency cannot be changed, and the page says why

Scenario: The country is fixed once something was decided by its taxes
  Given an issued invoice, a sent quote, an expense with tax or an incoming invoice
  Then the country cannot be changed, and the page says why

Scenario: Without invoices
  Given the module of invoices is switched off
  Then the page does not ask for the VAT status

Scenario: Another VAT status counts from a day
  Given documents exist
  When the VAT status changes from 1 July on
  Then services until 30 June keep the old tax, also on an invoice written later
  And issued invoices for a service from 1 July on are named before it is saved

Scenario: By the API
  When a token with the scope core:admin changes one of these five answers
  Then the same rules and refusals count, and the audit log has settings.changed with the names of the fields
```

Finance review is needed: country, currency and VAT status decide the taxes on documents. The rule when country and currency are fixed is a proposal for that review.

Not in this story: a change of the currency of a company that already has amounts (stays closed); changing all other settings by the API (part 3 of E09, PRD-CORE-12); logo, invoice numbers and legal data keep their own steps, which exist.

## S-1788 Holidays and the usual working week

Persona: Amra, whose people work 40 hours from Monday to Friday, one of them only 20.

User story: As an owner, I want to say once which holidays and hours count for everybody, so that I do not enter them for each person.

Requirement: PRD-ONB-01.

What exists: a region of holidays in the settings of absences, "none" until somebody finds it (`Holidays`, `WorkCalendar`). Working time is set only person by person (`WorkingTimes::set()`); without it Monday to Friday counts, without hours.

```gherkin
Scenario: The region is suggested
  Given a country with holidays the program knows
  When a person with the right core.settings.manage opens the step
  Then its regions are offered, and the next three holidays of the chosen one are shown

Scenario: A country without known holidays
  Then the step says so and offers "none"

Scenario: The usual week
  When 8 hours from Monday to Friday are saved with a first day
  Then they count from that day for everybody without a working time of their own

Scenario: One person differs
  Given Emir has 20 hours of his own
  Then his hours stay as they are

Scenario: The past does not move
  Given submitted or approved weeks before the first day
  Then their target hours and balances are the same as before

Scenario: Without the module
  Given absences are switched off
  Then the step is not in the setup
```

Finance review is needed: this is time logic. Tests first for the change in the middle of a month, a leap year and a holiday on a weekend.

Not in this story: more regions (when a customer needs one), different weeks for each location, hours of a department (part 2 of E09, PRD-ABS-02).

## S-1789 Invite somebody together with their projects

Persona: Amra, who takes on a new colleague for two projects.

User story: As an administrator, I want to choose the projects in the invitation, so that the new person can start at once.

Requirement: PRD-ONB-07.

What exists: an invitation with name, address and roles, its mail names who invites and the roles (`UserController::store()`, `InvitationLink`). Projects are given afterwards in each project (`MemberController`). `UserLinks` shows how a module adds something to a person without the core reading its tables.

```gherkin
Scenario: Choose projects
  Given a person with the rights core.users.manage and projects.members.manage in two projects
  When they invite Emir and choose both projects with a role in each
  Then Emir is a member of both, and the mail names his roles and the projects

Scenario: Only the own projects
  Then only projects are offered in which the inviting person may manage members

Scenario: Nobody gives more than they hold
  When a role in a project holds a right the inviting person does not have there
  Then the whole invitation is refused and nobody is created

Scenario: Without a project
  When no project is chosen
  Then the invitation works as before

Scenario: Audit
  Then the audit log has users.invited and one entry for each membership, as when members are added in the project
```

The module of projects adds the choice by a contract; the core never reads its tables. If projects are switched off, the choice is not there.

Not in this story: rate, leave and working time in the same window (they stay links next to the person); invitations by a company directory (0.28, sign-in).

## S-1790 Name, language and time zone at the first sign-in

Persona: Emir, a new employee who reads German, in a company that works in Bosnian.

User story: As a new person, I want to check my name, language and time zone once at the start, so that I understand everything that follows.

Requirement: PRD-ONB-08.

What exists: a new person chooses a password, sets up a second factor if a role asks for it (`EnsureTwoFactorEnrolled`) and gets a tour that fits their rights (`welcome.ts`, `ProductTour.vue`). Name, language, format and time zone are on the profile page (`ProfileController`), which nobody shows them.

```gherkin
Scenario: Right after the password
  When Emir has chosen his password from the invitation
  Then one page asks for name, language and time zone, filled with those of the company and his browser

Scenario: The language counts at once
  When he saves German
  Then the page for the second factor, the tour and his mails are in German

Scenario: Not now
  When he skips the page
  Then the values of the company count, and he is not asked again

Scenario: People who are already there
  Given a person who has signed in before this release
  Then they never see the page

Scenario: No way around the second factor
  Given a role that asks for a second factor
  When he opens another address before he has set it up
  Then he is led to the second factor as before
```

The page saves by the same way as the profile page. Everybody changes only themselves, so no right is needed.

Not in this story: passkeys (S-1802), a picture of the person (to be added to the backlog), a shorter start for people from outside (0.30, PRD-ONB-06).

## S-1791 See the tax case while entering a client

Persona: Lejla, who does the books and enters a client from another country.

User story: As a person who enters clients, I want to see which tax will apply, so that I notice a missing number before the first invoice.

Requirements: PRD-ONB-04, PRD-CRM-02.

What exists: `TaxEngine::decide()` decides for quotes and invoices or says what is missing (`TaxReviewRequired`), `Basis::tax()` passes the data on. The window of a client shows nothing of it (`CompanyDialog.vue`).

```gherkin
Scenario: The case in one sentence
  Given a company in Bosnia and Herzegovina that is registered for VAT
  When a person with the rights crm.manage and crm.tax_profile.manage enters a client
  Then the window says in one sentence which tax case applies and why

Scenario: Something is missing
  Given a client in another country without a VAT number
  Then the window says what is missing, and the client can be saved all the same

Scenario: The same as on the invoice
  Then for every case in the tests of the tax decision the window and a draft invoice give the same answer

Scenario: Without the right for tax data
  Given a person without crm.tax_profile.manage
  Then the window shows no tax case

Scenario: Without invoices and quotes
  Given both modules are switched off
  Then the window shows no tax case
```

Finance review is needed. The window asks the existing decision by a contract and has no rules of its own. It is a preview: the invoice decides again on its own day.

Not in this story: new tax cases, sellers in other EU countries (part 2 of E09, PRD-INV-08), the check of the number (S-1799).

## S-1792 Find invoices, quotes and contacts by the search

Persona: Lejla, who has a client on the telephone and an invoice number in her ear.

User story: As an employee, I want to find an invoice, a quote or a contact from everywhere, so that I do not have to know which list it is in.

Requirement: PRD-CORE-08.

What exists: the search with one source for each module (`GlobalSearch`, `SearchSource`) finds clients, projects and tasks. `InvoiceFilter` and `QuoteFilter` already search by number and client.

```gherkin
Scenario: An invoice by its number
  Given a person with the right invoices.view
  When they type a part of the number
  Then the invoice is found with its client and state, and a click opens it

Scenario: A quote by number, title or client
  Given the right quotes.view
  Then the quote is found

Scenario: A contact by name or address
  Given the right crm.view
  Then the contact is found, and a click opens its client

Scenario: Nothing leaks
  Given a person without one of these rights, or a module that is switched off
  Then its results are missing, and nothing says that there were any

Scenario: By the API
  When a token without the scope of invoices searches
  Then the answer has no invoices
```

Not in this story: search inside the text of documents and attachments (0.33), incoming invoices and expenses (to be added to the backlog when somebody asks).

## S-1793 Manage users by the API

Persona: an administrator who connects the program with the staff list of the company.

User story: As an administrator, I want to invite, change and deactivate people by the API, so that joiners and leavers are handled in one place.

Requirements: BL-071, QA-52.

What exists: the page Admin > Users does all of it (`UserController`), the API only lifts a lock and gives out or removes personal data. Roles have their API since S-1785, with the scope `core:people`.

```gherkin
Scenario: What can be done
  Given a token with the scope core:people of a person with the right core.users.manage
  Then it can list people, invite, invite again, change name and roles, deactivate and reactivate

Scenario: The same limits as on the page
  When the token gives a role with a right its person does not have, or touches somebody with more rights
  Then it is refused

Scenario: The last administrator
  When the token would deactivate the last administrator or take the role from them
  Then it is refused

Scenario: The number of people
  Given the plan has no free place
  When the token invites
  Then it is refused with the reason, as on the page

Scenario: The address
  Then the token changes an e-mail address only while the invitation is unused: later it would open the account of somebody else

Scenario: Connected apps
  Then an app a person has connected cannot get this scope

Scenario: No secrets
  Then no answer holds a password, a link of an invitation or anything of a second factor

Scenario: Leaving
  When somebody is deactivated by the API
  Then their sessions and tokens end at once, and the audit log has users.deactivated
```

Must, because it closes the open finding QA-52. The page asks for a fresh confirmation; for the API the scope `core:people` stands in for it, as with roles: such a token lives at most 30 days (`ApiTokens`). Lifting a lock keeps its scope `core:admin`, so that tokens in use go on working. The logic moves out of the controller of the page only as far as both need it. Security review is needed. This takes "users" out of the line PRD-CORE-12 in part 3 of E09.

Not in this story: setting a password, resetting a second factor and deleting a person by the API. Whoever holds such a token could take over an account or lose data for good, so these are done only on the page.

## S-1794 Bring back a deleted task

Persona: Emir, who deleted the wrong task.

User story: As a person who may delete tasks, I want to take it back, so that a wrong click costs nothing.

Requirements: PRD-NFR-UX-04, BL-111 (the part about undoing).

What exists: a deleted task is kept for 90 days with its comments and files (`Issues::delete()`, `prune()`), but only the operator can bring it back. Deleting asks first.

```gherkin
Scenario: Undo at once
  Given a person with the right work.delete in the project
  When they delete a task
  Then it is gone without a question, and a message offers to undo it
  And undoing brings back the same number, comments, files and links

Scenario: Later
  When they open the deleted tasks of the project
  Then the tasks of the last 90 days stand there with who deleted them and when, and each can be brought back

Scenario: What it was part of is gone
  Given the task above it was deleted as well
  When the task is brought back
  Then it stands on its own

Scenario: Only in the own projects
  Given a person with the right in one project only
  Then they see and bring back only tasks of that project

Scenario: Audit
  Then the audit log has work.issue_restored
```

A task with parts still cannot be deleted. Booked hours are not touched, neither by deleting nor by bringing back.

Not in this story, all stay in BL-111: archive, deleting all completed tasks, selecting everything that matches, comments and followers for many tasks, tasks from pasted text. Undo for other records follows when somebody misses it.

## S-1795 Import clients from a spreadsheet file

Persona: Amra, who has her clients in a spreadsheet.

User story: As an owner, I want to import the file as it is, so that I do not have to learn how to save it in another format.

Requirement: PRD-ONB-05.

What exists: the import of clients from CSV with matching of columns, a trial run, detection of duplicates and at most 500 rows (`CompanyCsv::read()`, `CompanyImport`, `ImportDialog.vue`). Everything behind the reader works on columns and rows, so only a second reader is needed. The library that writes our spreadsheet files can also read them.

```gherkin
Scenario: The first sheet
  Given a person with the rights crm.manage and crm.tax_profile.manage
  When they choose a spreadsheet file (XLSX)
  Then its first sheet is read, and the steps are the same as with CSV

Scenario: Numbers stay as they look
  Given a postal code "01067" and a VAT number stored as text
  Then both arrive without a change

Scenario: Formulas
  Given a cell with a formula
  Then the value stored in the file counts, and nothing is calculated or fetched

Scenario: A file that is not one
  When a renamed, damaged, protected or far too large file is chosen
  Then it is refused with a sentence, nothing is imported and the server stays well

Scenario: Trial run
  Then before saving the person sees what is new, what is a duplicate and what is wrong in which row
```

Security review is needed for the reading of the file (packed size, external parts, time and memory).

Not in this story: spreadsheets for the catalogue (the same reader, to be added to the backlog), import of projects, tasks and quotes (BL-111, part 2 of E09).

## S-1796 No common passwords

Persona: Emir, who would like to take the password he takes everywhere.

User story: As an administrator, I want passwords that everybody knows to be refused, so that nobody gets in by guessing.

Requirement: BL-007.

What exists: `NotCommonPassword` compares with a list of only 90 lines (`resources/security/common-passwords.txt`), without asking anybody outside.

```gherkin
Scenario: Refused
  When somebody chooses one of at least 10,000 common passwords, in any case of letters
  Then it is refused with a sentence that says why

Scenario: Everywhere the same
  Then the rule counts for the invitation, the reset, the profile and a password an administrator sets

Scenario: Existing passwords
  Then nobody is locked out; the rule counts when a password is chosen

Scenario: Fast and alone
  Then the check calls nobody outside and does not slow the page down in a way a person notices
```

Built as a list of common words of our own (`resources/security/common-password-words.txt`): one or two of them with easy digits and signs around are refused. This covers more than a list of whole passwords and needs no license of anybody else.

Not in this story: a check against stolen passwords at a service outside (would be an external call, stays out).

## S-1797 Names of restricted own fields stay closed

Persona: an administrator who has made a field "Margin agreed" that only the management may see.

User story: As an administrator, I want the name of a restricted field to be as closed as its value, so that nobody learns that it exists.

Requirement: BL-104 (rest).

What exists: values of restricted fields are hidden, and required fields are asked when a project starts from a template or a quote. But the page of own fields lists all names (`ProjectFieldController::edit()`), and the history of a project says that a restricted field was changed and finds it by name (`History`).

```gherkin
Scenario: The page of own fields
  Given a person with core.settings.manage who may not see a restricted field
  Then the page says that there are further fields, without their names

Scenario: Saving loses nothing
  Given this person changes another field and saves
  Then the hidden fields and all their values are still there

Scenario: The same name
  When this person makes a field with the name of a hidden one
  Then it is saved like any other, and nothing tells them that the name exists

Scenario: The history of a project
  Given a project lead who may not see the field
  When somebody changes it
  Then the history shows the lead nothing of it

Scenario: A field with a new name
  When a restricted field is renamed
  Then old entries of the history stay hidden as well
```

Take care: `ProjectFields::save()` removes every field the page does not send, with its values. Hiding the names alone would delete the hidden fields at the next save.

Not in this story: notices to a chat channel (BL-104, stays out until a company asks for it).

## S-1798 Start with sample data and remove it again

Persona: Amra, who wants to look around before she enters anything real.

User story: As an owner, I want to fill the empty program with examples and remove them with one click, so that I can try it without leaving traces.

Requirement: PRD-ONB-02.

What exists: `DemoData` fills a company from the command line, never in production, with people, approved hours, reports and invoices, and without a mark. The page for a reset only counts (`DataAreas`, `DataResetController`); nothing deletes. So neither can be used as it is.

```gherkin
Scenario: Only into an empty company
  Given a company without clients and projects and a person with the right core.settings.manage
  When they choose sample data in the setup
  Then there are three clients, two projects with work packages and about fifteen tasks, the clients and projects marked as samples by their name

Scenario: What is never made
  Then there are no sample people, hours, reports, quotes, invoices, rates or amounts, no mail is sent and no number of a document is used

Scenario: Remove it
  When they remove the sample data and confirm
  Then every sample record is gone, and everything the company entered itself is still there

Scenario: Numbers
  Given the samples were removed and the company has no client and project of its own
  Then its first client is C-00001 and its first project P-00001
  And a client or project it made beside the samples keeps its number

Scenario: Somebody already works with it
  Given booked hours, a quote or any other record of the company that hangs on a sample
  Then nothing is removed, and the page lists what stands in the way

Scenario: Later
  Given a company with a client of its own
  Then sample data is no longer offered
  But samples that are there can still be removed

Scenario: Audit
  Then the audit log has when samples were made and removed, and by whom
```

Decided: approved hours, snapshots of reports and issued invoices are never deleted, so a sample must not contain them. Each module makes and removes its own samples by a contract; no module touches the tables of another one. Names and addresses are invented and end in `.example`.

Not in this story: the reset of a whole company (S-1743), examples for each trade (with templates of projects, which exist).

## S-1799 Check a VAT number at the public register

Persona: Lejla, who has to prove that the VAT number of a client in the EU was valid.

User story: As a person who enters clients, I want to check a VAT number with one click and keep the proof, so that an invoice without tax stands up to an audit.

Requirement: PRD-CRM-02.

What exists: `VatId` checks only the form and calls nobody. The data model plans the table `vat_id_validations`, ADR-0004 asks for result and time.

```gherkin
Scenario: Off until the company wants it
  Given a new company
  Then the button is not there, and the program never calls the register

Scenario: Switched on
  Given a person with the right core.settings.manage switched the check on
  And the page said before that the number leaves the program and where it goes
  When a person with the right crm.tax_profile.manage clicks on "Check now"
  Then the answer is shown and kept with the time, the person and the reference of the register

Scenario: Never by itself
  When a client is saved, imported or used on an invoice
  Then no call goes out

Scenario: By the API
  Then a token can read the kept proof, but cannot start a check: only a person on the page can

Scenario: The register does not answer
  Then the page says that nothing is known, and never "not valid"
  And the client can be saved and invoiced as before

Scenario: The number changes
  When the number of the client is changed
  Then the old proof stays, and the client counts as not checked

Scenario: What goes out
  Then only the number of the client and, if there is one, the own number are sent, and the call is logged without them

Scenario: A German company
  Given a company with a German VAT number and a client in another EU country
  Then the German Federal Central Tax Office is asked, name and address of the client are sent as well, and the page says so before
  And the proof says for name, street, postal code and city whether they match

Scenario: Before an invoice
  Given the last answer for the number, name and address of today says "not valid", or the check is on and there is no answer of the last 30 days
  Then the draft shows a hint, and neither its tax nor the way to issue it changes
```

Finance review is needed (which proof is enough, and that the check never changes the tax case by itself) and security review (external call through `PublicAddress`, fixed address, short time limit, limit of calls, update of `docs/security/threat-models/crm.md`). Tests use an answer of their own and never the register.

Decided: a VAT number of another EU country counts as checked only while number, name and address stay the same. An answer that is not clear is never kept as "not valid". A company in Bosnia and Herzegovina gets an answer without a reference, because its own number is not known to the register.

Not in this story: checks for many clients at once or repeated by time (excluded by the rule "only on a click"), registers outside the EU (to be added to the backlog).

## S-1800 See the total while entering invoice lines

Persona: Lejla, who agreed on a sum with the client and enters lines until it fits.

User story: As a person who writes invoices, I want to see net, tax and total while I type, so that I do not have to save to know them.

Requirement: BL-126 (the part about the total).

What exists: the total stands on a draft only after saving. Quotes already have a preview of a draft that is not saved (`draft-preview`). The lines are entered in `LinesEditor.vue`, `Basis` calculates.

```gherkin
Scenario: While typing
  Given a draft and a person with the right invoices.create
  When they change a quantity, a price, a discount or a tax rate and pause
  Then net, tax for each rate and total are shown, marked as not saved

Scenario: The same as after saving
  Then for every case in the tests of the calculation the shown total is the same as the saved one, to the smallest unit

Scenario: An incomplete line
  Given a line without a price
  Then the last total stays, greyed out, and no error disturbs the typing

Scenario: The server decides
  Then the browser does not calculate amounts; it asks the server, which saves nothing
```

Finance review is needed.

Not in this story: a running total in contracts and expenses (to be added to the backlog).

## S-1801 Invite many people from a CSV file

Persona: Amra, whose company has 25 people.

User story: As an administrator, I want to invite everybody from a list, so that I do not fill in the same window 25 times.

Requirement: PRD-ONB-07.

What exists: single invitations (S-1789) and an import in steps for clients (`CompanyImport`), whose steps are the pattern. `PlanLimit` guards the number of people and mails.

```gherkin
Scenario: Look first
  Given a person with the right core.users.manage
  When they choose a file with name, address and role
  Then they see who will be invited, who is already there and which rows are wrong, and nothing was sent

Scenario: Invite
  When they confirm
  Then each person gets the same mail as with a single invitation, one after the other in the background

Scenario: Too many for the plan
  Given 25 people in the file and 10 free places
  Then nobody is invited, and the page says how many places are missing

Scenario: Roles
  When a row names a role that does not exist or that the person may not give
  Then this row is wrong and says why

Scenario: The same file again
  Then who is already there is left out, and nobody gets a second mail
```

At most 200 rows. By the API the list is one call with the same trial run; the scope is `core:people`.

Not in this story: projects in the file (chosen in the single invitation), spreadsheet files (after S-1795 the same reader can be used), a company directory (0.28).

## S-1802 Sign in with a passkey

Persona: Emir, who signs in every morning on his own laptop.

User story: As an employee, I want to sign in with a passkey, so that I need neither a password nor a code.

Requirements: PRD-ONB-08, PRD-SEC-03. Takes over the criteria of S-0905.

What exists: password and code. The part for passkeys that comes with the sign-in is installed, but its addresses are switched off (`FortifyServiceProvider`), and there is no table and no page.

```gherkin
Scenario: Register
  Given a signed-in person who has just confirmed who they are
  When they register a passkey named "Work laptop"
  Then they can sign in with it without password and code

Scenario: Second factor
  Given a role that asks for a second factor and a person who has set it up
  When they sign in or confirm who they are with a passkey that stays on its device
  Then no code is asked for
  But when their password store can copy the passkey to other devices
  Then the sign-in asks for the code as well, and to confirm who they are they give the code

Scenario: Manage
  Then a person can list, rename and remove their passkeys, each with its address and the day it was last used
  And the password stays, so nobody removes their last way to sign in

Scenario: A lost phone
  When an administrator resets the second factor of a person
  Then their passkeys are gone as well

Scenario: Abuse
  When an answer is used twice, comes from another address of the program or belongs to another company
  Then the sign-in fails and says no more than with a wrong password
  And it counts for the lock once it is known whose passkey it is

Scenario: A browser that cannot do it
  Then nothing is offered and the sign-in works as before

Scenario: Audit
  Then registering, removing and a sign-in with a passkey are in the audit log
```

An independent security review is needed (sign-in, highest level).

Decided: who needs a second factor still sets up the app with codes once. Its recovery codes are the way back when the device with the passkey is lost; without them everybody who knows the password could set up a new device.

A passkey belongs to the address it was made at. A company that uses its program at another address registers new ones there.

Setting up a second factor removes the passkeys made before it: whoever knew only the password could have made one. A new password or a new app keeps them, as neither says that a passkey is lost, and the message names how many still open the account.

Exception from "every action has an address in the API": a passkey is made and used by a browser and a device together, so there is none for it.

Not in this story: forcing passkeys for everybody (to be added to the backlog), sign-in by a company directory (0.28).

## S-1803 Say how a client gets invoices

Persona: Lejla, whose clients want invoices in different ways.

User story: As a person who sends invoices, I want the way of delivery to stand with the client, so that I do not have to remember it.

Requirement: PRD-CRM-03.

What exists: the format of the electronic invoice and the routing number stand with the client; the way of delivery does not, though the data model plans it. Invoices go out by mail (`SendInvoice`).

```gherkin
Scenario: Choose
  Given a person with the right crm.tax_profile.manage
  Then the client has a way of delivery: by e-mail (as until now), by a portal of the client, or on paper

Scenario: Sending
  Given a client with a portal of its own
  When an invoice is issued
  Then the page offers the file to download and to mark it as delivered, instead of the mail

Scenario: Existing clients
  Then all of them stay with e-mail

Scenario: Import
  Then the import of clients knows the field
```

Finance review is needed (what counts as delivered).

Not in this story: sending to a network or a portal by the program (0.33, PRD-INV-13).

## S-1804 Copy a project

Persona: a project lead who starts the same kind of project every quarter.

User story: As a project lead, I want to copy a project, so that I do not have to make a template first.

Requirement: PRD-ONB-10.

What exists: a project can be kept as a template and started again (`Templates::keepFrom()`, `start()`). A copy needs both steps and leaves a template behind.

```gherkin
Scenario: Copy
  Given a person with the right projects.create who may manage the project
  When they choose "Copy" and give name, client and first day
  Then the new project has the same work packages, milestones, links and tasks as a project from a template, with moved dates

Scenario: What is not copied
  Then hours, expenses, reports, invoices, amounts, comments, files and people are not in the copy

Scenario: No template stays behind
  Then the list of templates is the same as before

Scenario: Own fields
  Given a required own field
  Then it is asked, as with a template
```

Not in this story: choosing what to copy (to be added to the backlog); contracts and rates stay out, they are agreed anew.

## S-1805 Work through a kickoff checklist

Persona: a project lead in the first week of a project.

User story: As a project lead, I want a short list of what must be settled at the start, so that nothing is forgotten.

Requirement: PRD-ONB-10.

What exists: checklists only inside a task (`Checks`); two shipped templates have a task for the kickoff meeting.

```gherkin
Scenario: The list is there
  When a project is started, empty or from a template
  Then its page shows five points: kickoff meeting, people involved, plan for communication, access, day of the first service report

Scenario: Tick off
  Given a person with the right projects.manage in the project
  When they tick a point
  Then who and when stand beside it, and members see it

Scenario: Change
  Then points can be added, renamed and removed in the project, and a template keeps its list

Scenario: Done
  When all points are ticked or the list is closed
  Then it folds away and can be opened again

Scenario: Running projects
  Then projects from before have no list, and one can be added
```

Not in this story: due days, people and reminders for each point; that is what tasks are for, so they stay out.

## S-1806 Keep the roles of a team in a template

Persona: a project lead whose projects always need one consultant and two developers.

User story: As a project lead, I want the template to know which roles are needed, so that I only choose the people.

Requirement: PRD-PROJ-08.

What exists: a template keeps packages, milestones, links, tasks, workflows, rules and the board, and never people (`Templates`).

```gherkin
Scenario: Keep the roles
  When a project is kept as a template
  Then the template has the number of members for each role in the project, without names

Scenario: Choose people at the start
  Given a person with the right projects.members.manage
  When they start a project from it
  Then each place offers active people of the company, and a place can stay open

Scenario: Nobody gives more than they hold
  Then the same limits count as when a member is added

Scenario: Templates from before
  Then they work as until now

Scenario: Export and import
  Then a template as a file holds the roles and no names
```

Decided: a template never holds people, because people leave and a file goes to other companies.

Not in this story: suggestions by free time or skills (0.31), a wiki in the template (0.33).

## S-1807 Enter dates in the own format and calendar

Persona: Emir, who reads 05.02.2027 while his browser asks for 02/05/2027.

User story: As a person, I want to enter dates as I read them, so that I do not book on the wrong day.

Requirements: BL-179, BL-126 (the part about the date).

What exists: dates are shown in the format and calendar of the person (`Formats`). Entering uses the field of the browser at about 95 places in 45 files, most of them through `TextField.vue`, and follows the browser.

```gherkin
Scenario: The own format
  Given a person with the format German
  Then every date field shows and takes 05.02.2027, whatever the browser is set to

Scenario: Another calendar
  Given a person with the Persian calendar
  Then the field shows it, takes it and saves the same day

Scenario: By keyboard
  Then a date can be typed, chosen with the arrow keys and read by a screen reader

Scenario: On a tablet
  Then the calendar fits at 768 px in both directions and can be used with a finger

Scenario: No day is moved
  Then leap days, the last day of a month and days of the change to summer time arrive as chosen, in every time zone

Scenario: Everywhere
  Then no page uses the field of the browser for dates any more, and a test keeps it so
```

Finance review is needed: a date decides tax rate and period. One shared field replaces the others; it is built first and then used page by page.

Not in this story: times of day in the own format and words such as "tomorrow" (to be added to the backlog).

## S-1808 Save a board view with its rows and cards

Persona: a team lead who looks at the board in one way in the morning and in another at noon.

User story: As a team lead, I want a saved view to bring back the board as I left it, so that I do not set it up again.

Requirement: PRD-VIEW-01.

What exists: a saved view keeps filter, kind of view, columns and order (`Filters::LOOK`). Rows, colour, width and fields of the cards are kept only for each project (`BoardController::shareView()`).

```gherkin
Scenario: Save and open
  Given a board with rows by person and colour by priority
  When it is saved as a view and opened later
  Then rows, colour, width and fields of the cards are the same

Scenario: Shared
  When the view is shared
  Then others see the same look, and only tasks they may see

Scenario: Views from before
  Then they open as until now, with the look of the project
```

The right is work.view in the project, as for saved views today; only who made a view changes or removes it.

Not in this story: new kinds of rows (roadmaps in 0.32).

## S-1809 Save views of the portfolio, invoices and quotes

Persona: Lejla, who looks at overdue invoices every Monday.

User story: As a person who works with lists, I want to save a list as I set it, so that one click brings it back.

Requirements: PRD-VIEW-01, BL-053 (rest).

What exists: saved views with sharing and a tile on the dashboard, for tasks only (`Filters`). The other lists keep filters, order and groups in their address (`ListFilters.vue`, `PortfolioView`).

```gherkin
Scenario: Save
  When a person saves a filtered list under a name
  Then it stands above this list and opens with the same filters, order and groups

Scenario: Share
  When it is shared
  Then others see the view, and in it only what their own rights allow

Scenario: On the dashboard
  When a view is put on the dashboard
  Then a tile shows how many entries it has for the person who looks

Scenario: A filter that no longer fits
  Given a client in the filter was removed
  Then the view opens, and says that this filter was left out
```

The right is the one that opens the list: projects.view, invoices.view or quotes.view. Saved is what stands in the address of the list, checked by the rules of the list each time it is opened.

Not in this story: views for expenses, absences and reports (to be added to the backlog).

## S-1810 See what happened in the own projects

Persona: a project lead who was away for two days.

User story: As a member of projects, I want to see on the dashboard what happened, so that I do not open every project.

Requirement: BL-105.

What exists: each project has a history that hides what a person may not see (`History`). The dashboard shows notices for oneself, but no projects.

```gherkin
Scenario: The last events
  Given a member of three projects
  Then the dashboard shows the last ten events of these projects, newest first, with project, person and time, and a link

Scenario: The same rights as in the project
  Then what the history of a project hides is missing here as well, also amounts and restricted own fields

Scenario: No longer a member
  When the person leaves a project
  Then its events are gone from the dashboard

Scenario: Fast
  Then the dashboard stays within the time its performance test allows, with 200 projects
```

Not in this story: choosing kinds of events, events by mail (both stay in BL-105).

## S-1811 Own fields on work packages

Persona: a project lead who needs a cost centre for each work package.

User story: As an administrator, I want own fields on work packages, so that what our company needs is kept where the work is planned.

Requirement: BL-052 (part).

What exists: own fields for projects with kinds, required, restricted and history (`ProjectFields`, `ProjectFieldController`), and separate ones for tasks.

```gherkin
Scenario: Define
  Given a person with the right core.settings.manage
  When they make a field for work packages
  Then it has the same kinds and options as a field of a project

Scenario: Fill in
  Given the right projects.wbs.manage
  Then the field stands in the window of a work package, and a required one is asked for new packages
  And packages that the program makes itself (from a quote, a template, a copy, a sample) may be without it; it is asked for at the next change

Scenario: Restricted
  Then value and name are hidden from who may not see them, on the page, in exports, in the history and by the API

Scenario: Templates
  Then a project from a template keeps the values, without restricted ones the starter may not see
```

Not in this story: contracts (S-1812), search and saved views by these fields (stay in BL-052).

## S-1812 Own fields on contracts

Persona: Lejla, who needs the order number of the client's purchasing department for each contract.

User story: As an administrator, I want own fields on contracts, so that nobody keeps a second list.

Requirement: BL-052 (part).

What exists: what S-1811 leaves behind; contracts have no own fields.

```gherkin
Scenario: Define and fill in
  Given a field for contracts and a person with the right projects.contracts.manage
  Then the field stands in the window of a contract with the same kinds and options

Scenario: Restricted
  Then value and name are hidden from who may not see them, on the page, in exports and by the API

Scenario: Issued documents
  When a field is changed
  Then invoices already issued stay as they are
```

Not in this story: printing these fields on invoices (invoices have own fields, BL-068), sums over fields (stay in BL-052).

## S-1813 Note skills and languages of a person

Persona: Amra, who looks for somebody who speaks German.

User story: As an administrator, I want to note skills and languages of a person, so that I find the right one for a project.

Requirement: PRD-ONB-07.

What exists: nothing; a person has name, address and roles.

```gherkin
Scenario: Note them
  Given the right core.users.manage
  Then a person has a list of skills and of languages, each a word, suggested from those already used

Scenario: Find somebody
  When "German" is typed into the search of the list of people
  Then those who have it are shown

Scenario: The person sees it
  Then everybody sees their own entries on their profile and in the export of their data
  And they are removed when the person is made anonymous
```

Not in this story: levels and proofs of a skill (to be added to the backlog), skills in the planning of people (0.31).

## S-1814 See the keys of every page

Persona: Emir, who likes to work without a mouse.

User story: As a person, I want to press "?" on any page and see which keys work there, so that I learn them where I need them.

Requirement: PRD-HELP-03.

What exists: the overview and its list only on the pages of tasks (`ShortcutHelp.vue`, `shortcuts.ts` in the module of tasks).

```gherkin
Scenario: On every page
  When a signed-in person presses "?" outside a text field
  Then a window shows the keys that work everywhere and those of this page

Scenario: While writing
  Given the cursor in a text field
  Then "?" is just a character

Scenario: No key that does nothing
  Then the overview lists only keys that work on this page for this person

Scenario: Without a keyboard
  Then the menu of the help opens the same window
```

There is nothing to do by the API.

Not in this story: new keys and choosing own keys (to be added to the backlog).

## S-1815 Read a hint at an advanced field

Persona: Lejla, who does not know what a routing number is.

User story: As a person, I want a short explanation at a difficult field, so that I do not have to leave the page.

Requirement: PRD-HELP-03.

What exists: some fields have a line of help below them, but there is no common way for a hint that is opened, and most difficult fields have none.

```gherkin
Scenario: Open a hint
  When a person clicks, touches or reaches the sign beside the field by keyboard
  Then one or two sentences say what it is for, with an example, and Escape closes it

Scenario: Where
  Then the fields for tax, electronic invoice, numbering, rounding, budget and working time have one

Scenario: Screen reader
  Then the hint is read together with the field

Scenario: On a tablet
  Then the hint fits on the page in both directions and does not cover the field
```

Finance review is needed for the texts about tax. There is nothing to do by the API.

Fields of the settings keep the line of help that always stood below them: it is read without opening anything, and the sign would only repeat it.

Not in this story: hints on further fields; they follow in the release that works on their page.

## S-1816 Choose a compact display

Persona: Lejla, who wants to see more rows of a list at once.

User story: As a person who works with long lists, I want a compact display, so that I scroll less.

Requirement: PRD-NFR-UX-07.

What exists: only the board has a compact form. Light and dark are chosen on the page Appearance (`Appearance.vue`, `HandleAppearance`).

```gherkin
Scenario: Choose
  When a person chooses "compact" on the page Appearance
  Then lists, tables and forms are closer together on all their devices, from the first moment a page is shown

Scenario: Nothing gets smaller than allowed
  Then text keeps its size, and what is touched is at least 24 px high

Scenario: The usual display
  Then who chooses nothing sees the program as until now

Scenario: On a tablet
  Then the compact display works at 768 px in both directions
```

It is done with the shared sizes of the design, not page by page. Everybody changes only their own display.

Not in this story: a default for the company and own sizes of text (to be added to the backlog).

## S-1817 Read the help without a network

Persona: Emir, who works in the train.

User story: As a person on the way, I want to open the help without a network, so that I am not stuck.

Requirement: PRD-HELP-01.

What exists: the help fetches the guides each time it is opened (`HelpPanel.vue`, `HelpLibrary`). The program can already keep the week for work without a network (`offline.ts`).

```gherkin
Scenario: Without a network
  Given a person who has opened the help once on this device
  When the network is gone and they open it again
  Then all chapters in their language are there, also those they never opened

Scenario: A new release
  When the network is back and the guides have changed
  Then the new ones are shown and kept

Scenario: Somebody else on the same device
  Then after signing out the device keeps no guides
```

Only guides are kept, never data of the company. The API has them already or gets them by one address to read.

Not in this story: further pages of the program without a network (to be added to the backlog), videos (PRD-HELP-07, need somebody to make them).

## S-1818 Follow a tutorial on the documentation website

Persona: Amra, who learns best by doing it once.

User story: As a new user, I want a tutorial from the first client to the first invoice, so that I see how the parts belong together.

Requirement: PRD-HELP-05.

What exists: the website has guides by role, cards, operation, notes and the API (`BuildDocs`). Nothing leads through a whole task.

```gherkin
Scenario: Three tutorials
  Then there are "From the first client to the first invoice", "A week of an employee" and "A project from start to report", each with numbered steps and pictures

Scenario: They are right
  Then each step was done once in the program of this release, with invented data

Scenario: Languages
  Then each tutorial is there in Bosnian, English and German, and the search of the website finds it
```

Not in this story: videos, tutorials inside the program (the tours exist).

## S-1819 Read how to build on the program

Persona: a developer at a company that wants to connect its own software.

User story: As a developer, I want a guide that starts with the first call, so that I do not have to guess from the list of endpoints.

Requirement: PRD-HELP-05.

What exists: the description of all endpoints (`docs/api/openapi.json`) and texts about architecture and modules that are not on the website.

```gherkin
Scenario: The first call
  Then the guide leads from a token with its scopes to a first answer, with an example that works as it stands

Scenario: What goes wrong
  Then errors, limits of calls, pages of a list and web hooks each have a section with an example

Scenario: Modules
  Then a section explains how a module is built, from the text that already exists

Scenario: Always right
  Then every address named in the guide exists in the description of the endpoints, and a test keeps it so
```

English only, like the description of the API.

Not in this story: a public kit for extensions (0.34, PRD-CORE-11).

## S-1820 See the company logo clearly on the sidebar

Persona: Amra, whose logo is dark blue.

User story: As an administrator, I want my logo to be readable on the dark sidebar, so that the program looks like ours.

Requirement: BL-024 (rest).

What exists: the colour of buttons fits light and dark. The logo stands on the sidebar without a background (`AppLogo.vue`), and a dark one disappears.

```gherkin
Scenario: A light background
  Given a person with the right core.branding.manage
  When they switch on "light background behind the logo"
  Then the logo stands on a light area with round corners, in light and dark, wide and folded

Scenario: See it before
  Then the preview on the page of the brand shows it before saving

Scenario: Without a change
  Then companies that do nothing see their logo as until now
```

Not in this story: a second logo for dark pages and a check that decides by itself (both stay in BL-024).

## S-1821 Read Arabic words well inside other languages

Persona: Emir, who works in German and has a client with an Arabic name.

User story: As a person, I want Arabic words to be readable wherever they stand, so that I can tell names apart.

Requirement: BL-025 (rest).

What exists: Arabic and Persian pages have their own font (`tokens.css`); single words on other pages take whatever the device has. The contrast of all pages is checked in light and dark, but not in windows that a click opens.

```gherkin
Scenario: A name in another script
  Given a page in German with a client whose name is Arabic
  Then the name is shown in the Arabic font of the program, and the text around it is unchanged

Scenario: Nothing from outside
  Then the font comes from the program itself, and is loaded only when such a word is on the page

Scenario: Windows
  Then the check of the contrast also covers the windows for a client, a task and an invoice, in light and dark
```

There is nothing to do by the API.

Not in this story: fonts for further scripts (stay in BL-025).

## Already met, no story needed

- BL-104: required own fields are asked when a project starts from a template or a quote, and changes are in the history.
- BL-025: the contrast of every page is checked in light and dark, also through transparent layers.
- BL-024: the colour of buttons is chosen for light and dark.
- BL-126: the languages for tests are off in production.
- PRD-ONB-01: logo, legal data, VAT status and invoice numbers can be set; S-1787 only brings the VAT status to the front.

## Not planned here, and where it goes

- Calendar feed of absences (BL-126): 0.33, with the other calendars, after a security decision.
- Invitations by a company directory: 0.28. Contacts of clients as users: 0.29 and 0.30.
- Rest of BL-111, such as tasks by e-mail, several people on a task and import of tasks: stays in the backlog.
- Tax labels for Bosnia and Herzegovina, videos and a check by native speakers: need somebody outside.
