# E08 Service reports

Epic goal: one-click service reports that fully replace monthly spreadsheets, in DOCX, PDF and XLSX (with real formulas), in the customer's document language, frozen once approved.

Estimates include implementation, tests, review and docs (build / tests / review and docs).

| ID | Title | Priority | Estimate | Sprint |
|---|---|---|---|---|
| S-0953 | Service report engine with presets and totals | Must | 20 | L2 |
| S-0954 | PDF export (LTR and RTL) | Must | 10 | L2 |
| S-0955 | DOCX export and template management | Must | 16 | L2 |
| S-0956 | XLSX export with formulas and CSV | Must | 10 | L2 |
| S-0957 | Snapshot and versioning of approved reports | Must | 8 | L2 |
| S-0958 | Batch generation for a month as ZIP | Should | 8 | L2 |

Epic total: Must 64 h, Should 8 h.

---

### S-0953 Service report engine with presets and totals

| Field | Value |
|---|---|
| Persona | Project lead |
| Priority | Must |
| Estimate | 20 h (build 10, tests 7, review and docs 3) |
| Sprint | L2 Core (22-25 Nov) |
| Dependencies | S-0944, S-0947, S-0950 |
| Modules | reports |
| Edition | Community |
| Reviewers | finance-tax, ux, security, qa |

**Story:** As a project lead, I want to generate a service report with one click from a preset, so that I deliver proof of work to the client in seconds.

```gherkin
Scenario: Monthly service report for a project with all employees
  Given a project "GG Operations" with contract "SOW-2026-03"
  And three employees with the roles Junior Consultant, Senior IT Project Lead and Technical Architect
  And approved time entries in October 2026
  When the project lead clicks "Service report > Project > Previous month"
  Then a document with all entries sorted by date in the locale date format is generated
  And it contains totals per role, per service category and a grand total
  And the totals in the XLSX export are formulas that equal the values in the PDF
  And the export is available as DOCX, PDF and XLSX

Scenario: Presets
  Then presets exist per work package, per employee (all projects or one project), per project with all employees, per contract and per customer
  And periods week, month, quarter and custom are available, default previous month

Scenario: Customer view vs internal view
  Given a report for the customer
  Then no cost rates or margins appear, and amounts appear only if the user chooses them
  And a user without "service_reports.view_amounts" cannot choose amounts

Scenario: Contract budget consumption
  Then the header shows customer, project, contract, period, report number and budget used and remaining

Scenario: Document language
  Given the client's document language is de and the user's UI language is bs
  Then the report is generated in de with DD.MM.YYYY dates
```

Decision of 7.12.2026 (QA report 0.9, section 6): totals per job role and per service category are built in 0.9.1 (BL-042); presets per work package, person, contract and customer, the periods week and quarter, and contract and budget in the header move to 0.10 (BL-044).

Built in 0.10 round 2 (BL-044): presets inside one project: the whole project, a work package with the packages below it, a contract, or a person who is or was a member (`scope` and `scope_id`, also `POST /api/v1/service-reports`, scope `service_reports:write`). A correction marks only the reports outdated that hold its time; a new version keeps the preset. Periods: last complete week (Monday to Sunday), month (default) and quarter in the time zone of the tenant, or custom. The header names the work package or person, and every contract of the report with its hour budget, used and remaining at the end of the period: approved time on the contract's work packages, corrections included, as the budget alerts count it; a contract without a budget says so. Still open: a person over all projects and the customer preset (a report spans one project today), and a money budget in the header (needs the finance review).

Since 0.11 (P-4, QA report 0.10, section 6): the contract preset holds the time booked on the contract, wherever its work packages are now, and the hour budget used in the header counts the time booked on the contract, as the contract totals and budget alerts do. A correction marks the report of the contract the corrected entry was booked on outdated.

Decision of the owner, 21.12.2026 (BL-124): no hour budget on a document for the customer. The header of a new or not yet approved service report names the contracts without budget, used and remaining hours; this withdraws that part of the scenario "Contract budget consumption" and of the note above. Approved reports keep their stored files unchanged. The owner can restore it per the same words "unless it is necessary". Second decision of the same day: who lacks `projects.budget.view` may not download the stored PDF or DOCX that print the budget, nor ask the customer to sign such a report; a new version is free of it, and withdrawing a request stays possible. Note on the implementation (not part of the decision): sign-off links made before the upgrade are not checked again and keep serving the stored PDF until they expire, at most 30 days.

---

### S-0954 PDF export (LTR and RTL)

| Field | Value |
|---|---|
| Persona | Project lead |
| Priority | Must |
| Estimate | 10 h (build 5, tests 3, review and docs 2) |
| Sprint | L2 Core (22-25 Nov) |
| Dependencies | S-0953 |
| Modules | reports |
| Edition | Community |
| Reviewers | ux, qa |

**Story:** As a project lead, I want a clean PDF with logo, totals and signature fields, so that the client can sign it.

