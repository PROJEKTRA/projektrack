# Threat model: Invoices

| Field | Value |
|---|---|
| Module key | `invoices` |
| Edition | Community |
| Version of this model | 2 |
| Last updated | 25.12.2026 |
| Authors | backend-engineer |
| Independent reviewer | security-engineer |
| Status | Draft |
| Related ADRs and stories | ADR-0004, ADR-0006, ADR-0008, docs/stories/0.9/E09-invoicing-tax.md (S-0960 to S-0966), docs/stories/0.9/E10-e-invoicing.md (S-0968 to S-0972), BL-034, BL-035, BL-036, BL-038 |

Rules: synthetic examples only; every threat has an owner, a mitigation that links to a control in `docs/security/security-baseline.md`, and a test or review gate that verifies it. Open high risks block the milestone.

This model describes the code of `modules/Invoices` as it was on 08.12.2026, before the 0.9.3 work on time, rates, invoices and credit notes; threats of credit notes that are being reworked are marked "Open: being reworked in BL-036 credit notes". Down payment and final invoices (S-0967) are not built and not covered.

---

## 1. Scope and assets

- What the module does: a finance user drafts an invoice with free lines, from approved time of a project, or from an approved service report version. Finalizing asks for the password again, compares the gross amount the person saw, takes the next gapless number of the tenant in the same transaction, seals the content as canonical JSON with a SHA-256 hash, writes the e-invoice XML (ZUGFeRD or XRechnung CII/UBL) into the sealed content and stores the PDF and the XML unchanged on the private disk with their hash and retention end. An issued invoice is never changed or deleted: it is cancelled by a document of its own, credited in parts by credit notes, paid by payment entries (a wrong one is balanced by a negative one), mailed to known recipients of the customer and given a fiscal reference.
- In scope: `modules/Invoices` (web and API routes, `InvoiceController`, `InvoiceApiController`, `Invoices`, `Originals`, `Retention`, `EInvoice`, `SendInvoice`, `Seller`, `Drafts`, `ReportLinks`, console `projektrack:archive:verify`, tables `invoices`, `invoice_lines`, `invoice_times`, `invoice_payments`, `invoice_deliveries`, `invoice_originals`), `App\Documents\Numbers` as far as invoices use it, seller data in Settings > Invoicing.
- Out of scope: tax rules of the country packs (`App\Domain\Tax`, ADR-0004 and its own review), rates and frozen values (`rates.md`), service reports (`service-reports.md`), license orders that draft invoices (`license-sale.md`), down payments (S-0967, not built).

| Asset | Classification | Why it matters |
|---|---|---|
| Issued invoices, cancellations and credit notes (`snapshot`, `content_hash`, amounts, number) | finance | Legal documents; must stay exactly as issued for the retention period. |
| Stored originals (PDF, XML) on the private disk and their `sha256` | finance | GoBD: the file as issued is what is served and kept (S-0972). |
| Number sequences per tenant and document type | finance | Gapless numbering is a legal duty. |
| Drafts and the time they hold (`invoice_times.active_key`) | finance | Decide what is billed; time must be billed once. |
| Payments (`invoice_payments`, `paid_minor`) and credits (`credited_minor`) | finance | Decide open items; a paid invoice triggers `InvoicePaid` (licensing). |
| Seller data (legal name, tax number, VAT ID, bank, IBAN, BIC, contact) | finance, internal | Printed on every invoice; a changed IBAN sends money elsewhere. |
| Customer billing data and invoice recipients (from CRM) | personal | Names and addresses on documents; recipients of mails. |
| Audit entries `invoices.*` | internal | Prove who drafted, issued, cancelled, credited, paid, sent and downloaded. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| Anonymous visitor | Untrusted | None. Module texts are served only after sign-in: see I-04. |
| Employee, external, project lead | Medium | None (403); a project lead sees a link to an invoice of a report only with `invoices.view` (`ReportLinks`). |
| Invoice viewer (`invoices.view`) | Medium, 2FA enforced | `GET /invoices`, `GET /invoices/{invoice}`, `/pdf`, `/xml`, `/confirm` |
| Biller (`invoices.create`) | High, 2FA enforced | `POST /invoices`, `/from-time`, `/from-report` (throttle 30/min), `PUT /invoices/{invoice}`, `DELETE /invoices/{invoice}` (drafts only) |
| Finance user (`invoices.finalize`, `invoices.cancel`, `invoices.tax_override`, `invoices.payments.record`) | High, 2FA enforced, password confirmed again for finalize, cancel, credit, fiscal reference (a draft takes the number without the password, by `PUT /invoices/{invoice}/draft-fiscal` and by the editor `PUT /invoices/{invoice}`; issuing still asks) | `POST /invoices/{invoice}/finalize`, `/cancel`, `/credit`, `/payments`, `/send` (throttle 20/min), `PUT /invoices/{invoice}/tax-case`, `/fiscal-reference` |
| Tenant admin (`core.settings.manage`) | High, password confirmed again | Settings > Invoicing (seller data, bank details, legal texts confirmed) |
| API client, scope `invoices:read` | Medium, token-bound, 2FA of the token user enforced | `GET /api/v1/invoices`, `/{invoice}`, `/{invoice}/preview`, `/{invoice}/pdf`, `/{invoice}/docx` (`invoices.view`) |
| API client, scope `invoices:write` | Medium, token-bound | `POST /api/v1/invoices`, `/from-time`, `/from-report` (throttle 30/min), `PUT` and `DELETE /api/v1/invoices/{invoice}`, `POST /{invoice}/copy`, `PUT /{invoice}/currency` (`invoices.create`); `POST /{invoice}/payments` (`invoices.payments.record`); `PUT /{invoice}/tax-case` (`invoices.tax_override`) |
| API client, scope `invoices:issue` (BL-075) | High, token-bound | `POST /api/v1/invoices/{invoice}/finalize` (with the `seen` hash of the preview), `/send` (`invoices.finalize`); `/cancel`, `/credit` (`invoices.cancel`); `/correct` (`invoices.cancel` and `invoices.create`); `PUT /{invoice}/fiscal-reference` (`invoices.finalize`) |
| Queue worker | Trusted | `SendInvoice` (encrypted payload: tenant id and delivery id) |
| Operator (CLI) | High | `projektrack:archive:verify`, `invoices` demo data command |
| Licensing, service reports | Trusted, same process | Contracts `InvoiceDrafts`, `ReportInvoices`; event `InvoicePaid` |
| Validator for e-invoices | Internal, optional | The KoSIT validator of the operator; receives the whole e-invoice before it is issued (S-1838) |
| Mail server | External | Receives the PDF (and the XML of an XRechnung) for known recipients |

