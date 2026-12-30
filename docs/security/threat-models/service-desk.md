# Threat model: Service desk and portal

| Field | Value |
|---|---|
| Module key | `servicedesk` (the gate of the portal is in the core) |
| Edition | Business |
| Version of this model | 10 |
| Last updated | 30.12.2026 |
| Authors | backend-engineer |
| Independent reviewer | security-engineer (29.12.2026, ground and portal; the repairs a second time on 30.12.2026; the mails of version 4 on 30.12.2026; versions 5 to 10 on 30.12.2026) |
| Status | Draft: ground, portal and mails (S-1976, S-1901, S-1977, S-1902, S-1999) are built, and of versions 5 to 10 the questions in the portal (S-2000), drafts by AI (S-2004), sorting by AI (S-1913), requests from programs and webhooks (S-1991), the end of the license (S-1998), rules (S-1911), sharing out and escalation (S-1910, S-2002), deputies (S-1914), hours of the contract (S-1908), the history of a customer (S-1916) and the first steps (S-1988) |
| Related ADRs and stories | ADR-0012, ADR-0002, ADR-0003, `docs/stories/next/E16-service-desk-0.32.md` |

Rules: synthetic examples only; every threat has an owner, a mitigation and a test or review gate that verifies it. Open high risks block the milestone.

---

## 1. Scope and assets

- What the module does: contacts of a customer sign in to a portal, write requests, read answers, add files. The company works on the requests as tasks. For the first time people from outside hold an account of the program.
- In scope: the gate for accounts of the type Portal in the core, `ee/modules/ServiceDesk`, the contract `Tasks` of Work, the invitation of contacts, mails to contacts, the link that stops them, and what a mail that comes in may do.
- Out of scope: tasks in general (`work.md`), signing in in general (`sign-in.md`), shared links for documents (`signoff.md`, Quotes model), the reading of mailboxes for invoices (`einvoice-inbound.md`; the connection and the reader of mails in `ee/modules/EinvoiceInbound/Contracts` are shared, what they are used for here is in scope).

| Asset | Classification | Why it matters |
|---|---|---|
| Requests, messages and files of a customer | confidential, personal | They can hold anything a customer writes, also passwords and health data by mistake. |
| Internal notes, files, title, estimate and time of the task | confidential | They say what the company thinks of the customer and what the work costs. |
| Who the customers of the company are | confidential | One customer must not learn of another. |
| Names of the staff | personal | They leave the company only if it wants that. |
| Contracts, prices, hours left | finance | Never part of the portal (ADR-0010). |
| The password of a mailbox | secret | It opens every mail in it. |
| Mails that wait, also of people who are no customers | confidential, personal | Nobody asked for them, and they can hold anything. |
| An account of the portal, its invitation and its session | secret | They open the conversation of a customer. |
| What is installed: version, modules, rights | internal | It helps an attacker to choose. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| Anonymous visitor | Untrusted | Sign-in, reset of the password, the link that stops mails |
| Whoever holds a passed-on invitation | Untrusted, token-bound | The page to set a password |
| Contact with an account of the portal | Low | The routes marked `access:portal`, sign-out, own password, own second factor, own language |
| Sender of a mail | Untrusted, whatever address the mail names | The mailbox of the service desk (S-1901) |
| Staff with `servicedesk.view_queues` | Medium | Requests with a task in a project they see |
| Staff with `servicedesk.agent`, `servicedesk.reply_public` | Medium | Requests without a task, public answers |
| `servicedesk.portal.invite`, `servicedesk.portal.manage`, `servicedesk.request_types.manage` | High in the module | Accounts of contacts, removal of texts, forms |
| `servicedesk.mailboxes.manage` | High in the module | Mailboxes and their passwords, after the own password is confirmed; never by the API |
| App or token of the API | Medium, bound to scopes | `/api/v1/service-desk/...`; never with an account of the portal |

## 3. Data flow diagram

```mermaid
flowchart LR
  C[Contact, browser] -- HTTPS --> G{Gate of the portal}
  G -- marked for the portal --> P[Portal pages]
  G -- everything else --> N[404]
  P --> T[(Tables of the service desk)]
  S[Staff, browser or API] -- right and project --> D[Service desk]
  D --> T
  D -- contract Tasks --> W[Work]
  W --> I[(Tasks, notes, files)]
  M[Mail from outside] --> B[(Mailbox)] -- IMAP, TLS --> R{Reader, a process for each company}
  R -- contact, or the key of a mail of ours --> D
  R -- everything else --> U[(Mails that wait)] -- a person decides --> D
  D --> O[[Queue]] --> E[Mail to a contact]
```

