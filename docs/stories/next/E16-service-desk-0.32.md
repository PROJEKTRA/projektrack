# E16 Service desk (0.32)

Customers write requests in a portal or by mail, staff answer them from queues, and a clock says what is due. Edition Business, new module `servicedesk` in `ee/modules/ServiceDesk`.
Not here: satisfaction, reports on targets, hours of a contract used up, approvals in several steps, giving out and escalating requests, joining duplicates, sorting by AI, deputies. They are S-1906 to S-1916 in 0.33.

43 stories: 26 Must, 13 Should, 4 Could. Sizes at their upper limit: Must 39 days, Should 18, Could 4, together 61. That is more than one release, see "The cut".

| Story  | What a person can do                                                  | Source                       | Priority | Size | Edition  | Security | Finance | Builds on              |
| ------ | --------------------------------------------------------------------- | ---------------------------- | -------- | ---- | -------- | -------- | ------- | ---------------------- |
| S-1893 | Give a contact of a customer an account of the portal                 | PRD-SD-01, PRD-ONB-06        | Must     | M    | Business | yes      | -       | S-1970, S-1990         |
| S-1894 | Set up kinds of requests with forms of their own                      | PRD-SD-01                    | Must     | M    | Business | yes      | -       | S-1896                 |
| S-1895 | See and answer the own requests in the portal                         | PRD-SD-01                    | Must     | M    | Business | yes      | -       | S-1893, S-1894, S-1896 |
| S-1896 | Work on a request as a task, with internal notes and public replies   | PRD-SD-04                    | Must     | M    | Business | yes      | -       | S-1994                 |
| S-1897 | Work through requests in queues                                       | PRD-SD-04, BL-091            | Must     | M    | Business | yes      | -       | S-1896                 |
| S-1898 | Answer with prepared replies and macros                               | PRD-SD-04                    | Should   | M    | Business | -        | -       | S-1896                 |
| S-1899 | Set hours of service, and targets by priority and contract            | PRD-SD-03                    | Must     | M    | Business | -        | yes     | S-1896                 |
| S-1900 | See the clock of a target: pause, warning, breach                     | PRD-SD-03                    | Must     | M    | Business | -        | yes     | S-1899                 |
| S-1901 | Write a request by mail                                               | PRD-SD-02                    | Must     | M    | Business | yes      | -       | S-1976                 |
| S-1902 | Send replies by mail without loops                                    | PRD-SD-02                    | Must     | M    | Business | yes      | -       | S-1901                 |
| S-1903 | Handle incident, service request, problem, change and major incident  | PRD-SD-08, PRD-WF-03         | Should   | M    | Business | -        | -       | S-1894                 |
| S-1904 | Offer each customer a catalog of services                             | PRD-SD-08                    | Should   | S    | Business | yes      | -       | S-1894, S-1895         |
| S-1905 | Book time on a request, into the report and the invoice               | PRD-SD-08, PRD-TASK-08       | Must     | S    | Business | -        | yes     | S-1994                 |
| S-1970 | Reach only the portal with an account of the portal                   | split of S-1893 (PRD-SD-01)  | Must     | M    | Business | yes      | -       | -                      |
| S-1971 | Say who of the customer sees all requests, and who only the own       | split of S-1895 (PRD-SD-01)  | Must     | S    | Business | yes      | -       | S-1895                 |
| S-1972 | Enter a request for a customer after a phone call                     | proposal                     | Should   | S    | Business | -        | -       | S-1896                 |
| S-1973 | Send and receive files in a request                                   | split of S-1895 (PRD-SD-01)  | Must     | M    | Business | yes      | -       | S-1895                 |
| S-1974 | Be told of an answer, and stop these notices                          | PRD-CORE-07                  | Must     | S    | Business | yes      | -       | S-1895                 |
| S-1975 | Read the portal in the own language and with the brand of the company | PRD-SD-01, NFR-WL-01         | Must     | S    | Business | -        | -       | S-1970                 |
| S-1976 | Set up and test a mailbox for requests                                | split of S-1901 (PRD-SD-02)  | Must     | M    | Business | yes      | -       | S-1994                 |
| S-1977 | Decide on mails of unknown senders, keep spam out                     | split of S-1901 (PRD-SD-02)  | Must     | M    | Business | yes      | -       | S-1901                 |
| S-1978 | Hand over mails through a webhook                                     | PRD-SD-02                    | Should   | S    | Business | yes      | -       | S-1901, S-1977         |
| S-1979 | Find requests and keep views of them                                  | PRD-CORE-08, PRD-TASK-06     | Should   | S    | Business | yes      | -       | S-1897                 |
| S-1980 | See requests on a board                                               | BL-091                       | Should   | S    | Business | -        | -       | S-1897                 |
| S-1981 | Close and reopen the account of a contact                             | split of S-1893, BL-033      | Must     | S    | Business | yes      | -       | S-1893                 |
| S-1982 | Hand out the data of a contact and erase it                           | NFR-SEC-08                   | Must     | S    | Business | yes      | -       | S-1895, S-1901         |
| S-1983 | Sign service reports in the portal                                    | PRD chapter 3 (portal user)  | Should   | S    | Business | yes      | -       | S-1970, S-1971         |
| S-1984 | Read and accept quotes in the portal                                  | proposal                     | Could    | S    | Business | yes      | yes     | S-1983                 |
| S-1985 | Read invoices in the portal                                           | PRD chapter 3 (portal user)  | Should   | M    | Business | yes      | yes     | S-1970, S-1971         |
| S-1986 | Ask for work inside the company with a form                           | BL-050                       | Should   | M    | Business | yes      | -       | S-1894                 |
| S-1987 | Make a project from a request                                         | BL-051                       | Could    | S    | Business | -        | -       | S-1986                 |
| S-1988 | Start a service desk with steps, a sample and help                    | PRD-ONB-02, -03, PRD-HELP-03 | Should   | S    | Business | -        | -       | S-1894, S-1976         |
| S-1989 | Weigh the risk of a change and have it approved                       | PRD-SD-08                    | Should   | M    | Business | yes      | -       | S-1903                 |
| S-1990 | Give rights for the service desk, with free accounts for customers    | PRD-CORE-04                  | Must     | S    | Business | yes      | -       | -                      |
| S-1991 | Reach requests through the API                                        | PRD-CORE-12                  | Must     | S    | Business | yes      | -       | S-1895, S-1896         |
| S-1992 | Keep portal and mailbox working when somebody floods them             | split of S-1893, S-1901      | Must     | S    | Business | yes      | -       | S-1895, S-1901         |
| S-1993 | See who did what with a request                                       | PRD-CORE-09                  | Must     | S    | Business | yes      | -       | S-1896                 |
| S-1994 | Say in which project the requests of a customer land                  | split of S-1896 (PRD-SD-04)  | Must     | S    | Business | -        | yes     | S-1990                 |
| S-1995 | Ask a question only when it matters                                   | BL-050                       | Could    | S    | Business | -        | -       | S-1894                 |
| S-1996 | Say as a customer that a request is solved, or not solved             | proposal                     | Should   | S    | Business | -        | -       | S-1895, S-1900         |
| S-1997 | Keep colleagues in copy on a request                                  | proposal                     | Could    | S    | Business | yes      | -       | S-1971, S-1974         |
| S-1998 | Keep reading when the license ends or the module is off               | PRD-LIC-07                   | Must     | S    | Business | -        | -       | S-1895, S-1901         |
| S-1999 | Answer a request by mail                                              | split of S-1901 (PRD-SD-02)  | Must     | S    | Business | yes      | -       | S-1901, S-1902         |

## Before the code

1. **Decision record** `docs/decisions/ADR-0012-a-request-is-a-task.md`. Proposed: a request is a task of the module Work, with a record of its own for everything the customer sees. It also settles the two points where `docs/architecture/data-model.md`, section 16, differs from this file: a desk there hangs on one project, and there is no table for public messages.
2. **Threat model** `docs/security/threat-models/service-desk.md`, from `TEMPLATE.md`, plus an update of `sign-in.md`, `work.md` and `einvoice-inbound.md`. It must answer:
    - What can a session of the portal reach? Every page and every endpoint, not only those of the menu.
    - What can a person do with an invitation link that was passed on, and does sign-in tell whether an account exists?
    - The sender of a mail is no proof. What can a forged mail do? Answer to reach: with the address of a known contact it can open a request marked "by mail", and the receipt goes to the real contact. With the key as well it can add a text and so end "Waiting for you". Nothing else. It never reads, approves, closes or changes who is in copy.
    - The key in a mail that finds the request cannot be guessed and belongs to one request.
    - An automatic answer to an unknown sender would send mails to strangers. So there is none.
    - The text of a mail is taken as plain text. HTML is never shown, pictures from outside are never loaded.
    - Files: type read from the bytes, scan, limits, download only by a signed address.
    - Connections: IMAP only to public addresses, the password encrypted, a webhook only with a signature.
    - What goes out: no internal note, no name of another customer and no address of another recipient, also not in quoted text.
3. **Order of BL-238** (Docker and CI): done in 0.31, before people from outside get an account.

## What follows from a request being a task

- **What comes for free**: workflow, assignee, labels, own fields, links, board, search with a query, bulk edit, booking of time. `Issues`, `Boards`, `PqlSearch`, `Bulk` and `IssueTimes` do it today.
- **Work gets a contract.** Service desk creates, moves, reads and links a task through `Modules\Work\Contracts`, never through `Issue` or its table. The contract also says which projects a person sees, gives status, assignee and priority for many tasks at once (queues, board, search), and takes the text for a time entry (S-1905). Work tells of changes with the event `Happened`, as today.
- **Public and internal are two places, not one flag.** Comments, files, history, title and text of the task are internal. Messages between customer and staff live in a table of the service desk, with their own files. The portal reads only this table. So a forgotten filter cannot show an internal note.
- **A task needs a project.** Each customer gets a project for the requests, with a work package for the time (S-1994). Without one a request waits under "To be placed" and is not lost.
- **A request without a task has no project to protect it.** So "To be placed" is seen and handled only with `servicedesk.agent`, and queues start from the records of the service desk, not from the tasks.
- **Who may see the project sees its requests.** `work.view` in the project is enough to read the task. Public messages need `servicedesk.view_queues` as well. A project for requests should not be shared with people who must not read them.
- **A task needs a person as its author.** `reporter_id` and the author of a comment are accounts of the company. A mail comes from somebody without one. So the requester is kept in the record of the request, and the task is written by one technical account of the type `Service`, which cannot sign in and is not billed.
- **The title of a task goes into the text of a time entry** (`IssueTimes`), and from there into report and invoice. So staff can change the title of the task, and the customer keeps seeing the own subject.
- **Deleting**: tasks are removed for good 90 days after deletion. A request with public messages is therefore closed, not deleted; only spam is deleted.
- **The number of the customer is R-1042**, not the key of the task such as SUP-87. The key would tell the name of an internal project.

## What a portal account never sees