## 3. Data flow diagram

```mermaid
flowchart LR
  B[Browser of the finance user] -- HTTPS, session, 2FA, password confirmed --> W[Web app: Invoices routes]
  A[API client] -- token, scopes invoices:read, invoices:write, invoices:issue --> W
  W -- TimeValues, ApprovedTime, ApprovedReports, CompanyDirectory --> M[Rates, Timesheets, Service reports, CRM]
  W --> DB[(invoices, lines, times, payments, deliveries, originals, number_sequences, audit log)]
  W --> F[(Private disk: invoices/tenant/random name)]
  W --> Q[[Queue: SendInvoice, encrypted]]
  Q --> J[Worker] -- SMTP --> X[Mail server of the operator]
  W -- InvoicePaid after commit --> L[Licensing]
```

Trust boundaries:
1. Browser to app: every route behind `web`, `auth`, `verified`, `module:invoices`, `permission:invoices.view` and a further `permission:` for each write; `RequirePassword` on finalize, cancel, credit, the fiscal reference route of an issued document and the confirm page (the draft route asks for none) (`modules/Invoices/Http/routes.php`). The editor of a draft also saves the fiscal reference, with `invoices.finalize` but no password: a draft only, issuing still asks for it and the number is part of the hash of what was seen.
2. API client to app: `auth:sanctum`, `GuardApiRequest`, one of `scope:invoices:read`, `scope:invoices:write`, `scope:invoices:issue` per route, the same permissions and throttles as the web route, `throttle:api-ip` and `throttle:api`. The API controller reads input with the helpers of the web controller and changes nothing itself: every change goes through `Invoices`. Instead of the fresh password, issuing needs the scope `invoices:issue`; a token is made only after a confirmation with a code (SEC-57), expires within a year and is revoked with a password change (BL-075).
3. Invoices to other modules: only through contracts (`TimeValues`, `ApprovedTime`, `ApprovedReports`, `CompanyDirectory`, `ProjectDirectory`) and the event `InvoicePaid`.
4. App to disk: originals under `invoices/<tenant>/<40 hex random>` on the private `local` disk, never served directly; read back only through `Originals` with a hash check.
5. App to mail server: only recipients marked to receive invoices in the CRM; the job carries ids only and is encrypted (`ShouldBeEncrypted`).
6. Tenant to tenant: every table carries `tenant_id` with `BelongsToTenant` and composite foreign keys.

## 4. Permissions and tenant scope

