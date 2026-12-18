# Threat model: Projects

| Field | Value |
|---|---|
| Module key | `projects` |
| Edition | Community |
| Version of this model | 2 |
| Last updated | 18.12.2026 |
| Authors | backend-engineer |
| Independent reviewer | security-engineer |
| Status | Draft |
| Related ADRs and stories | ADR-0002, ADR-0003 (user types, project roles), ADR-0004 (time rounding), ADR-0006, docs/stories/0.9/E05-crm-projects-contracts.md (S-0940, S-0941, S-0942), BL-040, BL-044 (role quotas moved to 0.10) |

Rules: synthetic examples only; every threat has an owner, a mitigation that links to a control in `docs/security/security-baseline.md`, and a test or review gate that verifies it. Open high risks block the milestone.

This model covers what is built in `modules/Projects`: projects with customer, billing model, period and budgets, the team with project roles, contracts with hour budgets, rounding and alerts, the work breakdown structure (WBS), the read-only REST API and the contracts `ProjectDirectory`, `BudgetWatch` and `ProjectMemberships` used by other modules. Role quotas per month are not built (BL-044).

---

## 1. Scope and assets

- What the module does: a user with `projects.create` starts a project for an active customer and becomes its project lead. Project leads see only their projects; administrators and controllers see all. The team is a list of project members with a project role; project roles grant permissions inside the project (`permission:<key>,project`). Contracts of a project set the rounding and minimum of billable time and an hour budget with alerts at 70, 90 and 100 percent. Work packages form a tree of up to six levels; only members book on open packages of active projects in the project period.
- In scope: `modules/Projects/Http/routes.php`, `ProjectController`, `ProjectApiController`, `ProjectInput`, `ProjectView`, `MemberController`, `ContractController`, `WorkPackageController`, `Domain/Projects`, `WorkBreakdown`, `Budgets`, `Directory`, `Memberships`, tables `projects`, `project_members`, `contracts`, `work_packages`, `contract_budget_alerts`.
- Out of scope: booking and approving time (Timesheets model), rates and valuation (Rates), the project roles and permission engine itself (`app/Authorization`), customers (Crm model).

| Asset | Classification | Why it matters |
|---|---|---|
| Money budget `budget_minor` and currency of a project | finance | Field permission `projects.budget.view`; the currency decides how time is valued. |
| Contract rounding, minimum and link of a work package to a contract | finance | Decide the billable minutes of every approved entry (`Directory::rounding`). |
| Billable flag of a work package | finance | Billable minutes are 0 on a package that is not billable. |
| Project members and project roles | internal | Decide who books, who approves time and who sees the project. |
| Hour budgets, health and booked minutes | internal | Steering data; alerts go to leads and controllers. |
| Audit entries `projects.*` | internal | Prove who changed team, contracts and packages. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| Anonymous visitor | Untrusted | None: every route is behind `auth` or a token. Module texts are served only after sign-in, see I-03. |
| Employee, external, user without role | Medium | `GET /projects` (`access:self`, lists only projects where the user holds `projects.view`); API `GET /api/v1/projects` with scope `projects:read` |
| Project lead (global role `projects.create`; project role `projects.view`, `projects.manage`, `projects.members.manage`, `projects.wbs.manage`) | Medium, project scope | `POST /projects`; in own projects `GET`, `PUT /projects/{project}`, `POST`, `DELETE .../members`, `POST .../work-packages`, `PUT .../work-packages/{package}`, `POST .../work-packages/{package}/move` |
| Controller, administrator (all `projects.*` tenant-wide) | High, tenant scope, 2FA by role | All of the above, plus `POST`, `PUT /projects/{project}/contracts...` |
| API client (token of a user) | Medium, scope bound | `GET /api/v1/projects`, `GET /api/v1/projects/{project}` (scope `projects:read`, read only) |
| Timesheets, ServiceReports, Invoices, Rates | Trusted, same process | `ProjectDirectory`, `BudgetWatch`, `ProjectMemberships`, `BookedTime` |

## 3. Data flow diagram

