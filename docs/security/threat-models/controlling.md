# Threat model: Controlling

| Field | Value |
|---|---|
| Module key | `controlling` |
| Edition | Business |
| Version of this model | 3 |
| Last updated | 30.12.2026 |
| Authors | backend-engineer |
| Independent reviewer | security-engineer (pending) |
| Status | Open: review |
| Related ADRs and stories | ADR-0002, ADR-0003, S-1918, S-1920, S-2032, S-2048, S-2049, S-1922, S-1924, S-1921 |

Rules: synthetic examples only; every threat has an owner, a mitigation and a test or review gate that verifies it. Open high risks block the milestone.

---

## 1. Scope and assets

- What the module does: it shows earned value and the cost at completion of a project, and what was invoiced and can be (S-1920) and probably will be (S-2032). It keeps no table for that and changes nothing. People put figures together on dashboards of their own; a dashboard keeps which cards it has and never a value.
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
| who is signed in | Low | `/controlling/dashboards`, own ones only; every figure by the list of figures |
| API client | Low, scope bound | `/api/v1/controlling/dashboards`, scope `controlling:read` or `controlling:write`, each figure also needs its own scope |
| who a dashboard is shared with | Low | the same address, to look at only; `/controlling/dashboards/shared` |
| `controlling.share` | Medium | `/controlling/dashboards/{dashboard}/shares`, own ones only |
| `core.settings.manage` | High | `/controlling/dashboards/left/{dashboard}`, only shared ones whose owner has left |
| `controlling.view`, own only | Medium | `/controlling/schedules`; `controlling.share` for other receivers |
| `controlling.view` in one project at least | Medium | `/controlling/reports` and its files, `/api/v1/controlling/reports`; every column by the list of figures |

## 3. Threats