Trust boundaries:
1. Contact to portal: the gate decides by the type of the account, before any right is asked.
2. Portal to data: the portal reads the tables of the service desk only, and each query starts from the ties of the account. There is no way from a page of the portal to Work.
3. Service desk to Work: the contract; the rights of the person in the project are asked inside Work.
4. Mail to service desk: the sender is no proof of anything.

## 4. The questions this model had to answer

1. **What can a session of the portal reach?** Only routes with the marker `access:portal`, sign-out, the own password and second factor, the language, and what everybody reaches without signing in. Everything else is 404: pages, files, search, help, notices, consent for apps, and the whole API, also with a token that was made for the account in the database. The test takes the list of routes from the program itself, so a route that is added later is part of it.
2. **What can a person do with an invitation that was passed on, and does sign-in tell whether an account exists?** Whoever opens the link first sets the password and is in the portal of this contact; the invitation is as strong as the mailbox it was sent to, works once and for 7 days, and a new one ends the old one. Who sent the invitation is told when it was accepted. After that the page names nobody. Sign-in and reset answer the same with and without an account, also in time (`sign-in.md`). For a second customer the link opens nothing by itself: the person must be signed in with the account that was invited, and it ends after 7 days as well.
3. **What can a forged mail do?** With the address of a known contact it can open a request marked "by mail", and the receipt goes to the real contact, who then knows of it. With the key of a mail of ours as well, and the address of somebody who may read this request, it can add a text and so end "Waiting for you". Nothing else: it never reads, approves, closes, or changes who is in copy. A mail whose sender the own mail server doubts waits for a person. A line the sender wrote cannot take that doubt back: a good result counts only in the first line, which the mail server writes above all others, and the older header `Received-SPF` counts by itself. That a mail is not doubted proves nothing and opens nothing, and the page does not show it.
4. **Can the key of a mail be guessed?** It is made for each mail with the key of the application (HMAC with SHA-256), belongs to one request of one company, stands in headers only, and only its hash is stored. The number R-1042 alone never finds a request. The key alone does not either: the address must be of somebody who may read the request.
5. **Does an unknown sender get an answer?** No, never, also none that says so. The mail waits for a person.
6. **What of a mail is shown?** Its plain text. HTML is turned into text: scripts, styles and what the mail hides are left out, a link shows where it leads, and nothing from outside is loaded. A mail that is made to keep the reader busy is read in a simpler way, then with its hidden words. A picture of more points than a camera makes is held back, and so are those after many large ones.
7. **Files:** the type is read from the bytes, limits hold for each message, account and day, a scanner is asked when there is one, and a file without a scan says so to staff. A download needs an address that is signed for five minutes and for one person.
8. **Connections:** IMAP only to public addresses, the password is encrypted, and the one setting of the installation that permits inner hosts counts for both kinds of mailboxes (S-1976). There is no webhook for mails.
9. **What goes out?** The public message and the subject of the customer. Never an internal note, the name of another customer, the address of another recipient, or the text of an older mail that is quoted.

10. **When does access end, and for what?** One place decides it (`PortalAccounts::opens`): the tie is open and confirmed, the account is not deactivated, the contact still exists at this customer, and the customer is active. The portal, a mail when it is made, a mail that waited in the queue, and news all ask it. Who had an account and lost it gets no mail as a plain contact either, also not at another customer. A request only the requester may see belongs to the account that asked, or, when it came by mail from somebody without an account, to the address it came from, never to whoever stands in the record of the contact now, also when the contact is set afterwards. Without a license nothing new is given, but what was given can be taken back: an account is closed or sees less, a text is removed, and the link that stops mails works. Closing then hands the open requests to nobody. Whoever has used the portal cannot be deleted under Users, because what says that the access ended would go too.
11. **Who brings an account back?** One that was closed on the page of the customer: whoever invites. One that was deactivated under Users: only somebody who also has `core.users.manage`, also when the contact is invited with another address. In both cases it comes back for the customer of the new invitation only, and the audit log says so (`users.reactivated`).

## 5. Permissions and tenant scope

