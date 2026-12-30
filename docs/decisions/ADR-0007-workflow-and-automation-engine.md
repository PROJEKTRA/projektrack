# ADR-0007: Workflow and automation engine

## Status

Accepted, 16.11.2026

## Context

One engine must serve tickets, service desk, projects, work packages, quotes, invoices, absences, timesheets and roadmaps. No module builds its own automation. Requirements:

- **Workflows**: configurable state machines per entity type and project, statuses grouped into To do, In progress, Done; transitions with conditions, validators and post-functions; visual designer with simulation; versioning and safe migration of existing items; shipped templates (simple task, software development, Scrum, Kanban, IT incident, service request, problem, change with approval, content production, quote approval, invoice approval, absence approval).
- **Automation rules**: no-code builder with triggers (events, SLA thresholds, approvals, inbound email and webhooks, schedules aware of business calendars, manual buttons, time entry submitted, invoice overdue, budget threshold, absence approved), conditions (fields, PQL, roles, customer or contract, business hours, branches) and actions (set fields, transition, assign, create items, comment, email, notify, webhook, approvals, draft quotes or invoices, AI actions); delays and waits; smart values; scopes per project, customer, global; template library.
- **Safety**: loop detection, execution limits per rule and tenant, run log with inputs and outputs, test mode and dry run, enable/disable, ownership, audit trail, permission checks as rule owner or service actor.
- **Approvals**: single, multi-step and parallel, by email link or portal, delegation to deputies.
- **SLAs**: business-hour calendars, holidays, response and resolution goals per priority and contract, pause on "waiting for customer", warnings and breaches.
- Runs on AMP via database queue and cron; real-time execution with Redis workers.
- 0.9 ships without the engine, but its data (timesheet approvals) must fit the engine in 1.0 without breaking changes.
- Community gets workflows and basic automation; Business gets the full engine.

## Decision

1. **Data-driven, versioned state machines.** Workflow definitions, versions, statuses, transitions and transition rules are stored as data (see [data-model.md](../architecture/data-model.md), section 14). Statuses belong to the definition and are stable across versions; transitions belong to a version. Published versions are immutable. Every item records the version it runs on.

2. **Safe version migration.** Publishing a new version that removes statuses requires a status mapping; a resumable `workflow_migrations` job moves items in batches and logs each transition with the actor "system migration". Items keep working on the old version until migrated.

3. **Rules are registered code, configured by data.** Conditions, validators, post-functions, triggers, automation conditions and actions are PHP classes registered under stable keys through extension points (ADR-0002), each with a JSON Schema for its configuration and a translated label. Users compose them; users never write code. Modules contribute their own (for example `invoices.create_draft_invoice`, `ai.classify`).

4. **One runtime contract.** `WorkflowRuntime` exposes `availableTransitions(subject, actor)`, `transition(subject, transitionKey, actor, input)` and `simulate(definitionVersion, scenario)`. Issues store their status directly on `issues` for query speed; all other entity types use `workflow_item_states`. The runtime writes `workflow_transition_log` and publishes `IssueTransitioned` or `WorkflowTransitioned` through the outbox.

5. **Automation rule definition as a validated JSON tree**: `{ trigger, conditions, branches[], actions[] }`, stored in immutable `automation_rule_versions`. The builder UI edits the tree; the backend validates it against the registered schemas and the rule owner's permissions on save.

6. **Event-driven execution.** Triggers subscribe to outbox events (at-least-once, deduplicated by event ID per rule). Scheduled triggers are evaluated by the scheduler (one cron entry) using business calendars. Execution runs as a queued job: on AMP via the database queue processed by cron, with Redis workers when available. Manual triggers run synchronously up to a short time budget, then continue queued.

7. **Execution identity.** A rule runs as its owner or as a dedicated per-tenant service actor (`run_as`). Every action performs the normal policy and field permission checks for that identity; a rule can never do what its identity cannot. Changing a rule's owner or identity requires the rule management permission and is audited.

8. **Loop and runaway protection**:
   - Every event carries `causation_id` and `causation_depth`; actions executed by a rule emit events with depth plus one. Execution stops at depth 5 (configurable down, not up) and logs `AutomationLimitReached`.
   - A rule does not trigger on events caused by itself within the same causation chain unless explicitly allowed.
   - Counters per rule and per tenant (`automation_counters`) enforce limits per minute and per day; exceeding them pauses the rule and notifies the owner.
   - Each run has a maximum number of actions and a maximum wall time.

9. **Waits and delays** persist in `automation_waits` with `resume_at` (computed with business calendars) or `resume_on_event`. The scheduler resumes due waits. State is serialized data, never closures, so waits survive deployments.

10. **Dry run and test mode.** Dry run evaluates triggers and conditions against real data and records the actions that would run, without side effects (actions implement a `plan()` method in addition to `execute()`). Every rule can be tested against a chosen item before enabling. The run log stores inputs and outputs, redacted by the run identity's field permissions.

