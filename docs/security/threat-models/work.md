# Threat model: Work (tasks, boards, sprints)

| Field | Value |
|---|---|
| Module key | `work` |
| Edition | Community |
| Version of this model | 3 |
| Last updated | 25.12.2026 |
| Authors | security-engineer |
| Independent reviewer | Open |
| Status | Draft |
| Related ADRs and stories | ADR-0002, ADR-0006, PRD-TASK-01 to PRD-TASK-08, S-1758, S-1761, S-1762, BL-174 |

Rules: synthetic examples only; every threat has an owner, a mitigation and a test or review gate that verifies it. Open high risks block the milestone.

This model was written by reading the code. Line numbers are those of commit 427fadce. Tests named here exist; they were not run for it. Paths without a folder are below `modules/Work/`; tests without a file are in `modules/Work/tests/WorkTest.php`.

---

## 1. Scope and assets

- What the module does: people plan and do work as tasks. Tasks stand on boards, in a backlog and in sprints, and carry comments, files, checklists, links, booked time and own fields of the company. A query language finds tasks; filters keep queries.
- In scope: `modules/Work` with its web routes and API, the notices it sends, the export, and what it takes from project templates.
- Out of scope: the definition of workflows and the check by a second person (Workflow model), steps of rules (Automation model), booked time itself (Timesheets model), checking and storing files (Virus scan model, core).

| Asset | Classification | Why it matters |
|---|---|---|
| Titles, descriptions and comments | confidential | They tell of customers, faults and plans, and people paste what does not belong there. |
| Files of tasks | confidential | Screens, contracts, logs. |
| Own fields | confidential | The company decides what stands in them. |
| History of a task | evidence | It says who changed what, and the check by a second person is read from it. |
| Time on a task | personal | It shows how long somebody worked and when. |
| Saved filters | internal | Their text names customers, people and projects. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| `work.view`, `work.transition`, `work.comment` in a project (project member) | Medium | `/tasks`, board, backlog, comments, watching, taking a free task |
| `work.create`, `work.edit`, `work.assign`, `work.delete`, `work.bulk_edit`, `work.boards.manage`, `work.sprints.manage` (project lead) | Medium | The same pages, `/tasks/bulk`, sprints, `/tasks/projects/{project}/settings` |
| `work.issue_types.manage`, `work.custom_fields.manage` (administrator) | High | `/tasks/types`, `/tasks/fields` |
| API client | Medium, scope bound | `/api/v1/tasks`, scopes `work:read` and `work:write` |
| Rules of the company | As their owner | The steps in `Domain/WorkAutomation.php` |
| Somebody outside | None | No page of this module without signing in. Text of a stranger can come in through a rule that listens to an incoming hook. |

## 3. Threats

Rate likelihood (L) and impact (I) as 1 (low) to 3 (high); risk = L x I.

