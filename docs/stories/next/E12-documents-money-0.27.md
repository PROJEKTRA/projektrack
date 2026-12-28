# E12: Documents and money (release 0.27 and the next number)

Part 2 of `E09-rest-0.25.md`, the older entries that `E07-way-to-1.0.md` gives to 0.27, and BL-191 and BL-197. Each story is built and tested by itself. The code was read on 26.12.2026; the line "What exists" names what to reuse.

Order: worth for a service company of 1 to 50 people in Bosnia and Herzegovina, Germany, the rest of the EU and the USA. Size: S is one place in the program, M is several places or a new table, L is a new area or a change in many places. All stories are for the Community edition; where a part belongs to Business, the story says so.

"Finance" means: money, tax or time, done only after the review of finance and of quality, tests first. "Accountant" means: the part named in the story stays switched off until the answer stands in `docs/decisions/open-tax-questions.md`.

## Release 0.27

| Story  | What a person can do                                       | Requirement               | Priority | Size | Finance | Accountant                                                                | Builds on                                              |
| ------ | ---------------------------------------------------------- | ------------------------- | -------- | ---- | ------- | ------------------------------------------------------------------------- | ------------------------------------------------------ |
| S-1822 | Approve and invoice time in a company of one person        | BL-197, PRD-TIME-10       | Must     | M    | yes     | no                                                                        | `Timesheets`, `Expenses`, `Absences` (as a pattern)    |
| S-1823 | Write a down payment and a final invoice                   | PRD-INV-01, BL-031        | Must     | L    | yes     | yes, for all but sellers in Bosnia and Herzegovina outside the VAT system | `Invoices`, `TaxEngine`, `EInvoice`, `Ledger`          |
| S-1824 | Name the contract and read what is wrong with an e-invoice | PRD-INV-11, PRD-INV-12    | Must     | M    | yes     | no                                                                        | `EInvoice::missing()`, `EInvoice::validate()`          |
| S-1825 | Hand in and approve a month                                | PRD-TIME-10               | Must     | M    | yes     | no                                                                        | `Timesheets::submitWeek()`, `ApprovalController`       |
| S-1826 | Set a budget of money and own warnings for a contract      | PRD-PROJ-03, PRD-PROJ-04  | Must     | M    | yes     | no                                                                        | `Budgets`, `ContractController`, `Figures`             |
| S-1827 | Report to a client, or on a person, over all projects      | PRD-REP-01                | Must     | L    | yes     | no                                                                        | `Reports`, `ReportFiles`                               |
| S-1828 | See margin and enter percent complete                      | PRD-CTL-01                | Should   | M    | yes     | no                                                                        | `Margins`, `Figures`, `PackageDialog.vue`              |
| S-1829 | Use own service categories with their tax class            | PRD-PROJ-06, BL-046       | Should   | M    | yes     | no                                                                        | `WorkPackage::CATEGORIES`, `Invoices::draftFromTime()` |
| S-1830 | Change the currency of a draft without surprises           | BL-147                    | Should   | M    | yes     | no; a question stays open                                                 | `Invoices::changeCurrency()`, `Invoice.vue`            |
| S-1831 | Know which rate counts and why                             | BL-155                    | Should   | M    | yes     | no                                                                        | `Rates`, `RateController`, `RateApiController`         |
| S-1832 | Keep an undone payment of an expense in the records        | BL-125 (part)             | Should   | S    | yes     | no                                                                        | `Expenses::undoPayBack()`, `ExpensePayment`            |
| S-1833 | Trust the result of the period                             | BL-166                    | Should   | M    | yes     | no; one part put aside until the answer                                   | `Dashboard::resultFor()`, `SameBill`                   |
| S-1834 | Read the history of a client                               | PRD-CRM-05 (part)         | Should   | M    | no      | no                                                                        | `CompanyController`, `ContactRecords` (as a pattern)   |
| S-1835 | Attach files to a quote                                    | PRD-QUO-01, BL-079 (part) | Should   | M    | no      | no                                                                        | `FileStore`, `SendQuote`, `QuotePage`                  |
| S-1836 | Round time by company, client or contract                  | PRD-TIME-08               | Should   | M    | yes     | no                                                                        | `Rounding`, `ProjectDirectory::rounding()`             |

## The next number

| Story  | What a person can do                           | Requirement                          | Priority | Size | Finance | Accountant            | Builds on                                        |
| ------ | ---------------------------------------------- | ------------------------------------ | -------- | ---- | ------- | --------------------- | ------------------------------------------------ |
| S-1837 | Send all reports of a period by e-mail         | PRD-REP-07, BL-082 (part)            | Should   | M    | no      | no                    | `ReportBatch`, status report mail                |
| S-1838 | Check an e-invoice by the official rules       | PRD-INV-12                           | Should   | M    | yes     | no                    | `EInvoice::validate()`, ADR-0008                 |
| S-1839 | Choose that a service is exempt from tax       | PRD-INV-06                           | Should   | M    | yes     | yes, all of it        | `TaxEngine::rateClasses()`, `TaxCase::Exempt`    |
| S-1840 | Choose columns, groups and order of a report   | PRD-REP-04                           | Should   | M    | yes     | no                    | `Reports`, `ReportSheet`, `ReportDoc`            |
| S-1841 | Plan hours of a role in a contract             | PRD-PROJ-03                          | Should   | M    | yes     | no                    | S-1826, `ProjectRoles`                           |
| S-1842 | Enter time on tasks in the week                | PRD-TIME-02                          | Should   | M    | yes     | no                    | `Week.vue`, `IssueTimes`                         |
| S-1843 | See who is there: by project and by year       | PRD-ABS-02 (part)                    | Should   | M    | yes     | no                    | `TeamCalendar`, `Team.vue`                       |
| S-1844 | Let a deputy approve time and expenses         | PRD-ABS-03 (part), PRD-ABS-05 (part) | Should   | M    | yes     | no                    | `Approvers`, `ChosenApprover`                    |
| S-1845 | Mail invoices safely and clear old extra files | BL-089                               | Should   | M    | no      | no                    | `InvoiceController::send()`, `InvoiceDelivery`   |
| S-1846 | Carry leave over with open requests in view    | BL-125 (part)                        | Should   | S    | yes     | no                    | `Absences::balances`, carry-over in `Manage.vue` |
| S-1847 | Book time from the command palette             | PRD-TIME-03                          | Should   | S    | yes     | no                    | Palette action of BL-126                         |
| S-1848 | See which time was changed late                | BL-125 (part)                        | Could    | M    | yes     | no                    | `LateBookings`, `StatusReports`                  |
| S-1849 | Read an adjusted costing sheet back            | PRD-QUO-04, BL-079 (part)            | Could    | M    | yes     | no                    | `CostingSheet`, spreadsheet reader of S-1795     |
| S-1850 | Use an own DOCX template for reports           | PRD-REP-05, PRD-REP-06               | Could    | L    | yes     | no                    | `ReportDoc`, `ReportFiles`, `FileStore`          |
| S-1851 | Drag work packages in the breakdown            | PRD-PROJ-05                          | Could    | M    | no      | no                    | `Project.vue`, `WorkPackageController::move()`   |
| S-1852 | Save views of expenses, absences and reports   | BL-191                               | Could    | M    | no      | no                    | `ListSource`, `SavedViews`                       |
| S-1853 | Give a client a document design of its own     | BL-067 (rest)                        | Could    | M    | no      | no                    | `InvoiceDesign`, `DocumentLook.vue`              |
| S-1854 | Take leave by the hour                         | PRD-ABS-04                           | Could    | L    | yes     | no                    | `Absences`, `WorkingTimes`                       |
| S-1855 | Look at a department                           | PRD-ABS-02 (rest)                    | Could    | L    | no      | no                    | S-1843                                           |
| S-1856 | Use the holidays of a town                     | BL-116                               | Could    | M    | yes     | no                    | `Holidays`, `UserRegion`, `Surcharges`           |
| S-1857 | Copy an invoice to the cent                    | BL-115                               | Could    | S    | yes     | no                    | `Invoices::copy()`, `copy_rounded`               |
| S-1858 | Invoice from another country of the EU         | PRD-INV-08                           | Could    | L    | yes     | yes, for each country | `TaxEngine`, `Retention`                         |
| S-1859 | Read telephone numbers in the usual form       | PRD-US-01, BL-087 (part)             | Could    | S    | no      | no                    | `RegionalFormat`, `CompanyInput`                 |
| S-1860 | Use holidays and overtime of more US states    | PRD-US-06, BL-087 (part)             | Could    | M    | yes     | no                    | `Holidays`, `OvertimeLaw`                        |

## Proposed cut

39 stories are too much for one release. 0.27 takes S-1822 to S-1836: what decides whether a company gets its money and can trust the numbers. The next number takes S-1837 to S-1860: reports in more forms, planning, absences and single countries. They make the program more complete but stop nobody from invoicing.

If 0.27 is still too large, S-1833 to S-1836 move first. S-1822 to S-1827 stay, since a company cannot do that work in another way.

On 26.12.2026 the second part was split once more: 0.28 takes S-1837 to S-1849, S-1851 and S-1852, 0.29 takes S-1850, S-1853 to S-1857, S-1859 and S-1860.

S-1839 and S-1858 wait for the accountant. They are in the next number on purpose: the answer can come while 0.27 is built. No other release is renumbered here; `E07-way-to-1.0.md` already says that a theme that is too large is split and the numbers go on.

## How a part stays switched off

A part that waits for the accountant is built and tested, but the tax rules of the program do not allow it yet. The rules name country and VAT status of the seller, not a setting: a company cannot switch it on by itself. What is off is not offered on the screen, and the API answers 422 with the reason. When the answer is there, a new version of the rules allows it, and the version stands on every document as today (`TaxEngine`). Tests run with the rule on and with the rule off.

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
  When something is approved, issued, undone or set
  Then the audit log has who, when and the names of the fields, never passwords, links or tax numbers

Scenario: What is closed stays
  Then issued invoices, approved time and approved reports are never changed by an update or by a new setting
