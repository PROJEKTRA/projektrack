# Threat model: Service reports

| Field | Value |
|---|---|
| Module key | `service_reports` |
| Edition | Community |
| Version of this model | 3 |
| Last updated | 26.12.2026 |
| Authors | backend-engineer |
| Independent reviewer | security-engineer |
| Status | Draft |
| Related ADRs and stories | ADR-0004, docs/stories/0.9/E08-service-reports.md (S-0953 to S-0957), S-0961 |

Rules: synthetic examples only; every threat has an owner, a mitigation that links to a control in `docs/security/security-baseline.md`, and a test or review gate that verifies it. Open high risks block the milestone.

This first version covers the approval, the stored files, the outdated mark, the versions and the invoice from a report (S-0957, S-0961). Generation, downloads and signed links (S-0953, S-0954) follow in the next version.

---

## 1. Scope and assets

- What the module does: a service report lists the approved time of a project in a period, optionally with amounts. Its content is sealed with a SHA-256 hash. An approved report keeps its PDF, DOCX, XLSX and CSV unchanged; a change of its time marks it outdated, and a new version follows under the same number. An approved version can become one invoice draft.
- In scope: approval, stored files, outdated mark, versions, the contract `ApprovedReports` for invoices.
- Out of scope: approval of time (Timesheets), issuing invoices (Invoices).

| Asset | Classification | Why it matters |
|---|---|---|
| Sealed content and stored files of an approved report | finance | The client signs it; the invoice bills it. |
| Ids of the billable entries of a report | finance | They decide which time an invoice holds. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| Employee, project lead | Medium | `POST /service-reports/{report}/approve`, `POST /service-reports/{report}/versions` |
| Controller, tenant admin | High, tenant scope | The same, and `POST /api/v1/service-reports/{report}/approve`, `/versions` (scope `service_reports:write`) |

## 4. Permissions and tenant scope

| Action | Permission | Tenant scope enforced by | Negative test |
|---|---|---|---|
| Approve | `service_reports.approve` in the project, password confirmed again in the browser | Global scope | `modules/ServiceReports/tests/ServiceReportTest.php` |
| New version | `service_reports.approve` and `service_reports.generate` in the project | Global scope | `modules/ServiceReports/tests/ServiceReportTest.php` |
| Generate, in the browser and through `POST /api/v1/service-reports` (token scope `service_reports:write`), with a preset (S-0953) | `service_reports.generate` in the project, `service_reports.view_amounts` for amounts; the work package, contract or person of the preset is checked against the project (a person: member or approved time in it), an unknown project answers 404 | Global scope | `modules/ServiceReports/tests/ServiceReportTest.php` (presets of another project or tenant refused, SEC-22 to SEC-24) |
| Report for a customer or on a person over several projects (S-1827): generate, open, approve, version, download, sign-off | The right in every project of the report, `ReportAccess` in one place; generating takes only the projects where the author holds `service_reports.generate`, amounts need `service_reports.view_amounts` in all of them | Global scope | `modules/ServiceReports/tests/WideReportTest.php` |
| Send approved reports by mail (S-1837): what would go, the send, what became of it | `service_reports.send` in every project of the report, besides the right to see it (amounts need `service_reports.view_amounts`); asked at the preview, at the send and again when the mail leaves | Global scope | `modules/ServiceReports/tests/SendReportsTest.php` |
| Look of the reports of a customer (S-1840): read, keep | `service_reports.generate` in at least one project of the customer; else 404 | Global scope | `modules/ServiceReports/tests/ReportLookTest.php` |
| Own DOCX templates (S-1850): list, sample, starting template, save, remove | `core.settings.manage` and `service_reports.view` in at least one project, password confirmed again in the browser; saving and removing over the API needs the scope `core:admin` and a person, not an app; a customer without a project the person may see is not offered and its template answers 404 | Global scope | `modules/ServiceReports/tests/TemplateTest.php`, `tests/Feature/Tenancy/CrossTenantHttpTest.php` |

