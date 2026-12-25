# Threat model: Workflow and approvals

| Field | Value |
|---|---|
| Module key | `workflow`; approvals are part of `automation_pro` |
| Edition | Community; approvals Business |
| Version of this model | 3 |
| Last updated | 25.12.2026 |
| Authors | security-engineer |
| Independent reviewer | Open for the whole text; security-engineer read the repairs of 25.12.2026 |
| Status | Draft |
| Related ADRs and stories | ADR-0002, ADR-0003, ADR-0007, PRD-WF-01 to PRD-WF-03, S-1758, S-1762, S-1763, S-1764, BL-174 |

Rules: synthetic examples only; every threat has an owner, a mitigation and a test or review gate that verifies it. Open high risks block the milestone.

This model was written by reading the code. Line numbers are those of commit 427fadce. Tests named here exist; they were not run for it. Tests without a file are in `modules/Work/tests/WorkTest.php`.

---

## 1. Scope and assets

- What the module does: an administrator draws the statuses of a kind of task and the steps between them. A step says who may take it, what must be there first, who is told, and whether a second person has to take it. Rules can ask people for an approval and go on with the answer.
- In scope: `modules/Workflow`, the use of workflows in `modules/Work` (`Issues.php`, `IssueTypes.php`, `IssuesOnWorkflows.php`), approvals in `ee/modules/AutomationPro`.
- Out of scope: tasks themselves (Work model), other steps of rules (Automation model), what AI wrote (AI model), the approval of times, expenses and reports, which have flows of their own.

| Asset | Classification | Why it matters |
|---|---|---|
| Published versions of a workflow | internal | They decide who may do what; older ones must stay as they were. |
| The step for a second person | control | It stands for "somebody else looked". |
| History of steps | evidence | The check by a second person is read from it. |
| Approvals, votes and comments | evidence | They show who let something go on, also a mail to a customer. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| `workflow.view` (project lead) | Medium | `/workflows`, `/workflows/{workflow}` |
| `workflow.design` (administrator) | High | Create, publish and delete at `/workflows` |
| `work.transition` in a project | Medium | Take a step of a task |
| `work.boards.manage` in a project (project lead) | Medium | Choose the workflow of a type at `/tasks/projects/{project}/settings` |
| `work.issue_types.manage` (administrator) | High | Choose the workflow of a type for the company |
| Who was asked for an approval, whatever their role | Medium | `/approvals` |
| API client | Medium, scope bound | `/api/v1/workflows` with `workflow:read` and `workflow:write`; `/api/v1/approvals` with `automation_pro:read` and `automation_pro:write` |

## 3. Threats

Rate likelihood (L) and impact (I) as 1 (low) to 3 (high); risk = L x I.

| ID | Category | Threat | L | I | Risk | Mitigation | Verification | Status |
|---|---|---|---|---|---|---|---|---|
| S-01 | Spoofing | Somebody answers an approval in the place of another. | 1 | 3 | 3 | Only a signed-in person who was asked has a vote; for all others the approval does not exist (`ee/modules/AutomationPro/Domain/Approvals.php:51-54`). There is no link to decide without an account. | `ee/modules/AutomationPro/tests/AutomationProTest.php` "asks for an approval and goes on with the answer" | Mitigated, rest WFL-3 |
| T-01 | Tampering | A published version is changed afterwards. | 1 | 3 | 3 | The model refuses every update (`modules/Workflow/Domain/WorkflowVersion.php:32-35`); a change is a new version. | "gives an older version by API to who may read workflows, never of another company (S-1763)" in `modules/Workflow/tests/WorkflowTest.php` for reading; review for the refusal | Mitigated |
| T-02 | Tampering | Two administrators publish over each other, or tasks are left in a status that is gone. | 2 | 2 | 4 | Publishing locks the workflow, refuses an old number and moves the tasks in the same transaction (`modules/Workflow/Domain/Definitions.php:113-138`). | `WorkflowTest.php` "moves items out of a status that is gone, or refuses" | Mitigated |
| T-03 | Tampering | A workflow is saved in which work gets stuck, or a program drops parts it does not know. | 2 | 2 | 4 | A check of start, end and ways before saving; 30 statuses and 100 steps at most. What a program leaves out stays as it was. | `WorkflowTest.php` "refuses workflows nobody can work with", "keeps each part of a step a program leaves out, and finds no version of an impossible number (S-1762, review)" | Mitigated |
| T-04 | Tampering | An approval is given twice or after its end. | 2 | 2 | 4 | The answer is taken under a lock, once for each person, only while it is open. No answer in time is a no. A no needs a reason (`Approvals.php:48-67,75-79`). | "asks for an approval and goes on with the answer" | Mitigated |
| T-05 | Tampering | What was approved is not what happens then. | 2 | 2 | 4 | A text of AI is kept with the run and shown in the approval (`ee/modules/AutomationPro/Domain/ProSteps.php:232`). Other words are not kept. | "asks AI only for who may, and nothing it wrote leaves without a person (PRD-AI-06, PRD-AI-07)" in `AutomationProTest.php` | Mitigated, WFL-2 below |
| E-01 | Elevation of privilege | A step is taken by somebody it is not meant for. | 2 | 2 | 4 | The server offers and takes only the ways out for this person (`modules/Workflow/Contracts/Workflow.php:96-105`), and refuses while something is missing. Who manages the project may take every step but one for other eyes. | "lets the reporter or people with a role take a step (S-1762)", "asks for more before a step, also for an own field, and says what is missing (S-1762)" | Mitigated, rest WFL-4 |
| E-02 | Elevation of privilege | One person takes a step and also its check. | 2 | 3 | 6 | The check is closed to who took the step before, also to who manages the project. | "keeps a step for other eyes than those of the step before (S-1762)" | Mitigated |
| E-03 | Elevation of privilege | One person uses a rule as the second person. | 2 | 3 | 6 | A rule never counts as a second person; its owner and who started it count as those who took its step (`modules/Work/Domain/Issues.php:466-489`). | "counts the owner of a rule and who pressed its button as those who took its step (S-1762, review)", "counts the owner of the rule that made a task, and keeps the person before a rule (S-1762, review)" | Mitigated |
| E-04 | Elevation of privilege | The type of a task is changed to get past the check. | 2 | 3 | 6 | A task that would land in a checked status starts anew (`modules/Work/Domain/Issues.php:572-585`). | "does not pass the check of a second person by a change of the type (S-1762, review)" | Mitigated for the type of one task; for the workflow of a type see WFL-1 below |
| E-05 | Elevation of privilege | A template of a project brings a workflow of others. | 1 | 3 | 3 | Only those who may set workflows get them, and only of the own company. | `modules/Work/tests/TemplateTest.php` "brings workflow, columns and rules only to those who may set them, and no workflow of another company (S-1758, review)" | Mitigated |
| I-01 | Information disclosure | Workflows or approvals of another company. | 1 | 3 | 3 | Tenant scope on workflows, approvals and votes. | Workflows: `WorkflowTest.php` "is closed to other roles and companies", `tests/Feature/Tenancy/CrossTenantHttpTest.php`. Approvals: review; that test leaves out licensed modules, see AUT-14 in the Automation model | Mitigated |
| I-02 | Information disclosure | Who only looks learns names of all own fields and roles. | 2 | 1 | 2 | Names only of what this workflow uses (`modules/Workflow/Http/WorkflowController.php:56-59`). | `WorkflowTest.php` "names own fields and roles to a viewer only as far as the workflow uses them (S-1762, review)" | Mitigated |
| I-03 | Information disclosure | A step tells people who may not see the task. | 2 | 2 | 4 | Each person once, and only with `work.view` in the project. | "tells the people a step names, each once and only who may see the task (S-1762)" | Mitigated |
| R-01 | Repudiation | Nobody knows who changed a workflow or gave an approval. | 2 | 2 | 4 | Creating, publishing, deleting, choosing a workflow for a type and every vote are in the audit log. | Review | Mitigated, rest WFL-6 |
| D-01 | Denial of service | A rule asks everybody again and again. | 2 | 1 | 2 | 20 people for each approval; the limits of rules. | Review | Mitigated |

