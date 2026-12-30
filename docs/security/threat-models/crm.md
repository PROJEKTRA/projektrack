# Threat model: Customers (CRM)

| Field | Value |
|---|---|
| Module key | `crm` |
| Edition | Community |
| Version of this model | 3 |
| Last updated | 25.12.2026 |
| Authors | backend-engineer |
| Independent reviewer | security-engineer |
| Status | Draft |
| Related ADRs and stories | ADR-0002, ADR-0004, ADR-0006, ADR-0008, docs/stories/0.9/E05-crm-projects-contracts.md (S-0939), BL-044 (tax case preview and VIES check, built with S-1791 and S-1799) |

Rules: synthetic examples only; every threat has an owner, a mitigation that links to a control in `docs/security/security-baseline.md`, and a test or review gate that verifies it. Open high risks block the milestone.

This model covers what is built in `modules/Crm`: the customer list, the one dialog that saves a customer with tax profile, billing address, contacts and sites, the REST API and the contract `CompanyDirectory` that other modules read. The tax case while a customer is entered (S-1791) is a question to the Invoices module; the check of a VAT number at the public registers (S-1799) is off by default.

---

## 1. Scope and assets

- What the module does: a controller or administrator creates a customer (company) with a number `C-00001` and onward, a tax profile (tax status, country, VAT ID, tax number, valid from), a billing address, contacts (one of them or more marked as invoice recipients) and sites. Everything is saved in one transaction or not at all. Project leads read customers and may manage contacts. Invoices, service reports and projects read customers only through `CompanyDirectory` (`choices`, `billing`, `invoiceRecipients`, `isActive`, `names`).
- In scope: `modules/Crm/Http/routes.php`, `CompanyController`, `CompanyApiController`, `CompanyInput`, `CompanySearch`, `Domain/Companies`, `Domain/Directory`, `VatId`, `LeitwegId`, tables `companies`, `company_tax_profiles`, `company_sites`, `addresses`, `contacts`.
- Out of scope: what an invoice copies and when (Invoices module), the tax engine (ADR-0004), the client activity timeline (S-0943, not built).

| Asset | Classification | Why it matters |
|---|---|---|
| Tax profile: tax status, country, VAT ID, tax number, validity | finance | Decides the tax case of every invoice to the customer (ADR-0004: reverse charge needs a VAT ID). |
| Leitweg-ID and e-invoice format | finance | Decides where and in which format a public sector invoice goes (ADR-0008). |
| Contacts: names, e-mail addresses, phone numbers, position | personal | GDPR data of people at the customer; invoice recipients receive invoices by e-mail. |
| Billing address and sites | confidential | Printed on invoices and reports. |
| Customer number, currency, payment days, document language | finance | Copied onto invoices. |
| Audit entries `crm.company.*` | internal | Prove who created or changed a customer. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| Anonymous visitor | Untrusted | None: every route is behind `auth` (web) or a token (API). Module texts are served only after sign-in, see I-03. |
| Employee, external | Medium | None (403). |
| Project lead (`crm.view`, `crm.contacts.manage`) | Medium | `GET /crm/companies`, `GET /crm/companies/{company}`; contacts only through `PUT` if also granted `crm.manage` |
| Controller, administrator (`crm.view`, `crm.manage`, `crm.contacts.manage`, `crm.tax_profile.manage`) | High, tenant scope, 2FA by role | `POST /crm/companies`, `PUT /crm/companies/{company}` |
| Who may create customers (`crm.view`, `crm.manage`, `crm.tax_profile.manage`) | High, tenant scope | Import of a CSV file (S-1753): `POST /crm/companies/import`, `POST /api/v1/crm/companies/import` (scope `crm:write`); the file is untrusted input |
| API client (token of a user) | Medium to high, scope bound | `GET /api/v1/crm/companies`, `GET /api/v1/crm/companies/{company}` (scope `crm:read`), `POST`, `PUT` (scope `crm:write` and `crm.manage`) |
| Other modules (Projects, Invoices, ServiceReports) | Trusted, same process | Contract `CompanyDirectory` |

