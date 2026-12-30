# Threat model: Time tracking (Timesheets)

| Field | Value |
|---|---|
| Module key | `timesheets` |
| Edition | Community |
| Version of this model | 1 |
| Last updated | 08.12.2026 |
| Authors | backend-engineer |
| Independent reviewer | security-engineer |
| Status | Draft |
| Related ADRs and stories | ADR-0002, ADR-0003 (Light users book time), ADR-0004 (time as integer minutes, time rounding, no retroactive change), ADR-0006, docs/stories/0.9/E06-time-tracking.md (S-0944 to S-0948), QA-07 (days of 23 and 25 hours), BL-040 |

Rules: synthetic examples only; every threat has an owner, a mitigation that links to a control in `docs/security/security-baseline.md`, and a test or review gate that verifies it. Open high risks block the milestone.

This model covers what is built in `modules/Timesheets`: the week grid, the timer, submitting a week, approval and rejection, corrections of approved time, the month close and the REST API for the own time, plus the contracts `ApprovedTime` and the event `TimeApproved` that service reports, rates and invoices use.

---

## 1. Scope and assets

- What the module does: a person books whole minutes per work package and day (a cell) in the week grid, by API or with a timer that books real elapsed minutes per local day when it stops. Drafts and rejected entries can be changed; a submitted week goes to the approvers: project leads in their projects, administrators and controllers everywhere, never for their own time. Approved time is never changed or deleted; a correction is a new approved entry for the difference, by someone other than the owner, with a reason. A locked month refuses bookings, submissions, decisions and corrections; reopening needs a reason and is audited.
- In scope: `modules/Timesheets/Http/routes.php`, `TimesheetController`, `TimerController`, `ApprovalController`, `PeriodController`, `TimesheetApiController`, `Domain/Timesheets`, `Timers`, `TimeEntry`, `TimePeriod`, `Rounding`, `ApprovedEntries`, `TimeRejected`, tables `time_entries`, `time_periods`, `timers`, setting `timesheets.description_from_minutes` and `timesheets.day_warning_minutes`.
- Out of scope: valuation of time with rates (Rates), service reports and invoices built from approved time (own models), contracts and rounding rules themselves (Projects model).

| Asset | Classification | Why it matters |
|---|---|---|
| Approved time entries: duration and billable minutes, approver, time of approval | finance | Billed to the customer through service reports and invoices; must stay as approved (GoBD retention). |
| Correction entries with reason and author | finance | The only way to change approved time. |
| Locked months (`time_periods`) | finance | Protect periods that were reported or invoiced. |
| Drafts, descriptions, reject reasons | personal, internal | Work content of a person; descriptions may hold customer details. |
| Running timer | internal | Turns into booked time when stopped. |
| Audit entries `timesheets.*` | internal | Prove approvals, rejections, corrections, locks and reopenings. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| Anonymous visitor | Untrusted | None: every route is behind `auth` or a token. Module texts are served only after sign-in, see I-04. |
| Employee, external (`timesheets.view`, `timesheets.book`) | Medium, own time only | `GET /timesheets`, `PUT /timesheets/cells`, `POST /timesheets/timer`, `POST /timesheets/timer/stop`, `DELETE /timesheets/timer`, `POST /timesheets/submit` |
| Project lead (project role grants `timesheets.approve`) | Medium, project scope | The above, plus `GET`, `POST /timesheets/approvals` (`access:self`; the query holds the right) |
| Controller, administrator (`timesheets.approve`, `timesheets.correct`, `timesheets.lock_period` tenant-wide) | High, tenant scope, 2FA by role | The above, plus `POST /timesheets/entries/{entry}/corrections`, `GET`, `POST /timesheets/periods` |
| API client (token of a user) | Medium, scope bound, own time only | `GET /api/v1/timesheets/entries` (scope `timesheets:read`), `PUT /api/v1/timesheets/entries` (scope `timesheets:write`), `GET`, `POST /api/v1/timesheets/approvals` (scope `timesheets:approve`, named on its own when a token or an app asks for it, and the right of the person) |
| ServiceReports, Rates, Invoices | Trusted, same process | Contract `ApprovedTime`, event `TimeApproved` |
| Projects | Trusted, same process | `ProjectDirectory` (`mayBook`, `rounding`, `workPackages`), `BudgetWatch` |

