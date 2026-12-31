# E07: The way to 1.0

> The releases after 0.35 and their dates are replaced by [E26](E26-plan-0.36-to-1.0.md) since 31.12.2026. What is written here stays as the record of the earlier plan.

Format and Definition of Done as in `E02-owner-requests-21-12-2026.md`. Started on 24.12.2026 by order of the owner: develop until 1.0.

Basis: every requirement of `docs/product/PRD.md` with the release 1.0 was compared with the code of 0.18 on 24.12.2026. Work, workflows, rules, views and AI: 24 of 43 done, 19 partly, none missing altogether. Platform, languages, United States and sale: larger gaps, listed below.

## Order

What a person feels every day comes first, then what an administrator sets up, then what is needed to sell. A release may be skipped for the live server (S-1747).

| Release | Theme               | Stories                                                                                                                                                                                                                                |
| ------- | ------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| 0.19    | Every day           | S-1755 names after "@", S-1756 timer on a task, S-1757 saved views, S-1758 templates with rules, workflow and board columns, list of users asks for the rights once                                                                    |
| 0.20    | Rules and workflows | Conditions for rules on invoices, absences and time; rules set more fields; conditions, checks and notices in a workflow; workflow drawn by hand; old versions of a workflow opened and restored; limit of AI costs per person and use |
| 0.21    | Ready to be checked | Accessibility scan in the CI, 50,000 tasks in the performance test, export and anonymization of the data of a person, SECURITY.md and security.txt, more tours, quick reference cards, search on the documentation website             |
| 0.22    | Languages           | French, Spanish, Arabic and Persian drafted and marked as preview until a native speaker has read them; calendars and digits per person                                                                                                |
| 0.23    | Sale and operation  | Checkout and trial (built on the branch `license-sale`, to be brought up to date), self-signup, own domains, Community edition as a repository of its own, repairs of the penetration test                                             |

Decided by the owner on 25.12.2026: what was to be the release candidate of 1.0 is 0.23. 1.0 is the complete version, with every change and repair; the releases 0.24, 0.25 and so on bring what is still missing, in order. When all of it is done, the next release is 1.0, also if that is earlier than planned. The comparison of 25.12.2026 found more missing than one release can carry, so the rest of 1.0 became three releases, and the later ones count on by two.

The same day the owner widened the scope: 1.0 also takes in what the PRD marks 1.1, 1.2, 1.3 and 2.0, and the size of the work decides how many releases there are before it.

| Release | Theme                     | Requirements                                                                                                                                                                                                                                                                         |
| ------- | ------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| 0.24    | Findings and repairs      | Every open finding of the QA reports, the low risks of the threat models (BL-182), open rests in `docs/backlog.md` that need nobody outside                                                                                                                                          |
| 0.25    | Roles, people, setup      | Roles and their rights on a screen, setup, invitations, imports, search, users by API: [E11](E11-setup-people-0.25.md), S-1785 to S-1801                                                                                                                                             |
| 0.26    | Sign-in and display       | Passkeys, projects, help and display: [E11](E11-setup-people-0.25.md), S-1802 to S-1821                                                                                                                                                                                              |
| 0.27    | Documents and money       | One person alone, down payment and final invoice, budgets, margin, categories, history of a customer, files on a quote, rounding: [E12](E12-documents-money-0.27.md), S-1822 to S-1836                                                                                               |
| 0.28    | Time, leave and documents | Reports by mail and over several projects, official check of an e-invoice, quotas, time on tasks, team calendar, deputies, costing read back, views of more lists: [E12](E12-documents-money-0.27.md), S-1837, S-1838, S-1840 to S-1849, S-1851, S-1852                              |
| 0.29    | Documents and leave, rest | Own template for reports, a look for each customer, leave by the hour, departments, holidays of a town, copy to the cent, telephone numbers, more US states: [E12](E12-documents-money-0.27.md), S-1850, S-1853 to S-1857, S-1859, S-1860; S-1839 and S-1858 wait for the accountant |
| 0.30    | Assistant                 | A dialog for commands on every page, and documents from which customers, projects and the company are entered: [E13](E13-assistant-0.30.md), S-1861 to S-1866, PRD-AI-17, PRD-AI-18                                                                                                  |
| 0.31    | Platform                  | Complete API, installer and update on a screen, keys that can be changed, allowed addresses: [E14](E14-platform-0.31.md), S-1867 to S-1884, and repairs: [E20](E20-repairs-0.31.md). License portal, storage and SAML need somebody outside (BL-230 to BL-236)                       |
| 0.32    | Service desk              | PRD-SD-01 to PRD-SD-04, PRD-SD-08, PRD-ONB-06: portal, e-mail to ticket, SLA, queues, processes: [E16](E16-service-desk-0.32.md)                                                                                                                                                     |
| 0.33    | Service desk, automation  | PRD-SD-06, 07, 09, 10, PRD-AI-10, PRD-ABS-05, PRD-CRM-05, templates of rules and workflows for service: [E17](E17-service-automation-0.33.md), and the rules for quotes, invoices, projects and absences: [E14](E14-platform-0.31.md), S-1885 to S-1892                              |
| 0.34    | Controlling, resources    | PRD-CTL-01 to PRD-CTL-07, PRD-GANTT-03, 04, 05, 07, PRD-ABS-07, PRD-AI-12: [E18](E18-controlling-0.34.md)                                                                                                                                                                            |
| 0.35    | Products                  | PRD-PM-01 to PRD-PM-05, roadmap views of PRD-VIEW-01: [E19](E19-products-0.35.md)                                                                                                                                                                                                    |
| 0.36    | Knowledge and exchange    | PRD-KB-01 to PRD-KB-06, PRD-SD-05, PRD-AI-11 (rest), PRD-AI-13, PRD-REP-12, PRD-INT-03, 04, 05, PRD-INV-13 (interface for transmission), PRD-INV-19 (booking batch), PRD-GANTT-08                                                                                                    |
| 0.37    | Agents and extensions     | PRD-AI-14, PRD-KB-07, PRD-CORE-11 (public kit), PRD-LIC-12, PRD-INV-09 (adapter), PRD-INT-07                                                                                                                                                                                         |
| 1.0     | „Bosanski ljiljan“        | All of the above done, tested and reviewed, and what needs somebody outside                                                                                                                                                                                                          |

