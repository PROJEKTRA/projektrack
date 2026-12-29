# Threat model: Rates

| Field | Value |
|---|---|
| Module key | `rates` |
| Edition | Community |
| Version of this model | 2 |
| Last updated | 17.12.2026 |
| Authors | backend-engineer |
| Independent reviewer | security-engineer |
| Status | Draft |
| Related ADRs and stories | ADR-0004 (section 12, rate hierarchy; exchange rates), ADR-0006, docs/stories/0.9/E07-rates.md (S-0950, S-0951), BL-035 (age limit of exchange rates), BL-038 (rates follow-ups, module texts only after sign-in) |

Rules: synthetic examples only; every threat has an owner, a mitigation that links to a control in `docs/security/security-baseline.md`, and a test or review gate that verifies it. Open high risks block the milestone.

This model describes the code of `modules/Rates` as it was on 08.12.2026, before the 0.9.3 work on time, rates, invoices and credit notes; this model is updated when their changes land. Surcharges (S-0952) are not built and not covered.

---

## 1. Scope and assets

- What the module does: a rates manager adds hourly rates (sales or cost) for a scope (tenant, job role, person, company, project; work package and contract are resolved too) from a day on. When time is approved, the listener of `TimeApproved` freezes a sales value and a cost value per entry in `time_entry_valuations`, in the currency of the project, with the exchange rate of the day. Time without a rate or without an exchange rate stays without a value and can be valued later. The margin page shows value, cost and contribution margin per project to people who may see costs.
- In scope: `modules/Rates` (routes, `RateController`, `Rates`, `StoredValues`, `ExchangeRates`, `Margins`, tables `rate_rules`, `time_entry_valuations`, `exchange_rates`, `job_roles`, `user_job_roles`), the contract `TimeValues` used by Invoices and service reports.
- Out of scope: approval and correction of time (Timesheets), invoices (own model `invoices.md`), service reports (own model `service-reports.md`), surcharges (S-0952, not built).

| Asset | Classification | Why it matters |
|---|---|---|
| Sales rates (`rate_rules` with `kind` = `sales`) | finance | Decide what a customer is billed. |
| Cost rates (`rate_rules` with `kind` = `cost`) and the margin | finance, confidential | Internal cost of people; visible only with `rates.view_cost` (baseline section 3, field-level permissions). |
| Frozen values (`time_entry_valuations`: rate, currency, minutes, `amount_minor`, `fx_rate`) | finance | Invoices bill exactly these values; they must never change after approval. |
| Exchange rates (`exchange_rates`) | finance | Turn a rate into the currency of the project on the day of the work. |
| Job roles and who held which role when (`job_roles`, `user_job_roles`) | internal, personal | Pick the rate of a person on a day; part of HR data. |
| Job roles of a person in a project (`project_job_roles`) | finance, personal | Decide at which job's rate new time is charged (BL-113). A removed job is kept with `removed_at`. |
| Audit entries `rates.*` | internal | Prove who added, ended or replaced rates and who valued time later. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| Anonymous visitor | Untrusted | None. Every route is behind `auth`, `verified`, `module:rates`. Module texts are served only after sign-in: see I-03. |
| Employee, external, project lead | Medium | None (403, `tests/Feature/Tenancy/CrossTenantHttpTest.php`). |
| Rates manager without cost (`rates.manage`, `rates.view_sales`) | High, tenant scope, 2FA enforced | `GET /rates`, `POST /rates` (sales only), `POST /rates/job-roles`, `POST /rates/job-roles/assign`, `POST /rates/exchange`, `POST /rates/{rule}/end` (sales rules only) |
| Controller, tenant admin (`rates.manage`, `rates.view_sales`, `rates.view_cost`) | High, tenant scope, 2FA enforced | The same, cost rules too, and `GET /rates/margin`, `POST /rates/margin/value` |
| Timesheets module | Trusted, same process | Event `TimeApproved` (listener `Rates::value`) |
| Invoices and service reports modules | Trusted, same process | Contract `TimeValues` (`valueMissing`, `of` with sales values only, `tooLarge`, `jobRoles`) |

