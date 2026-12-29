# ADR-0012: A request of a customer is a task, with a record of its own for everything the customer sees

- **Status:** Accepted, 29.12.2026: the product owner took the recommended answers of `docs/stories/next/E16-service-desk-0.32.md`, section "Decisions of the owner", as the starting values.
- **Deciders:** Product owner, solution architect, security review
- **Related:** S-1990, S-1970, S-1994, S-1896, S-1993, S-1893, S-1895; ADR-0002 (modules), ADR-0003 (types of users), ADR-0009 (AI), ADR-0010 (hours left stay inside); threat model `docs/security/threat-models/service-desk.md`

## Context

A customer writes a request, the company works on it, and both write to each other. For the company a request is work like any other: it has somebody who does it, a workflow, a place on the board, booked time, and in the end a line of a report or an invoice. For the customer it is a conversation with a number and a state.

Two ways were open. A ticket as a world of its own keeps the two sides apart, but builds board, search, workflow, own fields and booking of time a second time. A request as a task has all of that, but puts words for the customer next to words that must never leave the company.

`docs/architecture/data-model.md`, section 16, was written before this and differs in two points: a service desk there hangs on one project, and there is no table for the messages between customer and company.

## Decision

1. **A request is a task of the module Work plus a record of the module Service desk.** The task carries the work: workflow, assignee, notes, files, links, time. The record carries what the customer sees and what only a request has: the number, the customer, who asked, the subject as the customer wrote it, the answers of the form, the public state, the way it came, and when.
2. **Public and internal are two places, not one flag.** Messages between customer and company have a table of the service desk, with their own files. Comments, files, history, title and text of the task are internal, always. The portal reads the tables of the service desk only. A filter that somebody forgets can therefore not show an internal note, because the query of the portal never touches the place where notes are.
3. **Work gets a contract.** The service desk makes, reads and moves a task through `Modules\Work\Contracts\Tasks` and hears of changes by the event `Happened`. It never uses the models or the tables of Work. Work does not know the service desk: the part "Customer" on the page of a task comes through a contract with an empty default.
4. **There is one service desk in a company, and it does not hang on a project.** This differs from section 16. A request belongs to a customer; which project its task lies in is said for each customer, and by choice for a kind of request (S-1994). One project for all customers would put the time of one customer next to the time of another and onto the wrong contract. A table `service_desks` is not built: nothing would tell two of them apart.
5. **A request can be without a task.** Without a project for the customer, or with one that is closed, it waits under "To be placed". It is not put into a project by guess, because its time would land on an invoice. Queues therefore start from the records of the service desk and not from the tasks, and what has no task has no project to protect it: it is seen with `servicedesk.agent` only.
6. **The messages have a table of their own.** This is the second difference to section 16. A message cannot be changed. Its text can be removed by somebody with `servicedesk.portal.manage`, both sides then read that it was removed, and the audit log keeps who did it and not what stood there.
7. **The public state is stored with the request and is one of four:** received, in work, waiting for you, solved. Each status of a workflow has a public name, by its category at the start. "Waiting for you" is a state of the conversation and is set by the company, for example with a question; an answer of the customer ends it. Names of the statuses of the company are never sent to the portal.
8. **The task is written by one technical account.** Work needs an account of the company as the author of a task, and the person who asks may have none. There is one account of the type `Service` for each company, made by the program. It cannot sign in, has no roles, is not billed and not offered as assignee. Who asked stands in the record of the request.
9. **The number is R-1042 and counts in each company.** The key of the task, such as SUP-87, would tell the customer the name of an internal project. Numbers are given in the transaction that saves the request, under a lock on the company. They have no legal meaning, so a gap after a deleted spam mail is allowed.
10. **An account of a customer is an account of the type Portal tied to contacts.** The tie holds the account, the customer, the contact, what it may see and since when. One account can have several ties, for a person who is a contact of two customers. Only a tie opens anything, it is read again on each request, and every query of the portal starts from it.
11. **The gate of the portal is in the core and is closed by default.** An account of the type Portal reaches routes that say so, and gets 404 for all others. A page that is added later is closed to it without a line written for it.
12. **The portal is part of the edition Business**, with the invitation and the account of a customer. The type of user stays in the core. PRD-ONB-06 and PRD-CORE-04 are corrected.
13. **A request with public messages is closed, not deleted.** Tasks that were deleted are removed for good after 90 days; the conversation with a customer must not depend on that. When its task is deleted, the request stays and goes back to "To be placed".

## What was left out

- A flag "public" on comments of a task. It is one column instead of a table, and one forgotten condition away from showing a note to a customer.
- Portal pages in the module Work or Crm. They would have to be closed again in every edition without the portal.
- A copy of each message as a comment of the task. Two places for one text drift apart, and the copy would keep what was removed on purpose.

## Consequences

- The search and the board of Work find the task, not the messages. Searching in messages is its own part of the search (S-1979).
- Everybody who sees the project sees the task and its title. A project for requests should not be shared with people who must not read them. Messages need `servicedesk.view_queues` as well.
- The title of the task goes into the text of a time entry, and from there into reports and invoices. Staff can change it; the customer keeps reading the own subject.
- Another module that wants to make tasks can use the same contract.
- `docs/architecture/data-model.md`, section 16, describes what is built and keeps the rest as planned.