## 3. Data flow diagram

```mermaid
flowchart LR
  B[Browser] -- HTTPS, session, CSRF --> W[Crm routes: CompanyController]
  A[API client] -- HTTPS, bearer token, scope crm:* --> X[CompanyApiController]
  W --> I[CompanyInput: validation and part permissions]
  X --> I
  I --> D[Companies: one transaction, tenant row lock for numbering]
  D --> DB[(companies, tax profiles, addresses, contacts, sites)]
  D --> AU[(Audit log, hash chain)]
  P[Projects, Invoices, ServiceReports] -- CompanyDirectory --> R[Directory]
  R --> DB
```

Trust boundaries:
1. Browser to application: `web`, `auth`, `verified`, `module:crm`, `permission:crm.view` on the group, `permission:crm.manage` and `throttle:60,1` on writes (`modules/Crm/Http/routes.php`).
2. API client to application: `throttle:api-ip`, `auth:sanctum`, `GuardApiRequest`, `throttle:api`, `module:crm`, `permission:crm.view`, `scope:crm:read` or `scope:crm:write` plus `permission:crm.manage`.
3. Crm to other modules: only through `CompanyDirectory`; no other module reads the Crm tables (baseline section 1.1 row "Secure architecture").
4. Tenant to tenant: every table carries `tenant_id` with `BelongsToTenant`, and the child tables have composite foreign keys `(tenant_id, company_id)` to `companies`.

## 4. Permissions and tenant scope

| Action | Permission | Field-level restrictions | Tenant scope enforced by | Negative test |
|---|---|---|---|---|
| List and open customers (web and API) | `crm.view`; API also scope `crm:read` | Everyone with `crm.view` sees tax data and contacts; no field permission | Global scope, `findOrFail` 404 | `modules/Crm/tests/CompanyTest.php` "follows the permissions", "never reaches another tenant" |
| Create a customer | `crm.manage` and `crm.tax_profile.manage` (tax profile is required); `crm.contacts.manage` when contacts are sent | | Global scope, tenant row lock for the number | "follows the permissions" |
| Change a customer | `crm.manage`; parts `tax` and `contacts` need their own permission when sent; parts left out stay | | Global scope; contacts and sites found through the company (`whereKey` under the relation, 404 otherwise) | "follows the permissions", "replaces contacts, lets them swap addresses and keeps parts that are left out" |
| Write over the API | scope `crm:write` and `crm.manage` | as above | as above | "needs the write scope to write", "serves the API with the same rules" |
| Import customers from a CSV file (web and API) | `crm.manage` and `crm.tax_profile.manage`; `crm.contacts.manage` when a contact column is mapped, checked before the first row; API also scope `crm:write` | The file fills only the fields in `CompanyImport::FIELDS`, never number, status, ids or tenant | Global scope; the lists compared are those of the own tenant | `modules/Crm/tests/CompanyImportTest.php` "is only for who may create clients", "needs the right for tax data and for contacts as the form does", "takes only fields a file may fill"; `CrossTenantHttpTest.php` "refuses ids of another tenant inside the input" |
| Any route with an id of another tenant | none | | Global scope, 404 | `tests/Feature/Tenancy/CrossTenantHttpTest.php` "answers every web address with an id of another tenant as missing and changes nothing", "answers every API address with an id of another tenant as missing and changes nothing", "lists nothing of another tenant" |
| Any route without the role | none | | | "refuses every module route a role does not hold and changes nothing" |

## 5. STRIDE analysis

Rate likelihood (L) and impact (I) as 1 (low) to 3 (high); risk = L x I. Risk 6 or higher is high. "Baseline" means `docs/security/security-baseline.md`.