## 3. Data flow diagram

```mermaid
flowchart LR
  B[Browser of the person] -- HTTPS, session, CSRF --> W[Week grid, timer, submit]
  A[API client] -- bearer token, timesheets:* --> X[TimesheetApiController: own time]
  L[Browser of the approver] -- HTTPS, session, CSRF --> AP[Approvals]
  C[Browser of the controller] -- HTTPS, session, CSRF --> PE[Corrections, month close]
  W --> T[Timesheets: user row lock, month check]
  X --> T
  AP --> T
  PE --> T
  T -- mayBook, rounding --> PD[Projects: ProjectDirectory]
  T --> DB[(time_entries, time_periods, timers)]
  T --> AU[(Audit log, hash chain)]
  T -- BudgetWatch --> BW[Projects: budget alerts]
  T -- TimeApproved event --> R[Rates, ServiceReports]
  SR[ServiceReports, Invoices] -- ApprovedTime --> AE[ApprovedEntries]
  AE --> DB
  T -- TimeRejected notice --> N[In-app and e-mail]
```

Trust boundaries:
1. Browser to application: `web`, `auth`, `verified`, `module:timesheets` and `permission:timesheets.*` per route; approvals carry `access:self` and check `timesheets.approve` anywhere in the controller and per project in `Timesheets::pendingFor` (`modules/Timesheets/Http/routes.php`).
2. API client to application: `throttle:api-ip`, `auth:sanctum`, `access:self`, `GuardApiRequest`, `throttle:api`, `module:timesheets`, `scope:` and `permission:` per route; both endpoints act on the token user's own time only.
3. Timesheets to Projects: only `ProjectDirectory` and `BudgetWatch`; to reports, rates and invoices: only `ApprovedTime` and `TimeApproved`.
4. Tenant to tenant: every table carries `tenant_id` with `BelongsToTenant`, composite foreign keys `(tenant_id, ...)` to users, projects, work packages and the corrected entry.

## 4. Permissions and tenant scope

| Action | Permission | Field-level restrictions | Tenant scope enforced by | Negative test |
|---|---|---|---|---|
| See and book the own week, timer, submit | `timesheets.view` / `timesheets.book`; booking only where `ProjectDirectory::mayBook` (member, open package, active project, project period) | No amounts in the module; billable minutes are shown | Global scope; queries filtered by the current user | `modules/Timesheets/tests/TimesheetTest.php` "refuses what must not be booked", "refuses a timer where the user cannot book" |
| Own time over the API | scope `timesheets:read` with `timesheets.view`, scope `timesheets:write` with `timesheets.book` | | Global scope, filter on the token user | "serves the API for the own time" |
| Own time on a task from the week, page and API (S-1842) | `timesheets.book`, and `work.view` in the project of the task: another task is not found, unless the person has own time on it, which can then only become less. An app needs `work:write` besides `timesheets:write` to change time on a task, and `work:read` to get its key and title | A task the person does not see any more is shown without key and title | Task and entry by global scope; the entry only of the person | `WorkTest.php` "refuses time on a task that is not seen, has another work package or no day left" |
| Approve or reject | `timesheets.approve` tenant-wide or in the project of the entry; never own entries, except while nobody else could approve and the person switched it on (S-1822) | | `Timesheets::pendingFor`, global scope; ids of others are ignored | "never lets anyone approve own time or time of other projects", "has the own time of a project lead approved by another approver" |
| Correct approved time | `timesheets.correct`; never own time, with the same exception (S-1822) | | Global scope, `findOrFail` 404 | "lets nobody correct the own time", "corrects with an entry for the difference" |
| Lock and reopen a month, list all entries of a month | `timesheets.lock_period`; reopening needs a reason | Descriptions of everyone's time are shown | Global scope, unique `(tenant_id, month)` | "locks a month for bookings, submissions, approvals and corrections" |
| Any route with an id of another tenant | none | | Global scope, 404; ids of another tenant in the input are refused or ignored | `tests/Feature/Tenancy/CrossTenantHttpTest.php` "answers every web address with an id of another tenant as missing and changes nothing", "answers every API address with an id of another tenant as missing and changes nothing", "refuses ids of another tenant inside the input"; "never reaches another tenant" |
| Any route without the role | none | | | `CrossTenantHttpTest.php` "refuses every module route a role does not hold and changes nothing" |