| ID | Category | Threat | Likelihood | Impact | Risk | Mitigation | Verified by | Owner | Status |
|---|---|---|---|---|---|---|---|---|---|
| I-01 | Information disclosure | The forecast of a project of another company, or of one the person may not open. | 1 | 3 | 3 | `visibleTo` and the right in this project; without the right in any project it is 403 whatever is asked, everything else is 404. | "is not there for who may not open the project, for another company and without the module" | backend-engineer | Open: review |
| I-02 | Information disclosure | Cost reaches somebody without the right, or a token without the scope. | 2 | 3 | 6 | Amounts come from `Figures`, which leaves them out; the module asks for no cost itself. The cost at completion also feeds the light of a project (S-1921): everybody who may see the light sees it amber or red because of it, but the reason and the limits only who may see cost and holds `controlling.view`, a token with `rates:read` and `controlling:read`. | "shows hours and no amount to who may not see cost, or whose token has no rates" | backend-engineer | Open: review |
| I-03 | Information disclosure | Who sees invoices in one project only learns from sums, from invoices for no project or from a name what other customers pay. | 2 | 3 | 6 | Projects are taken out before anything is added up, so rows and sums hold the same ones; documents for no project count only for who has all three rights in the whole company; a project or customer that is not among them is 404. | "shows only the projects in which a person may see invoices and values, also in the sums", "counts nothing of another company" | backend-engineer | Open: review |
| I-04 | Information disclosure | Hours handed in tell who worked. | 1 | 2 | 2 | Hours are summed by work package and no person is named. | "says what is invoiced, what is approved and not invoiced, and about how much is not approved yet" | backend-engineer | Open: review |
| I-05 | Information disclosure | The forecast tells the budget of a contract, repeated invoices or quotes to somebody who may not see them. | 2 | 3 | 6 | The same projects as for revenue; the rest of an agreed price only with the right to see the budget of that project, else the page says that it is left out; repeated invoices for no project and quotes only for who sees the whole company, quotes also with their own right and scope. | "is there only for who may see invoices, and tells nothing of another company", "keeps quotes beside the total", "leaves out agreed prices of a project whose budget one may not see" | backend-engineer | Open: review |
| I-13 | Information disclosure | A card made while a right was there shows its figure after the right is gone. | 2 | 3 | 6 | No value is kept. Each card is asked from the list of figures with the rights of who looks, at that moment; without the right the card is left out and nothing says that it was there. Saving keeps the hidden card and does not tell about it. | "takes a card away with the right, without a word, and brings it back with it" in DashboardsTest | backend-engineer | Open: review |
| I-06 | Information disclosure | Figures of people reach somebody through a card, or unseen. | 2 | 3 | 6 | Cards of people go through the list of figures and so through `PeoplePrivacy`: few people are not shown, and the look is written down. | "shows people only as the company allows it and writes each look down" and "hides the utilization of a team of too few people" in DashboardsTest | backend-engineer | Open: review |
| I-08 | Information disclosure | Somebody learns figures of the owner from a shared dashboard, or that a card is missing. | 2 | 3 | 6 | Only cards and filters are shared. Everything is counted for who looks; a card they may not see, a filter on a project they may not open and a table of people are left out without a word. Without any visible card the dashboard is not offered and is 404. | "shows the same page with other numbers, and only its owner learns that somebody sees less", "has no card of people for who may not see the figures of others", "is not offered to who may see no card of it" in SharesTest | backend-engineer | Open: review |
| I-09 | Information disclosure | A dashboard reaches a customer, a service account, another company or somebody who left. | 1 | 3 | 3 | Only active accounts of the company can be chosen, and this is asked again at every look; there is no link. | "goes to nobody outside" and "ends at once" in SharesTest | backend-engineer | Open: review |
| I-10 | Information disclosure | The owner works out the rights of colleagues from the count of who sees less. | 2 | 1 | 2 | The count is wanted by the owner of the product and says no name; with one person chosen it does tell about that one. The right to share is needed. | review | backend-engineer | Accepted by the story |
| I-11 | Information disclosure | A report by mail holds more than its receiver may see, or still comes after a right, the account or the owner has gone. | 2 | 4 | 8 | One encrypted job for each receiver holds only ids; the report is made there, with the rights of the receiver at that moment. Asked again: account active, still on the schedule, right to the report, owner still there. An owner without the right to share only gets the own mail. | "sends each one an own report on Monday at seven, made with the own rights", "goes to others only with the right to share", "stops when its owner has left" in SchedulesTest | backend-engineer | Open: review |
| I-12 | Information disclosure | Margin, cost or figures of people lie in a mailbox. | 2 | 4 | 8 | These reports are never attached; the mail has a link behind the sign-in. No amount in subject or text. No address can be typed, only accounts of the company chosen. | "puts no margin, no person and no amount into a mail" in SchedulesTest | backend-engineer | Open: review |
| D-04 | Denial of service | A schedule mails without end, or everything at once after a standstill or a restore. | 2 | 2 | 4 | At most 20 schedules of a person and 50 receivers, one time a week at the most often; one row for a person and a time is unique; what was missed goes out once; after a restore nothing old is sent. | "makes up for a time the server slept through", "sends none without a license or after a restore" in SchedulesTest | backend-engineer | Open: review |
| T-01 | Tampering | A name such as `=1+1` runs as a formula in the spreadsheet of who opens it. | 2 | 3 | 6 | Every text is written as text; the workbook has no formula at all. | "writes a name that looks like a formula as text" in ReportsTest | backend-engineer | Open: review |
| I-07 | Information disclosure | A file holds more than the page, or can be fetched by somebody else with its address. | 2 | 3 | 6 | No file is kept. The address makes it anew for who asks, with their rights at that moment; a figure they may not see has no column, a report without its own figure is 404. Each file is in the audit log. | "has no column of what the person may not see, and is not there for who may see none of it or for another company" in ReportsTest | backend-engineer | Open: review |
| D-03 | Denial of service | A dashboard with many large cards, opened again and again. | 2 | 2 | 4 | At most 12 cards; cards with the same rows and period are asked together; one request at a time for each person, the same lock as the list of figures; the limits of that list hold and a card that is too large says so. | "leaves the other cards when the module of one is switched off or its figure fails" and "refuses a thirteenth card" in DashboardsTest | backend-engineer | Open: review |
| D-01 | Denial of service | A project over many years makes the count of working days slow. | 1 | 1 | 1 | Dates of a work package are between 1900 and 2100, and one more than 25 years away has no planned value and is named, so days are never counted over centuries. Days are counted once for the whole project; the API has its limits per token. | "counts no days over centuries because of one wrong year, and names the work package" | backend-engineer | Open: review |
| D-02 | Denial of service | Revenue of many years and projects is slow. | 2 | 1 | 2 | At most 24 months in one question; approved hours are added up by the database, only hours handed in are read one by one. | "takes whole months of two years at most, and shows the page" | backend-engineer | Open: review |