- **Requests, contacts, files and names of other customers**: every query of the portal starts from the customer of the account.
- **Requests of colleagues, unless allowed**: S-1971.
- **Internal notes, files, history, labels, links, estimate and assignee of the task**: the portal never reads them.
- **Prices, costs, rates, budgets, booked time, hours left of a contract**: not sent at all. Hours left stay inside the company (ADR-0010). Reports, quotes and invoices show only what was sent to the customer.
- **Names of staff**: a setting, name of the team (at the start), first name, or full name.
- **Status names of the company**: each status has a public name, Received, In work, Waiting for you or Solved.
- **Targets and misses**: the portal shows no clock in 0.32.
- **Dashboard, search of the program, help for staff, version, texts of other modules**: S-1970.
- **Whether an address has an account**: same answer on sign-in and reset.

## Rights

`docs/architecture/modules.md` names `servicedesk.view_queues`, `servicedesk.agent`, `servicedesk.reply_public`, `servicedesk.request_types.manage`, `servicedesk.sla.manage`, `servicedesk.portal.manage` and `servicedesk.reports.view` (0.33). None of them is in the code yet. Three are added here:

- `servicedesk.portal.use`: the only right a portal account can hold.
- `servicedesk.portal.invite`: invite and close accounts of contacts. The document calls it `crm.portal.invite`, but Community would then show a right that does nothing.
- `servicedesk.mailboxes.manage`: set up mailboxes, behind a fresh password like `einvoice_inbound.mailbox.manage`.

The module needs `core`, `crm`, `projects`, `work` and `workflow`. `timesheets`, `absences`, `automation_pro`, `signoff`, `quotes`, `invoices` and `service_reports` are optional: without one of them only its own part is missing. `modules.md` calls `automation_pro` needed; only S-1986 and S-1989 use it, and both have a way without it.

## Holds for every story

```gherkin
Scenario: Only who may
  Given Emir has none of the rights of the service desk
  When he opens a page or an endpoint of it
  Then the answer is 403 and nothing is changed

Scenario: Another company
  Given a request belongs to another company of the installation
  When Amra opens its address
  Then the answer is 404, as if it did not exist

Scenario: The same through the API
  Given a page offers an action
  Then the same action has an endpoint in the OpenAPI description with the same right and the same checks

Scenario: Languages and screens
  Given a new page at 768 and at 1024 px
  Then it works by keyboard, from right to left, and in Bosnian and English
```

## Order of building

1. Papers: ADR-0012 and the threat model.
2. Ground: S-1990, S-1970, S-1994, S-1896, S-1993.
3. Portal: S-1893, S-1894, S-1895, S-1971, S-1973, S-1975, S-1974, S-1981.
4. Work of the staff: S-1897, S-1972, S-1905, S-1979.
5. Clock: S-1899, S-1900, S-1996.
6. Mail: S-1976, S-1901, S-1977, S-1902, S-1999.
7. Before the first customer: S-1992, S-1991, S-1982, S-1998, S-1988.
8. After that, each on its own: S-1903, S-1989, S-1983, S-1985, S-1978, S-1980, S-1898, S-1904, S-1986, and the Could stories.

Steps 1 to 3 already give a usable portal. Mail comes after it, because it can use what the portal has.

## The cut

0.32 is steps 1 to 7: 26 Must and S-1972, S-1979, S-1988 and S-1996, together 43 days. The other 13 go out in this order when time is short:

1. S-1984, S-1987, S-1995, S-1997 (Could)
2. S-1904, then S-1898 (as in the plan)
3. S-1986, S-1978, S-1980
4. S-1989, then S-1903 (a request without a named process works)
5. S-1983, S-1985 (today a report is signed by a link, and an invoice goes out by mail)

Never cut: S-1970, S-1971, S-1977, S-1982, S-1992. They keep people from outside away from what is not theirs.

## S-1893 Give a contact of a customer an account of the portal

Persona: project lead, customer contact

User story: As a project lead, I want to invite a contact of my customer to the portal, so that they write and follow their requests without calling me.

What exists: contacts with name and address (`Contact` in Crm); `UserType::Portal` and the role `customer` in `RoleTemplates`; invitation links of 7 days (`InvitationLink`); allowed domains for sharing (`ExternalSharing::ensure`). `People::invite` cannot do it: `roles()` leaves out portal roles, and `inviteAgain`, `change` and `describe` refuse portal accounts. The column `contacts.portal_user_id` stands in the data model, but not in the database.

New: a table that ties an account to one or more contacts; "Invite to the portal" on the contact; state of the invitation on the contact (not invited, invited, active, closed); mail in the language of the contact; page to set a password.

```gherkin
Scenario: Invite a contact
  Given Lena is a contact of Demo d.o.o. with the address lena@example.com
  When Amra chooses "Invite to the portal"
  Then Lena gets a mail in the language of her company with a link that works for 7 days
  And the contact shows "Invited" with the day

Scenario: The first sign-in
  Given Lena opens the link on the second day and sets a password
  Then she is in the portal of Demo d.o.o.
  And the contact shows "Active" and the audit log names Amra as the one who invited

Scenario: The link is too old
  Given Lena opens the link on the ninth day
  Then she reads that it has ended and whom to ask, and no name or customer is shown
  And Amra can send a new link, and the old one stays closed

Scenario: The address belongs to a member of staff
  Given selma@example.com is an account of an employee
  When Amra invites a contact with this address
  Then she reads that the address is in use inside the company, and no mail goes out

Scenario: A domain that is not allowed
  Given the company allows sharing only with example.com
  When Amra invites a contact with an address at example.org
  Then the invitation is refused with the reason

Scenario: A second customer
  Given Lena has an account for Demo d.o.o. and is now a contact of Muster GmbH too
  When Amra invites this contact
  Then no second account is made, and Muster GmbH appears in her portal after she confirms by the link

Scenario: Who may not invite
  Given Emir may see customers but has no right servicedesk.portal.invite
  Then he sees the state on the contact but no button, and the endpoint answers 403
```

Priority: Must. Size: M. Edition: Business. Reviews: security. Source: PRD-SD-01, PRD-ONB-06.

## S-1894 Set up kinds of requests with forms of their own

Persona: administrator, service agent

User story: As an administrator, I want kinds of requests such as "Fault" or "New workplace" with their own questions, so that the first message already says what we need to know.

What exists: own fields of a task with types and required fields (`Fields` in Work: text, number, date, select, multi-select, person); types of tasks with a workflow for each (`IssueTypes`). No form for people outside.

New: a kind of request with name, short text, icon, type of task, project if it differs, priority to start with, and up to 20 questions (short text, long text, number, date, choice, several choices, file). Name, text and questions in each language of the company. A question can fill an own field of the task. Preview as the customer sees it. Answers are kept with the question as it was worded then.

```gherkin
Scenario: A kind with questions
  Given Amra adds the kind "Fault" with "Which device?" (needed) and "Since when?" (date)
  When Lena opens "New request" in the portal
  Then she sees "Fault" and both questions

Scenario: A needed answer is missing
  Given Lena leaves "Which device?" empty and sends the form
  Then the form stays with all other answers, and the question says that it needs an answer

Scenario: The form changes later
  Given request R-1042 was sent with the question "Which device?"
  When Amra changes the question to "Which device and where?"
  Then R-1042 still shows the old question with its answer

Scenario: A language is missing
  Given the kind has a name in Bosnian only
  When Lena uses the portal in German
  Then she reads the Bosnian name, and Amra sees in the settings that German is missing

Scenario: A kind is no longer offered
  Given 12 requests of the kind "Fault" exist
  When Amra switches the kind off
  Then the portal no longer offers it, and the 12 requests stay as they are

Scenario: The first kind
  Given a new service desk without kinds
  Then the portal offers "General request" with subject and text, so nobody stands before an empty page

Scenario: Who may not
  Given Selma answers requests but has no right servicedesk.request_types.manage
  Then the settings of the kinds are closed for her with 403
```

Priority: Must. Size: M. Edition: Business. Reviews: security. Source: PRD-SD-01.

## S-1895 See and answer the own requests in the portal

Persona: customer contact

User story: As a contact of a customer, I want to write a request, see where it stands and answer, so that I do not have to ask by phone.

What exists: nothing in the portal. The status and the dates of the task come from Work.

New: three pages for the portal. "My requests" with open ones first, "New request", and the request with subject, public status, messages and an answer field. The number R-1042 counts in each company. A message cannot be changed after it was sent; the page says so.

```gherkin
Scenario: Write a request
  Given Lena opens the portal
  When she chooses "Fault", fills in the form and sends it
  Then she reads the number R-1042 and the status "Received"
  And staff see it in the queue within one minute

Scenario: Answer a question
  Given R-1042 stands at "Waiting for you" with a question of the team
  When Lena answers "It is the printer in room 2"
  Then the answer stands under the question with day and time in her time zone
  And the status is "In work"

Scenario: Only what is meant for her
  Given the task of R-1042 has 3 internal notes, an estimate of 120 minutes and Selma as assignee
  When Lena opens R-1042 or reads the answer of the endpoint
  Then none of the notes, no estimate and no name of Selma is in it

Scenario: A request of another customer
  Given R-1050 belongs to Muster GmbH
  When Lena opens its address
  Then the answer is 404, the same as for a number that does not exist

Scenario: The first visit
  Given Lena has no requests yet
  Then the page says so in one sentence and offers "New request"

Scenario: Sent twice
  Given the connection is slow and Lena presses "Send" twice
  Then one request exists, not two
```

Priority: Must. Size: M. Edition: Business. Reviews: security. Source: PRD-SD-01.

## S-1896 Work on a request as a task, with internal notes and public replies

Persona: service agent

User story: As a service agent, I want to work on a request like on any task and answer the customer from the same page, so that I do not write everything twice.

What exists: tasks with workflow, assignee, comments, files, history and booking of time (`Issues`, `IssueComment`, `IssueFile`, `IssueEvent`, `IssueTimes`). `Issues::create`, `move` and `comment` want a person of the company as actor. All comments are for staff.

New: contract of Work to create, move and read a task; the record of the request; the technical account; on the page of the task a part "Customer" with requester, answers of the form, messages and two clearly different fields, "Reply to customer" and "Internal note". Internal is chosen at the start. The public name of each status is set in the service desk.

```gherkin
Scenario: Reply to the customer
  Given Selma opens request R-1042 of Demo d.o.o.
  When she writes "We will be there at 10:00" under "Reply to customer" and sends it
  Then Lena sees it in the portal, and the task shows it as public with the name of Selma for staff

Scenario: An internal note
  When Selma writes "Third fault this month, check the contract" without choosing anything
  Then it is an internal note, and it is in no page, mail, file or endpoint for Lena

Scenario: A public reply cannot be taken back
  Given Selma has sent a public reply
  Then she can neither change nor delete it, and the page said so before sending
  And she can send a correction as a new reply

Scenario: Something that must not stand there
  Given a message in R-1042 holds a password
  When Amra, who has servicedesk.portal.manage, removes its text
  Then both sides read "Text removed" with the time, and the audit log keeps who did it, not the text

Scenario: Subject and title are two things
  When Selma renames the task to "Printer room 2, change drum"
  Then Lena still reads her own subject "Printer does not print"

Scenario: May read, but not reply
  Given Emir has servicedesk.view_queues but not servicedesk.reply_public
  Then he can write an internal note, the field for the customer is missing, and the endpoint answers 403

Scenario: Sees the project, but not the service desk
  Given Mia sees the project of the requests but has no right of the service desk
  Then she sees the task without the part "Customer"

Scenario: Somebody answered at the same time
  Given Emir sends a public reply while Selma is writing hers
  When Selma sends
  Then she is shown the reply of Emir first and confirms or changes hers
```