| ID | Category | Threat | L | I | Risk | Mitigation | Verification | Status |
|---|---|---|---|---|---|---|---|---|
| I-01 | Information disclosure | Tasks of another company are read or changed by their id. | 1 | 3 | 3 | Tenant scope on every table; ids of others look missing (`Domain/Access.php:78-85`). | `tests/Feature/Tenancy/CrossTenantHttpTest.php` "answers every web address with an id of another tenant as missing and changes nothing" and the same for the API; "does not drop the card of another company" | Mitigated |
| I-02 | Information disclosure | A person reads tasks of a project they do not work on. | 2 | 3 | 6 | Lists, search, board, export and links start from what is visible (`Domain/Access.php:53-58`). A hidden task and a missing one both answer 404. | "numbers the tasks of a project and lists only what a person may see", "shows on the board over all projects no card of a project that is not the person's, however long it keeps them", "shows a task beside the list to who may see it, and nothing to everybody else" | Mitigated, rest WRK-1 |
| I-03 | Information disclosure | A link is used to find out whether a task exists elsewhere. | 2 | 1 | 2 | Only visible tasks can be linked; everything else has the same answer (`Http/IssueController.php:541-554`). Links to tasks somebody may not see are left out (`Domain/IssueReader.php:189-191`). | "links tasks and keeps files behind the task" | Mitigated |
| I-04 | Information disclosure | Somebody left a project and still gets notices with titles of its tasks. | 2 | 2 | 4 | The job asks for `work.view` again for each person when it sends (`Domain/TellPeople.php:46-49`) and is stored encrypted. The digest asks again too. | "tells who gets a task, who is named and who watches", "lets the digest ask again whether a person may still open the task of a notice" | Mitigated for this module; rules see AUT-9 |
| I-05 | Information disclosure | A file is opened without the right to its task, or runs in the browser. | 2 | 3 | 6 | Files have no public address. The route checks the task first and takes only a file of this task (`Http/IssueController.php:249-255`). Only images are shown, the rest is a download (`app/Files/FileStore.php:140-154`). | "links tasks and keeps files behind the task"; `tests/Feature/Files/UploadTest.php` "never serves a file of another tenant" | Mitigated |
| I-06 | Information disclosure | Colleagues see how long each other worked on a task. | 2 | 2 | 4 | Everybody sees the sum; single rows only the own ones, or with `timesheets.approve` (`Domain/IssueReader.php:336-347`). | Review | Mitigated |
| I-07 | Information disclosure | A shared filter shows tasks its reader may not see. | 2 | 2 | 4 | A filter holds a question, not an answer: it is run with the rights of who opens it. | "keeps filters and shows them on the dashboard" | Mitigated, rest WRK-7 |
| I-08 | Information disclosure | A whole list is taken away. | 2 | 2 | 4 | Only visible tasks, 10,000 rows at most (`Domain/IssueSheet.php:21`), 20 exports a minute, each in the audit log with its count (`Http/SearchController.php:103`). | Review | Mitigated |
| T-01 | Tampering | Text of a query reaches the database as a command. | 1 | 3 | 3 | The query is parsed; fields come from a fixed list and values are bound. Limits: 4000 characters, 60 clauses, depth 20 (`Domain/Pql/PqlParser.php:25-29`). | "finds tasks with a query"; rule `raw-sql-from-variables` in `.semgrep/rules.yml` | Mitigated |
| T-02 | Tampering | Text of a task runs as script in the page of a reader. | 2 | 3 | 6 | No page of a module writes raw HTML; the content security policy allows no inline script. | `tests/Feature/Security/WebSecurityBaselineTest.php` "sends HSTS over HTTPS, nosniff, no framing and a strict policy with nonces"; review for the pages | Mitigated |
| T-03 | Tampering | A cell of the export runs as a formula. | 2 | 2 | 4 | A text that begins like a formula gets an apostrophe in CSV and is written as text in the workbook (`app/Support/TextTable.php:43,59`). | Review | Mitigated |
| T-04 | Tampering | Two people write over each other, or take the same task. | 2 | 2 | 4 | Every task has a counter; an old one is refused. A drop checks the right again on the locked row (`Domain/Issues.php:268-277`). | "refuses to write over the change of somebody else", "checks the right to take a task again on the locked row, when somebody else took it after the first check" | Mitigated |
| T-05 | Tampering | Someone changes the history of a task. | 1 | 3 | 3 | An entry refuses every update by the application (`Domain/IssueEvent.php:38-41`). It names the rule and who started it. | "writes into the history what was done to a checklist" for the entries; review for the refusal | Mitigated |
| T-06 | Tampering | A harmful file is put on a task. | 2 | 3 | 6 | Fixed list of kinds, checked by content, 25 MB (`config/uploads.php`), scan where the operator has a scanner. | `tests/Feature/Files/UploadTest.php` "refuses what the bytes reveal as not allowed"; `MalwareScanTest.php` | Mitigated |
| E-01 | Elevation of privilege | A member edits, gives away or deletes tasks. | 2 | 2 | 4 | Rights by field: a member may only take a free task and give the own one back (`Http/IssueController.php:468-482`). | "lets members move and take tasks, but not edit or create them" | Mitigated |
| E-02 | Elevation of privilege | Changing many tasks goes around the right on one of them. | 2 | 3 | 6 | Each task is checked by itself, 200 at most; what is refused is listed. | "changes many tasks at once", "refuses a date shift to who may change many tasks but not edit them", "applies nothing when a part of a drop is not permitted" | Mitigated |
| E-03 | Elevation of privilege | An API token does more than its scopes. | 2 | 3 | 6 | Scope and right are both asked for; every route has a marker. | "does the same over the API, within the scopes and permissions"; `tests/Feature/Security/RouteAuthorizationTest.php` "covers every route with a permission check or an explicit access marker" | Mitigated |
| E-04 | Elevation of privilege | A project template brings types, columns or rules somebody may not set. | 1 | 2 | 2 | What is taken is checked with the rights of who takes it. | `modules/Work/tests/TemplateTest.php` "takes nothing of the board and the rules that the person may not see or that names people (S-1758, review)" | Mitigated |
| R-01 | Repudiation | A task or comment is deleted and nobody did it. | 2 | 2 | 4 | Both deletions are in the audit log (`Domain/Issues.php:331,368`); the rows are kept, marked as deleted. | Review | Mitigated, rest WRK-2 |
| D-01 | Denial of service | Very many files, labels or lines on one task. | 2 | 1 | 2 | 50 files, 20 labels, 100 lines of a checklist; 60 comments, files or lines a minute; quota of storage for person and company. | "keeps a checklist of a task, counted on its card, for who may edit" | Mitigated, rest WRK-6 |
| I-09 | Information disclosure | The page of deleted tasks shows tasks of a project the person may not see (S-1794). | 2 | 2 | 4 | `work.view` and `work.delete` in this project for the list and for bringing back; another project or company answers 404. | `modules/Work/tests/WorkTest.php`, `CrossTenantHttpTest.php` | Mitigated |
| T-07 | Tampering | Removing the sample tasks deletes words of the company (S-1798). | 2 | 2 | 4 | A task with another title or a description, a comment, a file or hours stop the removal and are named; the samples are locked before the look, so nothing is added in between. Checklists and values of own fields go with the task, which the question says. | `SamplesTest.php` "removes nothing while something of the company hangs on a sample, and says what", "locks the samples before it looks what hangs on them" | Mitigated |

