# Next release: the accounting features still missing (request of the owner, 21.12.2026)

Status: stories written before the code. The release number and its name are the owner's. Format and Definition of Done as in `E02-owner-requests-21-12-2026.md`. Request of the owner: Projektrack covers the accounting functions a small company needs, and the bank connection is the most important part. The list below is what the owner asked for, compared with what the code does today.

Rules that frame every story: optional services are detected and used, Community runs on plain AMP hosting without a mandatory external service, no call to a third party without an explicit activation by the company, synthetic data only, money and tax logic is reviewed by `finance-tax-expert` and `qa-engineer`, a security review by `security-engineer` for everything that holds bank data.

## What exists, what is partly there, what is missing

| Function | Today | Story |
|---|---|---|
| Invoices with legal details and VAT, credit notes, cancellation, several currencies, English documents | Exists | none |
| E-invoice (ZUGFeRD, XRechnung) out, and received e-invoices in | Exists (in: Enterprise) | none |
| Quotes with versions, optional lines, discounts | Exists | none |
| Recurring invoices (monthly, quarterly, yearly) | Exists | none |
| Reminders and dunning levels | Exists (Enterprise) | none |
| Open and overdue invoices overview, customer statement | Exists | none |
| Letterhead, logo, designs | Exists | S-1704 (designer) |
| Customers, suppliers, contacts | Exists | none |
| Tasks with reminders on the dashboard | Exists | none |
| Roles and permissions per user | Exists | none |
| REST API | Exists | none |
| **Bank accounts, import of statements, matching of payments** | Missing | S-1727, S-1728 |
| **Live connection to the bank** | Missing | S-1729 |
| **Transfer file for incoming invoices and expenses** | Missing | S-1730 |
| Order confirmation from an accepted quote, delivery note | Missing | S-1731 |
| Receipts: upload, suggested booking, link to a bank transaction, missing receipts | Partly (expenses with attachments) | S-1732 |
| Recurring receipts (rent, subscriptions) | Missing | S-1732 |
| Cash book with report | Missing | S-1733 |
| Cost centres on income and expenses, with evaluations | Missing | S-1734 |
| Assets and depreciation | Missing | S-1735 |
| VAT advance return data, income surplus statement, profit and loss, business evaluation | Missing | S-1736 |
| Export for the tax adviser (DATEV format) and access for the adviser | Missing | S-1737 |
| One-stop-shop procedure for consumers in the EU | Missing | S-1738 |
| Products and services catalogue, price list | Missing | S-1739 |
| Reusable text blocks for documents | Missing | S-1740 |
| Stock and inventory | Built, not released | S-1741 (Could) |

Total: Must 60 h (S-1727, S-1728), Should about 230 h, Could 40 h. The order of building is the order of the table, bank first. Nothing in this file is built yet.

## S-1727 Bank accounts and statements are imported from a file

Persona: the owner or the accountant of a small company who wants the payments in the system without typing them, on any hosting and in any country, including Bosnia and Herzegovina where banks give files and no interface.

User story: As a person who keeps the books, I want to add the bank accounts of the company and import the statements the bank gives as a file, so that every payment received and made is in the system once and cannot be changed afterwards.