A theme that is too large is split, and the numbers go on. The theme of 0.25 was split on 25.12.2026: every release after it counts on by one. The rest of 0.28 was split off on 26.12.2026, so 0.29 and all after it count on by one again. The owner asked for the assistant on 26.12.2026: it is 0.30, and all after it count on by one once more. Numbers of later releases inside single stories are those of the day they were written; this table counts.

The stories of 0.31 to 0.35 are written out since 29.12.2026: 223 in six files, with the core of each release and the groups that wait in [E15](E15-plan-0.31-to-0.35.md). The groups come after 0.35, and the numbers after it count on. Later releases get their stories when their turn comes.

## Older entries of the backlog and their release

Set on 25.12.2026, so that nothing open is without a release. Each is checked against the code again when its turn comes.

| Release | Entries of `docs/backlog.md`                                                                                                                                                                     |
| ------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| 0.24    | BL-156 (first part), BL-170 to BL-173, BL-175 to BL-177, BL-180 to BL-182                                                                                                                        |
| 0.25    | BL-007 (common passwords), BL-024, BL-025 (theme), BL-052, BL-053 (own fields, portfolio), BL-071 and QA-52 (users by API), BL-104, BL-105, BL-111, BL-126, BL-179                               |
| 0.27    | BL-046, BL-067, BL-089, BL-115, BL-116, BL-125, BL-147, BL-155, BL-166                                                                                                                           |
| 0.31    | BL-001, BL-002, BL-003, BL-009 (audit chain and keys), BL-011, BL-013, BL-014, BL-017 to BL-023, BL-027 to BL-029 (server, Docker, license), BL-121, BL-124, BL-156 (rest), BL-164 (wipe), WFL-5 |
| 0.32    | BL-091 (board of tickets); BL-049 after 0.35 (S-2010)                                                                                                                                            |
| 0.36    | BL-178                                                                                                                                                                                           |
| Owner   | BL-183                                                                                                                                                                                           |

## Needs the owner or somebody outside

- External penetration test: provider and date. The PRD asks for it before 1.0.
- Usability test with five people. BL-095 moved it to 1.1, the PRD asks for a SUS of 85 before 1.0.
- Native speakers for French, Spanish, Arabic and Persian.
- Payment provider for the checkout and for payment links on invoices (PRD-US-04), final prices, terms (license, contributors, SaaS).
- Hosting, wildcard domain and certificate for self-signup; domain of the documentation website.
- Accountant: `docs/decisions/open-tax-questions.md`.
- Approval of quotes and invoices. Absences, time and expenses have an approval of their own that works; quotes and invoices have none: who may issue, issues. Proposal: the small check of S-1890 and S-1891, off by default, not the workflow engine.

