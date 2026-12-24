# E07: The way to 1.0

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
| 1.0 RC  | Sale and operation  | Checkout and trial (built on the branch `license-sale`, to be brought up to date), self-signup, own domains, Community edition as a repository of its own, repairs of the penetration test                                             |

Each release is planned in detail, with user stories, when its turn comes.

## Needs the owner or somebody outside

- External penetration test: provider and date. The PRD asks for it before 1.0.
- Usability test with five people. BL-095 moved it to 1.1, the PRD asks for a SUS of 85 before 1.0.
- Native speakers for French, Spanish, Arabic and Persian.
- Payment provider for the checkout, final prices, terms (license, contributors, SaaS).
- Hosting, wildcard domain and certificate for self-signup; domain of the documentation website.
- Accountant: `docs/decisions/open-tax-questions.md`.
- Whether approvals of quotes, invoices and absences move to the workflow engine before 1.0. Today each has an approval of its own that works. Proposal: after 1.0, since it changes working code without a gain a user sees.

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
