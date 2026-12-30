# Threat model: Planning

| Field | Value |
|---|---|
| Module key | `planning` |
| Edition | Business |
| Version of this model | 3 |
| Last updated | 30.12.2026 |
| Authors | backend-engineer |
| Independent reviewer | security-engineer |
| Status | Accepted by the reviewer; I-04 waits for the product owner |
| Related ADRs and stories | ADR-0002, ADR-0003, S-1925, S-1926, S-2034, S-2037 |

Rules: synthetic examples only; every threat has an owner, a mitigation and a test or review gate that verifies it. Open high risks block the milestone.

---

## 1. Scope and assets

- What the module does: it keeps planned hours of people on work packages and shows hours available against hours planned.
- In scope: `ee/modules/Planning`, `TeamHours::days()` and `waiting()`, `JobRoleCatalog::holders()`, `WorkBreakdown::assign()`, `PeoplePrivacy::looked()` for several people.
- Out of scope: how hours to work are counted (Absences model), the setting for figures of people (Timesheets model).

| Asset | Classification | Why it matters |
|---|---|---|
| Absences of a person | near to health data | A week with fewer hours, a refused day or a moved plan tells that somebody is away. |
| Load of a person over all projects | confidential | Says how much somebody has to do, and for whom others plan. |
| Projects a person may not see | confidential | A name or an id tells of a customer. |
| That somebody leaves | confidential | Known to those who manage people before others. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| `planning.view` in a project or the company | Medium | `/planning`, `/planning/projects/{project}` |
| `planning.plan` in a project or the company | Medium | the same, `/planning/allocations` and `/planning/allocations/preview` |
| API client | Medium, scope bound | `/api/v1/planning/capacity`, `/api/v1/planning/allocations`, scopes `planning:read`, `planning:write` |

## 3. Threats