Moved by earlier decisions and not part of 1.0: import from the previous work tool (BL-088, 1.3), automation that needs the service desk (BL-086, 1.1), a sales tax service and more states (BL-087, 1.1).

## S-1755 A name is chosen after "@"

Status 24.12.2026: built.

Persona: a team member who wants a colleague to read a comment.

User story: As a team member, I want to choose a name after typing "@", so that the colleague is really told, without me having to know how the name is written.

What exists: a text that holds "@" and the full name of a person of the project tells that person. A name with a typing error tells nobody, and nothing says so.

```gherkin
Scenario: Choosing a name
  Given a task of a project with "Amira Hodžić" and "Amir Kovač"
  When I type "@ami" in a comment
  Then both are offered below the field
  And I choose with the arrow keys and Enter, or by tapping
  And the comment holds "@Amira Hodžić " with the cursor behind it

Scenario: Letters without their marks find the name
  When I type "@hodzic"
  Then "Amira Hodžić" is offered

Scenario: No choice wanted
  When I press Escape, or type an address such as info@example.test
  Then nothing is offered, and Enter makes a new line as always

Scenario: Only people of the project
  Then nobody is offered who cannot open the project
```

Fields: comment and its correction, comment of a step in the workflow, description of a task.

## S-1756 The timer starts on a task

Status 24.12.2026: built.

Persona: a team member who works on tasks and forgets to write down the time.

User story: As a team member, I want to start and stop the timer on the task I work on, so that the time lands on the task and in my timesheet without typing.

What exists: one timer per person on a work package, on the page of the day. Time on a task is typed.

```gherkin
Scenario: From start to booked time
  Given a task that counts at a work package I may book on
  When I start the timer on the task and stop it after 25 minutes
  Then the task shows 25 minutes of mine
  And my timesheet holds a draft of 25 minutes on that work package with the key of the task

Scenario: Only one timer runs
  Given the timer runs on another task
  When I start it here
  Then the time so far is booked on the other task, and the timer runs here

Scenario: Over midnight
  When the timer runs from 23:50 to 00:20
  Then the task and the timesheet hold 10 minutes of the first and 20 of the second day

Scenario: Time that cannot be booked is not lost
  Given the month was closed meanwhile
  When I stop the timer
  Then I read why, and the timer goes on

Scenario: The task is gone or moved
  Given the task was deleted, or I may no longer open it, while the timer ran
  When I stop the timer
  Then the time is booked on the work package it was started for

Scenario: I left the project meanwhile
  When I stop the timer
  Then I read why it cannot be booked, and the timer goes on until I am back or discard it

Scenario: Forgotten overnight
  Given the timer runs since another day
  Then the task says since when, and leads to the page where I enter when I stopped

Scenario: Without the right to book, or without a work package
  Then the task offers no timer
```

Time logic: tests first, review by finance and QA.

## S-1757 A saved filter keeps how the list looks

Status 24.12.2026: built. The list groups by what it is sorted by, so the grouping is kept with the sorting.

Persona: a project lead who looks at the same tasks in the same way every Monday.

User story: As a project lead, I want a saved filter to keep the kind of view, columns, sorting and grouping, so that I and my team open the same picture with one click, on any device.

What exists: a saved filter keeps the question only. Columns and grouping stay in one browser.

```gherkin
Scenario: Opening a saved view
  Given I saved "Overdue" as a list with three columns, sorted by due date
  When I open it on another device
  Then I see the same view, columns and sorting

Scenario: Shared with the team
  Given I shared it with everybody in the company
  When a colleague opens it and changes the sorting
  Then the colleague sees the change, and my saved view stays as it was

Scenario: Filters saved earlier
  Then they open as before
```

## S-1758 Project templates bring more of the way of working

Status 24.12.2026: built.

User story: As a project lead, I want a project made from a template to bring its rules, workflow and board columns, so that I start working instead of setting up.

What exists: templates carry work packages, milestones, links, tasks, the kind of board and rules. None of the 13 that ship holds a rule or a workflow.

Rules that ship are switched off until a person switches them on.