```

Booking time stays within three interactions and a service report within one click: no story adds a step to them.

Budgets stay inside the company (owner, 21.12.2026, and ADR-0010): no budget, quota or cost stands on a document for a client.

A right or an endpoint that does not exist today is marked "new".

## S-1822 Approve and invoice time in a company of one person

Persona: Amra, who works alone and bills by the hour.

User story: As the only person of my company, I want my time to count as approved when I hand it in, so that I can invoice it.

Requirement: BL-197, PRD-TIME-10.

What exists: nobody approves their own time (`Timesheets::pendingFor()`), nobody corrects it (`Timesheets::correct()`), and the same holds for expenses (`Expenses::decidableBy()`). An invoice takes approved time only, so Amra types it as a free invoice today. Absences already know the case: without anybody who can decide, a request is approved at once and the audit log says so (`Absences`, `approved_without_approver`).

```gherkin
Scenario: Switch it on
  Given nobody else who is active holds the right to approve time or expenses, in the company or in a project, and Amra holds the right core.settings.manage
  When she switches on "I approve my own time and expenses" and confirms with her password
  Then the page says what it means, and the audit log has it

Scenario: Hand in
  Given it is on, and Amra holds timesheets.approve
  When she hands in her week
  Then the time is approved at once, with rate, rounding and minimum as at any approval
  And the audit log marks each entry as approved without a second person
  And she can invoice it

Scenario: Expenses and corrections
  Then her expenses are approved the same way, she can record that they were paid back, and she can correct approved time by a correction entry

Scenario: A second person comes
  When somebody else who could approve becomes active, with whatever license
  Then the setting is off from that moment, and both are told
  And an accountant who only reads invoices does not end it
  And what was approved stays approved, and her new time waits for the other person

Scenario: A company with two people who could approve
  Then the setting is shown as not possible, with the reason

Scenario: Off
  Given Amra did not switch it on
  Then nothing changes, and the page of her time leads to the setting
```

The API: a token with the scope core:admin reads the setting and switches it off; switching it on answers 422, because the page asks for a confirmation of its own and such a token may live for a year. Handing in time by the API comes with S-1825; expenses have `POST api/v1/expenses/submit`.

Finance review is needed: time and money are frozen without a second person. Security review is needed: it takes away the rule of two people. Proposal for both: a guest or a light user does not count as a second person, since neither could approve.

Not in this story: approving the own time when others are there.

## S-1823 Write a down payment and a final invoice

Persona: Amra, who asks for 30 percent before a project starts.

User story: As an owner, I want to invoice a part in advance and take it off at the end, so that I do not pay for the project of my client.

Requirement: PRD-INV-01, BL-031.

What exists: invoice, credit note and cancellation (`Invoices`); a period in advance (`billed_in_advance`), with a warning; payments of an invoice (`Invoices::pay()`). No invoice knows another one as its down payment. The e-invoice writes the amount to pay equal to the total (`EInvoice`), without an amount paid before. The accountant said on 16.12.2026 that advance invoices are needed: without VAT while the seller is outside the VAT system, with the payment recorded and the final invoice linked. The form for a seller in the VAT system is open (question 6).

```gherkin
Scenario: Down payment from a quote
  Given an accepted quote over 10,000.00 BAM of a seller in Bosnia and Herzegovina outside the VAT system
  And a person with the right invoices.create
  When they choose "Down payment" and enter 30 percent
  Then a draft over 3,000.00 BAM names the quote and says that it is a down payment

Scenario: Without a quote
  Then a down payment can be written for a client, a project or a contract as a percent or an amount

Scenario: Final invoice
  Given the down payment was issued and paid
  When the final invoice over 10,000.00 BAM is written
  Then the down payment is offered and listed with its number, day and amount
  And the invoice says: total 10,000.00, paid before 3,000.00, to pay 7,000.00

Scenario: Several down payments
  Then each is taken off once, and none can be taken off by two final invoices

Scenario: Not paid, or only in part
  Given a down payment that is not fully paid
  Then the final invoice names it, and it cannot be issued until the down payment is paid, credited or cancelled

Scenario: More paid before than the total
  Then the draft says so and cannot be issued; a credit note is the way back

Scenario: Cancel
  Given a final invoice that took off a down payment
  Then the down payment cannot be cancelled before the final invoice is
  And after the final invoice is cancelled, the down payment can be taken off again

Scenario: Counted once
  Then the turnover for the limit of 100,000 KM, the result of the period, the export for the accountant and "invoiced" of the project hold 10,000.00, not 13,000.00

Scenario: E-invoice
  Then a down payment has the type for a prepayment invoice, and the final invoice carries the amount paid before, the amount to pay and the number of the down payment

Scenario: Switched on, a seller in the VAT system
  Given the rules allow it in a test
  When a down payment of 3,000.00 BAM net and a final invoice of 10,000.00 BAM net are issued with 17 percent
  Then the down payment is 3,510.00 with 510.00 tax
  And the final invoice shows 11,700.00 with 1,700.00 tax, less 3,510.00 with 510.00 tax, to pay 8,190.00

Scenario: Switched off
  Given any other seller than one in Bosnia and Herzegovina outside the VAT system, and no answer of the accountant
  Then "Down payment" is not offered, the API answers 422 with the reason, and no other invoice changes
```

Rights: invoices.create for the draft, invoices.finalize to issue. New: `POST api/v1/invoices/down-payment` (invoices:write), and `down_payments` in the body of `PUT api/v1/invoices/{invoice}`. Both kinds take their number from the series of invoices.

Finance review is needed for all of it. Accountant: needed before release for every seller except one in Bosnia and Herzegovina outside the VAT system. Also to ask: which day the tax arises, how a small business in Germany words it, whether a down payment that is not paid may be taken off (question 6, question 11, and the questions about a change of the VAT status).

Not in this story: a plan of several payments with days (to be added to the backlog); a down payment on a license order; the tax of a deposit in the USA (stays off).

## S-1824 Name the contract and read what is wrong with an e-invoice

Persona: Lena, who invoices a public client in Germany.

User story: As a person who issues invoices, I want the contract to be named and errors to be said in words, so that the client does not send the invoice back.

Requirement: PRD-INV-11, PRD-INV-12.

What exists: order number, project and service report go into the e-invoice (`EInvoice`), the number of the contract does not (BT-12). What is missing of the most important data is named before issuing (`EInvoice::missing()`). The rest is checked by the schema only, and every other problem gives the one sentence `invoices:errors.einvoice`. An own set of rules in PHP is decided in ADR-0008 and not complete.

```gherkin
Scenario: The contract is named
  Given a draft from a report on the contract "C-2026-004"
  Then the number stands on the draft, and after issuing on the PDF and in the e-invoice

Scenario: Several contracts
  Given time of two contracts in one draft
  Then no number is filled in, the draft says why, and a person can enter one

Scenario: Typed in
  Given a free draft
  When a person with the right invoices.create enters a contract number
  Then it is kept, with at most 60 characters, as the number of a contract itself

Scenario: Each problem in words
  Given a draft with a wrong electronic address and a unit the format does not know
  When it is checked
  Then two sentences in the language of the person say what is wrong, and each leads to the field

Scenario: Before the number
  Given a problem that stops an e-invoice
  Then the invoice is not issued and no number is used

Scenario: Sums and tax
  Then sums, tax for each rate, tax category and its reason are checked by the rules of the format, in both ways of writing it

Scenario: Something unknown
  Given an error no sentence is written for
  Then its code and its place are shown, never only "not valid"

Scenario: Invoices without e-invoice
  Then a plain PDF is not held up by these checks
```

Right: invoices.create, invoices.finalize. The API: `contract_number` in `PUT api/v1/invoices/{invoice}/references`; the list of problems with code, field and text in `GET api/v1/invoices/{invoice}/preview` (both exist and get the new parts).

Finance review is needed: a rule that is too strict stops a right invoice. Tests take the samples the build already checks with the official rules.

Not in this story: the official rules on the server (S-1838); sending by a public portal (0.33).

## S-1825 Hand in and approve a month

Persona: Emir, whose company pays and bills by the month.

User story: As an employee, I want to hand in a whole month at once, so that I do not open five weeks.

Requirement: PRD-TIME-10.

What exists: handing in a week (`Timesheets::submitWeek()`, a button in `Week.vue`), a calendar of the month (`Calendar.vue`), approving many entries at once (`ApprovalController`), closing a month (`Periods.vue`). The API books time but does not hand it in, approve it or list what waits.

```gherkin
Scenario: Hand in a month
  Given drafts from 1 to 30 June and drafts on 1 July in the same week
  And Emir holds the right timesheets.book
  When he opens June in the calendar and hands it in
  Then his drafts of June wait for approval, and those of July stay drafts

Scenario: See it before
  Then the button says how many hours and days go in, and days without time are named, not stopped

Scenario: Some weeks are in already
  Then only what is still a draft or came back is handed in

Scenario: A rule that asks for a text
  Given an entry without the text the company asks for
  Then nothing is handed in, and the day is named

Scenario: Approve a month
  Given a person with the right timesheets.approve
  When they choose Emir and June
  Then his entries of June are listed with their sum and can be approved together

Scenario: More than one step can hold
  Given more than 500 entries
  Then the page says how many are left, and none is approved without being shown

Scenario: The closed month
  Then a closed month cannot be handed in, and the page says so

Scenario: A rule of the company
  Given a rule for "week handed in"
  When a month is handed in
  Then the rule runs once for that month with its hours, not once for each week
```

New: `POST api/v1/timesheets/submissions` with `from` and `to` (timesheets:write, timesheets.book), `GET` and `POST api/v1/timesheets/approvals` (timesheets:approve, a scope of its own, since a token for the own time was not given for that of others). They are taken forward from part 3 of E09 (PRD-CORE-12).

Finance review is needed: days, time zone, a month across a change of the clock.

Not in this story: closing a month by the API (0.28); a reminder for a month that was not handed in (rules of automation can do it); the client signs the hours (exists in Business as sign-off of a report).

## S-1826 Set a budget of money and own warnings for a contract

Persona: Lena, project lead with a contract of 12,000.00 EUR.

User story: As a project lead, I want to be warned before the money of a contract is used up, so that I talk to the client in time.

Requirement: PRD-PROJ-03, PRD-PROJ-04.

What exists: a contract has a budget of hours only (`Contract`), with warnings at 70, 90 and 100 percent that are fixed in the code (`Budgets::THRESHOLDS`). A project has an amount (`budget_minor`), which is shown and never compared. Only own fields of a contract can be written by the API.

```gherkin
Scenario: Budget of money
  Given a person with the rights projects.contracts.manage, projects.budget.view and rates.view_sales
  When they enter 12,000.00 EUR
  Then the contract shows how much of it is used and how much is left