| Action | Permission | Restrictions | Tenant scope | Negative test |
|---|---|---|---|---|
| Read a request in the portal | `servicedesk.portal.use` (accounts of the type Portal only) | Open and confirmed tie to the customer; own requests or all; "only the requester" beats all | Global scope and tie | `ee/modules/ServiceDesk/tests/PortalTest.php` |
| Read a request as staff | `servicedesk.view_queues` | With a task: `work.view` in its project; without one: `servicedesk.agent` | Global scope | `ee/modules/ServiceDesk/tests/RequestTest.php` |
| Take a request | `servicedesk.agent` | `work.transition` or `work.assign` in its project; only one that nobody holds | Global scope | `ee/modules/ServiceDesk/tests/QueueTest.php` |
| Enter a request for a customer, add its contact | `servicedesk.agent` | Contact of the same customer only; the contact is set once; the portal says that the team entered it, never who | Global scope | `ee/modules/ServiceDesk/tests/PhoneTest.php` |
| Book time on a request | `timesheets.book` | The request is one the person sees; the rules of the timesheet; the portal shows no time, and the report of a request only for who asked shows only its number | Global scope | `ee/modules/ServiceDesk/tests/TimeTest.php` |
| Find and export requests, keep views | `servicedesk.view_queues` | Same start as the queues: only requests the person sees, also in numbers, choices and files; the log keeps which filters were used, never the words | Global scope | `ee/modules/ServiceDesk/tests/FindTest.php` |
| Search in the portal | `servicedesk.portal.use` | Number, subject and public messages of the own requests; no notes, no task | Global scope | the same |
| Add, change and remove queues | `servicedesk.portal.manage` | What a queue holds and its number are asked for each person, from what they see | Global scope | the same |
| Set hours of service and targets | `servicedesk.sla.manage` | For the whole company; customers and contracts offered are those of the company; the portal tells no target | Global scope | `ee/modules/ServiceDesk/tests/TargetTest.php` |
| Read the time left of a request | as reading the request | Only for staff; neither the portal nor its pages carry a target, a miss or the word clock. Warning and miss go to the assignee only while that person may see requests | Global scope | `ee/modules/ServiceDesk/tests/ClockTest.php` |
| Read how many targets were met, by customer and contract (S-1907) | `servicedesk.reports.view` | Counted of the requests the person sees and no others, also in the list of late ones and in the file; no name of staff or of a requester, no filter by person; an account of a customer finds no such page | Global scope | `ee/modules/ServiceDesk/tests/TargetReportTest.php` |
| Say in the portal that a request is solved or not, name a closed one | `servicedesk.portal.use` | 404 for a request the contact does not see, a refusal for a number of another customer; the task moves only by a step of its workflow that asks for nothing; a step that gives the task to who takes it or to its reporter never gives it to the technical account | Through the visitor | `ee/modules/ServiceDesk/tests/SolvedTest.php` |
| Answer the customer | `servicedesk.reply_public` | As above | Global scope | the same |
| Ask AI how to sort a request; take, change, dismiss or undo it | `servicedesk.agent`, `work.edit` in the project of the task; for asking `ai.use` | As reading the request | Global scope | `ee/modules/ServiceDesk/tests/SortTest.php` |
| Place a request | `servicedesk.agent` | A project of the same customer in which the person may create tasks | Global scope | `ee/modules/ServiceDesk/tests/PlacingTest.php` |
| Give a project to another customer | `projects.contracts.manage` | Refused while the project holds requests of its customer: their subjects and time would reach the other one on a report or an invoice | Global scope | `ee/modules/ServiceDesk/tests/PlacingTest.php` |
| Hand a request on by a rule (S-1911) | `automation.manage` for the rule, `servicedesk.agent` of its owner | `work.assign` in the project of the request, asked at every run; to nobody outside the project. Heads of queues are told only when they may open the request; the customer is told nothing | Global scope | `ee/modules/ServiceDesk/tests/RuleTest.php` |
| Give requests out by a rule (S-1910) | As above | Only to people of the queue who may work on requests, see the project and are its members today, asked at every run. The log names who got it, never who was passed over or why; nobody reads how many requests a person has | Global scope | `ee/modules/ServiceDesk/tests/GivingTest.php` |
| Name who is in charge of a customer, give requests out by skill (S-2002) | `crm.manage`; `servicedesk.request_types.manage` for the skills of a kind | Being in charge gives no right and opens no project: a rule passes over who may not see the request. Whoever sets kinds reads the skills of the people of queues, not whose they are. Customers read the name only with the setting, and only as far as `staff_names` allows | Global scope | `ee/modules/ServiceDesk/tests/GivingTest.php`, `modules/Crm/tests/CompanyTest.php` |
| Hand requests to a deputy (S-1914) | The setting: `servicedesk.portal.manage`; taking back: `servicedesk.agent`, only what was handed over for oneself | The deputy gets nothing the own rights do not open; what cannot be opened is told to the head, not to the deputy. `Cover` answers the program who is away today, by day, without the reason; pages show the last day and the deputy only where the company switched it on. The absence is read anew each time, so a cancelled one ends within a minute | Global scope | `ee/modules/ServiceDesk/tests/CoverTest.php` |
| Hours of the contract on a request (S-1908) | `projects.budget.view` on the project of the contract, or its lead, who is warned of these hours as well; a token also needs `projects:read` | Everybody else reads no number, only who leads the project once the hours are used up. The portal, mails and documents never carry them | Global scope | `ee/modules/ServiceDesk/tests/HoursOfContractTest.php`, `modules/Projects/tests/RoleQuotaTest.php` |
| Remove the text of a message | `servicedesk.portal.manage` | As reading | Global scope | `ee/modules/ServiceDesk/tests/RequestTest.php` |
| Invite, close, change what a contact sees | `servicedesk.portal.invite` | Allowed domains of the company; an account deactivated under Users also needs `core.users.manage`; requests only the requester may see are never handed over | Global scope | `ee/modules/ServiceDesk/tests/InvitationTest.php`, `AccessEndTest.php` |
| Look at the portal as a contact | `core.roles.manage`, `servicedesk.view_queues` and `servicedesk.agent` | Of the own roles, asked on every request | Global scope | `ee/modules/ServiceDesk/tests/AccessEndTest.php` |
| Hand out and erase the data of a contact | `core.data_requests.manage`, password confirmed anew | By address, or by the account | Global scope | `ee/modules/ServiceDesk/tests/PrivacyTest.php` |
| Set up, test and remove a mailbox | `servicedesk.mailboxes.manage`, password confirmed anew | 5 mailboxes; none that is read for invoices | Global scope | `ee/modules/ServiceDesk/tests/MailboxTest.php` |
| Read and decide on mails that wait | `servicedesk.agent` | Only into requests the person sees; a new contact needs `crm.contacts.manage` | Global scope | `ee/modules/ServiceDesk/tests/MailWaitTest.php` |
| Confirm an address after a mail came back | `servicedesk.reply_public` | As reading the request | Global scope | `ee/modules/ServiceDesk/tests/MailReplyTest.php` |
| Kinds of requests | `servicedesk.request_types.manage` | | Global scope | `ee/modules/ServiceDesk/tests/RequestTypeTest.php` |

