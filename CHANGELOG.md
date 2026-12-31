# Changelog

All notable changes of Projektrack are recorded here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). Versions follow [Semantic Versioning](https://semver.org/).

Release notes for users: `resources/release-notes/`.

## [Unreleased]

### Changed

- The search stands in the middle of the bar above the page, from small tablets on; a phone keeps the magnifier. The menu has no second one (S-2126).
- A wide logo has a line of its own in the menu, and the whole name stands below it. A dark logo with a transparent ground gets the light background by itself when it is chosen (S-2125).
- Fewer questions for a code: signing in with a code, a recovery code or a passkey opens the protected pages for the period of the company, as a confirmation does. After one issued invoice, or one invited person with roles that touch neither money nor security, the same action asks nothing more for 5 minutes; the audit log names each. Everything else asks as before; right after signing in that includes the page Security of the own settings, the data of a person, approving a service report and the second look at an invoice or quote (S-2150).
- A sign-in through another provider that is answered after somebody else signed in is refused (S-2150). Issuing is limited to 30 invoices a minute.
- The neutral mark before sign-in and in the browser tab has two tones and even gaps.
- "What is new" also lists 0.31 to 0.34, which were published inside 0.35.0, and says of every version when it was published.

## [0.35.0] „Lavanda“ - 2026-12-31

Follows 0.29.0 and carries 0.30.0 to 0.34.0.

### Added

- Products (Business edition, new module): a product gathers projects of several teams under one name and one person, counts in points, sizes, hours or tasks, and can be closed and opened again. A project works for one product (S-1932, S-1939). REST: `GET` and `POST /api/v1/products`, `GET` and `PUT /api/v1/products/{product}`, `PUT /api/v1/products/{product}/closed` and `/projects`, `GET /api/v1/products/{product}/tasks`.
- Releases of a product with tasks and epics of several projects. A release that goes out asks where open tasks go and keeps how it stood; it can be opened again the same day, or dropped (S-1933, S-2067). REST: `/api/v1/products/{product}/releases`, `PUT .../releases/{release}/tasks`, `PUT` and `DELETE .../released` and `.../dropped`.
- The work of a release from day to day, all work and finished work, what is left, a table, and an estimated end from the pace of the last four weeks (S-1943). REST: `GET .../releases/{release}/progress`.
- Notes of a release made from its finished tasks, for each language of the company, in versions; with AI, where it is on, as a proposal a person takes over (S-2065). REST: `GET` and `PUT .../releases/{release}/notes`, `POST .../notes/proposal` and `.../notes/published`.
- Initiatives, which gather epics and tasks of several projects, with days, a person and 90 days to take a deletion back (S-2063). REST: `/api/v1/products/{product}/initiatives`, `PUT .../items`, `.../place`, `.../outside`.
- Goals of a product in two levels; the progress is counted from the work of their initiatives, and a closed goal keeps it (S-2061). REST: `/api/v1/products/{product}/goals`, `PUT .../goals/{goal}/closed`.
- A roadmap of one product or of all, over months and quarters, and as now, next and later in lanes, with mouse, finger and keyboard (S-1934, S-1935). REST: `GET /api/v1/products/roadmap`.
- A roadmap to read by a link: only what is marked for outside, with the fields that were chosen, an end and a password on wish, after a preview of the very page (S-1937). REST: `/api/v1/products/roadmap/shares`, `POST .../shares/preview`, `DELETE .../shares/{share}`.
- One backlog over all projects of a product, in one order, with the state of each task (new, in talks, ready), and the way to take the order over into the projects (S-1938). REST: `GET /api/v1/products/{product}/backlog`, `GET`, `PUT` and `DELETE .../backlog/order`, `PUT .../backlog/{issue}/place` and `/refinement`.
- Ideas of a product with votes, files, similar ideas while typing and the customers who asked. An answer goes to colleagues in the program and by mail to the contacts that are chosen (S-1941, S-2072). An idea becomes a task, an epic or an initiative, and both show each other (S-2073). REST: `/api/v1/products/{product}/ideas`, `GET .../ideas/similar`, `/contacts` and `.../ideas/{idea}/audience`, `POST` and `DELETE .../vote`, `PUT .../state`, `POST`, `PUT` and `DELETE .../work`.
- Contacts of a customer send ideas for a product in the portal, follow state and answer, and support ideas that are shown to all customers under a title written for outside. Off for each product until it is switched on (S-2071). REST: `PUT /api/v1/products/{product}/portal`, `PUT .../ideas/{idea}/outside`.
- The open work of a release beside the time the team has: in hours with the share each person has for it, or in points and tasks as the number of sprints. Absences count only as an average of the team (S-1942). REST: `GET` and `PUT /api/v1/products/{product}/releases/{release}/time`.
- One guide that says what is what, along the way of the work, with a place in the help; a question mark beside the title of the main pages with what belongs there and what it is not; one sentence in empty lists and at choices that are easily mixed up (S-2115 to S-2117).

### Fixed

- Sprints: the burndown of a running sprint counts a deleted task on the days it was still there, and a task that was created in the middle of the sprint only from its day on. Until now both changed days that were over. The burndown of closed sprints stays as it was kept (S-1943).
- Sprints and releases: a task that becomes a sub-task or an epic leaves from that day on, and no longer from the days before.
- Tasks: when a deleted task comes back without its epic, sprint or release, its history says so.
- Tasks on PostgreSQL: the order in lists and on boards no longer depends on the language of the database.
- Report signatures: a link to a customer can be withdrawn also when the license has ended.
- Dunning: the page with the levels stayed empty and opens again.
- The dashboard opens faster when many invoices are overdue.
- Users, reports of a project, boards and timelines of tasks and the utilization of teams open faster with many people, tasks and hours. The update builds one new index on the time entries.

### Security

- The library that writes PDF files is updated to 8.4.0, which closes published security holes. One of them also reached earlier versions of Projektrack: a text in a document could make the server ask an address of the writer's choice. Update soon.

### Upgrade notes

- Let the queue of e-mails run empty before the update, and answer approvals of rules that wait. An approval asked for before the update gives its rule an empty subject.
- Docker: copy `deploy/docker/` and `deploy/edge/` as well. Who uses the profile `scan` gets a scanner that can refresh its signatures only with them.
- Look through budgets of 100,000 minutes (1,666 hours) and more, and of 100,000,000.00 and more: an amount with too many digits could be stored in the wrong unit.
- Word templates with hidden text are refused; delete that text before.
- A rule on a schedule whose owner has left stops until somebody switches it on. Project leads no longer see runs of older versions of a rule.
- An invoice from time leaves out hours on a contract with an agreed price. If such hours were invoiced on purpose, write the line by hand.
- Look through the open drafts of invoices: one from an older version can still hold hours of an agreed price and now shows a warning; discard it and make a new one. A draft from a service report with such hours is refused.
- `POST /api/v1/approvals/{approval}` needs `seen` in every answer.
- With the update on the page, from the next release on: going back deletes everything entered since in all companies of the installation, e-mails stay sent. It is possible for 24 hours; during that time an encrypted copy and its key lie on the same disk. A SQLite file in `database/` has to be moved to `storage/` first.
- Hiding the line of the maker needs the Enterprise edition or the add-on `white_label`.

## [0.34.0] „Kantarion“ - not released separately (included in 0.35.0)

### Added

- Plan and actual of a whole project at the top of its page: approved hours of the planned ones, percent complete, cost, income and margin for who may see them, with what is missing named instead of guessed (S-1917). Expenses nobody passes on count as cost from a day the company sets.
- Earned value and forecast of a project (Business edition, new module Controlling): earned value, cost and time index, hours and cost at completion, in hours only for who may not see cost (S-1918). REST: `GET /api/v1/controlling/projects/{project}/earned-value`.
- The own utilization: how much of the available time was booked and how much of it went to customers (S-1919). REST: `GET /api/v1/timesheets/utilization`.
- The utilization of departments and of the company for the last twelve finished months, in whole percent, with a target and only with enough people. It starts switched off: a company decides on one page whether teams or single people are shown, everybody in it is told, and a look at a single person is written down and shown to that person (S-2036, S-2037). REST: `GET /api/v1/timesheets/utilization/teams` and `/looks`, `PUT /api/v1/timesheets/utilization/targets`, `GET` and `PUT /api/v1/timesheets/privacy`.
- One list of all figures of projects and time with unit, meaning and formula, to read by project, customer, person or month (S-2044, S-2046). REST: `GET /api/v1/figures` and `/figures/values`.
- The first and the last day of a person in the company; hours to work count between them in the team calendar, in sprints and in the utilization. Overtime counts as before (S-2034).
- One place that adds amounts of several currencies, each converted once with its rate (S-2033).
- Revenue (Business edition): what was invoiced, what is approved and on no invoice, and about how much is handed in, by customer, project and month, down to the work package (S-1920). REST: `GET /api/v1/controlling/revenue`.
- Expected revenue of the next six months from approved hours, recurring invoices, planned hours and the rest of agreed prices, each part by itself, with what has no month or value named beside it (S-2032). REST: `GET /api/v1/controlling/revenue/forecast`.
- Own dashboards beside the start page, from up to 12 cards as number, chart or table (Business edition, S-2048). They can be shared with everybody, departments or people: only the cards go along, each figure is counted for who looks (S-1922). REST: `/api/v1/controlling/dashboards`, `.../{dashboard}/shares`, `/beside` and `/copy`.
- Four reports as spreadsheet with real numbers and as PDF: hours by project, margin by customer, utilization by month, value of the work by month (Business edition, S-2049). They can come by mail on a schedule, for each person with the own rights (S-1924). REST: `GET /api/v1/controlling/reports`, `/{report}` and `/{report}/file`, `/api/v1/controlling/schedules`. The scheduler runs `projektrack:controlling:reports` every minute.
- Planned hours of people on work packages, firm or tentative, and the hours people have against the hours planned for them, for 13 weeks or 12 months (Business edition, new module Planning, S-1925, S-1926). REST: `/api/v1/planning/allocations`, `GET .../allocations/preview`, `GET /api/v1/planning/capacity`.
- Rules for the light of a project, for the company or for one project: hours, budget of money, margin, late milestones and packages, and the cost at completion. The page says which rule turned it (S-1921). REST: `GET` and `PUT /api/v1/projects/health-rules` and `/projects/{project}/health-rules`.
- Beside a figure that is not known, how it is counted and what is missing, with a way there (S-2045). REST: `GET /api/v1/projects/{project}/figures/explained`.

### Changed

- The chart of the last months on the start page takes credit notes and cancellations off, in the month they were issued (S-2047).
- The note of a status report on later changes names only what is different in the end; an entry that was emptied and entered again is none. Sealed reports stay as they are (S-2041).

### Fixed

- An invoice from time also took hours on a contract with an agreed price, so they could be charged twice. They are left out, and the draft says how many. A draft warns when corrected hours are taken off an invoice that has a credit note already (S-1920).

## [0.33.0] „Različak“ - not released separately (included in 0.35.0)

### Added

- A second look: from an amount the company sets, a quote goes out and an invoice, a cancellation or a credit note is issued only after a second person approved it. Nobody approves what they wrote or changed. Off until an amount is set (S-1890, S-1891). REST: `POST /api/v1/quotes/{quote}/looks`, `POST /api/v1/invoices/{invoice}/looks`, each with `/{look}` for the answer, which an app cannot give.
- Rules for quotes, for projects and own fields of tasks, for drafts and cancellations of invoices, for absences and for approved time, and three conditions for every rule: when it happened, the role of who did it, and the contract of the project (S-1885 to S-1888).
- Advanced automation (Business edition): keep a value for later steps, go on after a decided approval, and draft a quote (S-1889, S-1892).
- Rules of the company can run as a service account that belongs to nobody. It cannot sign in, needs no license and has only the roles it was given (Business edition, S-2006). REST: `/api/v1/automation-accounts`, `PUT /api/v1/automation/{rule}/runs-as`.
- One log of what all rules did, and a rule tried on something that happened in the last 30 days, with the value each condition found (S-2013, S-2015). REST: `GET /api/v1/automation/runs` and `/events`, `POST /api/v1/automation/try/count`.
- Approvals of rules in up to five steps, one after the other or side by side, where one yes is enough or everybody has to agree; a change of what goes out begins them anew (Business edition, S-1909). A deputy answers for who is away, where the company allows it (S-2001). REST: `GET` and `POST /api/v1/approvals/{approval}`.
- Contacts of a customer approve by a link of their own or in the portal. They read only the question, and the answer is kept with name, time and the text that was shown (Business edition, S-2000).
- A step of a workflow can need an approval; the task offers **Ask for approval** and moves after the last yes. A ready workflow and rule for changes come with it (Business edition, S-1915). REST: `POST /api/v1/tasks/{issue}/approval`.
- Requests are given out by a rule in turn or to the least busy, by skill, or to the person in charge of the customer (S-1910, S-2002), and handed on before a target is missed or when nobody has taken them (S-1911).
- The deputy gets the urgent requests of who is away and new ones for them; back again, the person takes them back in one click (S-1914). REST: `GET` and `POST /api/v1/service-desk/handovers`.
- Hours planned for a whole contract, for each month, each quarter or in all, used up by its requests and read on them; a rule can start when they run low (S-1908).
- AI drafts the reply to a request in the language of the customer; a person reads, changes and sends it. Off until it is switched on (S-2004). REST: `POST /api/v1/service-desk/requests/{item}/draft`.
- Requests in the history of a customer (S-1916).
- How many targets were met, by customer and contract, with the late requests and a file, and without figures by person (S-1907). REST: `GET /api/v1/service-desk/reports/targets` and `/export`.
- Customers are asked a day after a request was closed how satisfied they are, in five steps and with a comment, by a link or in the portal. An answer counts only when the button is pressed and can be changed for 14 days; each person is asked at most once in 30 days, and not when a rule closed the request because of silence. Off until it is switched on, for all or for some kinds of requests (S-1906).
- How satisfied customers are, by month, customer and kind of request, with the comments, without a percentage for fewer than 10 answers, and never by person (S-2005). REST: `GET /api/v1/service-desk/reports/satisfaction` and `/export`.
- AI proposes kind, queue and priority of a new request out of those of the company; a person accepts or changes them. A rule can ask for the proposal, or set the values by itself where its owner may let AI work so; it never replaces a kind or a queue that somebody chose, and it can be undone (S-1913). REST: `POST`, `PUT` and `DELETE /api/v1/service-desk/requests/{item}/sort`, `POST .../sort/undo`.
- Rules remind a customer who does not answer, after working days of the service times. Where the company allows it, they close a request that was reminded with a notice; an answer within the days for that opens it again, later it becomes a new one (S-2003).

### Changed

- Removing the contact of a customer also takes the name and the address out of rules, their runs and approvals; an approval is deleted a year after its answer (S-1783, S-1889).
- Runs of a rule are shown by the rule as it was then, so project leads do not see those of older versions they could not have read. An approval asked for before the update gives rules an empty subject (S-1889, S-2013).

## [0.32.0] „Kamilica“ - not released separately (included in 0.35.0)

### Added

- Service desk with a portal for customers (Business edition, new module). Contacts of a customer get a free account, send requests with forms of the kind they choose, add files, and read and answer their own requests, or all of the customer where that is allowed (S-1893 to S-1895, S-1970, S-1973 to S-1975, S-1981, S-1990). REST: `GET /api/v1/service-desk/customers/{company}`, `POST .../contacts/{contact}`, `PATCH` and `DELETE .../accounts/{account}`, `GET` and `PUT /api/v1/service-desk/settings`, `/settings/kinds`, `PUT .../settings/statuses`.
- A request is worked on as a task, with internal notes and replies the customer reads. The company says in which project and work package the requests of a customer land (S-1896, S-1971, S-1993, S-1994). REST: `GET /api/v1/service-desk/requests/{item}`, `POST .../messages`, `.../place`, `.../files/{file}/task`, `PUT /api/v1/service-desk/customers/{company}/place`.
- Queues, taking a request, going through a queue with the keyboard, entering a request after a call, search, kept views and an export (S-1897, S-1972, S-1979). REST: `GET` and `POST /api/v1/service-desk/requests`, `GET .../requests/export`, `POST .../requests/{item}/take`, `/api/v1/service-desk/queues`.
- Hours of service with time zone and public holidays, and targets for the first reply and the solution by priority, for all, for a customer or for a contract, with the time left, a warning and a miss (S-1899, S-1900). REST: `/api/v1/service-desk/settings/hours`, `/settings/targets`. The scheduler runs `projektrack:servicedesk:clocks` every minute.
- Time booked on a request goes to the work package, the service report and the invoice (S-1905). REST: `POST /api/v1/service-desk/requests/{item}/time`.
- Customers say in the portal that a request is solved, or not (S-1996).
- The data of a contact from the portal in the file for that person, and its removal, also with an outside person or a prospect whose time is over (S-1982).
- Requests by mail: up to 5 mailboxes, read every 5 minutes; the mail of a contact becomes a request, and an answer goes to its request with its files. Mails of unknown senders wait for a person, with a block and a log; two programs that answer each other are stopped (S-1901, S-1902, S-1976, S-1977, S-1999). REST: `GET /api/v1/service-desk/mailboxes`, `/api/v1/service-desk/mails`, `POST .../requests/{item}/mails/confirm`. The scheduler runs `projektrack:service-desk:mails`.
- Limits for the portal and for mails, set by the company, and half of the storage at most for files of customers. Nothing is lost: the text stays in the form, mails wait (S-1992).
- Staff and customers keep reading requests when the license has ended; nothing new can be sent, and mails stay in the mailbox (S-1998).
- The first steps of the service desk on one page, a sample that can be removed again, and help in the portal (S-1988). REST: `GET /api/v1/service-desk/start`, `POST` and `DELETE .../start/sample`, `PUT .../start/steps/{step}`.
- Programs report requests through the API, once for each key, and webhooks tell when a request was created, answered, solved or missed its target (S-1991). REST: `GET /api/v1/service-desk/kinds`, `POST /api/v1/service-desk/requests`.

## [0.31.0] „Visibaba“ - not released separately (included in 0.35.0)

### Added

- Installing on a page, without a command line: a code from a file, the checks of the server, database, mail, tables, the key for backups, the scheduler and the company. The page then closes for good (S-1874, S-1875).
- New versions and security notices from a list the maker signed, off until an administrator switches it on; the request says nothing about the installation. A release is checked before it is used (S-1876, S-1877). `php artisan projektrack:update:check`; setting `RELEASE_LIST_URL`.
- The update on the page for plain hosting with MariaDB, MySQL or SQLite. When a step fails, the version before runs again with its data; for 24 hours one can go back by hand, which deletes everything entered since (S-1878 to S-1880). `php artisan projektrack:update:back`.
- A new key of the application while people work: `php artisan projektrack:key:rotate` writes every encrypted value and the hashes of bank accounts anew (S-1881, S-1882).
- Sign-in only from the networks of the company, for people, guests and apps, not for customers in the portal. Way out for the operator: `SIGN_IN_ADDRESSES=off` (S-1883). REST: `GET` and `PUT /api/v1/sign-in-networks`.
- Own addresses for help, legal notice, privacy and terms. With the Enterprise edition or the add-on for the own brand, the line of the maker can be hidden (S-1884).
- What so far only the pages could do, by API: projects, members, work packages and the plan as a file (S-1867, S-1868); months, corrections, comments, files and watching of tasks (S-1869); settings, brand, languages, own account, notifications, system check, license, bank accounts, statements, exports and more (S-1870 to S-1873). REST: `POST /api/v1/projects`, `/projects/{project}/members`, `/work-packages`, `/kickoff`, `/plan/export`; `/api/v1/timesheets/periods`, `POST /api/v1/timesheets/entries/{entry}/corrections`; `PUT /api/v1/tasks/{issue}/watch`; `PUT /api/v1/settings/{component}`, `/api/v1/brand`, `/languages`, `/me`, `/notifications`, `/doctor`, `/license`; `POST /api/v1/bank/accounts`, `GET /api/v1/invoices/accounting/export`, `GET /api/v1/invoices/{invoice}/xml`, `GET /api/v1/absences/overtime/export`, `DELETE /api/v1/users/{user}`.
- Docker: limits of memory, processors and processes for each part, images named by digest, IPv6 with the file `compose.ipv6.yaml`, and `setup.sh --release`, which checks the signature of the image (S-1949, S-1950).

### Changed

- Docker: the database and the cache run without any right and cannot write to their file system. The repaired web server, database and cache come only with the files of each release, so `deploy/docker/` and `deploy/edge/` are copied after every update (S-1949).
- A Word template with hidden text, or with text in a header or footer that is switched off, is refused (S-1947).

### Fixed

- A price in the step of a rule that drafts an invoice, and a budget, are read as the person writes amounts. What cannot be read is refused; a rule from before with such a price is marked and drafts nothing until it is saved again (S-1944).
- A quote goes out only as it was seen: when the customer, the data of the company, the tax or the total changed meanwhile, nothing is sent and the page names what changed. An answer counts for the version that was looked at. An invoice from a quote says when the tax differs (S-1946).
- A Word report keeps its links to places in the document, and holds only what the document leads to (S-1947).
- After a change of `APP_KEY` by hand, bank accounts and remembered payers were no longer found; `projektrack:key:rotate --values-only` repairs it (S-1882).

### Security

- A report from a Word template gave out text, headers, pictures and links that no page shows, also from a template saved before. They are left out now (S-1947).
- Limits by address count a network of /64 over IPv6 as one visitor, so the limit of wrong passwords cannot be passed with another address each time (S-1950).
- The system check warns when visitors arrive with the address of the gateway of Docker (S-1950).
- The finished Docker stack is looked at from outside before each release, and its images are checked every week (S-1949, S-1951).

## [0.30.0] „Đurđevak“ - 2026-12-28

### Added

- The assistant on every page (Business edition, was the command window): a button and Ctrl or Cmd and J. It fills forms for tasks, customers, projects, time, expenses, absences and drafts of quotes and invoices, up to 20 from one command, and a person confirms each (S-1861 to S-1863). REST: `POST /api/v1/command-window/proposal` answers with `steps`.
- Documents for the assistant: PDF, Word, spreadsheet, text and contact card. The text is read on the server and shown before it is sent; the person chooses what it is for, and each value names its line. Received e-invoices and lists of customers go to where they are read without AI (S-1864). REST: `GET` and `POST /api/v1/command-window/documents`, `POST /api/v1/command-window/documents/proposal`.
- The data of the own company from an old invoice or a letterhead, filled in on the page of the settings, which the first setup opens (S-1865).
- Photos and scans for the assistant, with a use and a kind of data of their own, for models that read pictures (S-1866). REST: `POST /api/v1/command-window/documents/picture`.

### Fixed

- A photo taken upright on a phone was stored lying on its side, because its note which way is up was lost when the picture was made anew (S-1866).
- Amounts typed by a person were read the English way, so "1.250" became 1.25 without a word. They are read, and shown in the fields, as the person writes amounts. The API still takes a point for decimals.
- Documents and pages from the Docker image wrote amounts, dates and names of languages the English way, because the image did not hold the data of all languages. The build and the system check now look for them.
- The export for the accounting, the profile, the first steps and the page to delete data had lost some of their fields, among them From and To.
- Who only works in projects counted as a Full user of the license, because a project role lets them start rules by hand; now it is a Light user, and a free seat of a Full user covers a Light one (BL-085). The update counts them anew.
- What a rule started by hand did, and why it failed, is told only to who may see its runs; the others learn whether it ran. REST: `log` in `POST /api/v1/automation/{rule}/start` is empty for them.
- An exchange rate of 1000 or more is asked about once before it is saved, and rates stand without a sign between the thousands.
- From testing the pages one by one: adding items to an empty quote and its tax; what waits for approval after a week is sent, and why a time was not taken; status and assignee of a task before its comments on a tablet; filters of the tasks that fold; the budget of a project in money; links to the parts of the settings; the audit log in words; choosing files in the language of the person; a way back from a page that is not there; a wide logo, long names and numbers of reports in tables.
- A draft of a quote is sent only with the value `seen` of what the person saw of it, as an invoice is issued, so a look changed meanwhile is never sealed unseen. REST: `POST /api/v1/quotes/{quote}/send` answers 422 for a draft without `seen`.
- A Word template in which a relation names the properties, the comments or another part that is left out under a name of its own is refused; one that is stored already stops its report with the reason until it is replaced.
- A department that somebody deleted while it was saved takes no people, and a new department takes all people sent with it.
- The copy of a copy of an invoice warns, like a first copy, when its hours were rounded and a cent changed (S-1857).

### Security

- Updated dependencies with published fixes: `egulias/email-validator` 4.0.7 and `nette/utils` 4.1.7. The forms refused such addresses before.

## [0.29.0] „Kadifa“ - 2026-12-28

### Added

- Public holidays of Florida, Illinois, New Jersey, Pennsylvania, Texas and Washington: the days on which the offices of the state close. The page of overtime names the states in which the federal rule counts, and those whose own rules the program does not know (S-1860). REST: `states` in `GET /api/v1/absences/overtime`.
- Departments: people grouped under a name with a lead, to look at the team calendar, the hours of a year and the list of users for one of them; they give nobody a right (S-1855). REST: `/api/v1/departments`, `department_id` in `GET /api/v1/users` and `GET /api/v1/absences/team`, `GET /api/v1/absences/working-time/department`.
- Leave by the hour, where the company switches it on: vacation, personal reasons and time off for overtime from one time to another. The balance shows days and hours, target and overtime follow, and a changed working time shows the vacation before and after (S-1854). REST: `from_time`, `to_time` in `POST /api/v1/absences`, `minutes` beside the half days, `POST /api/v1/absences/working-time/{person}/preview`.
- Looks with a name for the documents of single customers, and for one draft of an invoice or a quote: color, font, size, logo place, header and footer text (S-1853). The look of the draft counts first, then that of the customer, then that of the company; what is printed stays the same, and issued documents keep theirs. REST: `looks` in `GET /api/v1/invoices/design`, `POST`, `PUT` and `DELETE /api/v1/invoices/design/looks`, `PUT /api/v1/invoices/looks/customers/{company}`, `PUT /api/v1/invoices/{invoice}/look`, `PUT /api/v1/quotes/{quote}/look`.
- Own Word templates for service reports: for a customer, a language, both or all. The program writes the rows, groups and sums, so the DOCX file says the same as the PDF, which keeps its look; a sample with invented data shows the result before a report goes out. A template with macros, comments or parts from elsewhere is refused (S-1850). REST: `GET`, `POST` and `DELETE /api/v1/service-reports/templates`, `GET /api/v1/service-reports/templates/{template}/sample` and `/starter/{locale}`.
- Telephone numbers of contacts in the form of Bosnia and Herzegovina, Germany, Austria and the USA; a tap calls them. They stay stored as typed, and the API returns them so (S-1859).
- Public holidays only some places of a German state have: Augsburg, the Catholic places of Bavaria, and the places with Corpus Christi in Saxony and Thuringia, for the company or one person, with the surcharge of a holiday (S-1856).

### Fixed

- Negative amounts in CSV files, such as payments and credits in the accounting export, got an apostrophe before them and were read as text or as 0. They stand as numbers now; formulas are still defused.
- California: from 2027 the holiday of the farmworkers is 10 April and no longer 31 March (S-1860).
- Working copies of files that a stopped process left behind are deleted every hour.
- "Take the tax out of the prices" leaves copied time alone, like time itself: its price comes from the rates (S-1857).
- The DOCX file of a service report marks corrections, names the version, and like the PDF says the hours together also without sums (S-1850).
- A copied or corrected invoice keeps the amount of its time lines to the cent, and its document and e-invoice show them as hours and minutes like the first one; a line is counted anew once its hours, price or discount change (S-1857).
- A control character in the description of time no longer shows as `_x000B_` in the DOCX of a service report.

### Security

- A connected app could add and remove a connection for automation rules and delete a prospect over the API, although their pages ask a person to confirm. Both are closed to apps now.
- Where the leads of the projects decide on the absences of a person, a lead could add that person to a project and then decide on them. Now only places count that somebody gave who may choose members in the whole company; older ones count once they are given again.
- A PDF mailed to the mailbox for supplier invoices could take all the memory of a server and left its file behind, outside of the daily limits. Each company is read with at most 256 MB now, and a file is kept only after it could be read.
- A small PDF made to keep the reader of supplier invoices busy for hours, or to use up the memory of the server, is refused, or its reading ends after 15 seconds. This concerns every version since 0.16.0.

## [0.28.0] „Šeboj“ - 2026-12-26

### Added

- Filters and saved views for the expenses to approve (person, project, only waiting ones), service reports (customer, project, status) and the team calendar (project, view), with "last month" that moves on with the day (S-1852). REST: `month`, `user_id`, `project_id` for expenses, `status`, `company_id`, `project_id`, `month` in `GET /api/v1/service-reports`; the lists `expenses`, `service_reports` and `team_calendar` in `/api/v1/views`.
- Drag a work package to its place in the breakdown, with the mouse or a long press; the new number is said, one press takes the move back, and nothing moves when somebody else changed the order meanwhile (S-1851). REST: `POST /api/v1/projects/{project}/work-packages/{package}/move`, `wbs_seen` in the project.
- Read a changed costing back into the quote: quantity, cost, price and discount of the downloaded XLSX, every change shown with the new total before it counts, and a choice for each line that somebody changed in the quote meanwhile (S-1849). REST: `POST /api/v1/quotes/{quote}/costing`, with `preview` for a trial run.
- The draft of a status report says how much time was added to or taken from older entries after the period had ended, also by moving it to another work package (S-1848). REST: `late_added_minutes`, `late_taken_minutes` and `late_known_from` in the figures of a draft.
- Book time from the search (Ctrl+K) on any page: `0:30 website call` offers the work packages that fit, adds the time to the day and can be taken back (S-1847). REST: `add` in `PUT /api/v1/timesheets/entries` adds to what is there and answers `undo`; sent back with `take_from`, it takes the same time away.
- Carrying leave into the next year lists the days of requests that still wait, leaves them out, and offers the rest for each person when such a request is rejected or cancelled later; it names who came during the year, whose number by hand is replaced and who took too much (S-1846). A carry-over made before this version is only followed up after the next one. REST: `GET /api/v1/absences/carry-over` shows what would be carried and what waits; `POST` takes `people` and answers `waiting`.
- Mailing an invoice to an address that is new for the customer, or was added to a contact in the last 24 hours, asks for a second look, and for the password when it was not entered in the last minutes; the company can have texts and extra files of mailed invoices deleted after a time it chooses, in Germany after 72 to 96 months, elsewhere after 120, counted from the end of the year (S-1845). REST: `confirmed_recipients` in `POST /api/v1/invoices/{invoice}/send` (an unknown address is refused with 422 without it), `GET` and `PUT /api/v1/invoices/retention`.
- A deputy approves time and expenses while an approver is away, where the company switches it on: only what that person may approve, never the own, only while the approved absence runs, and every approval says for whom (S-1844). The leads of a person's projects can be chosen to decide on their absences. REST: `for` in `GET /api/v1/timesheets/approvals` and `GET /api/v1/expenses/approvals`, `project_lead` as `approver_id` in `PUT /api/v1/absences/people/{person}`, `POST /api/v1/absences/{absence}/end-deputy` for somebody who is back early.
- Team calendar for the people of one project and for a whole year, with a row that says how many work on each day (S-1843). REST: `project_id` and `view=year` in `GET /api/v1/absences/team`, with `planned` and `there` for each day.
- Tasks as rows in the week: open a work package, enter time on its tasks or without a task, and add a task by key or words; the work package is always the sum. A work package can no longer be set to less than its tasks have (S-1842). REST: `issue_id` (with the scope `work:write`) and `without_task` in `PUT /api/v1/timesheets/entries`, `tasks` in `GET /api/v1/timesheets/entries` (with `work:read`).
- Plan hours of a job role in a contract, for each month, each quarter or the whole contract; the page of the project shows what is used and left, and the warnings of the contract hold for each period. Planning inside the company, on no document, and nobody is stopped (S-1841). REST: `GET` and `PUT /api/v1/projects/{project}/contracts/{contract}/quotas`.
- Choose what stands in a service report: person, work package, job role and service category, groups, order and language, with the same sums in every file; without the person no name is in the files. The choice can be kept for a customer, and a new version looks like the one before (S-1840). REST: `look` in `POST /api/v1/service-reports`, `GET` and `PUT /api/v1/service-reports/looks/{company}`.
- E-invoices are also checked by the official rules of EN 16931 and XRechnung before they are issued, where the operator runs the KoSIT validator beside Projektrack (`KOSIT_VALIDATOR_URL`, off by default). A refusal is said in words, hints stop nothing, and without an answer the invoice is issued with a note for the company (S-1838). REST: `POST /api/v1/invoices/{invoice}/check`, `official_check` of an invoice.
- Send the approved service reports of a period by e-mail: one mail for each customer and contact with all of its reports as PDF, looked through before it goes; what stays here says why, and the list shows when and to whom a report went (S-1837). It needs the new right "Send service reports": an update gives it to administrators, controllers and project leads, as far as these roles may approve reports; roles you made yourself do not get it. REST: `GET /api/v1/service-reports/mails`, `POST /api/v1/service-reports/send`, `GET /api/v1/service-reports/deliveries`.

### Security

- A reminder with its invoice asks before it goes to an address that is new for the customer, as the invoice does (S-1845). REST: `confirmed_recipients` in `POST /api/v1/dunning` and `POST /api/v1/dunning/notices/{notice}/send`; without it such an address is refused.
- A failed mail of an invoice to an address that is new for the customer goes out again over the API only with `confirmed_recipients` (S-1845).
- Every import reads a spreadsheet by itself now, only its first sheet and from the front to the end. A small file made to take the memory or the time of the server no longer can.
- The audit log says who moved a work package, from where to where.
- The library that reads dates is updated; two advisories were known for the version before.

## [0.27.0] „Jaglac“ - 2026-12-26

### Added

- A company of one person can approve its own time and expenses: a setting that marks each approval in the audit log as made without a second person, and ends by itself when somebody comes who could approve; both are told (S-1822). REST: `own_approval` in `/api/v1/company`, to read it and to switch it off.
- Down payment and final invoice: a percentage or an amount before the work, for a customer, a project or an accepted quote; the final invoice shows the whole, each paid down payment less and what is left. Only for sellers in Bosnia and Herzegovina outside the VAT system so far (S-1823). REST: `/api/v1/invoices/down-payment`, `/api/v1/quotes/{quote}/down-payment`, `down_payments` in `PUT /api/v1/invoices/{invoice}`.
- An invoice names the contract it is for, on the document and in the e-invoice (BT-12); filled in when all of its time is for one contract (S-1824). REST: `contract_number` in `PUT /api/v1/invoices/{invoice}/references`.
- What is wrong with an e-invoice is said in words before it is issued, with the rule of the format and a link to where it is solved: sums, tax and its reason, units, addresses, account (S-1824). REST: `problem_details` in `GET /api/v1/invoices/{invoice}/preview`.
- Hand in a whole month from the calendar, which says before how much goes in and which working days have no time; approvals are filtered by person and month, with their sum (S-1825). REST: `POST /api/v1/timesheets/submissions`, `GET` and `POST /api/v1/timesheets/approvals`, with the new scope `timesheets:approve`.
- A week or a month with an entry that lacks a required description is not handed in, and the message names the days (S-1825).
- A contract can have a budget of money beside the one of hours, with what is used and left, and up to five warnings of its own for both (S-1826). Automations can start from it. REST: `POST` and `PUT /api/v1/projects/{project}/contracts`.
- One service report for a customer over all its projects, or on a person for the inside, with a sum for each project (S-1827). REST: `scope` takes `company` and `person`; new `GET /api/v1/service-reports` and `GET /api/v1/service-reports/{report}/download/{format}`.
- The margin of every contract and work package on the page of the project, in amount and percent, for who may see rates and costs; percent complete is entered in the work package and goes up to the ones above it (S-1828). REST: `GET /api/v1/projects/{project}/figures`, `GET /api/v1/rates/margin`, `percent_complete` in the plan of a work package.
- Service categories in the words of the company, in its order and languages, each with the tax class its invoice lines take (S-1829). REST: `GET` and `PUT /api/v1/projects/categories`.
- The question about another currency of a draft shows the rate, its day and the total before and after; a line whose price was not changed gets back exactly its former price; the page says why a draft keeps its currency (S-1830). REST: `POST /api/v1/invoices/{invoice}/currency-preview`.
- The page of a project says when no hourly rate fits it; the sentence on the order of rates names the rate of one entry and says that cost follows the person (S-1831). REST: `GET /api/v1/rates/rules`, `GET` and `POST /api/v1/rates/exchange`.
- A payment of an expense that was undone stays visible with the expense: day, reference, who, when and why; only the one that stands counts (S-1832). REST: `undone_payments` in `GET /api/v1/expenses/approved`.
- The page of an incoming invoice asks whether an expense of the same amount is the same cost; after a yes only the invoice counts in the result of the period (S-1833). REST: `PUT /api/v1/incoming-invoices/{invoice}/same-cost`.
- Files on a quote: up to 10 go with the email and the link, are named on the document and sealed with the version (S-1835). REST: `GET`, `POST`, `PUT` and `DELETE /api/v1/quotes/{quote}/attachments`.
- Rounding and the minimum of billed time can be set for the company and for a customer, not only on a contract; the nearest one counts, each of the two by itself. A new contract, also one made from a quote, is as the customer (S-1836). REST: `GET` and `PUT /api/v1/projects/rounding` and `/api/v1/projects/rounding/{company}`; `rounding_minutes` and `minimum_minutes` of a contract may be null or left out.
- The history of a customer: quotes, projects, service reports, invoices, payments and reminders in one list, filtered by kind and year, each module by its own rights (S-1834). REST: `GET /api/v1/crm/companies/{company}/history`.
- Invoices in euros of a company with KM count in the result of the period at the rate sealed in them, and the card says so (S-1833).

### Changed

- A new sales rate must be above 0 and a first or last day of a rate before the year 2100; a job role whose name differs only in case or spaces is refused with the name of the one there is. What was saved before stays (S-1831).
- The list of time to approve shows the billed time by the rule that counts now, not by the one of the day it was booked (S-1836).

### Security

- The kind of an uploaded file is judged by the ending of the name it is kept under: before, a very long name could hide the ending of a program.
- A token without `rates:read` no longer gets the hourly rates of contracts with a project.
- The bytes of a file are deleted only when the change that deletes it is final.

## [0.26.0] „Perunika“ - 2026-12-26

### Added

- Sign in and confirm with a passkey: fingerprint, face or PIN of the device instead of the password. A passkey that a password manager can copy to other devices asks for the code as well when the person has set up the app. Mails and the audit log name every new and removed passkey (S-1802).
- Customers: how invoices get there, by e-mail, in a portal of the customer or on paper; an invoice handed over is noted with day and receipt, and the reminders say when no delivery was noted (S-1803). REST: `/api/v1/invoices/{invoice}/handover`.
- Copy a project with its work packages, milestones, links, tasks and the list for the start; all days count from the new start (S-1804). REST: `/api/v1/projects/{project}/copy`.
- A list of points to settle before a project starts (S-1805). REST: `/api/v1/projects/{project}/kickoff`.
- A template keeps the roles a project needs, and asks for the people when it is used (S-1806).
- Every field for a day takes the date in the format and calendar of the person, with a calendar of its own (S-1807).
- Saved views of invoices, quotes, the portfolio and boards: shared if wanted, and with their number on the dashboard; a view of a board brings back rows, colour and cards (S-1808, S-1809). REST: `/api/v1/views`.
- The dashboard shows the last changes in the own projects (S-1810).
- Own fields on work packages and contracts (S-1811, S-1812).
- Skills and languages of a person, and a search in the list of people (S-1813).
- The keys of every page with **?** (S-1814), explanations beside difficult fields (S-1815), a compact display (S-1816), and the help without a network (S-1817).
- Documentation: three tutorials in Bosnian, English and German, walked in a browser before every release, and a guide for developers (S-1818, S-1819).
- Brand: a light background behind the logo on the sidebar, with a preview (S-1820).
- REST: `/api/v1/connections` lists the events a web hook can listen to.

### Changed

- The list of people keeps its less used actions in one menu (S-1813).
- The dashboard and the week of times ask less of the database, with many projects and a long audit log above all.
- An Arabic word inside a Bosnian, English or German page is shown in the font of the program (S-1821).

### Fixed

- A change of the language, the format of dates or the display counts at once on the open page, not only on the next one.
- Sample data could not be removed any more once a sample project had its list for the start (S-1805).
- Own fields of projects: a second save on the page that was still open deleted the field that had just been added, with all its values. In the program since 0.16.
- A copy or a template says what it had no place for, and a project lead without rights over the whole company can copy the own project.
- An invoice to a business in Germany as a plain PDF or on paper gets a warning, because an e-invoice is the rule there (S-1803).

## [0.25.0] „Ljubičica“ - 2026-12-25

### Added

- Admin > Roles: what every role may do, each right with a name, an explanation and a hint why it is risky; all roles side by side; rights given and taken; own roles as a copy of another; the roles in projects (S-1785). REST: `/api/v1/roles`, `/api/v1/project-roles`, with the new scope `core:people` (tokens of 30 days at most).
- The roles service agent and product owner, also in existing companies (S-1785).
- Basics of the company: country, currency, language, time zone and VAT status on one page, the first step of the guided setup (S-1787). REST: `/api/v1/company`.
- Holidays and the usual week of the company on one page, both from a day on, with the next holidays of a region; also a step of the setup (S-1788). A change asks for a fresh password. REST: `/api/v1/absences/usual`, writing with the scope `core:admin`.
- An invitation can name the projects of the new person and the role in each (S-1789).
- People by the API: list, invite, invite again, change, deactivate and reactivate, with the scope `core:people` and the limits of the page (S-1793). The e-mail address only while the invitation is unused. REST: `/api/v1/users`.
- View as a role or a person: menus, pages and projects as they see them, nothing can be changed, and own data stays own (S-1786).
- Invite many people from a list of up to 200 rows, from a CSV file or a spreadsheet, with a look before anything is sent, at most ten lists an hour (S-1801). REST: `/api/v1/users/list`.
- The first page of an invited person: name, language and time zone, asked once (S-1790).
- Clients: the page shows while you type which tax an invoice will have and why, suggests the tax status that goes with the country, and lists clients whose status does not fit (S-1791).
- Clients: the VAT number of an EU client is checked at the public register with one click, and the answer is kept as proof; a number that is registered under another name is shown as such. Off until the company switches it on, at most 200 questions a day (S-1799). REST: reading the proofs, `/api/v1/crm/companies/{company}/vat-checks`.
- The import of clients reads spreadsheets (XLSX) as well (S-1795).
- The search finds contacts, quotes and invoices, each only for who may see them (S-1792).
- Deleted tasks of a project are listed and brought back for 90 days (S-1794).
- Sample data for an empty company in the setup, removed again without a trace while nothing of the company hangs on it (S-1798). REST: `/api/v1/samples`.
- Invoice drafts: net of each line, discount, tax by rate and total while the lines are entered (S-1800). REST: `/api/v1/invoices/{invoice}/draft-totals`.

### Changed

- Holders of the administrator role reach every person, also one with a right the administrator role has lost (S-1785).
- Passwords made of one or two very common words with a few digits or signs are refused (S-1796).
- A registered company in Bosnia and Herzegovina needs the VAT number of a business client in the EU before an invoice without tax goes out (tax rule set 2026.3, S-1791). Until now a missing number was not noticed.

### Fixed

- An invoice that is corrected after the VAT status of the company has changed prices its expenses again; until now it could tax them twice (S-1787).
- The pages for a code and for opening a workspace no longer leave their title on the next page.
- Saving the fields of projects dropped fields the person may not see, and the history told their names (S-1797).
- The VAT status of the company counts from a day. Until now a change in the middle of the year also changed the tax of services from before it, so an invoice written later could show a tax it must not show, or miss one (S-1787). Expenses and incoming invoices follow the same day, an incoming invoice the day of its service. Issued invoices of the time from that day on are named before the change is saved, and an invoice in advance waits until the new status counts.
- Other public holidays of the company or of a person changed the target hours of months already approved. They count from a day now, and what was handed in stays (S-1788).

## [0.24.0] „Jorgovan“ - 2026-12-25

### Added

- Data protection: what is stored about a person outside the company as a ZIP, and its removal, by e-mail address (S-1783). Contacts, and the address on links, status reports and quotes that led to nothing go; the page warns when a client would be left without anybody who gets the invoices. To whom invoices, reminders and open or accepted quotes went, and what was signed, stays as proof, and the page says so. Screen and API with the scope `core:privacy`.
- Right `automation_pro.send`: who may let rules send mails or call other systems. On update every role that manages rules gets it once (S-1779).
- A text of the history of a task can be emptied by who may delete tasks, in every entry of the same field with the same words (S-1780).
- The audit log keeps when a comment was edited and which status of a workflow lost its check by a second person (S-1780), and once an hour that an incoming connection was called and once an hour that calls came without the right signature (S-1779).
- Own addresses are looked up once a week; the administrators are told when one leads to another server twice in a row (S-1780).
- For operators: `UPLOAD_QUOTA_FREE_MB` limits the files of a workspace nobody pays for (1,024 MB) (S-1780).

### Changed

- Deleted tasks and comments are removed for good after 90 days, with their files. Tasks with booked time keep their number and title (S-1780). The first run after the update removes everything deleted before that.
- A rate set by hand ends when minutes are added to the entry; the usual rate counts again, who set it gets a notice, and the audit log keeps the old one (S-1781, BL-171).
- Addresses of webhooks and connections, and the state of runs that wait, are encrypted in the database; the pages show the host only (S-1779).
- Settings and uses of AI ask for a fresh confirmation; the names of customers are hidden in every use; a call that broke off counts with the most it can cost (S-1780).
- Nobody makes themselves the reporter of a task without leading the project (S-1780). Searches with a query and changes of workflows by the API are limited per minute.
- An approval of a text of AI asks the owner of the rule only where nobody else is asked (S-1779).
- The page to remove the name of a person says how much approved billable time is in no service report, and asks for a reason then (S-1781).

### Fixed

- A rule whose owner may not manage rules any more went on running. It pauses and tells the owner (S-1779).
- A run whose worker died stayed open for ever. It is closed after an hour, and the owner is told (S-1779).
- Rules told followers about tasks they may not see any more; the history named the number of such tasks (S-1779, S-1780).
- Time taken back from a task left the name of the task in the timesheet (S-1781).
- The balance of hours of a person who left kept falling after the last day (S-1782). Who comes back owes no hours for the time between, and the settlement can be chosen from the list.
- On a tablet held upright the proposal for a payment and its button were off the screen (S-1782).
- On a page reached from another page the window that asks for a confirmation opened behind the form it was about, so the form could not be saved until the page was loaded again (since 0.17).
- A rule could set a start after the due date and failed only when it ran; it is refused when it is saved (S-1782).
- The gallery of templates read whole templates to show their numbers, and the backlog sent every field of every task (S-1782, S-1784).
- With Arabic or Persian digits some counts, points and days were in Western ones (S-1784).
- Apps with the scope for administration or data protection could, over the API, do what asks a person for a fresh confirmation on the page: take or remove the data of a person, switch modules, change connections and addresses. They may not any more.
- The file with the data of an employee held the name and the words of a client who had answered a request for approval (S-1783).

## [0.23.0] „Karanfil“ - 2026-12-25

### Added

- Own address: an administrator opens the workspace at an address of the organization's own domain. An entry at the domain provider proves that the domain is theirs; until then the address opens nothing. Links in mails use the main address, and only a person with a fresh password makes another one the main one, never the API (S-1777).
- For operators: the bundled web server gets certificates for own addresses by itself when `CERTIFICATE_KEY` is set. It asks the application first, which says yes only to a proved address of an active workspace. `projektrack:tenant:release-address` frees an address whose domain changed hands (S-1777).
- For operators: companies open their workspace themselves when `SIGNUP_DOMAIN` is set (S-1776). A link in a mail confirms it, the address tells nothing about the company, and what nobody confirms is deleted after 24 hours. Such a workspace holds three active people and the Community modules, and sends 50 mails a day at most in the name of the installation; `projektrack:tenant:people` changes that. `SIGNUP_PER_DAY` limits how many are opened in a day (20). Off by default.
- Trial: every new installation can try the commercial modules for 30 days, once, without a license and without asking anybody (S-1774).
- For the licensor: users added in the middle of a term are billed for the days that are left, and the next term at the agreed price. Both invoices are drafts that a person issues, the license follows once they are paid, and reminders come 60, 30 and 7 days before the end. With a payment provider set up, customers buy online; a payment of another amount, a refund or a second license waits for a person (S-1775).
- For the licensor: `deploy/release/community-source.sh` makes the source of the Community edition from a tag, without anything of the commercial editions, and builds and tests it (S-1778).
- Incoming connections of rules can ask for a signature: a call then counts only with the header `X-Signature`, at most five minutes old, and once. One connection takes 60 calls a minute, from wherever they come (BL-174). Screen and API.
- The audit log keeps that a rule sent a mail or called another system or the chat tool, with the domains or the connection, and which kinds of steps a rule had when it was saved or deleted (BL-174).

### Changed

- An approval shows the texts that go out after a yes, with their receivers, and exactly those are sent, also when somebody changes the task in the meantime. A question whose texts are longer than 15,000 characters fails (BL-174).
- The title of a task that a rule wrote with words of AI is not sent out by any rule until a person has changed the title or approved the text (BL-174, BL-104).
- The setting of the AI step that says what is wanted takes no words of a task or of a caller any more; they belong into the text (BL-174). A rule that has some there fails with that message until it is changed.
- When the rules of a company run more than 10,000 times in a day, they stand still and go on by themselves. Before, each rule was paused until somebody switched it on (BL-174).
- A project lead cannot choose a workflow where tasks of the project would get around the check by a second person; who manages the types of tasks can (BL-174).

### Fixed

- A run of a rule that waited went on with the rights of whoever owned the rule by then. It keeps those of the person who owned it when it began (BL-174).
- A word that another system sends fills in one e-mail address at most, not a list (BL-174).

## [0.22.0] „Lala“ - 2026-12-25

### Added

- French, Spanish, Arabic and Persian as a preview: translated by machine, not yet checked, and offered to people only after the organization activates them (S-1773). They are never the language of the organization or of documents to customers. A language of the same code that an organization made itself stays its own.
- Regional formats with the Solar Hijri and the Hijri calendar and with Western digits, chosen by each person in the profile (S-1772). Documents to customers and the format of the organization stay Gregorian.

### Fixed

- With the format Persian (Iran) pages showed dates in the Persian calendar and e-mails in the Gregorian one. Both are Gregorian now, unless the person chooses the Persian calendar (S-1772).
- In languages written from right to left, arrows pointed the wrong way in the menu, in weeks, months and years, in the timeline and on links; a check now finds an icon turned twice (S-1773).
- For operators: Arabic, French, Spanish or Persian in `I18N_LOCALES` is still offered to people, but writes no documents any more. Customers and organizations that have it keep it stored, and get their documents in the language of the organization or the installation (S-1773).
- Rules write dates in the format of the organization, not of the person who owns the rule: their texts can go to customers (S-1773).
- A plan for monthly invoices made from a contract gets its first line in the language of the customer, not of the person (S-1773).
- The title a new quote gets by itself is in the language of the customer, as the rest of the quote; the payment reference in the file for the bank is in the language of the organization (S-1773).
- New invoice: long names of the buttons break into two lines instead of being cut off (S-1773).

## [0.21.0] „Đul“ - 2026-12-25

### Added

- Data protection: everything stored about a person as a ZIP with one readable file for each area, also for modules that are switched off (S-1765). Screen and API.
- Data protection: the name of a person who left is removed for good. The page says first what is deleted, what stays without the name and what stays as issued, and names what is still open. Hours, expenses and tasks still count under "Former person" and a number. While the name has to be kept (setting, 10 years by default) or something was left unfinished, a reason is asked for, and the audit log keeps it (S-1766). Screen and API.
- API: scope `core:privacy` for the data and the name of people. Like the scope that issues documents, it needs a code, lasts 30 days at most and is not for apps (S-1765).
- Every page is checked in the tests for names of fields and buttons, contrast in light and dark, and structure (S-1767).
- The performance budget holds with 50,000 tasks beside 100,000 time entries, 10,000 of them in one project (S-1768).
- `SECURITY.md` says where to report a security problem. An installation gives its own address at `/.well-known/security.txt` when `SECURITY_CONTACT` is set, without product or version (S-1769).
- Help: tours through tasks, workflows and rules, and a card of one page (A4) for each role in the documentation (S-1770).
- Documentation website: search in all chapters, also without the marks of letters. It works from a folder, sends nothing and is not needed to read (S-1771).

### Fixed

- Links are readable on every background, also in the dark view and with the brand colour of a company (S-1767).
- The password of a shared link and the code of the second step have a name for screen readers, and the board leaves out no level of headings (S-1767).
- Tasks: lists, boards, calendar, timeline and reports are several times faster with many tasks and projects, and so are other pages that look at many projects at once. A label that is new or removed is offered or gone at once. Tasks changed at the same moment now stand with the newest first (S-1768).
- Data protection: says that time never handed in still counts in overtime and in the hours for payroll, and that a draft of a service report keeps the old name until it is approved or made again (S-1766).
- Service reports: when one report cannot be read, the ZIP that was begun does not stay in the temporary folder of the server.
- Guides: names of menus and buttons are those on the screen.

## [0.20.0] „Zumbul“ - 2026-12-25

### Added

- AI: a limit for the cost of a month for each person and for each use, beside that of the company. The message says which limit was reached and for which time, and the report sums the month that was chosen and shows calls of rules apart. What a rule asks no longer counts for the limits of its owner, only for the company and the use (S-1759).
- Automation: rules on invoices, absences and time take conditions, for example "amount is at least 5,000 BAM" or "client is one of". The kind of an absence can be asked for only by those who may see reasons; who may not know what a rule asks sees neither its conditions nor its runs (S-1760). Screen and API.
- Automation: the step that changes a task can set start and due date, estimate, points, active sprint, work package, reporter, labels and the company's own fields, and can empty them. A field that the project does not use is left out and named in the log. The history of a task names the rule (S-1761).
- Workflows: a step can be kept for the reporter, for people with a role or for somebody other than the person who took the step before. It can ask for a description, a start date, a sprint, a label, booked time or an own field, and can tell people. A step of a rule counts as one of its owner and of who pressed its button, and a change of the type does not get around the check. Workflows from before work as they did (S-1762). Screen and API.
- Workflows: an older version can be opened and brought back as a proposal that is published as a new version (S-1763). Screen and API.
- Workflows: statuses are moved in the drawing with the mouse, a finger or the arrow keys, and a transition is drawn from one status to another. The lists stay (S-1764).

### Fixed

- Timeline of tasks and projects: on a tablet a bar follows the finger to the end instead of stopping after the first day, the points that link two tasks are visible, and held sideways the columns of dates no longer push the timeline aside.
- Automation: the hours of a week that is handed in in parts are those of the whole week, not only of the last part (S-1760).
- Automation and workflows: a program that sends a rule without its conditions, or a step without its new parts, leaves them as they are (S-1760, S-1762).
- Automation: a rule of a project on absences or time could be saved but never ran. It now runs for people of the project and for weeks with time on it, and is told the hours of that project only (S-1760).

## [0.19.0] „Behar“ - 2026-12-24

### Added

- Tasks: after "@" in a comment or a description the people of the project are offered, so nobody has to know how a name is written (S-1755).
- Tasks: the timer starts and stops on a task, on its page and in the panel beside the list. The time lands on the task and in the timesheet, wherever the timer is stopped; over midnight each day gets its part (S-1756). Screen and API.
- Tasks: a kept filter also keeps the fields, the kind of view, the columns and the sorting, and opens the same on every device. Changing the list afterwards leaves it as it was (S-1757). Screen and API; filters kept earlier open as before.
- Projects: templates bring the workflow of the tasks, the board columns and rules. All 13 that ship have rules, switched off until a person switches them on; types the company put on a workflow of its own stay there (S-1758).
- The list of users asks for the rights behind the roles once instead of once per role.

## [0.18.0] „Runolist“ - 2026-12-24

### Added

- Release process: a finished release can be skipped for the live server. The next one names what it carries, tests all of it and updates from the live version, or it is not built (S-1747).
- Time: the job role is chosen on a task, without a network and in a recurring booking too, where a person has several in the project. A recurring booking keeps its role and says when that role was taken away, instead of booking without it (S-1750).
- Quotes: a role brings the client's own rate where one is agreed, else the general one. Existing lines and sent quotes keep their price (S-1751).
- Incoming invoices (Business): an invoice on paper or in a plain PDF is entered by hand, with or without its file, and then counts like a received one (S-1748). Net plus tax must be gross, the same supplier and number again is a warning first, and the origin stays visible. Screen and API.
- Bank (with incoming invoices, Business): an outgoing payment that names the number of an unpaid supplier invoice and is its whole open amount is proposed for it; confirmed, the invoice is paid on the day of the bank, and it can be taken back (S-1749). Screen and API.
- Incoming invoices (Business): bills paid in cash, by card or from another account are marked paid by hand, one or several at once, with the day and a note, and can be opened again (S-1754). The list can show only what is still to be paid. Screen and API.
- Customers: import from a CSV file. The columns are chosen, a check shows new, existing and faulty rows with the reason, and only the valid new ones are created; a customer that exists is never changed (S-1753). Screen and API.

### Fixed

- Users: after a module was switched off, or a license ended, an administrator can still give the role of an administrator or controller, change people who have it and add or remove a project lead. Nobody can give a right that the own role lacks.
- Lists of clients and of incoming invoices: the links are as high as a finger needs on a touch screen.
- Tasks: on a tablet held sideways, the form to book time stays inside its card, and the note has room to type.
- In Bosnian, Chrome and Edge wrote amounts and numbers the English way (BAM 1,117.50). They are now written as in documents: 1.117,50 BAM.
- A search, the help, the texts of a page or an export of the audit log that is answered late no longer signs a person out who confirmed their identity meanwhile (BL-168).
- Service reports: header and signature show the legal name of the company from the invoice settings, as the foot does. Approved reports stay as they were (S-1752).
- Incoming invoices (Business): the result of the period counts a credit note, and a bill of another year, that has the number of another invoice of the supplier; it counted only the first of them. A bill whose number is written another way counts once. Sales tax of the United States is part of the cost of invoices received from now on.
- Catalogue: a CSV file with a quote that is not closed is refused with the line where it opens, instead of losing the rows after it, and the check of a file that was replaced meanwhile no longer counts for the new one.

## [0.17.0] „Stećak“ - 2026-12-24

### Added

- Command window (S-1723, Business, needs AI set up and the right to use it): one typed command proposes a new task, an assignment or an invoice draft as a filled form; the action runs only after **Confirm**, with the person's own rights. Only the typed text is sent to the AI provider.
- New module Bank (S-1727): bank accounts and the import of statements in CAMT.053, MT940 or CSV (columns chosen once per account). Transactions are kept as the bank reported them and are never edited or deleted, a file imported twice adds nothing, and a file that does not fit the account or the balance chain is refused with the reason. REST API with the scopes `bank:read` and `bank:write`.
- Bank: incoming payments are proposed for open invoices and outgoing payments for the approved expenses of a person (S-1728, first part). Nothing is booked until a person confirms; partial, over and split payments to invoices are supported, and every match can be taken back. A payment can be split over several invoices by hand. Up to 50 clear proposals are confirmed at once after a look at the list; each is checked and booked by itself. A payer can be remembered as a customer on request; a later payment from that account is only proposed, never booked, and the rule can be forgotten.
- Bank: a payment in BAM can pay an invoice in EUR and the other way round at the fixed rate 1.95583, proposed only when it names the invoice number or picked by hand, shown with rate and booking day and confirmed one by one (S-1728).
- Bank: a transfer file for approved expenses, a SEPA credit transfer for EUR accounts and a plain list for other currencies (S-1730, expenses only). Each person stores the account for the payback, encrypted and shown with its last four characters. Making the file sends nothing and marks nothing as paid.
- Bank: receipts (PDF or picture) are attached to a transaction and kept, with a filter for payments without one (S-1732, first part).
- Cash book (S-1733): cash in and out with the balance after each entry, never below zero; a mistake is corrected by a reversing entry, an ended month is sealed, and the month is exported as CSV or PDF. New right `bank.cash.write`.
- Quotes: an order confirmation for an accepted quote and delivery notes in parts, each with its own gapless numbers; an invoice draft from the quote names them (S-1731).
- Quotes: **Accepted: create invoice** records who accepted and when and opens the invoice draft in one step, all or nothing; a prospective customer becomes a customer (S-1720).
- Invoices: saved texts for the opening and closing of a draft, also in quotes (S-1740), and a catalogue of products and services with CSV import and export, for lines of invoices and quotes; a line copies the values of the item (S-1739).
- Stock of catalogue items (S-1741): receipts and corrections with a reason; a delivery note lowers the stock and taking it back reverses it. Negative stock only where the item allows it.
- Invoices: saved text blocks can be renamed and edited, and blocks can be kept for the internal note of a draft (S-1740).
- Invoices: the draft editor shows the number field, with the way to the numbering formats and to the document design for who may change them (S-1742).
- Bank: the transfer file panel warns, without blocking, about a person whose open expenses are already in an earlier transfer file (S-1730).
- Invoices: who bears the costs of the bank transfer (the customer, shared, the seller), as a default in the settings and per draft; nothing is printed until one is chosen (S-1707). Check the wording with your accountant before you use it.
- Invoices: a QR code to pay, either generated (EPC, for invoices in EUR with an IBAN of a SEPA country) or your own picture from the bank; the choice needs the right to the settings and a password, is audited and is sealed with the invoice (S-1745).
- Invoices: register number, register court and managing directors of the seller, printed when filled in (S-1709).
- Numbering: own number format with year and padding, a start year, and an own series for cancellations and quotes, so an existing series can be continued (S-1711). Without a format the numbers stay as before.
- Invoices and quotes: the draft editor shows the document as it will print while you type, and a new service report shows what it would contain (S-1703, first part).
- Documents: invoices, quotes, service reports, status reports and reminders open as a preview in a window of the page (S-1702).
- Invoice design: a history of the look with **Restore** and **Restore the default**, and a sample beside the form that follows unsaved choices; one header line and one footer line of plain text for invoices and quotes, sealed with the document (S-1704, part).
- Invoice design: invoices, quotes and service reports can each have their own look or follow the look of the invoice (S-1704).
- Invoice design: header and footer are texts of up to four lines, also their own for quotes and service reports, and a layout changed on the general settings page is kept in the history (S-1704).
- An invoice draft is edited on its own page with the preview beside it; below 1024 px in two steps. Quote drafts use the same editor (S-1742, S-1703).
- Recurring invoices can be set up from a retainer or maintenance contract; contracts without one are listed, and a draft from time warns where its contract is already billed this way (S-1722).
- Rates: a rate per contract and role rates per client and per contract, also over the REST API (S-1719); the rates in force are shown on the customer page and in the contract, and job roles can be renamed, retired and brought back (S-1721).
- Rates: a page **Work roles** shows every role with the people, projects and work packages it is assigned to and where else it is named; roles are assigned, renamed, retired and, where nothing with history names them, deleted there and over the REST API (S-1746).
- Work packages can be assigned to job roles: who holds one of them may book on the package, and the time is priced by that role (S-1710).
- Dashboard: quick actions for a new invoice, a receipt and payments, and the income, expenses and result of the last twelve months, shown only to those who may see all of them; where it is shown it replaces the chart of invoiced amounts (S-1742, first part). Invoice list: status tabs with counts.
- Guided setup: the first steps of a company in their order, with skip and resume (S-1713). A short tour of the product for each person, by what they may do (S-1714).
- Invoices: the draft editor holds the payment term in days and the due day, in step; empty takes the term of the customer. A company setting (default 14) prefills the term of new customers only; issued invoices do not change (S-1709, S-1742).
- The guided setup opens by itself once, when an administrator of a new company first reaches the dashboard; companies that exist already are not sent there (S-1713).
- A system role **Tax adviser (read only)** with two-factor sign-in that reads invoices, their export, the bank and cash book and received e-invoices, and changes nothing (S-1737, the role only, no export format).
- Brand: an icon of the browser tab apart from the logo (S-1726).
- Data reset, preview only (S-1743, first part): off unless the operator names one company in `DATA_RESET_COMPANY` and gives the right to one administrator on the server. The page shows what would be deleted and kept; nothing is deleted.

### Changed

- Invoices of a seller in Bosnia and Herzegovina: no invoice is issued without the fiscal receipt number. The legal notices are printed in English and Bosnian, on a German document in German and Bosnian (S-1715).
- The fiscal receipt number of a draft no longer asks for the password; issuing still does, and so does a change on an issued document (S-1712, part).
- One button **New invoice** asks for the kind of invoice, among them from an accepted quote (S-1717, S-1718).
- Invoices: the currency of a draft is a button beside the amounts, with a notice when the customer now has another currency; drafts that cannot be converted say why (S-1705).
- Invoices: every page of an invoice carries the company data with tax number, bank and account at its foot (S-1744).
- Quotes: the PDF of a quote and of its order confirmation follows the font, size, color and logo of the invoice design and carries the same foot; quotes sent before keep their look.
- Projects: health and the hour budgets of projects and contracts are shown only to people with `projects.budget.view` (BL-124).
- Service reports, status report PDFs and the texts drafted by AI for the customer no longer show hour budgets. Reports approved before keep their stored files (BL-124).
- External sharing: while the policy is on, copying the link of a quote or a sign-off request asks for the address it is meant for (S-1724).
- Settings: a secret setting shows only whether it is set; its input opens on **Replace** (S-1708).
- Collapsed menu: larger icons and targets and dividers between the areas (S-1716). Expense dialog from 1024 px: the receipt on the left, the details on the right.
- Command palette: **Book time on project**. The time pages keep their tabs at one height (BL-126).
- The check of IBAN, BIC and contact e-mail of the seller applies when they are changed; values stored before do not block saving (S-1709).

### Fixed

- A notice or a question that a save leaves is no longer lost when a proposal of AI is answered at the same time.
- Names of countries, currencies and languages are shown in Bosnian where the browser has none, and the company list shows the country instead of its code (BL-139).
- A number field of own project fields no longer reads "1.000" as 1; such a value is refused (BL-125).
- Invoice list: the link to a draft has a touch size.

### Security

- A nightly check of the cash book finds a missing number and a sealed month that changed or is gone, and shows it in the doctor (BL-167).
- One confirmation now opens the protected areas for a period the administrator sets (5 to 60 minutes, 15 by default) that starts again with each protected action, never longer than 60 minutes; issuing, cancelling, crediting and correcting, people and roles, secrets, API tokens, connections and providers, bank details, the own payment picture, linking a sign-in account, erasing a prospect and the data reset pages ask every time, as does a longer period; each confirmation is audited and gives the session a new ID (S-1712).
- Task search offers only tasks of active projects, and the daily digest checks again that the reader may still open the item (BL-124).
- Budget notices to contract managers need the permission to see budgets; changing an existing hour budget needs it too (BL-124).
- The AI gateway refuses a text when its data-tag guard fails, and addresses given by users are accepted on ports 80 and 443 only (BL-124).
- A link of a quote or a sign-off request copied by hand is judged by the external sharing policy; a refusal is audited with the domain only (BL-127).
- A file locked by the virus scan is unlocked only when a new scan finds the unchanged file clean (`projektrack:files:locked --release=<id>`), and the system check warns while no virus scanner is set (BL-121).
- Bank statements are read with limits of size, depth and number of entries and without external entities; account numbers are stored encrypted, and downloading a statement, a receipt, a transfer file or the cash book in the browser asks for the password.
- Updated dependencies with published fixes: `league/commonmark` 2.11.3 and `spomky-labs/pki-framework` 1.7.0.
- The page policy allows frames for `blob:` only, for the document preview. No response of the application may be framed.
- Docker image: the published fixes of the base image packages are installed when the image is built.

### Upgrade notes

- Make a backup first. The update runs 30 new database migrations: new tables for the bank (with payouts and remembered payers), cash book, payee accounts, saved texts, catalogue and stock, design history and the look of each document type, the payment term of a draft, the day the guided setup opened, the role of the tax adviser, job roles of work packages, order confirmations, delivery notes and the data reset right, and new columns on existing tables. Issued documents are not changed.
- The module Bank is not switched on for existing companies: switch it on in Admin > Modules. New rights `bank.view`, `bank.accounts.manage`, `bank.import`, `bank.match` and `bank.cash.write` go to the system roles admin and controller; roles of your own get none. Matching also needs `invoices.payments.record`, paying back expenses `expenses.approve`. One migration gives `bank.cash.write` to admin and controller where they already match payments.
- Seller in Bosnia and Herzegovina: enter the fiscal receipt number on each draft before you issue it.
- Sensitive actions now ask for confirmation every time, also shortly after another one. The period for the other protected areas is a company setting (default 15 minutes).
- People without `projects.budget.view` no longer see health or hour budgets, and the API leaves them out of its answers. Creating a status report without `health` answers 422 for them.
- While an external sharing policy is set, API clients that create a quote or sign-off link must send `recipient`.
- A work package with job roles is closed to people who hold none of them and are not named on it, also for expenses. Packages without roles stay open to every member.
- A retired job role takes no new rate: bring it back to change the price for people who still hold it.
- Everyone, also people who used the product before, sees the short tour once.
- The system check shows a new warning while `UPLOAD_CLAMD` is empty.
- `DATA_RESET_COMPANY` is new and empty by default.
- A reverse proxy that sets its own content security policy must allow `frame-src blob:`, or the document preview stays empty.

## [0.16.0] „Ris“ - 2026-12-18

### Security

- Saving a draft invoice with a changed fiscal receipt number now asks for the password again, as the receipt dialog does; without a fresh confirmation the number is refused with a message.
- A text the AI redaction cannot process (not valid UTF-8) is refused and nothing is sent, instead of being sent unhidden.
- The virus scanner service of the Docker stack drops all Linux capabilities except the three it needs to hand over to its own user.
- A file refused by the virus scan while an e-invoice is received (mail or upload) is now in the audit log; the entry was lost with the rolled back transaction (VS-12).
- A file the virus scanner could not judge (over its limits) is refused with its own message ("too large or too complex") instead of "try again later" (VS-10).
- One file that gets no answer from the virus scanner no longer holds up the whole mailbox of e-invoices or the rescan of stored files for good, as long as the scanner itself answers its probe (VS-09).
- The probe of the virus scanner is asked once per check of the mailbox of e-invoices and once per rescan run, and each run has a time budget (`UPLOAD_SCAN_BUDGET`, 120 seconds): what is left waits for the next run, so many files without an answer can no longer hold up the job for half an hour (VS-09).
- The system check warns with the number of stored files that the virus scanner could not judge (status `unscanned`), and the rescan command prints it for each company; the files stay downloadable, as before (VS-02, VS-03).
- A reply of the virus scanner counts as "over a limit of the scanner" only when it starts with the limit signature; a signature that merely contains the words is still infected.
- The refusal of a file of an e-invoice in the audit log names its source, mail or upload.
- The admin guide says how to rotate `APP_KEY`: the old key goes into `APP_PREVIOUS_KEYS`, because queued mail and chat jobs are encrypted with it (CH-12).
- The text of a queued chat message is encrypted in the queue, as the mail jobs (CH-12).
- The log of a rule says "not posted" when the chat step dropped its message (empty text or the limit of 30 messages in 10 minutes), instead of "posted" (CH-09).
- The virus scan no longer calls a file over a limit of the scanner (reply "Heuristics.Limits.Exceeded") malware: it counts as not judged, so the upload is refused as an error and the rescan marks it unscanned instead of locking it (VS-06).
- A weekly scheduled audit of the dependencies of main (`composer audit`, `npm audit`), as nothing runs on a push to main (BL-120).
- Test tooling: `minimatch` and `glob` are raised past their advisories (BL-100); `cross-spawn` 7.1.2 closes a critical advisory in the lint tool. Development only, never shipped; `npm audit` finds nothing.
- Docker image: the packages of the asset build are installed without running their install scripts (BL-018, part).
- Updated the HTTP client library (Guzzle 8.8.1) for the high advisory published on 17.12.2026 (a proxy request header could be used as the outgoing proxy by command line servers).
- Updated the Symfony components of the product to 8.2.2 for the advisories published on 16.12.2026, among them high ones in the HTTP foundation, mime, serializer and validator components.
- Tasks: a card dropped on a board changes its column, its row (person, priority or parent) and its place in one request (BL-099), `POST /tasks/{issue}/drop` and `POST /api/v1/tasks/{issue}/drop`. All or nothing: if the workflow, a permission or the version refuses a part, nothing changes, the card stays and the message names the reason. The requests `move`, `rank` and the change of a task stay as they are.
- Expenses (BL-080, first part): approved expenses of others are marked as paid back to the person with a day (not in the future, not before the approval), shown as a badge with icon and text, and the mark is taken back only with a reason. Both are written to the audit log. The list of approved expenses filters by open or paid back, the CSV export holds what is shown, and REST endpoints cover list, export, mark and undo. The amounts and the approval of an expense never change; the mark lies in its own table.
- Expenses paid back (BL-080, review): the list and the export of approved expenses show what is open from every month and what was paid back in the month it was paid back in (an expense spent on 28 November and paid back on 5 December is part of the payout of December); all of them stay in the month they were spent in. The export adds the expense id, quantity, rate per unit, who approved and when, who paid back, the receipt (yes or no) and a payment reference, and writes amount and tax also as decimals of the currency (36.00, 3600 yen, 12.345 dinar) next to the minor units. The mark takes an optional reference (plain text, up to 120 characters, for example the bank reference), also over the API (`reference`, `paid_reference`); it is shown beside the day, exported and, when the mark is taken back, kept in the audit log. A second request marking the same expense meanwhile is answered like "none can be marked" instead of an error page.
- Status report drafts word the late entries as entered after the period had ended, counted by the day an entry was first entered, and say that a merged or edited entry keeps that day; where corrections bring the late minutes to zero or below, the note names the entries without hours. The calculation did not change.
- Command palette and search (PRD-CORE-08, S-0914): **Ctrl+K** or **Cmd+K**, or the magnifier in the header, opens one field for the pages of the menu, a few actions and, from two characters on, customers, projects and tasks the person may open (`GET /search`, also `GET /api/v1/search`, at most 8 per group, 200 ms debounce). Modules add groups with a `SearchSource` registered with the tag `search.sources`; a module that is not installed or is switched off for the company adds nothing.
- Notifications: per type a person chooses instant e-mail, a daily digest or no e-mail (PRD-CORE-07). The digest is one e-mail a day at about 7:00 in the time zone of the person, with the notices not yet sent grouped by type; with nothing to send no e-mail goes out, and security notices always go at once.
- Status report drafts show the hours booked up to the end of the period beside the hours of the period and the total, and mark the entries that were booked after the period had closed as late entries (BL-119). The period closes with its last day in the time zone of the company. Only drafts show them: an approved report keeps its sealed figures and its seal.
- Required own fields of projects are asked and checked when a project starts from a template or from an accepted quote, in the dialog, over the API and in the domain (BL-104, part): a missing value is refused with the name of the field; a required restricted field that the person may not see refuses the start without naming it, and nothing is created.
- The notification digest claims its notices before the mail goes out and gives them back when sending fails, so a second worker cannot send the same digest and no row lock is held while the mail server answers.
- A drop of a task checks the right to take or give it again on the locked task, so a reassignment made at the same moment cannot be overridden.
- A failing search source is logged with its class and code only; the typed search term no longer reaches the log.

### Changed

- Validation messages name 12 more fields in words (tax, country, admin e-mail, domain, currencies of a rate, new recipient of a quote, delivery address, new task status and more) and the fields inside lists of lists; `address.line1` now reads "ulica i broj" instead of "adresa".
- Tablets: text fields and select boxes are 40 px high, and checkboxes and radio buttons 24 px, on touch screens (pointer: coarse: tablets and phones), as the buttons were before.
- The user guide for controllers says that rounding and the minimum billing count once for each person, work package, role, day and contract (it said only role and day).
- The system check warns when the session time zone of MySQL or MariaDB is not UTC: stored times assume UTC; set `DB_TIMEZONE=+00:00` only after the stored times were converted (`docs/admin/server.md`).
- `tests/upgrade/run.sh` refuses to empty a database (`migrate:fresh`) unless `DB_DATABASE` contains "test" or "upgrade", or `CI=true` (exit code 2).
- Phones (375 px): the menu sheet closes after a link was chosen; small links of the login page, the dashboard and the task panel are 24 px or more high on touch screens; native checkboxes keep their touch size also where a component sets a smaller one.
- Fields and controls: the edge of select boxes, code boxes and outline buttons has 3:1 contrast (a faint line before); the focus ring of a field is a solid 2 px ring with an offset; select fields and text areas are 16 px on phones, so iOS does not zoom in; the show-password button sits at the end in both text directions.
- The password confirmation (protected area) shows the brand logo, a one-sentence reason and a Back button.
- Settings: the menu is one scrolling row below lg; Profile, Appearance and Security have the same name in the menu, the top bar and the heading; the confirmation field appears only when the e-mail address is changed; "Delete account" is an outline button under a separator; the theme switch fills the card.
- Settings, Notifications: security notices are one group "Always on" instead of a sentence in every row, one column header for e-mail, and no half-transparent controls.
- Settings, API tokens: the token list comes before the form, with an empty state; scopes are grouped by area with a "Read only" preset; the name has a placeholder; the tick boxes keep their size. "Connected apps" and notifications have a next step in their empty states.
- Audit log: the page buttons have a text (the string was missing), the action stays on one line, the object shows a short id with the full id on hover, the table shows a shadow where it scrolls, and the date fields keep a minimum width.
- Dashboard: a visible title, a quick action "Book time", tiles aligned at the top in 3 columns, icons only from xl (a warning tile shows its icon on every size), done steps folded away, "Skip" muted, "My tasks" and "News" of equal height, and a chart without figures says so in words with a link instead of an empty axis.
- About: a long table in the release notes shows its first 8 rows until "Show all" is pressed.
- i18n check: a string that only the server has (`core:pagination.*`, `core:validation.*` and others) cannot be used in code of the browser.
- Invoices and expenses (UI pass): on a phone the design and sample links of the invoice list wait in a "More" menu; the sales tax tab shows when its page is open; recurring invoices, sales tax, expense rates, expense approvals and service reports show the card with an icon and the main action when empty (approvals say it once); a removed invoice line can be put back at once; the accounting exports sit in their own card as one group; the title rows of the module pages keep 24 px to the first action.
- Administration (UI pass): the languages list keeps name, completeness and users in one cell on a phone and shows an active language with a quiet green mark; the brand page shows the standard colour with its value and chooses the logo with a labelled button; revoking external links and removing the chat address ask in a dialog, and the details of a link are joined with the separators of the user's language; the system check points at "Check now" before the first run.
- Timesheets: the week is submitted from under the table and only when there is a draft (a hint says what is missing otherwise), a quiet "saved" status follows every stored cell, the note opens in sight, the time of stopping a timer sits behind "Forgot to stop?", the month close shows the month in the regional format, its badge next to the title and its lock button disabled with a hint while the month has no time, and the recurring booking button says why it is off.
- Tabs and wide tables: a fade at the edge shows that more waits behind it, and the tab of the page shown is scrolled into view.
- Absences: the team calendar has a narrow name column, opens at today, shows a legend of the types and the holiday names and has larger targets; the allowance table keeps the name in view; one year switch with arrows on all pages; the tab "Working hours (plan)" no longer shares the name of the menu item, and the overtime page marks its tab.
- Projects: the portfolio keeps the project name in view, shows a hint for an empty leader and empty planned hours, has larger sort links, flat chips and a fade at the table edge; the project list puts the client under the name on a phone and keeps hours and health on one line; the template cards offer "Use" as a secondary action; the own fields page starts with an empty state and shows "Save" only once there is something to save; on a phone the breadcrumb shows only the page itself.
- Tasks: on a phone the filters beyond search, project and status sit behind one "Filters (n)" button, the views are tabs like on other pages, the task panel opens at once with the chosen task and a loading line, closes at once on Escape and puts the typed date back after a refused save; the checklist of the panel no longer looks like a form; task types and workflows share one two-row list with an edit button at the end.
- Rates: the empty rates and surcharges pages keep their one action inside the empty card, the buttons for job roles say why they are off, the margin page says a missing value once in a banner, shows a dash in the cells, keeps the margin column in view, uses the regional date format in its rows and offers "Set rate" as a visible button.
- Companies: the company number and the place stay on one line and the table shows a fade at its edge.
- Community and commercial code are kept apart by a test (BL-028): no file outside `ee` names a class of an ee module; `ext-sodium` is now required in composer.json, as the licence, backup and release code use it.
- Tablet pass, part 5 (BL-095): the actions of the invoice list sit in one group at the end of the title row, the new-price button of the rates page stays beside the title, the chips of the invoice list look the same in both states. Landscape and dark mode were checked on seven screens: no defect found.
- Tablet pass, part 4 (BL-095): on a first visit, a screen narrower than 1024 px (a tablet held upright) starts with the menu folded, so the content keeps its width; a choice of the user is kept as before.
- Tablet pass, part 3 (BL-095): the filters of invoices and quotes sit in a card, and the hours column of the project list is aligned to the end.
- Tablet pass, part 2 (BL-095): the timesheet shows the week it is on between its arrows, the project health badge has an icon and the colour of its state (blue meant selected, not a state), remaining leave is the big number of the leave card and the year switch has arrows, the role buttons sit in their section of the rates page and section titles are stronger.
- Tablet pass (BL-095): buttons and tabs are 40 px high on a touch screen, the page title has the size of the brand (32 px), empty lists show a card with an icon instead of a loose line, the filters of invoices and quotes stay away while there is nothing to filter, unselected filter chips have an outline, and the first steps on the dashboard use two columns from tablet width.
- Arabic and Persian text is never slanted (no italics, no synthetic style); the empty list of notifications says what will appear there; the contrast of text under the pointer is checked in both modes (BL-025).
- Absences: the team calendar can show three months at once (PRD-ABS-02).
- A page whose texts do not arrive whole asks for them once more, instead of showing no text until a reload (BL-112).
- Absences: public holidays of all German states can be chosen (BL-078). Holidays of single towns are entered as company days, which count for absences but give no holiday surcharge (BL-116).
- Absences: public holidays of Republika Srpska can be chosen; days of the churches are not in the table and are entered as company days (BL-078).
- Tasks: assignee, priority and due date are changed right in the panel beside the list (BL-105).
- Tasks on a tablet: the board and the calendar fit upright and held sideways, and a finger carries a card to another column, row or day.
- Notifications write days in the reader's date format instead of year-month-day (BL-081).
- The history of a project also shows changes of own fields, by their name; a restricted field is named only for those who may see it.
- Forms: in dialogs the title and the buttons stay in place while only the fields scroll, and the scrollbar is slim and without arrows.
- New look: fields are soft filled without a dark line, boxes are cards with a soft shadow, table headings and row highlight, the dashboard has cards with coloured pictures and a progress bar, projects carry a colour dot.
- Dashboard: "My tasks" with the next seven days, and the own latest notifications.
- Tasks: a click on a task in the list or on the board shows it in a panel at the side, with status, comments and a link to the whole task.
- Invoices of a seller in Bosnia and Herzegovina: the place of issue is printed; a document in euros shows the total in KM at the rate of the currency board, for information; a document in another language than Bosnian carries the legal notices in Bosnian too.
- Invoices of a seller in Bosnia and Herzegovina outside the VAT system: a service to a business abroad also says where it is taxed, and for a business in the EU that the recipient is liable; in the e-invoice such a business in the EU is category AE, so it needs the VAT ID of the customer.
- The fiscal receipt number can be entered on a draft (and taken out again) and is then printed on the issued document; a draft of a seller in Bosnia and Herzegovina without one says so. Place of issue, receipt number and KM total are also in the e-invoice.
- Archive: in Bosnia and Herzegovina the ten years now count from the end of the business year. Documents already stored keep their date.
- The fiscal receipt number of a draft can also be entered in **Edit**, by who may issue invoices; the screen of a draft shows the Bosnian copies of the legal notices.
- A seller in Bosnia and Herzegovina outside the VAT system is warned on a draft once the invoices of the year reach 90,000 KM, or when the draft itself would take them to the registration threshold of 100,000 KM.
- Forms: a field at rest has a line at its foot, so it is found without pointing at it (WCAG 2.2, 1.4.11).
- A work package with a running timer or a recurring booking is never removed with them; the database refuses it.
- Validation messages name a field readably instead of by its technical name (313 names in en, bs and de); the texts of API errors change with them, the fields they belong to do not.
- 40 px touch targets for the shared select, the breadcrumb link and the close button of a dialog.
- Invoices: a draft has one editor for period, lines, texts, discount, references and own fields, saved in one step or not at all, instead of four separate dialogs. The total stands on top; issue, edit and add expenses are visible, the rest is under "More".
- Invoices: on a phone, quantity and price of a line stand under its description.
- Invoices and quotes: search, status and customer come first in the list; order and dates are folded under "More filters".
- Buttons and icons: icons use the stroke weight of the brand (1.75), the main button gives a short press feedback and has a light edge.
- Updated: mPDF 8.3.2, ZUGFeRD library 1.0.136 and development tools.

### Added

- Tasks: a card dropped on a board changes its column, its row (person, priority or parent) and its place in one request (BL-099), `POST /tasks/{issue}/drop` and `POST /api/v1/tasks/{issue}/drop`. All or nothing: if the workflow, a permission or the version refuses a part, nothing changes, the card stays and the message names the reason. The requests `move`, `rank` and the change of a task stay as they are.
- Expenses (BL-080, first part): approved expenses of others are marked as paid back to the person with a day (not in the future, not before the approval), shown as a badge with icon and text, and the mark is taken back only with a reason. Both are written to the audit log. The list of approved expenses filters by open or paid back, the CSV export holds what is shown, and REST endpoints cover list, export, mark and undo. The amounts and the approval of an expense never change; the mark lies in its own table.
- Command palette and search (PRD-CORE-08, S-0914): **Ctrl+K** or **Cmd+K**, or the magnifier in the header, opens one field for the pages of the menu, a few actions and, from two characters on, customers, projects and tasks the person may open (`GET /search`, also `GET /api/v1/search`, at most 8 per group, 200 ms debounce). Modules add groups with a `SearchSource` registered with the tag `search.sources`; a module that is not installed or is switched off for the company adds nothing.
- Notifications: per type a person chooses instant e-mail, a daily digest or no e-mail (PRD-CORE-07). The digest is one e-mail a day at about 7:00 in the time zone of the person, with the notices not yet sent grouped by type; with nothing to send no e-mail goes out, and security notices always go at once.
- Status report drafts show the hours booked up to the end of the period beside the hours of the period and the total, and mark the entries that were booked after the period had closed as late entries (BL-119). The period closes with its last day in the time zone of the company. Only drafts show them: an approved report keeps its sealed figures and its seal.
- Required own fields of projects are asked and checked when a project starts from a template or from an accepted quote, in the dialog, over the API and in the domain (BL-104, part): a missing value is refused with the name of the field; a required restricted field that the person may not see refuses the start without naming it, and nothing is created.
- Projects: an optional AI suggestion for the texts of a draft status report (BL-060): **Suggest text** in the edit dialog fills the highlights, risks and next steps that are still empty from the figures, the milestones and the report before, with the note that it is a suggestion to review. Off by default, only when the company allowed AI for the use `projects.status_report` and the person may use AI; names are hidden only by a heuristic of the gateway (whole matches of the project, the customer and users, not parts of names, declined forms or contacts) and only while the company keeps hiding personal data on (the default), every call is logged, nothing is saved, approved or sent by it (REST API: `POST .../status-reports/{report}/suggest`, scopes `projects:write` and `ai:write`).
- Projects: a status report draft says how many time entries of its period are not approved yet, in a note on the page and in the question before approving (BL-119, first half); approving is not blocked, and the number is not part of the sealed figures (REST API: optional `open_entries` in the figures of a draft).
- Projects: an approved status report can be mailed with its PDF to one to five contacts of the customer (BL-060), with a short note, on the page, by the REST API (`POST .../status-reports/{report}/send`, scope `projects:write`) and with its own right `projects.reports.send`, given to the roles that may approve reports; at most 50 mails a report and 100 a person a day; the page shows how many mails went out, when the last did and how many could not be sent (also `mails_sent`, `mails_failed`, `last_sent_at` of the API); checked again when the mail is sent; notes are emptied after 90 days and addresses replaced after 365 days (`projektrack:status-reports:prune`); the audit log holds counts, never addresses.
- Projects: a keyed hash (HMAC) of the sealed content of an approved status report is written into the audit entry of its approval, and the system check (doctor) tells an administrator, by report id, when a sealed report no longer matches it, so a change made directly in the database is noticed (BL-118).
- Projects: the status report shows the hours booked and approved in its period beside the totals to date (BL-060), on the page, in the PDF and over the REST API (`period_booked_minutes`, `period_approved_minutes`); sealed with the report, absent from reports approved before.
- Projects: the PDF of an approved status report (BL-060), in the language of the user, from the sealed text and figures, with the logo of the organization; a draft has none. Over the web and the REST API (`GET .../status-reports/{report}/pdf`, scope `projects:read`); each download is written to the audit log without the text of the report.
- Projects: a status report per period (BL-060): health, highlights, risks and next steps, with the booked, approved and planned minutes, the hour budget and the milestones filled from data. A draft shows them live; approving writes them once and seals the report, and a change after that is a new version. New rights `projects.reports.manage` and `projects.reports.approve`, also over the REST API (scopes `projects:read` and `projects:write`, which now covers the reports too). It holds no amounts of money.
- Docker: the optional profile `scan` runs ClamAV for the virus scan of uploads, on its own network and without a published port (BL-010).
- Operations: `php artisan projektrack:files:rescan` scans the files stored before the virus scan was turned on. A file found infected is locked: it cannot be downloaded or mailed, and nothing is deleted (BL-010).
- Doctor: with a virus scanner configured, the check asks it PING and the EICAR test string and warns when it does not answer or does not find it (BL-010).
- Uploads can be scanned for malware: with `UPLOAD_CLAMD` set to a ClamAV daemon, an infected file, or one the scanner cannot judge, is refused before it is stored (BL-010). Off by default.
- Docker image: the queue worker finishes its job when it is stopped, as the PHP extension pcntl is built in (BL-027).
- Operations: `php artisan projektrack:files:orphans` lists uploaded files that no record knows of (a crash while saving leaves one) and, with `--delete`, removes them; only files older than a day under the upload folder are looked at; after a restore from a backup, read the list before deleting; the list is printed, and deleting is refused when most files have no record, unless `--force` is given (BL-011).
- One person can have several job roles in one project, each charged at the rate of the role: the role is chosen when time is booked (week, day, timer, API) and is shown at approval, on the service report and on the line of an invoice made from time. Set under Rates, "Job roles in projects", also over the REST API. Rounding and the minimum billing count once per role and day, as each role is a line with its own price (BL-113).
- Tasks: where somebody is chosen, a colleague who is away today shows until when, never why (PRD-ABS-08).
- Task list: filter by priority, copy the address with its filters, close or open all rows of the timeline; several tasks get a start date and a work package at once.
- Task list: a column header sorts by it, either way; several tasks get another type at once.
- Task list of one project: a task is added by its title in one line; when the company asks for more, the dialog opens with the title.
- Task list: filter by what the due date says (overdue, until Sunday, without a date); the start and due dates of several tasks move by a number of days, each from its own.
- Board: a task is added by its title in one line (into the sprint the board shows); a row is folded and stays folded on that device.
- Task list: filter by who reported a task; sorted by status, priority or assignee, the list says where each group begins.
- Task list: a range of due dates; fields of the list can be put away on each device; on a wide screen the header stays while the rows go on.
- Task list: ranges of the days tasks were created or changed; sorted by project it shows each project under its name.
- Board over several projects: sorted by project, priority or person, each has a row of its own.
- Board and backlog: keys for a new task and the next or previous one; on the board also for search.
- The task list and the board print as their content, without the menu, filters and buttons.
- Tables on tablets take less room, so fewer of them slide sideways. In the portfolio the project number and the client stand under the name there, so the table fits.
- Time approval: an entry whose hourly rate was entered by hand says so, without showing the amount (BL-065).
- Invoices API: the answer for one document includes the purchase order number and the delivery address (BL-099).
- Tablets: the time calendar fits upright and sideways, and the buttons beside a service report wrap.
- Absences: the approver sees on how many of the requested whole days time is booked already (BL-078).
- Quotes: five days before a sent quote runs out without a decision, the person who created it and the one who sent it are notified, once per version (BL-079).
- Projects: portfolio (BL-053). Under **Projects** > **Portfolio**, one table shows every project a person may open with customer, project lead, status, health (as on the project page), hours planned in the work packages and booked hours, the share of the hour budget used (only for people who may see the project budget), the next open milestone and the own fields shown in the list. Group by customer, project lead or status with a **Total** row per group, sort by any column, and filter by status and own fields; the view is in the address (`?group=customer`). At most 200 projects are shown in the chosen order; the totals cover all of them. Over the API: `GET /api/v1/projects/portfolio`. Saved views and a dashboard widget are still open.
- Chat: rules can post to the chat tool of the company (BL-064). The step **Post to the chat** sends a short text to the incoming webhook address of a room, with the usual `{{words}}` of the rule; an administrator adds, tests and removes the address under **Connections** or through `PUT/POST/DELETE /api/v1/connections/chat`. The address is kept encrypted and only its host is shown again; calls go only to a public https address, without redirects, and are queued, so a failure never stops the rule. Markup, links and mentions in the text are made harmless. Only who may manage settings can use the step; at most 30 messages go out in ten minutes. Off, and the step is not offered, until an address is added.
- Projects: own fields (BL-052). Under **Projects** > **Own fields**, an administrator defines up to 20 fields (text, number, date, choice from a list) with an order, **Required** and **Restricted**; restricted fields, their values and their filter are only for people who may see the project budget. The fields stand in the form and on the page of a project, optionally as a column in the list, and the list filters by an exact value. Changes to fields and values are in the audit log with the field name, never the value. Over the API: `GET` and `PUT /api/v1/projects/fields`, and `fields` in the project payload; `field[<id>]=<value>` filters the project list. Contracts and work packages are not covered yet.
- Invoices: **Preview** on a draft shows it as a PDF with the mark "Draft" across the page, without a number, a payment block or a sealed original; nothing is stored and no number is used. Issued documents keep their own original. Also over the API (`GET /api/v1/invoices/{invoice}/draft-preview`).
- Projects: the page **History** of a project shows, newest first, who created or changed the project, its contracts and its work packages and which fields were changed, built from the audit log; a field the reader may not see appears as restricted. The same data is served by `GET /api/v1/projects/{project}/history`. The audit log keeps field names, not old and new values (BL-056).
- Projects: **Paste from spreadsheet** creates several work packages from rows copied out of a spreadsheet: tab or semicolon separated, a column per name, planned hours or parent WBS code, a header row optional, a preview that marks every row, up to 200 rows, all rows or none. **Undo** takes the paste back as long as no time, timer, milestone, dependency or package below hangs on the new packages. Served by `POST /api/v1/projects/{project}/work-packages/paste` and `.../paste/undo`; both are audited (BL-055).
- Projects: the **undo of a paste** refuses when a rate rule, surcharge rule or service report is set for a pasted package, when one of them was edited or moved since the paste, and more than 24 hours after it, each with its own message in en, bs and de. The packages, their timers and recurring bookings are locked while the undo checks and removes, so a timer started meanwhile is not removed with them. The **History** keeps the created entries of the removed packages and shows the paste and the undo (BL-102).
- Admin: the policy for external sharing also covers the mails of invoices (also when a failed mail is sent again), dunning notices and the mail steps of automation rules; a refusal is audited by domain and a mail that waited in the queue is checked again (BL-101). Links copied by hand are still not judged.
- Admin: a policy for external sharing (BL-061). With **Allowed domains for external sharing** in Settings, quotes and sign-off requests are mailed, with their shared links, only to addresses of those domains; a refusal is audited by domain. **External sharing** lists the open links already mailed to other addresses and revokes one or all of them, also through the REST API.
- Tasks > Board: with rows by person, priority or parent, a card dragged into another row takes the person, priority or parent of that row (BL-098).
- Tests that every action in the workflows is pinned to a commit, every workflow sets its permissions and no run script holds a value of the event (BL-023).

### Fixed

- Timesheet week and day: a space again between the number and the name of a work package.
- Timesheet: a booking changes the entry the week cell shows, also when the cell holds drafts on two contracts (BL-114).
- Timesheet: drafts that meet in one row when a job is given are joined into one, and a returned entry without a role joins the draft of the main role.
- Time approval: time without a job counts to the main job when it is approved, and approved time never regroups.
- Time added by itself keeps the contract of now.
- Invoices: an invoice made from a service report rounds as the report does in the project view, a corrected one too.
- Absences: a half day is not shown as away, work done elsewhere (remote work, training, travel) is not shown as away, and two half days of two requests make a day away.
- On the `sync` queue a job no longer takes the company away from the request that dispatched it (BL-096).
- A draft keeps its delivery address when only the purchase order number is saved, and the other way round (also over the API).

## [0.15.0] „Una“ - 2026-12-15

### Changed

- The main menu is grouped by area; each group opens and closes and stays as the person left it (BL-093).
- Every module shows its views as the same tabs under the page title (BL-094).
- Page titles are headings for screen readers, header buttons wrap on phones and tables no longer push the page sideways (BL-095).

### Added

- Tasks: a new project can be made in the new task form, with name and customer, by who may make projects (BL-092).
- Tasks: the board has a quick filter, a choice of what a card shows, compact cards, a coloured edge by priority or due date, rows by priority or label, columns that fold, and a note on cards that stand still (BL-097, BL-090). The choice stays on the device of the person.
- Tasks: the view "Board" shows what was searched for over all projects, or the own tasks, with the steps each card can take (BL-091).
- Tasks > Reports: tasks done in each of the last twelve weeks and the middle number of days from creation and from start of work, per type, also without sprints (BL-090).
- Tasks: a task has a checklist, counted on its card (BL-097).
- Tasks > Board: who arranges a board says how many days a finished card stays on a Kanban board, and may share a display with the team, which people see until they choose their own (BL-090, BL-097). Cards can be wide and have an edge by task type.
- Tasks > Reports: the number of tasks in each stage at the end of each week and a diagram of the days each finished task took (BL-090).
- Projects: the work packages of a project as a board with the columns not started, in progress and closed (BL-091).
- Boards: on a phone or tablet a card can be dragged after a long press (BL-091).
- Tasks > Board: the edge of a card can be coloured by its label (BL-097).

### Fixed

- Rates: a tab is shown only when its page can be opened with the rights of the person.
- Tasks: the board over all projects keeps finished cards as long as their project says, not always 14 days.
- Tasks: folding a column no longer ends following the display the team shares.

## [0.14.0] „Povelja Kulina bana“ - 2026-12-14

### Added

- Quotes: a quote for somebody who is not a customer yet, entered with name, email and address in the dialog; the record becomes a customer when the quote is accepted (GS-01).
- Quotes: an accepted quote becomes an invoice draft with its lines and discounts, once, for a chosen service period and with the quote number on the document; with a project the hours are left to booked time (GS-06).
- Lists: quotes can be filtered by validity, and every list can be sorted in both directions (GS-05).
- Quotes: only tax classes of the seller's country are accepted, as on invoices.
- Lists: an export of more than 5,000 rows is refused with a message instead of leaving rows out, and the search finds every matching customer.
- Quotes: the invoice of a quote with a project belongs to that project; a fully credited invoice still counts, so the quote is not billed twice.
- Invoices: a discount per line and on the whole invoice, correct per tax rate, on the document, in the e-invoice (allowances), in credit notes and cancellations (GS-08).
- Invoices: send to any address with copies, an own subject and message and one extra attachment; a failed mail can be sent again (GS-09).
- Invoices: own opening and closing text per invoice (the document design gives the default; printed, sealed and in the e-invoice) and an internal note for the team that is never printed (GS-07).
- Quotes and invoices: search, filters by status, customer and period, order, and CSV or Excel export of the list, also over the API (GS-05).
- Quotes: send to typed addresses, with copy and blind copy (PDF only) and an own subject and message (GS-03).
- Quotes: duplicate a quote into a new draft, for the same or another customer of the same currency (GS-04).
- CRM: data of a prospect without an order is erased after the set time (12 months by default), with a notice 30 days before; keep or erase by hand (GS-02).
- Invoices > Design: own color, font, text size, logo, address side, column order and texts above and below the lines, sealed with the issued invoice (BL-067). REST API under `/api/v1/invoices/design`.
- Up to 10 own fields on invoices, printed on the PDF, the Word file and the e-invoice (BL-068). REST API under `/api/v1/invoices/{invoice}/fields`.
- CRM: logo of a customer, upload, replace and remove.

## [0.13.0] - 2026-12-12

### Added

- Sign-in with OpenID Connect, OAuth 2.0 apps with scopes and signed webhooks (PRD-INT-02, PRD-INT-06).

- For companies in the United States: sales tax by state, county, city and district with rates you enter, only where you have nexus, for goods and, where the state taxes them, services; exemption certificates with a file on the customer; the tax by place for your returns. REST API under `/api/v1/invoices/sales-tax` and `/api/v1/crm/companies/{company}/certificates` (PRD-US-02).
- Invoices: purchase order number and ship to address on drafts; US wording, payment terms, how to pay, late fee text and US Letter paper for companies in the United States (PRD-US-01, PRD-US-03).
- Invoices: take the tax out of prices that were entered with it (PRD-US-02).
- Absences: public holidays of the United States, California, Massachusetts and New York; vacation earned by month with a cap; carrying the days left into the next year for everybody; for companies in the United States, overtime by work week with the federal rules and those of California, Alaska and Colorado, for employees with and without overtime and contractors, as CSV for payroll (PRD-US-06).
- First day of the week in Admin > Settings, Sunday by default in the United States and Canada; mileage in miles and the date format en-US for companies in the United States (PRD-US-01).
- Invoices > Accounting: issued documents and payments as CSV, XLSX or IIF, statements of account for a customer as PDF, and the first month of the fiscal year in the settings. REST API under `/api/v1/invoices/accounting` (PRD-US-03, PRD-US-05).
- New module Tasks, switched on in Admin > Modules: epics, tasks and sub-tasks with own types, numbers such as PRO-12, labels, priorities, estimates, links, files, comments with mentions, watchers and a full history; boards with columns, limits and rows, a backlog in order, sprints with burndown and velocity. REST API with the scopes `work:read` and `work:write` (PRD-TASK-01, PRD-TASK-04, PRD-TASK-05).
- Tasks: time booked on a task goes into the timesheet, on its work package; the task shows booked against estimated (PRD-TASK-08).
- Tasks: own fields of the company (text, number, date, choice, several choices, person) per type and project (PRD-TASK-03).
- Tasks: a query language with suggestions while you write, kept and shared filters, filters on the dashboard, export as XLSX and CSV (PRD-TASK-06).
- Tasks: change many at once, change status, priority, assignee, due date and title in place, keyboard shortcuts that can be switched off (PRD-TASK-07).
- New module Automation, switched on in Admin > Modules: rules that act by themselves when a task is created, changed, moved or commented on, a week is handed in, an absence is asked for or approved, an invoice is issued, paid or overdue, or the hours of a contract run low. With a condition, up to 20 steps, texts that fill themselves in, a trial that changes nothing, a log, and a button in the task for rules started by hand. A rule may do only what its owner may do. REST API with the scopes `automation:read` and `automation:write` (PRD-AUTO-01, PRD-AUTO-03, PRD-AUTO-06, PRD-AUTO-07).
- New module Advanced automation (Business), switched on in Admin > Modules: rules on a schedule, also for every task a query finds, if/else, steps for sub-tasks and linked tasks, waits that know working days and holidays, approvals with a page of their own, e-mails, signed webhooks, incoming webhooks, invoice drafts and templates to start from. REST API with the scopes `automation_pro:read` and `automation_pro:write` (PRD-AUTO-01 to PRD-AUTO-05).
- Tasks: the query language knows the customer, for example `customer = "Demo"`; a comment counts as a change of the task (PRD-TASK-06).
- New module AI, switched on in Admin > Modules and then once more in Admin > AI, off until then: own provider and key of the company (chat completions, also on an own server, or messages), each use switched on with its model and the kinds of data it may send, names, addresses and numbers hidden before sending, limits per day, person and month, usage with cost, and a log of every call without its texts. REST API with the scopes `ai:read` and `ai:write` (PRD-AI-01 to PRD-AI-06, PRD-AI-15).
- Time tracking > My day: what you changed or commented on in tasks that day and have not booked; with AI, a clearer description you take or discard (PRD-AI-09).
- Advanced automation: the step "Ask AI" sorts, summarizes, extracts, writes or translates a text for the steps after it. E-mails, webhooks and invoice drafts with its answer need an approval first (PRD-AI-06, PRD-AI-07).
- New module Quote drafts (Business), switched on in Admin > Modules: AI proposes lines, hours and text of a quote from a request or a similar quote; prices come from your rates (PRD-AI-08).
- Absences: choose who approves for a person, with the deputy while that person is away and, if you want, a second approval by the company (PRD-ABS-03); warnings when colleagues are away, and of milestones and sprints in the same days (PRD-ABS-06). The backlog shows the free hours of the team in a sprint against the estimate (PRD-ABS-07).
- Projects > From a template: a gallery of 13 project templates in Bosnian, German and English with work packages, dates, milestones, dependencies and first tasks; save a project as a template of your own, export and import templates as JSON. REST API under `/api/v1/projects/templates` (PRD-TPL-01, PRD-PROJ-08).
- Projects > Plan: work packages, tasks and milestones over time, moved with the mouse, the keyboard or by date; dependencies of all four types with days between; scale from days to years, arranged by structure or person; PDF on A4, A3 or US Letter and PNG. REST API under `/api/v1/projects/{project}/plan` (PRD-GANTT-01, PRD-GANTT-02, PRD-GANTT-06, PRD-GANTT-08, PRD-PROJ-07).
- Tasks as a calendar by due date and as a timeline, for every search and filter (PRD-VIEW-01).
- New module Workflows, switched on in Admin > Modules: statuses and transitions with conditions, a designer with a diagram, versions and five templates. REST API with the scopes `workflow:read` and `workflow:write` (PRD-WF-01, PRD-WF-02, PRD-WF-03).
- New module Incoming e-invoices (Business), switched on in Admin > Modules: XRechnung, ZUGFeRD and Factur-X of suppliers by upload or from a mailbox of their own, shown in a readable view with what does not add up, kept unchanged, with a proposal for supplier, project, work package and cost category; confirmed costs show on the work package and contract of the project. REST API with the scopes `einvoice_inbound:read` and `einvoice_inbound:write` (PRD-INV-14).
- New module Customer sign-off (Business), switched on in Admin > Modules: customers read a service report behind a secure link without an account, write a comment or approve it; name, time, IP address and the fingerprint of the report are kept as evidence (PRD-REP-10).
- Absences > Working time: agreed hours per day of the week, target and booked hours per month and the overtime, with changes by hand and the new absence type "Time off for overtime" (PRD-TIME-12). Vacation is counted in the days a person works.
- Rates > Surcharges: for Saturday, Sunday, public holidays, night and on-call work, as percent of the rate or an amount per hour, for everybody, a customer, a project or a work package; shown to the customer in the report and on the invoice (PRD-RATE-05).
- Fixed: time valued later took the general rate in place of the rate of the contract it was booked on.
- Time tracking > Recurring bookings: time that comes back every week is proposed for the last two weeks, without holidays, absences and locked months, and booked only after you confirm it (PRD-TIME-07).
- Service reports by themselves: a rule with a schedule makes the reports of the last month, quarter or week and asks the project leads to approve them; template "Service reports at the end of the month" (PRD-REP-08, schedule: Business).
- Service reports: one click makes the reports of a period for every project with approved time, and one ZIP holds all of them as PDF, Word, Excel or CSV (PRD-REP-07).
- Invoices > Recurring invoices: retainers, maintenance and subscriptions every month, 3 months, 6 months or year, at the beginning of the period or after it. Every period gets one draft and a notice; a person checks and issues it (PRD-INV-01).
- New module Dunning (Business), switched on in Admin > Modules: overdue invoices with the day each reminder may go out, up to five levels with own texts in Bosnian, German and English, fees and default interest, letters as PDF and by e-mail together with the invoice, invoices on hold with a reason, and the REST API with the scopes `dunning:read` and `dunning:write` (PRD-INV-17).
- New module Expenses, switched on in Admin > Modules: mileage and per diems at agreed rates, hotel, transport, meals and other amounts with the tax on the receipt, receipts as PDF or image, approval by the project lead or a controller, approved expenses as lines on an invoice, without the tax on the receipt only where the company gets it back, converted at the rate of their day, and the REST API with the scopes `expenses:read` and `expenses:write` (S-0999).
- New module Quotes, switched on in Admin > Modules: quotes with hours by role, fixed items, materials and licenses, optional and alternative items, discounts per line and on the total, versions that stay as they were sent, cost and margin for who may see costs, the costing as XLSX with formulas, PDF and Word in the language of the customer, sending by e-mail, a link on which the customer accepts or declines online, and a project with contract, budget, work packages and agreed rates from an accepted quote. REST API with the scopes `quotes:read` and `quotes:write` (S-0995, S-0996, S-0997).
- New module Absences, switched on in Admin > Modules: ask for vacation, sick leave and other absences with half days and a deputy, approve or reject them with a reason, vacation per person and year, public holidays of the Federation of Bosnia and Herzegovina and of Baden-Württemberg, company days off, a team calendar that says only "absent" to who may not know the reason, and the REST API with the scopes `absences:read` and `absences:write`. Days off show in the timesheet; a whole approved day off takes no booking and starts no timer (S-0998).
- Admin > Users: edit name, address and roles of a person, send a password link, and delete a person without booked data; an invitation that ran out can be sent again (QA-61).
- Admin > Users: set a temporary password for a person whose invitation did not arrive; the account is active at once and the person chooses their own password at the first sign-in (QA-62).
- Admin > Users: reset the two-factor sign-in of a person who lost their phone (QA-63).
- About > What's new lists the release notes of every version, newest first, in the language of the user (QA-65).
- Currency (BAM, EUR, USD), country and region picked from lists for customers, projects and rates (QA-66).
- Invoices: correct an issued invoice (cancellation plus new draft), copy any invoice as a template, change the currency of a manual draft with automatic conversion at the rate of the day (QA-67).
- Security: laravel/framework 13.46.0, guzzle 8.6.5 and pdfparser 2.15.0 for the advisories of December 2026 (SEC-47).
- Palestine is named as a state (Palestina, Palestine, Palästina) in country lists and on documents (QA-68).
- REST API for the whole invoice life cycle with the new token scope `invoices:issue`, valid for 30 days at most; the audit log names the token and the address of every API action (BL-075, SEC-48 to SEC-51).
- Five wrong passwords from elsewhere no longer lock you out on a device you signed in with before (BL-008).
- A token that can issue invoices needs a current authenticator code when it is made, and its owner gets a mail (BL-076).
- Uses of shared links, and links that ended, are deleted after 12 months, or after the months set in Admin > Settings (BL-015).
- Security: people with two-factor sign-in confirm protected actions with a code from their authenticator app or a recovery code, no longer with the password (SEC-57). New recovery codes ask for a code too (SEC-58).
- Settings > Security: move two-factor sign-in to a new phone or app with a code of the old app or a recovery code, without another administrator. For a lost phone without recovery codes the operator has `projektrack:auth:reset-two-factor` (BL-077).
- Security: switching two-factor on asks for the password and switching it off for a code (SEC-61); an authenticator code works once in every case (SEC-62, SEC-63).
- Security: the secret of a confirmed authenticator app can no longer be shown or replaced with the password alone (SEC-52), and a remember-me cookie no longer clears failed sign-ins (SEC-53).
- Buttons in the brand color stay visible in light and dark mode (BL-024).
- Invoices in right to left languages keep numbers, bank details and amounts in order on PDF and Word (QA-37, QA-45).
- Invoices from Bosnia and Herzegovina to businesses in the EU carry the reverse charge notice next to the export notice; customers in Germany keep their German line.
- Invoices of a project show the project number and name on the PDF and the Word copy, and name the project in the e-invoice as BT-11 (ZUGFeRD and XRechnung CII and UBL, credit notes included). Cancellations and credit notes carry the project of their invoice (BL-066).
- Settings > Invoicing > Invoice design: Classic, Modern or Business. Every design carries the company logo and the brand color and prints the same content; the design and color are sealed with each invoice (BL-067).
- Invitations of new users are a mail of their own: who invited, the roles, a link valid for 7 days. Admin > Users can send an invitation again to a person who has not used it (BL-071).
- A new password, a new address or a deactivation ends every open invitation and password link of the account; expired links are deleted every night; at most one invitation a minute per person (SEC-39 to SEC-44).
- Admin > System check warns when mails do not leave the server or the queue stands still, and sends a test mail to the administrator (BL-071).
- Invoices shows a sample of the chosen design with the own seller data and a made-up customer, before the first invoice; nothing is numbered or stored (BL-071).
- Getting started asks for the seller data before the first invoice, and service reports are made with amounts by default (BL-071).
- Admin > Users links each person to their hourly rate and job role, right after the invitation (BL-071).
- A deactivated person is no longer offered or added as project member (BL-071).
- Admin > Modules: switch modules on and off for the organisation, with what they require; audited (BL-071).
- Admin > Users shows the last sign-in of each person and links to their sign-ins in the audit log.
- Dashboard charts: hours per week (billable and not billable, own or of the team) and net invoiced per month, each with a table view.
- Service reports: "Chart" shows the billed time of a report per person and per work package; also in the API with the new scope service_reports:read.
- API: list the modules and switch them on and off (`/api/v1/modules`), as Admin > Modules.
- Help on every page: the question mark opens the chapters of the guides about this page beside it, with a search through all guides, in Bosnian, English and German. Guided tours show how to book time, create a service report and set up a project (PRD-HELP-01, PRD-HELP-02).
- Documentation website per release in Bosnian, English and German with pictures made from the program: `php artisan projektrack:docs <folder>` (PRD-HELP-05).
- Time tracking > Calendar: the own time of a month with the totals of days and weeks (PRD-TIME-03).
- Time tracking > Without a network: note time on the way; it stays on the device and is booked once there is a network. Each person switches it on for an own device; logging out removes everything there (PRD-TIME-04).

### Upgrade notes

- A draft invoice previewed before the update is refused once as changed; open the preview again and issue it.

## [0.11.3] - unreleased

First release after 0.9. It also carries 0.10 and the repairs of 0.9.3, which were not released on their own. 0.11.0, 0.11.1 and 0.11.2 were built but never released. Release notes: `resources/release-notes/0.11/`.

### Added

- Contract totals count time at the contract its work package had when the time was booked; each time entry stores that contract. Rates, rounding, budget alerts and the contract preset of service reports follow it.
- A work package with sub-packages shows its figures including all packages below it, on the project page and in the API.
- Admin > Audit log: list with filters, export as CSV and XLSX, "Check now" for the chain of the company; REST endpoints for list, export and check.
- Admin > Users: lift a sign-in lock, audited; also over the API.
- Settings > Security: list of the own sessions, sign out one at a time (database session driver).
- Daily deletion of API tokens expired more than `API_TOKENS_PRUNE_AFTER_DAYS` (30) days.
- Release keys and license key in the build.
- Server guide in `bs`, `en` and `de`.

### Changed

- The authenticator app lists the code under the company brand.
- Password reset and e-mail verification mails sign with the brand; without `APP_NAME` the application name is the brand.
- Contract parts of a package value and of an invoice line always add up to it.

### Fixed

- The settings layout in right to left languages has the gap on the correct side.
- The system check no longer warns about an unencrypted database connection in the Docker stack; `DB_SAME_HOST` counts only for a service of the stack and is read as a boolean.
- The release build creates its output folder before writing the SBOM.
- Containers of the Docker stack start without ownership warnings in the log.
- On SQLite, transactions take the write lock when they begin, so two bookings in quick succession no longer end in a server error.

### Security

- Lifting a sign-in lock is limited to users with no more rights than the actor, never the own account, and keeps the growing lock time.
- The audit chain check reads a snapshot, so writes during the check do not report a break.
- Audit check and export are rate limited and run once per company at a time; the CSV export streams, the XLSX export holds at most 10,000 entries.
- The audit export on the web needs a form post; every manual check is audited.
- Sessions in the list are named with a key derived for this purpose only.
- The page of a password reset link checks the link first: an expired or used link says so and offers a new one instead of a form.
- The page of a reset link and the new password are answered after the same minimum time for any address and are limited to 20 tries a minute per address.

### Upgrade notes

- The update fills the contract of every existing time entry with the contract its work package has at the update. Approved service report snapshots stay unchanged.
- Codes already set up in authenticator apps keep their old label until renamed or set up again.

## [0.10.0] - not released separately (included in 0.11.2)

### Added

- Getting started: skip a step.
- Work packages: owner and assignees; planned cost with plan against approved time, value and cost.
- Totals per contract on the project page and in the API: approved time against the hour budget, billable time, sales value, cost, invoiced and not yet invoiced.
- Day view with timer.
- Screens for the rate of an entry and the end of a job role; rate source in the margin per entry.
- Service reports: presets per work package, contract and person of a project, periods week and quarter, contract and hour budget in the header, Arabic texts, generation over the API.
- Docker edge mode for several applications on one host.
- Setting `MAIL_REQUIRE_TLS`, on by default in the Docker stack and the plain hosting example.

### Changed

- The currency of a project is locked once it has approved time, a planned cost, a budget amount or an invoice.
- Sales values per work package are rounded once per work package and rate, as invoice lines are.
- A negative balance of not yet invoiced time shows as "Invoiced too much, to be credited".

### Fixed

- A first administrator can set up two-factor sign-in (texts and password change of the setup page were refused).
- The browser uses the ISO 4217 decimals of each currency; amounts of some currencies were shown and stored a hundred times off.
- Unreadable planned cost or hours are a field error, never sent.
- Approved reports are marked outdated when a correction changes a cell they hold, also after the package moved; reports of a person who left the project can be approved, versioned and generated.
- Documents use Western digits and isolate Latin text in right to left languages.

### Security

- Sales values and cost over the API need the scope `rates:read`, invoiced figures `invoices:read`, setting a planned cost `rates:write`.
- The Docker proxy no longer sends a `Via` header.
- Mail over STARTTLS refuses a server without TLS when `MAIL_REQUIRE_TLS` is set.
- Owners and assignees are checked under a lock and must be active members.

## [0.9.3] - not released separately (included in 0.11.2)

### Added

- Deactivation of users; their sessions, API tokens and shared links end.
- Correction of the end of a forgotten timer.
- Rounding and billable flag frozen at approval, minimum per cell, lock between month close and approval.
- Job role rates inside a contract or project rate, rate per entry, end of a job role, margin per entry.
- Invoices: number prefix and first number, nightly check for gaps and changed documents, Word copy marked as a copy, warnings for a differing tax country and corrected time, draft language from the customer.
- Credit notes: e-invoice type 381, take-back of a wrong credit note, status credited in full.
- Signed backups on plain hosting; system checks for a missed or unsigned backup and for tables without transactions; queued mails marked as failed on restore.

### Security

- Manual migrations and the Docker entrypoint take the lock, refuse a newer database and do not update without a backup.
- Module texts only after sign-in; clock check for license installs.

## [0.9.0] - unreleased

Founding Edition, Early Access. Planned for 01.12.2026. By decision C-06, only stories that passed the full Definition of Done are switched on. This list is what is built, not yet what is released.

### Added

- Core: modules per company, separate data per company, roles, project roles and field permissions.
- Sign-in: sessions, two-factor sign-in (TOTP) enforced per role, recovery codes.
- Audit log with a hash chain and a verification command.
- Settings, notifications, brand per company, light and dark mode.
- Invitations with roles, and a dashboard with figures of the modules.
- REST API v1 with personal access tokens and an OpenAPI document.
- Languages `bs`, `en` and `de`, own wording, own languages, regional formats, time zones, layout for right to left.
- Customers with contacts, sites and tax profile.
- Projects with team, contracts, work packages and budget alerts.
- Weekly timesheet, timer, approval, correction entries and month close.
- Sales rates and cost rates with validity, job roles, exchange rates and contribution margin. Values of approved time are frozen.
- Service reports from approved time as PDF, DOCX, XLSX and CSV. A generated report never changes.
- Invoices for sellers in Germany and Bosnia and Herzegovina: drafts from time or free, numbers without gaps, cancellation, partial credit notes, payments, open items, email, reference of an external fiscal system.
- Tax engine with tax cases and a documented choice by a person.
- E-invoices: ZUGFeRD and XRechnung (CII and UBL).
- Signed licenses with offline check, license screen, installation from a file.
- Sale of licenses on the licensor's own instance: plans, orders, invoice draft, file for offline signing. Not part of any customer release.
- What is new, under About.
- Installation on plain hosting from the ZIP; encrypted backup and restore.
- Docker Compose stack; operations commands for install, backup, restore and update with rollback.
- Signed release pipeline with checksums and SBOM.
- Synthetic sample data: `php artisan projektrack:demo <slug>`.
- Quick starts in `bs`, `en` and `de`; installation guide for plain hosting in the same languages.

### Security

- No page can be indexed, no referrer is sent, nothing is revealed about the software before sign-in.
- Strict content security policy, no third-party requests.
- Shared links with limits; system check of the installation from outside.
- Credit notes never exceed the invoice.

### Known issues

- Legal notices on invoices need confirmation by an accountant.
- E-invoices are not checked with KoSIT or veraPDF.
- Runs of the business modules on MySQL, MariaDB and PostgreSQL, with Docker and on Apache are still open.
- Full list: `resources/release-notes/0.9/en.md`.
