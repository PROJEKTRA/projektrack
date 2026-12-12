# Gap analysis: Quotes and Invoices

Status: draft of the product owner, 12.12.2026. Local working file, not committed.
Trigger: feedback of the product owner of 12.12.2026: "Invoices and Quotes are too simple. A quote must be sendable to a client who does not exist yet."
Scope: what the code does today (modules `Quotes`, `Invoices`, CRM contract `CompanyDirectory`, optional `ee/modules/Dunning`), what is missing for everyday work, and the main fix (quote to a prospect).
Related: PRD 5.2, 5.7, 5.8; backlog BL-079 (quotes after S-0997), BL-082, BL-084; stories S-0995 to S-0997.

Reading rules: "Finance review" means the gap touches money, tax or time logic, so `finance-tax-expert` and `qa-engineer` must review it before it is done (project rule). Effort is S (up to 6 ideal hours), M (7 to 16), L (more than 16), including tests, review and docs.

## 1. Where a recipient must already be a customer record

| # | Place | Evidence | Effect |
|---|---|---|---|
| R1 | Quote creation takes `company_id` only | `QuoteController::newQuote` (`company_id` required ulid), `Quotes::create` aborts 404 unless `CompanyDirectory::billing()` and `isActive()` | No quote without a CRM company with tax profile |
| R2 | Quote list dialog | `Quotes.vue`: select over `CompanyDirectory::choices()`, preselects the first company, no "new" option | With no companies the form cannot be sent; with some, a wrong customer is easy to keep by accident |
| R3 | Sending a quote | `QuoteController::recipients` validates each address with `Rule::in($companies->contactAddresses(...))` | Only e-mail addresses of existing contacts; no typed address |
| R4 | Sending an invoice | `InvoiceController::queueSending` validates with `Rule::in($companies->invoiceRecipients(...))` (contacts flagged "invoice recipient") | Same; a one-off address cannot be used |
| R5 | Preview problems of a quote | `Quotes::preview`: needs billing address (`customer_address`), tax profile (`customer_tax` for private), document locale | A company created in a hurry is still not sendable |
| R6 | Creating the record | `CompanyInput::validate`: on create requires `crm.tax_profile.manage`, tax block, currency, locale, payment days, e-invoice format; contacts need `crm.contacts.manage` | A sales person with `quotes.create` only cannot add anybody; the CRM form is far too heavy for a first offer |
| R7 | Acceptance | `Quotes::decide` and `toProject` use `quote.company_id` (restrict foreign key to `companies`) | A quote without a company row is impossible without schema change |
| R8 | Invoice draft | `InvoiceController::draftInput`: `isActive(company_id)` else 404; `invoices.company_id` restrict foreign key | Walk-in or one-off customers need a full record |
| R9 | Kind `prospect` exists but means nothing | `Company::KINDS` has `prospect`; no module reads it; no conversion, no retention | The concept is half there |

## 2. Current state per flow

### 2.1 Quotes

| Step | Today | Missing for everyday work |
|---|---|---|
| Create | Company, title; number `Q-...` from `Numbers` (own sequence); currency and language from the company; validity from setting `quotes.valid_days`; default closing text from `quotes.closing` | New recipient (R1, R2, R6); start from an existing quote or template; no per-quote currency or language |
| Edit | Title, validity, total discount percent, intro and closing (plain text, 5000 characters), up to 200 lines: kind hours, fixed, material, license; role, description, quantity, unit, price, cost (with right), line discount percent, rate class, choice included, optional or alternative; move up and down; optimistic check (`seen`); sent version starts the next version; optional AI draft (off by default) | Sections and subtotals, text-only lines, catalog or price list, text blocks and templates, attachments, delivery period, payment terms, internal notes, tags, discount as amount |
| Preview and download | Problems list before send; PDF also of a draft; DOCX only of a sent version; XLSX costing sheet | No inline preview in the page, no draft DOCX |
| Send | Seals the version (snapshot, hash), revokes links of older versions, one queued mail per known contact, PDF attached, personal link to accept or decline; link can also be handed over; delivery status list | Typed or one-off recipients (R3), cc, bcc, own subject and message, extra attachments, send later, copy to self |
| Customer decides | Public shared link: accept (optional and alternative positions, name, note) or decline; or a user records the decision for a date; creator and sender are notified; accepted version is locked | Structured decline reason, e-signature, a prospect becoming a customer |
| Expiry | Status shows `expired` the day after the validity date; acceptance refused | No reminder to the sales person or customer before expiry, no extension without a new version and new mail |
| Convert | One click: project with contract number, budget, work packages from hours and fixed lines, agreed rates (`toProject`) | No invoice straight from the quote (BL-079); material, license and fixed lines are not carried to any invoice; no deposit |
| List | 50 per page, newest number first, columns number, title, company, status, valid until, net | No search, filters, sort, tabs, export, bulk actions |
| Other | Versions and audit log; delete of an unsent v1 (number not reused) | No duplicate, no status history view, no responsible person (BL-079), no tags |