Scenario: What counts as used
  Then the value of approved billable time at its frozen rates and approved expenses that are billed to the client count
  And time without a value is counted and named, never guessed
  And values in another currency are named and not added

Scenario: Warning
  Given the warnings are 70, 90 and 100 percent
  When 8,400.00 EUR are used
  Then the project leads and the people with the rights of this story are told once

Scenario: Own warnings
  When they set 50 and 80 percent
  Then these count for this contract, for hours and for money
  And one that was passed already is not sent again

Scenario: What is allowed
  Then up to five whole numbers from 1 to 200 are taken, and an empty list means no warning

Scenario: Hours and money
  Given a contract with both budgets
  Then each is counted and warned about by itself

Scenario: Without the right to see values
  Given a person who may see hours but not values
  Then they see the budget of hours only, on the page, in warnings and by the API

Scenario: Contracts from before
  Then they keep 70, 90 and 100 percent and have no budget of money
```

Decided while building: an expense has a project and no contract, so it counts at a contract only where the project has no other; otherwise it is counted among those not added. Expenses count with the amount an invoice takes from the receipt. The currency of a project is held while a contract has a budget of money.

New: `POST api/v1/projects/{project}/contracts` and `PUT api/v1/projects/{project}/contracts/{contract}` (projects:write), with all fields of the dialog; taken forward from part 3 of E09.

Finance review is needed. Open for it: whether a fixed price contract compares cost instead of value. Proposal: value, as written, and margin in S-1828.

Not in this story: hours for a role (S-1841); stopping work at 100 percent (nobody may lose time that was worked); the traffic light of a project by money (0.31, PRD-CTL-05).

## S-1827 Report to a client, or on a person, over all projects

Persona: Lena, whose client has four projects and wants one report.

User story: As a project lead, I want one service report for a client over all its projects, so that I do not send four files.

Requirement: PRD-REP-01.

What exists: a report on a project, a work package, a contract or a person inside one project (`Reports::SCOPES`). Every report belongs to one project: its lock, its rights and its mark "outdated" as well. All reports of a period can be downloaded as one file (`ReportBatch`).

```gherkin
Scenario: A client
  Given a person with the right service_reports.generate in all projects of the client "Muster GmbH"
  When they choose the client and May
  Then one report holds the approved time of May of all its projects, with a sum for each project and one for all
  And number, versions, approval and files work as for a project

Scenario: A person
  When they choose Emir and May
  Then the report holds his approved time in all projects and clients, and says that it is for the inside only
  And it cannot be sent to a client, signed by one or invoiced

Scenario: Not all projects
  Given a project of the client with time in May in which the person may not make reports
  Then the page says that one project is left out, without its name, and the report cannot be approved

Scenario: Amounts
  Given two projects, one in EUR and one in BAM
  Then there is a sum for each currency, and they are never added
  And amounts are there only for a person with service_reports.view_amounts in every project of the report

Scenario: Who may open it
  Then a person needs service_reports.view in every project of the report

Scenario: Outdated
  When approved time of one of the projects changes
  Then the report is marked as outdated, as today

Scenario: Fast enough
  Given 100 projects and 5,000 entries in the period
  Then the report is made without the page giving up, also on plain hosting

Scenario: Reports from before
  Then they open, download and count as before
```

Decided while building: work packages are named with the number of their project, so that two of the same name stay two and each is rounded by itself, once for each work package and rate; an invoice rounds once more for each job role, so the two can differ by a cent. A report over several projects takes up to 5,000 entries. Time of a project that had none until then, or of one that went to another customer since, marks the report as outdated as well. Moving a project to another customer changes nothing on a report that is there: it says what was true when it was made. A new version is refused while a project would be left out of it. A report on a person never says in how many other projects the person worked. Rules of the automation always hear of 70, 90 and 100 percent of a budget; the notices follow the warnings of the contract.

The API: `scope` takes `company` and `person` in `POST api/v1/service-reports` (service_reports:write); without `project_id`. New: `GET api/v1/service-reports` and `GET api/v1/service-reports/{report}/download/{format}` (service_reports:read), which are missing today.

Finance review is needed: sums, currencies and the minimum of a cell. Security review is needed: the first report over several projects.

Not in this story: an invoice from a report over several projects (one draft for each project stays the way; to be added to the backlog); hours of absence in the report on a person.

## S-1828 See margin and enter percent complete

Persona: Amra, who wants to know which contract earns money.

User story: As an owner, I want the margin of a contract and of a work package beside the progress, so that I can act before the end.

Requirement: PRD-CTL-01 (basic part; earned value and forecast stay in 0.31).

What exists: margin of approved time for each project and each entry on a page (`Margins`, `Margin.vue`), without the API, and only for projects billed by time. The project page has planned and actual hours, value, cost, purchases, invoiced and left hours for contract and work package (`Figures`), no margin. The server takes `percent_complete`, but no field asks for it (`PackageDialog.vue`); the board only shows it.

```gherkin
Scenario: Margin of a contract and a work package
  Given approved time worth 5,000.00 EUR at a cost of 2,900.00 EUR, and purchases of 300.00 EUR
  And a person with the rights rates.view_sales and rates.view_cost
  Then the project page shows a margin of 1,800.00 EUR and 36 percent

Scenario: Fixed price
  Given a contract with a fixed price
  Then the margin takes the amount invoiced so far, says so, and does not take hours times rate

Scenario: Something is missing
  Given time without a cost
  Then no margin is shown, and the page says how many entries have none

Scenario: Percent complete
  Given a person with the right projects.wbs.manage
  When they enter 60 for a work package
  Then it stands on the page, the board and the plan

Scenario: The packages below
  Given a work package with others below it
  Then its percent comes from them, weighted by planned hours, and cannot be typed
  And without planned hours each counts the same

Scenario: Done
  When a work package is closed
  Then the page offers 100 percent and does not force it

Scenario: Budget of money
  Given a contract with a budget of money (S-1826)
  Then what is left stands in the same row
```

New: `GET api/v1/projects/{project}/figures` (projects:read, each figure only with its right) and `GET api/v1/rates/margin` (rates:read, rates.view_cost and rates.view_sales). `percent_complete` joins `PUT api/v1/projects/{project}/work-packages/{package}/plan`.

Finance review is needed.

Decided while building: a package without planned hours weighs as much as the others do on average, so that one of them does not take the weight of all. A margin shows only where nothing is missing.

Not in this story: forecast, earned value and use of people (0.31); margin in a document for a client.

## S-1829 Use own service categories with their tax class

Persona: Lena, whose company sells training, translation and support.

User story: As an administrator, I want categories in our own words, each with its tax class, so that reports speak our language and invoices take the right rate.

Requirement: PRD-PROJ-06, BL-046.

What exists: six categories fixed in the code (`WorkPackage::CATEGORIES`), with their sums in service reports. Every line made from time has the class "standard" (`Invoices::draftFromTime()`, `draftFromReport()`), and a person changes it by hand on the draft. The classes a country knows come from `TaxEngine::rateClasses()`.

```gherkin
Scenario: Own categories
  Given a person with the right core.settings.manage
  When they add "Training", rename "Support" and hide "Operations"
  Then work packages offer the new list in the order chosen

Scenario: In use
  Given a category that work packages use
  Then it can be hidden and not deleted, and the packages keep it

Scenario: Documents from before
  Then approved reports and issued invoices keep the name they were made with

Scenario: Tax class
  Given a German seller, and "Translation" with the reduced class
  When an invoice is made from 1,000.00 EUR of consulting and 500.00 EUR of translation
  Then its lines have 19 and 7 percent, and the tax is 225.00 EUR
  And two categories with different classes never share a line

Scenario: Only what the rules take
  Given a seller in Bosnia and Herzegovina
  Then only the standard class is offered

Scenario: The category changes later
  Given approved time that is not invoiced
  When the class of its category changes
  Then the next draft takes the new class, and the draft says that a class comes from the category

Scenario: From a report
  Then an invoice from a service report has the same classes and its total before tax is still the total of the report
```

New: `GET` and `PUT api/v1/projects/categories` (projects:read, and core:admin to change). The names that ship stay in all languages; own names are written once, or once for each language of the documents.

Finance review is needed: tax, and lines that are split. Which service has the reduced rate is for the company and its adviser; the page says so. The class "exempt" is not offered here (S-1839).

Decided while building: names must differ in every language of the company, since a report adds time up by name. The company cannot move to a country that does not know the class of a category. A class counts on the day the draft is made; a draft that is there keeps its lines.

Not in this story: a rate for each category (roles and contracts have rates); categories of tasks.

## S-1830 Change the currency of a draft without surprises

Persona: Amra, who made a draft in BAM for a client who pays in EUR.

User story: As a person who issues invoices, I want to see what a conversion does before it happens and to take it back exactly, so that no price moves by accident.

Requirement: BL-147.

What exists: a draft of plain lines can be converted at the rate of the day (`Invoices::changeCurrency()`), with a notice on the draft and a question before. It has these gaps, named (a) to (e) in the backlog.

```gherkin
Scenario: There and back (a)
  Given a line over 10.00 BAM, converted to 5.11 EUR
  When the draft is converted back to BAM before anything else was changed
  Then the line is 10.00 BAM again, not 9.99, and no exchange rate is printed

Scenario: Changed in between (a)
  Given the price was changed to 6.00 EUR after the conversion
  When the draft is converted back
  Then this line is converted at the rate, the untouched ones get their old price, and the question says so before

Scenario: A license order (b)
  Given a draft of a license order
  Then its currency cannot be changed, and the page says that the order would no longer fit