There is no REST endpoint for rates (section 8).

## 3. Data flow diagram

```mermaid
flowchart LR
  B[Browser of the rates manager] -- HTTPS, session, 2FA --> W[Web app: Rates routes]
  W --> DB[(rate_rules, exchange_rates, job_roles, user_job_roles, audit log)]
  T[Timesheets: approval] -- TimeApproved, same process --> R[Rates::value listener]
  R --> V[(time_entry_valuations: frozen sales and cost)]
  W -- margin, value later --> V
  I[Invoices, service reports] -- TimeValues contract: sales values only --> V
```

Trust boundaries:
1. Browser to app: every route behind `web`, `auth`, `verified`, `module:rates` and two `permission:` checks (`modules/Rates/Http/routes.php`). Cost data needs `rates.view_cost` in the route (margin) or in the controller (`index`, `store`, `end`).
2. Rates to other modules: only through the event `TimeApproved` and the contract `TimeValues`; `TimeValues::of` returns sales values only, so cost never reaches invoices or reports.
3. App to database: every table carries `tenant_id` with `BelongsToTenant`; foreign keys are composite `(tenant_id, id)`.
4. Tenant to tenant: the tenant global scope on every query; ids of another tenant answer 404 or a validation error.
5. No external system: exchange rates are typed in by a person; nothing is fetched from outside.

## 4. Permissions and tenant scope

| Action | Permission | Field-level restrictions | Tenant scope enforced by | Negative test |
|---|---|---|---|---|
| See rates and exchange rates | `rates.manage` and `rates.view_sales` | Cost rules only with `rates.view_cost` (`RateController::index`) | Global scope | `modules/Rates/tests/RateTest.php` "is for those who manage rates, in their tenant", "keeps cost apart, values every worked minute and shows the margin to those who may" |
| Add or end a rate | `rates.manage` and `rates.view_sales`; cost also `rates.view_cost` (403 on add, 404 on end) | | Global scope, `findOrFail`, scope id checked to exist in the tenant | "keeps cost apart, ..."; `CrossTenantHttpTest.php` "refuses ids of another tenant inside the input" |
| Add a job role, assign one | `rates.manage` and `rates.view_sales` | | Global scope, unique `(tenant_id, name)`, `findOrFail` on user and role | "uses the job role of the day between employee and company default"; "refuses ids of another tenant inside the input" |
| Give or take away a job in a project (web and `api/v1/rates/project-roles`, also the list) | `rates.manage` and `rates.view_sales`; API scopes `rates:read`, `rates:write` | No rate is shown | Global scope, project, person and role checked to exist in the tenant | `modules/Rates/tests/ProjectRoleTest.php` |
| Add or replace an exchange rate | `rates.manage` and `rates.view_sales` | BAM/EUR fixed, not editable | Global scope, unique per tenant, pair and day | "values in the currency of the project with the rate of the day" |
| See the margin | `rates.view_cost` and `rates.view_sales` | | Global scope | "keeps cost apart, ..." (403 without cost), "keeps margins and their values in the tenant" |
| Value time later | `rates.view_cost`, `rates.view_sales`, `rates.manage`, `throttle:20,1` | | Global scope | "keeps margins and their values in the tenant" |
| Any route with an id of another tenant | none | | Global scope, 404 | `CrossTenantHttpTest.php` "answers every web address with an id of another tenant as missing and changes nothing", "lists nothing of another tenant" (`rates`, `rates/margin`) |
| Any route without the role | none | | `permission:` middleware | `CrossTenantHttpTest.php` "refuses every module route a role does not hold and changes nothing"; `tests/Feature/Security/RouteAuthorizationTest.php` "covers every route with a permission check or an explicit access marker" |

## 5. STRIDE analysis

Rate likelihood (L) and impact (I) as 1 (low) to 3 (high); risk = L x I. Risk 6 or higher is high. "Baseline" means `docs/security/security-baseline.md`.