## 5. STRIDE analysis

Rate likelihood (L) and impact (I) as 1 (low) to 3 (high); risk = L x I. Risk 6 or higher is high. "Baseline" means `docs/security/security-baseline.md`.

| ID | Category | Threat (attacker, entry point, asset) | L | I | Risk | Mitigation (baseline control) | Verification (test, CI job, review) | Owner | Status |
|---|---|---|---|---|---|---|---|---|---|
| S-01 | Spoofing | A stolen session or token books, submits or approves time in someone's name. | 1 | 3 | 3 | Session controls, scoped tenant-bound tokens; tokens book and hand in only the own time; approving over the API (S-1825) needs a scope of its own, `timesheets:approve`, which no token of the time before has, and the right `timesheets.approve` of the person, and is written to the audit log with the token (baseline section 2). Project leads approve without a 2FA requirement; `timesheets.correct` and `timesheets.lock_period` are not in `TwoFactorRequirement::SENSITIVE_PERMISSIONS`, so a custom role holding them needs no 2FA. | `tests/Feature/Api/ApiTest.php` "keeps a token inside its tenant"; `CrossTenantHttpTest.php` "never accepts the token of one tenant at another" | security-engineer | Open (2FA for custom roles) |
| S-02 | Spoofing | A person approves the own time, directly or by sending its id. | 2 | 3 | 6 | `pendingFor` leaves out entries of the approver; ids that are not pending for the approver are ignored (baseline section 3 "Policies on every action"). A company in which nobody else holds a right to approve may switch it on for the only person who does (S-1822): on the page only, with a confirmation of its own; asked again at every approval; ended for good, with a notice to both, when somebody comes who could approve; every such approval, correction and payback is marked `approved_without_second_person`. | "never lets anyone approve own time or time of other projects", "has the own time of a project lead approved by another approver" | backend-engineer | Mitigated |
| T-01 | Tampering | Approved time is changed or deleted, through a booking of the same cell, a rejection merge or code. | 1 | 3 | 3 | Bookings change only drafts and rejected entries without `corrects_id`; `TimeEntry` refuses any update of an approved entry and any delete that is not a draft or rejected (model events); users with time cannot be deleted (`restrictOnDelete`) (baseline section 1.1 row "Finance integrity"). The guard lives in model events only: a query-builder update or delete, or a direct database write, bypasses it; there is no database trigger and no Semgrep rule against `delete()` on finance models yet. | "never changes or deletes approved time" | backend-engineer | Partly mitigated |
| T-02 | Tampering | A correction is used to change approved time without trace, by the owner, or in a closed month. | 1 | 3 | 3 | A correction is a new approved entry for the difference with reason, author (`approved_by`) and `corrects_id`; never for own time (403); never on a correction; refused in a locked month; at most the length of the local day; audit entry `timesheets.entry.corrected`, marked while nobody else could approve (S-1822) (baseline section 1.1 row "Finance integrity", section 8). | "corrects with an entry for the difference", "lets nobody correct the own time", "allows no more than 24 hours on a day by correction", "shows the approved entry and its correction side by side in the history", "locks a month for bookings, submissions, approvals and corrections" | backend-engineer | Mitigated |
| T-03 | Tampering | The billable minutes of a correction are computed with the contract rounding of today, not with the rule of the approval: after a change of the contract rounding, a correction re-bases the billable minutes of the whole entry. Example: 230 minutes approved under rounding 60 (240 billable); the contract changes to rounding 1; a correction to 229 minutes gives -11 billable minutes. | 1 | 2 | 2 | Only the billable flag is kept as approved (`$entry->billable_minutes !== 0` in `Timesheets::correct`); the rule itself is read again from `ProjectDirectory::rounding`. Contracts are changed only by administrators and controllers and audited (Projects model T-05). | "keeps time that was not billable as it was approved", "corrects with an entry for the difference" (same rule only) | finance-tax-expert | Open |
| T-04 | Tampering | Booking more time than a day has, booking on packages where the person is not a member, or in another tenant's package. | 2 | 2 | 4 | `mayBook` (member, open package, active project, project period), sum of the local day at most 1380, 1440 or 1500 minutes in the zone of the person, whole minutes 0 to 1560, dates 2000 to 2100 (baseline section 1.1 row "Input validation"). | "allows no more than 24 hours on a day over all packages", "takes the limits of a day and the leap day", "measures whole days of 23 and 25 hours", "books and corrects the 25 hours of the clock change by HTTP (QA-07)", "refuses what must not be booked", "never reaches another tenant"; `CrossTenantHttpTest.php` "refuses ids of another tenant inside the input" | backend-engineer | Mitigated |
| T-05 | Tampering | A month that was reported or invoiced is reopened and time is approved or corrected in it. | 1 | 3 | 3 | Reopening needs `timesheets.lock_period` and a reason and writes `timesheets.period.reopened` with the reason; approved time stays unchanged even then; reports mark themselves outdated on a correction (service reports model). No fresh password is asked. | "locks a month for bookings, submissions, approvals and corrections" | backend-engineer | Mitigated |
| T-06 | Tampering | Two requests for the same person book the same cell or the same day at once and pass the day limit. | 1 | 2 | 2 | Every booking, timer stop, rejection merge and correction locks the row of the person first; one draft per cell. | "empties a cell with zero and has one entry per cell", "keeps one entry per cell when the submitted time comes back beside a new draft", "books the timer, adds to the cell and runs only once" | backend-engineer | Mitigated |
| R-01 | Repudiation | An approver denies an approval or rejection, a controller a correction or a reopening. | 1 | 2 | 2 | `timesheets.entry.approved`, `.rejected`, `.corrected`, `timesheets.period.locked`, `.reopened` in the hash-chained audit log; approver and time on the entry (baseline section 8). | "submits a week and lets the project lead approve it", "locks a month for bookings, submissions, approvals and corrections", "tells the owner and the audit log when merging shortened a description"; `tests/Feature/Audit/AuditLogTest.php` "offers no way to change, delete or hand-write an entry" | backend-engineer | Mitigated |
| R-02 | Repudiation | Two project leads of one project approve each other's time, and a corrector approves his own correction without a second person. | 2 | 2 | 4 | Both are audited with the actor; corrections need a reason. No four-eyes rule beyond "never the own time". | Review | product-owner | Open |
| I-01 | Information disclosure | A user reads time of others: other people's weeks, approvals of other projects, or time of another tenant. One exception: who decides on an absence sees a count of booked days (absences.md, I-05). | 1 | 2 | 2 | The week and the API filter on the current user; approvals only through `pendingFor`; the month list only for `timesheets.lock_period`; global scope (baseline section 3). | "never lets anyone approve own time or time of other projects" (other lead sees no entries), "serves the API for the own time"; `CrossTenantHttpTest.php` "lists nothing of another tenant" | backend-engineer | Mitigated |
| I-02 | Information disclosure | Rates or amounts of time leak through the time screens. | 1 | 2 | 2 | The module shows minutes only; amounts belong to Rates with its field permissions (baseline section 3 "Field-level permissions"). | "rolls time up into work package and project, and shows no amounts" | backend-engineer | Mitigated |
| I-03 | Information disclosure | The reject reason, written by the approver, goes by e-mail to the person. | 1 | 1 | 1 | Notices are in-app and by e-mail only by the person's choice, without tracking, with a relative link; user data is escaped in e-mails (baseline section 6.1 INV-07). | "returns time with a reason and tells the person once" | backend-engineer | Mitigated |
| I-04 | Information disclosure | Before sign-in, the public string bundle `GET /strings/{chain}/{version}.json` (`access:public`) carries the texts of the `timesheets` module. | 2 | 1 | 2 | The public bundle holds core texts only; module texts (lang catalogs) are served only after sign-in from `GET /strings/signed-in/{chain}/{version}.json` (`auth`, BL-033, baseline section 6.1 INV-09). | `tests/Feature/I18n/StringsTest.php` "serves the texts of the modules only after sign-in" | backend-engineer | Mitigated |
| I-05 | Information disclosure | A person who may set the rate of an entry does so on their own time and it is approved without anybody noticing; telling about it shows approvers without the price right that a rate was changed (BL-065). | 1 | 2 | 2 | The approval list says that a rate was entered by hand, never the amount or the reason; the change needs `rates.override_entry` and `rates.view_sales` and is audited (`rates.entry_rate.set`). | "tells the approver that a rate was entered by hand, not what it is" | backend-engineer | Accepted |
| I-06 | Information disclosure | The utilization of a single person is worked out from the numbers of a team: of a small one, of one in which only one person works for customers, from two departments, by the head who knows the own part, from hours and minutes, or by looking twice while people come, go or enter time (S-2036, S-2037). | 2 | 3 | 6 | `timesheets.people_figures` starts at own, also in companies that were there before; `timesheets.people_least` is never below 3; `timesheets.view_utilization` is in no role at the start. The least number is counted for each figure with the people who have hours in it, without who looks, and `SmallGroups` hides one more group, decided over the whole company. Teams are shown in whole percent and only for months that are over. Past months keep the people of a department as they were (`department_stays`), also those whose name was removed. Who has no first day begins with the account, the first working time or the first booking, so nobody appears in the past. | "hides too few people, and one more so that they cannot be worked out", "hides the hours of the one person who works for customers, whoever else is there", "does not count who looks", "keeps the past of a team when people without a first day come later", "counts past months in the department people were in then", "still counts somebody whose name was removed" | backend-engineer | Open: review |
| I-07 | Information disclosure | Hours of single people reach somebody over the list of figures or the page of a person, although the company shows own figures or teams only (S-2037, S-2044). | 2 | 3 | 6 | `by=person` and the page follow `PeoplePrivacy`; whoever may not look gets the own row or 404. Every look is in the audit log once for each person and day of the company. The person sees who looked, on how many days and when last, on the own page, over the API and in the export. | "writes down once a day who looked at a single person, and tells that person", "tells a person every look of a year by name"; `modules/Projects/tests/FigureListTest.php` | backend-engineer | Open: review |
| I-08 | Information disclosure | A last working day that is still to come is read from the available hours of a colleague. | 2 | 2 | 4 | Whoever may not manage users gets available hours without a last day that is to come; the own ones are exact. | `modules/Absences/tests/HoursToWorkTest.php` | backend-engineer | Open: review |
| T-07 | Tampering | Somebody lowers the least number, or switches on single people, and nobody notices. | 2 | 2 | 4 | `core.settings.manage`, the password and `sensitive:settings` on the page of its own as for every setting, audit log; everybody is told when the step changes or the least number goes down. | "asks for the password before the privacy of people or a target changes", "tells everybody once", `tests/Feature/Auth/ConfirmationGraceTest.php` | backend-engineer | Open: review |
| E-03 | Elevation of privilege | Who manages users makes themselves the head of a department to see its utilization. | 2 | 2 | 4 | Refused without `timesheets.view_utilization`, and so is adding people to the own department; the routes of departments ask for the password (`sensitive:users`). | `tests/Feature/Users/DepartmentTest.php` | backend-engineer | Open: review |
| D-01 | Denial of service | Many bookings, a timer left running for months, or large approval batches. | 1 | 1 | 1 | `throttle:240,1` on cells, `throttle:60,1` on starting the timer, API limits per token; at most 500 ids per decision and 500 rows on the approval page, 200 per month page, API ranges of at most 93 days; descriptions at most 10,000 characters; a timer stop books day by day and keeps the timer when a day cannot be booked. | "refuses a timer note above 2,000 characters and keeps the timer", "keeps the timer running when its note no longer fits the cell"; `ApiTest.php` "limits each token to 60 requests a minute" | backend-engineer | Mitigated |
| E-01 | Elevation of privilege | An employee approves, corrects or closes months; a project lead approves in a project he does not lead. | 1 | 3 | 3 | `permission:timesheets.correct` and `permission:timesheets.lock_period` on routes; approvals check `timesheets.approve` anywhere, then per project (baseline section 1.1 row "Deny by default"). | "never lets anyone approve own time or time of other projects"; `tests/Feature/Authorization/RolesAndPermissionsTest.php` "lets an employee who leads one project approve times in that project only"; `CrossTenantHttpTest.php` "refuses every module route a role does not hold and changes nothing"; `tests/Feature/Security/RouteAuthorizationTest.php` "protects every reviewed "self" route with authentication" | backend-engineer | Mitigated |
| E-02 | Elevation of privilege | A lead who left the project keeps approving or booking. | 1 | 2 | 2 | Project roles count only between `joined_on` and `left_on`; `mayBook` checks the membership on the day booked. | "sends no budget notice to a lead who left the project"; `modules/Projects/tests/ProjectTest.php` "shows a project lead only own projects" (left lead refused) | backend-engineer | Mitigated |