## 6. STRIDE analysis

| ID | Category | Threat | L | I | Risk | Mitigation | Verification | Owner | Status |
|---|---|---|---|---|---|---|---|---|---|
| S-01 | Spoofing | An invitation is passed on, and somebody else gets the account. | 2 | 2 | 4 | One use, 7 days, a new link ends the old one, the invitation can be closed; who invited is told when it is accepted. | InvitationTest, AccessEndTest | backend-engineer | Mitigated, rest accepted (SD-1) |
| S-02 | Spoofing | A mail with a forged sender writes in the name of a contact. | 3 | 2 | 6 | Marked "by mail", the receipt goes to the real contact, no other effect; a mail whose sender the mail server doubts waits, also when the sender wrote a good result into it. Staff who choose a contact for the mail of somebody else, then or later, do not make this contact its author. A good result inside the quoted address of a sender does not count. | MailRequestTest, MailWaitTest, WholeMailTest, MailSafetyTest | backend-engineer | Mitigated with version 4, rest accepted (SD-11) |
| S-05 | Spoofing | Somebody answers in the request of another person, by its number, a passed-on mail or a header that was made up. | 3 | 3 | 9 | The key of a mail of ours and the address of somebody who may read the request, both; otherwise the mail waits. Keys of another company find nothing. | MailReplyTest | backend-engineer | Mitigated with version 4 |
| S-03 | Spoofing | Somebody signs in with the technical account. | 1 | 3 | 3 | Accounts of the type Service are refused by every way to sign in; no password, an address nobody can have. | RightsTest | backend-engineer | Mitigated |
| S-04 | Spoofing | The address of a contact is changed and the new address takes over the account. | 2 | 3 | 6 | The account keeps its own address; another one is a new invitation. An address that only looks alike (é and e are the same to some databases) is refused. | InvitationTest, AccessEndTest | backend-engineer | Mitigated |
| T-01 | Tampering | A message is changed after it was sent. | 1 | 2 | 2 | No route changes one; the text can only be removed, for both sides to see. | RequestTest | backend-engineer | Mitigated |
| T-02 | Tampering | A request lands in the project of another customer, and its time on their invoice. | 2 | 3 | 6 | Project, package and contract must be of the customer of the request, asked when it is set and again when the task is made, by hand or by itself. Until version 2 the second question was missing for tasks that are made by themselves: a project that had changed its customer took the request. Now such a request waits to be placed. | PlacingTest | backend-engineer | Mitigated with version 2; tasks made before the project changed hands stay where they are |
| R-01 | Repudiation | Nobody knows who opened the requests of a customer to a contact. | 2 | 2 | 4 | Invitations, what a contact may see, closed accounts and removed texts are in the audit log, from what to what, without the text. | InvitationTest, RequestTest | backend-engineer | Mitigated |
| R-02 | Repudiation | A customer sends malware, and nobody learns of it. | 2 | 2 | 4 | A refused file is in the audit log (`files.refused`), also when the message is taken back with it. | PortalTest, WorkTest | backend-engineer | Mitigated with version 2 |
| I-01 | Information disclosure | An internal note, file, estimate or name reaches a customer. | 2 | 3 | 6 | Two places instead of a flag; the portal has no access to Work; pages and endpoints of the portal list their fields. | PortalTest | backend-engineer | Mitigated |
| I-02 | Information disclosure | A contact reads requests of another customer, or of a colleague. | 2 | 3 | 6 | Every query starts from the ties; 404 for all that is not theirs, the same as for a number that does not exist. | PortalTest | backend-engineer | Mitigated |
| I-03 | Information disclosure | Page data, texts or errors tell the version, modules or rights. | 2 | 2 | 4 | Own list of shared data and own bundle of texts for the portal. | `PortalGateTest` | backend-engineer | Mitigated |
| I-04 | Information disclosure | Sign-in, reset or invitation tell who has an account. | 2 | 2 | 4 | Same answers and same time as before; staff who invite are told only that an address is in use inside the company. | InvitationTest, tests of sign-in | backend-engineer | Mitigated |
| I-05 | Information disclosure | A link to a file is passed on. | 2 | 2 | 4 | Signed for five minutes and for one person, and the right is asked again. | PortalTest | backend-engineer | Mitigated |
| I-06 | Information disclosure | A mail to a contact carries what is not for them. | 2 | 3 | 6 | Mails are made from the tables of the service desk only; one recipient for each mail. | NoticeTest | backend-engineer | Mitigated |
| I-07 | Information disclosure | Mails and news go on after the access of a person ended. | 3 | 3 | 9 | One place decides whether a person has access, asked when a mail is made and again when it leaves. | AccessEndTest | backend-engineer | Mitigated with version 2 |
| I-08 | Information disclosure | Address and words of a contact stay after an erasure. | 3 | 2 | 6 | By address, by account, and with a prospect that is erased as a whole: subject, answers, messages, files, addresses of mails and stops go, with their copies in the task of now and in tasks it replaced; what stays is named below. By address also what stands under the account of somebody else. A mail that is on its way at that moment is waited for, and its sender is looked up again before it is kept. | PrivacyTest, MailPrivacyTest, MailSafetyTest; the waiting itself needs two connections and is not tested | backend-engineer | Mitigated for the portal with versions 2 and 3; for mails with version 6 |
| I-09 | Information disclosure | An answer to an unknown sender tells who is a customer, or that a person has an account. | 3 | 2 | 6 | Nobody unknown gets an answer. Staff decide, and a receipt goes only to the contact who wrote. | MailWaitTest | backend-engineer | Mitigated with version 4 |
| I-10 | Information disclosure | Words of a customer, a password or a key stand in the log of the program. | 2 | 3 | 6 | Errors while reading name the kind of error and the number of the mail only. Mails that wait and passwords are encrypted. Keys and links that stop mails are cut from texts that are quoted, also when a mail program put the link into one of its own, once or twice. | MailRequestTest, MailboxTest, MailWaitTest, MailSafetyTest | backend-engineer | Mitigated with version 7 |
| I-11 | Information disclosure | The server name of a mailbox leads into the inner network. | 2 | 3 | 6 | The rules of the mailboxes for invoices: the address is resolved, checked, and connected to as checked; TLS on port 993 only. | MailboxTest | backend-engineer | Mitigated |
| I-14 | Information disclosure | A webhook tells another system of an internal note, of a private request, or more than its administrator expects (S-1991). | 2 | 3 | 6 | One place says what webhooks tell of requests (`RequestHooks`): four events, asked for each request whether it is private. What rules start on is not sent by this way; but rules do hear of private requests, with number, name of the customer, kind and priority, never subject or text, and a rule can send these on (SD-7). Webhooks about tasks send the id and the project of the task, also of a private request. Without a license no missed target is told. Kept calls are encrypted. Only the public answer carries text, its name says so where it is chosen, and only administrators add webhooks. When the text is removed, the kept calls with it go; what the other system has stays there. | ReachTest | backend-engineer | Mitigated with version 6 |
| E-04 | Elevation of privilege | A token opens or reads requests its owner could not (S-1991). | 2 | 3 | 6 | The same checks as on the pages, and the scope beside them. The key against repeats belongs to the person, so nobody finds the request of somebody else with it. What changes more than the service desk asks for that scope as well: the sample for `crm:write`, time that places a request for `servicedesk:write`. | ReachTest, ApiTest | backend-engineer | Mitigated with version 6 |
| I-12 | Information disclosure | The first page of the portal shows a question of a rule to the wrong contact (S-2000). | 2 | 3 | 6 | The portal hands over only the open ties of the visitor and the address of the account; the module answers only with questions that went to exactly these contacts of these customers and to this address, and everything else is 404. Answering is closed to who looks as a contact. | `ee/modules/AutomationPro/tests/CustomerApprovalTest.php` "shows the question in the portal, and an answer there closes the link", "shows and takes a question only from the account whose address was asked" | backend-engineer | Mitigated |
| I-13 | Information disclosure | A draft by AI takes words to a provider that the customer never read, or that belong to another request (S-2004). | 2 | 3 | 6 | Off until an administrator allows it. Only the subject and the messages of this one request go; notes, removed texts, quoted mails, answers of the form, hours, prices and targets do not. Needs the right to reply, `ai.use` and that the person sees the request. Private requests are drafted too, with their subject and messages. Names are hidden before; where the company switched that off, names go out as well, and hiding is a help, not a promise. The agent can read what was sent. | `ee/modules/ServiceDesk/tests/DraftTest.php` | backend-engineer | Mitigated |
| I-15 | Information disclosure | Sorting by AI takes notes, prices or data of the contract to a provider, or its words reach customers or stay after the request was erased (S-1913). | 2 | 3 | 6 | Off until an administrator allows it. Only the title and the first text of the customer go, with names hidden as set, and the names of kinds and queues. Private requests are sorted too, with their title and first text; where the company switched hiding off, names go out as well. No page of the portal has the proposal. The reason stands in one place and goes when a text of the request is removed or the person is erased, also while AI is still answering; the history names only entries of the lists. Asking needs `ai.use`, `servicedesk.agent`, the right to change the task and that the person sees the request. | `ee/modules/ServiceDesk/tests/SortTest.php` | backend-engineer | Mitigated |
| D-01 | Denial of service | A contact floods the company with requests or files. | 2 | 2 | 4 | Limits by the minute, 10 files for each message, 100 MB a day for each account, 10 requests and 60 messages an hour, which the company sets, and one share of the storage for all customers. Who tries numbers of requests is slowed down and stands in the audit log. A very long word in a mail costs no time and is kept. | PortalTest, FloodTest | backend-engineer | Mitigated with version 7 |
| D-03 | Denial of service | A mail that cannot be read, or that takes minutes, stops the mailbox or the mailboxes of others. | 3 | 2 | 6 | Each company is read in a process of its own with a limit of time; a mail that ended one is shown as not readable and passed over, because its row is written before it is read. Never more is asked of the mail server than is read, whatever size it names and however long the header is. Limits of size, parts, depth, text, keys (100) and points of pictures (25 million for a photo, 20 for others, 75 for a mail). HTML that is made to be slow or to fill the memory (deep, thousands of attributes, open bold tags, scripts without an end) is read in a simpler way, in seconds. | WholeMailTest, MailRequestTest, MailboxTest, MailSafetyTest | backend-engineer | Mitigated with version 7 |
| D-04 | Denial of service | Two programs answer each other without end. | 3 | 2 | 6 | Automatic mails get no answer and ours say that they are automatic. After 10 mails in 10 minutes for one request, automatic mails stop for an hour. | MailReplyTest | backend-engineer | Mitigated with version 4 |
| D-05 | Denial of service | Strangers fill the storage or the list. | 3 | 2 | 6 | The company sets how many requests of an address go through in 24 hours (20), then its mails wait for a person, five or more as one group. Above 100 MB of files of an address, or 200 MB of files and text of all strangers in a day, files stay in the mailbox and are named, and of a long text of a stranger only the beginning is kept. All of it, also text that waits and files of blocked senders, counts in the share of the storage for customers (50 percent); when that is full, mails wait in the mailbox and staff are told. What nobody decides on goes after 30 days. | FloodTest, MailRequestTest, MailWaitTest, MailSafetyTest | backend-engineer | Mitigated with version 7 |
| D-06 | Denial of service | Somebody forges a notice that a mail could not be delivered, and a customer gets no mails any more. | 2 | 2 | 4 | A notice counts only with the key of a mail of ours and only when it says that the mail failed, not that it was delivered, passed on or delayed. It stands on the request, and staff take it back. | MailReplyTest | backend-engineer | Mitigated with version 7 |
| D-02 | Denial of service | A mail program that opens links stops mails somebody wants. | 3 | 1 | 3 | Opening shows a page; only its button stops. | NoticeTest | backend-engineer | Mitigated |
| E-01 | Elevation of privilege | An account of the portal gets a right of staff, by a role or in the database. | 2 | 3 | 6 | The type limits before the roles are read; the gate is before both; portal roles take only the right of the portal. | `PortalGateTest` | backend-engineer | Mitigated |
| E-02 | Elevation of privilege | A page that is added later is open to everybody who is signed in, and so to customers. | 3 | 3 | 9 | Closed by default: only the marker opens. The test goes over all routes of the program. | `PortalGateTest` | backend-engineer | Mitigated |
| E-03 | Elevation of privilege | Staff see requests of a project that is closed to them. | 2 | 2 | 4 | The project decides; without a task only `servicedesk.agent`. | RequestTest, PlacingTest | backend-engineer | Mitigated |