| Action | Permission | Field-level restrictions | Tenant scope enforced by | Negative test |
|---|---|---|---|---|
| List and see invoices, download PDF and XML | `invoices.view` | No PDF and no XML for drafts (404) | Global scope, `findOrFail` 404 | `modules/Invoices/tests/InvoiceTest.php` "is for finance roles, in their tenant", "renders the PDF of issued documents only" |
| Draft, change, discard a draft | `invoices.create` | Only drafts change or are discarded | Global scope; company, project and report checked inside the tenant | "never changes or deletes an issued invoice", "refuses wrong drafts"; `tests/Feature/Tenancy/CrossTenantHttpTest.php` "refuses ids of another tenant inside the input" |
| Draft from a service report (web and API) | `invoices.create` (API also scope `invoices:write`) | Only reports with amounts the person may see | Global scope, report locked | "drafts only from an approved, current report with amounts that the person may see, in the tenant", "drafts an invoice from a service report through the API" |
| Finalize | `invoices.finalize`, recent confirmation with a code | | Global scope, row lock | "asks for the password before issuing"; `tests/Feature/Auth/SignInSecurityTest.php` "asks for a recent confirmation on every sensitive route" |
| Cancel, credit | `invoices.cancel`, password confirmed | | Global scope, row lock | "cancels with a document of its own", "credits parts of lines with their tax, never more than is left" |
| Choose a tax case | `invoices.tax_override` | Only cases of the seller's country, reason of 20 to 500 characters | Global scope | "lets a person choose the tax case, with a reason and only of the country" |
| Record a payment | `invoices.payments.record` | | Global scope, row lock | "records payments up to the total" |
| Send, set fiscal reference | `invoices.finalize` (fiscal reference with password confirmed; on a draft also through the editor without it) | Recipients only from the CRM | Global scope | "mails issued invoices to known contacts only", "keeps the fiscal reference with a logged reason" |
| Change seller data | `core.settings.manage`, password confirmed | | Settings per tenant | `SignInSecurityTest.php` "asks for a recent confirmation on every sensitive route" (`admin.settings.update`) |
| Any route with an id of another tenant | none | | Global scope, 404 | `CrossTenantHttpTest.php` "answers every web address with an id of another tenant as missing and changes nothing" (issued invoice and draft), "answers every API address with an id of another tenant as missing and changes nothing", "lists nothing of another tenant" (`invoices`, `invoices?show=open`) |
| Any route without the role | none | | `permission:` middleware | `CrossTenantHttpTest.php` "refuses every module route a role does not hold and changes nothing"; `tests/Feature/Security/RouteAuthorizationTest.php` "covers every route with a permission check or an explicit access marker" |

## 5. STRIDE analysis

Rate likelihood (L) and impact (I) as 1 (low) to 3 (high); risk = L x I. Risk 6 or higher is high. "Baseline" means `docs/security/security-baseline.md`.

