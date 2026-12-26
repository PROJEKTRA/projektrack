# Threat model: Expenses

| Field | Value |
|---|---|
| Module key | `expenses` |
| Edition | Community |
| Version of this model | 2 |
| Last updated | 10.12.2026 |
| Authors | backend-engineer |
| Independent reviewer | security-engineer |
| Status | Draft |
| Related ADRs and stories | ADR-0002, ADR-0004, docs/stories/0.9/E15-should-have.md (S-0999), BL-080 |

Rules: synthetic examples only; every threat has an owner, a mitigation and a test or review gate that verifies it. Open high risks block the milestone.

---

## 1. Scope and assets

- What the module does: a person enters what they spent on a project, with a receipt. Somebody else approves it. Approved expenses the customer pays for become lines of an invoice draft.
- In scope: `modules/Expenses`, the contracts `BillableExpenses` and `BilledExpenses`, the expense lines of invoices.
- Out of scope: storing and checking uploaded files (core), tax on invoices (Invoices model).

| Asset | Classification | Why it matters |
|---|---|---|
| Receipts | personal | They show where a person was, sometimes a card number in part or a private address. |
| Expenses of a person | personal | Travel and habits of an employee. |
| Approved amounts | financial | They are paid back and billed to the customer. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| `expenses.view`, `expenses.submit` | Medium | `/expenses`: own expenses and receipts |
| `expenses.approve`, company-wide or per project | Medium | `/expenses/approvals`, receipts of expenses handed in |
| `expenses.types.manage` | Medium | `/expenses/rates` |
| `invoices.create` | Medium | Add approved expenses to a draft and remove them |
| API client | Medium, scope bound | `/api/v1/expenses`, scopes `expenses:read` and `expenses:write`; `/api/v1/invoices/{invoice}/expenses` |

## 3. Threats

Rate likelihood (L) and impact (I) as 1 (low) to 3 (high); risk = L x I.

| ID | Category | Threat | L | I | Risk | Mitigation | Verification | Status |
|---|---|---|---|---|---|---|---|---|
| I-01 | Information disclosure | A colleague opens the receipt of somebody else. | 2 | 2 | 4 | Receipts have no public address; the own route checks that the user made the expense or decides on it, and answers 404 otherwise. Drafts are private. Opening the receipt of somebody else is in the audit log. | `ExpenseTest.php` "shows a receipt to the person and the approver only, and deletes it with the draft" | Mitigated |
| I-02 | Information disclosure | Expenses of another tenant. | 1 | 3 | 3 | Tenant scope on every table, composite foreign keys. | `CrossTenantHttpTest.php` | Mitigated |
| I-03 | Information disclosure | Who bills sees the names of persons and descriptions of expenses without `expenses.view`. | 2 | 1 | 2 | Only approved expenses the customer pays for, and never the receipt. An API token also needs the scope `expenses:read`. The description goes on the invoice anyway. | Review | Accepted |
| T-01 | Tampering | An approved amount is changed before it is paid back or billed. | 2 | 3 | 6 | The model refuses every change of an approved expense except giving it back with a reason, which the audit log records. After the first approval the expense and its receipts are never deleted, and every later change is logged with the old amount and receipt. | "keeps an approved expense as it is", "keeps what was approved once, with the receipt somebody looked at" | Mitigated |
| T-02 | Tampering | A person sends an own amount or rate for mileage. | 2 | 2 | 4 | The server counts the amount from the quantity and its own rate of the day. | "takes the rate of the day and keeps it on the expense" | Mitigated |
| T-03 | Tampering | A harmful file is uploaded as a receipt. | 2 | 3 | 6 | PDF, PNG, JPG and WebP only, checked by content; stored outside the web root under a random name; PDFs are only offered as a download. | "takes only receipts that are what they say", upload tests of the core | Mitigated |
| E-01 | Elevation of privilege | Somebody approves an own expense. | 2 | 3 | 6 | Own expenses are never in the set a user decides on, except while nobody else could approve and the person switched it on (S-1822, see timesheets.md S-02); approval, return, payback and its undo are then marked in the audit log. | "lets nobody decide on an own expense" | Mitigated |
| E-03 | Elevation of privilege | Two approvers of a project approve each other. | 2 | 3 | 6 | Who decides only on a project does not decide on others who do; that takes the permission in the company. | "does not let two leads of a project approve each other" | Residual |
| T-04 | Tampering | An expense is changed and handed in again while the approver still looks at the old amount. | 1 | 2 | 2 | The decision carries the time the list was read; later ones are skipped. | "does not approve what was handed in again after the list was read" | Mitigated |
| E-02 | Elevation of privilege | A project lead approves on projects of others. | 2 | 2 | 4 | The right is checked per project on the server for every id. | "lets a project lead decide on the own project only, and an employee on none" | Mitigated |
| R-01 | Repudiation | The customer pays for an expense twice. | 2 | 3 | 6 | A unique key lets one standing invoice hold an expense; a cancelled invoice frees it, and a copy of an invoice leaves expenses out. | "bills an expense once, until its invoice is cancelled" | Mitigated |
| R-02 | Repudiation | An expense without a receipt is approved without notice. | 2 | 1 | 2 | The approver sees "No receipt"; the audit log says whether there was one. | Review | Mitigated |
| R-03 | Repudiation | A payment that was undone is gone and nobody knows it was there. | 2 | 2 | 4 | It moves to a table that is only added to, with who, when and why, and stays with the expense for who decides on it (S-1832). | "keeps an undone payment in the records" | Mitigated |
| D-01 | Denial of service | Many or large receipts fill the disk. | 2 | 2 | 4 | 10 MB per file, 60 requests a minute, replaced and deleted receipts and those of refused changes leave the disk. | "replaces a receipt", "leaves no file behind when the expense is not saved" | Mitigated |

## 4. Residual risks

| Risk | Why it may be accepted | Accepted by | Review date |
|---|---|---|---|
| I-03 | Who writes invoices has to know what they bill. | Open: product-owner | 31.01.2027 |
| E-03 | Two people with the permission in the company can still approve each other; small companies need that, and the audit log shows it. | Open: product-owner | 31.01.2027 |

## 5. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 10.12.2026 | Initial model | security-engineer |
| 2 | 10.12.2026 | After the independent review: kept approvals, approvers of a project, audit, scope, files | security-engineer (retest pending) |
| 3 | 26.12.2026 | Approvals by a deputy, `decided_for`; the set for paying back stays without deputies (S-1844) | security-engineer (review of 26.12.2026, 1 low in BL-226) |
