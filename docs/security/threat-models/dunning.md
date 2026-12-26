# Threat model: Dunning

| Field | Value |
|---|---|
| Module key | `dunning` |
| Edition | Business |
| Version of this model | 2 |
| Last updated | 11.12.2026 |
| Authors | backend-engineer |
| Independent reviewer | security-engineer (11.12.2026, by reading) |
| Status | Reviewed; retest of the repairs open |
| Related ADRs and stories | ADR-0002, ADR-0003, ADR-0004, PRD-INV-17 |

Rules: synthetic examples only; every threat has an owner, a mitigation and a test or review gate that verifies it. Open high risks block the milestone.

---

## 1. Scope and assets

- What the module does: it lists overdue invoices, writes reminders in levels with fee and interest, and mails them with the invoice.
- In scope: `ee/modules/Dunning`, the contract `OpenInvoices` of the invoices module.
- Out of scope: recording payments (Invoices model), licenses (License install model).

| Asset | Classification | Why it matters |
|---|---|---|
| Who pays late | confidential | It harms a customer when others learn it. |
| Amounts, fees and interest | financial | A wrong claim is a legal risk. |
| Reason of a hold | confidential | It can name a dispute. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| `dunning.view` | Medium | `/dunning`, PDF of a reminder |
| `dunning.run` | Medium | Issue, send, hold, release |
| `dunning.levels.manage` | Medium | `/dunning/levels` |
| API client | Medium, scope bound | `/api/v1/dunning`, scopes `dunning:read` and `dunning:write` |

## 3. Threats

Rate likelihood (L) and impact (I) as 1 (low) to 3 (high); risk = L x I.

| ID | Category | Threat | L | I | Risk | Mitigation | Verification | Status |
|---|---|---|---|---|---|---|---|---|
| T-01 | Tampering | A customer is reminded twice, or of a paid invoice. | 2 | 3 | 6 | The invoice is locked and its open amount read again when a reminder is issued; each request names the level that was shown; one reminder per invoice and level. The mail is not sent when the invoice was paid in between. | `DunningTest.php` "does not draw the next reminder right after a late one", "issues all chosen reminders or none", "mails letter and invoice in the language of the document, and not once it is paid" | Mitigated |
| T-02 | Tampering | An issued reminder is changed afterwards. | 1 | 3 | 3 | The model refuses changes and deletion; the content is sealed with a hash. | "never changes an issued reminder" | Mitigated |
| I-01 | Information disclosure | A reminder goes to the wrong address. | 1 | 3 | 3 | The addresses are never typed: only contacts marked for invoices get it. The invoice goes along, so an address that is new for the customer or was added in the last 24 hours is asked for as with the invoice itself, on the web with the password or code (S-1845); the audit log counts them. | "asks before a reminder with its invoice goes to an address that is new for the customer", "refuses a new address over the API unless it is named" | Mitigated |
| I-02 | Information disclosure | Reminders of another tenant. | 1 | 3 | 3 | Tenant scope on every table, composite foreign keys. | Review, `CrossTenantHttpTest.php` | Mitigated |
| E-01 | Elevation of privilege | Somebody without the permission reads or issues reminders. | 2 | 2 | 4 | Policies on every route, own scopes for the API. | "keeps reminders with those who may" | Mitigated |
| R-01 | Repudiation | Nobody knows who issued, sent or stopped a reminder. | 2 | 2 | 4 | Issue, send, download, hold, release and changed levels are in the audit log. | "never changes an issued reminder" | Mitigated |

| T-03 | Tampering | A reminder goes out although the invoice is on hold, or its amount changed. | 2 | 2 | 4 | Both are checked when somebody sends it and again when the mail leaves. | "sends nothing for an invoice on hold, also when the mail was waiting", "does not send a reminder again that names a wrong amount" | Mitigated |
| I-03 | Information disclosure | Reasons of disputes in a copy of the database. | 1 | 2 | 2 | Encrypted. | "sends nothing for an invoice on hold, also when the mail was waiting" | Mitigated |

## 4. Residual risks

| Risk | Why it may be accepted | Accepted by | Review date |
|---|---|---|---|
| Fees and interest that the law does not allow | Projektrack cannot know the law of every country; the page says so before the levels count. | Open: product-owner | 31.01.2027 |

## 5. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 11.12.2026 | Initial model | security-engineer |
| 2 | 11.12.2026 | Holds and changed amounts (SEC-71, SEC-74) | pending |
