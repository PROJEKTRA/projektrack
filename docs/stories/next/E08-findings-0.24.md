# E08: Release 0.24, findings and repairs

Format and Definition of Done as in `E02-owner-requests-21-12-2026.md`. Started on 25.12.2026 by order of the owner: 1.0 has every change and repair.

What belongs here: every open finding of the QA reports 0.10 to 0.23, the low risks of the threat models (BL-182) and the open rests in `docs/backlog.md` that need nobody outside. Each repair has a test that fails before.

## S-1779 Rules send only for who may, and leave nothing hanging

Persona: an administrator who answers for what leaves the company.

User story: As an administrator, I want rules to ask again for the rights of their owner, to end cleanly when the server stops, and to keep what they hold unreadable in the database, so that an old rule is no way around the rights of today.

Threat models: AUT-7 to AUT-17, WFL-3.

```gherkin
Scenario: A project lead becomes a plain member (AUT-13)
  Given a rule of a lead for a project
  When the lead loses the right to manage rules there
  Then the rule pauses at its next start, says why and tells the owner

Scenario: The worker dies in the middle of a step (AUT-10)
  Given a run that is running for more than an hour
  When the scheduler looks at the runs
  Then the run is closed as failed, says that it is not known whether the step was done, and tells the owner

Scenario: Somebody who left the project (AUT-9)
  Given a rule that tells the followers of a task
  And one of them may not see the task any more
  Then this person is told nothing

Scenario: A no stays (AUT-17)
  Given an answer of AI that two people are asked about one after the other
  When the first says no and the second says yes
  Then the answer is not sent

Scenario: The owner of a rule does not wave texts of AI through (WFL-3)
  Given a rule that asks its owner and a colleague about an answer of AI
  When the rule runs
  Then only the colleague is asked
  And an owner who is asked alone still decides, as a company may have one person

Scenario: Sending is a right (AUT-12)
  Given a project lead without the right to let rules send
  When the lead saves a rule that mails or calls another system
  Then it is refused, and the steps are not offered

Scenario: What the database shows (AUT-8, AUT-11)
  When somebody reads the tables
  Then the state of waiting runs and the addresses of connections and webhooks are encrypted
  And the pages show the host of an address only

Scenario: An endless answer (AUT-7)
  When a system that is called, or an AI provider, answers without an end
  Then only so much is read as is needed
```

Also: calls of a hook are in the audit log, summed for each hour (AUT-15); a title changed by a person in the seconds a step runs is not taken for a change of the rule (AUT-16); one test opens, decides and deletes connections, approvals, webhooks and quote drafts with ids of another company (AUT-14).

## S-1780 The small gaps in tasks, workflows, AI and sign-up

Persona: an administrator who answers for the data of the company.

User story: As an administrator, I want what the threat models left open to be closed, so that nobody learns, keeps or spends more than they should.

Threat models: WRK-1 to WRK-8, WFL-4 to WFL-6, AIG-2 to AIG-6, SGN-3, SGN-4.

```gherkin
Scenario: The history hides what the reader may not see (WRK-1)
  Given a task that is linked with one of a project the reader is not in
  Then the history says that there is a link, without the number of the other task

Scenario: Comments say where they come from (WRK-2, WRK-3)
  When somebody edits a comment
  Then the audit log has an entry, without the words
  When a rule writes a comment
  Then it names the rule

Scenario: A password in a description (WRK-4)
  Given a description with a password that was taken out again
  When somebody who may delete tasks empties this entry of the history
  Then the old text is gone from every entry of the task that held it, and the audit log says who did it

Scenario: Deleted tasks end (WRK-8)
  Given a task that was deleted more than 90 days ago
  When the daily clean-up runs
  Then the task, its comments and its files are gone
  And a task with booked hours keeps its number and title, without comments, files and description

Scenario: Nobody makes themselves the reporter to take a step (WFL-4)
  Given a person who may edit tasks and does not lead the project
  When they put themselves in as the reporter
  Then it is refused

Scenario: A removed check is on record (WFL-6)
  When a workflow is published without the check by a second person
  Then the audit log names the status that lost it
  And the number of tasks in a status is shown only to who may design workflows

Scenario: Names of customers stay here (AIG-2)
  When any text goes to an AI provider while hiding is on
  Then the names of the customers are replaced as those of the people are

Scenario: A call without an answer (AIG-3)
  Given a provider that took a request and never answered
  Then the call counts with the most it can cost

Scenario: A limit of cost without prices (AIG-4)
  Given a limit of cost and a provider without prices
  Then the page says that calls of this provider do not count towards it

Scenario: Hours of a project one may not see (AIG-6)
  Given a similar quote with a project whose budget the person may not see
  Then the draft does not use the hours booked there

Scenario: An address that leads elsewhere (SGN-4)
  Given an own address whose name no longer points to this server
  When the weekly check runs
  Then the administrators are told once
```

