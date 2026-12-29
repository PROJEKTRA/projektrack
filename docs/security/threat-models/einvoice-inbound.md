# Threat model: Incoming e-invoices and invoices typed in

| Field | Value |
|---|---|
| Module key | `einvoice_inbound` |
| Edition | Business |
| Version of this model | 3 |
| Last updated | 25.12.2026 |
| Authors | backend-engineer |
| Independent reviewer | security-engineer (11.12.2026, by reading and by measuring single classes) |
| Status | Version 1 reviewed; version 2 answers the findings of 24.12.2026, retest open |
| Related ADRs and stories | ADR-0002, ADR-0003, PRD-INV-14, S-1748, S-1749, S-1754 |

Rules: synthetic examples only; every threat has an owner, a mitigation and a test or review gate that verifies it. Open high risks block the milestone.

---

## 1. Scope and assets

- What the module does: it reads e-invoices of suppliers from an upload or a mailbox, shows them and books their cost on projects once a person confirms. A person can type in an invoice on paper or in a plain PDF (S-1748). An invoice is marked paid by a payment confirmed at the bank (S-1749) or by hand (S-1754). The module moves no money: "paid" is a record, and no payment order is made.
- In scope: `ee/modules/EinvoiceInbound`, its mailbox client, the contracts `PurchasedCosts` and `SupplierInvoices` (`PaidInvoices` here, `SupplierPayouts` in `modules/Bank`).
- Out of scope: storage of files in general, the import of bank statements, the virus scan itself (`virus-scan.md`).

| Asset | Classification | Why it matters |
|---|---|---|
| Invoices of suppliers | financial, confidential | Prices, bank accounts; must be kept unchanged. |
| Password of the mailbox | secret | Opens all mail of that account. |
| Whether and when an invoice was paid | financial, integrity | A false "paid" hides a debt, a false "open" invites a second payment. |
| The shared server | availability | A file of a stranger is read on it. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| Anybody who knows the address of the mailbox | None | A mail with any content |
| The mail server a company enters | Low | Everything it answers |
| `einvoice_inbound.view`, `.receive`, `.assign` | Medium | `/incoming-invoices` |
| `einvoice_inbound.receive` | Medium | `POST /incoming-invoices/manual`: every field and the file are typed or chosen by the person |
| `einvoice_inbound.assign` | Medium | `POST /incoming-invoices/paid`, `POST /incoming-invoices/{invoice}/paid/undo` |
| `bank.match` together with `einvoice_inbound.view` and `einvoice_inbound.assign` | Medium | `POST /bank/transactions/{transaction}/supplier-invoice` and `/undo` |
| `einvoice_inbound.mailbox.manage` | High | `/incoming-invoices/mailbox` after a fresh confirmation |
| API client | Medium, scope bound | `/api/v1/incoming-invoices`, scopes `einvoice_inbound:read` and `einvoice_inbound:write`; the same routes for typed invoices and payments. `/api/v1/bank/...` needs `bank:read` or `bank:write` and these scopes as well |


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
| D-01 | Denial of service | A small file unpacks to far more than the server has, or asks for billions of steps: a font for a range of characters, a page tree for one branch again and again. | 3 | 3 | 9 | Limits for one stream and all streams of a PDF, for size and nodes of the XML, for depth and bytes of a mail. Fonts are not read at all, visits of all pages together are counted before the library starts with them, and tables of contents with impossible widths are refused. Counting does not know every way, so reading a PDF ends after 15 seconds of computing in any case, and with it the process; only where a host has switched off `set_time_limit` the limit is that of the web server, or 10 minutes for a mailbox. A company gets no new process after 5 minutes of a run. A file that takes all the memory ends its process as well: 256 MB, also where the command line has no limit. Every company is read in a process of its own, which starts again after the mail that ended it. | "refuses files that unpack to far more than they are", "refuses a small PDF that would keep the reader busy for hours", "refuses a table of contents of a PDF with fields wider than any file (retest of 0.29)", "ends the reading of a PDF that takes too long (retest of 0.29)", "goes on with the next company when the mailbox of one takes too long (retest of 0.29)", "reads every company in a process of its own and goes on after one that broke", "gives the process of a company a limit of memory, and goes on when the system ended it (security retest of 0.30)" | Mitigated |
| D-02 | Denial of service | A mail server answers slowly or without end. | 2 | 2 | 4 | 120 seconds for the connection, checked after every piece; 2 MB for the lines of an answer; three addresses at most. | Review; not tested with a slow server | Mitigated |
| D-03 | Denial of service | Strangers fill the storage. | 2 | 2 | 4 | 200 files and 200 MB a day for a mailbox. Without room the mails wait, and the page says so. A file is kept only after it could be read, so one that ends the process leaves nothing in the storage; its copy from the mail is cleared within two hours. | "leaves mails in the mailbox when there is no room, and shows when a check fails", "keeps a file only after it could be read, and unpacks a mail where leftovers are cleared (security retest of 0.30)" | Mitigated |
| T-03 | Tampering | One invoice is paid twice, by two people at once or by the bank and by hand. | 2 | 3 | 6 | The invoice is locked; `active_key` is unique per tenant, so the database refuses a second payment that counts, and the person reads that it is paid already. A paid copy of the same bill stops the proposal of the bank for the others. | "keeps two payments of one invoice out in the database itself", "answers as paid already when another payment came first, and writes nothing of the others", "proposes no bank payment for a bill of which another copy is paid, and names the paid one", "leaves what the bank paid to the bank". Two connections at once on MySQL: not tested | Mitigated |
| T-04 | Tampering | Typed false data (another supplier, number or amount) makes the bank page propose a payment for it. | 2 | 2 | 4 | A proposal needs the number in the text of the payment and the exact open amount, and nothing is marked without a person. The entry is marked **By hand**, names who typed it, is audited and never changes. | "proposes nothing without the number, with another amount, currency or direction, or when two invoices fit" | Mitigated |
| T-05 | Tampering | A paid invoice is rejected and leaves the costs while the money is gone. | 2 | 2 | 4 | Refused until the payment is taken back, asked under the lock of the invoice. | "does not reject an invoice that is paid" | Mitigated |
| T-06 | Tampering | The same bill counts twice, or a real one is dropped from the result. | 3 | 2 | 6 | One rule (`SameBill`) for warning, result and bank: supplier, number without case and spaces, kind, year of issue; copies are gathered into groups in any order. | "counts one bill once however its copies are found and in whatever order they came", "does not join two suppliers with different VAT IDs by a name alone", "knows the same bill by the company it was linked to and by a number written another way", "counts a credit note with the number of an invoice as a bill of its own", "counts a bill of another year with the same number as one of its own" | Mitigated |
| R-01 | Repudiation | Somebody says the warning of a second entry never came: `confirmed` is a flag of the client and can be sent at once. | 2 | 1 | 2 | It is no control: a confirmed second entry changes no result. The audit entry names the other invoice (`twin`) and the person. | Review of `IncomingInvoices::enter()` | Accepted |
| R-02 | Repudiation | Who marked an invoice paid, or opened it again, is disputed. | 2 | 2 | 4 | Audit entries `einvoice_inbound.paid` (with source, day and amount) and `einvoice_inbound.payment_taken_back`; the payment stays as a record and the model refuses changes. The note is encrypted and not in the audit log. | "marks an invoice paid by hand with day and note, and opens it again" | Mitigated |
| I-04 | Information disclosure | The day and note of a payment tell more than a person should know. | 2 | 1 | 2 | Whoever has `einvoice_inbound.view` sees both, also without any right on the bank; no account, counterparty or text of the statement is shown here. | Review of `IncomingInvoiceController::details()` | Accepted |
| I-05 | Information disclosure | The VAT ID of a company in the customer list is read by typing in its name. | 1 | 2 | 2 | Shown on a typed invoice only with `crm.view`, for a token also `crm:read`. | "tells the VAT ID from the customer list only to who may see customers" | Mitigated |
| E-02 | Elevation of privilege | The bank routes write in this module past its license, rights or scopes, as they carry `module:bank` only. | 2 | 2 | 4 | `PaidInvoices` asks for the module, a license of the edition, both rights and the scopes itself; without them nothing is offered. | "writes nothing about payments without a license and offers no action", "proposes and marks nothing without the module, the right or the scope, or for another company" | Mitigated |
| E-01 | Elevation of privilege | Somebody books costs or sees invoices without permission. | 1 | 3 | 3 | Own permissions and scopes, tenant scope, composite foreign keys. | `IncomingInvoiceTest.php` | Mitigated |
| T-07 | Tampering | Another VAT status from a day in the past changes the costs of invoices that came in before (S-1787). | 2 | 2 | 4 | The tax counts as a cost by the status of the day of the service; the change needs a fresh password and is in the audit log. The files and what they say never change. | `modules/Invoices/tests/VatStatusTest.php` | Mitigated |
| T-08 | Tampering | A cost is hidden from the result by saying that it is the same as an invoice (S-1833). | 1 | 2 | 2 | Only for an approved expense of the same amount and currency within ten days; one invoice stands for one expense, kept by a unique key; it counts again when the invoice is rejected or its amount changed. Who said it is in the audit log. | `SameCostTest.php` | Mitigated |
| I-06 | Information disclosure | Whoever works on incoming invoices reads the expenses of colleagues through the question. | 2 | 2 | 4 | Needs `expenses.approve` for the whole company, for a token also `expenses:read`; without them the list is empty and an answer is refused. | "shows the expense of a colleague only to who may read it" | Mitigated |