```mermaid
flowchart LR
  B[Browser] -- HTTPS, session, CSRF --> W[Projects routes]
  A[API client] -- HTTPS, bearer token, projects:read --> X[ProjectApiController]
  W -- permission:key,project --> PM[Permissions: global and project roles]
  W --> D[Projects, WorkBreakdown, Member and Contract controllers]
  X --> V[Projects::visibleTo]
  D --> DB[(projects, members, contracts, work packages, alerts)]
  D --> AU[(Audit log, hash chain)]
  T[Timesheets] -- ProjectDirectory: mayBook, rounding --> DIR[Directory]
  T -- BudgetWatch: approved --> BU[Budgets]
  BU -- notice after commit --> N[In-app and e-mail notices]
  DIR --> DB
  C[Crm] -. CompanyDirectory .-> D
```

Trust boundaries:
1. Browser to application: `web`, `auth`, `verified`, `module:projects`, then `permission:<key>,project` per route, which checks global roles and the project roles of the project in the route (`modules/Projects/Http/routes.php`).
2. API client to application: `throttle:api-ip`, `auth:sanctum`, `access:self`, `GuardApiRequest`, `throttle:api`, `module:projects`, `scope:projects:read`; the controller reads only through `Projects::visibleTo`.
3. Projects to Crm: only `CompanyDirectory` (`isActive`, `choices`, `names`); to Timesheets: only `BookedTime` (`minutesByProject`, `minutesByWorkPackage`).
4. Tenant to tenant: every table carries `tenant_id` with `BelongsToTenant`, composite foreign keys `(tenant_id, ...)` to companies, users, project roles, projects, contracts and parent packages.

## 4. Permissions and tenant scope

| Action | Permission | Field-level restrictions | Tenant scope enforced by | Negative test |
|---|---|---|---|---|
| List projects (web, API) | `access:self`; rows only where the user holds `projects.view` globally or in the project | `budget_minor` never in the list | `Projects::visibleTo`, global scope | `modules/Projects/tests/ProjectTest.php` "shows a project lead only own projects" |
| Open a project | `projects.view` in the project | `budget_minor` only with `projects.budget.view` | Global scope, `findOrFail` 404 | "hides the money budget without permission", "hides the money budget in the API without permission" |
| Create a project | `projects.create` | `budget_minor` needs `projects.budget.view` | Customer must be active in the tenant (`CompanyDirectory::isActive`) | "shows a project lead only own projects" (employee refused); `CrossTenantHttpTest.php` "refuses ids of another tenant inside the input" |
| Change a project | `projects.manage` in the project | Customer, currency and billing model only with `projects.contracts.manage`; `budget_minor` only with `projects.budget.view` | Global scope | "hides the money budget without permission" |
| Add or remove a member | `projects.members.manage` in the project, and the actor must hold every permission of the project role given or taken | | Global scope, member found under the project | "manages the team and never grants more than one holds" |
| Add or change a contract | `projects.contracts.manage` in the project | | Global scope, unique `(tenant_id, number)` | `CrossTenantHttpTest.php` "refuses every module route a role does not hold and changes nothing" |
| Add, change, move a work package | `projects.wbs.manage` in the project | `contract_id` and `billable` are not restricted further (see T-02) | Parent and contract must be of the same project | "never mixes projects or tenants" |
| Any route with an id of another tenant | none | | Global scope, 404 | `CrossTenantHttpTest.php` "answers every web address with an id of another tenant as missing and changes nothing", "answers every API address with an id of another tenant as missing and changes nothing" |

## 5. STRIDE analysis

Rate likelihood (L) and impact (I) as 1 (low) to 3 (high); risk = L x I. Risk 6 or higher is high. "Baseline" means `docs/security/security-baseline.md`.

