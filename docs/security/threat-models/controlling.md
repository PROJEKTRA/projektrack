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
| Related ADRs and stories | ADR-0002, ADR-0003, S-1918, S-1920, S-2032 |

Rules: synthetic examples only; every threat has an owner, a mitigation and a test or review gate that verifies it. Open high risks block the milestone.

---

## 1. Scope and assets

- What the module does: it shows earned value and the cost at completion of a project, and what was invoiced and can be (S-1920) and probably will be (S-2032). It keeps no table and changes nothing.
- In scope: `ee/modules/Controlling`, the contracts `CompanyDays` and `SubmittedTime` of the time module, `ExpectedRates` of the rates and `IssuedIncome` of the invoices.
- Out of scope: where cost comes from (Rates model), who sees figures of people (Timesheets model).

| Asset | Classification | Why it matters |
|---|---|---|
| Planned and actual cost, cost at completion | financial | A customer or an employee could learn margins. |
| Revenue by customer | financial | Who learns it knows how much each customer pays. |
| Cost of one person | confidential | It can be worked out from the cost of a project with few people. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| `controlling.view` in the project | Medium | `/controlling/projects/{project}/earned-value`, hours only |
| the same with `rates.view_cost` | Medium | the same, with amounts |
| API client | Medium, scope bound | `/api/v1/controlling/projects/{project}/earned-value`, scope `controlling:read`, amounts also need `rates:read` |
| `controlling.view`, `invoices.view` and `rates.view_sales`, in the whole company or in single projects | Medium | `/controlling/revenue`, `/api/v1/controlling/revenue`; a token needs `controlling:read`, `invoices:read` and `rates:read` |

## 3. Threats

| ID | Category | Threat | Likelihood | Impact | Risk | Mitigation | Verified by | Owner | Status |
|---|---|---|---|---|---|---|---|---|---|
| I-01 | Information disclosure | The forecast of a project of another company, or of one the person may not open. | 1 | 3 | 3 | `visibleTo` and the right in this project; without the right in any project it is 403 whatever is asked, everything else is 404. | "is not there for who may not open the project, for another company and without the module" | backend-engineer | Open: review |
| I-02 | Information disclosure | Cost reaches somebody without the right, or a token without the scope. | 2 | 3 | 6 | Amounts come from `Figures`, which leaves them out; the module asks for no cost itself. | "shows hours and no amount to who may not see cost, or whose token has no rates" | backend-engineer | Open: review |
| I-03 | Information disclosure | Who sees invoices in one project only learns from sums, from invoices for no project or from a name what other customers pay. | 2 | 3 | 6 | Projects are taken out before anything is added up, so rows and sums hold the same ones; documents for no project count only for who has all three rights in the whole company; a project or customer that is not among them is 404. | "shows only the projects in which a person may see invoices and values, also in the sums", "counts nothing of another company" | backend-engineer | Open: review |
| I-04 | Information disclosure | Hours handed in tell who worked. | 1 | 2 | 2 | Hours are summed by work package and no person is named. | "says what is invoiced, what is approved and not invoiced, and about how much is not approved yet" | backend-engineer | Open: review |
| I-05 | Information disclosure | The forecast tells the budget of a contract, repeated invoices or quotes to somebody who may not see them. | 2 | 3 | 6 | The same projects as for revenue; the rest of an agreed price only with the right to see the budget of that project, else the page says that it is left out; repeated invoices for no project and quotes only for who sees the whole company, quotes also with their own right and scope. | "is there only for who may see invoices, and tells nothing of another company", "keeps quotes beside the total", "leaves out agreed prices of a project whose budget one may not see" | backend-engineer | Open: review |
| D-01 | Denial of service | A project over many years makes the count of working days slow. | 1 | 1 | 1 | Dates of a work package are between 1900 and 2100, and one more than 25 years away has no planned value and is named, so days are never counted over centuries. Days are counted once for the whole project; the API has its limits per token. | "counts no days over centuries because of one wrong year, and names the work package" | backend-engineer | Open: review |
| D-02 | Denial of service | Revenue of many years and projects is slow. | 2 | 1 | 2 | At most 24 months in one question; approved hours are added up by the database, only hours handed in are read one by one. | "takes whole months of two years at most, and shows the page" | backend-engineer | Open: review |