## 6. Invisible by default checklist

- [x] New routes carry the no-index headers: `SetSecurityHeaders` is prepended to every response (`bootstrap/app.php`); `tests/Feature/Security/InvisibleByDefaultTest.php` "marks every response as not indexable and without referrer" checks sample responses, not each Timesheets route. No downloads or shared links in this module.
- [x] No third-party requests: the module calls nothing outside the instance; notices go in-app and by the tenant's own mail.
- [x] No product name, version or framework exposed before login: the routes are behind sign-in, and the module texts are served only after sign-in (I-04).
- [x] Tokens never logged, never in referrer, never in outbound URLs: API tokens only in the `Authorization` header; notices carry relative links without tokens.

## 7. Finance and AI specifics

- Durations: integer minutes, never floats; `duration_minutes` is what was worked, `billable_minutes` follows the contract rounding (step and minimum, `Rounding::billable`) or is 0 on a package that is not billable. Billable minutes are set again at approval with the rule of that day; corrections see T-03.
- Time zones: the timer stores `started_at` in UTC and splits real elapsed minutes per local day of the person (zone of the person, else of the tenant), also on days of 23 and 25 hours; the week grid opens today in that zone; weeks run Monday to Sunday.
- Immutability: approved entries are never changed or deleted; corrections are new approved entries for the difference with reason and author, never by the owner, never of a correction. The guard is in model events (T-01).
- Closed periods: a locked month refuses bookings, emptying cells, submissions, approvals, rejections and corrections; reopening needs a reason and is audited; the close lists unapproved entries first.
- Money: none in this module; rates are snapshotted by the Rates module on `TimeApproved` (ADR-0004 "No retroactive change").
- AI: none.