Priority: Must. Size: M. Edition: Business. Reviews: security. Source: PRD-SD-04.

## S-1897 Work through requests in queues

Persona: service agent, team lead

User story: As a service agent, I want lists such as "New", "Mine" and "Waiting for the customer", so that I always know what comes next.

What exists: lists of tasks with filters and columns (`WorkFilter`, `PqlSearch`), bulk edit (`Bulk`), rights for each project (`Access::visible`).

New: a page "Requests" over all projects with requests. Four queues are there from the start: To be placed, New, Mine, Waiting for the customer. The company adds queues with a filter on customer, kind, priority, status, project and assignee, and sets the order inside a queue. A number says how many are in it. "Take it" makes me the assignee.

```gherkin
Scenario: Take the next one
  Given the queue "New" holds 5 requests, the oldest first
  When Selma chooses "Take it" on the first
  Then she is the assignee, it stands in "Mine", and "New" shows 4

Scenario: Two take the same
  Given Selma and Emir choose "Take it" on the same request in the same second
  Then one gets it, and the other reads who has it

Scenario: An own queue
  Given Amra adds the queue "Demo, urgent" with customer Demo d.o.o. and priority high or highest
  Then it holds exactly these open requests, and a request of another customer never appears

Scenario: Only the projects I see
  Given 5 requests are new and 2 of them are in a project that Emir does not see
  Then Emir reads the number 3 and finds 3 requests

Scenario: The first day
  Given there is no request yet
  Then the page says so and leads to the settings of the portal and the mailbox for those who may set them

Scenario: Who may not
  Given Mia has no right servicedesk.view_queues
  Then the page is not in her menu, and its address answers 403
```

Giving out by rules (in turn, least busy, by skill) is S-1910.

Priority: Must. Size: M. Edition: Business. Reviews: security. Source: PRD-SD-04, BL-091.

## S-1898 Answer with prepared replies and macros

Persona: service agent

User story: As a service agent, I want ready texts and small bundles of steps, so that a question that comes every day takes ten seconds.

What exists: saved texts for documents (`SavedTexts` in Invoices), made for invoices, not for requests; steps of rules in the automation engine.

New: prepared replies for all or only for me, in each language, with placeholders for the name of the contact, the number, the subject and the company. A macro is a prepared reply plus up to 5 of: status, priority, assignee, label, internal note. The text lands in the field, a person sends it.

```gherkin
Scenario: Put in a reply
  Given the reply "Ask for a picture" exists in Bosnian and German, and Lena uses German
  When Selma chooses it in R-1042
  Then the German text stands in the field with "Lena" and "R-1042" filled in, and nothing is sent yet

Scenario: A macro
  Given the macro "Waiting for a picture" holds this reply and the status "Waiting for the customer"
  When Selma chooses it and sends
  Then the reply is public, the status changes, and the history shows both in the name of Selma

Scenario: A step is not allowed
  Given the workflow does not allow this status from here
  When Selma sends the macro
  Then nothing of it happens, and she reads which step was refused

Scenario: A placeholder without a value
  Given the request came by mail without a name
  Then the greeting is written without a name, and no placeholder is left in the text

Scenario: The first one
  Given no prepared reply exists
  Then the list says so and offers to keep the text just written as one

Scenario: Who may not
  Given Selma has no right servicedesk.request_types.manage
  Then she can make replies for herself, but not change those for all
```

Priority: Should. Size: M. Edition: Business. Reviews: none. Source: PRD-SD-04.

## S-1899 Set hours of service, and targets by priority and contract

Persona: administrator, project lead

User story: As a project lead, I want to write down within what time we answer and solve, by priority and contract, so that the program counts the way the contract says.

What exists: public holidays by region (`PublicHolidays::isHoliday`, `WorkCalendar::daysOff`) and company days (`CompanyDay`) in Absences; contracts with type and dates (`Contract` in Projects). `isHoliday` leaves out company days and says "no" for every day when Absences is off. A contract has no level of service. `Clock` in AutomationPro only knows Monday to Friday.

New: hours of service (several spans a day, time zone, region of holidays, with or without company days, own days off); a set of targets with first reply and solution in minutes for each priority; the set belongs to a contract, else to a customer, else to all. The most exact one counts, and the request keeps which one it was.

```gherkin
Scenario: The hours are counted
  Given service from Monday to Friday, 08:00 to 16:00 in Sarajevo, and a first reply within 60 minutes for "high"
  When a request with priority high arrives on Friday, 8 January 2027, at 15:30
  Then the first reply is due on Monday, 11 January 2027, at 08:30

Scenario: A public holiday
  Given 1 March 2027 is a holiday in the region of the service
  When the same request arrives on Friday, 26 February 2027, at 15:30
  Then the first reply is due on Tuesday, 2 March 2027, at 08:30

Scenario: The clock is put forward in the night
  Given service around the clock and a solution within 480 minutes
  When a request arrives on Saturday, 27 March 2027, at 22:00 in Sarajevo
  Then it is due on Sunday at 07:00, because 480 minutes have passed by then

Scenario: The contract wins
  Given 240 minutes for all, and 60 minutes in the contract V-2027-01 of Demo d.o.o.
  When a request of Demo d.o.o. lands on this contract
  Then 60 minutes count, and the request says "from contract V-2027-01"

Scenario: The contract has ended
  Given V-2027-01 ended on 31 January 2027
  When a request arrives on 1 February 2027
  Then the target of the customer or that for all counts

Scenario: A target is changed later
  Given R-1042 is open with 60 minutes
  When Amra changes the target to 30 minutes
  Then R-1042 keeps 60 minutes, and new requests get 30

Scenario: Nothing is set
  Given there are no targets
  Then requests work without a clock, and nothing is shown as late

Scenario: Who may not
  Given Selma has no right servicedesk.sla.manage
  Then she reads the target on the request, but cannot change the sets
```

Without the module Absences the holidays are entered by hand as own days off, and the settings say so.

Priority: Must. Size: M. Edition: Business. Reviews: finance (time logic). Source: PRD-SD-03.

## S-1900 See the clock of a target: pause, warning, breach

Persona: service agent, team lead

User story: As a service agent, I want to see how much time is left, and that waiting for the customer does not count, so that I start with the right request.

What exists: ADR-0007, point 13: a timer keeps its start, the minutes used and the time it is due; the scheduler looks each minute for what is due. Not built. No status says "waiting for the customer".

New: two timers for each request; a status can be marked as "pauses the clock"; time left in queue and request; warning at a share of the time (75 percent at the start); events "warning reached" and "target missed", once each, for the rules of S-1911. The first public reply of a person ends the first timer; an automatic receipt does not.

```gherkin
Scenario: The first reply
  Given R-1042 arrived on Friday at 15:30 and is due on Monday at 08:30
  When Selma sends a public reply on Monday at 08:20
  Then the first reply is met with 50 minutes used, and an internal note before it did not count

Scenario: Waiting for the customer
  Given 480 minutes for the solution, and 150 of them are used on Monday, 11 January 2027, at 10:00
  When Selma sets "Waiting for the customer" and Lena answers on Tuesday at 09:00
  Then 330 minutes are left, and the solution is due on Tuesday at 14:30

Scenario: Warning, once
  Given a warning at 75 percent of 480 minutes
  When 360 minutes are used
  Then the assignee gets one notice, and none again after a pause

Scenario: Missed
  When the time runs out without a solution
  Then the request shows "missed since" with the time, and the event is sent once
  And solving it later does not turn it into "met"

Scenario: The scheduler stood still
  Given the server was off from 09:00 to 11:00 and a target ended at 10:00
  When the scheduler runs again
  Then the target counts as missed at 10:00, not at 11:00

Scenario: Opened again
  Given R-1042 was solved with 200 of 480 minutes used
  When it is opened again
  Then the clock goes on at 200 minutes

Scenario: Not for the customer
  When Lena opens R-1042
  Then neither the page nor the endpoint tells her a target or a miss
```

Priority: Must. Size: M. Edition: Business. Reviews: finance (time logic). Source: PRD-SD-03.

## S-1901 Write a request by mail

Persona: customer contact, service agent

User story: As a contact of a customer, I want to write a mail to one address, so that I need no page for a request.

What exists: the reader of invoices by mail (`Mailboxes`, `Imap`, `MailMessage` in EinvoiceInbound) with limits and a log. But `MailMessage` reads only sender, subject and files in XML or PDF. It does not read the text, the ids of the mail, the ids it answers to, or the mark of an automatic mail. `CompanyDirectory` cannot find a contact by address.

New: the parser reads text, ids and marks, beside the connection of S-1976; a lookup of contacts by address in the contract of Crm. A mail from a known contact becomes a request. Each mail counts once, by mailbox and id of the mail. Answers to a request are S-1999.

Left by S-1982 for this story: `CustomerWords` hands out and erases by the account. A request or message that came by mail from a contact without an account is found by its address, and so is a mail that waits under "Unknown senders". Whoever builds this adds both to `CustomerWords::mailsTo` and `forgetMails`, with the scenario "Mails that wait" of S-1982 as the test. The same holds for a request that staff enter after a call (S-1972).

```gherkin
Scenario: A new request
  Given Lena is the only contact with lena@example.com, at Demo d.o.o.
  When she writes "Printer does not print" to the mailbox
  Then within 5 minutes a request of Demo d.o.o. with this subject exists, marked "by mail"

Scenario: The same mail twice
  Given the connection broke after a mail was read
  When the mailbox is read again
  Then there is one request, not two

Scenario: A mail without a subject and text
  Given Lena sends only a picture
  Then the request has the subject "Mail of" with the day, and the picture is with it

Scenario: Only HTML, and a picture from outside
  Given a mail has only an HTML part with a script and a picture from another server
  Then its text is shown as plain text, no script is kept, and nothing is loaded from outside

Scenario: A contact of two customers
  Given lena@example.com is a contact of Demo d.o.o. and of Muster GmbH
  When she writes a new mail
  Then the request stands in "To be placed" with both names to choose from

Scenario: Reading a mailbox of another company
  Given two companies of the installation have a mailbox
  Then a mail lands only in the company of its mailbox, also when the address is known in both
```

Priority: Must. Size: M. Edition: Business. Reviews: security. Source: PRD-SD-02.

## S-1902 Send replies by mail without loops

Persona: customer contact, administrator

User story: As a contact of a customer, I want the replies in my mail, so that I read them where I work, and as an administrator I want no two machines writing to each other all night.

What exists: mails with brand and sender of the company (`Brand`), limit of mails for free workspaces (`PlanLimit::countMail`). No mail sets an id, a key or the mark of an automatic mail.

New: a reply goes out with the key of the request, own ids and references, so that mail programs keep it in one thread; the answer goes to the mailbox. Receipt for a new request, once. No receipt for automatic mails. A stop when a request gets too many mails.