Scenario: Only expenses (c)
  Given a free draft that holds only expenses, and a client with another currency
  Then the draft says that the client uses another currency and why this draft keeps its own

Scenario: An agreed price (d)
  Given a draft from a quote or from a recurring invoice
  Then the conversion is not offered as a suggestion; it stands in the menu, and the question says that the price was agreed

Scenario: See it before (e)
  When the question opens
  Then it shows the rate, its day and the total before and after

Scenario: By keyboard (e)
  When the conversion is done or left
  Then the focus is on the button of the currency
```

Decided while building: the first price stays known over a third currency and over saving, as long as the price of the line stays; it is forgotten when the tax is taken out of the prices. A draft remembers whether it came from a quote or from an order; drafts made before this release from a quote do not know it, those of license orders are filled in. The copy of a draft is a draft of its own.

Right: invoices.create. The API: `PUT api/v1/invoices/{invoice}/currency` exists. New: `POST api/v1/invoices/{invoice}/currency-preview` with the rate and the new totals, nothing is stored.

Finance review is needed. Accountant: which rate a correction or credit note in another currency takes, and which rate Bosnia and Herzegovina asks for. Until then a correction keeps the rate of the invoice it belongs to, as today. The story can be released without the answer.

Not in this story: converting drafts with time or a report (refused on purpose, their values are frozen).

## S-1831 Know which rate counts and why

Persona: Lena, who sets rates for clients and roles.

User story: As a person who manages rates, I want to see which rate wins and to be stopped at an obvious mistake, so that no hour is billed at the wrong price.

Requirement: BL-155.

What exists: rates by entry, work package, contract, project, client, person, role and company (`Rates::resolveOn()`), a sentence about their order on the form, and an overview of rates in force on the client and the contract (`RatesInForce`). The API lists job roles, roles in projects and surcharges, but not rate rules and not exchange rates (`RateApiController`).

```gherkin
Scenario: Cost follows the person (a)
  Given Emir is "Senior" for the company and works as "Consultant" in a project
  Then the value takes the rate of "Consultant" and the cost takes the rate of Emir as "Senior"
  And the page of rates says so in one sentence

Scenario: The whole order (b)
  Then the sentence about the order also names the rate set for one entry, which wins over all

Scenario: No rate (c)
  Given a contract with a rate and no work package on it, and a project without a rate
  Then the project says that its time has no rate yet

Scenario: List by the API (d)
  When a token asks for the rate rules
  Then it gets each with its id, level, kind, amount, currency and days, and cost rules only with rates.view_cost

Scenario: A value of 0 (e)
  When a value of 0 is entered as a sales rate
  Then it is refused, with the advice to mark the work as not billable
  And a cost rate of 0 is taken

Scenario: Far away days (e)
  Then a first or last day from 2100 on is refused, as for surcharges

Scenario: Nearly the same name (e)
  Given a role "Consultant"
  When "consultant" is added
  Then it is refused, and the existing one is named

Scenario: What was there before
  Then rules and roles of today stay as they are, also with 0, and approved time keeps its value
```

Decided while building: cost follows the person (a), as ADR-0004 says. The hint of (c) is shown only to who may set rates, and only while billable work is charged by the hour; a rate of a job role nobody has in the project does not count. The same name is compared without case and extra spaces; two that were alike before can still be renamed and retired. The rate of one entry must be above 0 as well.

Tests that are missing (f) are part of the story: a project made from a quote keeps the agreed price, a second client keeps its rate, and the hint about agreed prices.

New: `GET api/v1/rates/rules`, `GET` and `POST api/v1/rates/exchange` (rates:read and rates:write; rates.manage and rates.view_sales).

Finance review is needed. For (a) the proposal is to keep ADR-0004, section 12, which says that cost follows the person; finance confirms it or asks for a change of the ADR first.

Not in this story: other levels of rates; import of exchange rates (to be added to the backlog).

## S-1832 Keep an undone payment of an expense in the records

Persona: Amra, who marked the wrong expense as paid back.

User story: As a person who pays expenses back, I want an undone payment to stay visible as undone, so that the books show what happened.

Requirement: BL-125 (part).

What exists: undoing deletes the row of the payment (`Expenses::undoPayBack()`); only the audit log still knows it, and it can be read by few.

```gherkin
Scenario: Undo
  Given a person with the right expenses.approve for the whole company
  When they undo a payment with a reason
  Then the expense is open again, and its history shows the payment with day, reference, who undid it, when and why

Scenario: Pay again
  When the expense is paid back again
  Then both payments are in the history, and only the second counts

Scenario: Two at the same time
  When two people mark the same expense as paid
  Then one payment counts

Scenario: Lists and exports
  Then sums, the export and the bank count only payments that stand

Scenario: Matched at the bank
  Given a payment that came from a bank statement
  Then undoing it frees the line of the statement, as today
```

The API: `POST api/v1/expenses/paid-back/undo` exists; the list of approved expenses gets the history.

Finance review is needed.

Decided while building: the row moves to a table of its own (`undone_expense_payments`) with the id it had, so nothing that reads payments has to know the state. Payments undone before this release are only in the audit log. The person whose expense it is sees whether it is paid, not the mistakes before.

Not in this story: paying back in another currency than the approved one (accountant, stays in BL-125).

## S-1833 Trust the result of the period

Persona: Amra, who looks at the result every Monday.

User story: As an owner, I want each income and each cost to count once, so that I can rely on the number.

Requirement: BL-166.

What exists: income, costs and result of twelve months (`Dashboard::resultFor()`), fed by invoices, expenses and, in Business, received invoices. Two copies of one supplier invoice count once (`SameBill`). Amounts in other currencies are left out with a note, although an invoice in EUR of a seller in Bosnia and Herzegovina carries its total in BAM and the fixed rate, sealed at issue (`Invoices::localDetails()`; the total with tax only, so the amount before tax is worked out from the rate). A prepayment and the final invoice of a supplier both count, and so do an expense and the e-invoice of the same purchase.

```gherkin
Scenario: Entered twice
  Given an expense of 120.00 EUR and a received invoice with the same gross amount and currency, at most 10 days apart
  Then the page of the received invoice asks whether they are the same cost
  When a person with the right einvoice_inbound.assign says yes
  Then only the received invoice counts in the result and in the cost of the project
  And both documents stay as they are, and the answer can be taken back

Scenario: Not the same
  When they say no
  Then both count, and the question does not come back

Scenario: Nothing by itself
  Then no cost is left out before a person has said so

Scenario: Income in another currency
  Given a company in BAM and an invoice over 1,000.00 EUR net with the rate 1.95583 sealed at issue
  Then 1,955.83 BAM count, and the page says that converted amounts are in it
  And an invoice without a sealed rate is left out and named in the note, as today

Scenario: A prepayment to a supplier
  Given a final invoice that names an amount paid before
  Then the page warns of it, as today, and both invoices count until the accountant has answered
```

New: `PUT api/v1/incoming-invoices/{invoice}/same-cost` in the API of received invoices (einvoice_inbound:write). The part about received invoices is Business; income in another currency is Community.

Finance review is needed. The story can be released without the accountant, since the open part is put aside.

Decided while building: the cost of a project never held expenses (`Figures` counts time and received invoices), so nothing changes there. The question shows the expense of a colleague, so it also needs the right expenses.approve for the whole company, and a token the scope expenses:read. One invoice stands for one expense and one expense for one invoice. Rejecting the invoice takes a yes back; an expense whose amount changed after the answer counts again. The rate on the document is the one fixed by law, so it is not read from each document, only whether it is there.

Not in this story: taking a prepayment to a supplier off its final invoice in the result. Put aside with the reason: the accountant has not said whether the result subtracts it, nor which day decides the month of a cost (both asked in `open-tax-questions.md`, invoices of suppliers), and the figure has no tax rule that could hold it back. It stays in BL-166. Also not: a profit and loss statement for the authorities; the tax on a receipt in EUR of a seller in the USA (BL-186, waits for the accountant).

## S-1834 Read the history of a client

Persona: Lena, before she calls a client.

User story: As a project lead, I want everything that happened with a client in one list, so that I am prepared in a minute.

Requirement: PRD-CRM-05 (part; tickets come with the service desk in 0.30).

What exists: the page of a client shows its data, contacts, places, certificates and rates (`Company.vue`), and nothing of what was done. Quotes, projects, invoices and reports each have a list of their own. Contracts by which every module gives its part exist in other places (`ContactRecords`, `ClientRates`).

```gherkin
Scenario: One list
  Given a person with the right crm.view
  When they open the history of "Muster GmbH"
  Then quotes sent and answered, projects started and ended, reports approved, invoices issued, sent, paid and cancelled, and reminders stand in one list, the newest first, each with a link

Scenario: Only what the person may see
  Given a person without the right invoices.view
  Then no invoice, no reminder and no amount is in the list, and nothing says that something is missing

Scenario: One project only
  Given a person who may open one of two projects
  Then only that project and its reports are in the list

Scenario: Filter
  When they choose "Invoices" and a year
  Then the list holds only these, and the address of the page can be kept

Scenario: Long history
  Given 5,000 events
  Then the page shows 50 at once and is as fast as other lists

Scenario: A module is off
  Then its events are not in the list
```

New: `GET api/v1/crm/companies/{company}/history` (crm:read), with the rights of each module.

Security review is needed: one page over several modules.

Decided while building: each module answers for its own tables through the contract `ClientEvents` (tag `crm.client_events`) and by its own rights; a token also needs the scope of the module. When a project was closed was not kept, so `projects.closed_at` is new; for one closed before, its planned end stands when it is over. A report on a person is for the inside and not in the list. A reminder needs the rights to reminders and to invoices, as it names an invoice and its amount.

Not in this story: notes, calls and mails typed by hand (to be added to the backlog); tickets (0.30).

## S-1835 Attach files to a quote

Persona: Amra, who sends a quote with a drawing and her terms.

User story: As a person who writes quotes, I want to add files to a quote, so that the client has everything in one place and I know what was offered.

Requirement: PRD-QUO-01, BL-079 (part).

What exists: a quote goes out as a PDF with a link to accept it (`SendQuote`, `QuotePage`). An invoice mail can take one extra file (`InvoiceDelivery`), a quote mail none. Files are stored and scanned by `FileStore`.

```gherkin
Scenario: Add
  Given a draft quote and a person with the right quotes.create
  When they add a PDF and a picture
  Then both are listed with name and size, and the order can be changed

