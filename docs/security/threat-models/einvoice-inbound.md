# Threat model: Incoming e-invoices

| Field | Value |
|---|---|
| Module key | `einvoice_inbound` |
| Edition | Business |
| Version of this model | 1 |
| Last updated | 11.12.2026 |
| Authors | backend-engineer |
| Independent reviewer | security-engineer (11.12.2026, by reading and by measuring single classes) |
| Status | Reviewed; retest of the repairs open |
| Related ADRs and stories | ADR-0002, ADR-0003, PRD-INV-14 |

Rules: synthetic examples only; every threat has an owner, a mitigation and a test or review gate that verifies it. Open high risks block the milestone.

---

## 1. Scope and assets

- What the module does: it reads e-invoices of suppliers from an upload or a mailbox, shows them and books their cost on projects once a person confirms.
- In scope: `ee/modules/EinvoiceInbound`, its mailbox client, the contract `PurchasedCosts`.
- Out of scope: paying invoices, storage of files in general.

| Asset | Classification | Why it matters |
|---|---|---|
| Invoices of suppliers | financial, confidential | Prices, bank accounts; must be kept unchanged. |
| Password of the mailbox | secret | Opens all mail of that account. |
| The shared server | availability | A file of a stranger is read on it. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| Anybody who knows the address of the mailbox | None | A mail with any content |
| The mail server a company enters | Low | Everything it answers |
| `einvoice_inbound.view`, `.receive`, `.assign` | Medium | `/incoming-invoices` |
| `einvoice_inbound.mailbox.manage` | High | `/incoming-invoices/mailbox` after a fresh confirmation |
| API client | Medium, scope bound | `/api/v1/incoming-invoices`, scopes `einvoice_inbound:read` and `einvoice_inbound:write` |


## 3. Threats

Rate likelihood (L) and impact (I) as 1 (low) to 3 (high); risk = L x I.

| ID | Category | Threat | L | I | Risk | Mitigation | Verification | Status |
|---|---|---|---|---|---|---|---|---|
| S-01 | Spoofing | A stranger sends a false invoice. | 3 | 2 | 6 | Nothing is booked without a person; the page names the sender as a claim, another buyer, a second invoice with the number and wrong sums. | "takes a file only once and warns of the same number, a foreign buyer and wrong sums" | Mitigated |
| T-01 | Tampering | A received invoice is changed. | 1 | 3 | 3 | The file is kept as it came, its content is sealed with a hash, the model refuses changes. | `IncomingInvoiceTest.php` | Mitigated |
| I-01 | Information disclosure | XML reads files of the server or calls other servers. | 2 | 3 | 6 | Document types are refused before and after parsing, no entities, no network. | `IncomingInvoiceTest.php` | Mitigated |
| I-02 | Information disclosure | The password of the mailbox leaks. | 1 | 3 | 3 | Encrypted, never sent to the browser or the audit log, hidden in error reports, not used again for another server or user. The API names neither password nor user. | "takes invoices in from a mailbox, every mail once, and loses none unseen" | Mitigated |
| I-03 | Information disclosure | The name of a mail server leads into the own network. | 2 | 2 | 4 | Port 993 only, public addresses only, the checked address is the one that is used, the certificate has to match. | "reads only public mail servers" | Mitigated |
| T-02 | Tampering | User name or mails start commands of the mail server. | 1 | 2 | 2 | Sent with their length; everything else is made of numbers; the mailbox is opened for reading only. | "takes invoices in from a mailbox, every mail once, and loses none unseen" | Mitigated |
| D-01 | Denial of service | A small file unpacks to far more than the server has. | 3 | 3 | 9 | Limits for one stream and all streams of a PDF, for size and nodes of the XML, for depth and bytes of a mail. Every company is read in a process of its own, which starts again after the mail that ended it. | "refuses files that unpack to far more than they are", "reads every company in a process of its own and goes on after one that broke" | Mitigated |
| D-02 | Denial of service | A mail server answers slowly or without end. | 2 | 2 | 4 | 120 seconds for the connection, checked after every piece; 2 MB for the lines of an answer; three addresses at most. | Review; not tested with a slow server | Mitigated |
| D-03 | Denial of service | Strangers fill the storage. | 2 | 2 | 4 | 200 files and 200 MB a day for a mailbox. Without room the mails wait, and the page says so. | "leaves mails in the mailbox when there is no room, and shows when a check fails" | Mitigated |
| E-01 | Elevation of privilege | Somebody books costs or sees invoices without permission. | 1 | 3 | 3 | Own permissions and scopes, tenant scope, composite foreign keys. | `IncomingInvoiceTest.php` | Mitigated |

## 4. Residual risks

| Risk | Why it may be accepted | Accepted by | Review date |
|---|---|---|---|
| Files are not scanned for viruses | They are only offered as a download, never run or shown as they are. BL-084. | Open: product-owner | 31.01.2027 |
| A new bank account of a known supplier gives no warning | Projektrack pays nothing. BL-084. | Open: product-owner | 31.01.2027 |
| The PDF people see may say something else than the XML inside | Projektrack shows and books the XML, which counts in law. | Open: product-owner | 31.01.2027 |
| Whoever may assign can book on every project of the company | The permission belongs to the accounting. | Open: product-owner | 31.01.2027 |

## 5. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 11.12.2026 | Initial model, with the repairs of SEC-66 to SEC-68 and SEC-72 to SEC-74 | security-engineer |
