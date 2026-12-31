# Release notes 0.35.0 „Lavanda“

Status: finished on 31.12.2026, published on 31.12.2026.

0.35 is about seeing the whole of the work: from the request of a customer, over the project, to a product several teams build. It is named after lavender, which is picked with patience and keeps its scent for long. The release also holds everything of 0.30 to 0.34.

## What is new in 0.35

| Area                      | Content                                                                                                                                                                                                                                           |
| ------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Requests of customers     | **Service desk** (Business edition): your customers send requests in a portal of their own and read the answers there. Your team works on them as tasks, with queues, search, internal notes and hours of service. Accounts of customers are free |
| Requests by e-mail        | A customer writes to your support address, the request is there, and an answer by e-mail lands in the same place. Mails of unknown senders wait until somebody looks at them                                                                      |
| Nobody is forgotten       | A rule gives requests out in turn, by skill or to the person in charge of the customer, and hands them on before the promised time is over. When somebody is away, the deputy takes over what is urgent                                           |
| Reminders to customers    | When a customer does not answer, a rule reminds them. If your company allows it, the rule later closes the request with a notice, and an answer within the days you set opens it again                                                            |
| AI in the service desk    | A draft of the reply, which you read, change and send yourself (Business edition, with AI). For a new request it proposes kind, queue and priority, or a rule sets them where you allow it. You can take that back                                |
| Satisfaction              | If you turn it on, the customer is asked a day after a request was closed: one of five steps, and a comment if they like. You see the share of satisfied customers and their comments, never by employee                                          |
| Targets met               | How often you kept to the time you promised, for each customer and contract, with the late requests and a file                                                                                                                                    |
| Time on a request         | You enter the minutes right on the request, and they go into the service report and the invoice                                                                                                                                                   |
| Hours of a contract       | Ten hours of support a month? Each request shows how many are left, and a rule tells you before they are used up                                                                                                                                  |
| Products                  | One product gathers the projects of several teams (Business edition): goals, initiatives, a roadmap, releases with notes, one backlog, and the open work beside the time the team has                                                             |
| Ideas                     | Colleagues propose and vote, and if you like, customers do so in the portal. Each idea says which customer asked for it. A good one becomes a task with one click, and the answer goes to those who asked                                         |
| A roadmap for a customer  | A link with a preview before you send it. Outside, only what you marked is seen                                                                                                                                                                   |
| Plan and actual           | At the top of a project: how many hours and how much money went of what was planned, and what is left. With **Controlling** (Business edition) also what the project will cost in the end                                                         |
| Health of a project       | You say when a project turns amber or red: hours, money, margin or lateness. The reason stands beside the light                                                                                                                                   |
| Not known, and why        | Beside a figure that is not known you read how it is counted, what is missing and where to add it                                                                                                                                                 |
| Utilization               | How much of your time you entered and how much went to customers. At first everybody sees only their own; the company decides whether teams or single people are shown, and everybody is told                                                     |
| Who works when            | Plan hours of people on work packages and see by week who has too much and who has time left (Business edition, module **Planning**)                                                                                                              |
| Revenue                   | What is invoiced, what can be invoiced today and what will probably come in the next six months (Business edition)                                                                                                                                |
| Own dashboard and reports | Put together the figures you look at every day, and share the page: everybody sees only what they may. Reports are saved as spreadsheet or PDF, or come by e-mail on Monday morning (Business edition)                                            |
| Second look               | A quote or an invoice from an amount you set goes on only after somebody else has looked at it and approved it                                                                                                                                    |
| Approvals                 | In several steps, with a deputy, and with a customer who says yes by a link or in the portal. A step in the workflow of a task can wait for an approval too (Business edition)                                                                    |
| Rules                     | They now follow quotes, projects, invoices and absences too. You can try a rule on something that really happened, and one page says what all rules did                                                                                           |
| Assistant                 | On every page, with a button or Ctrl and J (Business edition, with AI). You type what you want or give it a document, and get a filled form to check and save                                                                                     |
| What is what              | Request or task, credit note or cancellation? A question mark beside the title says what belongs there, and **Help** has a guide along the way of your work                                                                                       |
| Quotes                    | The customer gets exactly what you saw. When the address, the tax or the amount changed meanwhile, the program stops and says what is different                                                                                                   |
| Installing and updating   | The program is installed on a page, without a command line. New versions and security notices stand under **Updates**, and on plain hosting you can update from there                                                                             |
| Sign-in                   | A company can allow sign-in only from its own networks, for example from the office                                                                                                                                                               |

## Before you update

- **Security:** this release closes a hole in the writing of PDF documents that earlier versions have too. Update soon.
- Make a backup first and copy it off the server. Issued documents and approved time stay as they are.
- **Waiting e-mails:** let the queue run empty before you begin.
- **Word templates:** a template with hidden text, or with text in a header that is switched off, is no longer taken. Open your templates and delete such text.
- **Approvals:** answer what waits before you update. Afterwards it can still be approved, but a rule that waits for the answer will not know what it was about.
- **Budgets:** look through budgets of 1,666 hours and more and those of 100,000,000 and more. An amount with too many digits could be stored in the wrong unit before.
- **Hours at an agreed price:** an invoice from time leaves them out now, because they are invoiced with the contract. If you want to charge such hours on top, write the line yourself. An open draft from before that still holds them now shows a warning: discard it and make a new one.
- **Docker:** with this release, copy the folders `deploy/docker` and `deploy/edge` too, then run `docker compose up -d`. The repaired web server, database, cache and virus scanner come only with them. On a server with one processor, first put `APP_CPUS=1` and `DB_CPUS=1` into `.env`.
- **IPv6:** before you publish an AAAA record, every company that limits sign-in to its own networks has to add its IPv6 network. Otherwise its whole office is shut out.
- **Plain hosting:** you still move to this release by hand, as before. The button **Update now** is there from the next update on, with MySQL, MariaDB or SQLite. A SQLite file in the folder `database` has to be moved to `storage` until then.
- If you come from 0.29, also read the notes of 0.30 below; from 0.16 or later, all from 0.17 on. This update holds all of them.

## After the update

- **New modules:** Service desk, Products, Controlling and Planning rest until an administrator switches them on under **Admin** > **Modules**.
- **Rules:** open the list of rules. A rule on a schedule whose owner has left now stops; switch it on and it becomes yours. A rule with a price the program cannot read is marked: open it and save it again. Project leads no longer see what older versions of a rule did.
- **Going back:** when you update on the page in future, you can go back for 24 hours. That deletes everything entered after the update, in all companies on that server, while sent e-mails stay sent. During this time an encrypted copy of the data and its key lie on the same disk. When all is well, delete the way back.
- **New versions:** if you switch the check on and nothing new comes for 14 days, the page says so. That is no fault of your server.
- **The line of the maker** at the foot of the pages can be hidden only with the Enterprise edition or the add-on for your own brand.