| ID | Category | Threat (attacker, entry point, asset) | L | I | Risk | Mitigation (baseline control) | Verification (test, CI job, review) | Owner | Status |
|---|---|---|---|---|---|---|---|---|---|
| S-01 | Spoofing | A stolen session of a rates manager changes rates or exchange rates. | 1 | 3 | 3 | 2FA enforced for every `rates.*` permission (`App\Authorization\TwoFactorRequirement::SENSITIVE_PREFIXES`), session controls (baseline section 2, section 1.1 rows "Multi-factor", "Session"). The rates routes do not ask for the password again; the baseline list of re-authentication does not name rates (section 8). | `tests/Feature/Auth/EnforcedTwoFactorTest.php` "treats money, permissions and licensing as sensitive" | backend-engineer | Mitigated, re-authentication open |
| T-01 | Tampering | A rate is changed after time was approved, so approved time is billed at a new price. | 2 | 3 | 6 | Values are frozen at approval in `time_entry_valuations`; the model refuses update and delete; a correction keeps the rate of the entry it corrects; a new rate starts from a day on and never overwrites a rule that starts the same day or later (baseline section 1.1 row "Finance integrity"). | `RateTest.php` "freezes the value at approval", "never overlaps and never edits", "takes corrections into the margin with the frozen rate"; `modules/Invoices/tests/InvoiceTest.php` "changes no approved value and no sealed document when the project changes its currency (QA-07)" | backend-engineer | Mitigated |
| T-02 | Tampering | An exchange rate is replaced after values were frozen with it. | 2 | 2 | 4 | A frozen value keeps its own `rate`, `rule_rate`, `rule_currency` and `fx_rate`; the replacement only reaches time that has no value yet. The old rate is named in the audit entry (`replaces`). The controller removes the old row with a query-builder delete, past the model guard "Exchange rates are not deleted" (`RateController::exchange`); the history of the row itself is only in the audit log (baseline section 8). | `RateTest.php` "values in the currency of the project with the rate of the day" (replacement and later valuing) | backend-engineer | Mitigated, history in the audit log only |
| T-03 | Tampering | Wrong input: negative rates, exponents, unknown currencies, an exchange rate of zero or a changed BAM/EUR rate. | 1 | 2 | 2 | Validation by pattern (`^\d{1,10}([.,]\d{1,4})?`), ISO 4217 check, exchange rate above 0 and at most 1000000, BAM/EUR fixed at 1.95583 by law, rates of at most DECIMAL(19,4), values beyond what a rate or an amount holds stay without a value (baseline section 1.1 row "Input validation"). | `RateTest.php` "refuses wrong input", "values in the currency of the project with the rate of the day", "converts cost and value with the fixed rate of BAM and EUR", "values a converted rate up to what a rate holds, and neither sales nor cost beyond (QA-07)" | backend-engineer | Mitigated |
| T-04 | Tampering | Mass assignment of `tenant_id`, `kind` or frozen fields through the forms. | 1 | 3 | 3 | Controllers validate and pass only named fields; `kind` is `sales` or `cost` and cost needs `rates.view_cost`; `tenant_id` is set by `BelongsToTenant` (baseline section 1.1 rows "Input validation", "Tenant isolation"). | Code review; "keeps cost apart, ..." | backend-engineer | Mitigated |
| T-05 | Tampering | Two rate changes at the same time leave overlapping rules. | 1 | 2 | 2 | `Rates::add` and `Rates::end` lock the tenant row; a role assignment locks the user row. | "never overlaps and never edits" | backend-engineer | Mitigated |
| R-01 | Repudiation | A manager denies having added, ended or replaced a rate, a role or an exchange rate, or having valued time later. | 1 | 2 | 2 | Audit entries `rates.rule.added`, `rates.rule.ended`, `rates.job_role.added`, `rates.job_role.assigned`, `rates.exchange.added` (with the replaced rate), `rates.valued_later` in the hash-chained audit log (baseline section 8). The value frozen at approval has no audit entry of its own; it follows the audited approval of the time. | `tests/Feature/Audit/AuditLogTest.php`; code review of the `audit->record` calls | backend-engineer | Mitigated |
| I-01 | Information disclosure | A person without `rates.view_cost` sees cost rates or the margin (page, props, invoices, reports). | 2 | 3 | 6 | Cost rules are left out of the query and of the `kinds` prop without `rates.view_cost`; the margin routes need it; `TimeValues::of` returns sales values only, so invoices and service reports never get cost (baseline section 3 "Field-level permissions", section 1.1 row "Field-level permissions"). | `RateTest.php` "keeps cost apart, values every worked minute and shows the margin to those who may" (page without `40.0000`, margin 403, add 403, end 404) | backend-engineer | Mitigated |
| I-08 | Information disclosure | Who sees cost in sums only (`rates.view_cost_sums`, S-2038) works out what one person costs: from a package with one person, from the project less the other packages, from contracts, or month by month. | 2 | 3 | 6 | `CostInSums` takes cost and margin out where fewer than `timesheets.people_least` people worked and out of one more package, never says cost of contracts, and the list of figures, the margin report and the exports do not know the right. Left: who writes down the sum of the project before and after one approval sees the difference. | "says few people where one person worked, and hides a second package so that it cannot be worked out" | backend-engineer | Open: review |
| I-02 | Information disclosure | Rates, values or margins of another tenant are listed or read by id. | 1 | 3 | 3 | Tenant global scope on every model, composite foreign keys, 404 for foreign ids (baseline section 3, section 1.1 row "Tenant isolation"). | `RateTest.php` "keeps margins and their values in the tenant", "is for those who manage rates, in their tenant"; `CrossTenantHttpTest.php` "answers every web address with an id of another tenant as missing and changes nothing", "lists nothing of another tenant", "refuses ids of another tenant inside the input" | backend-engineer | Mitigated |
| I-03 | Information disclosure | Texts of the module (`rates:*` in the lang catalogs) are in the public string bundle `GET /strings/{chain}/{version}.json`, which answers without a session and tells which modules exist. | 2 | 1 | 2 | The public bundle holds core texts only; module texts are served only after sign-in from `GET /strings/signed-in/{chain}/{version}.json` (`auth`, BL-033, baseline section 6, INV-09). | `tests/Feature/I18n/StringsTest.php` "serves the texts of the modules only after sign-in" | backend-engineer | Mitigated |
| I-04 | Information disclosure | The job roles of a person (HR data) leak to other modules or pages. | 1 | 1 | 1 | `TimeValues::jobRoles` returns only the role name per person and day; the rates page is for managers. | `RateTest.php` "tells other modules the job role of a person on each day, as the rates find it (S-0953)" | backend-engineer | Mitigated |
| D-01 | Denial of service | `POST /rates/margin/value` with a period of many years values every approved entry of every project in one transaction. | 1 | 2 | 2 | Only managers with cost rights, `throttle:20,1`; dates must be valid. The period is neither ordered nor capped (`RateController::valueMissing`) (baseline section 1.1 row "Input validation"). | Review | backend-engineer | Open |
| D-02 | Denial of service | The margin page over a long period sums many entries. | 1 | 1 | 1 | Dates limited to years 2000 to 2099; values read in chunks of 500; only managers with cost rights. | Review | backend-engineer | Accepted |
| E-01 | Elevation of privilege | An employee, external person or project lead reaches a rates route, or a manager without cost rights adds or ends a cost rate. | 1 | 3 | 3 | `permission:` middleware on every route, cost checked again in `store` and `end` (baseline section 3, section 1.1 row "Deny by default"). | `CrossTenantHttpTest.php` "refuses every module route a role does not hold and changes nothing"; `RouteAuthorizationTest.php` "covers every route with a permission check or an explicit access marker"; `RateTest.php` "keeps cost apart, ..." | backend-engineer | Mitigated |
| E-02 | Elevation of privilege | A scope id of another tenant (user, company, project, job role) is used in a rate or an assignment. | 1 | 3 | 3 | The scope id must exist under the tenant scope (`RateController::store`), `findOrFail` in `assign` (baseline section 3). | `CrossTenantHttpTest.php` "refuses ids of another tenant inside the input"; `RateTest.php` "refuses wrong input" (unknown user) | backend-engineer | Mitigated |
| T-06 | Tampering | A job given to a person changes the price of their submitted time without anybody noticing, or a person books in a job they do not have. | 2 | 2 | 4 | Only rates managers give jobs; the approver sees the job each entry will be priced at; the approval writes it into the audit chain; a booking takes only the own jobs of the project, and time of a job taken away cannot grow. | `ProjectRoleTest.php` "shows the approver the job time without one will be priced at", "refuses a job the person does not have in the project", "does not let time of a job taken away grow" | backend-engineer | Mitigated |