```gherkin
Scenario: The reply arrives
  When Selma sends a public reply in R-1042
  Then Lena gets a mail with the text, the number and the subject, and it stands in the same thread as the one before

Scenario: Nothing internal goes out
  Given R-1042 has 3 internal notes between the public messages
  Then no mail holds a word of them, also not in the quoted text

Scenario: An absence notice
  Given Lena is away and her mail program answers by itself
  When the reply of Selma goes out
  Then the automatic mail is kept in the log, makes no message and gets no answer

Scenario: Two machines
  Given 10 mails arrive for the same request within 10 minutes
  Then no more automatic mails go out for this request for one hour, and the assignee gets one notice

Scenario: The mail comes back
  Given the address of Lena does not exist any more
  When the mail server sends it back
  Then the request shows "Mail not delivered", and no further mail goes to this address until somebody confirms it

Scenario: The mail server is down
  Given the mail server of the company does not answer
  When Selma sends a reply
  Then it stands in the portal at once, the mail is tried again, and the request says that it has not left yet

Scenario: Each on its own
  Given Lena and Mia of Demo d.o.o. both get the reply
  Then each gets a mail of her own, and neither sees the address of the other
```

Priority: Must. Size: M. Edition: Business. Reviews: security. Source: PRD-SD-02.

## S-1903 Handle incident, service request, problem, change and major incident

Persona: service agent, administrator

User story: As a service agent, I want a fault, an order and a planned change to go their own way, so that nothing that belongs to it is forgotten.

What exists: workflows with conditions, a second person and needed fields (`Workflow`, `Templates`). The templates shipped are simple, kanban, scrum, software and content. Links between tasks (`IssueLink`).

New: five workflow templates with public status names and a marked waiting status; each kind of request names its process; a problem lists its incidents; closing a problem offers to answer all of them. Major incident: a person sets the mark, names one who leads it, and it stands on top of every queue.

```gherkin
Scenario: An incident
  Given the kind "Fault" uses the process incident
  When a request of it arrives
  Then it starts at "New", and it can only be solved with a text for the cause

Scenario: A problem behind several incidents
  Given Selma links R-1042, R-1043 and R-1044 to one problem
  When she solves the problem and chooses "Answer all" with one text
  Then she sees the 3 customers first, and after her yes each request gets the public reply on its own

Scenario: A major incident
  Given Amra marks R-1042 as major and names Selma as the one who leads it
  Then it stands on top of every queue of those who may see it, and Selma gets a notice

Scenario: An own workflow stays
  Given the company changed the template "Incident"
  When a new version of the program brings a new template
  Then the workflow of the company is not touched

Scenario: Customers do not see each other
  Given the 3 incidents of the problem belong to 3 customers
  Then none of them reads that there are others, and none sees the problem

Scenario: Who may not
  Given Emir has no right servicedesk.agent
  Then he cannot mark a request as major, and the endpoint answers 403
```

Rules around it are S-1911 (warning, handing up) and S-2003 (reminder); ready ones are S-1915.

Priority: Should. Size: M. Edition: Business. Reviews: none. Source: PRD-SD-08, PRD-WF-03.

## S-1904 Offer each customer a catalog of services

Persona: project lead, customer contact

User story: As a project lead, I want each customer to see only the services they have ordered, so that nobody asks for something that is not in the contract.

What exists: products and services with prices for quotes and invoices (`CatalogItems` in Invoices). They are for documents and hold prices.

New: groups of kinds of requests ("Workplace", "Network"); a kind is open for all customers or only for chosen ones; a search over names and texts in the portal. No price anywhere.

```gherkin
Scenario: Only for one customer
  Given the kind "New workplace" is open only for Demo d.o.o.
  Then Lena of Demo d.o.o. finds it, and Mia of Muster GmbH does not

Scenario: The address is known
  Given Mia sends a request for "New workplace" through the endpoint
  Then it is refused as if the kind did not exist

Scenario: No price
  Given the kind is tied to a product with the price 1,200.00 EUR
  Then neither the portal nor its endpoint holds an amount

Scenario: A service is taken away
  Given Demo d.o.o. has 2 open requests of this kind
  When Amra closes the kind for Demo d.o.o.
  Then no new one can be sent, and the 2 open ones go on

Scenario: Nothing is chosen
  Given a customer without any kind of its own
  Then it sees the kinds that are open for all

Scenario: Who may not
  Given Selma has no right servicedesk.request_types.manage
  Then she reads what a customer is offered, but cannot change it
```

Priority: Should. Size: S. Edition: Business. Reviews: security. Source: PRD-SD-08.

## S-1905 Book time on a request, into the report and the invoice

Persona: service agent, controller

User story: As a service agent, I want to book my minutes on the request, so that they stand in the service report and in the invoice without a second entry.

What exists: nearly all of it. `IssueTimes` books, starts and stops a timer on a task; the package comes from the task or its parent, and without one it answers `work:errors.no_package`; the contract follows the package (`ProjectDirectory::contractOf`). Approval, report and invoice then take the entry like any other. The text of the entry is "key of the task: title or note".

New: the package of the request is set when it is placed (S-1994), so booking never fails for this reason; the text of the entry uses the number and subject of the customer, "R-1042: Printer does not print", because the customer knows only this one; the sum of the minutes stands on the request for staff.

```gherkin
Scenario: Three steps
  Given Selma has R-1042 of Demo d.o.o. open
  When she chooses "Book time", types 45 and saves
  Then 45 minutes stand on the package of the requests of Demo d.o.o. with today's date

Scenario: The customer knows the text
  Given the 45 minutes were approved
  When the service report of January is made
  Then its line reads "R-1042: Printer does not print" and not the key or title of the task

Scenario: A request only for the requester
  Given R-1044 is of a kind marked "only the requester" (S-1971)
  Then its line reads "R-1044" without the subject, because others of the customer read the report

Scenario: Counted once
  Given 45 minutes on R-1042 and 30 minutes on a subtask of it
  Then the request shows 75 minutes, and report and invoice hold 75, each entry once

Scenario: No package
  Given the request is still "To be placed"
  When Selma books time
  Then she is asked for customer and package first, and her 45 minutes are not lost

Scenario: The month is closed
  Given January 2027 is approved and locked
  When Selma books on 20 January
  Then it is refused as for every other time, and nothing of the approved time changes

Scenario: Not for the customer
  When Lena opens R-1042
  Then she reads no minutes; she sees them in the service report only
```

Priority: Must. Size: S. Edition: Business. Reviews: finance. Source: PRD-SD-08, PRD-TASK-08.

## S-1970 Reach only the portal with an account of the portal

Persona: administrator, customer contact

User story: As an administrator, I want an account of a customer to open the portal and nothing else, so that I can invite people without fear.

What exists: deny by default with a right on every route (`RouteAuthorizationTest`), and `UserType::Portal` without any right. But pages marked as open to every signed-in person are open to a portal account too: start page, search, help, about with the version, notices, saved views, own settings, consent for apps, and the texts of all modules. `HandleInertiaRequests` hands out more than the portal needs.

New: a gate in the core. An account of the type Portal reaches only routes that are marked for the portal, plus sign-out, own password, own second factor, own language. All others answer 404. Own bundle of texts. No tokens, no apps. A test signs in as a portal account and opens every route of the installation.

```gherkin
Scenario: After sign-in
  Given Lena has an account of the portal
  When she signs in on the usual page
  Then she stands in the portal, and there is no menu of the program

Scenario: Everything else does not exist
  When Lena opens the address of the dashboard, the search, the help for staff or the page about the program
  Then each answers 404

Scenario: A new page is forgotten
  Given a developer adds a page that is open to every signed-in person
  Then the test of all routes proves that a portal account gets 404, without a line written for it

Scenario: Nothing tells what is installed
  When Lena reads the source of the page, the texts and the data sent with it
  Then there is no version, no list of modules, no right and no text of another module

Scenario: No tokens
  When Lena tries to make a token of the API or to allow an app
  Then both answer 404

Scenario: Staff in the portal
  Given Selma is an employee
  When she opens the address of the portal
  Then she is led to the queues, and gets no portal of a customer

Scenario: The type is changed in the database
  Given a portal account holds the role of an employee by mistake
  Then the type still limits it to the portal
```

Priority: Must. Size: M. Edition: Business (the gate is in the core). Reviews: security. Source: split of S-1893 (PRD-SD-01).

## S-1971 Say who of the customer sees all requests, and who only the own

Persona: project lead, customer contact

User story: As a project lead, I want to choose which contact sees all requests of the customer, so that the head of IT has an overview and others see only their own.

What exists: nothing. A contact has a position, but it says nothing about rights.

New: on the tie between account and contact a choice "own requests" (at the start) or "all requests of the customer". Someone with all may answer too. A kind of request can be marked "only the requester", for example for matters of staff.

```gherkin
Scenario: Only the own
  Given Lena sees her own requests and Mia of the same customer wrote R-1043
  When Lena opens R-1043
  Then the answer is 404

Scenario: All of the customer
  Given Amra gives Lena "all requests of the customer"
  Then Lena sees R-1043 with the name of Mia, can answer, and the list has a filter "Mine"

Scenario: Only the requester
  Given the kind "Matters of staff" is marked "only the requester", and Mia wrote R-1044 of it
  Then Lena does not see R-1044, although she sees all others

Scenario: Taken back
  When Amra sets Lena back to "own requests" while Lena is signed in
  Then the next page of Lena shows only her own

Scenario: Two customers
  Given Lena is a contact of Demo d.o.o. with all requests, and of Muster GmbH with the own
  Then each customer keeps its own choice, and no list mixes them without naming the customer

Scenario: Who may not
  Given Lena sees all requests
  Then she cannot change what others see; only staff with servicedesk.portal.invite can, and the audit log keeps it
```

Priority: Must. Size: S. Edition: Business. Reviews: security. Source: split of S-1895 (PRD-SD-01).

## S-1972 Enter a request for a customer after a phone call

Persona: service agent

User story: As a service agent, I want to enter a request while the customer is on the phone, so that calls are not lost and count like the others.

What exists: creating a task (`Issues::create`); choice of customers and contacts (`CompanyDirectory::choices`, `contactAddresses`).

New: "New request" for staff: customer, contact, kind, subject, text, way (phone, on site, other) and time of the call. The clock starts at the time of the call. A choice whether the contact gets the receipt.

```gherkin
Scenario: During the call
  Given Lena of Demo d.o.o. calls at 09:10
  When Selma chooses customer and contact, writes the subject and saves at 09:14
  Then R-1042 exists with the way "phone", and the clock runs since 09:10

Scenario: Lena sees it
  Given Lena has an account of the portal
  Then R-1042 stands in her list as if she had written it, with the note "entered by the team"

Scenario: A caller who is no contact
  Given the caller is unknown at Demo d.o.o.
  When Selma saves with a name and without a contact
  Then the request belongs to Demo d.o.o., nobody gets a mail, and the contact can be added later

Scenario: A time in the future
  When Selma types a call for tomorrow
  Then saving is refused with the reason

Scenario: Who may not
  Given Emir may read queues but has no right servicedesk.agent
  Then "New request" is missing, and the endpoint answers 403
```

Priority: Should. Size: S. Edition: Business. Reviews: none. Source: proposal.

## S-1973 Send and receive files in a request

Persona: customer contact, service agent

User story: As a contact of a customer, I want to add a picture of the fault, so that nobody has to ask what I mean.