## 4. Repaired since the first version

Found while this model was written, on 25.12.2026, all medium. Tests without a file are in `ee/modules/AutomationPro/tests/AutomationProTest.php` or `modules/Work/tests/WorkTest.php`.

| Id | Threat | Mitigation | Verification |
|---|---|---|---|
| WFL-1 | A project lead leaves the check of a second person and comes back. | Where tasks of the project would get around the check, out of the workflow that has it or back into it, only who manages types may choose. | "lets only who manages types take a check by a second person out of a project (BL-174, WFL-1)" |
| WFL-2 | What is sent after an approval is not what was approved. | The page shows the texts with receivers, also those of the steps after the question; they are sent as they were, for each item by itself. Too long to show means refused. | "sends after an approval what was shown when it was asked for (BL-174, WFL-2)", "shows who is asked everything a yes lets go, and refuses a question with too much text (BL-174, review)", "keeps the words of a task apart from those of its sub-tasks after a yes (BL-174, review)" |

## 5. Residual risks

No open risk is high or medium.

| Risk | Why it may be accepted | Accepted by | Review date |
|---|---|---|---|
| WFL-3 (low). The owner of a rule can be the one who approves it, also for a text of AI (`ProSteps.php:100,219-220`), and a program with a token of the person can give the answer (`ee/modules/AutomationPro/Http/routes.php:42`). | It is still a person, and named. The guides should say that an approval is not a check by a second person. Repair: leave out the owner when a text of AI waits. | Repaired in 0.24: the owner of the rule is left out where others are asked about a text of AI; alone they still decide | 25.12.2026 |
| WFL-4 (low). Who has `work.edit` can make themselves the reporter and take a step meant for the reporter (`modules/Work/Http/IssueController.php:594`, `modules/Work/Domain/Issues.php:551-560`). | By default only project leads have it, and they may take the step anyway. The history shows it. | Repaired in 0.24: only who leads the project makes themselves the reporter; "lets only who leads the project become the reporter by their own hand" | 25.12.2026 |
| WFL-5 (low). Publishing moves all tasks of a workflow inside one request (`modules/Workflow/Domain/Definitions.php:116-138`), reads every older version (`WorkflowController.php:124`) and has no limit by the minute (`modules/Workflow/Http/routes.php:18-22`). | Only administrators publish. Repair: a limit for these routes; move tasks in a job for large companies, as ADR-0007 planned. | Repaired in 0.24: 30 changes a minute; tasks still move inside the request | 25.12.2026 |
| WFL-6 (low). The audit entry of publishing does not say that a check by a second person was taken away (`Definitions.php:137`), and `workflow.view` shows how many tasks of all projects stand in each status (`WorkflowController.php:186`). | The versions can be compared. Repair: name the statuses that lost the check in the entry; show the counts only with `workflow.design`. | Repaired in 0.24: the entry names the statuses, numbers need `workflow.design`; "says in the audit log which status lost the check by a second person, and tells the numbers only to who designs" | 25.12.2026 |

## 6. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 25.12.2026 | Initial model from the code of `next-1-0` | Open |
| 2 | 25.12.2026 | Medium findings repaired | security-engineer, the repairs only |
| 3 | 25.12.2026 | Low risks repaired (S-1779, S-1780) | security-engineer, see `docs/qa/0.24.md` |