11. **Smart values** use a small, sandboxed template language (variable paths, filters, formatting by locale), parsed and evaluated by our own interpreter: no access to PHP, no loops beyond a bounded `each`, output escaped for the target channel (HTML email, plain text, JSON). Values respect field permissions of the run identity.

12. **Approvals** are a shared service (`approval_requests`, steps, assignees, decisions) used by workflow validators ("requires approval"), automation actions ("start approval") and modules directly. Policies: single, sequential multi-step, parallel (all or any). Delegation resolves deputies from the absence module at assignment time and records `delegated_from_id`. Decisions by email link use single-use, expiring shared links.

13. **SLA timers** are computed, not ticked. A timer stores `started_at`, accumulated business minutes and the next `due_at` computed from the business calendar; pause and resume recompute `due_at`. The scheduler scans `(status, due_at)` for warnings and breaches each minute and emits `SlaWarningReached` and `SlaBreached`. This works on AMP without long-running processes.

14. **AI actions** (classify, summarize, extract, draft, translate) are regular actions that call the AI gateway (ADR-0009). They respect AI policies, run in dry run like every action, and any customer-facing or financial output goes through an approval before it is sent or saved. Auto-run of low-risk AI actions requires `allow_ai_auto_run` on the rule, granted by an admin.

15. **0.9 compatibility.** In 0.9, timesheet approval is a built-in fixed flow (submit, approve or reject per project lead) recorded in `timesheet_approvals`. In 1.0 a shipped workflow definition "Timesheet approval" reproduces this flow; `timesheet_approvals.approval_request_id` links new decisions to the engine. Existing 0.9 records stay valid without migration. The same pattern applies to absence approvals in 0.10.

16. **Edition split.** Community: workflows, designer, event triggers, simple conditions and actions, manual triggers, run log. Business (`automation_pro`): scheduled triggers, branching, delays and waits, approvals in rules, SLA automation, template library, service actors, AI actions.

## Alternatives considered

| Alternative | Why not chosen |
|---|---|
| Framework-level workflow component with definitions in code or YAML | Good runtime, but definitions are static configuration; per-tenant, per-project editable and versioned workflows with item migration need a data-driven model. Its ideas (guards, marking) are reused. |
| External BPMN engine | Powerful, but requires a separate Java or Go service, which breaks the AMP profile and adds operational weight; BPMN is too complex for the "easy" goal. |
| Durable workflow orchestration service | Excellent for long-running processes, but needs dedicated infrastructure and workers; not compatible with shared hosting. |
| Embedding a general-purpose automation tool | Separate runtime, separate permission model, data leaves the product; conflicts with security and white label. |
| Per-module bespoke automation | Duplicated logic, inconsistent safety; explicitly ruled out by the product requirements. |
| User-written scripts in rules | Maximum flexibility, but a code execution surface in a multi-tenant system; rejected for security. |

## Consequences

Positive:
- One consistent mental model for users across tickets, approvals, quotes, invoices and absences.
- Safe by construction: permissions per run identity, loop limits, dry run, full run log.
- Works on plain AMP; scales with Redis workers without design change.
- 0.9 data stays valid when the engine arrives.

Negative and risks:
- Engine latency on AMP is bounded by the cron interval (up to about a minute for queued rules); acceptable, documented, and improved by real workers.
- The registry of conditions and actions must be kept stable and versioned; renaming a key breaks stored rules, so keys are permanent and deprecations are mapped.
- Workflow migrations on large tenants (50,000 tickets) need batching and progress UI.
- The visual designer and simulation are significant frontend work in 1.0.

## Open questions

- Default and maximum values for per-tenant execution limits per edition (to be calibrated with the 1.0 performance tests).
- Whether PQL conditions are evaluated in the database (fast, needs indexes) or in memory against the triggering item (simpler); likely both depending on the condition.
- Retention of run logs per edition (default 90 days proposed).
- Whether quotes and invoices use workflows for internal approval only, or also expose workflow statuses to customers.

## Amendment, 11.12.2026 (as built in 1.0)