| ID | Category | Threat (attacker, entry point, asset) | L | I | Risk | Mitigation (baseline control) | Verification (test, CI job, review) | Owner | Status |
|---|---|---|---|---|---|---|---|---|---|
| S-01 | Spoofing | A stolen session or token of a controller changes VAT IDs or invoice recipients, so invoices go to the wrong tax case or the wrong address. | 1 | 3 | 3 | Session controls, 2FA required by the roles admin and controller, API tokens with scopes, expiry and tenant binding (baseline section 2, section 1.1 rows "Session", "Multi-factor", "API"). `crm.tax_profile.manage` itself is not in `TwoFactorRequirement::SENSITIVE_PERMISSIONS`, so a custom role holding it needs no 2FA, and the change of tax details asks for no fresh password (baseline section 2 lists "changing bank or tax details" for re-authentication). | `tests/Feature/Authorization/RolesAndPermissionsTest.php` "requires two-factor for admin and controller and marks customer as a portal role"; `tests/Feature/Api/ApiTest.php` "keeps a token inside its tenant"; `CrossTenantHttpTest.php` "never accepts the token of one tenant at another" | security-engineer | Open (custom roles, re-authentication) |
| T-01 | Tampering | A user who may manage customers but not tax data or contacts sends `tax` or `contacts` in the dialog or the API. | 2 | 3 | 6 | `CompanyInput::validate` refuses `contacts` without `crm.contacts.manage` and `tax` (and every create) without `crm.tax_profile.manage` with 403 (baseline section 3 "Field-level permissions", section 1.1 row "Deny by default"). | `CompanyTest.php` "follows the permissions" | backend-engineer | Mitigated |
| T-02 | Tampering | Mass assignment of `number`, `status` on create, `tenant_id` or ids through the input. | 1 | 2 | 2 | Validation lists every key; arrays are limited to named keys (`array:...`); only named company fields pass (`Arr::only`); the number and status of a new customer come from `Companies::create`; `tenant_id` is set by `BelongsToTenant` (baseline section 1.1 row "Input validation"). | `CompanyTest.php` "saves nothing when one part is wrong", "numbers customers one after another and keeps numbers of archived ones" | backend-engineer | Mitigated |
| T-03 | Tampering | The id of a contact or site of another company or tenant in the input takes it over. | 1 | 3 | 3 | Contacts and sites are found only through the relation of the company being saved (`$company->contacts()->whereKey(...)->firstOrFail()`), global scope, composite foreign keys (baseline section 3 "Tenant isolation"). | `CompanyTest.php` "never reaches another tenant" (foreign contact id gives 404, nothing changed); `tests/Feature/Tenancy/TenantIsolationTest.php` "blocks cross-tenant references in the database itself" | backend-engineer | Mitigated |
| T-04 | Tampering | A wrong VAT ID, tax status or Leitweg-ID leads to a wrong tax case or a refused e-invoice. | 2 | 3 | 6 | Format of the VAT ID per country, status must fit the country (`domestic` only in the home country, `eu_business` needs an EU country and a VAT ID), Leitweg-ID format and MOD 97-10 check digits (baseline section 1.1 row "Finance integrity"). Whether a number is assigned is asked at the public register when the company switched that on (I-06, T-07); the answer warns and changes no tax case. A public sector customer may be saved without a Leitweg-ID; the Invoices module flags the missing Leitweg-ID of an XRechnung (`EInvoice` `x_leitweg`). | `CompanyTest.php` "knows the formats of VAT IDs", "checks the Leitweg-ID", "takes a Leitweg-ID of a public sector customer only in a valid format", "saves nothing when one part is wrong" | finance-tax-expert | Partly mitigated (VIES in 0.10) |
| T-05 | Tampering | A tax profile changed without a date overwrites the current profile ("correction"), so the history of the tax status is lost for documents not yet issued. | 2 | 2 | 4 | A change with a date ends the current profile the day before and starts a new one; an earlier date or a second planned change is refused. Issued documents keep the copy they made (statement in `CompanyTaxProfile`, own review of the Invoices module). The audit entry names the part `tax` but not the old and new values. | `CompanyTest.php` "keeps the history of the tax profile" | finance-tax-expert | Open (correction without history) |
| T-06 | Tampering | An imported file changes customers, loses rows without a word, or gives many customers a wrong tax status. | 2 | 3 | 6 | An import only creates; a known name or VAT ID is left out. The confirmation reads and checks the file again. A quote that is not closed refuses the file, and the number of rows read is shown. Tax defaults: own country domestic, abroad with a valid VAT ID a business, anything else is a faulty row; the check shows the new customers per tax status. | `CompanyImportTest.php` "creates only the valid new clients, as by hand, and the audit log says how many", "refuses a file with a quote that is not closed and names the line", "takes no text that is no VAT ID for a business abroad", "says how clients without a tax status were taken" | backend-engineer | Mitigated |
| R-01 | Repudiation | Someone denies having created or changed a customer, its tax data or its contacts. | 1 | 2 | 2 | `crm.company.created` with the number and `crm.company.updated` with the names of changed fields and parts, never personal data, in the hash-chained audit log (baseline section 8). Deleted contacts and sites are recorded only as the part `contacts` or `sites`. | `CompanyTest.php` "creates a customer with address, tax profile, contact and site in one request" (audit entry of the creation); `tests/Feature/Audit/AuditLogTest.php` "offers no way to change, delete or hand-write an entry". No test checks `crm.company.updated`. | backend-engineer | Partly mitigated |
| I-01 | Information disclosure | A user of another tenant reads customers, contacts or tax data by id, list or search. | 1 | 3 | 3 | Tenant global scope, `findOrFail` 404, generic API errors (baseline section 3 "Tenant isolation", section 1.1 row "Tenant isolation"). | `CrossTenantHttpTest.php` "answers every web address with an id of another tenant as missing and changes nothing", "answers every API address with an id of another tenant as missing and changes nothing", "lists nothing of another tenant"; `CompanyTest.php` "never reaches another tenant"; `ApiTest.php` "answers unknown records without naming models" | backend-engineer | Mitigated |
| I-02 | Information disclosure | Every holder of `crm.view` (by default the project lead) sees the e-mail addresses and phone numbers of all contacts and the tax data of all customers, in the page and over the API. | 2 | 2 | 4 | Need to know by role defaults only (baseline section 3); there is no field permission for contact data or tax data. Audit entries hold no personal data. | Review | product-owner | Open |
| I-03 | Information disclosure | Before sign-in, the public string bundle `GET /strings/{chain}/{version}.json` (`access:public`, `routes/web.php`) carries the texts of the `crm` module, which tells an anonymous visitor which modules the instance has. | 2 | 1 | 2 | The public bundle holds core texts only; module texts (lang catalogs) are served only after sign-in from `GET /strings/signed-in/{chain}/{version}.json` (`auth`, BL-033, baseline section 6.1 INV-09). | `tests/Feature/I18n/StringsTest.php` "serves the texts of the modules only after sign-in" | backend-engineer | Mitigated |
| I-04 | Information disclosure | Contact data or a VAT ID leaks to an outside service. | 1 | 2 | 2 | No outside call while saving: the VAT ID is checked for format only; the register is asked only as in I-06 (baseline section 6.1 INV-06, section 10 "No telemetry"). | `CompanyTest.php` "checks a VAT ID without any outside call" | backend-engineer | Mitigated |
| I-06 | Information disclosure | The VAT number, name or address of a client goes to an outside service without the company knowing. | 2 | 2 | 4 | Off by default; 200 questions a day for a company and 60 a minute for the installation, so none uses up what the others need; the setting and the page say before the click what goes where. One call for one click of a person with `crm.tax_profile.manage`; saving, importing, issuing and the API never start one. Fixed addresses of two public registers through `PublicAddress` (HTTPS, public machine, no redirects), 15 s, answers up to 16 KB. The audit log and the server log name the register and the outcome, never a number. | `VatRegisterTest.php` "is off for a new company: no button, and not even a name is looked up", "never calls while a client is saved or imported", "is for who keeps the tax data; an app reads the proof and cannot start a check" | backend-engineer | Mitigated |
| T-07 | Tampering | A false or broken answer of a register is taken as proof, or an answer is changed later. | 1 | 3 | 3 | Only an answer in the known form about the number that was asked is kept; everything else is "nothing known". Rows are never updated and carry the raw answer with its SHA-256. No tax case follows from an answer. | `VatRegisterTest.php` "never says \"not valid\" when the register does not answer", "keeps the answer with time, person and reference", "warns before an invoice and never stops it or changes its tax" | backend-engineer | Mitigated |
| T-08 | Tampering | Removing the sample data deletes a client the company uses. | 1 | 3 | 3 | Only records listed in `sample_records` go; any record that points to one of them, and a sample with a new name (client, contact, project, package) or a task with other words, stops the removal (`App\Samples\Samples`). The tenant row and the samples are locked before the look. | `tests/Feature/Onboarding/SamplesTest.php` "removes nothing while something of the company hangs on a sample, and says what", "removes every sample and nothing else" | backend-engineer | Mitigated |
| I-05 | Information disclosure | The preview of an import tells whether a name or a VAT ID is a customer, and which one. | 1 | 1 | 1 | Only for who may see all customers (`crm.view`); it names the number, not the name. A token without `crm:read` learns only that the customer exists. The preview is kept in the session until it is shown, at most 100 rows of each kind. | "gives a token without the read scope no number of a client that exists", "shows at most 100 rows of a kind and counts all of them" | backend-engineer | Mitigated |
| I-07 | Information disclosure | The history of a customer shows invoices, quotes, projects, reports, reminders or requests to somebody without the right to them (S-1834, S-1916). | 2 | 2 | 4 | Each module answers for its own records by its own rights, projects and reports for every single project; requests start from what the person sees in their lists, without messages, notes or targets, and a private one stands there by its number only; a token needs the scope of the module. What is left out is not named, neither as a kind nor as a year. | "leaves out what a person may not see", "gives the list over the API, only for the modules the token reads"; `ee/modules/ServiceDesk/tests/ClientHistoryTest.php` | Mitigated |
| D-01 | Denial of service | Many writes or large lists of contacts and sites slow the instance. | 1 | 1 | 1 | `throttle:60,1` on web writes, API limits per IP, token and user, at most 200 contacts and 100 sites per request, search text cut to 100 characters, 50 rows per page (baseline section 2 "API tokens"). Reads in the browser have no own throttle. | `ApiTest.php` "limits each token to 60 requests a minute"; code review | backend-engineer | Mitigated |
| D-03 | Denial of service | A large or crafted file takes memory, or a long import keeps others in the company waiting. | 2 | 1 | 2 | 2 MB, 500 rows, 60 columns, UTF-8 only; for spreadsheets also 8 MB of unpacked text, 40,000 cells and 5,000 rows, stopped while reading (`App\Support\TableFile`); a limit on separators, `throttle:20,1`; 50 rows per transaction, so the tenant row and the audit chain are free in between. A stopped import keeps what was created, and the same file goes on from there. | "refuses a file that is too large, has too many rows or is no such CSV", "commits 50 rows at a time, says how many were created when it stops, and goes on when the file is sent again" | backend-engineer | Mitigated |
| D-02 | Denial of service | Two customers created at the same time get the same number. | 1 | 1 | 1 | The tenant row is locked while the next number is read; unique `(tenant_id, number)`. | "numbers customers one after another and keeps numbers of archived ones" | backend-engineer | Mitigated |
| E-01 | Elevation of privilege | An employee or a project lead writes customers, or a read token writes. | 1 | 3 | 3 | `permission:crm.manage` on writes, `scope:crm:write` on API writes, module switch, deny by default (baseline section 1.1 row "Deny by default"). | `CompanyTest.php` "follows the permissions", "needs the write scope to write", "is closed while the module is switched off"; `CrossTenantHttpTest.php` "refuses every module route a role does not hold and changes nothing"; `tests/Feature/Security/RouteAuthorizationTest.php` "covers every route with a permission check or an explicit access marker"; `ApiTest.php` "applies the same permissions as the UI, whatever the token scope" | backend-engineer | Mitigated |
| E-02 | Elevation of privilege | SQL injection through the search text. | 1 | 3 | 3 | `CompanySearch` uses literal SQL with bindings and escapes `%`, `_` and `\` (baseline section 1.1 row "Injection"). | Semgrep rule `raw-sql-from-variables` (`.semgrep/rules.yml`, CI job `security-static`) | backend-engineer | Mitigated |

## 6. Invisible by default checklist

- [x] New routes carry the no-index headers: `SetSecurityHeaders` is prepended to every response (`bootstrap/app.php`); `tests/Feature/Security/InvisibleByDefaultTest.php` "marks every response as not indexable and without referrer" checks sample responses, not each Crm route. There are no downloads or shared links in this module.
- [x] No third-party requests without activation: the public registers are asked only when the company switched it on and a person clicked (I-06).
- [x] No product name, version or framework exposed before login: the routes are behind sign-in, and the module texts are served only after sign-in (I-03).
- [x] Tokens never logged, never in referrer, never in outbound URLs: API tokens only in the `Authorization` header; the module builds no links with tokens.

## 7. Finance and AI specifics

- Money: the module holds no amounts. Payment days are an integer from 0 to 365, the currency an ISO 4217 code checked with `Amount::isCurrency`.
- Tax: the tax profile has a validity (`valid_from`, `valid_to`); `CompanyDirectory::billing` returns the profile valid on the date asked. VAT ID format per EU country (Greece as `EL`), 12 digits for Bosnia and Herzegovina, letters and digits elsewhere; status must fit the country of the tax profile against the home country of the tenant. Leitweg-ID: format and MOD 97-10 check digits; not required for public sector customers (see T-04). The tax case while entering a customer comes from the Invoices module (S-1791); the check at the registers is in I-06 and T-07.
- Numbering: customer numbers `C-00001` per tenant, under a lock of the tenant row; a customer is archived, never deleted.
- AI: none.

## 8. Residual risks and decisions

| Risk | Why it may be accepted | Accepted by | Review date |
|---|---|---|---|
| S-01: `crm.tax_profile.manage` does not force 2FA for a custom role, and changing a customer's tax details needs no fresh password. | Default holders (administrator, controller) need 2FA by role. | Open: security-engineer | 31.01.2027 |
| T-04: without the check at the register a VAT ID is checked for format only; a public sector customer may have no Leitweg-ID. | The register is an outside call and off by default; the Invoices module flags a missing Leitweg-ID for XRechnung. | Open: finance-tax-expert (BL-044) | 31.01.2027 |
| T-05: a correction of the tax profile without a date overwrites it; the audit entry names only the part. | Issued documents keep their copy. | Open: finance-tax-expert | 31.01.2027 |
| R-01: no test checks the audit entry of a change; deleted contacts and sites are not listed one by one. | Field names only, by design, to keep personal data out of the audit log. | Open: qa-engineer | 31.01.2027 |
| I-02: contact and tax data visible to every holder of `crm.view`. | Project leads need the contacts of their customers. | Open: product-owner | 31.01.2027 |

## 9. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 08.12.2026 | Initial model: customers, tax profile, contacts, sites, API, `CompanyDirectory` | security-engineer (pending) |
| 2 | 24.12.2026 | Import of customers from a CSV file (S-1753): entry points, limits, what the preview reveals, tax defaults | security-engineer (pending) |
| 3 | 25.12.2026 | VAT number at the public registers (S-1799), sample data (S-1798), spreadsheets in the import (S-1795) | security-engineer (pending) |
| 4 | 26.12.2026 | History of a customer over all modules (S-1834) | security-engineer (review of 26.12.2026, no finding) |
| 5 | 30.12.2026 | Requests of the service desk in the history of a customer (S-1916, I-07) | security-engineer (pending) |