Also: settings and uses of AI ask for a fresh confirmation (AIG-5), a token needs `quotes:read` for a draft (AIG-6); searches with a query are limited to 120 a minute for a person (WRK-6), publishing workflows to 30 (WFL-5); the forms of own fields and of shared filters say who sees them (WRK-5, WRK-7); a workspace nobody pays for has 1 GB for files, which the operator can change (SGN-3).

Kept as they are: SGN-1 and SGN-2 (fewer mails would keep honest companies out), SGN-5 (a limit of the authority; the guide names the wildcard certificate). The owner decides whether these are accepted.

## S-1781 Findings left open by earlier releases: time, rates, people

Persona: the person who approves time and sends it to clients.

User story: As an approver, I want rates, texts and names to be right without having to look for traces, so that a client gets a correct report.

Findings: R19-9 (BL-171), R19-11 (BL-172), R21-7.

```gherkin
Scenario: A rate set by hand counts for the minutes it was given for (R19-9)
  Given a draft of 60 minutes with a rate set by hand
  When 30 minutes are added, by typing, by the timer or on a task
  Then the rate set by hand ends, the usual rate counts again, and the audit log keeps the old rate with its reason
  When minutes are taken away or only the text changes
  Then the rate stays

Scenario: Time on a task is taken back (R19-11)
  Given a time entry with own words and the time of two tasks
  When the time of one task is taken back
  Then its name goes out of the text, unless other time of the task still needs it
  And the own words stay

Scenario: Work without a report when a name is removed (R21-7)
  Given a person who left and has approved billable time in no approved service report
  When an administrator opens the page to remove the name
  Then the page says how many entries that are
  And removing the name takes a reason
```

The rule for the rate follows the one for joined entries (BL-038): a rate set by hand is never carried onto other minutes. The usual rate can be higher or lower than the one set by hand, so whoever set it is told and sets it again where it was meant for all minutes.

## S-1782 Small findings left open by earlier releases

Persona: anybody who works with it every day.

User story: As a user, I want the small things that were found and put off to be right, so that I can trust what a page says.

Findings: R18-20 (BL-170), R19-17 (BL-173), R20-27 (BL-175), R21-30 (BL-177).

```gherkin
Scenario: A proposal at the bank on a tablet held upright (BL-170)
  Given a payment with a proposal and a screen 768 px wide
  Then the proposal and its button stand below the payment, without moving the table sideways

Scenario: The gallery of templates (BL-173)
  Given many large templates of the company
  Then the gallery reads only names and numbers, never the whole templates

Scenario: A rule with dates that cannot be (BL-175)
  When somebody saves a step that sets the due date before the start
  Then it is refused at the field

Scenario: The balance of hours of somebody who left (BL-177)
  Given a person who left on the 4th
  Then the hours to work end with that day, and later settlements and days off for overtime still count

Scenario: Somebody comes back
  Given a person who is activated again after three months
  Then the time between counts no hours to work
```

## S-1783 Data of people outside the company

Persona: administrator who answers requests about personal data.

User story: As an administrator, I want to give a contact of a client what we store about them, and remove it, so that people without an account have the same rights as employees.

Finding: BL-176. The e-mail address says who is meant; a person without one is only a contact at a client and is removed there.

```gherkin
Scenario: The data as a file
  Given a contact who got quotes, invoices, reminders, status reports and requests for approval
  When the administrator enters the address
  Then the page shows how much each area holds, and a ZIP gives it, with answers the person gave through a link
  And the address stands in no page address and not in the audit log

Scenario: The data removed
  When the administrator removes the person
  Then the contact, and the address on links, status reports and quotes that led to nothing, are gone, and open links for the address end
  And the page said before when a client would be left without anybody who gets the invoices, and when an account uses the address
  And another address that only looks alike is never taken for this one
  And to whom invoices, reminders and open or accepted quotes went, and what was signed, stays as proof, and the page says so

Scenario: Who may
  Then it needs the right for requests about data and a fresh confirmation, and shows only the own company
```

## S-1784 Digits, long backlogs and links of mails

Persona: anybody who reads numbers, plans a large project, or shares a document.

User story: As a user, I want every number in the digits I chose, and a long backlog without waiting, so that the page reads as one.

Findings: BL-180, BL-181, BL-156 (first part), R22-26.

```gherkin
Scenario: Digits (BL-180)
  Given a person who chose Arabic or Persian digits
  Then days in calendars, counts on boards and in the bell, points and percent use them, as dates and amounts do

Scenario: The backlog of a large project (BL-181)
  Then the page gets only what it shows of each task; the interface for programs keeps every field

Scenario: A link in a mail (BL-156)
  When a quote or a request for approval is mailed, also a second time
  Then the link itself keeps for whom it is, so a stricter rule for sharing finds every open link
```