## 5. STRIDE analysis

| ID | Category | Threat | L | I | Risk | Mitigation | Verification | Owner | Status |
|---|---|---|---|---|---|---|---|---|---|
| T-01 | Tampering | A correction of the time comes in while a report is generated; the report never shows it and is never marked outdated. | 2 | 3 | 6 | Generation, approval and the outdated mark wait for the same lock of the project; the approval compares the entries with the time as it is now. | Tests "takes the lock of the project ...", "refuses to approve a report whose time was corrected while it was generated" | backend-engineer | Mitigated |
| T-02 | Tampering | A stored file is changed on the disk. | 1 | 3 | 3 | SHA-256 checked on every download, refusal and audit entry `service_reports.file_mismatch`. | Test "writes an audit entry when a stored file does not match its hash" | backend-engineer | Mitigated |
| T-03 | Tampering | The kept entries of an approved report are changed in the database. | 1 | 3 | 3 | Hash of the entries in the audit entry of the approval, checked before an invoice. | Test "refuses a report whose billable entries are not those of its approval" | backend-engineer | Mitigated |
| E-01 | Elevation of privilege | Someone who may approve but not generate makes a new version. | 1 | 2 | 2 | A new version needs both rights. | Test "needs the right to generate in the project as well for a new version" | backend-engineer | Mitigated |
| I-01 | Information disclosure | Through a report over several projects someone learns time, amounts or names of a project they have no right in. | 2 | 3 | 6 | Every reading way asks the right in each project (`ReportAccess::sees`); projects left out are counted, never named, and only for somebody who may report on at least one with time in the period; a report with one left out is never approved. | Tests "opens a report only for who may see the reports of every project in it", "says how many projects are left out without their names ..." | backend-engineer | Mitigated |
| I-02 | Information disclosure | The time of a person with all customers reaches a customer. | 1 | 3 | 3 | The document says that it is for the inside; it is left out of sign-off and refused for an invoice. | Test "neither invoices nor sends out ..." | backend-engineer | Mitigated |
| I-03 | Information disclosure | A report on a person tells in how many other projects the person worked, or a report left out of a customer's report is approved in a new version. | 2 | 2 | 4 | A report on a person only says that there are others; approval and a new version are refused while a project is left out. | Tests "says how many projects are left out ...", "makes no next version while a project of the customer would be left out of it" | backend-engineer | Mitigated |
| D-01 | Denial of service | Every approval of time reads all wide reports with their content, or a report of 5,000 entries stops a worker. | 2 | 2 | 4 | Only reports the time can concern are read, without the content; a PDF of many rows is written in tables of 250; a sheet of many cells leaves the sums to the spreadsheet program; 30 requests a minute; one preview at a time for each person. | Tests "reads only the reports an approval of time can concern ...", "makes a report over 100 projects and 5,000 entries ..." | backend-engineer | Mitigated |
| T-04 | Tampering | Time of a project that had none is approved while a report for its customer is approved. | 1 | 3 | 3 | Generation and approval lock every project of the customer, or the person, as an approval of time does; the approval compares with the time of all projects. | Test "marks a report outdated when time of one of its projects changes, also of a project that had none" | backend-engineer | Mitigated |
| I-04 | Information disclosure | A report reaches the wrong customer or a stranger: another customer's report in the mail, a project that went to another customer since, a typed address, a contact deleted while the mail waits, an address the company does not allow. | 2 | 3 | 6 | Addresses only from the contacts of the customer; every report of a mail must belong to that customer now and name it in its frozen content, by its id, not only by its name; the policy for external sharing counts; all of it is asked again by the job right before the mail leaves; a report on a person never goes. | Tests "never gives a customer the report of another one", "names what is not sent and why", "checks again when the mail leaves that it still may", "tells two customers with the same name apart" | backend-engineer | Mitigated |
| I-05 | Information disclosure | Addresses stay in the audit log or for ever in the table of mails, or a mail that waited in a backup leaves after its restore. | 2 | 2 | 4 | The audit log holds counts; addresses go after 365 days (while the module is on) and when a contact is erased, which also stops a mail that waits; the job knows its rows by id, so no failed query writes an address into a log; waiting mails fail after a restore. | Tests "gives a contact what it got ...", "checks again when the mail leaves ..." | backend-engineer | Mitigated |
| I-06 | Information disclosure | A report without the names of people still tells them: in the file name, the sums, the figures behind it, the spreadsheet or the interface. | 2 | 3 | 6 | The names are left out when the content is frozen, not when it is drawn, so no file and no answer can hold them; a report on a person always names them and never goes to a customer. | Tests "groups by package, orders by date and leaves out the person in all four files", "names nobody in the head of a report on one person either" | backend-engineer | Mitigated |
| T-05 | Tampering | A choice of columns, groups or order changes a sum, or an approved report changes when the look of its customer does. | 1 | 3 | 3 | The sums are made before the look; the look is frozen with the content. | Tests "has the same sums with every choice ...", "starts a new version with the look of the version before ..." | backend-engineer | Mitigated |
| D-02 | Denial of service | One person sends mail without end, or the same report again and again by double clicks. | 2 | 2 | 4 | 200 mails a day for each person, the limit of the plan, 10 sends a minute, 300 reports in a send, the same report to the same address not while a mail waits and only once in 10 minutes, under a row lock, 10 MB for each mail. | Test "refuses more than a mail holds and more than a person may send in a day" | backend-engineer | Mitigated |
| T-06 | Tampering | A template from outside brings macros, an embedded program, a field or a relation that loads something when the customer opens the file, or XML that grows without end. | 2 | 4 | 8 | The file is read when it is saved and each time it is filled, and only what is known is taken: names and types of parts exactly as an office program writes them, one document, relations by a list, links to pages and mail addresses only from a link somebody presses, pictures only from the file and every relation only to a part of it or to a place in the document itself, fields by a list and none named by another field; each piece of a field stands where an office program looks for it, all in one place and with nothing else among them; every element of the text only where it can stand. XML is plain UTF-8 without definitions, with few attributes and names; no DOCTYPE, no two parts of one name, at most 500 parts, 20 MB unpacked, 4 MB of XML, 1,000 relations, 5,000 pieces of fields, 20,000 pieces of text and 200 placeholders. The bytes are compared with their hash first; a locked, lost or changed template stops the file and never gives another. | `TemplateTest.php` "refuses a file that could run, load or tell something", "takes at most 200 placeholders, and writes them quickly", "stops the DOCX of a report whose ..." | backend-engineer | Mitigated (retests closed, change log 6 to 10) |
| T-07 | Tampering | A template makes the file say less than the report or something else: without the sums, without what is left out, with an amount under another name, with text of the report taken for a placeholder, or with data beside the text that an office program shows instead. | 2 | 3 | 6 | Number, customer, project, period, rows and sums have to stand in the text of the document itself, not hidden, in no element an office program leaves out, and not only in the second of two branches or in one for a program nobody has (a made-up element in the name of a known drawing is not noticed; the sample shows the gap); the contract and what is left out come with the rows and the sums; the amount comes with its label; placeholders are looked for once, before anything is filled in; a field bound to other data is unbound. White or tiny letters can not be told apart from a design: who writes templates (`core.settings.manage`, confirmed password) looks at the sample. | `TemplateTest.php` "names what a template lacks ...", "fills a template with the rows, groups and sums of the program ...", "says in the DOCX, own or from a template, what the PDF says" | backend-engineer | Mitigated (retests closed, change log 6 to 10) |
| I-07 | Information disclosure | A template tells a customer who made it, comments, tracked changes or what is meant for another customer. | 2 | 2 | 4 | Comments, tracked changes and every author in the text are refused; hidden text is refused, because the sample does not show it, also in footnotes and endnotes and when a style hides it, and so is text in a header or footer that is switched off; of a template saved before both are left out when it is filled; parts, pictures and links that only an unused relation names are left out too; what stays although nobody sees it is in BL-258; the properties, the small picture, people, stored data, building blocks, variables, marks for who may change what, and places of pictures are left out of the filled file, which keeps only its title; data inside a picture itself stay as they are; a template of a customer is taken only for that customer; a report on a person takes none. | `TemplateTest.php` "gives the customer nothing about the people and programs behind the template", "gives out nothing unseen of a template saved before", "drops what only a relation nobody uses leads to ...", "takes the nearest template ...", "changes nothing about the PDF, and never the report on a person" | backend-engineer | Mitigated (retests closed, change log 6 to 10) |
| R-01 | Repudiation | A person approves a report of their own project. | 2 | 2 | 4 | See section 8. | Review | product-owner | Proposed |