| ID | Category | Threat (attacker, entry point, asset) | L | I | Risk | Mitigation (baseline control) | Verification (test, CI job, review) | Owner | Status |
|---|---|---|---|---|---|---|---|---|---|
| S-01 | Spoofing | A stolen session issues, cancels or credits invoices or changes the fiscal reference. | 1 | 3 | 3 | 2FA enforced for every `invoices.*` and `tax.*` permission (`TwoFactorRequirement::SENSITIVE_PREFIXES`); `RequirePassword` on finalize, cancel, credit and the fiscal reference of an issued document (on drafts the editor saves it without the password, like lines and prices: finding R16-SEC-14; baseline section 2 "Re-authentication", section 1.1 rows "Multi-factor", "Re-authentication"). | `tests/Feature/Auth/EnforcedTwoFactorTest.php` "treats money, permissions and licensing as sensitive"; `SignInSecurityTest.php` "asks for a recent confirmation on every sensitive route" (finalize, cancel, fiscal; credit is not in its list); `InvoiceTest.php` "asks for the password before issuing" | backend-engineer | Mitigated |
| S-02 | Spoofing | A stolen session records payments or negative payments (money returned), so that open items or the `InvoicePaid` event are wrong. | 1 | 2 | 2 | 2FA enforced; every payment is audited with the amount and the person; payments never change or are deleted. The payments route does not ask for the password again (baseline section 2). | "records payments up to the total", "does not cancel a paid invoice before its payment is reversed" | backend-engineer | Partly mitigated, open (section 8) |
| T-01 | Tampering | An issued invoice, its lines or amounts are changed or deleted through the app. | 1 | 3 | 3 | Model guards: after finalizing only `status`, `paid_minor`, `credited_minor`, `fiscal_reference`, `report_active_key` change; never back to draft; lines and payments refuse change; drafts only are changed or discarded; foreign keys of the originals refuse deleting an issued invoice in the database (baseline section 1.1 row "Finance integrity"). | "never changes or deletes an issued invoice", "keeps an issued invoice in the database itself", "refuses a change of an issued invoice and offers to cancel it" (`InvoiceStoryTest.php`) | backend-engineer | Mitigated |
| T-02 | Tampering | Someone with write access to the database changes the snapshot of an issued invoice. | 1 | 3 | 3 | `Invoice::content()` checks the snapshot against `content_hash` on every read and refuses; the hash is in the audit entry `invoices.finalized` of the HMAC hash chain (baseline section 8.2). Changing snapshot and hash together is found only by comparing with the audit entry; no job does this yet. | "never changes or deletes an issued invoice" (snapshot changed behind the app); "seals issued documents with the SHA-256 hash of what was issued, XML included, and audits it" (`InvoiceStoryTest.php`) | backend-engineer | Partly mitigated, open (section 8) |
| T-03 | Tampering | A stored original (PDF or XML) is changed or removed on the disk. | 1 | 3 | 3 | SHA-256 checked on every read; a mismatch refuses the download; `projektrack:archive:verify` checks every file and exits non-zero; originals refuse change and deletion before their retention end (baseline section 1.1 row "Finance integrity", section 5 "Uploads"). | `ArchiveTest.php` "serves exactly the stored bytes on every download, also after the template changed", "reports a file whose hash does not match and a missing file, with an exit code", "refuses to delete or change an original before the end of its retention, also with the tenant" | backend-engineer | Mitigated |
| T-04 | Tampering | A draft changes between what the person saw and what is issued. | 2 | 2 | 4 | Finalize compares the gross amount the person saw (`gross_minor`) and runs on the locked row. Comparing a hash of everything seen, not only the total, is open (BL-035). | "never issues what the person did not see" | backend-engineer | Partly mitigated, open (BL-035) |
| T-05 | Tampering | The same approved time or service report version is billed twice. | 2 | 3 | 6 | `invoice_times.active_key` and `invoices.report_active_key` are unique per tenant; the report is locked while drafting; a cancelled invoice and a discarded draft give the time back; a concurrent draft gets a message, not a second bill (baseline section 1.1 row "Finance integrity"). | "bills approved time once, by package and rate", "puts a report version into one invoice only and its time into one draft only", "shows a message, not an error page, when another draft takes the same time at the same moment", "frees the report version when its invoice is cancelled, so it can be invoiced again" | backend-engineer | Mitigated |
| T-06 | Tampering | Mass assignment of `net_minor`, `status`, `number` or `tenant_id` through the line editor or forms. | 1 | 3 | 3 | Lines are validated as `array:description,quantity,unit,unit_price,rate_class`, amounts computed on the server with `Amount::line`; status, number and amounts come only from `Invoices` (baseline section 1.1 row "Input validation"). | "refuses wrong drafts" (`net_minor` refused) | backend-engineer | Mitigated |
| T-07 | Tampering | Payments above the total or below zero; credits above what a line, a tax group or the invoice holds. | 1 | 3 | 3 | `Invoices::pay` refuses zero, more than the open total and a negative sum; `Invoices::credit` limits per line, per tax group and per invoice and rounds the tax of all notes once. | "records payments up to the total", "credits parts of lines with their tax, never more than is left", "never credits more than a tax group holds, whatever was paid", "never credits more than the invoice when a tax group is negative", "returns exactly the tax that was charged over many small notes" | backend-engineer | Mitigated |
| T-08 | Tampering | Credit notes: written as e-invoice type 384 instead of 381, a wrong credit note cannot be taken back, and a fully credited invoice has no status of its own. | 2 | 2 | 4 | Credit notes are sealed, numbered and audited like other documents (baseline section 1.1 row "Finance integrity"). | "numbers cancellations and credit notes in one sequence without gaps", "credits reverse charge without tax and in its category" | backend-engineer | Open: being reworked in BL-036 credit notes |
| T-09 | Tampering | A tax case is chosen to avoid VAT. | 1 | 3 | 3 | Only cases of the seller's country, only on drafts, with a reason; the rules' own case is kept in the audit entry and in the sealed content (`override.original`) (baseline section 1.1 row "Finance integrity"). | "lets a person choose the tax case, with a reason and only of the country", "never lets a person choose VAT for a seller who may not charge it" | finance-tax-expert | Mitigated |
| T-10 | Tampering | Seller bank details (IBAN) are changed to another account. | 1 | 3 | 3 | Settings need `core.settings.manage` and a confirmed password; the change is audited (`settings.changed`); issued invoices keep the seller data they were sealed with (baseline section 2 "Re-authentication": changing bank or tax details). | `SignInSecurityTest.php` "asks for a recent confirmation on every sensitive route" (`admin.settings.update`); `InvoiceTest.php` "keeps issued content when customer, seller or texts change" | backend-engineer | Mitigated |
| T-11 | Tampering | Text in lines or names breaks the e-invoice XML or the PDF. | 1 | 2 | 2 | XML built with DOM text nodes, characters XML does not know dropped, the result validated against the EN 16931 schema before sealing, external entities not loaded (`LIBXML_NONET`); Blade escapes output (baseline section 1.1 rows "Output encoding", "Injection"). | "never seals an e-invoice that fails the schema, and says so in the language of the person" (`InvoiceStoryTest.php`); `EInvoiceSamplesTest.php` "writes samples for the official validators" | backend-engineer | Mitigated |
| R-01 | Repudiation | A person denies having drafted, changed, discarded, issued, cancelled, credited, paid, sent, downloaded or changed the fiscal reference. | 1 | 2 | 2 | Audit entries `invoices.drafted`, `draft_changed`, `discarded`, `finalized` (with hash), `cancelled`, `credited`, `tax_overridden`, `payment_recorded`, `sent`, `downloaded`, `archived`, `fiscal_reference` (with old and new value and reason) in the hash-chained audit log; `finalized_by` and `recorded_by` on the rows (baseline section 8). | "seals issued documents with the SHA-256 hash of what was issued, XML included, and audits it", "keeps the fiscal reference with a logged reason", "mails issued invoices to known contacts only" (`invoices.sent`), `ArchiveTest.php` "stores the issued PDF unchanged with its SHA-256 hash, the retention end and an audit entry" | backend-engineer | Mitigated |
| R-02 | Repudiation | `GET /invoices/{invoice}/pdf` and `/xml` write an audit entry on a GET without a CSRF token: a link on another site, followed by a signed-in user, writes a false `invoices.downloaded` entry. The file cannot be read by the other site. | 1 | 1 | 1 | `SameSite=Lax` cookies, 2FA, throttle 60/min (baseline section 5, section 1.1 row "CSRF"). | Review | backend-engineer | Accepted |
| I-01 | Information disclosure | Invoices of another tenant are listed, read, downloaded or drafted from by id. | 1 | 3 | 3 | Tenant global scope, `findOrFail` 404, composite foreign keys, originals in a folder per tenant (baseline section 3, section 1.1 row "Tenant isolation"). | `CrossTenantHttpTest.php` "answers every web address with an id of another tenant as missing and changes nothing", "answers every API address with an id of another tenant as missing and changes nothing", "lists nothing of another tenant"; `InvoiceTest.php` "is for finance roles, in their tenant"; `ArchiveTest.php` "keeps the originals of each tenant to itself" | backend-engineer | Mitigated |
| I-02 | Information disclosure | Invoice files leak through caches, URLs, the web root or a draft that looks like an invoice. | 1 | 2 | 2 | Downloads are attachments with `Cache-Control: private, no-store` and the global no-index headers; originals on the private disk under a random name; no PDF and no XML for drafts (baseline section 4 "Caching", section 6 INV-01). | "renders the PDF of issued documents only" (404 for a draft, `X-Robots-Tag` noindex) | backend-engineer | Mitigated |
| I-03 | Information disclosure | The mail job or its log carries customer data or the document. | 1 | 2 | 2 | `SendInvoice` carries only tenant id and delivery id and is encrypted; the PDF is read from the original when the job runs; mails escape markdown in seller name and number (baseline section 4 "Logs"). | Code review; "mails the stored original" (`ArchiveTest.php`) | backend-engineer | Mitigated |
| I-04 | Information disclosure | Texts of the module (`invoices:*` in the lang catalogs) are in the public string bundle `GET /strings/{chain}/{version}.json`, which answers without a session and tells which modules exist. | 2 | 1 | 2 | The public bundle holds core texts only; module texts are served only after sign-in from `GET /strings/signed-in/{chain}/{version}.json` (`auth`, BL-033, baseline section 6, INV-09). | `tests/Feature/I18n/StringsTest.php` "serves the texts of the modules only after sign-in" | backend-engineer | Mitigated |
| I-05 | Information disclosure | A project lead sees amounts through a service report or the link to its invoice. | 1 | 2 | 2 | `ReportLinks` shows invoice links only with `invoices.view`; reports show amounts only with their own right. | "lets project leads report hours of their project, never amounts" | backend-engineer | Mitigated |
| D-01 | Denial of service | Very large lines or totals end in a server error or an overflow. | 1 | 2 | 2 | At most 200 lines, amounts at most `Amount::MAX_MINOR`, sums in `BigInteger`, refused with a message (QA-07) (baseline section 1.1 row "Input validation"). | "refuses invoice amounts beyond what a line and a total hold, never a server error (QA-07)", "bills quantities, prices and hours above 99999 exactly and refuses what no line can hold (QA-07)", "refuses a report whose lines are more than an invoice holds, never a server error (QA-07)" | backend-engineer | Mitigated |
| D-02 | Denial of service | Mail flood to customer contacts through `send`. | 1 | 1 | 1 | Only known invoice recipients, at most 10 per request, `throttle:20,1`, queued. | "mails issued invoices to known contacts only" | backend-engineer | Accepted |
| D-03 | Denial of service | A draft from time over a very long period, or many PDF downloads (each writes an audit entry). | 1 | 1 | 1 | Billers only; downloads throttled at 60/min. The period of a draft from time is not capped. | Review | backend-engineer | Accepted |
| E-01 | Elevation of privilege | An employee, external person or project lead reaches an invoice route, or a viewer issues, cancels or pays. | 1 | 3 | 3 | `permission:invoices.view` on the group and a further permission on each write (baseline section 3, section 1.1 row "Deny by default"). | `CrossTenantHttpTest.php` "refuses every module route a role does not hold and changes nothing"; `RouteAuthorizationTest.php` "covers every route with a permission check or an explicit access marker"; `InvoiceTest.php` "is for finance roles, in their tenant" | backend-engineer | Mitigated |
| E-02 | Elevation of privilege | An API token drafts, changes, issues, cancels, credits, pays or sends invoices without the right scope or permission. | 1 | 3 | 3 | `GuardApiRequest`; three scopes, so a read or write token never issues and an issue token never reads or changes drafts; the permissions of the web routes on every API route; tokens bound to their tenant (baseline section 2 "API tokens"). | "drafts an invoice from a service report through the API"; `InvoiceApiTest.php` "keeps every scope to its own operations", "holds the permissions of the web routes behind every scope", "finds no invoice of another tenant and changes nothing there"; `CrossTenantHttpTest.php` "never accepts the token of one tenant at another" | backend-engineer | Mitigated |
| E-04 | Elevation of privilege | A stolen token with `invoices:issue` issues, cancels or corrects invoices without the fresh password the screen asks (BL-075). | 1 | 3 | 3 | The scope is chosen on purpose when the token is made, behind a confirmed password and a current authenticator code, and the owner is mailed (BL-076); a token with an `:issue` scope lives 30 days at most and is revoked with a password change; finalize needs the `seen` hash of the current preview and refuses a stale one; every action is audited with the token user, the token id and the address. | `InvoiceApiTest.php` "names the token and the address ...", "keeps a token that may issue invoices for 30 days at most", "issues a draft only with the seen hash of its current preview", "never changes or deletes an issued invoice over the API"; independent security review at ASVS L3 | backend-engineer | Partly mitigated, open (section 8) |
| E-03 | Elevation of privilege | Ids of another tenant inside the input (company, project, report). | 1 | 3 | 3 | Company, project and report are looked up through contracts under the tenant scope; unknown ones answer 404. | `CrossTenantHttpTest.php` "refuses ids of another tenant inside the input" | backend-engineer | Mitigated |
| T-12 | Tampering | Another VAT status from a day in the past changes the tax of documents that were issued, or taxes an expense twice when one is corrected (S-1787). | 2 | 3 | 6 | Issued documents keep their sealed content; those of the time from the day on are named and confirmed first, after a fresh password. A period across the day must be split. A correction prices expenses again by the status of their day. | `modules/Invoices/tests/VatStatusTest.php`; `ExpenseTest.php` "prices an expense again when an invoice is corrected under another VAT status" | backend-engineer | Mitigated |
| I-06 | Information disclosure | The search finds invoices for somebody who may not see them (S-1792). | 1 | 3 | 3 | Each source asks for its own right and the module, and starts from the tenant scope. | `tests/Feature/Search/GlobalSearchTest.php` | backend-engineer | Mitigated |
| D-04 | Denial of service | The totals shown while typing keep the database busy (S-1800). | 2 | 1 | 2 | Same right as saving; one question at a time for a person, taken back before it is stored; a limit by the minute. | `InvoiceStoryTest.php` "shows the net and the reason while the tax can not be decided, and refuses what a save refuses" | backend-engineer | Mitigated |
| I-07 | Information disclosure | An e-invoice goes to somebody who is not the validator of the operator (S-1838). | 1 | 3 | 3 | Off by default. The address comes only from the settings of the server, never from a person or a tenant; http or https alone; no redirect is followed and no proxy used. The guide says to listen on the server or an own network only. | `OfficialCheckTest.php` "asks the official rules before it issues ...", "takes no other kind of address", "a redirect" | backend-engineer | Mitigated |
| T-13 | Tampering | The answer of the service is hostile or broken: it issues what it should refuse, stops every invoice, or reads files through XML. | 1 | 2 | 2 | Only a report of the validator counts as an answer; entities of the network are not loaded, at most 5 MB, stopped while they arrive, and 20 messages of 300 characters are read, shown as text and never logged. Anything else counts as no answer: the invoice can be issued and says so. | `OfficialCheckTest.php` "issues without the official check when the service does not answer ..." | backend-engineer | Mitigated |
| D-05 | Denial of service | A slow service holds back every invoice of the company, or somebody asks it without end. | 2 | 1 | 2 | Asked before the locks of the issue; 10 seconds at most, and after no answer nobody waits for it again for 30 seconds; one check of a person at a time, at most 20 a minute. | `OfficialCheckTest.php` | backend-engineer | Mitigated |
| T-14 | Tampering | An invoice is issued without the official check and says nothing of it, because the draft was changed and changed back in the moment of the issue. | 1 | 2 | 2 | Under the lock of the issue an e-invoice without a result is refused while a service is set; what is asked is the document as it would be sealed, only with the word of a draft in place of its number. | `OfficialCheckTest.php` "issues nothing that nobody checked ...", "asks about the very document ..." | backend-engineer | Mitigated |
| R-05 | Repudiation | Somebody notes that an invoice was handed over although it was not, and the reminders start (S-1803). | 2 | 2 | 4 | Needs the right to issue; day, way, note and person are kept and written to the audit log; a day before the invoice or in the future is refused. A wrong note can not be taken back yet (BL-198). | `HandoverTest.php` | backend-engineer | Mitigated |