## 6. Invisible by default checklist

- [x] New routes carry the global no-index headers (`SetSecurityHeaders`); all are behind sign-in. Verified by `tests/Feature/Security/InvisibleByDefaultTest.php` "marks every response as not indexable and without referrer" and the crawl of signed-in pages (`tests/e2e/crawl.spec.ts` "signed-in pages keep every rule").
- [x] No third-party requests: exchange rates are typed in; nothing is fetched.
- [x] No product name, version or framework exposed before login: module texts are served only after sign-in (I-03).
- [x] Tokens never logged, never in referrer, never in outbound URLs: the module handles no tokens.

## 7. Finance and AI specifics

- Money: rates are decimal strings with four places (DECIMAL(19,4)), exchange rates DECIMAL(20,10), computed with `brick/math` (`BigRational`, `BigDecimal`); values are integer minor units (`amount_minor`, BIGINT) from `App\Domain\Money\Amount::time`, never float. A value beyond `Amount::MAX_MINOR` or a converted rate beyond what a rate holds is left without a value and named as too large (QA-07).
- Immutability: a value is frozen at approval and the model refuses update and delete; a correction is valued like the entry it corrects. Rules are never edited, only ended or followed by a new rule from a later day.
- Cost rates: visible only with `rates.view_cost`, never handed to invoices or service reports (`TimeValues::of` returns sales only).
- Exchange rates: BAM/EUR fixed at 1.95583, all others typed in per tenant, pair and day, at most 31 days old (`ExchangeRates::MAX_AGE_DAYS`, to be confirmed in BL-035), in either direction; none is ever guessed. A replaced rate changes no frozen value.
- Numbering and cancellation: not applicable; rates issue no documents.
- AI: none.

