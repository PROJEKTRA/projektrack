# Threat model: Absences

| Field | Value |
|---|---|
| Module key | `absences` |
| Edition | Community |
| Version of this model | 3 |
| Last updated | 25.12.2026 |
| Authors | backend-engineer |
| Independent reviewer | security-engineer |
| Status | Draft |
| Related ADRs and stories | ADR-0002, ADR-0003 (Light users ask for absences), docs/stories/0.9/E15-should-have.md (S-0998), BL-078 |

Rules: synthetic examples only; every threat has an owner, a mitigation and a test or review gate that verifies it. Open high risks block the milestone.

---

## 1. Scope and assets

- What the module does: a person asks for an absence with a type, days, a note and a deputy. Somebody with `absences.approve` approves or rejects it. Vacation is counted in half days per year. The team calendar shows who is away; the timesheet takes no booking on a whole approved day off.
- In scope: `modules/Absences`, the contract `DaysOff` of Timesheets and its answer `TimesheetDaysOff`.
- Out of scope: booking of time (Timesheets model), roles and permissions (core).

| Asset | Classification | Why it matters |
|---|---|---|
| Type of an absence (sick leave, personal) | special category (health), GDPR Art. 9 | Must reach only the person and who may know it. |
| Note of the person, reason of a decision | may hold health data | Free text; encrypted in the database. |
| Days and vacation balance | personal | Decide on free time and presence. |
| Audit entries `absences.*` | internal | Prove who decided. Without the type. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| Anonymous visitor | Untrusted | None: every route is behind `auth` or a token. |
| Employee, project lead (`absences.request`) | Medium | `GET`, `POST /absences`, `GET /absences/team`, `POST /absences/{absence}/cancel` for the own ones |
| Approver (`absences.approve` in a role of the company) | High | `GET`, `POST /absences/approvals`, cancelling with a reason |
| Who manages (`absences.manage`) | High | `GET /absences/manage`, vacation and region of a person, company days |
| API client | Medium, scope bound | `/api/v1/absences`, scopes `absences:read` and `absences:write`, with the permissions of the token user |
| Timesheets | Trusted, same process | Contract `DaysOff`, for the owner of the timesheet only |

## 3. Threats

Rate likelihood (L) and impact (I) as 1 (low) to 3 (high); risk = L x I.

