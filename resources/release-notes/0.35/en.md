# Release notes 0.35.0 „Lavanda“

Status: in preparation, not released yet.

0.35 is about seeing the whole of the work: from the request of a customer, over the project, to a product several teams build. It is named after lavender, which is picked with patience and keeps its scent for long. The release also holds everything of 0.30 to 0.34.

## What is new in 0.35

| Area                     | Content                                                                                                                                                                                                                                           |
| ------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Requests of customers    | **Service desk** (Business edition): your customers send requests in a portal of their own and read the answers there. Your team works on them as tasks, with queues, search, internal notes and hours of service. Accounts of customers are free |
| Time on a request        | You enter the minutes right on the request, and they go into the service report and the invoice                                                                                                                                                   |
| Products                 | One product gathers the projects of several teams (Business edition): goals, initiatives, a roadmap, releases with notes and one backlog                                                                                                          |
| Ideas                    | Colleagues propose and vote, and each idea says which customer asked for it. A good one becomes a task with one click, and the answer goes to those who asked                                                                                     |
| A roadmap for a customer | A link with a preview before you send it. Outside, only what you marked is seen                                                                                                                                                                   |
| Plan and actual          | At the top of a project: how many hours and how much money went of what was planned, and what is left. With **Controlling** (Business edition) also what the project will cost in the end                                                         |
| Utilization              | How much of your time you entered and how much went to customers. At first everybody sees only their own; the company decides whether teams are shown too, and everybody is told                                                                  |
| Second look              | A quote or an invoice from an amount you set goes on only after somebody else has looked at it and approved it                                                                                                                                    |
| Rules                    | They now follow quotes, projects, invoices and absences too. You can try a rule on something that really happened, and one page says what all rules did                                                                                           |
| Assistant                | On every page, with a button or Ctrl and J (Business edition, with AI). You type what you want or give it a document, and get a filled form to check and save                                                                                     |
| Quotes                   | The customer gets exactly what you saw. When the address, the tax or the amount changed meanwhile, the program stops and says what is different                                                                                                   |
| Installing and updating  | The program is installed on a page, without a command line. New versions and security notices stand under **Updates**, and on plain hosting you can update from there                                                                             |
| Sign-in                  | A company can allow sign-in only from its own networks, for example from the office                                                                                                                                                               |

## Before you update

- Make a backup first and copy it off the server. Issued documents and approved time stay as they are.
- **Waiting e-mails:** let the queue run empty before you begin.
- **Word templates:** a template with hidden text, or with text in a header that is switched off, is no longer taken. Open your templates and delete such text.
- **Docker:** with this release, copy the folders `deploy/docker` and `deploy/edge` too, then run `docker compose up -d`. The repaired web server, database and cache come only with them. On a server with one processor, first put `APP_CPUS=1` and `DB_CPUS=1` into `.env`.
- **IPv6:** before you publish an AAAA record, every company that limits sign-in to its own networks has to add its IPv6 network. Otherwise its whole office is shut out.
- **Plain hosting:** you still move to this release by hand, as before. The button **Update now** is there from the next update on, with MySQL, MariaDB or SQLite. A SQLite file in the folder `database` has to be moved to `storage` until then.
- If you come from 0.29, also read the notes of 0.30 below; from 0.16 or later, all from 0.17 on. This update holds all of them.

## After the update

- **New modules:** Service desk, Products and Controlling rest until an administrator switches them on under **Admin** > **Modules**.
- **Budgets:** look through budgets of 1,666 hours and more and those of 100,000,000 and more. An amount with too many digits could be stored in the wrong unit before.
- **Rules:** open the list of rules. A rule on a schedule whose owner has left now stops; switch it on and it becomes yours. A rule with a price the program cannot read is marked: open it and save it again.
- **Approvals:** what was asked before the update can still be approved, but a rule that waits for the answer will not know what it was about. Project leads no longer see what older versions of a rule did.
- **Going back:** when you update on the page in future, you can go back for 24 hours. That deletes everything entered after the update, in all companies on that server, while sent e-mails stay sent. During this time an encrypted copy of the data and its key lie on the same disk. When all is well, delete the way back.
- **New versions:** if you switch the check on and nothing new comes for 14 days, the page says so. That is no fault of your server.
- **The line of the maker** at the foot of the pages can be hidden only with the Enterprise edition or the add-on for your own brand.