Scenario: Send
  When the quote is sent
  Then the mail holds the files, and the page for the client offers them for download
  And the files are sealed with this version of the quote

Scenario: Named on the quote
  Then the PDF of the quote lists the names of the files

Scenario: After sending
  Then no file can be added, changed or removed; a new version takes the files along and can change them

Scenario: Too large for a mail
  Given files of more than 10 MB together
  Then the mail holds the link and says that the files are there

Scenario: Not every file
  Then only the kinds the company allows are taken, at most 10 files
  And a file the virus scan found infected is neither mailed nor offered

Scenario: The link has ended
  Then the files cannot be opened by it any more
```

New: `GET`, `POST` and `DELETE api/v1/quotes/{quote}/attachments` (quotes:read and quotes:write).

Security review is needed: files from inside go to somebody without an account.

Decided while building: one file takes up to 25 MB, as on a task. Names, sizes and hashes are part of the sealed content; the link opens a file by its number on that version, never by an id. Later versions point to the same stored file, which goes only when no version holds it. A draft with a file the scan locked cannot be sent. A copy of a quote takes no files along, as it can be for another customer.

Not in this story: files on invoices beyond the one of today; files the client uploads; sections in a quote (stays in BL-079).

## S-1836 Round time by company, client or contract

Persona: Lena, whose company rounds up to 15 minutes, except for one client.

User story: As an administrator, I want to set rounding once and change it only where it differs, so that no contract is forgotten.

Requirement: PRD-TIME-08.

What exists: rounding and a minimum on a contract only (`Contract`, `Rounding`); time without a contract is not rounded. The rule is frozen at the first approval of a person, package, role and day.

```gherkin
Scenario: The nearest rule counts
  Given 15 minutes for the company, 30 for the client "Muster GmbH" and 6 for the contract "C-2026-004"
  When 35 minutes are approved
  Then 45 minutes are billed for another client, 60 for "Muster GmbH" and 36 on the contract

Scenario: Time without a contract
  Then the rule of the client counts, else that of the company

Scenario: As the client
  When a person makes a new contract
  Then it says "as the client" with the value that counts, and another one can be chosen

Scenario: Rounding and minimum
  Then each can be set by itself at each level

Scenario: Contracts from before
  Then they keep their own rule, also "none", and nothing that is billed changes with the update

Scenario: Changed later
  When the rule of the company changes
  Then approved time stays, also when more is approved later for the same person, package, role and day

Scenario: Seen before
  Then the page of approvals shows the billed time by the rule that counts
```

Rights: core.settings.manage for the company, projects.contracts.manage for the whole company for a client. New: `GET` and `PUT api/v1/projects/rounding` (projects:read; core:admin for the company, projects:write for a client).

Finance review is needed.

Not in this story: rounding down or to the nearest (to be added to the backlog; the requirement gives rounding up as its example); rounding for each work package.

## S-1837 Send all reports of a period by e-mail

Persona: Lena, who sends 25 reports on the first of the month.

User story: As a project lead, I want to send all approved reports of a month at once, so that I do not write 25 mails.

Requirement: PRD-REP-07, BL-082 (part).

What exists: all reports of a period are made and downloaded together (`ReportBatch`). A status report goes to contacts of the client by mail (`StatusReports`), a sign-off request in Business as well. A service report is not mailed by itself.

```gherkin
Scenario: See who gets what
  Given a person with the right service_reports.send
  When they choose June and "Send"
  Then a list shows each approved report with its client and the contacts that would get it, and nothing is sent yet

Scenario: One mail for each client
  Given three reports for "Muster GmbH"
  Then one mail holds all three as PDF, in the language of the documents of the client
  And another client never gets a report that is not its own

Scenario: Left out
  Then reports that are not approved, outdated, for the inside only or without a contact are listed with the reason

Scenario: Amounts
  Given a report with amounts
  Then the list says so for each report, and a person without service_reports.view_amounts cannot send it

Scenario: Sent already
  Then a report shows when and to whom it went, and it is not chosen again by itself

Scenario: Something fails
  When one mail cannot be sent
  Then the others go out, and this one can be tried again

Scenario: The rule for sharing
  Then only addresses the company allows get a mail
```

New: the right service_reports.send for each project, `POST api/v1/service-reports/send` and `GET api/v1/service-reports/deliveries` (service_reports:write and service_reports:read).

Security review is needed: many documents leave the company with one click.

Not in this story: sending by itself at the end of a month (PRD-REP-08 has the draft; a person sends).

## S-1838 Check an e-invoice by the official rules

Persona: Emir, who runs the server for a company with public clients.

User story: As an operator, I want to connect the official checking service, so that an invoice is refused here and not by the client.

Requirement: PRD-INV-12.

What exists: ADR-0008 decides three steps: schema, own rules in PHP, official rules by a separate service. The third is not built. The official rules need software that plain hosting does not have; the build of the program checks samples with them.

```gherkin
Scenario: Connect
  Given the operator has set the address of the service in the settings of the server
  When an e-invoice is about to be issued
  Then the official rules are asked as well, and each error is shown in words, in the way of S-1824

Scenario: Not connected
  Then everything works as before, and the page says which checks were made and which was not

Scenario: The service does not answer
  Given no answer within 10 seconds
  Then a person may issue the invoice after the own checks, and the invoice says inside the company that the official check is missing

Scenario: Hints are not errors
  Then "Check now" shows the hints of the service, and they stop nothing

Scenario: Only where the operator said
  Then the invoice goes to no other address, and the system check says whether the service answers
```

Off unless the operator sets it. New: `POST api/v1/invoices/{invoice}/check` (invoices:read, invoices.create), which returns the steps made and their results.

Finance review is needed. Security review is needed: an address inside the network is called.

Not in this story: a service run by somebody else on the internet (refused in ADR-0008); the check of received invoices.

## S-1839 Choose that a service is exempt from tax

Persona: Lena, whose company gives training that is exempt in Germany.

User story: As a person who issues invoices, I want to choose "exempt" with its reason, so that the invoice says why there is no tax.

Requirement: PRD-INV-06.

What exists: the rules for Germany decide "exempt" (`TaxCase::Exempt`), with category, rule and a general sentence, but no screen or endpoint offers the class (`TaxEngine::rateClasses()`). A registered seller in Bosnia and Herzegovina is refused with every class but standard. In the USA exempt goods and clients with a certificate work.

```gherkin
Scenario: Switched on
  Given the rules allow it for Germany in a test
  And a person with the right invoices.create
  When they choose "exempt" for a line
  Then they must choose a reason from the list for the country, and the line has no tax

Scenario: On the document
  Then the invoice prints the sentence of the reason in its language, and the e-invoice has the category and the reason

Scenario: Mixed
  Given one line of 1,000.00 EUR with 19 percent and one of 500.00 EUR that is exempt
  Then the total before tax is 1,500.00, the tax 190.00, and both groups are shown by themselves

Scenario: Without a reason
  Then the invoice cannot be issued

Scenario: A business abroad
  Then the place of the service is decided first, and the page says which rule counted

Scenario: Everywhere a class can be chosen
  Then quotes, the catalogue, recurring invoices and the categories of S-1829 offer it the same way

Scenario: Switched off
  Given no answer of the accountant
  Then no list offers "exempt", the API answers 422 with the reason, and the documents of today do not change
```

No new endpoint: `rate_class` and `exempt_reason` in the lines of invoices, quotes, recurring invoices and the catalogue.

Finance review is needed. Accountant and, for Germany, a tax adviser: needed before release for each country. To ask: which reasons a service company needs, the sentence for each, and what happens to the tax on purchases. These questions are not in `open-tax-questions.md` yet and are to be added there.

Not in this story: a share of tax on purchases that cannot be taken back; certificates of an authority for a training.

## S-1840 Choose columns, groups and order of a report

Persona: Lena, whose client wants to see the work grouped by package and without names.

User story: As a project lead, I want to choose what stands in a report, so that the client gets what was agreed.

Requirement: PRD-REP-04.

What exists: fixed columns, order by date, sums for package, person, role and category, with or without amounts (`Reports`, `ReportSheet`, `ReportDoc`). Amounts can be switched off. The language is that of the client.

```gherkin
Scenario: Choose
  Given a person with the right service_reports.generate
  When they group by work package, order by date and leave out the person
  Then the preview shows it, and all four files hold the same

Scenario: Nothing is lost
  Then the sums are the same as without the choice, to the minute and to the cent
  And date, hours and the text cannot be left out

Scenario: Names left out
  Then no name of a person is in any of the files or in the figures behind them

Scenario: Kept for the client
  When they keep the choice for "Muster GmbH"
  Then the next report for this client starts with it, and one click still makes it

Scenario: Another language
  When they choose a language the program has for documents
  Then this report is in it

Scenario: Approved
  Then an approved report keeps its look, and a new version starts with the same choice

Scenario: The spreadsheet
  Then its sums are still formulas, also in groups
```

The API: `look` in `POST api/v1/service-reports`. New: `GET` and `PUT api/v1/service-reports/looks/{company}` (service_reports:read and service_reports:write).

Finance review is needed: a report is the ground of an invoice.

Not in this story: free columns with own fields; an own DOCX template (S-1850).

## S-1841 Plan hours of a role in a contract

Persona: Lena, whose contract holds 40 hours of a senior lead each month.

User story: As a project lead, I want to see how many hours of a role are left this month, so that I plan the right people.

Requirement: PRD-PROJ-03.

What exists: a budget of hours for a whole contract (`Budgets`), roles in a project (`ProjectRoles`), the role on each entry of time. No quota for a role.

```gherkin
Scenario: Set
  Given a person with the rights projects.contracts.manage and projects.budget.view
  When they enter 40 hours of "Senior Project Lead" for each month
  Then the contract shows used and left hours of this month

Scenario: What counts
  Then approved working time in this role on this contract counts, before rounding, as for the budget of hours
  And time without a role counts for the main role of the person in the project