| ID | Category | Threat (attacker, entry point, asset) | L | I | Risk | Mitigation (baseline control) | Verification (test, CI job, review) | Owner | Status |
|---|---|---|---|---|---|---|---|---|---|
| S-01 | Spoofing | A stolen session or token of a project lead changes the team or the WBS. | 1 | 2 | 2 | Session controls, API tokens are read only for this module (scope `projects:read`), tenant-bound tokens (baseline section 2). Project leads have no 2FA requirement by default. | `tests/Feature/Api/ApiTest.php` "keeps a token inside its tenant", "reads with a read token and nothing more" | security-engineer | Mitigated |
| T-01 | Tampering | A project lead changes the customer, the currency or the billing model of the project, or sets the money budget. | 2 | 3 | 6 | `ProjectInput` refuses a change of `company_id`, `currency` or `billing_model` without `projects.contracts.manage`, and `budget_minor` without `projects.budget.view`, with 403 (baseline section 3 "Field-level permissions"). | `ProjectTest.php` "hides the money budget without permission" (budget and currency refused, name allowed) | backend-engineer | Mitigated |
| T-02 | Tampering | A project lead links a work package to another contract of the project (other rounding and minimum) or switches its billable flag, which changes the billable minutes of time approved afterwards, and then approves that time. | 2 | 3 | 6 | `WorkPackageController::values` accepts only a contract of the same project; the change is audited with field names (`projects.work_package.updated`). Unlike the customer and the currency (T-01), `contract_id` and `billable` need only `projects.wbs.manage`, which the project lead holds. Approval and invoicing by other people (Timesheets, Invoices) are the remaining checks. | `ProjectTest.php` "never mixes projects or tenants" (contract of another project refused); no test for the role of the person | product-owner | Open |
| T-03 | Tampering | Cross-tenant or cross-project id substitution: a parent package, contract, member or customer of another project or tenant in the URL or the input. | 1 | 3 | 3 | Every child found under its project (`where('project_id', ...)->findOrFail`), customers through `CompanyDirectory::isActive`, global scope, composite foreign keys (baseline section 3 "Tenant isolation"). | `ProjectTest.php` "never mixes projects or tenants"; `CrossTenantHttpTest.php` "refuses ids of another tenant inside the input"; `tests/Feature/Tenancy/TenantIsolationTest.php` "blocks cross-tenant references in the database itself" | backend-engineer | Mitigated |
| T-04 | Tampering | A move makes a work package its own ancestor or builds a tree deeper than six levels. | 1 | 1 | 1 | `WorkBreakdown::move` walks up from the new parent and refuses a cycle; numbering refuses a seventh level; one change of a tree at a time (project row lock). | "numbers nested work packages and renumbers on move", "keeps more than nine siblings in order and refuses a seventh level" | backend-engineer | Mitigated |
| T-05 | Tampering | A contract's rounding or minimum is changed by a controller while time is submitted; the time is approved under the new rule. | 2 | 2 | 4 | By design billable minutes follow the rule at approval (`Timesheets::approve`); the change is audited with field names (`projects.contract.updated`); only `projects.contracts.manage` (administrator, controller) may change contracts. A changed project currency after approval is listed as suspected in BL-040. | `ProjectTest.php` "takes the rounding from the contract of the package"; review | finance-tax-expert | Partly mitigated |
| R-01 | Repudiation | Someone denies having changed the team, a contract or the WBS. | 1 | 2 | 2 | Audit entries `projects.project.created`, `.updated`, `projects.member.added`, `.removed`, `projects.contract.created`, `.updated`, `projects.work_package.created`, `.updated`, with field names only (baseline section 8). A move of a work package (`WorkPackageController::move`) writes no audit entry, though it changes WBS codes. Removing a member deletes the row instead of setting `left_on`. | `ProjectTest.php` "creates a project that is active and green, led by its creator" (creation audited); `tests/Feature/Audit/AuditLogTest.php` "offers no way to change, delete or hand-write an entry". No test for the other entries. | backend-engineer | Partly mitigated |
| I-01 | Information disclosure | A project lead or an API client sees projects of others, or a user of another tenant sees any project. | 1 | 3 | 3 | `Projects::visibleTo` for lists and the API, `permission:projects.view,project` on the page, global scope, 404 for other tenants (baseline section 3). Membership counts only between `joined_on` and `left_on`. | `ProjectTest.php` "shows a project lead only own projects"; `CrossTenantHttpTest.php` "lists nothing of another tenant", "answers every API address with an id of another tenant as missing and changes nothing" | backend-engineer | Mitigated |
| I-02 | Information disclosure | The money budget reaches a user without `projects.budget.view` in the page or the API. | 1 | 2 | 2 | `ProjectView::details` omits `budget_minor` without the permission, never blanks it (baseline section 3 "Field-level permissions"). | "hides the money budget without permission", "hides the money budget in the API without permission" | backend-engineer | Mitigated |
| I-03 | Information disclosure | Before sign-in, the public string bundle `GET /strings/{chain}/{version}.json` (`access:public`) carries the texts of the `projects` module. | 2 | 1 | 2 | The public bundle holds core texts only; module texts (lang catalogs) are served only after sign-in from `GET /strings/signed-in/{chain}/{version}.json` (`auth`, BL-033, baseline section 6.1 INV-09). | `tests/Feature/I18n/StringsTest.php` "serves the texts of the modules only after sign-in" | backend-engineer | Mitigated |
| I-04 | Information disclosure | A project lead who may manage members sees the names of all non-portal users of the tenant in the member picker. | 2 | 1 | 2 | Names only, no e-mail addresses; only with `projects.members.manage` in the project. | Code review (`ProjectController::show`) | product-owner | Accepted |
| I-05 | Information disclosure | Budget notices reach a lead who has left the project or a portal user. | 1 | 1 | 1 | `Budgets::recipients` takes current leads (`joined_on`, `left_on`) and holders of `projects.contracts.manage`, never portal users; the notice carries contract number, threshold and a relative link only. | `ProjectTest.php` "notifies the project lead and the controller once when a contract reaches 70 percent"; `modules/Timesheets/tests/TimesheetTest.php` "sends no budget notice to a lead who left the project" | backend-engineer | Mitigated |
| D-01 | Denial of service | Many work packages or moves make every add or move renumber the whole tree; reads and team, contract and WBS writes have no own throttle. | 1 | 1 | 1 | Only members with `projects.wbs.manage` reach them; `throttle:60,1` on creating projects; API limits (baseline section 2). Budget recipients are found by reading every user of the tenant once per crossed threshold. | Review | backend-engineer | Accepted |
| E-01 | Elevation of privilege | A project lead gives a member a project role with more rights than the lead holds, or adds a user of another tenant. | 1 | 3 | 3 | `MemberController::guard` refuses a role whose permissions are not all held by the actor in the project; users and roles found under the global scope (baseline section 3, section 1.1 row "Deny by default"). | `ProjectTest.php` "manages the team and never grants more than one holds", "never mixes projects or tenants" | backend-engineer | Mitigated |
| E-02 | Elevation of privilege | A user reaches a project route of a project where the user has no role, or a role without the permission. | 1 | 3 | 3 | `permission:<key>,project` on every route with a project; the router enumerates all module routes in the test (baseline section 1.1 row "Deny by default"). | `CrossTenantHttpTest.php` "refuses every module route a role does not hold and changes nothing"; `tests/Feature/Authorization/RolesAndPermissionsTest.php` "checks the project of a route parameter"; `tests/Feature/Security/RouteAuthorizationTest.php` "covers every route with a permission check or an explicit access marker" | backend-engineer | Mitigated |
| E-03 | Elevation of privilege | A portal user is added as a member and gains internal rights through a project role. | 1 | 2 | 2 | The member picker lists no portal users; the store action does not refuse them, but the permission engine caps portal users at the portal ceiling (`UserType::Portal`). | `RolesAndPermissionsTest.php` "keeps portal accounts and internal roles apart"; code review | backend-engineer | Mitigated |
| E-04 | Elevation of privilege | A project lead removes the other project leads, or the last lead removes themselves, so the project has no lead. | 1 | 1 | 1 | Only removals of roles the actor holds in full; administrators and controllers keep tenant-wide rights and can add a lead again. | Review | product-owner | Accepted |
| SR-01 | Information disclosure | A user who holds only `projects.view` in a project reads every draft status report of it (highlights, risks, next steps), not only approved ones, in the page and over the API (`projects:read`). | 2 | 1 | 2 | Accepted by decision: a draft is working text of the project team, and `projects.view` is the right to see the project. Writing and approving also need `projects.view` (`permission:projects.view,project` before the right of the action), so a holder of only manage or approve reads nothing. The audit log holds ids, period and version, never the text. | `StatusReportTest` "asks for projects.view, manage and approve separately over the API", "writes the audit log with ids, period and version and never with the text" | product-owner | Accepted |
| SR-02 | Tampering | An approved status report is changed or deleted: through a request (status, figures, version, approver in the body), a query that skips the model, or a direct change in the database. | 1 | 2 | 2 | Requests carry only health and texts (`Fillable`); status, figures, version and approver are set with `forceFill` in `StatusReports`. The model refuses a change or delete of an approved report, a report born approved, and a draft made approved outside `seal()`; `StatusReports` answers 422. No DB trigger yet: a query that skips model events, or a database user, can still change a row (BL-003). | `StatusReportTest` "refuses to be made approved in any way but approving", "is changed or deleted only inside StatusReports, never by a query that skips the model" (scans app, modules and ee), "lets a request set no field but health and the texts", "seals an approved report" | backend-engineer | Mitigated, DB guard open (BL-003) |
| SR-03 | Tampering | The sealed content of an approved report is changed in the database and nobody notices. | 1 | 2 | 2 | At approval, `StatusReports::approve` writes an HMAC-SHA256 over the canonical sealed content (its id, tenant and author, the project, period, version, health, texts, figures, approver and time) into the audit entry of the approval, with the id of the key (derived from the application key with its own context, `ChainKeys::sign`, so it rotates with `APP_PREVIOUS_KEYS`); the audit chain protects that entry, no column is added, no text is logged. The doctor check `status_reports` goes over all approved reports of all tenants in chunks of 200 with a time budget of 20 seconds per run and continues where it stopped (the position and the failures are kept in `check_results`); it is critical, naming the ids, when one fails, and states how many were checked and verified. It is driven by the audit entries: an approved report with no approval entry (a forged status, a changed id) fails, one with more than one approval entry (a repeated approval after a direct status change, an inserted entry) fails, and a damaged seal fails; an entry without any seal (approved before BL-118) is skipped, not verified. A report whose stored data cannot be sealed (a float in the figures, text that is not UTF-8) counts as failed and does not stop the check or the doctor. An old application key dropped from `APP_PREVIOUS_KEYS` makes its seals unprovable, shown as failed with the word key. Partly mitigated, not prevented: the PDF and the API read are not verified when they are read, so a change shows until the next run of the doctor; a deleted report is not noticed, a changed status only when it makes an approved report without an entry (an approved report set back to a draft is not noticed); a change made together in the report table and the audit table, or by someone who knows the application key, is not noticed; removing the seal from the audit entry makes the report look like one from before BL-118 and is seen only by the audit chain check and a falling count of verified reports. The guard against all of this is BL-003. | `StatusReportTest` "sees a change made behind the model", "seals the content with a keyed hash", "checks an old seal with the key of its time", "checks the reports of every tenant in one run", "fails a report that is approved without any approval entry", "fails a report with a second approval entry", "stops at its time budget", "names a report with unreadable stored data as failed" | backend-engineer | Partly mitigated, limits above (BL-003) |
| SR-04 | Repudiation | A person approves a report they wrote themselves. | 2 | 1 | 2 | Accepted by decision: the report holds no money and no legal statement, so there is no separation of duties; approval is its own right (`projects.reports.approve`) and is audited with the approver. Product decision recorded here; it is to be revisited when the report is sent to customers or published (BL-060 later parts). | `StatusReportTest` "lets the project lead of the project manage and approve" | product-owner | Accepted |
| SR-05 | Elevation of privilege | A token with `projects:write` (given before for work package plans only) can now also write and approve status reports. | 1 | 1 | 1 | The scope only narrows: the user still needs `projects.reports.manage` or `.approve` and `projects.view` in the project. The label of the scope names the reports; to be named in the release notes. | `StatusReportTest` "serves the reports over the API with the scopes projects:read and projects:write" | security-engineer | Mitigated |
| SR-06 | Information disclosure | The figures of an approved report keep milestone names and cannot be erased, also not when a milestone is deleted or renamed later. | 1 | 1 | 1 | By design: a sealed snapshot is immutable. Names are project data, not personal data; no text of the report is copied to the log. At most 200 milestones are kept and `milestones_truncated` says when more qualified. | `StatusReportTest` "freezes the figures at approval", "says when the milestones of a report are cut off" | backend-engineer | Accepted |
| SR-07 | Tampering | The figures are read as if they were of the period: booked, approved and planned minutes are totals of the project to date, frozen at approval; the milestones and, since the figures per period, the hours of the period (`period_booked_minutes`, `period_approved_minutes`, work dates from the first to the last day) depend on the period. | 2 | 1 | 2 | Documented in the API description and in `as_of`; labelled "to date" and "in the period" on the page and in the PDF; reports sealed before the period figures lack them and show nothing, never 0; no money in the figures. | Review | backend-engineer | Accepted |
| D-02 | Denial of service | Many drafts, milestones or list requests make the list slow or the snapshot large. | 1 | 1 | 1 | At most 20 open drafts per project, 200 reports and 200 milestones per report; the numbers of a project are read once per list; `throttle:30,1` on writes. | `StatusReportTest` "keeps at most 20 open drafts in a project", "reads the time, the plan and the milestones once for all drafts of a list" | backend-engineer | Mitigated |

