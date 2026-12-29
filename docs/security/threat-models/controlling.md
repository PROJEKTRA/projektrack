# Threat model: Controlling

| Field | Value |
|---|---|
| Module key | `controlling` |
| Edition | Business |
| Version of this model | 1 |
| Last updated | 29.12.2026 |
| Authors | backend-engineer |
| Independent reviewer | security-engineer (pending) |
| Status | Open: review |
| Related ADRs and stories | ADR-0002, ADR-0003, S-1918, S-2038 |

Rules: synthetic examples only; every threat has an owner, a mitigation and a test or review gate that verifies it. Open high risks block the milestone.

---

## 1. Scope and assets

- What the module does: it shows earned value and the cost at completion of a project. It keeps no table and changes nothing.
- In scope: `ee/modules/Controlling`, the contract `CompanyDays` of the time module.
- Out of scope: where cost comes from (Rates model), who sees figures of people (Timesheets model).

| Asset | Classification | Why it matters |
|---|---|---|
| Planned and actual cost, cost at completion | financial | A customer or an employee could learn margins. |
| Cost of one person | confidential | It can be worked out from the cost of a project with few people. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| `controlling.view` in the project | Medium | `/controlling/projects/{project}/earned-value`, hours only |
| the same with `rates.view_cost` or `rates.view_cost_sums` | Medium | the same, with amounts |
| API client | Medium, scope bound | `/api/v1/controlling/projects/{project}/earned-value`, scope `controlling:read`, amounts also need `rates:read` |

## 3. Threats

| ID | Category | Threat | Likelihood | Impact | Risk | Mitigation | Verified by | Owner | Status |
|---|---|---|---|---|---|---|---|---|---|
| I-01 | Information disclosure | The forecast of a project of another company, or of one the person may not open. | 1 | 3 | 3 | `visibleTo` and the right in this project; without the right in any project it is 403 whatever is asked, everything else is 404. | "is not there for who may not open the project, for another company and without the module" | backend-engineer | Open: review |
| I-02 | Information disclosure | Cost reaches somebody without the right, or a token without the scope. | 2 | 3 | 6 | Amounts come from `Figures`, which leaves them out; the module asks for no cost itself. | "shows hours and no amount to who may not see cost, or whose token has no rates" | backend-engineer | Open: review |
| I-03 | Information disclosure | Who sees cost in sums only finds one person in the cost outside the plan. | 1 | 3 | 3 | No amounts at all while a work package is hidden and something stands outside the plan. | "says no amount to who sees cost in sums while a hidden package could be found outside the plan" | backend-engineer | Open: review |
| D-01 | Denial of service | A project over many years makes the count of working days slow. | 1 | 1 | 1 | Days are counted once for the whole project; the API has its limits per token. | Review | backend-engineer | Open: review |