Scenario: Month, quarter or the whole term
  Then each quota says which of the three it is for, and hours left are not carried over

Scenario: The contract starts in the middle of a month
  Then the first month has the full quota, and the page says so

Scenario: Warning
  When 36 hours are used and 90 percent is one of the warnings
  Then the same people are told as for a budget, once for each period

Scenario: Entering time
  Given 38.5 hours are used
  When somebody enters 3 hours in this role
  Then the time is taken; nobody is stopped
```

New: `GET` and `PUT api/v1/projects/{project}/contracts/{contract}/quotas` (projects:read and projects:write).

Finance review is needed. Decided before (ADR-0010, point 3): a quota is for planning inside the company and not a promise to the client; it stands on no document.

Not in this story: prepaid hours sold to a client.

## S-1842 Enter time on tasks in the week

Persona: Emir, who works on tasks and fills in his week on Friday.

User story: As a team member, I want my tasks as rows in the week, so that time lands on the task without opening each one.

Requirement: PRD-TIME-02.

What exists: the week has a row for each work package and role (`Week.vue`). Time on a task is entered on the task and goes into the week as part of the row of its package (`IssueTimes`); its text starts with the key of the task.

```gherkin
Scenario: Open a package
  Given time of Emir on two tasks of one package this week
  When he opens the row of the package
  Then both tasks stand below it with their time for each day, and "without a task" as the last row

Scenario: Enter on a task
  When he enters 1.5 hours for a task on Tuesday
  Then the task has 1.5 hours, and the row of the package grows by the same

Scenario: Add a task
  Then he can add a task that is given to him, or one he finds by key or words, if he may book on its package

Scenario: Change and undo
  When he changes 1.5 to 1 hour
  Then the time on the task changes too, and "Undo" brings both back

Scenario: Minutes add up
  Then the row of a package is always the sum of its tasks and the time without a task
  And rounding and minimum are taken once for person, package, role and day, as today

Scenario: Handed in
  Then rows of tasks are closed with their package

Scenario: As fast as today
  Then the week without tasks looks and works as before, and booking takes no step more
```

The API: `issue_id` in `PUT api/v1/timesheets/entries`, for a person who may see the task.

Finance review is needed: time logic, tests first.

Not in this story: tickets of the service desk (0.30); tasks as rows in the day view.

## S-1843 See who is there: by project and by year

Persona: Lena, who plans a weekend at the client.

User story: As a project lead, I want to see the absences of my project and how many people are there each day, so that I find a good week.

Requirement: PRD-ABS-02 (part; the department is S-1855).

What exists: the own absences, the calendar of the team for one month or three (`TeamCalendar::month()`, `Team.vue`), up to 200 people. No choice of a project, no year, no overview of how many are there.

```gherkin
Scenario: One project
  Given a person who may open the project "Website"
  When they choose it
  Then only its members are in the calendar

Scenario: How many are there
  Then a row above the names says for each day how many of the people shown work that day, as a number and as a shade
  And half days count half, and weekends and holidays count for nobody who is off

Scenario: The year
  When they choose the year
  Then each person has one row with twelve months, and each month opens with a click

Scenario: Reasons stay private
  Then a person without absences.view_reasons sees "absent" and no sort of absence, in the numbers as well

Scenario: Not without the number
  Then the shade is never the only sign, and a screen reader says the number

Scenario: Large
  Given 200 people and a year
  Then the page opens as fast as other lists
```

Right: absences.request for the page as today, absences.view_team for others. The API: `project_id` and `view=year` in `GET api/v1/absences/team`, with the numbers for each day.

Finance review is needed: working days, half days and holidays of each person.

Not in this story: capacity and planning in hours (0.31, PRD-ABS-07); a calendar feed (0.33).

## S-1844 Let a deputy approve time and expenses

Persona: Amra, on vacation for two weeks while the month is closed.

User story: As an approver, I want my deputy to approve time and expenses while I am away, so that invoices go out.

Requirement: PRD-ABS-03 (part), PRD-ABS-05 (part; tickets and queues stay in 0.30).

What exists: a deputy stands on an absence and may decide on requests for absence while it runs (`Approvers`). A person can have one chosen approver for absences (`ChosenApprover`), and a second step can be switched on. Time and expenses are approved by whoever holds the right.

```gherkin
Scenario: The deputy approves
  Given Amra's approved absence from 3 to 14 August with Emir as her deputy
  When he opens the approvals on 5 August
  Then he can approve time and expenses that Amra could approve, and the page says for whom he acts

Scenario: Only then
  Then he cannot before 3 August or after 14 August, or when the absence is cancelled

Scenario: Never the own
  Then Emir cannot approve his own time or expenses as a deputy

Scenario: No more than Amra
  Then he sees and approves only what Amra may, and gets no other right

Scenario: Kept
  Then each approval says who did it and for whom, on the page and in the audit log

Scenario: Who approves absences
  Given a person with the right absences.manage
  When they choose "the project lead" in place of a name for Emir
  Then the leads of his projects can approve his requests, and one of them is enough

Scenario: No project
  Given a person without a project
  Then the requests go to whoever holds the right, as today

Scenario: Switch off
  Then a company can keep deputies to absences only, as it is today; this is what an update finds
```

The API: the answers of `GET api/v1/timesheets/approvals` (S-1825) and `GET api/v1/expenses/approvals` name for whom a person acts; the approver in `PUT api/v1/absences/people/{person}`.

Finance review is needed: rates are frozen at the approval. Security review is needed: a right is lent.

Not in this story: approvals by the workflow engine (waits for the owner, see the end); deputies for service reports, invoices and tickets.

## S-1845 Mail invoices safely and clear old extra files

Persona: Amra, whose colleague mistyped an address.

User story: As an owner, I want a second look when an invoice goes to an unknown address, and old extra files to be deleted, so that nothing lies around or goes to a stranger.

Requirement: BL-089.

What exists: an invoice goes to contacts or to typed addresses, checked by the rule for sharing (`ExternalSharing`), with one extra file (`InvoiceController::send()`). Mails, their text and the extra file are kept without end. Issuing asks for a fresh password, mailing does not.

```gherkin
Scenario: An unknown address
  Given an address that is no contact of the client and never got an invoice of it
  When a person with the right invoices.finalize sends the invoice
  Then the page names the address and asks for the password if it was not entered in the last minutes

Scenario: A known address
  Then nothing more is asked than today

Scenario: By the API
  Then an unknown address is refused with 422 unless `confirmed_recipients` names it

Scenario: Clear
  Given the company in Germany keeps extra files for 72 months
  When 72 months have passed since the end of the year of the mail
  Then the extra file and the text of the mail are deleted, and the audit log says how many
  And that the invoice was sent, when, to whom and with which result stays as long as the invoice

Scenario: Invoices stay
  Then invoices, their XML and handover records are never touched

Scenario: Off until chosen
  Then an update deletes nothing; the time is a setting of the company, from what the law asks for business letters (Germany 72 months, elsewhere as long as an invoice) to the years an invoice is kept
```

Rights: invoices.finalize to send, core.settings.manage for the time. New: `GET` and `PUT api/v1/invoices/retention` (invoices:read, core:admin).

Security review is needed. Finance confirms that a mail is not part of the invoice; the extra file could be a timesheet that belongs to it, so the page says that it is deleted here only.

Not in this story: the same for quotes and reminders (to be added to the backlog).

## S-1846 Carry leave over with open requests in view

Persona: Lena, who carries leave over in January while requests for December are open.

User story: As a person who manages leave, I want to see open requests before I carry leave over, so that nobody loses days.

Requirement: BL-125 (part).

What exists: the carry-over takes what is left of the year. Open requests count as taken (`Absences::balances()`), so a request that is refused later leaves days behind.

```gherkin
Scenario: See them
  Given Emir has 5 days left and an open request for 2 of them in December
  When a person with the right absences.manage opens the carry-over
  Then the page says that Emir has 2 days in an open request, with a link

Scenario: Carry over anyway
  When they carry over
  Then 3 days go over, and the 2 are named as waiting

Scenario: The request is refused later
  Then the page offers to carry over the 2 days as well, within the limit of the company, and does it only when a person says so

Scenario: The request is approved later
  Then nothing changes

Scenario: Done twice
  Then a second carry-over adds nothing that went over already
```

The API: `POST api/v1/absences/carry-over` exists; its answer names the open requests. New: `GET api/v1/absences/carry-over` with the preview (absences:read).

Finance review is needed.

Not in this story: leave that ends by law after a warning (to be added to the backlog).

## S-1847 Book time from the command palette

Persona: Emir, who wants to note 30 minutes without leaving the page.

User story: As a team member, I want to type my time into the palette, so that I book it in seconds.

Requirement: PRD-TIME-03.

What exists: the palette action "Book time on project" opens the week. Day, week, month and timer exist.

```gherkin
Scenario: Type
  Given Emir holds the right timesheets.book
  When he types "0:30 website offline page" in the palette
  Then packages he may book on that fit "website" are offered, with "30 minutes, today"
  When he chooses one
  Then the time is booked with the text "offline page", and the page he is on stays

Scenario: Another day
  When he types "yesterday 1.5"
  Then the day is yesterday in his time zone

Scenario: Something is missing
  Given the package needs a text, or he has two roles in the project
  Then only that is asked for

Scenario: Undo
  Then a message says what was booked, with "Undo"

Scenario: Not possible
  Given a closed month
  Then the reason is shown and nothing is booked
```

No new endpoint: `PUT api/v1/timesheets/entries`, as every page of time.

Finance review is needed: time, and adding to what is there instead of replacing it.

Not in this story: free sentences read by AI (an optional part of the command window).

## S-1848 See which time was changed late

Persona: Lena, who compares her status report with the hours of today.

User story: As a project lead, I want to see time that was changed after the period ended, so that I can explain a difference.

Requirement: BL-125 (part).

What exists: a draft of a status report says how many entries were first made after the end of the period (`LateBookings`). Time added later to an entry of the period is not seen, since an entry keeps only its first day.

```gherkin
Scenario: Added later
  Given 4 hours of 28 June, entered on 28 June
  When the entry is changed to 6 hours on 3 July
  Then the draft for June says that 2 hours came late