## 6. Invisible by default checklist

- [x] New routes carry the no-index headers: `SetSecurityHeaders` is prepended to every response (`bootstrap/app.php`); `tests/Feature/Security/InvisibleByDefaultTest.php` "marks every response as not indexable and without referrer" checks sample responses, not each Projects route. No downloads or shared links in this module.
- [x] No third-party requests: the module calls nothing outside the instance; notices go in-app and by the tenant's own mail.
- [x] No product name, version or framework exposed before login: the routes are behind sign-in, and the module texts are served only after sign-in (I-03).
- [x] Tokens never logged, never in referrer, never in outbound URLs: API tokens only in the `Authorization` header; notices carry relative links without tokens.

## 7. Finance and AI specifics

- Money: `budget_minor` is an integer in minor units (0 to 10^12) with an ISO 4217 currency; hour budgets and planned time are integer minutes (0 to 60,000,000). No floats.
- Time rounding: the contract of a work package sets `rounding_minutes` (1, 5, 6, 10, 15, 30 or 60) and `minimum_minutes` (0 to 480); a package without a contract rounds to the minute (ADR-0004 "Time rounding"). Timesheets applies the rule at approval.
- Budget alerts: each threshold (70, 90, 100 percent of approved minutes) once per contract, under a lock of the contract row; a new budget clears the sent thresholds.
- Numbering: project numbers `P-00001` per tenant under a lock of the tenant row; contract numbers unique per tenant (entered by the user, not generated).
- AI: none.