| ID | Category | Threat | L | I | Risk | Mitigation | Verification | Status |
|---|---|---|---|---|---|---|---|---|
| E-01 | Elevation of privilege | A project lead adds anybody to a project of their own and so decides on that person, or adds a friend who decides on the lead. | 2 | 3 | 6 | Only a role of the company gives the right to decide; roles in projects do not count. Where the company chooses the leads of the projects for a person (S-1844), this does not hold for a person who may create projects or choose members: everybody with the right decides on them. The leads decide only through places somebody gave who may choose members in the whole company (`project_members.added_in_project`): whom a lead has added, and whom a lead has made a lead, does not count, so everybody with the right decides on them. Places from before 0.29 do not count until they are given again. The page says so where it is chosen. Residual, low: another lead of a project a person leads can take that place away, and then the leads decide on the person where an administrator has put both; whoever holds a role of their own with the right over members but not over absences can decide in this way too; a lead sees the approved days of people in the project as "absent" (I-04). | `AbsenceTest.php` "lets nobody decide through the role in a project, however it was come by", `DeputyTest.php` "does not leave the decision to the leads for somebody who chooses them (E-01)", "does not let a lead decide on people a lead has put into the project (E-01)" | Mitigated |
| E-02 | Elevation of privilege | A person approves the own absence or raises the own vacation. | 2 | 2 | 4 | Own requests are left out of every decision; the own vacation is refused while somebody else may set it; alone in the company it is approved at once and audited as such. A carry-over for chosen people is refused for oneself in the same way, and for a number entered by hand; into a year to come only from December on (S-1846). | "approves or rejects with a reason, never the own, and a decided one only once", "approves at once when nobody else could decide, and says so in the audit log", "lets nobody set the own vacation while somebody else can, and keeps a region that is not sent" | Mitigated |
| I-01 | Information disclosure | Colleagues learn who is ill. | 2 | 3 | 6 | Everybody without `absences.view_reasons` gets "absent" for every type, also who decides, so the hidden types do not follow from the shown ones; only while a request waits its approver sees types that are not private, because a vacation takes days. The note comes only with the type. | "shows why somebody is away only to who may know" | Mitigated |
| I-02 | Information disclosure | Health data leaves by e-mail, the audit log or a copy of the database. | 2 | 3 | 6 | Note and reason are encrypted; notices and audit entries name neither the type nor the reason. | "approves or rejects with a reason, never the own, and a decided one only once", "shows why somebody is away only to who may know" | Mitigated |
| I-03 | Information disclosure | Who manages vacation compares balances with days away and infers sick leave. | 1 | 2 | 2 | By default the same roles hold `absences.view_reasons`; the administrator guide says so. | Review | Accepted |
| I-04 | Information disclosure | Absences of another tenant or of strangers. | 1 | 3 | 3 | Tenant scope on every table, composite foreign keys; without `absences.view_team` only people of shared projects; an absence the user may not decide on is answered as missing. | `CrossTenantHttpTest.php`, "shows people of the own projects only, and everybody to who may see the team" | Mitigated |
| I-06 | Information disclosure | Choosing who gets a task tells that a colleague is away (PRD-ABS-08). | 2 | 1 | 2 | Only approved absences that cover today, only the last day, never the type or note; only to who holds `absences.request` and only about people they see in the team calendar; an API token also needs `absences:read`; work done elsewhere (remote, training, travel) is not shown. Residual: the length of a sickness leave shows to colleagues of the project, as in the team calendar. | "says where somebody is chosen until when a colleague is away, never why" | Accepted |
| I-05 | Information disclosure | Whoever decides on an absence learns about booked time through `WorkedTime`, also in drafts and without a timesheet right. | 2 | 1 | 2 | A count only, only on waiting requests the viewer may decide, only over the requested working days, nothing with Timesheets switched off. Anything more (dates, minutes, projects) needs a timesheet right and over the API `timesheets:read`. | "tells the approver on how many of the days time is booked already" | Accepted |
| I-07 | Information disclosure | The number of people at work tells the sort of an absence (remote work is no absence from work), what is only asked for, or the working days of a colleague (S-1843). | 2 | 1 | 2 | Who may not know the sort counts every approved absence as not there; requests that wait change no number; only of people the viewer sees; a project the viewer may not choose is answered as missing. On which weekdays a colleague works can be read from a project of one other person: accepted, the day itself is no secret in a team. | `AbsenceTest.php` "tells nobody by the number that a colleague works away from the office", "shows only the people of a project, and offers only projects a person may choose" | Mitigated |
| I-08 | Information disclosure | The team calendar tells colleagues from when to when somebody is away by the hour (S-1854). | 2 | 1 | 2 | Off until the company switches it on; only approved ones, only to who sees the day of the person already, and without `absences.view_reasons` as "absent". Illness is never taken by the hour, so times beside "absent" tell that it is vacation, personal reasons or overtime; that stays. | `HourlyLeaveTest.php` "says in the calendar when, and leaves the person there for the day" | Accepted |
| T-01 | Tampering | Two requests at once take the same days. | 1 | 2 | 2 | The row of the person is locked; decisions lock the request and check its state again. | "refuses periods without a working day, overlaps and wrong input" | Mitigated |
| T-02 | Tampering | Holidays changed later change decided absences. | 1 | 1 | 1 | The days are stored with the request. | "lets the region of a person win over the one of the company, and company days count as off" | Mitigated |
| R-01 | Repudiation | An approver denies a decision. | 1 | 2 | 2 | Hash-chained audit log, decider and time on the request, requests are never deleted; a reason is required to reject or to cancel for somebody else. | "cancels: the own before it begins, later only an approver" | Mitigated |
| D-01 | Denial of service | The team page or the own page multiplies queries. | 1 | 2 | 2 | Who may decide is asked once per page, not per day; 200 people per page; at most 366 days per request; `throttle:60,1` on new requests. | "asks the database no more for many people and days than for few" | Mitigated |
| E-04 | Elevation of privilege | A deputy gets or keeps the right of the person who is away to approve time and expenses (S-1844). | 2 | 3 | 6 | Off until the company switches it on. Asked for on every use: approved absence of today, module on, person active, no deputy of a deputy, none while looking as somebody else. Only `timesheets.approve` and `expenses.approve`, only what the person may decide on, never the deputy's own; no paying back, no accounts, no approved expenses. Second factor where the roles of the person need one. Kept in `approved_for`, `decided_for` and, also for absences, the audit log (`stands_in_for`), also when a deputy cancels an absence or ends a deputy. Ended at once by the person or whoever decides on them, without changing the absence; the person is told when somebody else does. A half day lends the right for the whole day. | "lets the deputy approve time and expenses while the approver is away", "lends the right only while the absence runs", "lends no other right", "asks the deputy for a second factor", "does not hand the right on" |
| E-03 | Elevation of privilege | An open session or a connected app changes the holidays or the usual week of everybody, and with them hours and balances (S-1788). | 2 | 3 | 6 | `core.settings.manage` and a fresh password on the page; over the API the scope `core:admin`, which no app gets and which lasts 30 days. Hours handed in and locked months do not move; each change is in the audit log. | `modules/Absences/tests/UsualTimesTest.php` "asks for a fresh password, and lets no connected app change what counts for everybody", "refuses a day hours were handed in for, or in a locked month" | Mitigated |

## 4. Residual risks

| Risk | Why it may be accepted | Accepted by | Review date |
|---|---|---|---|
| I-03 | Needs a custom role that splits two permissions. | Open: product-owner | 31.01.2027 |
| A change of `APP_KEY` makes notes and reasons unreadable, as all encrypted data. | `projektrack:key:rotate` keeps the old key and writes them anew (S-1881, `KeyChangeTest`). | Repaired 28.12.2026 | - |

## 5. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 10.12.2026 | Initial model, after the first independent review of the module | security-engineer (pending) |
| 2 | 17.12.2026 | Booked days on the approval list (I-05) | security-engineer |
| 3 | 25.12.2026 | Holidays and usual week of the company from a day on (S-1788) | Findings of the security review of 25.12.2026 repaired, retest open |
| 4 | 26.12.2026 | People at work, project and year in the team calendar (S-1843, I-07) | security-engineer (review of 26.12.2026, no finding) |
| 5 | 26.12.2026 | Deputies decide on time and expenses, project leads on absences (S-1844) | Findings of the security review of 26.12.2026 repaired, retest open |
| 6 | 26.12.2026 | Carry-over for chosen people (S-1846, E-02) | Findings of the security review of 26.12.2026 repaired, retest open |
| 7 | 26.12.2026 | Leave by the hour, preview of a working time (S-1854, I-08) | security-engineer (review of 26.12.2026, 1 low about counting anew repaired) |
| 8 | 28.12.2026 | Leads decide only on people whom somebody with a right for the whole company put into the project (E-01, R28-20) | security-engineer (review and retest of 28.12.2026, nothing above low open) |