What exists: `FileStore` with type from the bytes, limit of 25 MB, quota for each person and company, scan when a scanner is set up, pictures written anew, download by an address signed for 5 minutes and tied to the person. `store()` needs a person of the company as uploader. The right `core.files.upload` is not open to the portal. Without a scanner a file is marked as "skipped".

New: files belong to a public message; upload in the portal with limits of its own (10 files for each message, 100 MB a day for each account); files of mails; staff choose for each file whether it goes to the customer. A file that was not scanned is marked for staff.

```gherkin
Scenario: A picture
  When Lena adds a PNG of 3 MB to her answer
  Then Selma sees it with the message and can add it to the files of the task

Scenario: The wrong type
  Given a file is called picture.png but is a program
  When Lena adds it
  Then it is refused with the list of types that work, and her text stays

Scenario: A virus
  Given a scanner is set up and finds something in a file of a mail
  Then the message arrives without the file, both sides read that a file was held back, and the audit log keeps it

Scenario: No scanner
  Given the company has no scanner
  Then staff read "not scanned" before they open the file

Scenario: Files of the task stay inside
  Given the task of R-1042 has the internal file "costs.xlsx"
  Then it is not in the portal, and its address answers 404 for Lena

Scenario: The address is passed on
  Given Lena sends the address of a download to Mia of another customer
  Then it answers 404 for Mia, and after 5 minutes for everybody

Scenario: Too much
  Given Lena has added 100 MB today
  When she adds another file
  Then she reads the limit and when it goes on, and can send the text without the file
```

Priority: Must. Size: M. Edition: Business. Reviews: security. Source: split of S-1895 (PRD-SD-01).

## S-1974 Be told of an answer, and stop these notices

Persona: customer contact

User story: As a contact of a customer, I want a mail when something happens in my request, and to choose which ones, so that I miss nothing and am not flooded.

What exists: choices for each kind of notice, at once, in a digest or off (`NotificationPreferences`), for people with an account. People without an account cannot stop anything.

New: three kinds for contacts: receipt, reply, solved. Choices in the portal; in each mail a link that stops the mails of this request, or all of them, without signing in. The bell of the portal shows only notices about requests.

```gherkin
Scenario: A reply
  Given Lena keeps the settings of the start
  When Selma sends a public reply in R-1042
  Then Lena gets one mail with the text and a link to the request

Scenario: What gives no mail
  When Selma writes an internal note, changes the assignee or books time
  Then nobody of the customer is told

Scenario: Stop one request
  Given Lena uses the link "No more mails about this request" in the mail and confirms
  Then R-1042 sends her no more mails, other requests still do, and staff see it on the request

Scenario: A scanner opens the link
  Given the mail program of Lena opens every link to check it
  Then nothing is stopped, because stopping needs a press of the button on the page

Scenario: Somebody else's link
  Given the link of a mail is changed by one character
  Then it stops nothing and tells nothing

Scenario: No account
  Given Mia writes only by mail and has no account
  Then she can stop the mails with the same link, and her requests go on
```

Priority: Must. Size: S. Edition: Business. Reviews: security. Source: PRD-CORE-07.

## S-1975 Read the portal in the own language and with the brand of the company

Persona: customer contact, administrator

User story: As a contact of a customer, I want the portal in my language and with the logo of the company I work with, so that I know where I am.

What exists: name, colour, logo and sender for each company (`Brand`); language of a person (`User::preferredLocale`), of a customer (`document_locale`); pages from right to left; links for help and legal pages at the foot of customer pages (S-1884).

New: these in all pages and mails of the portal; language at the start from the customer, changed by the person; a welcome text for each language; the name of the program nowhere but where the edition asks for it.

```gherkin
Scenario: The brand
  Given the company has the name "Demo IT", a logo and the colour green
  When Lena opens the portal or a mail from it
  Then she sees this name, logo and colour, and no other name

Scenario: The language
  Given the documents of Muster GmbH are in German
  When Mia signs in for the first time
  Then the portal is German, and she can change it to English for herself alone

Scenario: From right to left
  Given a contact uses Arabic
  Then the portal reads from right to left, and the number R-1042 and mail addresses stay readable

Scenario: A colour that cannot be read
  Given the company chose a light yellow
  Then texts and buttons still have enough contrast

Scenario: Nothing is set
  Given the company has no logo and no welcome text
  Then the portal shows its name and a short standard text, and no empty box

Scenario: Another company of the installation
  Given two companies use the same installation
  Then a contact of the one never sees name or logo of the other
```

Priority: Must. Size: S. Edition: Business. Reviews: none. Source: PRD-SD-01, NFR-WL-01.

## S-1976 Set up and test a mailbox for requests

Persona: administrator

User story: As an administrator, I want to enter our support mailbox and see at once whether it works, so that no mail of a customer waits unseen.

What exists: setup, sign-in before saving, encrypted password, public addresses only, port 993 and a log of mails for 90 days in `Mailboxes`, `Imap` and `FetchInvoices` (one mailbox for each company, only for invoices, every 15 minutes, only with the module `einvoice_inbound` and a license).

New: the connection goes to a shared place and is offered by a contract that also works when the module for invoices is off. It stays under `ee`, so its license does not change. Up to 5 mailboxes for requests, each with a name, a project or kind to start with, and the address for answers; read every 5 minutes by the scheduler; test in both directions; state on the page: last read, last error, mails today. The mailbox for invoices and one for requests cannot be the same.

```gherkin
Scenario: Test before saving
  Given Amra enters server, address and password
  When she chooses "Test"
  Then she reads that signing in works and how many mails wait, and no mail is taken or changed

Scenario: Both directions
  When Amra chooses "Send a test mail"
  Then a mail goes to the mailbox, is found again within 5 minutes, and the page says "Sending and receiving work"

Scenario: The wrong password
  When the password is wrong
  Then nothing is saved, and the message does not repeat the password

Scenario: An address inside the network
  When Amra enters a server at 10.0.0.5
  Then it is refused, because only public addresses are allowed

Scenario: The same mailbox twice
  Given invoices@example.com is read for invoices
  When Amra enters it for requests
  Then it is refused with the reason

Scenario: It stops working later
  Given the password was changed at the mail server
  When reading fails for 30 minutes
  Then those who may manage mailboxes get one notice, and one more when it works again

Scenario: Old mails
  Given the mailbox holds 4,000 old mails
  When it is set up
  Then only mails from now on become requests, unless Amra chooses a day to start from

Scenario: Who may not
  Given Selma has no right servicedesk.mailboxes.manage
  Then the page answers 403, and whoever has the right is asked for the password again before a change
```

Priority: Must. Size: M. Edition: Business. Reviews: security. Source: split of S-1901 (PRD-SD-02).

## S-1977 Decide on mails of unknown senders, keep spam out

Persona: service agent

User story: As a service agent, I want mails of unknown senders to wait in a place of their own, so that the queues stay clean and no real customer is lost.

What exists: a log of mails without their text (`incoming_mails`). No list of blocked senders.

New: "Unknown senders" with subject, sender and text; four choices: make a request for a customer (and a contact, if wished), add to a request, spam, block sender or domain. What the mail server says about the check of the sender is shown. Kept for 30 days, then removed.

```gherkin
Scenario: A new employee of a customer
  Given a mail comes from nina@example.com, who is no contact
  When Selma chooses Demo d.o.o. and "Add as a contact"
  Then a request with this text exists, Nina is a contact, and only now she gets the receipt

Scenario: Nobody answers a stranger
  Given 200 mails of unknown senders arrive in one night
  Then no mail goes out, no request exists, and the queue "New" is as before

Scenario: Block a sender
  When Selma blocks promo.example.net
  Then its next mails go straight to spam, and the block stands in a list where it can be taken back

Scenario: Spam by mistake
  Given a mail was marked as spam 10 days ago
  When Selma opens the list of spam
  Then she can still make a request of it, with the time the mail arrived

Scenario: A known name, a failed check
  Given a mail says it is from lena@example.com, and the mail server marks the check of the sender as failed
  Then it waits here with a warning, although Lena is a contact

Scenario: The time is over
  Given a mail waits for 30 days
  Then it is removed with its files, and the log keeps that it was there

Scenario: Who may not
  Given Emir has servicedesk.view_queues but not servicedesk.agent
  Then he does not see this list, and the endpoint answers 403
```

Priority: Must. Size: M. Edition: Business. Reviews: security. Source: split of S-1901 (PRD-SD-02).

## S-1978 Hand over mails through a webhook

Persona: administrator

User story: As an administrator, I want our mail provider to hand over each mail at once, so that requests are there in seconds and no password of a mailbox is needed.

What exists: incoming webhooks of rules (`Connections`, `HookController`) with an address that cannot be guessed, a signature and protection against a second call. They take four short texts and at most 64 KB, so no mail fits.

New: an endpoint of its own for a whole mail up to 15 MB, the limit of the mailbox reader, with the same signature; after the check it goes the same way as a mail of a mailbox (S-1901, S-1977). Secret shown once, with a button for a new one.

```gherkin
Scenario: A mail is handed over
  Given Amra has made an address and a secret
  When the provider sends a signed mail of lena@example.com
  Then the request exists within one minute, marked "by mail"

Scenario: Wrong or no signature
  When a call comes without the right signature
  Then the answer is 404, nothing is kept, and the audit log says once an hour that calls were refused

Scenario: The same call again
  When the provider sends the same mail a second time
  Then the answer is good, and there is no second message

Scenario: Too large
  When a mail of 30 MB is sent
  Then it is refused before it is read in full, and the log shows the time and the size, but no sender, because nothing proves it

Scenario: A new secret
  When Amra makes a new secret
  Then the old one still works for 24 hours, and the page shows until when

Scenario: Who may not
  Given Selma has no right servicedesk.mailboxes.manage
  Then she sees neither the address nor the secret
```

Priority: Should. Size: S. Edition: Business. Reviews: security. Source: PRD-SD-02.

## S-1979 Find requests and keep views of them

Persona: service agent, customer contact

User story: As a service agent, I want to find a request by its number, the customer or a word in it, so that I can help while somebody is on the phone.

What exists: search of the program (`SearchSource`), saved views (`SavedViews`, `ListSource`), query language for tasks (`PqlSearch`), export of tasks (`IssueSheet`).

New: requests as a source of the search and as a list with columns, filters and export; the number R-1042 leads straight to it. In the portal a simple search over number, subject and public messages of the requests the person may see.

```gherkin
Scenario: The number
  When Selma types R-1042 into the search
  Then she stands in this request with Enter

Scenario: A word
  Given the word "drum" stands in an internal note of R-1042 and in a public message of R-1050
  When Selma searches for "drum"
  Then she finds both, and Lena finds none, because the note is internal and R-1050 is of another customer

Scenario: Keep a view
  When Selma filters by Demo d.o.o. and "older than 7 days" and keeps it as "Demo, old"
  Then it stands in her views and on her start page as a tile, if she wants it

Scenario: Only the projects I see
  Given Emir does not see the project of Muster GmbH
  Then no result, no number of results and no export tells him of its requests

Scenario: Export
  When Selma exports the view
  Then the file holds exactly the rows and columns she sees, and the audit log keeps it

Scenario: Nothing found
  When a word is in no request
  Then the page says so and offers to take away the filters
```