```gherkin
Scenario: A template brings its way of working
  When I start a project from "Kanban"
  Then its tasks run on the workflow of the template
  And its board has the columns of the template, "Doing" with a limit
  And its rules stand under the rules of the project, switched off, in my language

Scenario: The company has chosen its own workflow
  Given an administrator put the type "Task" on a workflow of the company
  When I start a project from a template that ships
  Then tasks of that type stay on the workflow of the company

Scenario: A template made of my project
  Given my project has its own workflow, columns and rules
  When I save it as a template and start another project from it
  Then the new project has them too

Scenario: Something the template names is not here
  Given a file from another company names a workflow or a status we do not have
  Then the project starts without it
```

# 0.20 Rules and workflows

Basis: the code of 0.19 was read for each point on 24.12.2026. Order: S-1759, S-1760, S-1761, S-1762, S-1763, S-1764. If the release gets too big, S-1764 moves to 0.21.

## S-1759 Limits for the cost of AI per person and per use

Status 25.12.2026: built.

User story: As an administrator, I want to limit what AI costs in a month for each person and for each use, so that one person or one use does not spend the budget of all.

What exists: a limit of cost for the company, limits of calls per day for the company, a person and a use. All are checked in `AiGateway::reserve`.

```gherkin
Scenario: The limit of a person is reached
  Given the limit per person and month is 5.00
  And Amra has used 5.00 this month
  When Amra asks AI for a text
  Then nothing is sent to the provider
  And the message says that her own limit of the month is reached
  And Emir can still use AI

Scenario: The limit of a use is reached
  Given the use "Summary of a task" has a limit of 2.00 a month and has used 2.00
  When somebody asks for a summary
  Then it is refused with a message that names the use
  And the other uses go on

Scenario: No limit set
  Given the limit per person is empty
  Then only the limits of the company and of the use count

Scenario: A rule asks AI
  When a rule uses AI
  Then its cost counts for the company and the use, not for the limit of a person

Scenario: An earlier month is looked at
  When I choose November in the report
  Then the sum spent belongs to November
```

## S-1760 Conditions for rules on invoices, absences and time

Status 25.12.2026: built.

User story: As an administrator or a project lead, I want a rule on an invoice, an absence or a week of time to run only when a condition holds, so that people are told only what matters.

What exists: a condition can be written for rules about tasks only. A rule of a project about absences or time can be kept but never runs.

Conditions are a list of field, comparison and value; all must hold. Fields:

| Event                         | Fields                                                                          |
| ----------------------------- | ------------------------------------------------------------------------------- |
| Invoice issued, paid, overdue | amount with currency, open amount with currency, client, project                |
| Absence requested, approved   | days, project the person works in; the kind only for owners who may see reasons |
| Week handed in                | hours, project the time is for                                                  |

```gherkin
Scenario: Only large invoices
  Given a rule "tell the controller when an invoice is issued", only if the amount is at least 5,000.00 BAM
  When an invoice of 4,999.99 BAM is issued
  Then the rule does not run and the log says that the condition did not hold
  When an invoice of 5,000.00 BAM is issued
  Then the controller is told

Scenario: Another currency
  Given the condition names an amount in BAM
  When an invoice in EUR is issued
  Then the condition does not hold, since amounts of two currencies are not compared

Scenario: A rule of a project about time
  Given a rule of the project "Website" about weeks that are handed in
  When Amra hands in a week with time on "Website"
  Then the rule runs
  When Emir hands in a week without time on "Website"
  Then it does not run

Scenario: The kind of an absence stays private
  Given the owner of a rule may not see the reasons of absences
  Then the kind is not offered as a condition
  And a rule that has it, for example from a template, does not run

Scenario: Nothing leaves the company that did not before
  Given an outgoing webhook for issued invoices
  When an invoice is issued
  Then the message to the other system holds the same as before

Scenario: Something is missing
  Given the event does not say the value a condition asks for
  Then the condition does not hold
```

## S-1761 Rules set more fields of a task

Status 25.12.2026: built.

User story: As a project lead, I want a rule to set every field of a task I could set myself, so that a routine needs no hand.

What exists: priority, a due date in some days, labels; assignee and status have steps of their own.

New: start date in some days, estimate, points, work package and active sprint (for rules of a project), reporter, own fields; a date, estimate, sprint and own field can also be emptied.

```gherkin
Scenario: Several fields at once
  Given a rule "when a bug is created: estimate 2 h, sprint = the active one, own field Origin = Customer"
  When a bug is created
  Then the task has the three values and its history names the rule

Scenario: The field is not used in this project
  Given a rule of the company sets the own field "Origin"
  When it runs for a project without that field
  Then the other fields are set and the log says which one was left out

Scenario: The owner may not change it
  Given the owner of the rule may no longer edit tasks of the project
  Then the step fails with this reason and changes nothing
```