## 6. Invisible by default checklist

- [x] New routes and the PDF and XML downloads carry the global no-index headers; all are behind sign-in. Verified by "renders the PDF of issued documents only" (`X-Robots-Tag`), `tests/Feature/Security/InvisibleByDefaultTest.php` "marks every response as not indexable and without referrer" and `tests/e2e/crawl.spec.ts` "signed-in pages keep every rule".
- [x] No third-party requests from the browser: fonts, PDF rendering and schema validation are local; the only outbound traffic is mail to the operator's mail server, for known recipients only.
- [x] No product name, version or framework exposed before login: module texts are served only after sign-in (I-04).
- [x] Tokens never logged, never in referrer, never in outbound URLs: the module issues no links with tokens; API tokens are handled by the core.

## 7. Finance and AI specifics

- Money: every amount is integer minor units (BIGINT `*_minor`); input amounts are parsed with `brick/money` (`Money::of(...)->getMinorAmount()`), line and time amounts with `App\Domain\Money\Amount`, sums in `BigInteger`; rates and quantities are decimal strings with four places. No float.
- Immutability after finalizing: the content is sealed as canonical JSON with SHA-256 and checked on every read; the PDF and XML are stored once and served unchanged; model guards allow only payment, credit, cancelled state, fiscal reference and the release of a report version to change.
- Gapless numbering per tenant: `App\Documents\Numbers` takes the number under a lock of the tenant row in the same transaction that issues the document, per document type and year in the tenant's time zone (`INV`, and `CN` for cancellations and credit notes in one sequence); a failure or a new year at midnight rolls the number back. Discarded drafts and sample data take no number.
- Cancellation instead of deletion: an issued invoice is cancelled by a document of its own with negated lines and a reference to the original; a paid invoice is not cancelled before its payment is reversed, and a credited invoice is not cancelled at all. Credit notes give back parts of lines with their tax. Credit note follow-ups (type 381, taking back a wrong note, own status) are open: being reworked in BL-036 credit notes.
- Retention: originals carry `retain_until` (DE 8 years, BA 10 years provisional until BL-034, others 10 years, from the end of the year of issue) and refuse deletion before that day.
- Cost rates: invoices never see cost; `TimeValues::of` returns sales values only (see `rates.md`, I-01).
- Exchange rates: an invoice is in the currency of the project; time valued in another currency is refused, never converted at billing time. Tax only in the home currency of the seller (`tax_currency` problem).
- AI: none.