## 7. Invisible by default checklist

- [x] New routes, downloads and links carry no-index headers (set for every answer).
- [x] No third-party requests, no external fonts, scripts or embeds.
- [x] No product name, version or framework exposed before login, and none to accounts of the portal.
- [x] Tokens never logged, never in referrer, never in outbound URLs.

## 8. Residual risks and decisions

| Risk | Why accepted | Accepted by | Review date |
|---|---|---|---|
| SD-1. Whoever reads the mailbox of a contact can take the invitation, and later the account by "Forgot password". | The same holds for every account of the program. Conditions, both built: one use and 7 days, the person who invited is told when an invitation is accepted, and the second factor is offered on the first page. A company can ask for it. | Security review 29.12.2026, confirmation of the product owner open | 31.01.2027 |
| SD-2. The second factor is offered to contacts, not required. | Decision of the owner; a company can require it. | Product owner, 29.12.2026 | 31.01.2027 |
| SD-3. Who may see the project of the requests sees the tasks with their titles, without a right of the service desk. | That is what a project is; the page says so where the project is chosen, and the guide recommends a project of its own for requests. The task of a request only the requester may see is called "Request R-1042". Who opens the request with the rights of the service desk reads the subject there. | Security review 29.12.2026, confirmation of the product owner open | 31.01.2027 |
| SD-4. Without a scanner nobody looks into a file. | A scanner cannot be part of plain hosting. Staff read "not scanned" before they open it, few types of files are taken, and a download is always an attachment. | Security review 29.12.2026, confirmation of the product owner open | 31.01.2027 |
| SD-5. Texts of messages are stored readable in the database. | As notes of tasks today; the search needs them (S-1979). For 1.0, with encrypted disks and backups as a condition of the installation, removal of single texts, and S-1982. | Security review 29.12.2026, confirmation of the product owner open | 31.01.2027 |
| SD-6. The number of a request tells a customer how many requests the company gets. | Accepted: a number of its own for each customer would be mistaken on the phone. | Security review 30.12.2026, confirmation of the product owner open | 31.01.2027 |
| SD-7. A rule that uses the title of a task (`task.title`) sends the subject of a customer out, by mail or webhook. The number of a request, the name of the customer, the kind and the priority can go out the same way, also of a private request. | Accepted: who writes rules decides what they send. The page of the rule says so where the title is chosen. The title of a private request tells nothing. | Security review 30.12.2026, confirmation of the product owner open | 31.01.2027 |
| SD-8. Repaired with version 3: answers to a request only the requester may see fill no own field of the task. Fields that were filled before stay until the person is erased. | | Closed | |
| SD-9. After an erasure these stay. Words of the company: replies of staff, notes and comments. The subject: in time that was handed in, so on service reports and invoices; in a timer that runs; in a title somebody changed; in tasks a rule made with `{task.title}` or that were copied; in tasks that were replaced before version 3; in the log of an automation for up to 90 days, one that waits until it ends. Files somebody copied to a task. Replies of staff in the kept calls of webhooks, encrypted, for up to 30 days, and the copy the other system has. The audit log with the network addresses of the person, and backups. The mails themselves in the mailbox of the company, where the program never deletes; the page says so. An erasure can wait until the files of a mail that is on its way are scanned. Erased by the account, the contact at the customer stays, and with it the wish for no mails. The page names the subject in booked time, the copies of files, the contact, and the replies in which the name stands. | They are records of the company, or of what was done; a program cannot say whom a text means. | Security review 30.12.2026, confirmation of the product owner open | 31.01.2027 |
| SD-10. Repaired with version 3: the page of a request says before the reply when nobody at the customer reads it. | | Closed | |
| SD-11. Who can write in the name of a contact, and has a mail of ours to this contact, adds a text to the request. | Mail proves no sender. The text is marked "by mail", opens nothing, and staff see it. A mail whose sender the mail server doubts waits; that a server checks senders at all is up to the company. | Open: product-owner | 31.01.2027 |
| SD-12. What the mail server says about a sender is believed when it doubts. A server that lets the sender write this header himself could be made to let mails wait. | It only makes a mail wait, it never opens anything. A good result is never trusted alone and never shown. Where a server writes only `Received-SPF`, a forwarded mail that fails there waits as well, although its signature may be good. | Open: product-owner | 31.01.2027 |

