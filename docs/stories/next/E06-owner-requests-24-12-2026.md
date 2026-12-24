# E06: Requests of the owner, 24.12.2026

Format and Definition of Done as in `E02-owner-requests-21-12-2026.md`.

## S-1747 A release may be skipped for the live server

Status 24.12.2026: built.

Persona: the owner, who decides which version goes live and wants to save the time of deploying every one.

User story: As the owner, I want to skip one or more finished releases for the live server, so that the next one I deploy carries their changes too, and I can rely on all of it having been tested.

Rules of the owner: a finished release stays in Git as finished, whether it goes live or not. The next release that goes live contains the changes of the skipped ones. The tests then cover the functions of the release itself and of every skipped one, and the update starts from the version that is really live.

What exists: every release branches from the one before, so the code and the migrations of a skipped release are always contained. The page About shows the notes of every release, so also those of a skipped one. What was missing: nothing noticed when the functions of a skipped release were not tested again, or when the update test started from another version than the live one.

```gherkin
Scenario: The next release names what it carries
  Given 0.16.0 is live and 0.17 is finished but was skipped
  When 0.18.0 is built for release
  Then its QA report must name 0.16.0 as the live version and 0.17 as skipped
  And must say that the functions of 0.17 passed
  Else the release is not built

Scenario: Several releases are skipped
  Given 0.17 and 0.18 were skipped
  When 0.19.0 is built for release
  Then both must be named, each with its functions passed

Scenario: Nothing was skipped
  Given 0.17.0 is live
  When 0.18.0 is built for release
  Then the report says "Skipped releases: none"

Scenario: The update starts from the live version
  Given the report names 0.16.0 as live
  When the update test of the CI starts from another version
  Then the release is not built
```

Assumption: the owner's word decides what is live; the check compares the documents with each other and does not ask a server. Estimate 3 h. Reviewers: `devops-engineer`, `qa-engineer`.

# Further parts of 0.18, chosen on 24.12.2026

Chosen from what the owner asked for earlier and what is half built. None waits for an answer of the owner or the accountant. The order is the order of building.

## S-1748 Enter a supplier invoice by hand (BL-083, S-1732, S-1742)

Status 24.12.2026: built (screen and API). Added to the fields: the country of the supplier, as the rule for the cost needs it (left out, it is the one in the customer list, else the own). The due day may stay empty, as on some paper invoices; the page then says so. A confirmed second entry of the same bill counts once in the result. Not possible by hand: a credit note. Reviews are open.

Persona: the owner of a small company, whose suppliers mostly send plain PDF files or paper.

User story: As the owner, I want to enter a supplier invoice with its file, so that the cost is in the books, on the project and in the result.

What exists: `IncomingInvoices::receive()` takes e-invoices only and refuses a plain PDF, and the result on the overview counts received invoices only, so rent, software and subcontractors on paper are missing in it.

Rules:

- Fields: supplier, number, day of the invoice, due day, currency, net, tax and gross; net plus tax must be gross. The file is optional.
- The rule which amount counts as cost stays the one of received e-invoices (`cost_minor`): net where a registered company gets the tax back, else gross; the tax of another country and the sales tax of the United States are always cost.
- One bill counts once, in the warning and in the result by one rule: the same supplier (VAT ID, the company it is linked to, or the name of one typed in), the same number without regard to case and spaces, the same kind and the same year of issue. Copies are gathered into one group, also when two of them have only a third in common; the first of a group counts. A name alone never joins two different VAT IDs. Invoice 17 of 100.00 and credit note 17 of -40.00 give 60.00; number 5 of April 2026 (100.00) and number 5 of March 2027 (200.00) give 300.00.
- The same supplier and number again is a warning, not a block. The entry is audited; its origin (by hand) stays visible.
- Stays part of the Business module for incoming invoices.