## 8. Residual risks and decisions

| Risk | Why it may be accepted | Accepted by | Review date |
|---|---|---|---|
| No automatic comparison of `content_hash` with the hash in the audit entry `invoices.finalized`; a database writer could change snapshot and hash together (T-02). | The audit log is HMAC-chained and anchored; a manual comparison finds it. | Open: backend-engineer (add to `projektrack:archive:verify`) | 31.01.2027 |
| Payments, negative payments, sending and tax case choice do not ask for the password again (S-02). | 2FA enforced; all audited; finalize asks for the password. | Open: product owner, security-engineer | 31.01.2027 |
| Finalize compares only the gross total the person saw (T-04). | Lines and tax are shown on the same page; tracked in BL-035. | Open: backend-engineer (BL-035) | 31.01.2027 |
| Credit notes: e-invoice type 384 instead of 381, a wrong note cannot be taken back, no own status when fully credited (T-08). | Amounts and tax of notes are tested. | Open: being reworked in BL-036 credit notes | 31.01.2027 |
| State-changing GET for downloads (audit entry only) (R-02). | Only a false `downloaded` entry is possible. | Accepted by the author; to be confirmed by security-engineer | 31.01.2027 |
| An issued but cancelled invoice can still be mailed to the customer (`send` checks only that it is not a draft). | Only known recipients; the cancellation document can be sent too. | Open: product owner | 31.01.2027 |
| A payment date is not checked against the issue date. | Audited; payments never change. | Open: finance-tax-expert | 31.01.2027 |
| Retention of 10 years in Bosnia and Herzegovina is provisional. | Longer rather than shorter. | Open: accountant (BL-034) | 31.01.2027 |
| A token with `invoices:issue` replaces the fresh password of the screen; there is no short-lived confirmation per action (E-04, BL-075). | Scope chosen on purpose behind a confirmation with a code, 30 days at most, revoked with a password change, audited with token id and address. Reviewed 10.12.2026: no confirmation per call needed; such a token needs a current authenticator code when it is made, and its owner is mailed (BL-076). | Accepted | 31.01.2027 |