## 8. Residual risks and decisions

| Risk | Why it may be accepted | Accepted by | Review date |
|---|---|---|---|
| T-01: immutability of approved time rests on model events; no database trigger, no Semgrep rule against bulk updates or deletes of `time_entries`. | All current code paths use model methods; the audit chain records approvals and corrections. | Open: backend-engineer, security-engineer | 31.01.2027 |
| T-03: corrections use the contract rounding of today for the whole corrected value. Proposed: keep the rule of the approval on the entry, or compute the billable difference with it. | Contract changes are rare and audited. | Open: finance-tax-expert | 31.01.2027 |
| R-02: no four-eyes rule between two leads of one project, and the corrector approves the own correction. | Both audited with actor and reason; story S-0947 asks only for "not the own time". | Open: product-owner | 31.01.2027 |
| S-01: approvals by project leads without 2FA; `timesheets.correct` and `timesheets.lock_period` do not force 2FA for custom roles; reopening a month asks for no fresh password. | Default holders of correct and lock (administrator, controller) need 2FA by role. | Open: security-engineer | 31.01.2027 |
| S-02: the only person of a company approves the own time and expenses (S-1822). Who is alone and can also deactivate people could send the second person away for a moment. | Nobody else is there to look; the deactivation, the setting and each approval stand in the audit log, and the second person is told on return, also when it is off again by then. The same holds for taking away the role or the project; who gets the right again is told only while it is on. While it is on, a token with `timesheets:write` of this person hands in time that is approved at once. | Open: awaiting the product owner | 31.01.2027 |
| No REST endpoint for corrections and the month close (API-first). | Approvals (S-1825) and the timer have one. | Open: product-owner | 31.01.2027 |
| I-06: hours of a project have no least number, and who approves the time of the whole company sees the weekly hours of all together. In a project with one person the hours are those of this person. | Project hours are needed to run a project; the page says so to everybody. | Open: product-owner | 31.03.2027 |
| I-06: who looks at a finished month before and after a late change sees that something changed, and by how much in whole percent. | It does not say whose time it was, unless the viewer knows it from elsewhere. The page says so. | Open: security-engineer | 31.03.2027 |
| I-06: a head knows the hours of more members of the team than the own ones, because they told them. | No least number helps against people who share what they know; a company can raise the number. | Open: security-engineer | 31.03.2027 |
| I-06: with the name of a person the last working day is removed as well. When it was before the closing of the account, the days between count as available in past months. | Rare, and it changes a sum only. | Open: product-owner | 31.03.2027 |
| I-06: before the update nobody wrote down since when people are in a department; they count there from the beginning. | Nothing better is known. | Open: product-owner | 31.03.2027 |

## 9. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 08.12.2026 | Initial model: booking, timer, approval, corrections, month close, own-time API | security-engineer (pending) |
| 2 | 17.12.2026 | A time entry and a timer carry the job they are booked in (`job_role_id`, optional on booking, timer, capture): only an own job of the project is taken; the approval audits it (BL-113, rates.md T-06) | security-engineer |
| 3 | 26.12.2026 | Time on tasks set in the week, search for tasks to add (S-1842) | security-engineer (review of 26.12.2026, no finding) |
| 4 | 26.12.2026 | Approvals by a deputy, `approved_for` (S-1844) | security-engineer (review of 26.12.2026, 1 low in BL-226) |
| 5 | 29.12.2026 | Utilization of persons and teams, who sees figures of people (S-1919, S-2036, S-2037) | security-engineer (pending) |
| 6 | 30.12.2026 | Repairs of the security review of controlling: least number for each figure and without who looks, whole percent and finished months, departments of the past, looks, last day, password, head of a department (I-06 to I-08, T-07, E-03) | security-engineer (pending) |