Priority: Should. Size: S. Edition: Business. Reviews: security. Source: PRD-CORE-08, PRD-TASK-06.

## S-1980 See requests on a board

Persona: team lead, service agent

User story: As a team lead, I want the requests of my team on a board, so that I see at a glance what stands still.

What exists: boards for tasks of a project with columns, limits and swimlanes (`Board`, `Boards`, `BoardViews`). A board belongs to one project.

New: a queue can be shown as a board, also over several projects; columns are the public stages (Received, In work, Waiting for you, Solved); a card shows number, customer, subject, assignee and time left.

```gherkin
Scenario: Move a card
  Given R-1042 stands in "Received"
  When Selma pulls it to "In work" or moves it with the keyboard
  Then its status changes by the rules of its workflow, and Lena reads "In work" in the portal

Scenario: The workflow says no
  Given solving needs a text for the cause
  When Selma pulls the card to "Solved"
  Then she is asked for the text, and without it the card goes back

Scenario: Different workflows
  Given two projects use different names for their status
  Then their cards still stand in the right stage, and the card shows its own status

Scenario: Many cards
  Given a stage holds 300 requests
  Then the first 50 are shown with the full number, and more are loaded on demand

Scenario: An empty board
  Given the queue is empty
  Then the stages are there with the number 0 and one sentence

Scenario: Who may not
  Given Emir may read but not work on requests
  Then he sees the board, and the cards cannot be moved
```

Priority: Should. Size: S. Edition: Business. Reviews: none. Source: BL-091.

## S-1981 Close and reopen the account of a contact

Persona: project lead

User story: As a project lead, I want to close the account of a contact who left the customer, so that they no longer read requests of their former company.

What exists: `People::deactivate` ends sessions, tokens and links and `reactivate` opens again, for staff. They were written for people of the company (BL-033).

New: the same for accounts of the portal, from the contact; removing one customer from an account that has two; the requests of the person stay with the customer and get a new contact if wished. Another address on the contact never moves the account by itself.

```gherkin
Scenario: Lena leaves
  Given Lena is signed in on her phone
  When Amra closes her account
  Then the next page of Lena is the sign-in, and signing in gives the same answer as a wrong password

Scenario: Her requests stay
  Given Lena has 2 open requests
  When Amra closes the account and names Mia as the contact for them
  Then Mia sees both, staff still read who wrote what, and mails go to Mia

Scenario: The address of the contact changes
  Given somebody changes the address of the contact Lena to another one
  Then the account keeps its old address, and Amra is asked whether to invite the new one
  And until then nobody can sign in with the new address

Scenario: One of two customers
  Given Lena belongs to Demo d.o.o. and Muster GmbH
  When Amra takes Demo d.o.o. away
  Then Lena still sees Muster GmbH and nothing of Demo d.o.o.

Scenario: She comes back
  When Amra opens the account again
  Then Lena sets a new password by a link, and sees her requests as before

Scenario: The customer is archived
  When Demo d.o.o. is set to inactive
  Then the page says how many accounts of the portal this closes, and closes them after a yes
```

Priority: Must. Size: S. Edition: Business. Reviews: security. Source: split of S-1893 (PRD-SD-01), BL-033.

## S-1982 Hand out the data of a contact and erase it

Persona: administrator

User story: As an administrator, I want everything about a contact from requests as a file, and to erase it on demand, so that we can answer within the time the law gives.

What exists: for people outside `ContactData` finds, hands out and erases by address, area by area (`ContactRecords`, `WarnsOfRemoval`); for accounts `PeopleData` with `PersonalRecords`. An account is not touched by the first one today.

New: the service desk speaks for its tables in both: requests, messages, files, mails that wait, account and its ties. The words of the person are removed; that a request existed, with its times and booked minutes, stays.

Built on 29.12.2026, also for sent mails, the stop list, files, ends of ties and copies of the words in the task. "Mails that wait" was added on 30.12.2026 with the mailbox, also for requests and messages by mail of a contact without an account.

```gherkin
Scenario: The file
  When Amra asks for the data of lena@example.com
  Then the file holds her requests, messages, files and choices, and no internal note and no name of another contact

Scenario: Erase
  Given Lena has 3 closed requests with 120 booked minutes
  When Amra erases her data
  Then name, address, messages and files of Lena are gone, the 3 requests stay as "former contact", and the 120 minutes do not change

Scenario: Something is open
  Given one request of Lena is open
  When Amra wants to erase
  Then she reads this first and decides, and nothing happened before her yes

Scenario: The account too
  Given Lena has an account of the portal
  When her data is erased
  Then the account is closed and its name and address are gone

Scenario: Quoted by others
  Given a reply of Selma holds the name Lena
  Then the page lists the messages in which the name stands, so a person can decide

Scenario: Mails that wait
  Given a mail of Lena waits under "Unknown senders"
  Then it is in the file, and erasing removes it

Scenario: Who may not
  Given Selma may not manage personal data
  Then both actions answer 403, and the audit log keeps every one that was done, without the erased name
```

Priority: Must. Size: S. Edition: Business. Reviews: security. Source: NFR-SEC-08.

## S-1983 Sign service reports in the portal

Persona: customer contact

User story: As a contact of a customer, I want to find the report of the month in the portal and sign it, so that I need not look for a mail.

What exists: reports with their versions and PDF (`ReportDocuments`), signing or commenting by a link with name, time and hash (`SignoffLink`, `Signoffs::answer`). `Signoffs::answer` wants a shared link.

New: a page "Reports" for contacts who were given it (a choice beside S-1971, off at the start); it shows reports that were sent to the customer; signing uses the same step as the link and writes the same proof, with the account in place of the link.

```gherkin
Scenario: Sign
  Given the report of January 2027 for Demo d.o.o. was sent, and Lena may sign
  When she opens it and chooses "Approve"
  Then it is approved with her name and the time, and Amra gets the same notice as with a link

Scenario: Not yet sent
  Given the report of February is still a draft
  Then it is not in the portal

Scenario: A question instead
  When Lena writes "Day 14 is not ours" instead of approving
  Then the report is open again for staff with this text, as with a link

Scenario: Already signed by the link
  Given Mia approved the same report by a link
  Then Lena reads who approved it and when, and there is no button

Scenario: A newer version
  Given the report was replaced by version 2
  Then only version 2 can be signed, and version 1 is marked as replaced

Scenario: Amounts
  Given the report was sent without amounts
  Then neither the page nor the PDF in the portal holds an amount

Scenario: Not chosen
  Given Mia was not given "Reports"
  Then the page is missing for her, and its address answers 404
```

Approval by several people is S-1909.

Priority: Should. Size: S. Edition: Business. Reviews: security. Source: PRD chapter 3 (client portal user signs off reports).

## S-1984 Read and accept quotes in the portal

Persona: customer contact

User story: As a contact of a customer, I want to see our open quotes and accept one, so that an order takes one minute.

What exists: accepting or declining a quote behind a link (`QuoteLink`), with the version that was sent.

New: a page "Quotes" for contacts who were given it; it shows quotes that were sent; accepting is the same step as behind the link.

```gherkin
Scenario: Accept
  Given quote A-2027-004 over 4,800.00 EUR was sent to Demo d.o.o. and is valid until 31 January 2027
  When Lena accepts it on 20 January
  Then the quote is accepted with her name and the time, and Amra gets the same notice as with a link

Scenario: Too late
  When Lena opens it on 1 February 2027
  Then she can read it but not accept it, and reads whom to ask

Scenario: A draft
  Given quote A-2027-005 is a draft
  Then neither the page nor the endpoint tells that it exists

Scenario: No inside figures
  Then page and PDF hold only what the sent quote holds, no cost and no margin

Scenario: Not chosen
  Given Mia sees requests but was not given "Quotes"
  Then the address of the quote answers 404 for her
```

Priority: Could. Size: S. Edition: Business. Reviews: security, finance. Source: proposal.

## S-1985 Read invoices in the portal

Persona: customer contact

User story: As a contact in the accounts of a customer, I want our invoices with PDF and e-invoice in one place, so that I need not ask for a copy.

What exists: issued invoices and their kept originals (`Invoice`, `InvoiceOriginal`), what is still open (`OpenInvoices`). There is no contract that gives the issued invoices of one customer to another module.

New: this contract, read only; a page "Invoices" for contacts who were given it: number, date, amount, due date, open or paid, download of the kept original. Nothing is made anew and nothing can be changed.

```gherkin
Scenario: The list
  Given Demo d.o.o. has 3 issued invoices, one of them 1,170.00 EUR and paid
  When Lena opens "Invoices"
  Then she sees the 3 with their amounts in their currency, and this one as "Paid"

Scenario: The same file
  When Lena downloads the PDF or the e-invoice
  Then the bytes are those kept when the invoice was issued

Scenario: A draft
  Given a fourth invoice is a draft
  Then nothing in the portal tells of it, also not a gap in a count

Scenario: Cancelled
  Given an invoice was cancelled
  Then both papers stand there, the invoice marked as cancelled and the cancellation with its number

Scenario: One figure
  Given 500.00 of 1,170.00 EUR are paid
  Then the portal says 670.00 EUR open, the same as the list of open invoices for staff

Scenario: Not chosen
  Given Lena sees all requests but was not given "Invoices"
  Then the page is missing, and a guessed address of a PDF answers 404

Scenario: No invoices yet
  Given a customer without an invoice
  Then the page says so in one sentence
```

Priority: Should. Size: M. Edition: Business. Reviews: security, finance. Source: PRD chapter 3 (client portal user views invoices).

## S-1986 Ask for work inside the company with a form

Persona: employee, project lead

User story: As an employee, I want to ask for a new project or a change with a short form, so that my idea gets to the right desk with all it needs.

What exists: the forms of S-1894; shared links with an end and a password (`SharedLinks`); approvals (`Approvals` in AutomationPro).

New: a kind of request can be "for the company": seen by staff only, without a customer; it lands in a queue and can name one who approves. By choice it has a link for people without an account, with an end and limits.

```gherkin
Scenario: Ask for a project
  Given the form "New project" is open to all staff
  When Emir fills it in
  Then it stands in the queue "Inside", and Emir can follow it under "My requests"

Scenario: A light user
  Given Mia is a light user and sees no projects
  Then she can send the form and follow her own request, and nothing more opens for her

Scenario: By a link
  Given Amra made a link for the form until 31 March 2027
  When somebody without an account sends it
  Then the request is marked "by link, name not checked", and the sender sees a number and nothing else

Scenario: Too often
  Given 10 forms came through the link from one address within an hour
  Then the next is refused with the time when it goes on, and no puzzle of another service is shown

Scenario: Not for customers
  When Lena opens the portal
  Then no form of the company is offered, and its address answers 404

Scenario: The one who approves
  Given the form names Amra as the one who approves
  When she declines with "Not this year"
  Then the request is closed, and Emir reads the reason

Scenario: Without approvals
  Given the module for approvals is off
  Then the form still works, and a person moves the status by hand
```

Priority: Should. Size: M. Edition: Business. Reviews: security. Source: BL-050.

## S-1987 Make a project from a request

Persona: project lead

User story: As a project lead, I want to turn an approved request into a project from a template, so that I do not type everything again.

What exists: `ProjectStarter::start(project, packages, actor)` and project templates (`Templates`).