- Statuses and transitions are JSON in `workflow_versions`, not rows of their own: a version is read and published as a whole, and nothing ever queries a single transition.
- Items always run on the current version. Publishing moves the items of a removed status to the mapped one in the same transaction, so no item is ever on an old version and `workflow_migrations` is not needed. Every move is in the history of the item.
- The workflow module does not know its items. It asks them through the contract `WorkflowItems` (count by status, uses, follow); the module Tasks implements it. Transitions are taken by the module that owns the item, with `Workflow::available()` and `Workflow::missing()`.
- Conditions and requirements are a fixed list (who may take it; assignee, estimate, due date, work package, comment, sub-tasks done). Registered classes follow when a second module needs its own.
- The condition of a rule is a query in the language of the module (ADR answers the open question: in the database). It runs with the rights of the owner, so it sees nothing the owner does not see.
- Steps are a list; every step is `{ do, settings }`. Steps that hold other steps (branches) put them in front of the rest when they run. What is left to do is stored in the run, so a wait is a run with the status `waiting` and a `resume_at`. `automation_waits`, `automation_run_logs` and `automation_counters` are not needed: log and rest are JSON in `automation_runs`, limits are counted from the runs.
- There is no outbox yet. Modules raise `App\Automation\Happened` after their transaction, with the facts a trigger filters by. Modules offer triggers, steps and words through `App\Automation\AutomationSource`, so the automation module knows none of them.
- Whoever saves or switches on a rule owns it. Nobody can write steps that run with the rights of somebody else. A rule whose owner has no account any more is paused.
- Limits: 5 rules in a chain, 20 steps, 3 levels, 500 runs per rule and hour, 10,000 per company and day. Runs are kept 90 days, runs whose condition was not met 7 days.
- Manual start needs `automation.run_manual`, since 0.30 in the Light set of ADR-0003 (BL-085).
- Business (`automation_pro`): schedules in the time of the company, rules for every task a query finds, if/else, steps for linked tasks, waits with working days, approvals, e-mails, webhooks both ways, invoice drafts, a note in the audit log, templates. It is one `AutomationSource` like any other; the engine knows nothing of it.
- An approval is a run that waits with a deadline and a key (`wake`). Answering raises `App\Automation\Woken`, and the run goes on with one of two lists of steps. No answer counts as no.
- Where data goes is decided by who may manage connections, not by who writes rules: a rule chooses a connection by name. Outgoing requests go to public addresses over HTTPS only, without redirects, to the address that was checked (`App\Support\PublicAddress`), signed with HMAC-SHA256. A call from outside brings four texts and nothing else.
- A rule for one customer is a rule for the company with the condition `customer = "Name"`.
- Not built: service actor (rules run as their owner), deputies for approvals, e-mail that starts a rule, drafts of quotes, variables (BL-086).

## Amendment, 29.12.2026 (0.33)

- A rule of the whole company can run as a service account instead of its owner (`automation_rules.runs_as_id`, S-2006). An account is a user of the kind Service (ADR-0003): it has a name and roles, counts for no license and cannot sign in. Business only, at most five for a company.
- The automation module knows accounts only through the contract `App\Automation\ServiceAccounts`. Without a module that serves it, a rule that runs as an account is paused and can be given to a person.
- Whoever writes steps for an account needs the right to use accounts and every right the account has. Otherwise the rule that nobody writes steps with the rights of somebody else would have a way around it.
- What happened is kept for 30 days, encrypted, so that a rule can be tried on it before it is switched on (S-2015). It is not an outbox: nothing is delivered from it.
- Built since: values kept for later steps (S-1889) and drafts of quotes (S-1892). Still not built: e-mail that starts a rule (BL-086).
- An approval has up to five steps, one after the other; inside a step one yes is enough or all have to agree (S-1909). The run waits for the approval as a whole: when one step passes to the next, the approval gives the run its new time through the contract `App\Automation\PausedRuns` and nothing wakes it. A run that wakes while a step is still open waits again.
- With more than one step the approval keeps a hash of what goes out after the yes. It is computed anew before each answer and after each change of the item; when it differs, the approval begins with its first step again, and the new words are the ones that are sent. With one step nothing changes: what was shown is what is sent.
- Nobody approves their own request: who set the rule off is left out of the people asked, and a step with nobody else fails at once. Two exceptions: rules saved before 0.33 ask the same people as before, and a step that names only the owner of the rule is a confirmation, not an approval.
- A deputy answers an approval for who is away (S-2001). Point 12 wanted deputies found when the question is asked; they are found at the moment of the answer instead, as for time and expenses (S-1844), so an absence that begins later counts and the right ends with it. The vote stays with the person who was asked, and `decided_by` names the deputy.
- A step can ask contacts of the customer (S-2000). What they answer is a declaration of theirs and no vote: it has a table of its own, `automation_questions`, with the encrypted text exactly as shown and its hash, and a row with an answer never changes, except that an erasure takes the person out of it. The link is an ordinary shared link (S-0987) made when the mail leaves; the portal asks for the same questions through the contract `Modules\ServiceDesk\Contracts\PortalQuestions`, and the customer of a task comes from `RequestCustomers`. Accounts of the portal have no API (S-1970), so there is none for these answers.
- A step of a workflow can need an approval (point 12, S-1915). The requirement `approval` is closed by itself: `Issues::move()` is the only door for the page, the board, several tasks at once, the API, rules and other modules, and it never counts the approval as there. Work asks through its contract `WayApprovals`, whose default says no, so a workflow keeps the step closed when the module is switched off. The Business module raises the trigger `automation_pro.way`; one normal rule answers it with the approval step, so steps, deputies and customers work as everywhere. After the last approval the rule asks for, the module moves the task itself through `Tasks::approved()`, only in the workflow and from the status it was asked in and along the way it was asked for. A no closes the way for the whole run; after an approval nobody answered, only one inside of its "else" can open it. Everybody counts once over all approvals of the run. The trigger is offered only to who may design workflows, because the rule decides who opens a step for the whole company. Two rules that fit are refused before anybody is asked: the faster group would decide.