## 9. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 08.12.2026 | Initial model: drafts, finalizing, numbering, cancellation, credit notes, payments, sending, e-invoice, originals and retention | security-engineer |
| 2 | 10.12.2026 | REST API for the whole life cycle with the scopes `invoices:read`, `invoices:write`, `invoices:issue` (BL-075): actors, trust boundary 2, E-02, new E-04, residual risk | Open: security-engineer |
| 2 | 25.12.2026 | VAT status from a day on (S-1787), search (S-1792), totals while typing (S-1800), hint on the VAT number of the client (S-1799, see `crm.md`) | Findings of the security review of 25.12.2026 repaired, retest open |
| 3 | 26.12.2026 | Official rules of an e-invoice asked from a service of the operator (S-1838) | security-engineer: two medium and five low findings; finance-tax-expert: one medium and four low; all repaired |

## Sending, export and notes added after 0.14 (GS-05, GS-07, GS-09)

This section replaces every statement above that mail goes only to known invoice contacts.

| Topic | State |
|---|---|
| Recipients | Any address may be typed, with cc and bcc: at most 10 per send and 200 mails per user and day, counted before the check. |
| Own content | Subject (one line), message (shown as text, never Markdown) and one extra file (type from the content, 10 MB, tenant quota, private storage). |
| Trace | The audit log holds the number of addresses and the ids of the deliveries, never the addresses, so these stay erasable. |
| Retry | Only a failed delivery of the same invoice; it counts against the daily limit. |
| Export | Permission of the list, 10 per minute, at most 5,000 rows, formulas defused in CSV, the search text not logged. |
| Internal note | Never part of a document, a file or a mail. |

