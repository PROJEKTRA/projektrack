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