```gherkin
Scenario: A plain PDF
  Given a PDF without invoice data
  When I enter supplier, number, days and amounts and save
  Then the invoice is listed with its file, can be assigned to a project and counts in the result

Scenario: Amounts that do not fit
  When net plus tax is not gross
  Then nothing is saved and the field says so

Scenario: Twice
  Given an invoice of the same supplier with the same number
  When I save it again
  Then I am warned and nothing is saved until I confirm

Scenario: Not for everyone
  Given a person who may only view incoming invoices
  Then the entry is refused, on the screen and by the API
```

Estimate 10 h. Reviewers: `finance-tax-expert`, `qa-engineer`, `security-engineer`.

## S-1749 A bank payment pays a supplier invoice (rest of S-1728)

Status 24.12.2026: built (screen and API; contract `SupplierInvoices`, tables `bank_supplier_payouts` and `incoming_invoice_payments`). Where two unpaid invoices fit one payment, none is proposed. The database itself lets an invoice have one payment that counts. A paid invoice is not rejected before its payment is taken back. Without a license nothing is proposed or marked. Reviews of 24.12.2026 repaired. Bills paid another way: S-1754.

Persona: the owner, who wants to see which bills are still open.

User story: As the owner, I want an outgoing payment to be proposed for the supplier invoice it pays, so that I see what is still unpaid.

What exists: `Payouts.php` proposes outgoing payments for expenses only, and an incoming invoice has no paid state.

Rules:

- Same currency and the full open amount only; anything else is left to a later story.
- Proposed when the payment names the number of the invoice; the amount alone never proposes.
- Nothing is marked paid until a person confirms; taking it back opens the invoice again and keeps the record.
- When one copy of a bill is paid, no bank payment is proposed for another copy of it (the rule for the same bill is the one of S-1748). The page of the other copy says that the bill is paid already and names the number. Marking that copy by hand stays possible.
- The contract lives in the module Bank and the commercial module implements it: the core never names it.

```gherkin
Scenario: Proposed and confirmed
  Given a supplier invoice of 100.00 BAM and a payment of -100.00 BAM that names its number
  Then it is proposed and the invoice is still open
  When I confirm
  Then the invoice is paid on the day of the payment

Scenario: Taken back
  When I take the match back
  Then the invoice is open again and both records stay

Scenario: Only the amount fits
  Then nothing is proposed

Scenario: Without the commercial module
  Then the bank works as before and proposes no supplier invoice
```

Estimate 10 h. Reviewers: `finance-tax-expert`, `qa-engineer`, `security-engineer`.

## S-1750 Choose the job role wherever time is booked (rest of BL-113)

Status 24.12.2026: built, reviews open.

Persona: a person who works in two roles in one project and books on a tablet or on a task.

User story: As that person, I want to choose the role wherever I book, so that my time gets the right price.

What exists: The time pages ask for the role, but booking without a network (`Offline.vue`), on a task and by a recurring booking pass none, so the price of that time can be the wrong one.

Rules:

- Asked only when there is a choice; with one role nothing more is asked and booking stays within three interactions.
- The server checks the role as on the time pages. A recurring booking keeps its role; when the person no longer holds it, the booking says so instead of booking without one.

```gherkin
Scenario: Two roles
  Given I hold two roles in a project
  When I book on a task, without a network, or by a recurring booking
  Then I can choose the role and the entry keeps it

Scenario: One role
  Then nothing more is asked

Scenario: A role I do not hold
  When it is sent anyway
  Then the server refuses it
```

Estimate 6 h. Reviewers: `finance-tax-expert`, `qa-engineer`.

## S-1751 A quote offers the client's own rate of a role (BL-150)

Status 24.12.2026: built, reviews open.

Persona: the person who writes quotes.

User story: As that person, I want the client's own rate when I add a role, so that no offer goes out at the wrong price.

What exists: Rates per role and client exist, but the quote asks for the rates without saying for whom (`RoleRates::roles`), so it offers the general one.

Rules:

- The order of precedence is the one the rates already have. Lines that exist and quotes that were sent never change by themselves.

```gherkin
Scenario: Own rate
  Given client A has an own rate for "Consultant"
  When I add that role to a quote for A
  Then the line gets the rate of A, and in a quote for B the general one

Scenario: What exists stays
  Given a draft with a line at another price
  When the rate of the client changes
  Then the line keeps its price
```

