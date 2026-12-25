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