Assumptions (decided by best practice; the owner may change them): formats CAMT.053 (XML), MT940 and CSV with a column mapping that is remembered per account; an account has a name, the IBAN or a domestic account number, the currency and the opening balance; a transaction is stored as it came (booking day, value day, amount in integer minor units, currency, counterparty name, counterparty IBAN, reference text, bank's own reference) and is never edited or deleted, only matched or marked as ignored with a reason; an import twice gives no duplicate, but two genuinely identical payments on one day stay two (see the decisions after the review below); a statement whose opening balance does not fit the closing balance of its neighbour is refused with the gap named (the exact rules are below); amounts are never float; the files are kept as the imports of record (retention as for documents); permissions `bank.view`, `bank.accounts.manage`, `bank.import`, `bank.match` (administrator and controller only: statements show salaries and private payments); every query has the tenant scope; the file is read in a bounded way (size, entities of XML switched off) and is never executed.

```gherkin
Scenario: Add an account
  Given an administrator with the right to import
  When I add an account with a name, an IBAN and the currency EUR
  Then it is listed, and the IBAN is checked by its check digits

Scenario: Import a statement
  Given a statement in CAMT.053 with 12 transactions
  When I import it into the account
  Then 12 transactions are stored with their amounts and references
  And the closing balance of the file equals the opening balance plus the sum

Scenario: The same file twice
  When I import the same file again
  Then no transaction is added and the answer says "0 new, 12 already there"

Scenario: A gap in the balance
  Given the last closing balance is 1,000.00
  When I import a statement that opens at 1,200.00
  Then it is refused and the message names the difference

Scenario: A column mapping for a CSV file
  When I import a CSV file and map the columns once
  Then the next import of that account uses the same mapping

Scenario: A hostile file
  When I import an XML file with an external entity
  Then it is refused and nothing is read from outside

Scenario: Another tenant
  Then a user of another company never sees these accounts or transactions
```

Status 21.12.2026 (built, not released): slice A of the decisions below: module `Bank`, accounts, the shared IBAN check, CAMT.053 import with the balance rules, the list and detail screens in en, bs and de, and the cross-tenant and secret-column checks. The security review of the slice is worked in: a balance that cannot be read is refused, the file must name the account (IBAN or domestic number), a repeated bank reference keeps both payments, an entry in another currency is refused, the file is read in small parts with limits on depth, statements and entries, the period is bounded, the file is stored only after all checks, statements and account numbers cannot be changed. Left open as noted by the review: the keyed hash of the IBAN (a decrypted comparison is used for the check), recent password confirmation for importing, auditing of reads, a guard against bulk updates that bypass the model (needs the adapter layer). Slice B built: statements in the format MT940 are read by the same import (signs, booking day, bank reference, counterparty from the structured information field, balances), with the same rules and limits. Slice D1 built (incoming payments to invoices): the invoices module gives a contract `InvoicePayments` (open invoices of a currency, record a payment with the permission check); Bank proposes (clear, number, amount), a person confirms, partial and over payments, a split over several invoices and undo by a negative payment are covered by tests, table `bank_matches` keeps the record. The reviews of D1 are worked in: a credit the bank took back by a reversal is never proposed and a match on one is flagged for a look, an amount alone proposes nothing when the text names a known invoice, when the payment is partly matched, was booked before the invoice or the list of open invoices was cut, the screen shows customer, payer, amount and open amount and marks every rank but clear as to be checked, a credit that is no invoice payment can be set aside, a future booking day is refused, the audit entry names invoices, payments and rank, and the routes need the rights to see the statements and to record payments. Known and left open (owner or accountant): the automation of the paid event is raised inside the transaction as before and is not reversed by an undo, a negative payment is linked to the original by its note and the match record only (no source key on the payment), a closed tax period gives no warning, a set-aside credit cannot be brought back, a plain debit that returns money is not linked to its credit unless the bank flags it as a reversal, the payer and the customer are shown side by side but not compared. Slice C built: CSV files are read with columns chosen once on the screen (day format, decimal mark, one amount column or two) and remembered per account; no balances (unverified), entries that come twice are known by their fields, a CSV may not overlap a statement with balances. The API is built (scopes bank:read and bank:write; match, undo and proposals also need the invoices scopes) and documented in OpenAPI. The review of the CSV slice and the API is worked in: strict amount marks (thousands only between groups of three), NUL and years before 2000 refused, a CSV and a statement never overlap, also not on the boundary day, the audit entry names format, file and whether the columns changed, CSV transactions show as unverified. Left open by decision: a CSV file does not name its account, so the person's choice stands (shown as unverified); a CSV that holds only the second of two equal lines is counted as already known. The original file of a statement can be downloaded (password asked, audited). Not built yet: outgoing payments to expenses, remembered rules, currency conversion, bulk confirm, a screen to split by hand, retention purge, the user flow screenshots.

Priority Must. Estimate 24 h. Dependencies: none. Modules: new module `Bank` (`modules/Bank`), core files. Edition: Community. Reviewers: `finance-tax-expert`, `qa-engineer`, `security-engineer`.

## S-1728 A payment is matched to its invoice, with a confirmation

Status 23.12.2026: partly built: incoming payments are proposed for invoices and confirmed, with partial, over and split payments and undo (screen and API). Outgoing payments are proposed for the approved expenses of one person (contract `ExpensePayouts`, table `bank_payouts`): the amounts agree to the minor unit in the currency of the account, a person confirms, the expenses are marked paid back on the booked day, undo removes the mark and keeps the record; rank clear (account of the person), name, amount. Missing for expenses: one bank total for several people (a transfer file booked as a batch) and part payments. Built too: several clear proposals are confirmed at once after a look at the list and the total (at most 50; two payments that claim one invoice are left out; each is checked and booked by itself, what changed in the meantime is counted and not booked). A payer can be remembered as a customer when the person asks with a confirmation (table `bank_rules`: keyed hash of the payer's account and the customer's id): a later payment from that account gets the rank "rule" when exactly one open invoice of that customer has the amount; it never books, and it is forgotten by a button or by taking back the match it was learned from. A payment received can be split by hand on the account page ("Split by hand": open invoices of the account currency by number or customer, an amount for each, what is left of the payment; the same confirm route and checks, over screen and API, rank "manual"). Payments between BAM and EUR are matched at the fixed rate 1.95583 (proposed only by the invoice number or picked by hand, rate and booking day shown, one by one; the match keeps both amounts, rate and day). Missing: incoming invoices of suppliers, remembered rules for outgoing payments, a rate for other currencies, tolerance, writing off leftover cents, exchange differences and bank fees (accountant, open-tax-questions).

Persona: the person who wants to see which invoices are paid without checking the bank by hand.

User story: As a person who keeps the books, I want each incoming payment to be matched to the invoice it pays, and each outgoing payment to the expense or incoming invoice, so that open items are closed from the bank and nothing is closed by guess.

Assumptions: the system proposes, a person confirms (one click per proposal, or all clear proposals at once after a look); a proposal is clear when the invoice number is in the reference text and the amount equals the open amount, otherwise it carries a lower rank (amount and counterparty IBAN known from an earlier match, amount only); one payment can pay several invoices and one invoice can be paid by several payments (partial payments), the rest staying open; a payment above the open amount leaves an overpayment shown as such, never silently booked; a confirmed match records the payment on the invoice through the existing payment recording of `Invoices` (a contract, not its tables), with the day of the bank and the reference of the bank transaction; a match can be undone only by a correcting entry, as payments are never deleted; a bank fee or a currency difference is booked on its own line, never merged into the invoice; a rule such as "this counterparty is always customer X" is remembered when the person asks; matching never writes to an invoice without the permission `invoices.payments.record`, nor to an expense without `expenses.approve`.

```gherkin
Scenario: A clear match
  Given an open invoice INV-2026-0007 of 119.00 EUR
  And a transaction of 119.00 EUR with the reference "Payment INV-2026-0007"
  Then the transaction is proposed for that invoice as a clear match
  When I confirm
  Then the invoice shows paid and the payment carries the bank's day and reference

Scenario: A partial payment
  Given an open invoice of 119.00 EUR and a transaction of 50.00 EUR naming it
  When I confirm
  Then 69.00 EUR stay open

Scenario: One payment for two invoices
  When I split a transaction of 238.00 EUR over two invoices of 119.00 EUR
  Then both are paid and the transaction has nothing left to match

Scenario: Overpayment
  Given a transaction of 130.00 EUR for an invoice of 119.00 EUR
  Then 11.00 EUR are shown as an overpayment and no invoice is changed beyond 119.00

Scenario: Nothing is closed without a person
  When a transaction arrives
  Then no invoice changes until a person confirms

Scenario: Undo
  When I undo a confirmed match
  Then a correcting entry reverses the payment and both stay in the history

Scenario: An outgoing payment
  Given an approved expense of 40.00 EUR and a transaction of -40.00 EUR with its reference
  Then it is proposed and, when confirmed, the expense is marked as paid

Scenario: Rights
  Given a user without the right to record payments
  Then the match button is not offered and a request is refused
```

Priority Must. Estimate 36 h. Dependencies: S-1727. Money logic: tests first (partial, overpayment, several invoices, currency, rounding) and a review by `finance-tax-expert`. Modules: `Bank`, `Invoices` (contract for payments), `Expenses`. Edition: Community. Reviewers: `finance-tax-expert`, `qa-engineer`, `security-engineer`.

## Decisions after the review of S-1727 and S-1728 (21.12.2026)

Read against the code by the solution architect and the finance and tax expert; they replace the assumptions above where they differ. Legal citations still need the accountant's written confirmation.

Design:
1. Module `modules/Bank` requires only the core; `invoices` and `expenses` are optional, and each of them owns the contract Bank calls (no foreign tables). Invoices gets `InvoicePayments` (`open`, `record` with day, amount, currency, a source key and the actor; it enforces `invoices.payments.record` itself, refuses a currency mismatch and is idempotent on the source key, which needs a nullable `source_key` column on `invoice_payments`, unique per tenant). Expenses gets `ExpensePayouts`. An expense payment today is a marker without an amount: Bank keeps the amount in its own match row.
2. Tables `bank_accounts`, `bank_statements`, `bank_transactions`, `bank_matches`, all with tenant scope and integer minor units. The IBANs are stored encrypted with a keyed hash for lookup. A transaction is never updated or deleted except its status fields. The data model document and an ADR are updated in the same change.
3. Duplicates: first the bank's own entry reference; else the statement identity with the position of the entry; else (CSV) a hash of the normalised fields with the occurrence number inside the file. Overlapping date ranges of CSV files are warned about and need a confirmation.
4. Balances are chained by date, not by order of import. A file must satisfy opening plus sum equals closing. A first import takes the opening balance from the file or the account. An older statement imported later is checked against both neighbours. A gap is refused with the difference named. A CSV without balances is stored as "unverified" and breaks the chain until the next statement with balances.
5. The IBAN check moves to a core helper that the seller check also uses (one table of country lengths). A domestic number of Bosnia and Herzegovina is accepted as a domestic number; it is not turned into an IBAN until the accountant confirms the rule.
6. XML is read as a stream, a DOCTYPE is refused at the first node, no network, caps on size, depth and number of entries. Upload contexts for XML, MT940 and CSV are added.

Money and law:
7. Both dates are stored. The booking day is the default day of the payment; the value day serves dunning and interest and is never in the future (a future day is refused). Reversals and returned debits in a statement become negative payments with a link to the original and the day of the correction.
8. Matching refuses: a transaction in another currency than the invoice unless a rate and its day are confirmed (a fixed rate for EUR and BAM is 1.95583), a cancelled invoice (it proposes the replacement invoice or leaves the transaction unmatched), a split that does not add up to the transaction, a second confirmation of the same transaction (row lock, the sum of the allocations never exceeds the amount). An overpayment stays on the transaction as unallocated and is shown; it is never dropped. A short payment is never closed by itself; a cash discount is offered only when the invoice carries discount terms, as a credit note, and always with a confirmation. A bank fee is a flagged category of the transaction, not an invoice line.
9. Undo is a negative payment with a link to the original, the day of the correction and the release of the allocation. The audit record holds the transaction, the person who confirmed, the rank of the proposal and the rule. A closed tax period shows a warning.
10. Retention: transactions and the original files are kept until the end of the legal period (8 years in Germany; Bosnia and Herzegovina open for the accountant, default 10 years) and are then purged with the existing retention job.
11. The first version does not claim to be a cash ledger, a certified book or a bank reconciliation. "Paid" means only that a bank credit was matched.

Slices (each one vertical, database to screen): A) module, accounts, IBAN helper, upload contexts, CAMT.053 import, balance rule, list and detail screens (en, bs, de); B) MT940; C) CSV with remembered mapping; D) matching with the contracts (finance review is a gate); E) S-1730 transfer file for expenses (Community; incoming invoices are in the Business edition and have no paid state or IBAN yet, so they follow later).