Open, to be accepted or changed by the product owner:

- A stolen token with `invoices:issue` can mail issued invoices with own words and a file to any address it names. Limited by the daily count and the audit log.
- Somebody who holds a session of a person with `crm.manage` and `invoices.finalize` can add a contact and mail to it a day later without a question. Limited by the audit log, which names the changed contacts of a customer, and the daily count.

Closed in 0.28 (S-1845, BL-089; findings of the security review of 26.12.2026 repaired, retest open):

- An address that is no contact of the customer and never got a mailed invoice of theirs (a mail that failed, or of another customer, does not count) is named and refused until the sender names it in `confirmed_recipients`; the web also asks for the password or code when the last confirmation is over. Copies count as well. An address of a contact counts as new for 24 hours after it was added or changed, also from a quote, so adding a contact first does not avoid the question; a contact added by somebody else is then named to whoever sends. An address with letters outside ASCII is marked in the question. Sending a failed mail again to an unknown address asks for the password on the web. The audit log holds how many addresses were new, not which.
- The company can choose a time (Germany: 72 months, the time for business letters, up to the 96 an invoice is kept; elsewhere 120; from the end of the year, in Bosnia and Herzegovina of the business year; off by default). A daily run then deletes subject, text and extra file of mails that were sent, failed or hang since then, never of one that is sent again meanwhile; address, day and result stay with the invoice, the file goes only when no other mail uses it, and the audit log says with each step how many, with the hash of each deleted file. Such a mail cannot be sent again. Invoices, XML and handovers are not touched.