## 8. Residual risks and decisions

| Risk | Why it may be accepted | Accepted by | Review date |
|---|---|---|---|
| No re-authentication on rate and exchange rate changes (S-01). | 2FA is enforced; values already frozen do not change; every change is audited. | Open: product owner, security-engineer | 31.01.2027 |
| An exchange rate is replaced by deleting its row with a query-builder delete, past the model guard (T-02). The row's history is only in the audit log. | Frozen values keep their own rates; the audit entry names the replaced rate. | Open: backend-engineer (keep and document, or keep the old row) | 31.01.2027 |
| Period of "value later" neither ordered nor capped (D-01). | Managers only, throttled. | Open: backend-engineer | 31.01.2027 |
| No REST endpoint for rates (API-first). | Used in the browser by managers only in 0.9. | Open: product owner | 31.01.2027 |
| `docs/architecture/modules.md` names `rates.exchange_rates.manage` and `rates.job_roles.manage`; the module has only `rates.manage` for both. | One manager role in 0.9. | Open: solution-architect (code or document) | 31.01.2027 |

## 9. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 08.12.2026 | Initial model: rates, cost rates, job roles, exchange rates, frozen values, margin | security-engineer |
| 2 | 17.12.2026 | Jobs of a person in a project (BL-113): table, routes, API, audit actions `rates.project_role.added` and `rates.project_role.removed` | security-engineer |