Extra tests to write first: unsigned amounts with credit or debit mark, reversal mark, batch entries and foreign amounts in CAMT, MT940 credit and debit and reversal marks, CSV numbers like "1.234,56" and "-0,00" and dates day-month versus month-day (no float, no time zone), a split of 100.00 over three invoices (33.33, 33.33, 33.34), reference matching with boundaries (number 7 against 71), two invoices with the same amount, a bulk confirm after an invoice changed, an outgoing refund to a customer, a gap refusal that still lets an earlier statement in, a corrected re-sent statement, and a rule "this counterparty is always client X" that never crosses tenants.

## S-1729 An optional live connection to the bank

Status 23.12.2026: not built. Blocked: "the choice of the provider is the owner's".

Persona: a company in a country where banks give an interface under the payment services directive (Germany and the EU) and that wants the statements without files.

User story: As an administrator, I want to connect a bank account so that new transactions come in by themselves, so that S-1727 and S-1728 work without a manual import.

Assumptions: it is a connector behind one contract (`BankFeed`) so that a provider can be exchanged; the first provider is a licensed account information service chosen by the owner; **the choice of the provider is the owner's** (a contract, a price per connected account, a data processing agreement and the location of the data are needed before anything is built); it is off by default and needs an explicit activation by the company with a text that says what leaves the server and to whom; the bank login happens at the bank or at the provider, Projektrack never sees or stores a bank password; the consent of the person at the bank expires (up to 180 days) and the system warns 14 days before and shows the account as "reconnect" afterwards; transactions arrive through the same store as an import and go through the same matching; Bosnia and Herzegovina is not covered by the directive, so the file import stays the base there; the connection can be removed at any time, and removing it deletes the access token at the provider and here.