Estimate 4 h. Reviewers: `finance-tax-expert`, `qa-engineer`.

## S-1752 The legal name of the company on the service report (rest of S-1709)

Status 24.12.2026: built, reviews open.

Persona: the client who gets a report and an invoice from the same company.

User story: As that client, I want the same company name on both.

What exists: The report seals the name of the workspace, while its foot uses the seller profile, so one page can carry two names.

Rules:

- The legal name of the seller profile, else the name of the workspace as today. Approved reports stay as they were sealed.

```gherkin
Scenario: Legal name
  Given a legal name in the seller profile
  When I generate a report
  Then header, signature and foot show it

Scenario: Approved before
  Then an approved report is unchanged
```

Estimate 2 h. Reviewers: `qa-engineer`.

## S-1753 Import clients from a CSV file (PRD-ONB-05)

Status 24.12.2026: built (screen and API), reviews open. Limits: 2 MB, 500 rows, 60 columns, UTF-8 only. Double: the same name (without case and extra spaces) or the same VAT ID, archived clients and earlier rows of the file included. Confirming sends the file once more and the server checks it again. No file is offered for download. After the review: 50 clients per transaction, so a stopped import goes on when the file is sent again, and each audit entry counts what was created; a file with a quote that is not closed is refused with its line; without a tax status a client in the own country is domestic, one abroad with a VAT ID a business, any other one faulty; an empty cell in a country column is an error.

Persona: a company that starts with the product and has its clients in a list.

User story: As that company, I want to import my clients, so that I start on the first day.

What exists: Clients are entered one by one; the import of the catalogue (`CatalogCsv.php`) shows the way.

Rules:

- The check of each row is the one of the form (`CompanyInput`). A preview shows new, double and faulty rows; nothing is saved before confirming.
- Clients that exist are never changed. The file is read with limits of size and rows.

```gherkin
Scenario: Preview
  Given a CSV file with clients
  When I map the columns and run the check
  Then I see new, double and faulty rows with the reason, and nothing is saved

Scenario: Confirm
  Then only the valid new clients are created, and the audit log says how many

Scenario: Not for everyone
  Given a person who may not create clients
  Then the import is refused
```

Estimate 8 h. Reviewers: `qa-engineer`, `security-engineer`.

## S-1754 Mark a supplier invoice as paid by hand

Status 24.12.2026: built (screen and API), reviews open. The state "payment open" is shown without the module Bank too, and the list can show only what is open, so bills beyond the newest 300 are found. A day before the day of issue is accepted (paid in advance).

Persona: the owner, who paid a bill in cash, by card or from another account.

User story: As the owner, I want to mark a supplier invoice as paid without a bank payment, so that the list of what is open is true.

What exists: since S-1749 only a confirmed bank payment marks an invoice paid. Bills from before 0.18 and those paid another way would stay open for good.

Rules:

- Day of the payment (not in the future) and an optional short note. Always the whole open amount.
- Several bills can be marked at once, so that the old ones are cleared in one step.
- A bank payment is no longer proposed for an invoice that was marked by hand. Taking the mark back opens the invoice again; both stay in the history.
- The result of the period does not change: it counts the cost, not the payment.
- The rights are those of S-1749 on incoming invoices; the entry is audited.

```gherkin
Scenario: Paid in cash
  Given an open supplier invoice
  When I mark it paid on a day with the note "cash"
  Then it is no longer listed as open and shows the day and the note

Scenario: Clear the old ones
  Given twelve open invoices of before
  When I choose them all and mark them paid
  Then all twelve are paid, or none if one of them cannot be

Scenario: Paid already by the bank
  Given an invoice paid by a confirmed bank payment
  Then it cannot be marked by hand

Scenario: Taken back
  When I take the mark back
  Then the invoice is open again and a bank payment can be proposed for it
```

Estimate 4 h. Reviewers: `finance-tax-expert`, `qa-engineer`.