### 2.2 Invoices

| Step | Today | Missing for everyday work |
|---|---|---|
| Create draft | Company, service period, free-text lines (description, quantity, unit piece, hour, day, flat, price, rate class); or from time, from an approved service report, from expenses; recurring plans make drafts; copy and correction | New recipient (R8); catalog items; line or total discount; intro, closing, note; sections and subtotals; no draft preview PDF (by design "a draft must not look like an invoice", but there is no watermarked preview as quotes have) |
| Issue | Tax case chosen automatically with reason and logged override; fresh password; number from gapless sequence; issue date is the day of issue; due date is issue date plus the payment days of the company, fixed at issue; snapshot, PDF, e-invoice formats, archive | Choose issue date, per-invoice payment terms and due date, delivery date separate from the service period; no early-payment discount |
| Send | One queued mail per contact flagged "invoice recipient", PDF (and XML), history | Typed recipient (R4), cc, bcc, own text, extra attachments |
| Pay | Payments and partial payments with date, amount and note; open items view (`show=open`); automation event when overdue | No payment method or reference, no bank file import, no "mark as paid" shortcut for many |
| Remind | Community: only the overdue event for automation rules. Enterprise module `Dunning`: levels, fees, interest, notices, holds | No manual reminder from the invoice page in Community; edition decision needed |
| Correct | Cancellation, credit note (partial credit lines), correct (cancel and new draft), copy | Down payment and final invoice that deducts it (PRD-INV-01, release 0.10) not built |
| List | Drafts first, then newest number; filter "open" only; accounting CSV export under Accounting | No search, filter by customer, status, period, due date, tags, export of the list, bulk send or download |
| Other | Audit, archive with hash, e-invoice validation | No history view in the page, no internal note, no tags, no per-invoice language |

## 3. Gap table