```gherkin
Scenario: Off by default
  Given a company that did not activate the connection
  Then no request goes to any provider and the page offers the activation with its text

Scenario: Connect an account
  When I activate it and connect an account at my bank
  Then the account shows "connected" and new transactions arrive daily

Scenario: Consent runs out
  Given the consent ends in 14 days
  Then the administrator is told, and after the end the account shows "reconnect" and imports stop without losing anything

Scenario: Remove the connection
  When I remove it
  Then the token is deleted at the provider and here, and the transactions already imported stay

Scenario: No bank secret here
  Then no password, PIN or one-time code of the bank is ever stored or logged
```

Priority Should (waits for the owner's decision on the provider). Estimate 40 h. Dependencies: S-1727, S-1728, owner decision. Modules: `Bank`. Edition: Community for the contract and the file import; the provider adapter may be Business. Reviewers: `security-engineer` (secrets, tokens, data flow), `devops-engineer` (a job that runs daily), `finance-tax-expert`.

## S-1730 A transfer file for what the company owes

Status 22.12.2026: S-1730 Slice E built for expenses of people (SEPA pain.001 for an EUR account in the SEPA area, a plain list for other currencies; payee account per person, encrypted, password asked, last four characters shown; the file asks expenses again for the amounts; nothing is marked paid; audit names recipients, the end of their accounts and the hash of the file). Since 23.12.2026: a warning, not a block, on the screen for a person whose open expenses were already in an earlier transfer file of the same currency (read from the audit log, the latest 200 files). Open: incoming invoices of suppliers (Business edition, no IBAN yet), a hold or second person for an account changed within 7 days (now only a mark), the match of the outgoing payment to the expenses in the statement (marks them paid back), a BIC for non-SEPA payees, reference text per person.

Persona: the person who pays supplier invoices and expenses.

User story: As a person who pays, I want to select approved incoming invoices and expenses and get a transfer file for the bank, so that I pay them in one step in my own online banking.

Assumptions: the file is a SEPA credit transfer (pain.001) for EUR accounts and a plain list (CSV) for others; the system never sends money, the person uploads the file at the bank; only approved items with a valid IBAN of the supplier are offered; an item is marked "paid" only by a match of S-1728, not by making the file; the file records who made it and when (audit).

```gherkin
Scenario: Make a file
  Given three approved supplier invoices with IBANs
  When I select them and make the transfer file
  Then a pain.001 file with three transfers and the right total is downloaded

Scenario: An item without an IBAN
  Then it is listed as missing and not in the file

Scenario: Not marked paid
  When the file is made
  Then the invoices stay open until the payment is seen in the bank
```

Priority Should. Estimate 16 h. Dependencies: S-1727, `Expenses` (incoming invoices of the Business edition follow later: they have no paid state and no IBAN yet). Edition: Community. Reviewers: `finance-tax-expert`, `qa-engineer`.

## S-1731 Order confirmation and delivery note

Status 22.12.2026: slice 1 built: one order confirmation per accepted quote with the accepted lines and total, own gapless numbers (type order_confirmation, prefix OC, own format), sealed, without the offer texts of the quote, PDF with a marked preview, web and API. Refused where a tax the quote showed can no longer be determined for the accepted selection. An invoice draft made from the quote names its confirmation. Slice 2 built: delivery notes of an accepted quote in parts (quantities by line, never more than agreed, no prices, own numbers DN), named on the invoice draft made from the quote; a wrong note is taken back with a reason and its quantities are open again. Not built: sending by mail, withdrawing or replacing a confirmation (waits for the accountant).

User story: As a seller, I want to make an order confirmation from an accepted quote and a delivery note for goods or work handed over, so that documents share one reference through to the invoice.

Assumptions: both are documents with their own gapless numbering (S-1711 formats), content sealed when issued, no tax figures on a delivery note, the invoice names them; the order confirmation takes the accepted lines of the quote; permissions follow `quotes.*`.

```gherkin
Scenario: Order confirmation
  Given an accepted quote
  When I make the confirmation
  Then it carries the accepted lines and their total and its own number

Scenario: Delivery note
  When I make a delivery note for lines of an order
  Then it shows quantities without prices and the invoice later names it
```

Priority Should. Estimate 24 h. Modules: `Quotes`, `Invoices`. Reviewers: `finance-tax-expert`, `qa-engineer`.

## S-1732 Receipts are captured, linked to the bank and recurring ones are made by themselves

Status 22.12.2026: slice 1 built in Bank: receipts (PDF or image) attached to a transaction, kept (no change, no removal), listed on the account with a filter for payments without one, web and API. Not built: e-mail intake, suggestions by AI, the receipt-without-payment side, recurring receipts, foreign currency conversion.

User story: As a person who keeps the books, I want to drop receipts, see which payments have none, and have rent or subscriptions entered every month, so that the books are complete before the adviser asks.

Assumptions: an upload or an e-mail address of the company takes the file; an optional assist (AI, off by default) suggests supplier, day, amounts and category and a person confirms; a payment without a receipt is listed as missing and a receipt without a payment as unpaid; a recurring receipt has a rhythm and an amount that a person confirms each time; foreign currency receipts convert at the rate of the day or a fixed rate as chosen.

```gherkin
Scenario: Missing receipts
  Given a bank transaction of -40.00 EUR without a receipt
  Then it is listed under missing receipts

Scenario: Link
  When I link a receipt to the transaction
  Then both show the link

Scenario: Recurring
  Given a monthly receipt of 900.00 EUR for rent
  Then a draft is made each month and waits for confirmation
```

Priority Should. Estimate 40 h. Dependencies: S-1727. Modules: `Expenses`, `Bank`, `Ai`. Reviewers: `finance-tax-expert`, `security-engineer` (assist data flow).

## S-1733 Cash book

Status 23.12.2026: built, not released: cash book in `Bank` (page, menu entry and tab, API, right `bank.cash.write`). Entries are only added, the balance is never below zero in the order of day and recording, a correction is a reversing entry with an optional new one, numbers CB-year-n without a gap, an ended month is sealed with a hash (months with entries in their order), export as CSV and PDF. Open: the review by `finance-tax-expert` and `qa-engineer`, the cash book questions in the tax list, a test of concurrent writing on the databases of the CI, the screens in a browser at 768 and 1024 px. Not built: a counted cash balance, opening balance other than a first entry, several boxes or currencies, a link to invoices, expenses or bank withdrawals.

User story: As a company that takes and pays cash, I want a cash book with a daily balance and a report, so that cash is kept as the law asks.

Assumptions: entries are never changed or deleted, a mistake is a reversing entry; the balance never goes below zero (refused with the reason); numbering without a gap; the report per month is sealed and can be exported.

```gherkin
Scenario: Enter cash in and out
  Then the balance after each entry is shown and never below zero

Scenario: A mistake
  When I correct an entry
  Then a reversing entry and a new entry are made, the first stays

Scenario: Month report
  Then the report of a month shows opening, entries and closing and is sealed
```

Priority Should. Estimate 20 h. Reviewers: `finance-tax-expert` (cash book rules in Germany and Bosnia and Herzegovina), `qa-engineer`.

## S-1734 Cost centres

Status 23.12.2026: not built. Blocked: "not built, waits for the accountant" (design below).

Design 22.12.2026 (not built, waits for the accountant): a small module `CostCentres` (table with code and name, retire only, never delete) with a contract used by Invoices, Expenses and Bank. Slice 1 would be income on invoice lines: the cost centre id is part of the sealed lines (so credit notes and cancellations carry it), and an append-only table of postings per sealed document feeds a one-query report. Why it waits: (1) allocation of the document discount to lines (proportional, remainder on the largest line is proposed); (2) report basis, issue date or payment date; (3) a wrong cost centre after finalization is fixed by credit note and new invoice; (4) credit notes reduce income in the period they are issued; (5) no backfill of old invoices, so the report must say that earlier periods are incomplete; (6) whether an approved expense may be reassigned; (7) whether a retired centre may be reactivated.

User story: As a person who evaluates, I want to put cost centres on income and expenses and filter by them, so that I see what each area earns and costs.

Assumptions: a cost centre has a code and a name, can be retired but not deleted once used; an invoice line, an expense and a bank transaction can carry one; reports sum by cost centre and period in integer minor units.

```gherkin
Scenario: Evaluate
  Given income and expenses on two cost centres
  Then the report shows income, expense and result for each

Scenario: Retired
  When a used cost centre is retired
  Then it is no longer offered and old entries keep it
```

Priority Should. Estimate 16 h. Reviewers: `finance-tax-expert`, `qa-engineer`.

## S-1735 Assets and depreciation

Status 23.12.2026: not built. Blocked: "waits for the accountant"; the table of useful lives "needs the accountant before the build".

User story: As a company with equipment, I want an asset register with depreciation, including low-value assets, so that the yearly statement is complete.

Assumptions: straight line by months, a table of useful lives per country chosen by the accountant (this needs the accountant before the build), the low-value limit as a setting, sale or scrapping with a day.

```gherkin
Scenario: Depreciate
  Given an asset of 1,200.00 EUR bought on 1 March with 3 years of life
  Then the depreciation of the first year is 10 months worth and the rest follows

Scenario: Low-value asset
  Given a purchase below the limit
  Then it is expensed in the year of purchase
```

Priority Could (waits for the accountant). Estimate 24 h. Reviewers: `finance-tax-expert`, `qa-engineer`.

## S-1736 Reports: VAT advance return data, income surplus, profit and loss, business evaluation

Status 23.12.2026: not built (only a sales tax report for the United States and a monthly result on the overview). Partly blocked: "the Bosnian form needs the accountant"; depends on S-1734, which waits too.

User story: As the owner, I want the figures of the VAT advance return and the yearly statements from the books, so that the adviser or I can file them.

Assumptions: Projektrack produces the figures and a printable report; it does not file with an authority (a transmission interface is a later decision); the basis is the issued invoices, the approved receipts and the matched payments; the tax cases of `TaxEngine` map to the boxes of the form of each country (Germany first; the Bosnian form needs the accountant); a period is closed by a person and then fixed.

```gherkin
Scenario: VAT advance return figures
  Given invoices of two tax rates and receipts with input tax in a month
  Then the report shows the base and the tax per rate, the input tax and the amount to pay

Scenario: Income surplus
  Then the report of a year shows income and expenses by category and the surplus

Scenario: A closed period
  When I close a month
  Then later changes to documents of that month are refused with the reason
```

Priority Should (the first release carries the VAT figures). Estimate 60 h. Dependencies: S-1728, S-1734. Reviewers: `finance-tax-expert` (decisive), `qa-engineer`.

## S-1737 Export for the tax adviser and access for the adviser

Status 23.12.2026: the scenario "Adviser role" is built, not released: a system role with two-factor sign-in that holds only the rights to view invoices, the bank and received e-invoices; expense claims are not included, because the only right that shows those of others also approves them. Not built: the scenario "Export a month": there is a general accounting export (net, tax, gross per document, no account or tax code). Blocked for the export: "the file layout needs the exact specification of the format and the adviser's confirmation".

User story: As the owner, I want to give my tax adviser the books in the format their software reads, or a login that sees only the books, so that the closing work needs no folders of paper.

Assumptions: export of bookings and of documents in the accepted adviser formats (the file layout needs the exact specification of the format and the adviser's confirmation); the adviser login is a role that reads invoices, receipts, bank transactions and reports and changes nothing; every export is audited.

```gherkin
Scenario: Export a month
  When I export March
  Then the file holds each booking once with account, tax code, date and amount

Scenario: Adviser role
  Given a user with the role adviser
  Then the user sees the books and cannot create or change a document
```

Priority Should. Estimate 30 h. Dependencies: S-1736. Reviewers: `finance-tax-expert`, `security-engineer`.

## S-1738 The one-stop-shop procedure for consumers in the EU

Status 23.12.2026: not built. Blocked: "waits for the accountant, open question 16 of the tax list".

User story: As a seller of electronic services to consumers in other EU states, I want the tax of the country of the consumer on the invoice and a report per country, so that I can file the procedure.

Assumptions: the rates by country are data with a valid-from day; the report sums base and tax per country and quarter; the accountant confirms the cases in `TaxEngine` first.

```gherkin
Scenario: A consumer in another EU state
  Given a consumer in Austria and a seller who uses the procedure
  Then the invoice carries the Austrian rate and the report counts it under Austria
```

Priority Could (waits for the accountant, open question 16 of the tax list). Estimate 24 h. Reviewers: `finance-tax-expert`, `qa-engineer`.

## S-1739 Products and services catalogue

Status 22.12.2026: built for invoice drafts (items with text, unit, net price as decimal text, currency, language and tax class; page, API with the invoice scopes, audit; a line copies the values). Open: the same choice in quotes, the optional cost centre, CSV import and export, a price per currency is covered by one item per currency (name, language and currency together are unique in an import) for one item.

User story: As a seller, I want a list of my products and services with price, unit and tax class, so that I choose a line instead of typing it.

Assumptions: items have a name, description per language, unit, net price per currency, tax class, optional cost centre; an invoice or quote line copies the values (the document never changes when the catalogue does); CSV import and export.

```gherkin
Scenario: Choose an item
  When I add a catalogue item to an invoice draft
  Then the line carries its text, unit, price and tax class

Scenario: Price changes later
  When I change the price in the catalogue
  Then issued documents and drafts already made keep theirs
```

Priority Should. Estimate 20 h. Modules: new `Catalog` or `Invoices`. Reviewers: `qa-engineer`, `finance-tax-expert`.

## S-1740 Reusable text blocks

Status 22.12.2026: built for the opening and the closing text of invoice drafts (table of blocks per kind and language, save and remove in the draft editor, insert as a copy, API with the invoice scopes, audit). Quotes use the same blocks for the opening and the closing text (for who may also keep invoice texts). Since 23.12.2026: a block is renamed and edited where it is listed (screen and API), and blocks of the kind "note" serve the internal note of an invoice draft. Quote drafts have no note field.

User story: As a person who writes documents, I want saved text blocks for the introduction, the closing and notes, so that I do not retype them.

Assumptions: blocks per document type and language, inserted into a draft as a copy; the legal notes of S-1715 are separate and not editable here.

```gherkin
Scenario: Insert a block
  When I choose the block "Thanks" in a draft
  Then its text is copied into the closing field
```

Priority Could. Estimate 8 h.

## S-1741 Stock and inventory

Status 23.12.2026: built, not released: stock of catalogue items (page and API), receipts and corrections with a reason, delivery notes lower the stock of the lines taken from a kept item and taking a note back reverses it, negative stock only where the item allows it. Open: the review by `qa-engineer`, a test of concurrent movements on the databases of the CI, the screens in a browser at 768 and 1024 px. Not built: several warehouses, stock value, minimum stock warnings, goods received from incoming invoices, conversion between units (a line moves its quantity as it stands), stock in the CSV file.

User story: As a seller of goods, I want the stock of each product to go down when a delivery note is issued, so that I know what is left.

Assumptions: needs S-1739 and S-1731; a stock movement is never edited, a correction is a movement; negative stock is refused unless allowed per product.

```gherkin
Scenario: A delivery note lowers the stock
  Given 10 pieces in stock
  When a delivery note for 3 pieces is issued
  Then 7 are in stock and the movement names the note
```

Priority Could. Estimate 32 h.

## S-1742 The money screens follow the job: quick actions, a calm overview, a grouped menu

Status 22.12.2026: slice 1 built: quick actions on the dashboard (items 1 for invoice, receipt and payments; the tax tile waits for a tax screen) that follow rights and modules and open the real dialog at once, and status tabs with counts on the list of invoices (item 8, tabs and counts). The list shows status chip, due day, number, customer, date, net and open amount with the amounts at the end of their cells; each issued row ends with send (opens the mail dialog) and PDF. The dashboard cards of open and overdue invoices show the amounts per currency. Since 23.12.2026: the result of the period per month on the overview (in place of the older chart where shown), and the invoice and quote editors show a live preview (S-1703). The expense dialog is split from 1024 px: the receipt takes the left half, the details stand on the right (item 10, layout). Since 23.12.2026 too: the editor of an invoice draft is a full page (item 9) with the way back, "Save draft" and "Finish", sections, the preview beside it from 1024 px and a question before unsaved changes are lost. Since 23.12.2026 also in the editor: the number field (given at issue) with the way to the numbering formats, and the way to the document design, both for who may change the settings, in a new tab. Since 23.12.2026 the editor holds the term of payment as a day and a number of days (item 9): the draft stores the number, empty takes the term of the client. Not built yet: the tax card, of item 9 the e-invoice switch, the "Design" tab, the drop-down of "Finish" and the create step (still a dialog), and of item 10 the income switch, category search, gross toggle and lines.

Persona: the owner of a small company who opens the app to do one of four things: write an invoice, upload a receipt, assign payments, prepare the tax figures.

User story: As the owner, I want the first screen to offer the four daily jobs as large buttons and show how the business stands, and I want the menu grouped by job, so that I find everything without searching.

Direction of the owner (21.12.2026): the screens below are wanted in this layout and way of working. Our own design tokens, fonts, colours and icons stay.

What the owner asked for:
1. A row of four large quick actions at the top of the overview: write invoice, upload receipt, assign payments, prepare tax figures. Each is one click to the real dialog, never a detour.
2. One calm overview card: result of the period (income, expense, result) as a simple two-bar chart per month, with a clear "data needed" state and two links to fill it when empty.
3. Two cards below: outstanding invoices (amount, overdue amount) and the next tax return (amount, due day).
4. A menu grouped by job: Overview, Orders (quotes, order confirmations, delivery notes as a sub-menu), Invoices, Expenses, Bank, Taxes, Reports; then a separate heading "Manage": Contacts, Products, Extensions, Settings.
5. A search field at the top of the menu with its shortcut shown (the command palette exists already).
6. The active item and its sub-menu marked by a thin accent line, not by a heavy block.
7. Generous spacing and one idea per card.

Further screens the owner asked for (21.12.2026):
8. List of invoices: status tabs (All, Draft, Open, Due, Finalized, and a "more" menu), a filter button and an export button on the right, a primary button "Write invoice" with a drop-down for the other types, and a second button "Upload invoice" next to it; a status chip per row; the columns status, due day, number, customer, date, net amount, open gross amount; a mail and a "more" action at the row end; amounts right aligned. The sub-menu under Invoices holds other income, recurring, reminders and credit notes.
9. Create an invoice: a full page with a back arrow and the title in a top bar, a switch for the e-invoice in the same bar, "Save draft" and a primary "Finish" with a drop-down on the right; the form in one calm column with sections (Recipient, Invoice information, lines); a small live preview of the document at the side with an expand button; tabs "Content" and "Design" above the form; the recipient optional when the gross amount is small, with the reason shown as help text; the invoice number field with a settings icon that leads to the numbering formats; the term of payment as a day and a number of days that stay in step.
10. New expense: the file to upload takes the whole left half (drag and drop, the allowed types and size written under it); the details on the right with a switch between expense and income, number, day, supplier, delivery day, a category search by keyword or by account, net amount with the currency and a "gross" toggle, tax, description, "Add line", totals at the bottom; "Discard", "Save as draft" and a primary "Finish" at the top right.

What this means for our screens: each of these three screens gets one primary button, secondary actions as quiet buttons, a drop-down only for variants of the same action, the status as a chip, and a preview next to the form where a document is made. Our invoice form already has most fields; the work is the layout (one column, sections, side preview, top bar with the actions), the status tabs and the list columns, and the file-first layout of the expense form. Each is reviewed by `ux-ui-designer` before building and tested at 768 by 1024 and 1024 by 768.

Gherkin additions:

```gherkin
Scenario: Status tabs on the list of invoices
  Given invoices in draft, open, due and finalized
  When I choose the tab "Due"
  Then only due invoices are listed and the tab shows how many

Scenario: A preview next to the form
  When I fill in an invoice
  Then a small preview of the document shows the changes and opens larger on request

Scenario: An expense starts with the file
  When I open "New expense"
  Then the drop area for the file is the first thing I see, and the fields stay empty until I fill them or the file is read

Scenario: The primary action is one
  Then each of these screens has exactly one primary button
```

Assumptions: the groups appear only for modules the company has switched on and the user may use (an empty group is not shown); the quick actions follow the permissions of the person; the chart follows the rule of the dataviz checks (one axis, labelled values, a table view, colour not the only cue, tested at 768 and 1024 px in portrait and landscape, and right to left); amounts in integer minor units; no third-party request; every new string in en, bs and de.

```gherkin
Scenario: Four quick actions
  Given a user who may write invoices, upload receipts and assign payments
  When the overview opens
  Then four large buttons are shown and each opens its dialog in one click

Scenario: A quick action the person may not use
  Given a user without the right to assign payments
  Then that button is not shown

Scenario: The result of the period
  Given invoices and expenses in three months
  Then the card shows income, expense and result and a bar pair per month, with the values readable as a table

Scenario: No data yet
  Given a company without invoices or expenses
  Then the card says data is needed and offers "write invoice" and "enter expense"

Scenario: Grouped menu
  Then the menu shows the job groups, then "Manage", and hides a group the person cannot use

Scenario: Tablet
  When the page is opened at 768 by 1024 and at 1024 by 768
  Then nothing overlaps, the targets are at least 40 by 40 pixels and the page reads right to left in Arabic
```

Priority Should (the owner finds the design rudimentary; this is the first screen after sign-in). Estimate 24 h. Dependencies: S-1716 (menu targets), the Bank, Expenses and Taxes pages as they appear; the quick actions that lack a target page are hidden until it exists. Reviewers: `ux-ui-designer` (before building), `qa-engineer` (screens at 768 and 1024), `frontend-engineer`.