## 4. Residual risks

| Risk | Why it may be accepted | Accepted by | Review date |
|---|---|---|---|
| Files, mailed, uploaded or added to a typed invoice, are scanned only where the operator sets up a scanner (`virus-scan.md`) | They are only offered as a download, never run or shown as they are. BL-084. | Open: product-owner | 31.01.2027 |
| A new bank account of a known supplier gives no warning | Projektrack pays nothing. BL-084. | Open: product-owner | 31.01.2027 |
| The PDF people see may say something else than the XML inside | Projektrack shows and books the XML, which counts in law. | Open: product-owner | 31.01.2027 |
| Whoever may assign can book on every project of the company | The permission belongs to the accounting. | Open: product-owner | 31.01.2027 |

## 5. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 7 | 29.12.2026 | The mailbox of the service desk is another mailbox with its own password and right. A mail for one never becomes something of the other; the rules for connections are the same (`service-desk.md`, question 8) | Open |
| 6 | 28.12.2026 | A limit of memory for each company, and no file left behind by one that ends the process (D-01, D-03) | security-engineer (retest of 28.12.2026, 2 medium repaired) |
| 5 | 26.12.2026 | A PDF of a few hundred bytes that keeps the reader busy (D-01) | security-engineer (review of 26.12.2026, 1 high repaired, retest open) |
| 4 | 26.12.2026 | The same cost as an expense (S-1833) | security-engineer (review of 26.12.2026, 2 low repaired) |
| 3 | 25.12.2026 | Costs by the VAT status of the day (S-1787) | Open |
| 2 | 24.12.2026 | Invoices typed in, paid state from the bank and by hand, findings of the reviews of 24.12.2026 | Open |
| 1 | 11.12.2026 | Initial model, with the repairs of SEC-66 to SEC-68 and SEC-72 to SEC-74 | security-engineer |