## S-1762 Conditions, checks and notices of a step in a workflow

Status 25.12.2026: built. Before the first step, the person who made the task counts as the one who took it.

User story: As an administrator, I want to say who may take a step, what a task must have for it and who is told, so that the way of working is kept without reminding people.

New for a step: who may (the reporter; people with a chosen role; not the one who did the step before, for four eyes), what must be there (description, start date, sprint, label, booked time, an own field), who is told (reporter, assignee, project lead, people with a role).

```gherkin
Scenario: Four eyes
  Given the step "Approve" may not be taken by the person who took the step before
  When Amra moved the task to "Review"
  Then Amra is not offered "Approve", and the API refuses it
  And Emir can take it

Scenario: Booked time is asked for
  Given the step "Done" asks for booked time
  When the task has none
  Then the task says what is missing, on its page and on the board

Scenario: Somebody is told
  Given the step "To review" tells the project lead
  When a task takes it
  Then the lead gets one notice, also when the lead watches the task
  And nobody is told who may not see the task

Scenario: Workflows kept before the update
  Then they work as before
```

## S-1763 Look at and restore an older version of a workflow

Status 25.12.2026: built.

User story: As an administrator, I want to open an older version of a workflow and bring it back, so that a change that did not work out is undone safely.

```gherkin
Scenario: Open and restore
  Given a workflow with version 1 and version 2
  When I open version 1
  Then I see its statuses and steps, not editable
  When I restore it
  Then it stands in the form as a proposal, nothing has changed yet
  When I publish it
  Then it is version 3, and versions 1 and 2 stay

Scenario: Tasks stand on a status that version 1 does not have
  Then I choose where they go before I can publish

Scenario: Names that ship
  When a version with names that ship is restored
  Then every person still reads them in their own language
```

## S-1764 Draw a workflow by hand

Status 25.12.2026: built.

User story: As an administrator, I want to move statuses in the drawing and draw a step from one to the other, so that I see the way of working while I change it.

The lists stay: they are the way with a keyboard and a screen reader. No new library.

```gherkin
Scenario: Move and connect
  When I drag a status in the drawing
  Then it stays there after publishing
  When I drag from the edge of "Doing" to "Review"
  Then a step stands in the list, where I give its name

Scenario: By keyboard
  Given a status in the drawing has the focus
  When I press an arrow key
  Then it moves

Scenario: On a tablet
  Then moving and connecting works with a finger, upright and sideways

Scenario: Workflows without positions
  Then they are laid out by themselves as before
```

# 0.21 Ready to be checked

Basis: the code of 0.20 and `docs/security/security-baseline.md` sections 10 and 13 were read on 25.12.2026. Order: S-1765, S-1766, S-1767, S-1768, S-1769, S-1770, S-1771. If the release gets too big, S-1770 and S-1771 move to 0.22.

## S-1765 The data of a person as a file

User story: As an administrator, I want to give a person everything Projektrack holds about them as one file, so that I can answer a request for access in minutes and not in days.

What exists: nothing. Each module holds its own part: account, roles, projects, time, absences, expenses, tasks, AI calls.

Each module says itself which data it holds about a person, by a contract; no module reads the tables of another.

```gherkin
Scenario: One file for one person
  Given Amra has booked time, asked for a vacation and written a comment
  When an administrator with the right for data protection exports her data
  Then a ZIP holds one readable JSON file for each area, with the days, texts and amounts about her
  And the audit log says who exported whose data and when, without the data

Scenario: Nothing about others
  Then the file names no other person, except where Amra wrote the name herself
  And it holds no password, key, recovery code or token

Scenario: Without the right, or of another company
  Then the export is refused, and a person of another company is not found

Scenario: A module is switched off
  Then its data is still in the file, since it is still stored
```

## S-1766 A person who left is made anonymous

User story: As an administrator, I want to remove who a former employee was, so that we keep only what the law asks us to keep.

What exists: a person can be deactivated, and deleted only while nothing is tied to them.

What stays, and why, is shown before: time, invoices, service reports and the audit log belong to the accounts of the company and stay, with "Former person" and a number in place of the name. Issued documents are never changed: a name printed on them stays there. Texts the software wrote with the name (what a rule did, a question for approval, who asked a client for a signature) get the new name.