New: "Make a project" on a request; customer, name and text are filled in; request and project name each other.

```gherkin
Scenario: One press and one look
  Given request R-1060 of Demo d.o.o. "New website" is approved
  When Amra chooses "Make a project" with the template "Website"
  Then she sees name, customer and packages filled in, and after her yes the project exists
  And R-1060 leads to it, and the project says where it comes from

Scenario: Twice
  Given R-1060 already has a project
  Then the button leads to it, and a second one is not made

Scenario: Something fails
  Given the key of the project is already used
  When Amra confirms
  Then no half project is left, and she can choose another key

Scenario: The customer is not told more
  Then Lena reads only what Amra writes, and not that a project exists

Scenario: Who may not
  Given Selma may answer requests but not make projects
  Then the button is missing, and the endpoint answers 403
```

Priority: Could. Size: S. Edition: Business. Reviews: none. Source: BL-051.

## S-1988 Start a service desk with steps, a sample and help

Persona: administrator, service agent, customer contact

User story: As an administrator, I want to be led through the first setup and see how it looks, so that we can start on the same day.

What exists: steps with "skip" on the start page (`Dashboard::steps`); samples without people, hours or amounts that tell nobody (`SampleSource`); help by role in Bosnian, German and English (`HelpLibrary`).

New: five steps: project for requests, kinds, mailbox, targets, first contact. A sample with 3 kinds and 4 requests under a sample customer, removed with one press. Help for administrator and agent; a page of help in the portal for contacts, written for people who never saw the program.

```gherkin
Scenario: The steps
  Given Amra switched the module on
  Then she sees 5 steps, 0 done, and each leads to the right page

Scenario: Skip one
  When she skips the mailbox
  Then the desk works with the portal alone, and the step can be opened again

Scenario: The sample
  When she adds the sample
  Then the queues show 4 requests marked "Sample", no mail goes out, and the sample is in no figure

Scenario: Take the sample away
  Given Selma wrote an own request next to it
  When Amra removes the sample
  Then the 4 are gone and the one of Selma stays

Scenario: Help in the portal
  When Lena opens "Help"
  Then she reads how to write, follow and stop mails, and nothing about how staff work

Scenario: Who may not
  Given Selma may not manage the service desk
  Then she sees no steps and cannot add or remove the sample
```

Priority: Should. Size: S. Edition: Business. Reviews: none. Source: PRD-ONB-02, PRD-ONB-03, PRD-HELP-03.

## S-1989 Weigh the risk of a change and have it approved

Persona: service agent, project lead

User story: As a project lead, I want a change to be weighed and approved before somebody does it, so that a repair on Friday does not stop the customer on Monday.

What exists: approvals of one or all of up to 20 people (`Approvals::ask`, `decide`, `close` in AutomationPro); a workflow step that needs a second person.

New: for the process "Change" a short list of questions (how many people, way back, tested, time) that gives low, medium or high; time of the change and the way back as fields; from medium on the approval of a named group. Without AutomationPro the step with a second person takes its place.

```gherkin
Scenario: A high risk
  Given the answers for R-1070 give "high"
  Then the change cannot start before all of the 3 named people have approved

Scenario: A low risk
  Given the answers give "low"
  Then it can start after a second person has agreed

Scenario: The time moves
  Given R-1070 is approved for 16 January 2027, 20:00
  When Selma moves it to 18 January, 10:00
  Then the approval is void, and she is told so before she saves

Scenario: Nobody approves the own change
  Given Selma asks for the change and is one of the 3
  Then her own approval does not count, and she is told whom to ask

Scenario: Declined
  When Emir declines with "No way back"
  Then the change goes back to planning with this text for staff

Scenario: A reply by mail
  Given Lena writes "Approved" by mail
  Then it is a message and no approval

Scenario: Without the module for approvals
  Given AutomationPro is off
  Then every risk needs the second person, and the page says that groups are not possible
```

Approval by the customer, and in several steps, is S-1909.

Priority: Should. Size: M. Edition: Business. Reviews: security. Source: PRD-SD-08.

With S-1915 (0.33): whichever is built first brings the workflow of a change and its gate, the other uses it.

## S-1990 Give rights for the service desk, with free accounts for customers

Persona: administrator

User story: As an administrator, I want ready roles for the service desk and accounts of customers that cost nothing, so that I can invite as many contacts as I need.

What exists: roles `customer` (no rights) and `service_agent` (rights of Work) in `RoleTemplates`; `UserType::portalPermissions()` is empty and waits for the modules; `RoleManager` keeps portal roles and portal accounts together; `PlanLimit` and `LicenseSeats` do not count portal accounts; `Preview` shows the program as a role or a person sees it.

New: the rights of the module with words on what they allow and what they need; `service_agent` and the project lead get theirs; `customer` gets `servicedesk.portal.use`; the preview can show the portal as a contact sees it, for reading only.

```gherkin
Scenario: After switching on
  Given Selma has the role "service agent"
  When Amra switches the module on
  Then Selma can open queues and reply, and cannot change kinds, targets or mailboxes

Scenario: Accounts of customers are free
  Given a license for 10 people, all 10 used
  When Amra invites 25 contacts
  Then all 25 get in, and the count still says 10 of 10

Scenario: No other right for the portal
  When Amra tries to give the role "customer" the right to see projects
  Then it is refused, in the page and in the endpoint

Scenario: The technical account
  Then the account that writes tasks from mails cannot sign in, is not counted, and is not offered as assignee

Scenario: See what Lena sees
  When Amra opens the preview for Lena
  Then she sees the portal of Lena, cannot send anything, and the audit log keeps it

Scenario: Own roles stay
  Given the company has a role of its own
  When the module is switched on
  Then this role gets no right by itself
```

Priority: Must. Size: S. Edition: Business. Reviews: security. Source: PRD-CORE-04.

## S-1991 Reach requests through the API

Persona: administrator, system of a customer or partner

User story: As an administrator, I want to make and read requests through the API, so that our monitoring can report a fault by itself.

What exists: tokens with scopes (`work:read`, `work:write`), limits for each token (`GuardApiRequest`), the OpenAPI description, events to outside.

New: endpoints for requests, messages, kinds, queues and targets; scopes `servicedesk:read` and `servicedesk:write`; public and internal are two different endpoints, so that nothing goes out by a wrong value; events "request created", "public reply", "solved", "target missed" for webhooks.

```gherkin
Scenario: The monitoring reports a fault
  Given a token with servicedesk:write
  When it sends kind, customer, subject and text
  Then the answer is 201 with the number R-1042, and the request has the way "API"

Scenario: The same report again
  Given the call holds the same key for repeats as one of the last 24 hours
  Then the answer names R-1042, and no second request exists

Scenario: The wrong scope
  Given a token with work:read only
  When it reads the messages of R-1042
  Then the answer is 403

Scenario: Rights of the person count
  Given the owner of the token does not see the project of Muster GmbH
  Then its requests are in no list, and one of them by number answers 404

Scenario: An answer that is missing
  When a needed answer of the form is missing
  Then the answer is 422 and names the question

Scenario: Internal stays internal
  Then a webhook "public reply" holds the public text only, and an internal note sends none

Scenario: The description is complete
  Then every action of the pages of the service desk is in the OpenAPI description, and the check of it passes
```

Priority: Must. Size: S. Edition: Business. Reviews: security. Source: PRD-CORE-12.

## S-1992 Keep portal and mailbox working when somebody floods them

Persona: administrator

User story: As an administrator, I want limits on requests, messages and mails, so that one person or one broken machine cannot stop the desk for all.

What exists: limits for sign-in, links and API in the application; 20 mails for each run, 200 files and 200 MB a day in the reader; one process of 300 seconds for each company.

New: limits for each account (10 requests an hour, 60 messages an hour), for each sender by mail (20 a day for new requests) and for each company (500 mails a day); above the limit mails wait, they are not lost; a notice to the administrator once a day.

From the security review of 29.12.2026 (L10): accounts of customers may add 100 MB a day each, and the whole company has 10,240 MB by default. Ten accounts fill that in about ten days, and then staff cannot upload either. This story gives the portal a share of its own (`config/uploads.php`, `MessageFiles`) and warns staff before it is full.

```gherkin
Scenario: Usual work
  Given Lena writes 5 requests and 20 answers in an hour
  Then she never meets a limit

Scenario: Too many
  When an account sends the 11th request in an hour
  Then it is refused with the time when it goes on, and the text stays in the form

Scenario: A machine gone wild
  Given a server of Demo d.o.o. sends 300 mails in an hour
  Then 20 become requests, 280 wait under "Unknown senders" as one group, and other customers are not delayed

Scenario: Handle the group
  When Selma chooses "Remove all of this group"
  Then the 280 are gone with one yes

Scenario: Small companies share a server
  Given 50 companies have a mailbox on one installation
  Then reading one never takes the time of the others: each has its own share and its turn

Scenario: Guessing numbers
  Given an account opens 30 numbers that are not its own within a minute
  Then it is slowed down, and the audit log keeps it

Scenario: Who may change the limits
  Given Selma has no right servicedesk.portal.manage
  Then she can neither see nor change them
```

Priority: Must. Size: S. Edition: Business. Reviews: security. Source: split of S-1893 and S-1901 (PRD-SD-01, PRD-SD-02).

## S-1993 See who did what with a request

Persona: team lead, administrator

User story: As a team lead, I want one line of time for a request, so that I can answer a complaint without asking five people.

What exists: history of a task (`IssueEvent`), the audit log with its chain, events with `Happened`.

New: one history on the request for staff: arrived, placed, taken, replies, notes, status, pauses, targets, mails that went out or came back. In the audit log: invitations, accounts, what a contact may see, files held back, mailboxes, targets, spam that was removed, exports. The text of messages is never in the audit log.

```gherkin
Scenario: The line of time
  Given R-1042 arrived by mail, was placed by Emir, taken by Selma and answered twice
  When Amra opens the history
  Then she sees these 5 steps with name and time, in order

Scenario: The clock is explained
  Given the target was paused from Monday 10:00 to Tuesday 09:00
  Then the history shows both times and the minutes used, so that the due time can be checked by hand

Scenario: Access is in the audit log
  When Amra gives Lena all requests of the customer
  Then the audit log keeps who, when, for whom, and from what to what

Scenario: No text of customers in the audit log
  When Lena sends a message with a password in it by mistake
  Then the audit log says that a message arrived, and not what stood in it

Scenario: Nobody can change it
  Then there is no page and no endpoint that changes or removes a step

Scenario: Not for the customer
  Then the portal shows only the messages and the public status, and no history
```

Priority: Must. Size: S. Edition: Business. Reviews: security. Source: PRD-CORE-09.

## S-1994 Say in which project the requests of a customer land

Persona: administrator, project lead

User story: As a project lead, I want to set project, contract and package for the requests of a customer once, so that each new request is in the right place and its time can be billed.

What exists: a task needs a project; the package decides the contract (`ProjectDirectory::contractOf`); `ProjectDirectory` tells which projects and packages can be booked (`active`, `bookable`, `outline`).

New: for each customer a project and a package for requests, by choice another one for a kind; for those without one "To be placed", kept with the service desk until a person chooses. Only then the task is made, so no task lies in a wrong project.

