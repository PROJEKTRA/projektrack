# Threat model: Customer sign-off

| Field | Value |
|---|---|
| Module key | `signoff` |
| Edition | Business |
| Version of this model | 1 |
| Last updated | 11.12.2026 |
| Authors | backend-engineer |
| Independent reviewer | security-engineer (11.12.2026, by reading and by measuring single classes) |
| Status | Reviewed; retest of the repairs open |
| Related ADRs and stories | ADR-0002, ADR-0003, PRD-REP-10 |

Rules: synthetic examples only; every threat has an owner, a mitigation and a test or review gate that verifies it. Open high risks block the milestone.

---

## 1. Scope and assets

- What the module does: a user asks a customer to approve a service report; the customer reads, comments or approves it behind a link without an account.
- In scope: `ee/modules/Signoff`, the contract `ReportDocuments` of the service reports module.
- Out of scope: shared links in general (Quotes model), the content of reports (Service reports model).

| Asset | Classification | Why it matters |
|---|---|---|
| The approval with name, time, address and hash | evidence | It decides a dispute about hours. |
| The report behind the link | confidential | It shows work, people and sometimes amounts. |
| Link | secret | Whoever has it can read and approve. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| Customer with a link | Low | `/s/{token}`: view, PDF, comment, approve |
| `signoff.request` in a project | Medium | Send, create a link, withdraw |
| `signoff.view_evidence` | Medium | Address, browser and hash of an answer |
| API client | Medium, scope bound | `/api/v1/signoffs`, scopes `signoff:read` and `signoff:write` |


## 3. Threats

Rate likelihood (L) and impact (I) as 1 (low) to 3 (high); risk = L x I.

| ID | Category | Threat | L | I | Risk | Mitigation | Verification | Status |
|---|---|---|---|---|---|---|---|---|
| S-01 | Spoofing | A link is guessed or found. | 1 | 3 | 3 | 256 random bits, stored only as a hash, shown once, made inside the mail job. Unknown, expired and ended links look the same. Limits per address and link. | "ends every link when the request is withdrawn, and can ask again" | Mitigated |
| S-02 | Spoofing | Somebody of the company approves in the name of the customer. | 2 | 3 | 6 | Nobody who is signed in can approve. Every answer says whether its link was mailed, and to whom, or who handed it out. A person who signs out first can still do it, but leaves the own name. | "says how the link of an answer was given, and lets nobody approve who is signed in" | Mitigated, rest accepted |
| T-01 | Tampering | A report that changed is approved. | 2 | 3 | 6 | Report and request are locked; the report must be approved, current and the last version. The hash of what was shown is kept. | "refuses the approval of a report that no longer holds" | Mitigated |
| T-02 | Tampering | An approval is changed or given twice. | 1 | 3 | 3 | Events refuse change and deletion; the state is read under the lock. | "shows the customer the report behind the link and keeps the approval as evidence, once" | Mitigated |
| T-03 | Tampering | A mail scanner opens the link and approves. | 2 | 3 | 6 | Approval only by a form with a token; known programs get a page without content. | Review | Mitigated |
| I-01 | Information disclosure | The wrong person gets a link. | 2 | 3 | 6 | Only contacts of the customer. A withdrawal ends links and mails that wait; links are made under the lock of the request. | "mails a link only to contacts of the customer", "does not mail a link of a request that was withdrawn, also when somebody else is asked after" | Mitigated |
| I-02 | Information disclosure | Reports of other projects or companies. | 1 | 3 | 3 | Permissions in the project for every action, tenant scope, missing and hidden look the same. | "lets project leads ask only for their projects, without the address of the customer", "keeps requests of one company from another" | Mitigated |
| I-03 | Information disclosure | Comments and addresses in a copy of the database. | 1 | 2 | 2 | Both are encrypted. | "says how the link of an answer was given, and lets nobody approve who is signed in" | Mitigated |
| D-01 | Denial of service | A link is used to flood people with notices. | 1 | 1 | 1 | 20 answers per link and hour. | Review | Mitigated |

## 4. Residual risks

| Risk | Why it may be accepted | Accepted by | Review date |
|---|---|---|---|
| The name is typed and not proven; a forwarded link can approve | The same as a signature on paper that nobody checks; link, address and time are kept. | Open: product-owner | 31.01.2027 |
| Recipients of one request read the comments of each other | They work for the same customer. | Open: product-owner | 31.01.2027 |
| A replaced report can be read through its link until the link ends | The customer had it before. | Open: product-owner | 31.01.2027 |
| The full address of an answer is kept as long as the report | It is the evidence; a period per company is BL-084. | Open: product-owner | 31.01.2027 |

## 5. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 11.12.2026 | Initial model, with the repairs of SEC-69, SEC-70 and SEC-74 | security-engineer |
| 2 | 26.12.2026 | Reports of a customer over several projects can be signed, those on a person never (S-1827) | security-engineer (review of 26.12.2026) |