## 8. Residual risks and decisions

| Risk | Why it may be accepted | Accepted by | Review date |
|---|---|---|---|
| T-02: a project lead may change the contract link and the billable flag of a work package, which changes billable minutes, and approves the time. Proposed: require `projects.contracts.manage` in the project for a change of `contract_id` or `billable`, as for the customer and currency. | Audited by field name; invoices are finalized by finance. | Open: product-owner | 31.01.2027 |
| T-05: billable minutes follow the contract rule at approval, not at booking. | Decision of S-0947; changes are audited. | Open: finance-tax-expert | 31.01.2027 |
| R-01: moving a work package is not audited; removing a member deletes the row; no test for most audit entries. | WBS codes are copied into reports when they are generated. | Open: backend-engineer | 31.01.2027 |
| I-04: member picker shows all user names to project leads. | Needed to build a team. | product-owner, to confirm | 31.01.2027 |
| No REST endpoint for writes (API-first): team, contracts and WBS only in the browser. | Read API exists; writes follow. | Open: product-owner | 31.01.2027 |
| Role quotas per contract and month are not built. | Moved to 0.10 (BL-044). | Product owner, 7.12.2026 | 31.01.2027 |
| SR-01, SR-04: drafts of status reports are visible to every holder of `projects.view`, and the author may approve their own report. | No money and no legal statement in the report; the rights are separate and audited. | Decided 18.12.2026 by best practice (no money in this slice); the product owner may change it, recorded here (revisit before reports are sent or published) | 30.06.2027 |
| SR-02, SR-03: an approved report is sealed by the model and the domain code; a change behind the model is noticed by the seal check of the doctor (BL-118) but not prevented, as there is no database trigger yet. | Same state as the other approved data; prevention is BL-003. | Open: backend-engineer | 31.01.2027 |

## 9. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 08.12.2026 | Initial model: projects, team, contracts, budget alerts, WBS, read API | security-engineer (pending) |
| 2 | 18.12.2026 | Status reports (BL-060): rights, drafts, sealing, snapshot, scope `projects:write` widened | security-engineer (review of 18.12.2026) |