Added after the finance and security reviews of 25.12.2026: the years a name is kept are a setting (10 by default, 0 switches it off), records of wages and expenses need a name for that long. The API has a scope of its own, `core:privacy`, for 30 days at most and never for apps.

```gherkin
Scenario: What happens is said first
  Given Amra is deactivated
  When an administrator opens "Make anonymous"
  Then the page lists what is deleted, what stays without a name and what stays as issued
  And it asks for the name of the person before it goes on

Scenario: Afterwards
  Then the name, e-mail address, sign-in, bank account, notes of absences and settings of Amra are gone
  And her hours still count in projects, reports and invoices
  And lists show "Former person 7"
  And nobody can sign in or be found under the old address

Scenario: Not while something is open
  Given Amra has handed in time that is not approved, or an expense that is not paid back
  Then it is refused, and the page says what is open

Scenario: What only the person could have finished
  Given Amra left with drafts of time or expenses that nobody else can hand in
  Then the page lists them, and it goes on with a reason

Scenario: The name still has to be kept
  Given the company keeps names for 10 years after somebody left, and Amra left last month
  Then the page says until when, and it goes on only with a reason
  And the audit log keeps the day and the reason, and a reason that holds the name is refused

Scenario: Not for somebody who still works here
  Given Emir is active
  Then it is not offered, and the API refuses it

Scenario: It cannot be taken back
  Then no page, API or audit entry leads from "Former person 7" to Amra
```

## S-1767 Every page is checked for accessibility

User story: As a person who works with a keyboard or a screen reader, I want every page to be checked with each change, so that nothing I need gets lost again.

What exists: single checks (size of what can be tapped, no sideways scrolling). The check uses what the browser of the tests brings along, without a new library: names of fields and buttons from its accessibility tree, and the colours it paints for the contrast.

```gherkin
Scenario: Something without a name
  Given a button on a page has a picture only and no name
  When the tests run
  Then they fail and say the page and the place

Scenario: Too little contrast
  Then a text below 4.5 to 1 (3 to 1 when large) fails, in light and in dark

Scenario: Structure
  Then each page has one main area, one first heading, no heading level left out and a language
```

## S-1768 Fast with 50,000 tasks

User story: As a team with years of tasks, I want lists and boards to open as fast as on the first day.

```gherkin
Scenario: Lists, board and search
  Given a company with 100,000 time entries and 50,000 tasks, 10,000 of them in one project
  Then the list, a filter, the search by words, the board, the calendar and the timeline answer within 300 ms (p95)
```

## S-1769 Where to report a security problem

User story: As somebody who found a security problem, I want to know where to report it, so that it is repaired before it is used.

```gherkin
Scenario: In the repository
  Then SECURITY.md says which versions are supported, where to report, what to say and when an answer comes

Scenario: On an installation, only when wanted
  Given the operator set an address for reports
  Then /.well-known/security.txt gives this address and until when it holds, and neither product nor version
  Given no address is set
  Then the address answers "not found", as any other
```

## S-1770 Tours for tasks, workflows and rules, and a card for each role

User story: As somebody new, I want to be led once through tasks, and to have the most important steps on one page, so that I need no training.

```gherkin
Scenario: Tour of the tasks
  When I open the help on the page of the tasks
  Then a tour leads me from a new task over the board to the timer
  And a step whose button I may not see is left out

Scenario: Quick reference card
  When I open the guide of my role on the documentation website
  Then a card of one page (A4) with the most important steps and keys can be printed
```

## S-1771 Search in the documentation

User story: As an administrator, I want to search the documentation website, so that I find a setting without knowing the page.

```gherkin
Scenario: Search without a server
  When I type "backup" on the documentation website
  Then I see the chapters that hold the word, with the page they stand on
  And nothing is sent anywhere

Scenario: Letters without their marks
  When I type "racun"
  Then chapters with "račun" are found

Scenario: Without JavaScript
  Then the website works as before, without the field
```

# Release 0.22: languages

Basis: `docs/decisions/ADR-0005-i18n-and-rtl.md` sections 3, 6 and 10 and the code of 0.21, read on 25.12.2026. Order: S-1772, S-1773.

## S-1772 Dates and digits as a person reads them

User story: As a person who reads Arabic or Persian, I want dates in my calendar and numbers in my digits, so that I do not have to convert them.

Decision: calendar and digits are part of the regional format a person already chooses (`fa-IR-u-ca-persian-nu-latn`), so there is no new field and no change of the database. The calendar is a choice of a person only: the format of the organization also writes e-mails and reminders about money, which stay Gregorian.

