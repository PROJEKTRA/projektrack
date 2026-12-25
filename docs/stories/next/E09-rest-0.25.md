# E09: What is missing of the requirements up to 1.0 (releases 0.25 to 0.27)

Compared on 25.12.2026 with the code of 0.23. Each line is checked against the code again before it is built. Every story gets its criteria before its code.

Found: of 268 requirements 139 are done, 95 in part, 12 are missing, 22 cannot be judged from the code. Some lines were found twice.

## Part 1, release 0.25: roles, people, setup

| Requirement                             | Missing                                                                                                                                              |
| --------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------- |
| PRD-CORE-02, 03, PRD-ONB-09, PRD-CFG-01 | No screen for roles, the matrix of rights, rights on fields and view as another person; no roles service agent and product owner. First of all       |
| PRD-ONB-01                              | Setup is a list of links; no steps for country, language, time zone, currency, holidays, working hours and VAT status                                |
| PRD-ONB-02                              | Sample data only by command line, not removable                                                                                                      |
| PRD-ONB-04, PRD-CRM-02, PRD-CRM-03      | No preview of the tax case in the dialog of a client, no check of a VAT number at the register, no channel of delivery                               |
| PRD-ONB-05                              | Imports read CSV only, no spreadsheets                                                                                                               |
| PRD-ONB-07                              | No invitation by CSV, no projects in an invitation, no skills or languages of a person                                                               |
| PRD-ONB-08, PRD-SEC-03                  | No passkeys, no step for profile and language at the first sign-in                                                                                   |
| PRD-ONB-10                              | No kickoff checklist, copy of a project only by way of a template                                                                                    |
| PRD-CORE-08                             | Search does not find invoices, quotes and contacts                                                                                                   |
| PRD-PROJ-08                             | Templates carry no roles and no team                                                                                                                 |
| PRD-VIEW-01                             | Saved views only for tasks, without rows of a board and look of a card                                                                               |
| PRD-HELP-01, 03, 05                     | Help not offline, overview of keys only on pages of tasks, no hints on advanced fields, no tutorials, no documentation for developers beyond the API |
| PRD-NFR-UX-07                           | No density of the display                                                                                                                            |
| PRD-NFR-UX-04                           | Deleting asks and cannot be undone (BL-111)                                                                                                          |

## Part 2, release 0.26: documents and money

Each line with money, tax or time needs the review of finance before it is done.

| Requirement             | Missing                                                                                                                       |
| ----------------------- | ----------------------------------------------------------------------------------------------------------------------------- |
| PRD-INV-01              | No down payment and final invoice (BL-031); accountant                                                                        |
| PRD-INV-08, PRD-INV-06  | No tax decision for sellers in other EU countries, exempt services cannot be chosen; accountant                               |
| PRD-INV-11, PRD-INV-12  | No reference to the contract (BT-12), no Schematron at run time, one general error                                            |
| PRD-REP-05, PRD-REP-06  | No upload of templates of reports                                                                                             |
| PRD-REP-01, 04, 07      | No preset for a customer or a person over all projects; no choice of columns, groups and order; no batch by e-mail            |
| PRD-PROJ-03, 04, 05, 06 | No budget of money and quotas of roles in a contract, fixed thresholds and categories, no drag and drop in the work breakdown |
| PRD-TIME-02, 03, 08, 10 | No rows of tasks in the week, rounding only for a contract, no submission of a month                                          |
| PRD-CRM-05              | No history of activities with a client                                                                                        |
| PRD-QUO-01, PRD-QUO-04  | No attachments of a quote, no import of the costing sheet                                                                     |
| PRD-ABS-02, 03, 04, 05  | No view of a department, a project, a year; no heatmap, no hours; approvals only by person, deputies only for absences        |
| PRD-CTL-01              | No margin, percent complete cannot be entered                                                                                 |
| PRD-US-01, 02, 06       | No formats of telephone numbers, no prices with tax, few states                                                               |
| PRD-SEC-08              | Contacts cannot be exported or made anonymous                                                                                 |

## Part 3, release 0.27: platform and automation

| Requirement                                 | Missing                                                                                                                                                                                                                                                                                                                                                        |
| ------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| PRD-CORE-12                                 | API without projects, contracts, single work packages, submission and approval of time, periods, users, settings, reports; tasks without watching, editing comments and downloads                                                                                                                                                                              |
| PRD-LIC-02, 03, 05, 06, PRD-NFR-INV-11      | No activation code, check-in and license portal; 30 days of grace for too many users are not counted (PRD-LIC-07)                                                                                                                                                                                                                                              |
| PRD-NFR-PERF-05, PRD-AMP-04, 06, PRD-SEC-09 | No installer and no update on a screen, no channels, no security notices for administrators                                                                                                                                                                                                                                                                    |
| PRD-AMP-02, PRD-AMP-05                      | No object storage, search server, PDF service and live updates; no Helm chart                                                                                                                                                                                                                                                                                  |
| PRD-CORE-10, PRD-CORE-11                    | Switches of functions are read and never used; no approval of what a module may do                                                                                                                                                                                                                                                                             |
| PRD-CORE-06, PRD-SEC-05                     | Some settings only in files; no command to change keys                                                                                                                                                                                                                                                                                                         |
| PRD-INT-06                                  | No SAML, SCIM                                                                                                                                                                                                                                                                                                                                                  |
| PRD-NFR-INV-09                              | No list of allowed addresses, no hidden sign-in path                                                                                                                                                                                                                                                                                                           |
| PRD-NFR-PERF-03                             | No budget for scripts in CI                                                                                                                                                                                                                                                                                                                                    |
| PRD-WL-01, PRD-WL-02                        | No links for help and law, the line of the maker cannot be switched off, no view for partners                                                                                                                                                                                                                                                                  |
| PRD-NFR-UX-06                               | Offline only for time (BL-122)                                                                                                                                                                                                                                                                                                                                 |
| PRD-AUTO-01 to 05                           | Triggers created, changed and moved only for tasks, own fields cannot be chosen, no trigger for the outcome of an approval; no condition for business hours, contract, role; no calendar entry, quote draft, text from a template; no variables; no template for a reminder to the customer and for closing by itself. SLA and mail come with the service desk |
| PRD-WF-01, PRD-WF-03                        | Workflows run for tasks only; no templates for the approval of quotes, invoices and absences                                                                                                                                                                                                                                                                   |
| PRD-SEC-02                                  | No threat model of the bank and the command window (BL-176)                                                                                                                                                                                                                                                                                                    |

## Later releases take

PRD-ONB-06 and the service templates of PRD-WF-03 (0.28), calendars of PRD-AI-09 and PRD-INT-04 (0.32).

## Needs people outside

Penetration test, usability with people (MET-02, MET-03), a screen reader audit, Safari on a tablet, native speakers for fr, es, ar and fa (PRD-I18N-01, PRD-INV-18), AI against a real provider, videos (PRD-HELP-07), a platform for translations by the community (PRD-I18N-06).