```gherkin
Scenario: PDF on AMP
  Then the PDF is produced with mPDF without Docker, Node or Redis
  And it contains the tenant logo, header, entries, totals and signature fields

Scenario: Arabic PDF
  Given the document language ar
  Then the exported PDF service report is right-to-left with correctly shaped Arabic text

Scenario: Download is protected
  Then the PDF is served through a signed, expiring URL with X-Robots-Tag noindex
```

Decision of 7.12.2026 (QA report 0.9, section 6): the tenant logo and the signed, expiring URL are built in 0.9.1 (BL-042); the Arabic texts of the report move to 0.10 (BL-045). Until then a client with Arabic as document language gets the Bosnian texts in a right to left layout.

Built in 0.10 round 2 (BL-045): Arabic texts of the report and of the service categories (`lang/ar`, to be reviewed by a native speaker), shaped by mPDF; Western digits in documents (QA-12, ADR-0005 section 3, setting `i18n.document_digits`); in right to left documents names, descriptions, numbers, dates and amounts are isolated, in the PDF with `<bdi>` and in Word as runs of their own without the right to left mark (QA-13). The workbook was already right to left; a spreadsheet lays out each cell by its first letter. CSV has no direction.

---

### S-0955 DOCX export and template management

| Field | Value |
|---|---|
| Persona | Tenant admin |
| Priority | Must (simplification candidate: built-in templates only) |
| Estimate | 16 h (build 9, tests 4, review and docs 3) |
| Sprint | L2 Core (22-25 Nov) |
| Dependencies | S-0953, S-0909 (safe uploads) |
| Modules | reports |
| Edition | Community |
| Reviewers | security, ux, qa |

**Story:** As a tenant admin, I want to upload Word templates with placeholders and assign them per client and language, so that service reports look like our existing documents.

```gherkin
Scenario: Built-in template
  Then a default DOCX template exists in bs, en and de

Scenario: Upload and assign
  When the admin uploads a DOCX with placeholders "${project.name}" and a table block for entries
  And assigns it to client "Learnteq Demo GmbH" for language de
  Then service reports for that client in de use it and a preview is available before saving

Scenario: Invalid or unsafe template
  Given a DOCX with macros or an unknown placeholder
  Then the upload is rejected with a list of problems
```

Decision of 7.12.2026 (QA report 0.9, section 6): 0.9 has the built-in templates; upload, assignment and check of Word templates move to 0.10 (BL-044).

---

### S-0956 XLSX export with formulas and CSV

| Field | Value |
|---|---|
| Persona | Controller |
| Priority | Must |
| Estimate | 10 h (build 5, tests 4, review and docs 1) |
| Sprint | L2 Core (22-25 Nov) |
| Dependencies | S-0953 |
| Modules | reports |
| Edition | Community |
| Reviewers | finance-tax, qa |

**Story:** As a controller, I want XLSX exports whose totals are real formulas, so that totals stay correct when the client edits the sheet.

```gherkin
Scenario: Formulas
  Then each subtotal and the grand total in the XLSX are SUM or SUMPRODUCT formulas that match names exactly (REV-07)
  And after changing one hour cell, the totals recalculate correctly in a spreadsheet application
  And formula results equal the PDF values for the same report

Scenario: RTL sheet and CSV
  Then an ar report uses a right-to-left sheet view
  And a CSV export (UTF-8 with BOM) is available, with cells starting with "=", "+", "-" or "@" escaped
```

---

### S-0957 Snapshot and versioning of approved reports

| Field | Value |
|---|---|
| Persona | Controller |
| Priority | Must |
| Estimate | 8 h (build 4, tests 3, review and docs 1) |
| Sprint | L2 Core (22-25 Nov) |
| Dependencies | S-0953 |
| Modules | reports |
| Edition | Community |
| Reviewers | finance-tax, security, qa |

**Story:** As a controller, I want an approved service report frozen with a hash, so that what the client received can always be proven.

```gherkin
Scenario: Freeze on generation
  When the project lead generates the October report
  Then its content is sealed as an immutable snapshot with a SHA-256 hash

Scenario: New report instead of change
  Given a generated report SR-2026-0012
  When a correction entry changes October data
  Then regenerating creates a report with a new number
  And SR-2026-0012 remains available and unchanged
```

Decision of 7.12.2026 (QA report 0.9, section 6): approval of reports, stored files, the "outdated" mark and versions v2 are built in 0.9.1 (BL-042).

---

### S-0958 Batch generation for a month as ZIP

| Field | Value |
|---|---|
| Persona | Controller |
| Priority | Should |
| Estimate | 8 h (build 4, tests 3, review and docs 1) |
| Sprint | L2 Core (22-25 Nov) |
| Dependencies | S-0953 to S-0956 |
| Modules | reports |
| Edition | Community |
| Reviewers | qa |

**Story:** As a controller, I want all service reports of a month for all projects in one ZIP, so that month end takes minutes.

```gherkin
Scenario: Batch as background job
  When the controller starts "All projects > October 2026 > PDF"
  Then a background job creates one report per project and a ZIP download link is sent when finished
```