## 8. Residual risks and decisions

| Risk | Why it may be accepted | Accepted by | Review date |
|---|---|---|---|
| Self-approval: the project lead who generated a report may approve it. | The time in the report was already approved by a second person in Timesheets, or, in a company where nobody else could approve, is marked as approved without one (S-1822); the report adds no new figures. Only administrators and controllers see amounts. The approval asks for the password again and is in the audit log with the hashes of the files and entries. | Open: proposed after the independent security review (L-2), awaiting the product owner | 31.01.2027 |
| Whoever may make reports in one project of a customer keeps the look for all of its projects: they can put the names back in, or choose a language in which a report with amounts cannot be invoiced. | The look is for the customer, not for the project. The change is in the audit log, a person looks at each report and approves it, and a new version is in the language of the customer again. | Open: low, awaiting the owner | with 0.28 |

## 9. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 08.12.2026 | Approval, stored files, outdated mark, versions, invoice from a report | security-engineer |
| 2 | 26.12.2026 | Reports over several projects, list and files through the API (S-1827) | security-engineer (review of 26.12.2026, 3 medium and 8 low repaired) |
| 3 | 26.12.2026 | Approved reports by mail (S-1837) | security-engineer (review of 26.12.2026, 6 low repaired) |
| 4 | 26.12.2026 | Look of a report, kept for a customer (S-1840) | security-engineer (review of 26.12.2026, 1 low written down in section 8); finance (review of 26.12.2026, 1 high and 5 low repaired) |
| 5 | 26.12.2026 | Own DOCX templates (S-1850) | security-engineer (review of 26.12.2026, 4 medium and 3 low repaired, retest closed); finance-tax-expert (4 medium and 5 low repaired) |
| 6 | 26.12.2026 | Fields, relations, hidden text and time of the check (T-06, T-07, I-07) | security-engineer (second review of 26.12.2026, 2 medium and 3 low repaired, retest closed) |
| 7 | 26.12.2026 | Words, place and number of fields, placeholders nobody sees, targets in the network (T-06, T-07) | security-engineer (retest of 26.12.2026, 1 medium and 5 low repaired, retest closed) |
| 8 | 26.12.2026 | Nested hidden text and fields over many parts are looked through once and counted once; the file a template was made from is taken and never given on (T-06, I-07) | security-engineer (retest of 26.12.2026, 1 medium and 2 low repaired, retest closed) |
| 9 | 26.12.2026 | A part and its relations belong together whatever the letters of their names (T-06) | security-engineer (fourth reading of 26.12.2026, nothing above low; its one low point repaired) |
| 10 | 26.12.2026 | Notes with their links go whatever the letters of their name, and data about the author are taken in one place only (I-07) | security-engineer (fifth reading of 26.12.2026, 2 low repaired) |
| 11 | 29.12.2026 | Text hidden by a style or in footnotes, headers that are switched off, relations nobody uses, links to a place in the document (T-06, T-07, I-07): findings M4 and M5 of the review of S-1947 | Open |