```gherkin
Scenario: Solar Hijri calendar
  Given I choose "Persian (Iran), Persian calendar" as my regional format
  Then 1 November 2026 is shown as ۱۴۰۵/۰۸/۱۰ on every page and in every message to me
  And what is stored stays the Gregorian date

Scenario: Hijri calendar with Western digits
  Given I choose "Arabic (Saudi Arabia), Hijri calendar, Western digits"
  Then 1 November 2026 is shown as 21/05/1448 with the sign of the calendar (هـ) and an amount as 1,234.50

Scenario: Gregorian unless chosen
  Given my regional format is "Persian (Iran)"
  Then the browser and the server both show the Gregorian date

Scenario: Months stay the months of the books
  Given I use another calendar
  Then a month of the timesheet, of an absence or of the bank is still named as the Gregorian month it is

Scenario: The organization
  When an administrator chooses the regional format of the organization
  Then digits can be chosen, but no other calendar
  And invoices, quotes and service reports do not change
```

Not included: fields for entering a date follow the calendar of the browser.

## S-1773 Four more languages as a preview

User story: As an administrator, I want to offer French, Spanish, Arabic and Persian before a native speaker has read them, so that people can start in their language and nobody takes a draft for a checked text.

Decision: the four languages are shipped, but not offered until the organization switches one on. A draft never writes a document to a customer.

```gherkin
Scenario: What there is
  When I open the languages of the organization
  Then French, Spanish, Arabic and Persian are listed as "Preview" with how much is translated in percent
  And none of them is offered to people yet

Scenario: Switch one on
  When I activate Arabic
  Then people can choose it in their profile, with the word "Preview" beside its name
  And the pages are written from right to left

Scenario: Something is not translated
  Given I use a preview language
  Then a text that is missing is shown in the language of the organization, never as a raw key

Scenario: Documents to customers
  Given Arabic is active as a preview
  Then it is not offered as the language of the documents of a customer
  And it cannot become the language of the organization

Scenario: Update from an earlier version
  Given an operator has set the languages of the installation (`I18N_LOCALES`)
  Then the languages people use before the update are the same after it
```

## S-1774 Try Business for 30 days

Status 25.12.2026: built and reviewed (PRD-LIC-10).

Persona: an administrator who runs the Community edition and wonders whether Business is worth it.

User story: As an administrator, I want to try all Business functions for 30 days, so that I can decide with my own data, without writing to anybody.

```gherkin
Scenario: Starting the trial
  Given an installation without a license that has Business modules
  When I choose "Try Business for 30 days" under Admin > License
  Then the Business functions work at once, and nothing is sent to anybody
  And the page says until which day

Scenario: Once per installation
  Given the trial has ended, or the installation had a license
  Then no trial is offered

Scenario: After the end
  Then the Business functions can be read and no longer changed, and no data is lost
  And a clock turned back does not prolong the trial
```

Decided: the installer offers it with `projektrack:install --trial`. A license that is installed counts instead of the trial.

Not in this story: a trial of the Enterprise edition, or a longer one.

## S-1775 Licenses are sold, renewed and bought online

Status 25.12.2026: built and reviewed (PRD-LIC-08, PRD-LIC-09, PRD-LIC-11). Selling online needs an account with a payment provider, final prices and terms, which only the owner can bring.

Persona: the licensor, and a customer who needs two more users today.

User story: As the licensor, I want added users, the next term and purchases to need as little of my work as possible, so that a customer never waits for me; as a customer, I want to order without a phone call.

```gherkin
Scenario: More users in the middle of a term
  Given a paid license of 10 users with 182 of 365 days left
  When two users are added
  Then an invoice draft asks for the days that are left, and the users count once it is paid

Scenario: The next term
  Given a license that renews
  Then the licensor is told 60, 30 and 7 days before the end
  And the invoice draft for the next term is made at the agreed price, and a person issues it

Scenario: Bought online
  Given the licensor has set up a payment provider and a plan with its product
  When a customer pays
  Then the license is signed and mailed once, however often the provider repeats its message
  And a payment of another amount, a refund or a second license waits for a person

Scenario: Nothing set up
  Then the page for buying does not exist
```

Decided: the payment provider sells in its own name and writes the invoice with the tax (merchant of record), behind an adapter. The licensor's own invoices stay the way for everybody who buys directly. The key that signs is on the instance only when the operator puts it there.