## 4. Residual risks

No open risk of this module is high or medium.

| Risk | Why it may be accepted | Accepted by | Review date |
|---|---|---|---|
| WRK-1 (low). The history names the number of a linked or parent task also when the reader may not see it (`Domain/IssueReader.php:357-360`). The links next to it leave it out. | Only key and number, no title. Repair: read these tasks through `Access::visible`. | Repaired in 0.24: "mentions a task in the history without its number to who may not see it" | 25.12.2026 |
| WRK-2 (low). An edited comment keeps only the mark that it was edited, not its old text, and is not in the audit log (`Domain/Issues.php:355-362`). | People see the mark. Repair: one audit entry for each edit. | Repaired in 0.24: an audit entry without the words; "writes an edited comment into the audit log and names the rule that wrote one" | 25.12.2026 |
| WRK-3 (low). A comment a rule writes stands as the words of the owner of the rule, without a mark (`Domain/Issues.php:337-344`). Changes of fields do name the rule. | The run log of the rule has it for 90 days. Repair: keep the name of the rule on the comment. | Repaired in 0.24: the comment keeps the name of the rule; same test | 25.12.2026 |
| WRK-4 (low). Every former description stays readable in the history (`Domain/Issues.php:177-179`, `Domain/IssueReader.php:350-391`). A password pasted by mistake cannot be taken out. | The secret has to be changed anyway. Repair: who may delete tasks can empty one entry, with an audit entry. | Repaired in 0.24: who may delete tasks empties a text everywhere in the history; "empties a text of the history wherever it stood, for who may delete tasks". Entries with exactly the same text are emptied; a former title stays in notices and mails that were already sent | 25.12.2026 |
| WRK-5 (low). Own fields of tasks have no restriction by person: everybody who sees the task sees all of them (`Domain/Fields.php:137-145`). Own fields of projects can be restricted. | The field is made by an administrator. Repair: a hint in the form of the field, later the same restriction as for projects. | Repaired in 0.24: the page of own fields says who sees them. A restriction by person comes with the field rights (PRD-CORE-03) | 25.12.2026 |
| WRK-6 (low). A query with many text searches has no limit of its own by the minute on `GET /tasks` (`Http/routes.php:62`); one person can keep the database busy. | Needs an account; size of a query is limited. Repair: a limit for requests with a query. | Repaired in 0.24: 120 a minute for a person; "limits searches with a query, and no plain list" | 25.12.2026 |
| WRK-7 (low). A shared filter shows its name and text to everybody with `work.view` in any project (`Domain/Filters.php:39-40,121-124`), so names of customers or people in it reach others. | Whoever shares it wrote it. Repair: say so beside the switch. | Repaired in 0.24: the choice reads "Everybody in the company" | 25.12.2026 |
| WRK-8 (low). Deleted tasks and comments stay in the database, and files of a deleted task on the disk, without an end (`Domain/Issues.php:323-335`, `Domain/Issue.php:52`). | A mistake can be put right by the operator. Repair: remove them for good after a set time. | Repaired in 0.24: gone for good after 90 days; "removes for good what was deleted long ago, and keeps what hours were booked on" | 25.12.2026 |

## 5. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 25.12.2026 | Initial model from the code of `next-1-0` | Open |
| 2 | 25.12.2026 | Low risks repaired (S-1779, S-1780) | security-engineer, see `docs/qa/0.24.md` |
| 3 | 25.12.2026 | Deleted tasks and bringing them back (S-1794), sample tasks and their removal (S-1798) | Findings of the security review of 25.12.2026 repaired, retest open |
| 4 | 29.12.2026 | A contract through which the service desk makes, reads and moves tasks. It asks the rights of the person in the project as the pages do; only the technical account of the service desk may create without them, in a project that was set for the customer. Everything on a task stays internal: what a customer sees lies in tables of the service desk (`service-desk.md`, I-01) | Open |