| ID | Category | Threat | Likelihood | Impact | Risk | Mitigation | Verified by | Owner | Status |
|---|---|---|---|---|---|---|---|---|---|
| I-01 | Information disclosure | A lead reads or changes the plan of another project, or moves hours into it. | 2 | 3 | 6 | Project, package and allocation are looked up through the projects in sight and the right there, else 404; without the right in any project the route answers 403 whatever is asked. | "lets plan only in the own project, and only its members" | backend-engineer | Mitigated |
| I-02 | Information disclosure | Available hours, too much or hours in other projects of a person reach somebody who may not see figures of people. | 3 | 3 | 9 | Every one of them asks `PeoplePrivacy::mayLook()` and is left out otherwise; each look is written down. | "tells who may not see figures of a person nothing about the person", "shows who may not see figures of single people only the hours planned in the own projects" | backend-engineer | Mitigated |
| I-03 | Information disclosure | An absence is found out by trying: a refused day, hours that stand on other days, a sum that differs. | 3 | 3 | 9 | Planning is never refused because of an absence; the days are left out, and for the capacity the hours are spread over the working days of the company; hours for each week are counted by the days of the company, so their sum is the same for everybody. Hours that nobody does any more are counted evenly over the working days of the company, never from the days as they were spread; so is what stays with somebody who left. That an absence is asked for is told to a token only with the scope `absences:read`. | "never refuses because the person is away: the hours stand on the days that would be worked", "gives each week its hours, and a cut week its share by the days of the company", "counts open hours evenly from the earlier of last day and closed account, so they tell of no leave (P7, P8)", "says only to a token that may read absences that one is asked for (P16)" | backend-engineer | Mitigated |
| I-04 | Information disclosure | The kind of an absence is told. | 2 | 3 | 6 | No answer has a kind; an absence asked for is a mark for who decides on the person, of whatever kind. | "works out a week with leave, the team, and leaves tentative hours out when asked", "lowers nothing for leave that is only asked for, and marks it for who decides" | backend-engineer | Mitigated |
| I-05 | Information disclosure | A last day still to come shows as hours that end. | 2 | 3 | 6 | Available hours are read for the viewer (`TeamHours::days()` with the viewer). Spreading never uses a last day still to come, whoever saves, because others see the stored days later; the hours after it stand as too much for those who know. | "hides from who sees figures, but does not manage people, that somebody leaves", "spreads the same whoever saves, so that no day tells of a last one still to come (P2)" | backend-engineer | Mitigated |
| I-06 | Information disclosure | The load of a department tells of one person, by itself or as a difference. Whoever gets it sees the planned hours by name, or plans them, so everything in it that depends on an absence can be worked out. | 3 | 3 | 9 | Nothing in it depends on an absence: hours are spread evenly over the working days of the company and measured by the hours to work as if nobody had leave; who counts behind it is decided by planned hours alone. Only with the right for the company and where the company shows teams; decided over the whole company and not by the filters; only by week, in steps of ten percent, tentative hours always in it. No look is written down, because the row tells nothing of one person (N1). | "shows teams in steps of ten percent, and none with too few people that somebody planned for", "shows the same load of a department whether or not somebody in it has leave, and writes no look at anybody down (P1, N1)" | backend-engineer | Mitigated |
| I-07 | Information disclosure | The refusal of a person tells whether an account exists. | 1 | 2 | 2 | The same words for who is not in the project, left, belongs to another company or does not exist. | "lets plan only in the own project, and only its members" | backend-engineer | Mitigated |
| T-01 | Tampering | Hours of a person are planned by who only sees the plan, or without a license. | 1 | 2 | 2 | `planning.plan` at the route and in the project; without a license the module reads only. | "lets who only sees the plan change nothing", "can be read without a license, and changes nothing then" | backend-engineer | Mitigated |
| T-02 | Tampering | A plan becomes booked time, cost or an invoice. | 1 | 3 | 3 | No figure and no time entry reads the tables of this module. | "books no time and costs nothing" | backend-engineer | Mitigated |
| D-01 | Denial of service | One wrong year or a long period keeps the server busy. | 2 | 2 | 4 | Start at most two years back and five ahead, at most a year long, 13 weeks or 12 months at once, 200 people, 500 allocations; limits of requests for pages and tokens. The working days of the company are read once for all plans of an answer; days are read only for people whose figures are given out, and not as models. | "refuses what cannot be planned, at the field", "opens the page before anything is planned, asks the database no more for many people than for few, and refuses wrong days", "asks the database no more for many plans by week than for one, where figures are not shown (P3)", "reads a list of many plans over a year without keeping every day of people whose figures are not shown (P4)" | backend-engineer | Mitigated |
| T-03 | Tampering | Two people give out the same open work, or the last one to save undoes what another one planned meanwhile. | 2 | 2 | 4 | The plan is locked while it is changed and its version compared; hours of who left are given away only while some are open; what is left with the person is in the audit log. | "gives open work away once, and changes nothing that somebody else changed meanwhile (P5, P11, P13)" | backend-engineer | Mitigated |
| I-08 | Information disclosure | Hours are planned only to measure something, for example very many in one week to read available hours from a percentage. | 2 | 3 | 6 | See I-06: there is nothing to measure. At most 24 hours can be planned for each day of the period. | "shows the same load of a department whether or not somebody in it has leave, and writes no look at anybody down (P1, N1)" with 600,000 minutes, "refuses what cannot be planned, at the field" | backend-engineer | Mitigated |

## 4. Accepted and open risks

| Risk | Why | State | Review by |
|---|---|---|---|
| I-04: who may see figures of a person and also sees "absent" in the team calendar can conclude work from home when the hours stay. | The same holds for the utilization (S-1919); the company switches it on, and each look is written down. | Open: product-owner | 31.03.2027 |
| I-06: who plans hours for the whole company can, with many changes that are all in the audit log, work out the agreed working hours of a department, in a small one also of a single person, and see when they change. | It says nothing of an absence, a last day still to come or booked time; it needs the right to plan for the whole company and dozens of saved changes. | security-engineer, 30.12.2026 | 31.03.2027 |
| I-03: after somebody left, the open hours counted evenly can differ from the stored days. Example: 80:00 over ten days with two days of leave in the first week stand as 10:00 on eight days; when the person leaves after that week 40:00 are open, not 50:00. | The difference is seen by nobody: days of who left are not given out, and the page, the notice and the giving away all count evenly. | Open: security-engineer | 31.03.2027 |

## 5. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 30.12.2026 | Initial model | security-engineer: not accepted |
| 2 | 30.12.2026 | Repairs after the review: I-03, I-05, I-06, D-01; new I-08, T-03 | security-engineer |
| 3 | 30.12.2026 | No look is written down for rows of departments (N1), residual risk of I-06 in full | security-engineer |
