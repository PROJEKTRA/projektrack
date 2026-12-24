# E05: Requests of the owner, 22.12.2026

Status: story written before the code; design review by security before any code. The release number and its name are the owner's. Format and Definition of Done as in `E02-owner-requests-21-12-2026.md`.

## S-1743 An administrator wipes the data of the company, keeping what is chosen

Status 22.12.2026: slice 1 built (switch per company, one holder named by console command (no role; revocable), preview of areas and people; nothing is deleted). Slice 2 waits for the owner's decision and for rules R1 to R10.

Persona: the owner who tested the system with made-up data and wants to start clean before real work, without setting everything up again.

User story: As the owner, I want to delete the data of my company, choosing which people and which areas stay, so that real work starts from a clean state.

Request (22.12.2026): an administrator can wipe the database, users, invoices and the rest included; they can choose which users are not deleted and which parts of the database are not deleted; a strong security system is required.

### Open decision of the owner

The project rules forbid deleting issued invoices, approved times and approved report snapshots, and bookkeeping law requires keeping issued invoices and the bank statements they are matched with. Proposal: while nothing of that kind exists, everything can be wiped; once one exists, these records, and what they need (their customers, projects, people, numbers), stay and cannot be chosen for deletion. A person who is deleted but named on a kept record is deactivated and stripped of personal data instead. The alternative is a separate "test phase" mode, set by the operator, in which also these records can be wiped; the owner decides.

### Safeguards

1. **Off by default.** Only the operator can turn it on, on the server (`DATA_RESET_COMPANY=<company>`). Without it the page does not exist (404).
2. **Its own right**, held by one person per company, given by no role and no page: only the operator, on the server. It ends when that person's password, address or second factor changes. Web only: never the API, never an app or personal token, never a portal or service user.
3. **Proof at the moment of the request:** a fresh password, a fresh one-time code (two-factor is required for this right), and the exact name of the company typed.
4. **A preview first:** the page shows, per area, how many records would be deleted and how many stay and why. Nothing changes.
5. **A backup first:** a backup is made and verified before anything is deleted; when it fails, nothing is deleted.
6. **Time to stop:** the deletion runs 15 minutes after the request. Every administrator is told by e-mail at once and can cancel it until then.
7. **The trace stays:** the audit log and its chain are never deleted; request, cancellation and execution are recorded with the counts per area, no personal data.
8. **One company only:** nothing of another company is read or changed. The whole deletion succeeds or nothing is deleted.
9. **The person who asks stays**, and at least one administrator with two-factor authentication stays.

### Areas

Time and absences; expenses; quotes and order documents; invoices and payments; bank; projects and tasks; customers; rates; service reports and sign-offs; automation and integrations; people and roles (with the chosen people kept); company settings and texts (kept unless chosen). An area that another kept area needs cannot be chosen alone: choosing customers also means projects, quotes and invoices, and the page says so.

### Acceptance criteria

```gherkin
Scenario: Turned off
  Given the server setting is not set
  Then nobody sees the page and its addresses answer "not found"

Scenario: The right is not given by a role
  Given an administrator without the right
  Then the page answers "forbidden"

Scenario: The preview changes nothing
  When I choose areas and people to keep
  Then I see the counts that would be deleted and kept, and nothing is deleted

Scenario: Proof is needed
  Given a wrong one-time code, a wrong company name or an old password confirmation
  Then no deletion is planned

Scenario: Cancel
  Given a planned deletion
  When any administrator cancels it before the time
  Then nothing is deleted and the cancellation is recorded

Scenario: Backup first
  Given the backup fails
  Then nothing is deleted and the administrators are told

Scenario: Keeping chosen people and areas
  Given I keep Mia and the customers
  When the deletion runs
  Then Mia can sign in, the customers are there and the other areas are empty

Scenario: Issued invoices stay
  Given an issued invoice
  Then invoices, its customer and its numbers cannot be chosen for deletion

Scenario: Another company
  Given a second company on the instance
  Then its data is exactly as before

Scenario: The trace
  Then the audit log holds the request and the execution with counts, and its chain verifies
```

Priority Should (before the first real use). Estimate 40 h. Dependencies: backups. Modules: core; every module says what it holds in an area through a contract, so no module touches the tables of another. Reviewers: `security-engineer` (design before code, and code), `solution-architect`, `qa-engineer`, `finance-tax-expert` (retention).

### Rules from the security design review (22.12.2026), binding for slice 2

- R1 A restored backup cancels every planned deletion; a plan expires 30 minutes after its time.
- R2 The operator's switch names the one company it is for. On an instance with several companies nothing is deleted until a single company can be restored.
- R3 Other active administrators are never deleted, nor anybody the requester may not manage. No deletion within 24 hours after a change of the requester's administrator role, e-mail or two-factor.
- R4 The request checks the password itself and a one-time code (no recovery code), with a shared limit on attempts; the switch, the right, two-factor and the account are checked again at execution.
- R5 The notices are sent at once, also to former administrator addresses; when they cannot be delivered, nothing is planned. A longer waiting time or a second administrator's approval is preferred (owner decides).
- R6 From backup to end the company is read only, jobs and scheduler included; the scope is counted again under lock and any change stops the deletion.
- R7 The backup is signed and checked against its manifest, kept under its own name with a stated retention. Any failure stops the deletion.
- R8 Records are classified, not only areas: the audit log, the AI log, roles, security settings and numbers already sent out are never deleted; records the law keeps are never changed by a cascade. While any exist, the first version refuses.
- R9 Queued jobs of the company are removed; tokens, grants, links and connections of removed data are ended.
- R10 Files are deleted after the commit from a stored, resumable list. The operator grants the right with a console command, audited.