## 9. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 29.12.2026 | Initial model, before the code: the questions of E16 and their answers | security-engineer, 29.12.2026: one high, five medium, ten low findings |
| 2 | 29.12.2026 | Repairs of the review: end of access (I-07), accounts that come back, private requests, T-02, R-02, erasure and export (I-08, S-1982), SD-1 and SD-3 to SD-10 | Second review, 30.12.2026: four medium, nine low findings |
| 3 | 30.12.2026 | Repairs of the second review: private requests stay with the account (question 10), the bar follows the contact, erasure with a prospect and in replaced tasks (I-08), right to look at the portal, SD-6 to SD-10 | Open |
| 4 | 30.12.2026 | Mails: mailboxes, requests and answers by mail, unknown senders, loops, mails that come back (S-02, S-05, I-08 to I-11, D-03 to D-06, SD-11, SD-12) | security-engineer, 30.12.2026: one high, four medium, eleven low findings |
| 5 | 30.12.2026 | Repairs of the review of S-2000: a question belongs to the address that was asked (I-12), a private request is asked about only with the account that sent it | security-engineer, 30.12.2026: one medium, six low findings, repaired and looked at again the same day |
| 6 | 30.12.2026 | Drafts of replies by AI (I-13; T-04 in the AI model) | security-engineer, 30.12.2026: one medium, six low findings, repaired and looked at again the same day |
| 7 | 30.12.2026 | Repairs of the review of the mails: questions 3, 6 and 10, S-02, I-08, I-10, D-01, D-03, D-05, D-06, SD-9, SD-11, SD-12 | security-engineer, 30.12.2026: one medium, six low findings, repaired and looked at again the same day |
| 8 | 30.12.2026 | Requests from programs and webhooks of requests (I-14, E-04) | security-engineer, 30.12.2026: one medium, six low findings, repaired and looked at again the same day |
| 9 | 30.12.2026 | Repairs of the review of versions 5 to 8: question 10, S-02, D-01, I-10, I-13, I-14, E-04, SD-7, SD-9 | security-engineer, 30.12.2026: one medium, six low findings, repaired and looked at again the same day |
| 10 | 30.12.2026 | Sorting of requests by AI (I-15; T-05 in the AI model) | security-engineer, 30.12.2026: two low findings (a call no key opens, a reason made of a removed text), repaired |