Priority: Must (blocks everyday use or the product owner's request), Should, Could. Edition: Community unless stated. "Fin" = finance review mandatory.

### 3.1 Quotes

| ID | Gap | Prio | Effort | Fin | Notes |
|---|---|---|---|---|---|
| GAP-Q-01 | Quote to a prospect that is not in CRM; prospect lifecycle (create inline, de-duplicate, convert on acceptance, retention) | Must | L | Yes: buyer tax status and country decide the tax case shown on the quote and carried to the invoice | Main fix, section 4 |
| GAP-Q-02 | Send to typed addresses, own subject and message, cc, bcc, copy to self | Must | M | No | Recipient rule becomes "known contact or typed address validated and logged" |
| GAP-Q-03 | Duplicate a quote (same or other customer), start as new quote | Must | S | Yes (light): copies prices and costs; costs only with `rates.view_cost`; currency must match the new customer or be refused | Invoices already have copy |
| GAP-Q-04 | Quote list: search, filters (status, customer, validity, owner), sort, CSV export | Must | M | No | Shared story with GAP-I-03 |
| GAP-Q-05 | Invoice straight from an accepted quote without a project; takes chosen optional and alternative lines | Must | L | Yes: tax per line, discount allocation, rounding must equal the accepted net | BL-079; needs contract `QuoteMaterial` or a new `QuoteInvoicing` contract, no table access |
| GAP-Q-06 | Sections with subtotals and text-only lines | Should | M | Yes (light): subtotals must equal the sum of lines to the minor unit | Presentation only, never a second discount |
| GAP-Q-07 | Text blocks and templates for intro, closing, terms; quote templates | Should | M | No | Shared with GAP-I-09 |
| GAP-Q-08 | Price list or catalog items for lines (materials, licenses, services) | Should | M | Yes: price source, validity, currency | BL-079 |
| GAP-Q-09 | Attachments on the quote and in the mail (PRD-QUO-01) | Should | M | No | Size limit, type allow-list, virus scan hook (see BL-084), part of the sealed version |
| GAP-Q-10 | Reminder before expiry: internal alert to owner N days before; optional follow-up mail to the customer | Should | M | Yes (time): validity date compared in tenant time zone, DST safe | Uses notifications; follow-up mail only when the company enabled it |
| GAP-Q-11 | Status history timeline (created, sent, viewed, accepted, declined, expired, converted) | Should | S | No | Built from audit and delivery data |
| GAP-Q-12 | Per-quote currency and document language | Should | M | Yes: currency conversion, tax currency check (`tax_currency` problem), role rates per currency | Today fixed by the company |
| GAP-Q-13 | Delivery or execution period and payment terms text on the quote | Should | S | Yes (light): terms shown must match what the invoice will use | Free text plus days |
| GAP-Q-14 | Inline preview of the PDF in the page and DOCX of drafts | Could | S | No | |
| GAP-Q-15 | Internal notes (never in documents) and tags | Could | S | No | Visible only with `quotes.view` |
| GAP-Q-16 | Responsible person per quote with own access | Could | M | No | BL-079 |
| GAP-Q-17 | Bulk actions on the list (send reminder, archive, export) | Could | M | No | After GAP-Q-04 |
| GAP-Q-18 | Discount as an amount and per section | Could | S | Yes: allocation across tax groups by largest remainder (ADR-0004 2.2) | |
| GAP-Q-19 | Structured decline reason and win/loss overview | Could | S | No | |

### 3.2 Invoices

| ID | Gap | Prio | Effort | Fin | Notes |
|---|---|---|---|---|---|
| GAP-I-01 | Intro text, closing text and internal note on an invoice (sealed in the snapshot except the note) | Must | S | No (text only, but must be inside the hashed content) | Defaults from settings, as quotes |
| GAP-I-02 | Line discount and total discount on invoices | Must | M | Yes: rounding once on the sum, split by largest remainder over tax groups, e-invoice allowance elements (EN 16931 BG-20, BG-27), credit notes of discounted lines | Reuse `Basis::tax` discount logic from quotes |
| GAP-I-03 | Invoice list: search (number, customer, text), filters (status, customer, period, due, overdue), sort, CSV export of the list, saved filter | Must | M | No | Shared story with GAP-Q-04 |
| GAP-I-04 | Send: typed recipients, cc, bcc, own text, extra attachments, copy to self | Must | M | No | The sealed PDF and XML are never changed; attachments are extra files |
| GAP-I-05 | Down payment, partial invoices and final invoice that deducts them | Should | L | Yes: tax on down payments, deduction, rounding, cancellation of a deducted down payment | PRD-INV-01 (0.10); highest money risk of all gaps |
| GAP-I-06 | Issue date, payment terms and due date per invoice; delivery date apart from service period; early-payment discount | Should | M | Yes (time and tax): tax point, due date rules per country pack | Today due date = issue date + company days |
| GAP-I-07 | Sections, subtotals and text-only lines on invoices | Should | M | Yes (light) | Same model as GAP-Q-06 |
| GAP-I-08 | Catalog items on invoice lines | Should | M | Yes: tax class from item | Shared with GAP-Q-08 |
| GAP-I-09 | Invoice templates and text blocks | Should | M | No | Shared with GAP-Q-07 |
| GAP-I-10 | Manual reminder from the invoice page in Community (Enterprise `Dunning` stays the full tool) | Should | M | Yes: fee and interest must not be in the invoice (BL-084) | Edition split to be decided by the owner |
| GAP-I-11 | Status history timeline (issued, sent, paid, reminded, credited, corrected) | Should | S | No | |
| GAP-I-12 | Watermarked draft preview PDF | Should | S | No | Must not be mistakable for an invoice, no number |
| GAP-I-13 | One-off customer for an invoice (same light record as GAP-Q-01) | Should | S after Q-01 | Yes: tax profile | Reuses the prospect or "one-off" record |
| GAP-I-14 | Per-invoice document language | Should | S | No | Legal notices must exist in that language (existing `speaks` check) |
| GAP-I-15 | Payment method and reference on payments; bank statement import | Could | L | Yes | Import belongs to a later accounting release |
| GAP-I-16 | Tags and internal notes on the list | Could | S | No | |
| GAP-I-17 | Bulk actions: send several, download PDFs as one archive, record several payments | Could | M | Yes for bulk payment | After GAP-I-03 |

Counts: Must 9 (Q-01 to Q-05, I-01 to I-04), Should 17, Could 8 (some shared). Everything listed is Community except the note on GAP-I-10.

## 4. Main fix: quote to a prospect

### 4.1 Options

| Option | Description | Verdict |
|---|---|---|
| A | One-time recipient typed on the quote (name, address, e-mail stored on the quote only) | Rejected. `quotes.company_id` is non-null with a restrict foreign key and every consumer (project start, rates, invoices, timeline) needs a company. Needs a second buyer shape, duplicates when the same person asks again, personal data scattered over sealed quote rows, no single place for retention. |
| B | Lightweight prospect record in CRM (`companies.kind = prospect`), created inline in the quote dialog | Recommended. Uses the existing `prospect` kind, keeps the foreign key, one data location for GDPR, conversion is a change of kind, not a copy. |
| C | B plus a quick-add UX that feels like option A (type name and e-mail, nothing else is asked) | Recommended UX of B. |

### 4.2 Design

Data
- `companies.kind = prospect`, `status = active`. Same table, same number series `C-00000` (company numbers are not fiscal documents; a purged prospect leaves a gap in that series, which is acceptable and documented). Conversion keeps id and number, so nothing is renumbered and no duplicate can arise.
- New nullable columns on `companies`: `prospect_origin` (`quote`, `manual`, `import`), `prospect_last_activity_on` (date, tenant time zone), `retention_extended_until` (date). Kept in CRM; the Quotes module only calls a CRM contract.
- Minimal data at quick add: name, contact e-mail, country, "business or private" (default business and seller country), optional contact name, optional VAT ID, optional address. Defaults for currency, document language, payment days, e-invoice format come from tenant settings. A minimal tax profile is stored (status and country) because the quote needs a tax case. The address becomes mandatory only when the quote is sent, as today (`customer_address` problem), and the form offers the address fields right at that moment.
- New CRM contract method `CompanyDirectory::startProspect(array $data, User $actor): string` and `convertProspect(string $id, User $actor): void`. Quotes calls only the contract, never a CRM table. A new permission `crm.prospects.create` allows creating prospects only (no edit of customers, no tax override); `quotes.create` users get it by default role mapping.

Duplicate protection
- Before saving: exact match on normalized e-mail (`email_normalized`) or VAT ID blocks creation and offers "use existing". Match on name (case and spacing insensitive, legal forms stripped) gives a soft warning with a list. Extends `Directory::find()`.
- Merge of two records (later release) keeps the older number; out of scope here, added to backlog.

Flow
1. New quote dialog: search box over all active companies; if nothing fits, one action "New prospect" opens the quick add in the same dialog. Title defaults to "Quote for {name}". No first-company preselection.
2. Quote is written and sent as today. Recipients: the prospect contact is preselected; extra typed addresses are allowed (GAP-Q-02).
3. The sealed snapshot contains the buyer data as at sending (already so). Later edits of the prospect never change a sent quote.
4. Accept (by link or entered by a user): the decision sets the company to `customer` automatically when setting `quotes.convert_prospect_on_accept` is on (default on), else a button "Make customer" shows on the quote. An audit entry `crm.prospect.converted` records quote, version and actor (or "customer through link").
5. Before the first project or invoice from that customer, the app shows a completeness check (address, tax profile confirmed, e-invoice format, payment days). If the tax profile differs from the buyer data sealed in the quote, a warning shows both. The invoice always uses the tax case computed at issue, never the quote's figure.
6. Declined or expired: the prospect stays a prospect and its retention clock runs.

GDPR and retention
- Legal basis for the data is a request for an offer (pre-contract measures); the legal text and the wording of the information notice are for the owner's lawyer to confirm. Collect only what the quote needs (data minimization).
- Setting `crm.prospect_retention_months`, default 12, range 1 to 60, counted from `prospect_last_activity_on` (last quote sent, decided, or manual touch). A daily job (own command, tenant by tenant, tenant time zone) finds prospects with no accepted quote, no invoice, no open quote.
- 30 days before the end the owner gets a notification with "keep" (sets `retention_extended_until`) or "erase now".
- Erasure: contacts, address and tax profile are deleted; the company row is kept (restrict foreign keys) and renamed "Former prospect C-00123" with kind `prospect`, status `archived`. Audit log keeps the number and the fact only, no personal data.
- Sealed quote snapshots hold the buyer data. They are immutable by project rule, so there are two options for the sealed copy of a never-accepted quote: (a) keep it for the commercial correspondence period of the country pack; (b) replace the buyer block by a redaction record that keeps the content hash chain verifiable. This needs a decision of the owner with `finance-tax-expert` and a lawyer before the job may touch snapshots. Until then the job redacts the live CRM data only and lists affected quotes in its report. Open decision D-1.
- Right of access, export and erasure requests (NFR-SEC-08) include prospects. No third-party requests, no tracking in the shared link page, no marketing use of prospect data.
- Imports and exports mark prospects clearly; DATEV or accounting exports never include prospects.

Numbering
- Quote number is taken at creation from the `quote` sequence exactly as today; discarding an unsent v1 does not reuse it. Creating or converting a prospect touches no document sequence. Invoice numbering (gapless) is unaffected; an invoice for a company of kind `prospect` is refused until it is converted.

Money, tax and time
- Tax case on the quote comes from `Basis::tax` with the prospect's minimal profile. EU business without a VAT ID gets no reverse charge and shows the reason; private customers need gross prices (existing `customer_tax` and `private_options` problems stay).
- Retention months and reminder dates use the tenant time zone; end of month rules (a prospect created on 31.08 plus 6 months) are tested, as are DST changes.
- Finance review mandatory for the tax defaults and the conversion check.

Security
- Tenant scope on every query, cross-tenant tests for dedupe and conversion, policy `crm.prospects.create`, throttle on quick add (30 per minute), e-mail validated by the existing normalizer, no existence leak across tenants, audit entries without personal data, REST parity: `POST /api/v1/quotes` accepts exactly one of `company_id` or `prospect {name, email, country_code, tax_status, vat_id?}`; OpenAPI 3.1 updated.
- Security review by `security-engineer`, independent of the author (new permission, public link behavior unchanged).

i18n and UX
- All strings in `en` and `bs` in the same commit; names, e-mail and VAT ID with bidi isolation; logical CSS only.
- UX target check: new quote for a new person in at most 3 interactions after opening the dialog (type name and e-mail, confirm the preselected business/private and country, save). Existing flows keep their budgets.

Estimate: about 22 ideal hours (CRM contract and permission 5, quote dialog and API 5, conversion and checks 4, retention job and notices 5, tests, review, docs 3). Splitting for delivery: slice 1 quick add and send (Must), slice 2 conversion, slice 3 retention job and notices (must ship together with slice 1 in any release that stores prospects, because collecting data without a purge is not acceptable).

### 4.3 Open decisions for the product owner

| ID | Decision | Proposal |
|---|---|---|
| D-1 | What happens to the sealed snapshot of a never-accepted quote after the retention period | Keep for the commercial correspondence period, redact after; confirm with lawyer and accountant |
| D-2 | Default retention months | 12 |
| D-3 | Convert on acceptance automatically | Yes, setting per tenant |
| D-4 | Edition of manual reminders (GAP-I-10) | Community gets one manual reminder; levels, fees and interest stay in `Dunning` (Enterprise) |
| D-5 | Release for the Must items | Slice 1 of GAP-Q-01 with GAP-Q-02 and GAP-Q-03 first, then GAP-I-01, I-03 and Q-04, then GAP-I-02, Q-05 (finance review needs time) |

## 5. Stories for the top 8 gaps

Format follows `docs/stories/0.9`. IDs are proposed; the final S-numbers are assigned when the stories enter a release folder. All: Community, reviewers qa, security where noted, finance-tax where noted. DoD checks: tests first for money, i18n en and bs, REST and OpenAPI parity, permission and tenant scope, accessibility, audit entry.

### GS-01 Quote to a prospect (GAP-Q-01)

| Field | Value |
|---|---|
| Persona | Sales person with `quotes.create` |
| Priority | Must |
| Estimate | 22 h (build 12, tests 7, review and docs 3) |
| Dependencies | S-0995, S-0939 (CRM), S-0997 |
| Modules | quotes, crm, core (permissions, notifications) |
| Reviewers | finance-tax, security, qa, i18n |

Story: As a sales person, I want to send a quote to somebody who is not yet in the customer list by typing only name and e-mail, so that I can answer a request in minutes and the person becomes a customer when they accept.

```gherkin
Scenario: Quick add in the quote dialog
  Given I have the permission "crm.prospects.create" and no company named "Nordlicht Studio" exists
  When I open "New quote", search "Nordlicht" and choose "New prospect"
  And I enter name "Nordlicht Studio", e-mail "info@nordlicht.example", country "DE", type "business"
  And I save
  Then a company of kind "prospect" with a number from the company series exists
  And the quote Q-2026-xxx is a draft for that company
  And the title is "Quote for Nordlicht Studio"
  And this took at most 3 interactions after the dialog opened

Scenario: Duplicate by e-mail is blocked
  Given a contact with e-mail "info@nordlicht.example" exists at company "Nordlicht Studio"
  When I try to add a new prospect with that e-mail
  Then no company is created
  And I am offered "Use Nordlicht Studio"

Scenario: Similar name is only a warning
  Given a company "Nordlicht Studio GmbH" exists
  When I add a prospect "Nordlicht Studio"
  Then I see the existing company in a list and may still create the prospect

Scenario: Address is asked when sending
  Given a draft quote for a prospect without an address
  When I press Send
  Then I see the address fields and the problem "customer address missing"
  And the quote is not sealed until the address is saved

Scenario: Tax case is shown with its reason
  Given a prospect of type "business" in an EU country without a VAT ID
  When I look at the preview
  Then the tax is shown with the case "no reverse charge, VAT ID missing"

Scenario: Acceptance converts the prospect
  Given a sent quote for a prospect and the setting "convert on accept" is on
  When the customer accepts through the link
  Then the company kind becomes "customer" with the same id and number
  And the audit log has "crm.prospect.converted" with quote, version and "through link"
  And the decision on the quote and the sealed snapshot are unchanged

Scenario: Invoice is refused for an unconverted prospect
  Given a company of kind "prospect"
  When somebody creates an invoice draft for it
  Then the answer is "convert to customer first"

Scenario: No cross-tenant effect
  Given tenant B has a contact with the same e-mail
  When tenant A adds the prospect
  Then no match is shown and nothing of tenant B is read

Scenario: API parity
  When a client posts a quote with a "prospect" object and no company_id
  Then the same prospect and quote are created and the schema is in the OpenAPI document
```

### GS-02 Prospect retention and erasure (part of GAP-Q-01, shipped with GS-01)

| Field | Value |
|---|---|
| Persona | Owner or data protection contact of the tenant |
| Priority | Must (not releasable without it) |
| Estimate | 8 h (build 4, tests 3, review and docs 1) |
| Dependencies | GS-01 |
| Modules | crm, core (jobs, notifications, GDPR tools) |
| Reviewers | security, qa, finance-tax |

Story: As the owner, I want data of prospects who never ordered to be removed after a period I set, so that we hold no personal data without a reason.

```gherkin
Scenario: Notice before erasure
  Given retention is 12 months and a prospect has had no activity for 11 months
  When the daily job runs in the tenant time zone
  Then the owner gets one notification with "keep" and "erase now"

Scenario: Erasure keeps references intact
  Given a prospect with a declined quote and no invoice, 12 months without activity
  When the job runs
  Then contacts, address and tax profile are deleted
  And the company is renamed "Former prospect C-00123" and archived
  And the quote and its number remain, the audit entry holds no personal data

Scenario: Open quote or invoice protects the record
  Given a prospect with a sent quote still valid
  Then the job does not touch it

Scenario: Keep
  When the owner chooses "keep until 31.12.2027"
  Then the job skips the prospect until that date

Scenario: Month end and DST
  Given a prospect created on 31.08 with 6 months retention and a clock change in between
  Then the end date is the last day of February and the job runs on the right local day
```

### GS-03 Send options for quotes (GAP-Q-02)

| Field | Value |
|---|---|
| Persona | Sales person with `quotes.send` |
| Priority | Must |
| Estimate | 12 h |
| Dependencies | S-0997, GS-01 |
| Modules | quotes |
| Reviewers | security, qa, i18n |

Story: As a sales person, I want to choose recipients freely, add cc and bcc and write my own message, so that the quote reaches the right people with a personal note.

```gherkin
Scenario: Typed recipient
  Given a draft quote without problems
  When I type "buyer@nordlicht.example" as recipient and send
  Then the address is validated, a delivery is queued and the address is stored as a contact of the prospect when I tick "save as contact"

Scenario: Own text
  When I change subject and message with placeholders {number}, {title}, {seller}
  Then the mail uses my text in the document language, the link and the PDF are still added
  And the text is stored with the delivery

Scenario: Cc and bcc
  When I add cc "boss@firm.example" and bcc "me@firm.example"
  Then each address gets the mail and the PDF, and a personal link is made only for each To recipient, so a decision always shows who it came through
  And cc and bcc recipients get the PDF without an accept link

Scenario: Limits and abuse
  Given I send more than 10 recipients or more than 20 sends per minute
  Then the request is refused with a readable message

Scenario: Invalid address
  When I enter "not-an-address"
  Then I see an error at that field and nothing is sent

Scenario: Sealed content is unchanged
  Then own message text never changes the sealed quote or its hash
```

### GS-04 Duplicate a quote (GAP-Q-03)

| Field | Value |
|---|---|
| Persona | Sales person with `quotes.create` |
| Priority | Must |
| Estimate | 5 h |
| Dependencies | S-0995, GS-01 |
| Modules | quotes |
| Reviewers | finance-tax, qa |

Story: As a sales person, I want to start a new quote from an existing one, for the same or another customer, so that I do not retype similar offers.

```gherkin
Scenario: Duplicate for the same customer
  Given quote Q-2026-014 v2 in any status
  When I choose "Duplicate"
  Then a new draft with a new number is created with the lines, texts and discounts of the latest version
  And the validity date is today plus the default days

Scenario: Other customer with the same currency
  When I pick another company with the same currency
  Then the draft is created for it and customer-specific texts are kept

Scenario: Other currency is refused
  When the other customer uses a different currency
  Then I am told the currency differs and no draft is created

Scenario: Costs
  Given I lack "rates.view_cost"
  Then costs are copied only for lines whose role rate stays unchanged, never shown to me

Scenario: Alternatives and chosen options
  Then "chosen" flags and decisions are not copied; options and alternatives keep their choice type
```

### GS-05 Search, filters and export on quote and invoice lists (GAP-Q-04 and GAP-I-03)

| Field | Value |
|---|---|
| Persona | Sales person, accountant |
| Priority | Must |
| Estimate | 14 h |
| Dependencies | S-0995, S-0961 |
| Modules | quotes, invoices, core (list component) |
| Reviewers | qa, security |

Story: As a user, I want to find documents by text, status, customer and period and export what I see, so that I can answer "what is open for customer X" at once.

```gherkin
Scenario: Search
  When I type "Nordlicht" in the search box of either list
  Then rows whose number, title or customer match are shown, results stay inside my tenant

Scenario: Filters combine
  When I choose status "sent", validity "next 14 days" and customer "Nordlicht Studio"
  Then only matching quotes are shown and the filter is in the URL for sharing and bookmarks

Scenario: Overdue invoices
  When I choose "overdue"
  Then only finalized invoices with an open amount and a due date before today in the tenant time zone are shown

Scenario: Sort
  When I click the column "net"
  Then the list is sorted by amount in minor units, stable for equal values

Scenario: Export
  When I press "Export CSV"
  Then I get the filtered rows with amounts in minor units and ISO dates, cells starting with = + - @ are neutralized, the export is audited
  And the action needs the list permission and is throttled

Scenario: Paging and empty result
  Then paging keeps the filters and an empty result shows a message with "clear filters"

Scenario: API parity
  Then the same query parameters work on GET /api/v1/quotes and GET /api/v1/invoices
```

### GS-06 Invoice from an accepted quote (GAP-Q-05)

| Field | Value |
|---|---|
| Persona | Project lead or accountant with `invoices.create` and `quotes.convert` |
| Priority | Must |
| Estimate | 20 h (build 9, tests 8, review and docs 3) |
| Dependencies | S-0997, S-0962, S-0963, GS-01 |
| Modules | quotes, invoices (through a contract, no table access) |
| Reviewers | finance-tax (mandatory), qa (mandatory), security |

Story: As a project lead, I want an invoice draft from an accepted quote without creating a project, so that one-off work can be billed at once with the agreed lines.

```gherkin
Scenario: Draft from the accepted version
  Given an accepted quote with included lines, a chosen optional line and a 5 % total discount
  When I choose "Create invoice"
  Then a draft invoice for the same company has the counted lines, the same discount and the quote number as reference
  And the net of the draft equals the accepted net_minor of the quote
  And I confirm once before the draft is created

Scenario: Tax is computed at issue
  Then the draft shows tax computed by the tax engine for today, not the figure of the quote
  And a notice shows when the tax case differs from the one on the quote

Scenario: Not twice
  Given an invoice was already created from this quote
  Then the button shows the invoice and a second full invoice is refused; a partial one is a down payment (GAP-I-05)

Scenario: Prospect must be a customer
  Given the accepted quote's company was converted on acceptance
  Then the draft can be created; if not converted, the app asks to convert first

Scenario: Quote with project
  Given the project was created from the quote
  Then the invoice offers only lines not billed by time (fixed, material, license), hours are billed from booked time

Scenario: Rounding
  Given lines with quantities like 2.5 and prices like 33.3333
  Then every line is rounded once, the discount once on the sum, and the totals equal the quote to the minor unit, covered by tests

Scenario: Permissions and audit
  Then both permissions are required, the action is audited, and a user without them gets 403
```

### GS-07 Intro, closing and internal note on invoices (GAP-I-01)

| Field | Value |
|---|---|
| Persona | Accountant with `invoices.create` |
| Priority | Must |
| Estimate | 6 h |
| Dependencies | S-0961, S-0962 |
| Modules | invoices |
| Reviewers | qa, i18n |

Story: As an accountant, I want a personal opening and closing text and an internal note on an invoice, so that invoices read like a business letter and the team has context.

```gherkin
Scenario: Texts on the draft
  When I enter an intro and a closing text of up to 5000 characters
  Then both show on the PDF, in the DOCX and in the e-invoice note field (BT-22) where the format allows it

Scenario: Defaults
  Given the settings "invoices.intro" and "invoices.closing"
  Then new drafts start with them and I can change them per invoice

Scenario: Sealed on issue
  When I issue the invoice
  Then the texts are part of the snapshot and the content hash, and cannot change afterwards

Scenario: Internal note
  Then the note is never printed, never in the snapshot or e-invoice, shown only to users with "invoices.view", and may be edited after issue with an audit entry

Scenario: Escaping and direction
  Then texts are escaped in HTML and PDF, and render right to left when the document language needs it

Scenario: Copy
  When I copy or correct an invoice
  Then the texts are copied, the internal note too
```

### GS-08 Discounts on invoices (GAP-I-02)

| Field | Value |
|---|---|
| Persona | Accountant with `invoices.create` |
| Priority | Must |
| Estimate | 14 h (build 5, tests 7, review and docs 2) |
| Dependencies | S-0962, S-0963, e-invoicing stories E10 |
| Modules | invoices |
| Reviewers | finance-tax (mandatory), qa (mandatory) |

Story: As an accountant, I want a discount per line and on the total, so that agreed price reductions show correctly and the tax stays right.

```gherkin
Scenario: Line discount
  Given a line 10 pieces at 19.99 with 10 % discount
  Then the line net is rounded once to the minor unit and the document shows price, discount and net

Scenario: Total discount over two tax rates
  Given lines with 19 % and 7 % and a 5 % total discount
  Then the discount is rounded once on the sum and split over the tax groups by the largest remainder
  And net, tax and gross add up to the minor unit

Scenario: E-invoice
  Then discounts are exported as allowances (document level BG-20, line level BG-27) and the file validates against EN 16931

Scenario: Credit note and cancellation
  When I credit a discounted line
  Then the credited amount is calculated on the discounted net, and a cancellation reverses every figure exactly

Scenario: Limits
  Then a discount above 100 % or a negative total is refused with a message at the field

Scenario: Copy from quote
  Then discounts of a quote carry over to the invoice draft unchanged (GS-06)

Scenario: Reverse charge and exempt
  Then the discount reduces the base and no tax is shown, tests cover each tax case
```

### GS-09 Send options for invoices (GAP-I-04)

| Field | Value |
|---|---|
| Persona | Accountant with `invoices.finalize` |
| Priority | Must |
| Estimate | 9 h |
| Dependencies | S-0966, GS-03 (shared mail form) |
| Modules | invoices, core (mail form) |
| Reviewers | security, qa, i18n |

Story: As an accountant, I want to send an invoice to any address, with cc and bcc and my own message, so that it reaches the person who pays.

```gherkin
Scenario: Typed recipient
  Given an issued invoice
  When I enter "ap@client.example" and send
  Then a delivery is queued, the sealed PDF and XML are attached unchanged and the send is audited

Scenario: Default recipients
  Then contacts flagged "invoice recipient" are preselected

Scenario: Own text and attachments
  When I write my own message and add a timesheet file of up to 10 MB with an allowed type
  Then it is sent as an extra attachment, never mixed into the sealed archive

Scenario: Not for drafts
  Given a draft invoice
  Then sending is refused

Scenario: Failure
  Given the mail server is down
  Then the delivery shows "failed" with a retry button and nothing is marked as sent

Scenario: Limits
  Then at most 10 recipients and 20 sends per minute, larger or forbidden attachment types are refused
```

## 6. Suggested order and effect on the plan

1. Next weekly release: GS-01 with GS-02 (never ship collection without purge), GS-03, GS-04. About 47 h. Answers the product owner's request.
2. Following release: GS-05, GS-07, GS-09 (about 29 h), then GS-08 and GS-06 (34 h, finance and QA review needs a full cycle).
3. Cuts if time is short, in this order: GS-09 attachments, GS-05 saved filters and API parity (keep search and status filter), GS-04. Never cut GS-02 or the finance tests of GS-06 and GS-08.
4. Backlog entries to add after approval: GAP-Q-06 to Q-19 and GAP-I-05 to I-17 as one line each (BL-079 already covers parts of Q-06 to Q-09, Q-16); merge of duplicate companies; quote approval workflow (PRD-WF-03).
5. PRD to update after approval: PRD-QUO-01 (prospects, send options, duplicate), PRD-CRM-05 (prospect timeline), PRD-INV-13 (send options), new requirement for prospect retention; roadmap unchanged until the owner confirms the release for the Must items.

## 7. Method and limits

Read: `modules/Quotes` (domain, controller, routes, migration, form, list), `modules/Invoices` (routes, controller, domain `Invoices`, migration, lines editor, list, designs), `modules/Crm` (`Company`, `Directory`, `CompanyInput`, contract), `ee/modules/Dunning` (existence only), PRD sections 5.2, 5.7, 5.8, backlog and story epic E15. Not run: the application, tests and screens; statements about behavior come from code and are to be confirmed in review. Not checked: legal wording on retention, which needs the owner's lawyer and accountant.