```gherkin
Scenario: Set once
  Given Demo d.o.o. has the project "Support Demo" and the package "Requests" of contract V-2027-01
  When Lena sends a request
  Then its task lies there with this package, and booking time needs no choice

Scenario: To be placed
  Given Muster GmbH has no project for requests
  When Mia sends R-1043
  Then she gets her number at once, it stands in "To be placed", and the clock runs since it arrived

Scenario: Place it
  When Selma chooses project and package for R-1043 and "Use for this customer from now on"
  Then the task exists, and the next request of Muster GmbH goes there by itself

Scenario: The project is closed
  Given the project "Support Demo" was closed
  When a new request arrives
  Then it goes to "To be placed", and the project lead gets one notice

Scenario: Another customer's project
  When Selma wants to place a request of Demo d.o.o. in a project of Muster GmbH
  Then it is refused, because its time would land on the invoice of the wrong customer

Scenario: Moved after time was booked
  Given 45 approved minutes are on the request
  When Selma changes the package
  Then the 45 minutes stay where they are, and only new time goes to the new package

Scenario: Who may not
  Given Emir has servicedesk.agent but does not see the project "Support Demo", and Mia has only servicedesk.view_queues
  Then Emir cannot place a request there, and it is not in his choice
  And Mia does not see "To be placed", and the endpoint answers 403
```

Priority: Must. Size: S. Edition: Business. Reviews: finance. Source: split of S-1896 (PRD-SD-04).

## S-1995 Ask a question only when it matters

Persona: administrator, customer contact

User story: As an administrator, I want a question to appear only after a certain answer, so that forms stay short.

What exists: the forms of S-1894.

New: a question can hang on one answer of an earlier choice ("show if ... is ..."). One level, no formulas. The server decides, not the page.

```gherkin
Scenario: It appears
  Given "Serial number" is shown if "What is it about?" is "Device"
  When Lena chooses "Device"
  Then the question appears below, and a reader of the screen says so

Scenario: Not needed when hidden
  Given "Serial number" is a needed answer
  When Lena chooses "Program" and sends
  Then nobody asks her for it

Scenario: The answer is changed
  Given Lena typed a serial number and then chooses "Program"
  Then the number is not sent and not kept

Scenario: Around the page
  When a call to the endpoint sends "Device" without the serial number
  Then it is refused as in the page

Scenario: A circle
  When Amra lets two questions hang on each other
  Then saving is refused with both names

Scenario: Who may not
  Given Selma has no right servicedesk.request_types.manage
  Then she cannot set such a condition
```

Priority: Could. Size: S. Edition: Business. Reviews: none. Source: BL-050.

## S-1996 Say as a customer that a request is solved, or not solved

Persona: customer contact

User story: As a contact of a customer, I want to say that my fault is gone, or that it is back, so that I need not start again from the beginning.

What exists: workflow with a done stage and steps back; the clock of S-1900.

New: in the portal "It is solved" on an open request, and "Not solved" with a text for 14 days after it was closed (the company can set the days). After that a new request that names the old one.

```gherkin
Scenario: Solved by itself
  Given R-1042 is open
  When Lena chooses "It is solved"
  Then it is closed, the assignee is told, and the clock stops

Scenario: Not solved
  Given R-1042 was closed 3 days ago
  When Lena chooses "Not solved" and writes "Since this morning again"
  Then it is open again with the same assignee, and the clock goes on where it stood

Scenario: Too late
  Given R-1042 was closed 15 days ago
  Then the portal offers "New request about this", and the new one names R-1042 for staff

Scenario: The workflow needs something
  Given the workflow asks for a cause before closing
  When Lena chooses "It is solved"
  Then the request waits for the assignee with the note "Customer: solved", and the clock pauses

Scenario: An answer by mail after closing
  Given R-1042 is closed and Lena answers "Thank you" by mail
  Then the message is kept, the request stays closed, and the assignee can open it

Scenario: Not the own request
  Given Lena sees only her own requests
  Then she can neither close nor open one of Mia
```

Closing by itself after days without an answer is S-2003.

Priority: Should. Size: S. Edition: Business. Reviews: none. Source: proposal.

## S-1997 Keep colleagues in copy on a request

Persona: customer contact, service agent

User story: As a contact of a customer, I want to add a colleague to my request, so that it goes on when I am away.

What exists: watchers of a task for staff (`IssueWatcher`). Contacts cannot be watchers.

New: people in copy on a request, only contacts of the same customer; they see this request and get its mails. Addresses in copy of a mail are offered to staff, never added by themselves.

```gherkin
Scenario: Add a colleague
  Given Mia is a contact of the same customer with an account
  When Lena adds her to R-1042
  Then Mia sees R-1042 and gets the next reply, and nothing else of Lena

Scenario: Somebody from outside
  When Lena types an address that is no contact of her customer
  Then she reads that the team has to add it, and nothing tells whether the address is known elsewhere

Scenario: In copy of a mail
  Given Lena answers by mail with nina@example.com in copy
  Then staff read "1 address in copy" and can add it, and until then Nina gets nothing

Scenario: Leave
  When Mia chooses "Leave this request"
  Then she gets no more mails about it and no longer sees it

Scenario: Only the requester
  Given the kind is marked "only the requester"
  Then nobody can be added
```

Priority: Could. Size: S. Edition: Business. Reviews: security. Source: proposal.

## S-1998 Keep reading when the license ends or the module is off

Persona: administrator, customer contact

User story: As an administrator, I want nothing to be lost when the license ends, so that open requests of customers are not gone from one day to the next.

What exists: parts of the Business edition become readable only after the license ends (`EditionGate`, PRD-LIC-07); a module can be switched off, its data stays.

New: what this means for a desk that people outside use. License ended: staff read all, contacts read their requests, nothing new can be sent, the portal names the way to reach the company. Mails are left in the mailbox, unread. Module off: the portal answers 404 and the tasks stay in Work.

```gherkin
Scenario: The license ends
  Given 8 open requests on the day the license ends
  Then staff and contacts can read all 8, and "Reply" and "New request" are gone with a sentence why
  And the sentence for contacts says nothing about a license

Scenario: Mails in the meantime
  Given 5 mails arrive while the license has ended
  When a new license is entered
  Then the 5 are read and become requests, with the time they arrived

Scenario: The clock
  Given a target ended while nobody could answer
  Then it shows "missed" as it is, and no notices are sent for old ones all at once

Scenario: Switched off
  When Amra switches the module off
  Then she reads first how many open requests and accounts of the portal it concerns
  And afterwards contacts cannot get in, while the tasks and their time stay in Work

Scenario: Switched on again
  Then requests, messages, accounts and settings are as before

Scenario: Personal data
  Given the module is off
  When Amra asks for the data of Lena or erases it
  Then the requests are part of it all the same
```

Priority: Must. Size: S. Edition: Business. Reviews: none. Source: PRD-LIC-07.

## S-1999 Answer a request by mail

Persona: customer contact, service agent

User story: As a contact of a customer, I want to answer in my mail program, so that my answer is where the question was, without signing in.

What exists: the parser of S-1901 and the key and ids that S-1902 puts into each mail.

New: a mail with the key of a request, from an address that belongs to it, becomes a public message in it. Quoted text is folded, not lost. Answers of staff by mail are not taken: staff answer in the program.

Built on 30.12.2026. A request by mail counts its time from the arrival of the mail, and an answer by mail counts like one in the portal. An answer to a closed request stays there, whenever it comes. A mail that names a request and waited, because another address sent it, becomes a new request that names the old one when staff say so.

```gherkin
Scenario: An answer lands in its request
  Given Lena got a reply to R-1042 by mail
  When she answers it
  Then her text stands in R-1042 as a public message marked "by mail", and the quoted text below it is folded

Scenario: The number alone is not enough
  Given somebody writes a mail with "R-1042" in the subject, but without the key
  Then nothing is added to R-1042, and the mail is treated as a new one

Scenario: The key from another address
  Given a mail holds the right key, but comes from an address that has nothing to do with R-1042
  Then it waits for a person (S-1977) and is not shown to the customer

Scenario: The key of another company
  Given a mail with the key of a request of another company arrives in this mailbox
  Then nothing of that request is found, and the mail waits for a person

Scenario: An approval by mail
  Given a report waits for the approval of Lena
  When she writes "Approved" by mail
  Then it is a message only, and the report still waits

Scenario: Staff answer by mail
  Given Selma got a notice about R-1042
  When she answers this notice by mail
  Then nothing goes to the customer, and she is told to answer in the program
```

A mail is never an approval and never closes a request. The sender is no proof.

Priority: Must. Size: S. Edition: Business. Reviews: security. Source: split of S-1901 (PRD-SD-02).

## Decisions of the owner

1. **A request is a task of Work, with a record of its own for the public side.** Recommended: yes (ADR-0012). The other way, tickets as a world of their own, builds board, search, workflow and booking of time a second time.
2. **The portal is Business only.** The PRD says so for the portal (PRD-SD-01), but marks the invitation (PRD-ONB-06) and the free portal user (PRD-CORE-04) as Community. Recommended: portal and invitation Business. The type of user stays in the core, and the PRD is corrected.
3. **Split of the release.** 61 days at the upper limit. Recommended: 0.32 as in "The cut" (43 days), the other 13 stories (18 days) to 0.36 or between 0.33 and 0.35 where one is needed.
4. **Names of staff in the portal.** Recommended: name of the team by default; the company can choose first name or full name.
5. **Mails of unknown senders.** Recommended: they wait for a person and nobody gets an answer. Making a request of each mail is easier, but fills the queues with spam and sends answers to strangers.
6. **One person, several customers.** An address of mail can have one account in a company. Recommended: one account can belong to contacts of several customers, and the portal asks for which one only when there are two. An address that already belongs to a member of staff is refused.
7. **Second factor for portal accounts.** Recommended: offered, not required. A company can require it.

## Left out, and why

- **Already built**: booking time on a task, and its way through approval into report and invoice (`IssueTimes`). S-1905 only sets the package and shows the number of the request.
- **Already built**: accepting a quote and signing a report by a link in a mail (`QuoteLink`, `SignoffLink`). S-1983 and S-1984 only open the same steps inside the portal.
- **In 0.33**: S-1906 to S-1916. A customer closing a request by hand is here (S-1996), closing it after some days without an answer is S-2003. Signing one report is here (S-1983), approvals in several steps are S-1909.
- **Mailboxes with Microsoft 365** (PRD-SD-02): 0.36, with its calendar.
- **Answers from the knowledge base** (PRD-SD-05) and **equipment of a customer** (PRD-SD-11): there is nothing to build on before 0.36.
- **Hours left of a contract in the portal**: ADR-0010 keeps them inside the company. S-1908 counts them for staff.
- **Tokens of the API for contacts**: a contact works in the portal. A system of the customer gets an app or a token of the company.
- **Self sign-up in the portal**: an account comes only by invitation. Otherwise strangers could write to the company, and the portal would have to answer whether a customer exists.
- **A notice about a disturbance on top of the portal**: a good idea without a line in the PRD. Until then S-1903 answers all customers of one problem in one step. For the backlog.
- **Chat and phone inside the program**: needs a permanent process or a service outside.
- **Requests without a network** (BL-241): 0.36.