Not in this story: online activation with a code and the license portal (C-11), partners.

## S-1776 A company signs up by itself

Status 25.12.2026: built.

Persona: the owner of a company with three people who wants to begin today.

User story: As somebody who has heard of the program, I want to open a workspace for my company myself, so that I can start within minutes, without installing anything or talking to anybody.

```gherkin
Scenario: Signing up
  Given an instance whose operator has switched sign-up on
  When I enter the name of my company, my name, my e-mail address, my country and my language
  Then I get a mail with a link, and nothing has been created yet
  When I open the link and confirm
  Then my workspace exists at an address of its own that tells nothing about my company
  And I set my password, and the setup guide opens
  And a mail tells me the address, so I find it again

Scenario: Nobody learns who is a customer
  When I sign up with an address that is already used here
  Then the page says the same as always

Scenario: Sign-up is off
  Given the operator has not switched it on
  Then the page answers 404, like an address that does not exist

Scenario: The free plan ends at three people
  Given a workspace opened by sign-up with three active people
  When I invite a fourth
  Then the page says how many people the plan holds, and nobody is invited

Scenario: Robots
  When a form is filled in by a program, or one address asks again and again
  Then no mail is sent, and nobody outside is asked who it was
```

Decided: off by default, set by the operator with the address below which workspaces are opened. A request that nobody confirms is deleted after 24 hours. No captcha of another company, no tracking, no index. Country decides currency, time zone and the first tax settings, and all of them can be changed in the setup guide. The number of people is kept on the workspace, so the operator can raise it with one command.

Not in this story: paying for a workspace, moving one between regions, choosing a readable address (S-1777 covers an own one), several instances in different regions.

Needs the owner: the domain and its wildcard certificate, the server, terms and the data processing agreement that a person accepts when signing up. Until the texts exist, sign-up asks for the consent only when the operator has entered their addresses, and says in the system check that they are missing.

## S-1777 An own address for the workspace

Status 25.12.2026: built (NFR-WL-02). The certificate itself needs the web server of the operator: the bundled one asks the application (`CERTIFICATE_KEY`), on plain hosting it comes from the panel of the provider.

Persona: an administrator who wants the program at `projects.my-company.example`.

User story: As an administrator, I want to use an address of my own domain, so that my people and my customers see our name.

```gherkin
Scenario: Proving that the domain is ours
  Given I have entered "projects.my-company.example" under Admin > Address
  Then the page shows the two entries I must make at my domain provider, each to copy
  And the address does not open the workspace yet

Scenario: Verified
  Given the entries are made
  When I choose "Check now"
  Then the address opens my workspace, and I can make it the main one
  And links in mails use the main address

Scenario: An address of somebody else
  Given another workspace has entered the same address and has not proved it
  Then I can still prove it, and it is mine
  And one that is proved cannot be entered again by anybody

Scenario: Removing
  When I remove an address that is not the main one
  Then it answers like an unknown one at once
  And the main address, and the one I am using now, cannot be removed

Scenario: Certificates
  Given the web server asks whether it may get a certificate for an address
  Then the answer is yes only for a proved address of an active workspace
```

Decided: the proof is a TXT entry with a random value, because it says nothing about who asks. Only the operator's web server can ask for certificates. On plain hosting the certificate comes from the panel of the provider, and the page says so.

Not in this story: mail in the name of the own domain (SPF, DKIM), an own address for single shared links.

## S-1778 The Community edition as a repository of its own

Status 25.12.2026: built (C-02): `deploy/release/community-source.sh`. The public repository, the text of the agreement for contributors and publishing are the owner's.

Persona: a developer who wants to read, run and improve the Community edition.

User story: As a developer, I want the source of the Community edition with nothing missing, so that I can build it, run its tests and propose changes.

```gherkin
Scenario: The source stands on its own
  Given the source made for the Community repository
  Then it holds nothing of the commercial editions, no plan of the company and no address of a server
  And it installs, builds and passes its own tests

Scenario: Nothing slips out
  When a file of the commercial editions, or a text that names one of its classes, is in it
  Then no source is made

Scenario: Every release
  When a release is approved
  Then the source of the same version can be made with one command
```

Decided: the source is made from a tag as one commit per release, without the history before 1.0. The history holds commercial code and stays private. Contributions need an agreement (CLA) whose text the owner decides; until then the file for contributors says that changes cannot be taken yet.

Not in this story: creating the public repository, and publishing. Both are done by the owner.