Scenario: Less than before
  When it is changed to 3 hours
  Then the draft says that 1 hour was taken away late

Scenario: Moved
  When time moves to another package or role
  Then it is late out of the one and late into the other

Scenario: Entries from before the update
  Then they count by their first day, as today, and the page says from which day changes are known

Scenario: Approved reports
  Then their content does not change
```

Right: projects.reports.manage, as today. The API: the figures of a draft exist and get minutes added and taken away late.

Finance review is needed: time logic and the end of a day in the time zone of the company.

Not in this story: who changed it (stands in the audit log); late changes on service reports, which are marked as outdated already.

## S-1849 Read an adjusted costing sheet back

Persona: Amra, who works on her prices in a spreadsheet.

User story: As a person who writes quotes, I want to read my changed prices back, so that I do not type them twice.

Requirement: PRD-QUO-04, BL-079 (part).

What exists: the sheet with formulas is written (`CostingSheet`), columns A to M. It holds no key of the quote or its version, and nothing reads it. A reader for spreadsheets exists since S-1795 (`app/Support/TableFile.php`).

```gherkin
Scenario: Read back
  Given a draft quote, its sheet with changed prices, and a person with the rights quotes.create and rates.view_cost
  When they choose the file
  Then each line that differs is shown with old and new quantity, cost, price and discount, and the new total
  And nothing is changed before they say so

Scenario: Another quote or an older version
  Then the file is refused with the reason

Scenario: Lines were added or removed in the file
  Then the page names them and takes only the lines it knows

Scenario: The quote changed meanwhile
  Then the lines changed in both are named, and a person decides for each

Scenario: A formula
  Then the program works out every sum by itself and never takes a sum from the file

Scenario: Sent
  Given the quote was sent
  Then the sheet can be read into a new version only

Scenario: Not a sheet of ours
  Then the page says what is missing
```

New: `POST api/v1/quotes/{quote}/costing` (quotes:write and rates:read), with a trial run that changes nothing.

Finance review is needed. Security review is needed: a file from outside is read.

Not in this story: new lines from the sheet; sheets without our key.

## S-1850 Use an own DOCX template for reports

Persona: Lena, whose largest client wants its own form.

User story: As an administrator, I want to upload our DOCX template, so that the report looks as the client asks for.

Requirement: PRD-REP-05, PRD-REP-06.

What exists: the look of reports is chosen on a page: colours, font, logo, header and footer (S-1704). The DOCX file is made by the program (`ReportDoc`), the PDF from one page of the program. No upload.

```gherkin
Scenario: Start from ours
  Given a person with the right core.settings.manage
  Then they can download a template that works and a list of the placeholders in their language

Scenario: Upload
  When they upload a template
  Then the page shows a sample with invented data, and names each placeholder it does not know

Scenario: Which template
  Then a template counts for the company, a client or a language, and the nearest one is taken

Scenario: The DOCX file
  When a report for that client is made
  Then its DOCX file comes from the template, with rows, groups and sums from the program

Scenario: The PDF
  Given a server that cannot turn DOCX into PDF
  Then the PDF keeps the look of the program, and the page says so before the template is chosen

Scenario: Approved
  Then an approved report keeps its files when the template changes or goes

Scenario: Right to left
  Then a template in Arabic is filled from right to left

Scenario: A bad file
  Then a file with macros, links to files elsewhere or a size above the limit is refused
```

Built (0.29): a template without number, customer, project, period, rows or sums, or with a placeholder nobody knows, is refused with the names, not only shown. The sample is a DOCX file to download, so that people see it in their own word processor. The logo is part of the template; there is no placeholder for it. The contract, person or work package of the report comes with the rows, and what is left out with the sums, so no template can drop them. A report on a person takes no template.

New: `GET`, `POST` and `DELETE api/v1/service-reports/templates` and `GET api/v1/service-reports/templates/{template}/sample` (service_reports:read, core:admin to change).

Finance review is needed: the content must be the same in every file. Security review is needed: a file from outside is opened and filled.

Not in this story: templates for quotes and invoices (the look is chosen, the content is fixed by law); a PDF from the template (possible with the PDF service of 0.28).

## S-1851 Drag work packages in the breakdown

Persona: Lena, who orders 30 packages.

User story: As a project lead, I want to drag a package to its place, so that I order the plan as fast as I think.

Requirement: PRD-PROJ-05.

What exists: buttons up, down, in and out for each package (`Project.vue`); cards can be dragged on the board only, which changes the status (`PackageBoard.vue`). Moving has an address on the web and none in the API.

```gherkin
Scenario: Drag
  Given a person with the right projects.wbs.manage
  When they drag 1.3 before 1.1, or onto 2
  Then it stands there with all packages below it, and the numbers follow

Scenario: See where
  Then a line shows the place, and a frame shows that it goes below another one

Scenario: Not into itself
  Then a package cannot go below one of its own

Scenario: On a tablet
  Then it works with a finger, and the page can still be scrolled

Scenario: By keyboard
  Then the buttons stay, and each move is read out

Scenario: Undo
  Then the last move can be undone

Scenario: Two people
  Given somebody else moved it meanwhile
  Then the page shows the order of now and moves nothing
```

New: `POST api/v1/projects/{project}/work-packages/{package}/move` (projects:write).

Not in this story: moving a package to another project.

## S-1852 Save views of expenses, absences and reports

Persona: Amra, who looks at "waiting expenses of June" every week.

User story: As a person, I want to keep a list with its filters under a name, so that I open it with one click.

Requirement: BL-191.

What exists: saved views with sharing and a tile for tasks, boards, invoices, quotes and the portfolio (`ListSource`, `SavedViews`). The list of service reports has no filters (`Reports.vue`), the calendar of absences only month or three months (`Team.vue`).

```gherkin
Scenario: Expenses
  Given a person who may open the list
  When they filter by state, person, project and month and save it
  Then it opens the same way, and can be shared and put on the dashboard with its number

Scenario: Reports
  Then the list of reports has filters for client, project, state and period, and can be saved the same way

Scenario: Absences
  Then the calendar can be saved with project and view (S-1843)

Scenario: Shared
  Then others see in it only what they may see by themselves, and a sort of absence they may not see is not named

Scenario: A period that moves
  Then "last month" can be saved, and stays last month next month
```

No new endpoint: saved views have one for all lists; the lists take the filters as parameters.

Not in this story: other lists such as delivery notes or received invoices.

## S-1853 Give a client a document design of its own

Persona: Amra, who works under two names.

User story: As an owner, I want invoices to some clients in another look, so that they match the name they know.

Requirement: BL-067 (rest).

What exists: one look for the company, with an own one for quotes and for service reports, versions and a sample (`InvoiceDesign`, `DocumentLook.vue`).

```gherkin
Scenario: A second look
  Given a person with the right core.settings.manage
  When they save a look under the name "Studio"
  Then it can be chosen for a client, and on a draft of an invoice or a quote

Scenario: The nearest counts
  Then the look of the draft counts, else that of the client, else that of the company

Scenario: Only the look
  Then name, address, tax data and the order of what the law asks for are the same in every look

Scenario: Issued
  Then an issued invoice keeps its look when the look changes or is deleted

Scenario: In use
  When a look that clients use is deleted
  Then the page says how many, and they take the look of the company
```

The API: `looks` in `GET api/v1/invoices/design`; adding, changing and deleting one has its own address below it (core:admin), and so has choosing one for a customer, an invoice and a quote. That needs `invoices.create` or `quotes.create`, the right to write the document, not that of the customer data.

Built: a look chosen for a quote is not taken over by its invoice; the look of the customer counts there.

Not in this story: another logo, seller or bank account for a client (that is another company in the program); own HTML.

## S-1854 Take leave by the hour

Persona: Emir, who goes to the dentist for two hours.

User story: As an employee, I want to take two hours off, so that I do not lose half a day.

Requirement: PRD-ABS-04.

What exists: whole and half days, stored as half days (`Absences`), entitlement, carry-over and monthly growth in half days. Working time of each person is known (`WorkingTimes`).

```gherkin
Scenario: Two hours
  Given Emir works 8 hours a day, and the company allows leave by the hour
  When he takes from 9:00 to 11:00 on Tuesday
  Then his balance goes down by 2 hours, and the page shows it as days and hours

Scenario: The own day counts
  Given Lena works 6 hours a day
  Then a day of leave is 6 hours for her

Scenario: Working time changes
  When Emir goes from 8 to 4 hours in the middle of the year
  Then the page shows how his balance is counted before it is changed

Scenario: Balances from before
  Then every balance is the same after the update, and half days stay possible

Scenario: Never too much
  Then more hours than the day has, or two absences at the same time, are refused

Scenario: Time and target hours
  Then the target of the day goes down by the hours, and overtime is counted by it

Scenario: Off until chosen
  Then companies that do nothing see days and half days only
```

The API: `from_time` and `to_time` in `POST api/v1/absences`, balances with minutes.

Finance review is needed: a change of the unit of all balances, tests first for a change of working time, a leap year and the change of the clock. In some countries leave by law is taken by the day; the page says so, and the company decides.

Not in this story: sick leave by the hour; pay.

## S-1855 Look at a department

Persona: Amra, with 40 people in four departments.

User story: As an owner, I want to put people into departments, so that I see absences and overtime of one of them.

Requirement: PRD-ABS-02 (rest).

What exists: nothing. No department or team is in the code; people belong to projects and have roles. `data-model.md` names groups of users.

```gherkin
Scenario: Set up
  Given a person with the right core.users.manage
  When they add "Design" with a lead and six people
  Then each person is in one department at most

Scenario: Look at it
  Then the calendar of absences, the target hours and the list of users can be shown for one department

Scenario: What the lead sees
  Then being a lead gives no right by itself; rights come from roles as before

Scenario: Somebody leaves
  When the department is deleted
  Then its people stay without one, and nothing else changes
