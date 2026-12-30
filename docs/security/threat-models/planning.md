# Threat model: Planning

| Field | Value |
|---|---|
| Module key | `planning` |
| Edition | Business |
| Version of this model | 1 |
| Last updated | 30.12.2026 |
| Authors | backend-engineer |
| Independent reviewer | security-engineer (pending) |
| Status | Open: review |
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
| I-01 | Information disclosure | A lead reads or changes the plan of another project, or moves hours into it. | 2 | 3 | 6 | Project, package and allocation are looked up through the projects in sight and the right there, else 404; without the right in any project the route answers 403 whatever is asked. | "lets plan only in the own project, and only its members" | backend-engineer | Open: review |
| I-02 | Information disclosure | Available hours, too much or hours in other projects of a person reach somebody who may not see figures of people. | 3 | 3 | 9 | Every one of them asks `PeoplePrivacy::mayLook()` and is left out otherwise; each look is written down. | "tells who may not see figures of a person nothing about the person", "shows who may not see figures of single people only the hours planned in the own projects" | backend-engineer | Open: review |
| I-03 | Information disclosure | An absence is found out by trying: a refused day, hours that stand on other days, a sum that differs. | 3 | 3 | 9 | Planning is never refused because of an absence; the days are left out, and for the capacity the hours are spread over the working days of the company; hours for each week are counted by the days of the company, so their sum is the same for everybody. | "never refuses because the person is away: the hours stand on the days that would be worked", "gives each week its hours, and a cut week its share by the days of the company" | backend-engineer | Open: review |
| I-04 | Information disclosure | The kind of an absence is told. | 2 | 3 | 6 | No answer has a kind; an absence asked for is a mark for who decides on the person, of whatever kind. | "works out a week with leave, the team, and leaves tentative hours out when asked", "lowers nothing for leave that is only asked for, and marks it for who decides" | backend-engineer | Open: review |
| I-05 | Information disclosure | A last day still to come shows as hours that end. | 2 | 3 | 6 | Hours are read for the viewer (`TeamHours::days()` with the viewer), for the spread as well. | "hides from who sees figures, but does not manage people, that somebody leaves" | backend-engineer | Open: review |
| I-06 | Information disclosure | The load of a department tells of one person, by itself or as a difference. | 2 | 2 | 4 | Only with the right for the company and where the company shows teams; only people the viewer does not see and who have planned hours count; decided over the whole company and not by the filters; only by week, in steps of ten percent, tentative hours always in it. | "shows teams in steps of ten percent, and none with too few people that somebody planned for" | backend-engineer | Open: review |
| I-07 | Information disclosure | The refusal of a person tells whether an account exists. | 1 | 2 | 2 | The same words for who is not in the project, left, belongs to another company or does not exist. | "lets plan only in the own project, and only its members" | backend-engineer | Open: review |
| T-01 | Tampering | Hours of a person are planned by who only sees the plan, or without a license. | 1 | 2 | 2 | `planning.plan` at the route and in the project; without a license the module reads only. | "lets who only sees the plan change nothing", "can be read without a license, and changes nothing then" | backend-engineer | Open: review |
| T-02 | Tampering | A plan becomes booked time, cost or an invoice. | 1 | 3 | 3 | No figure and no time entry reads the tables of this module. | "books no time and costs nothing" | backend-engineer | Open: review |
| D-01 | Denial of service | One wrong year or a long period keeps the server busy. | 2 | 2 | 4 | Start at most two years back and five ahead, at most a year long, 13 weeks or 12 months at once, 200 people, 500 allocations; limits of requests for pages and tokens. | "refuses what cannot be planned, at the field", "opens the page before anything is planned, asks the database no more for many people than for few, and refuses wrong days" | backend-engineer | Open: review |

## 4. Accepted and open risks

| Risk | Why | State | Review by |
|---|---|---|---|
| I-04: who may see figures of a person and also sees "absent" in the team calendar can conclude work from home when the hours stay. | The same holds for the utilization (S-1919); the company switches it on, and each look is written down. | Open: product-owner | 31.03.2027 |
| I-06: who looks before and after an absence is approved may see the load of a department move by a step. | It does not say whose; ten percent hide a single day in most teams. | Open: security-engineer | 31.03.2027 |
| I-03: after somebody left, the hours that are open are counted from the days as they were spread, also for who may not see the days. | It is about one who left, and only says how much is left to do. | Open: security-engineer | 31.03.2027 |

## 5. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 30.12.2026 | Initial model | security-engineer (pending) |