Preview (slice 1): counts per area only, reasons as fixed words, never names, numbers or amounts of records; people shown with name, e-mail and whether they are administrator; choices sent by POST; every tenant table belongs to exactly one area or is marked as always kept (checked by a test); the page is not found before any sign-in when the switch is off. No API by design: an exception to "every action has an endpoint".

### Delivery

- Slice 1: the switch, the right, the page with areas and people, and the preview (nothing is deleted).
- Slice 2: the request with its proofs, the waiting time with cancel, the backup and the deletion of the areas without legal records.
- Slice 3: what the owner decides about records the law keeps.

## S-1744 The company data at the foot of every page of an invoice

Status 22.12.2026: built.

User story: As the owner, I want the company data with tax number, bank and account number fixed at the foot of every page of an invoice, so that the reader finds them on every sheet.

```gherkin
Scenario: Every page
  Given an invoice of two pages in any design
  Then the foot of both pages shows name, address, tax number, VAT ID, bank, IBAN, BIC and the page number
  And none of these lines is part of the text that flows from page to page
```

## S-1745 A QR code to pay the invoice

Status 22.12.2026: built (generated EPC code and own picture, choice in the invoice design, API). The Word copy of an invoice carries no code.

Persona: an administrator who sets up invoicing; a customer who pays with a phone.

User story: As the owner, I want a QR code for payment on my invoices, generated from the invoice or my own image from the bank, so that the customer pays without typing.

Rules:
- A choice in the design of the invoice: none (default), generated, own image.
- Generated: the European payment code (EPC069-12) with name, IBAN, BIC, amount and invoice number. Printed only on an invoice (not on a credit note or cancellation) in EUR with an IBAN of a SEPA country. Otherwise no code is printed and nothing else changes.
- Own image: PNG or JPG, printed as uploaded on invoices. It carries no amount unless the bank put one in it; the page says so.
- The choice and the image are sealed with the invoice: a later change leaves issued invoices as they are.
- Changing either needs the right to the settings and a fresh password, and is audited: the code decides where money goes.
- A generated code for domestic payments in Bosnia and Herzegovina follows when the Central Bank publishes its specification (not found on 22.12.2026). Bosnia and Herzegovina has applied for SEPA and is not a member yet.

```gherkin
Scenario: Generated code
  Given the choice "generated", an IBAN of a SEPA country and an invoice in EUR
  When the invoice is issued
  Then the PDF shows a code that holds the IBAN, the total and the invoice number

Scenario: No code where it would not work
  Given the choice "generated" and an invoice in BAM, or an IBAN outside SEPA, or a credit note
  Then the PDF has no code

Scenario: Own image
  Given an uploaded QR image and the choice "own image"
  Then invoices show that image
  When the image is replaced
  Then an invoice issued before keeps the old one

Scenario: Not for everyone
  Given a user without the right to the settings
  Then the upload is refused
```

Reviewers: `finance-tax-expert`, `qa-engineer`, `security-engineer`.

## S-1746 An overview of the work roles, with rename, retire and delete

Status 23.12.2026: built; reviews open.

Persona: who manages rates and wants to see who works in which role and on which project.

User story: As the owner, I want one page that shows which work roles exist and to whom and on which project they are assigned, and to change or delete a role, so that I keep the roles in order.

Request (23.12.2026): there is no visible overview of the existing work roles; it must show which roles exist, to whom and on which project they are assigned, with the option to edit or delete a role.

Rules:
- Own page **Work roles**, in the menu next to the hourly rates and as a tab of the rate pages. The rights are those of managing roles: `rates.manage` and `rates.view_sales`.
- Per role: the people who hold it with their dates, the projects where somebody works in it, the number of work packages assigned to it, and what else names it (rates, time, timers, quote lines). Retired roles are marked; the list can be searched.
- A role is deleted only while nothing that stays names it: no rate (sales or cost, also an ended one), no time entry or running timer, no quote line, and no approved time without a job of its own on a day the person held the role. Approved time, quotes and invoices stay explainable.
- Deleting removes the assignments of the role to people, projects and work packages, after a confirmation that lists them. A work package that had no other role is open to everybody on the project again.
- A role with history is not deleted: the answer names where it is used, and the page offers to retire it.
- The deletion is audited with the ids and counts of what was removed. Each module answers for its own records through a contract.

```gherkin
Scenario: Overview
  Given a role held by a person, used in a project and assigned to a work package
  Then the page shows the role with the person and dates, the project with the person, and one work package

Scenario: Delete a role without history
  Given a role assigned to a person, a project and a work package, and nothing else
  When I delete it and confirm
  Then the role and these assignments are gone and the audit log holds their ids

Scenario: A role with history stays
  Given a role that a rate, a time entry, a timer or a quote line names
  When I delete it
  Then nothing changes, the answer says where it is used, and I can retire it

Scenario: Approved time of a person who held the role
  Given approved time without a job of its own on a day the person held the role
  Then the role is not deleted

Scenario: Not for everyone
  Given a user without the rights
  Then the page, the list and the deletion are refused

Scenario: Another company
  Then its roles are neither listed nor deleted
```

Reviewers: `qa-engineer`, `security-engineer`, `ux-ui-designer`.