```

New: `GET`, `POST`, `PUT` and `DELETE api/v1/departments` (core:people).

Security review is needed: a new way to group people.

Not in this story: departments below departments; rights for a department; figures of use for each department (0.31).

## S-1856 Use the holidays of a town

Persona: Lena, whose colleague works in Augsburg.

User story: As an administrator, I want to give a person the holidays of their town, so that leave and surcharges are right.

Requirement: BL-116.

What exists: holidays for two parts of Bosnia and Herzegovina, all states of Germany and some of the USA (`Holidays::REGIONS`); a region for each person (`UserRegion`). Days that only some towns have can be entered as days of the company, which gives no surcharge for holidays.

```gherkin
Scenario: Augsburg
  Given Emir has the region "Bavaria, Augsburg"
  Then 8 August is a holiday for him and not for his colleague in "Bavaria"
  And work on it takes the surcharge for holidays

Scenario: Catholic places
  Then for Bavaria, Saxony and Thuringia the day that only some places have can be chosen for a person

Scenario: Until now
  Then "Bavaria" keeps the days it has today, and nobody's balance changes with the update

Scenario: Changed in the year
  When the region of a person changes from 1 July on
  Then days before stay as they were, and approved time keeps its surcharge

Scenario: A day of the company
  Then days of the company stay, and never count twice with a holiday
```

The API: the regions in `GET api/v1/absences/usual`, the region in `PUT api/v1/absences/people/{person}`.

Finance review is needed: surcharges and target hours. The days are checked against the law of each state before they are built.

Not in this story: a list of all towns; a person chooses what counts for them.

## S-1857 Copy an invoice to the cent

Persona: Amra, who corrects an invoice from time.

User story: As a person who issues invoices, I want a copy to have the same total, so that nobody asks about a cent.

Requirement: BL-115. The backlog says "only if users ask". It stays last until somebody does.

What exists: a copy takes hours with four decimals and can differ by a cent: 2 minutes at 80.00 are 2.67, on the copy 2.66. The draft warns (`copy_rounded`).

```gherkin
Scenario: Untouched lines
  Given an invoice with 2 minutes at 80.00
  When it is copied or corrected
  Then the line on the draft is 2.67 as well, and there is no warning

Scenario: Changed
  When a person changes quantity or price
  Then the line is counted anew by what they entered

Scenario: The e-invoice
  Then quantity times price and the sum of the line fit within what the format allows

Scenario: The time is not billed twice
  Then a copy holds no time of its own, as today
```

No new endpoint: `POST api/v1/invoices/{invoice}/copy` and `/correct`.

Finance review is needed.

Not in this story: the cent between a service report and its invoice (S-1725, waits for the owner).

## S-1858 Invoice from another country of the EU

Persona: Ana, with a small company in Croatia.

User story: As an owner in another country of the EU, I want the program to decide my tax, so that I can use it at all.

Requirement: PRD-INV-08.

What exists: the rules know sellers in Germany, Bosnia and Herzegovina and the USA; every other seller is refused with "seller_country" (`TaxEngine`). ADR-0004, rows 15 and 16, describes the rule for the rest of the EU. How long documents are kept is 10 years for every other country (`Retention`).

```gherkin
Scenario: Switched on, at home
  Given Croatia is allowed in the rules in a test
  When a seller there invoices 1,000.00 EUR of consulting to a client in Croatia
  Then the rate of the country on the day of the service counts, and the document names the rule

Scenario: Switched on, a business in another country of the EU
  Then the invoice has no tax, both VAT numbers and the sentence about the recipient, and without the number of the client it cannot be issued

Scenario: Switched on, outside the EU, and private persons
  Then a business outside the EU is billed without tax with its sentence, and a private person in the EU with the tax of the seller

Scenario: A small business
  Then the scheme of the country is offered only when its rule and its sentence are there

Scenario: A rate changes
  Then rates have a first day, and an old one is never changed

Scenario: One country at a time
  Then a country is allowed only when rates, sentences, what an invoice must hold and the years to keep it were checked by somebody from there

Scenario: Switched off
  Given a country that is not allowed
  Then the setup says before the first invoice that this country is not supported yet, and an invoice cannot be issued, as today
```

No new endpoint: country and VAT status are part of the basics of the company (S-1787). New: `GET api/v1/invoices/countries` with what is supported (invoices:read).

Finance review is needed. Accountant: one adviser for each country, before that country is released. Several countries ask for their own way of sending or reporting invoices; such a country stays off until that exists. Proposal: Croatia, Slovenia and Austria first, by nearness; the owner decides.

Put last on purpose: it helps nobody before the first country is confirmed.

Not in this story: tax of the country of a private client (one stop shop); reports to the authorities.

## S-1859 Read telephone numbers in the usual form

Persona: Emir, who calls a client in the USA.

User story: As a person, I want telephone numbers written as in their country, so that I can read and dial them.

Requirement: PRD-US-01, BL-087 (part).

What exists: a telephone number is free text of up to 40 characters (`CompanyInput`), shown as typed.

```gherkin
Scenario: Shown
  Given a contact in the USA with the number 2125550123
  Then it is shown as (212) 555-0123, and with +1 for a person who reads in the format of another country

Scenario: Kept as typed
  Then the number is stored as it was typed, also with an extension or a remark

Scenario: Not known
  Given a number that fits no form
  Then it is shown as typed

Scenario: Dial
  Then a tap on the number offers to call it

Scenario: From right to left
  Then the number keeps its order in a page from right to left
```

Forms for Bosnia and Herzegovina, Germany, Austria and the USA; others with their country code as typed. No new library. The API returns what was typed.

Not in this story: checking whether a number exists; calls from the program.

## S-1860 Use holidays and overtime of more US states

Persona: Grace, with people in Texas and Washington.

User story: As an owner in the USA, I want holidays and overtime of my state, so that target hours and the export for wages are right.

Requirement: PRD-US-06, BL-087 (part).

What exists: federal holidays and those of California, Massachusetts and New York (`Holidays`); overtime by federal law and for California, Alaska and Colorado (`OvertimeLaw`). Monthly growth of leave with a limit exists. Names of all states exist (`UsStates`).

```gherkin
Scenario: More states
  Then holidays of Texas, Florida, Illinois, Washington, Pennsylvania and New Jersey can be chosen

Scenario: Every other state
  Then the federal holidays can be chosen, and the page says that days of the state are not included

Scenario: Overtime of a state
  Given a state whose rule looks at the week only
  Then the federal rule counts, and the page names the state
  And a state whose rule looks at single shifts is named as not supported

Scenario: Until now
  Then regions and rules chosen today stay as they are
```

The API: the lists in `GET api/v1/absences/usual` and `GET api/v1/absences/overtime`.

Finance review is needed: time. Each state is checked against its law before it is built; when a customer names another state, that one comes first.

Not in this story: overtime by single shifts; an adapter for a sales tax service (BL-087, stays where it is).

## Already met, no story needed

- PRD-US-02, prices with tax: "The prices include the tax" takes the tax out of a draft (`Invoices::taxOutOfPrices()`, web and API). It is not limited to the USA. A price with four decimals can move a line with a large quantity by a cent.
- PRD-CTL-01: margin for each project and each entry is on the page of margins. Only contract, work package and the API are missing (S-1828).
- PRD-ABS-02: the own view and the calendar for a month or three months. PRD-ABS-04: entitlement, carry-over and half days.
- PRD-ABS-03: a chosen approver for each person, a second step and a deputy for absences.
- PRD-TIME-03: day, week, month and timer, also on a task.
- PRD-PROJ-05: order and depth of work packages by buttons, numbers that follow.
- PRD-PROJ-06: owner, people, plan, cost, dates and the link to a contract.
- PRD-US-06: monthly growth of leave with a limit, a mark for people without overtime, federal holidays.
- PRD-QUO-01: text blocks, optional and alternative lines, discounts, the catalogue. An invoice straight from an accepted quote and a reminder before it ends (BL-079).
- BL-067: a look for the company with versions, and own ones for quotes and service reports.
- BL-089: one extra file on an invoice mail, checked for viruses, and the rule for sharing.
- BL-125: "1.000" is refused in a number field, a general rate that beats a rate for a role is warned about, and late first entries are counted.
- BL-155 (d): the API lists job roles, roles in projects and surcharges; only the rate rules are missing (S-1831).
- BL-166: two copies of one supplier invoice count once.

## Not planned here, and where it goes

- Approvals of absences, quotes and invoices by the workflow engine (PRD-ABS-03): waits for the owner; the proposal in E07 is after 1.0.
- Tickets in the history of a client (PRD-CRM-05) and deputies for tickets and queues (PRD-ABS-05): 0.30.
- Forecast, earned value, health by rules, use of people and capacity (PRD-CTL-01, full part, to PRD-CTL-07, PRD-ABS-07): 0.31.
- The rest of the API of projects, periods and settings (PRD-CORE-12): 0.28. Taken forward here: contracts (S-1826), figures (S-1828), handing in and approving time (S-1825), list and files of service reports (S-1827).
- BL-125, for the accountant: paying back in another currency, whether the limit of 100,000 KM counts a calendar year or twelve months, and the deadline of section 14a UStG. No code before the answer.
- BL-166, a prepayment to a supplier in the result: put aside in S-1833 until the accountant answers.
- BL-128 (fiscal number on a cancellation) and BL-186 (tax on a receipt in EUR of a seller in the USA): wait for the accountant.
- BL-129 and S-1725 (one cent between report and invoice): wait for the owner.
- BL-087, an adapter for a sales tax service: stays in the backlog. E07 had moved all of BL-087 out of 1.0; E09 brings back telephone numbers and states (S-1859, S-1860).
- BL-082, recurring invoices that bill time or expenses, and half periods: stays in the backlog; proposed for the release after down payments work.
- BL-079, sections of a quote and a responsible person: stays in the backlog.
- BL-185 (total while typing for contracts and expenses): small, can go with S-1826.
- To be added to the backlog when this plan is accepted: a payment plan with several days, an invoice from a report over several projects, notes and calls in the history of a client, rounding down or to the nearest, import of exchange rates, clearing old files of quotes and reminders, leave that ends by law.
- To be added to `open-tax-questions.md`: exempt services with their reasons (S-1839), sellers in other countries of the EU (S-1858), down payments that are not paid and of a small business in Germany (S-1823).
