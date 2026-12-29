# E20: Repairs and small gaps (release 0.31)

Format and Definition of Done as in `E02-owner-requests-21-12-2026.md`; what holds for every story stands in `E12-documents-money-0.27.md`. Scope: open entries of `docs/backlog.md` that need nobody outside, beside the platform stories S-1867 to S-1884 (`E14-platform-0.31.md`), which are not repeated here.
The code was read on 29.12.2026. Names of classes are those of the main branch. The branch of 0.31 does not have the last repairs of 0.30 yet (for example `resources/js/lib/decimal.ts` and the newer `DocxTemplate`), so main is merged into it before the first of these stories starts.

"Before 0.32" means: must be done before people from outside get accounts (service desk, 0.32). The test is whether an outside person with an account makes the gap worse, not whether the story has to do with security.

Size: S is up to one day, M is up to two days for one developer. No story is larger. Edition: C is Community, B is Business. Source, priority, size, edition and reviews of each story stand in this table only.

| Story  | What a person can do                                  | Source                   | Priority | Size | Edition | Security | Finance | Before 0.32 | Builds on                                    |
| ------ | ----------------------------------------------------- | ------------------------ | -------- | ---- | ------- | -------- | ------- | ----------- | -------------------------------------------- |
| S-1944 | Type an amount and have it mean the same everywhere   | BL-251, BL-253 (part)    | Must     | M    | C, B    | no       | yes     | no          | `decimal.ts`, `ProSteps`, `ProjectInput`     |
| S-1945 | See what a costing sheet does not take over           | BL-253 (part), BL-224    | Should   | S    | C       | no       | yes     | no          | `CostingReader`                              |
| S-1946 | Send a quote only as it was seen                      | BL-257                   | Must     | S    | C       | yes      | yes     | no          | `Quotes::seen()`, `Quotes::preview()`        |
| S-1947 | Give out Word files that hold nothing unseen          | BL-254                   | Must     | S    | C       | yes      | no      | yes         | `DocxTemplate::fill()`                       |
| S-1948 | Never have two names that differ only in capitals     | BL-255                   | Should   | S    | C       | no       | no      | no          | `Departments`, `DocumentLooks`               |
| S-1949 | Run the Docker stack with limits and few rights       | BL-238, BL-018, 019, 027 | Must     | M    | C       | yes      | no      | yes         | `compose.yaml`, `Dockerfile`                 |
| S-1950 | See the real address of a visitor over IPv6           | BL-238, BL-020           | Must     | M    | C       | yes      | no      | yes         | `compose.yaml`, `Doctor`                     |
| S-1951 | Have the finished stack tested from outside           | BL-238, BL-021, 022, 023 | Must     | M    | C       | yes      | no      | yes         | `tests/docker/stack.sh`, crawl of S-0988     |
| S-1952 | Run the Docker stack on PHP 8.5                       | ADR-0001                 | Should   | M    | C       | yes      | no      | no          | `Dockerfile`, `ci.yml`, S-1949               |
| S-1953 | See the total while typing a contract or an expense   | BL-185                   | Could    | S    | C       | no       | yes     | no          | S-1800, `Amount::line()`                     |
| S-1954 | Tell sample tasks from real ones                      | BL-187                   | Could    | S    | C       | no       | no      | no          | `Samples`, `IssueReader`                     |
| S-1955 | Enter times and days the way I write them             | BL-188, BL-189           | Should   | M    | C       | no       | yes     | no          | `dates.ts`, `TextField.vue`                  |
| S-1956 | Ask every employee for a passkey                      | BL-190, PRD-ONB-08       | Should   | M    | C       | yes      | no      | no          | `TwoFactorRequirement`, `Passkeys`           |
| S-1957 | Correct a wrong note beside an issued invoice         | BL-198, BL-211           | Should   | M    | C       | no       | yes     | no          | `InvoiceDelivery`, `Invoices`                |
| S-1958 | Keep down payments within the quote                   | BL-212, BL-208           | Should   | M    | C       | no       | yes     | no          | `Advances`, `Orders`                         |
| S-1959 | Find any task for the week, by keyboard and by API    | BL-213, BL-227           | Should   | M    | C       | yes      | yes     | no          | `TasksInWeek`                                |
| S-1960 | Trust the lists of expenses and reports               | BL-228                   | Should   | S    | C       | yes      | no      | no          | `ExpenseViews`, `ReportViews`, `Expenses`    |
| S-1961 | Be forgotten in the list of late changes too          | BL-229, NFR-SEC-08       | Should   | S    | C       | yes      | no      | no          | `PersonalTime`, `TimeEntryChange`            |
| S-1962 | See who decides on leave, and for whom it was decided | BL-250, BL-226           | Should   | M    | C       | yes      | no      | no          | `Approvers`, `Members`, `Absences::behalf()` |
| S-1963 | Have days, figures and names of a paper read right    | BL-243, BL-247, BL-249   | Could    | M    | B       | yes      | yes     | no          | `Evidence`                                   |
| S-1964 | Get one balance for leave by the hour                 | BL-256, BL-248           | Should   | M    | C       | no       | yes     | no          | `CarryOver`, `DayParts`                      |
| S-1965 | Take a chosen file out again and read long names      | BL-252                   | Could    | S    | C       | no       | no      | no          | `FileDrop.vue`, `Team.vue`                   |
| S-1966 | Put finished tasks away without deleting them         | BL-111 (part)            | Could    | M    | C       | yes      | no      | no          | `Issues`, `Bulk`, `IssueReader`              |
| S-1967 | See what the operator did, in a log of its own        | BL-002                   | Should   | M    | C       | yes      | no      | no          | `AuditLog`, `ChainVerifier`, `AuditAnchor`   |
| S-1968 | Have a database that refuses to change the audit log  | BL-003                   | Should   | M    | C       | yes      | no      | no          | `create_audit_tables`, S-1967                |
| S-1969 | Take away a signed state of the audit log each day    | BL-001                   | Could    | M    | C       | yes      | no      | no          | S-1967, `projektrack:audit:verify`           |

6 Must, 14 Should, 6 Could; 9 of size S and 17 of size M, together up to 43 days.

## Order of building

0. Merge main into the branch of 0.31.
1. Before 0.32, not to be cut: S-1949, S-1950, S-1951, S-1947. S-1951 comes after the first two, since it tests what they change.
2. Money: S-1944, S-1945, S-1946, S-1958, S-1957.
3. S-1952 right after S-1949 (same file), when the owner has decided.
4. Rights and privacy: S-1961, S-1962, S-1960, S-1956.
5. Work of the day: S-1959, S-1955, S-1964, S-1948.
6. Audit log: S-1967, S-1968, S-1969, in this order.
7. The rest at any time.

## Proposed cut

This is too much beside the 18 stories of E14. The six Must stories take up to 10 days and stay in 0.31. If time is short, these go first, in this order:

1. S-1954, S-1953, S-1965, S-1963, S-1966, S-1969 (Could, up to 9 days). People have a way around each.
2. S-1967 and S-1968, together or not at all (up to 4 days). They fit better in a release that touches few tables.
3. S-1956, S-1948, S-1960, S-1955 (up to 6 days).

What is cut goes to the next release with room, as a whole. S-1947, S-1949, S-1950 and S-1951 are not cut: without them the accounts of 0.32 wait.

## S-1944 Type an amount and have it mean the same everywhere

Persona: Selma, who keeps the budgets and writes the rules of Demo d.o.o.

User story: As a person who types amounts, I want "1.500,00" to mean fifteen hundred on every page, so that no budget and no rule works with another number than mine.

What exists: `readDecimal()` in `resources/js/lib/decimal.ts` reads an amount in the format of the person; invoices, quotes, rates and the catalog use it. Two places do not. The windows of a project and of a contract send `parseHours(x) ?? x` and `minor(x) ?? x`: what cannot be read (six digits of hours, eleven of money) goes to the server as it was typed, and `ProjectInput` takes the digits as minutes or as minor units. The invoice step of a rule (`ProSteps`) only turns a comma into a point, so "1.500,00" is refused when the rule runs, days after it was saved.

New: hours and money that cannot be read are refused at the field, in words, and never sent as a number of another unit. The invoice step reads its price with the format of the person who writes the rule, when the rule is saved, and stores it in one spelling. A rule that already holds a price nobody can read is shown as needing attention in the list of rules.

```gherkin
Scenario: A price in a rule
  Given Selma uses Bosnian formats
  When she saves a rule with an invoice draft at "1.500,00"
  Then the rule holds 1500.00, and the page shows "1.500,00" again
  And the draft the rule makes has a price of 1.500,00 BAM

Scenario: The same text in English formats
  Given Emir uses English formats
  When he types "1.500" as the price in a rule
  Then the field says that an amount has at most two digits after the point, and nothing is saved

Scenario: Hours that are too large
  Given the window of a project
  When Selma types "100000" as the budget in hours
  Then the field says what the largest budget is, and the project keeps its old budget
  And 100000 is never stored as minutes

Scenario: Money that is too large
  Given the window of a contract in BAM
  When Selma types "12345678901" as the budget
  Then the field refuses it, and it is never stored as 123,456,789.01 BAM

Scenario: A rule from before
  Given a rule saved with the price "1.500,00" before this release
  When Selma opens the list of rules
  Then the rule is marked "The price cannot be read", with a link to the step
  And no draft is made from it until a person has saved it again

Scenario: Without the right
  Given Amra may see rules but not change them
  Then she can read the price, and saving by page or API is answered with 403
```

Finance review: the largest amounts, and that every place ends in minor units with a currency.

Not in this story: the assistant. It already leaves "1.500" empty because it can be read two ways (`Evidence::read()`).

## S-1945 See what a costing sheet does not take over

Persona: Lena, who works on prices in a spreadsheet and loads it back into the quote.

User story: As a person who calculates in a sheet, I want to be told what was not taken from it, so that I do not send a quote with a price I never meant.

What exists: `CostingReader` finds a row by its hidden key and shows a preview before anything is taken. A cell with the text "1.234" is read as 1.234, although Lena may have meant 1,234. The description in a row is read but not compared, so a new row written over an old one keeps the old text in the quote.

New: a price that stands in its cell as text and can be read two ways is not taken; the preview names the cell. A row whose description differs from the line gets a note in the preview: the price is taken, the text is not.

```gherkin
Scenario: A sheet with numbers
  Given a sheet of a draft where the price of line 2 is the number 1234.5
  When Lena loads it
  Then the preview shows 1.234,50 EUR for line 2, without a note

Scenario: Text that can mean two prices
  Given the price of line 2 is the text "1.234"
  When Lena loads the sheet
  Then the preview names the cell and says that it holds text that can be read two ways
  And line 2 keeps its old price until she corrects the cell or types the price

Scenario: Another text in the row
  Given line 3 is "Setup" and its row in the sheet now says "Training"
  When Lena loads the sheet
  Then the preview shows a note at line 3 with both texts, and says that the text stays "Setup"

Scenario: A sheet from before the last change
  Given the quote was changed after the sheet was exported
  When Lena loads the sheet
  Then it is refused as today, and nothing changes

Scenario: Without the right
  Given Emir may read quotes but not change them
  Then loading a sheet is not offered, and the API answers 403
```

Finance review: which spellings count as unclear.

## S-1946 Send a quote only as it was seen

Persona: Amra, who checks a quote and sends it a minute later.

User story: As a person who sends quotes, I want the quote to go out exactly as I saw it, so that no wrong address and no other tax reaches a customer under my name.

What exists: `Quotes::seen()` makes a mark of what the page showed (title, version, lines, texts, files, design), and `Quotes::send()` refuses when it no longer fits. The mark leaves out the customer, the own company, the tax and the total. When a colleague changes the address of the customer or the tax rate in between, the quote goes out with the new values and nobody has seen them.

New: the mark covers everything `Quotes::preview()` seals: buyer, seller, tax groups, net and gross. The message names what changed.

```gherkin
Scenario: Nothing changed
  Given Amra has the draft Q-2027-0014 open
  When she sends it
  Then it goes out as today, with no new question

Scenario: The address changed meanwhile
  Given Amra has the draft open with the address "Ulica 1, Travnik"
  And Selma changes the address of the customer to "Ulica 9, Vitez"
  When Amra sends the quote
  Then it is not sent, and the page says that the customer was changed and shows the new address
  And after a look she can send it

Scenario: The tax changed meanwhile
  Given the draft showed 17 % and 1.170,00 BAM
  And the customer gets a VAT number that changes the tax case
  When Amra sends the quote
  Then it is not sent, and the page shows the new tax and the new total

Scenario: Sending by API
  Given an app sends a quote with the mark of an old state
  Then the answer is 409 with the parts that changed, and nothing is sent

Scenario: A quote that is already out
  Given a quote sent last week
  When the address of the customer changes
  Then the sent quote stays as it was sealed

Scenario: Another company
  Given a quote of another company
  Then sending it is answered with 404
```

Security review: that no way of sending passes the check. Finance review: tax and total.

## S-1947 Give out Word files that hold nothing unseen

Persona: Selma, who made a Word template from an old file and does not know what is still inside.

User story: As a person who uploads a template, I want customers to get only what the document shows, so that nothing left over from an old file goes out with it.

What exists: `DocxTemplate` keeps a list of the parts it knows, leaves out others and writes the properties anew. A part of the general type under another name that nothing refers to (for example `word/core.xml`) stays in the file the customer gets.

New: when a report is filled, only parts that can be reached from the main document stay; all others are dropped. The upload is not refused, since office programs leave such parts behind too; the page says how many were dropped. Templates uploaded earlier are covered, because it is done when filling.

This has to be ready before 0.32: once customers fetch files by themselves, nobody looks at a file before it leaves.

```gherkin
Scenario: A part nobody refers to
  Given a template that holds "word/core.xml" with the name "Mia" and no relation to it
  When a service report is written with it
  Then the file the customer gets does not hold that part

Scenario: Everything the document needs stays
  Given a template with a header, a footer, a picture and own styles
  When a service report is written with it
  Then the file opens in an office program without a repair, and looks as before

Scenario: Selma is told
  When she uploads a template with two such parts
  Then the template is saved, and the page says that 2 parts nothing refers to will not go out

Scenario: Text that no page shows
  Given a file with the name "Mia" in a header for the first page, and "Different first page" is off
  When Selma uploads it
  Then it is refused, and she reads which text is in a header that is switched off
  And the same holds for text hidden by a style or in a footnote

Scenario: A template from before
  Given a template uploaded with 0.29
  When a new report is written with it
  Then the part is dropped as well, and so is text that no page shows

Scenario: Sealed reports stay
  Given a report that was approved and sealed earlier
  Then its file is not changed

Scenario: Without the right
  Given Emir may write reports but not manage templates
  Then uploading a template by page or API is answered with 403
```

Security review: the way of following relations, circles and names in other letter cases included.

## S-1948 Never have two names that differ only in capitals

Persona: Selma, who sets up departments while Emir does the same.

User story: As a person who sets up the company, I want a name to exist once, however it is written, so that nobody has to choose between "Service" and "service".

What exists: `Departments` compares names in small letters, but looks without a lock when a new one is added. `DocumentLooks::save()` locks the rows that exist, which does not stop two new ones. Two people who save in the same moment both get through on PostgreSQL and SQLite.

New: both places lock one row of the company before they look. Names that already differ only in capitals are left alone and shown with a hint; nobody's data is renamed by an update.

```gherkin
Scenario: One after the other
  Given a department "Service"
  When Selma adds "SERVICE"
  Then the field says that this name exists already

Scenario: In the same moment
  Given no department "Service"
  When Selma adds "Service" and Emir adds "service" in the same moment
  Then exactly one is saved, and the other person reads that the name exists already
  And this holds on MySQL, MariaDB, PostgreSQL and SQLite

Scenario: Looks of documents
  Given 19 of 20 looks exist
  When two people add one each in the same moment
  Then there are 20 looks, and the second person reads that no more fit

Scenario: Names from before
  Given the departments "Service" and "service" exist already
  When Selma opens the list
  Then both are there, with a hint that they differ only in capitals
  And both can be renamed, but not to the name of the other

Scenario: Another company
  Given Muster GmbH has a department "Service"
  Then Demo d.o.o. can add "Service" as well, and learns nothing of the other

Scenario: Without the right
  Given Emir may not manage departments
  Then adding one by page or API is answered with 403
```

## S-1949 Run the Docker stack with limits and few rights

Persona: Mia, who runs Projektrack for Demo d.o.o. on one server with other programs.

User story: As the person who runs the server, I want each part of the stack to have only the memory and the rights it needs, so that one part that fails or is broken into does not take the others with it.

What exists: the parts of the application run read-only, without extra rights and as a normal user (`compose.yaml`). The database and the cache have only `no-new-privileges`. No part has a limit for memory, processors or processes. The base images of the `Dockerfile` and the images of the stack are named by tag, not by digest. `projektrack update` checks the signature of an image, `projektrack install` does not.

New: limits for every part, with values that can be changed in `.env`; the database and the cache give up the rights they do not need and get a read-only file system with the few folders they write to; every image is named with its digest, and the weekly audit tells which one has to be renewed for the next release; `install` checks the signature the way `update` does.

```gherkin
Scenario: A normal start
  Given a server with 4 GB of memory
  When Mia starts the stack with the values that come with it
  Then every part becomes healthy, and a restore of a backup and the scan of a 25 MB file work

Scenario: One part wants too much
  Given a job that takes more memory than its part may have
  Then only that part is stopped and started again
  And the login page answers all the time

Scenario: The cache is full
  Given the cache holds as much as it may
  Then it is not ended, and no lock of the sign-in and no waiting job is lost
  And it takes nothing new until there is room; the system check warned before

Scenario: The database has few rights
  When the test asks the running database for its rights
  Then it has only those named in the file, and cannot write outside its data and its folder for temporary files

Scenario: An image that was changed
  Given the image of the application does not fit its signature
  When Mia runs "projektrack install"
  Then nothing is started, and she reads that the image is not from the maker

Scenario: An image without a digest
  When a change names an image by tag only
  Then the CI fails and names the line

Scenario: An installation from before
  Given a stack of 0.30 with its own values in ".env"
  When Mia updates it
  Then her values stay, and the new limits have values without her doing anything
```

Security review: the rights that stay, and why each is needed.

## S-1950 See the real address of a visitor over IPv6

Persona: Mia, whose server can be reached over IPv4 and IPv6.

User story: As the person who runs the server, I want the program to see the real address of every visitor, so that the lock after wrong passwords hits the right one and the list of allowed addresses can be trusted.

What exists: the network of the stack is IPv4 only, and `PROXY_IP` is the only address whose word about the visitor is believed. When a server is reached over IPv6, Docker can hand the visit on with the address of its own gateway. All those visitors then look like one: one person with wrong passwords locks out the others, the audit log names the gateway, and the allowed addresses of S-1883 either let everybody in or nobody.

New: the network of the stack has IPv6 as well, switched on where the server has it. The system check warns when sign-ins come from the address of the gateway. The guide says what to do on a server without IPv6 in Docker.

```gherkin
Scenario: A visit over IPv6
  Given a server with IPv6 and the stack with its normal values
  When a person at 2001:db8::25 signs in
  Then the audit log names 2001:db8::25

Scenario: Wrong passwords
  Given somebody at 2001:db8:0:66::66 is locked out after wrong passwords
  Then every other address of the network 2001:db8:0:66::/64 is locked out too, because it is the same subscriber
  When a person at 2001:db8::25 signs in
  Then the sign-in works

Scenario: An own address that changes
  Given Mia opens the list of sign-in networks from 2001:db8:10:5::a1b2
  When she adds a network
  Then the page suggests 2001:db8:10:5::/64 and says why

Scenario: Only IPv4
  Given a server without IPv6
  When Mia starts the stack
  Then it starts as before, and visitors over IPv4 are named with their own address

Scenario: The address of the gateway
  Given visits arrive with the address of the gateway
  When the system check runs
  Then it warns that visitors cannot be told apart and links to the guide
  And the warning stands before the switch for allowed addresses, so that nobody locks out everybody

Scenario: A visitor who claims an address
  Given a visitor sends a header that names another address as his own
  Then the header is not believed, and the audit log names the real address

Scenario: Who sees the warning
  Given Amra is an employee without the right for the system check
  Then she sees neither the warning nor an address
```

Security review: which proxies are believed, over both kinds of address.

## S-1951 Have the finished stack tested from outside

Persona: Emir, who puts a release together.

User story: As the person who releases, I want the finished stack to be tested the way an outsider sees it, so that a mistake in the web server is found before a stranger finds it.

What exists: `stack.sh` and `edge.sh` in `tests/docker` check the headers of the login page, of files, redirects and missing pages. The crawl of all pages (S-0988) runs against the built-in server and not against the stack. For a wrong host name only "not 200" is checked, not its headers. Semgrep reads the workflow files; a linter for them is missing.

New: the crawl runs against the stack too, signed out and signed in. Every answer is checked for the headers of invisibility and for a name, a version or a path that gives something away, the answer to a wrong host name (421) included. A linter for the workflow files runs in the CI, pinned like the other tools.

```gherkin
Scenario: The whole stack is clean
  When the crawl runs signed out and signed in against the stack of the release
  Then every answer has "X-Robots-Tag" with all six words and "Referrer-Policy: no-referrer"
  And no answer before the login names the product, a version or a framework

Scenario: A wrong host name
  When a request asks for the host "example.test"
  Then the answer is 421 with the same headers and an empty or neutral text

Scenario: A page without the header
  Given a change that removes the header from downloads
  When the CI runs
  Then it fails and names the address

Scenario: A mistake in a workflow
  Given a workflow file with an unknown key or an unsafe use of a title in a script
  When the CI runs
  Then the linter fails and names file and line

Scenario: A stranger looks for pages
  Given nobody is signed in
  When the crawl asks for 50 pages that need a person
  Then each answers the same way as a page that does not exist or leads to the login, and none shows data

Scenario: How long it takes
  When the job runs before a release
  Then it ends within 20 minutes, and it does not run on every push
```

Security review: the list of what counts as giving something away.

## S-1952 Run the Docker stack on PHP 8.5

Persona: Mia, who wants a version that is looked after for years.

User story: As the person who runs the server, I want the stack to use the PHP version that gets repairs, so that I am not on an old one a year from now.

What exists: `composer.json` allows 8.4 and 8.5. The CI runs the tests on 8.5 with all databases, but only before a release. The image is still `php:8.4-fpm-alpine`, although ADR-0001 already says that 8.5 is used in the Docker image. Active support of 8.4 ends on 31.12.2026, repairs of security go on until 31.12.2028. Plain hosting keeps 8.4 as the lowest version.

New: the image is built on 8.5. The tests in the browser, the speed test and the test of the stack run on 8.5 too; static checks and the test of plain hosting stay on 8.4, so that nothing is used that 8.4 does not know.

Waits for decision 1 of the owner.

```gherkin
Scenario: An update
  Given a stack of 0.30 with data, on PHP 8.4
  When Mia updates it
  Then the About page of an administrator names PHP 8.5, and all data is there

Scenario: The way back
  Given the update fails while it starts
  Then the stack goes back to the old image with PHP 8.4 and the old data, as today

Scenario: Documents are the same
  Given an issued invoice, a sealed report and a quote made on 8.4
  When they are made again as a test on 8.5
  Then amounts, texts and the check of the PDF/A file give the same result

Scenario: Plain hosting on 8.4
  Given a web host with PHP 8.4
  When Emir installs the release there
  Then it installs and runs, and the test of plain hosting passes

Scenario: Notices of the new version
  When all tests run on 8.5
  Then none writes a notice about something that is no longer to be used in code of the program

Scenario: Before the login
  Then no page and no header names PHP or its version
```

Security review: the extensions of the image and their versions.

## S-1953 See the total while typing a contract or an expense

Persona: Lena, who enters a trip of 312 kilometers.

User story: As a person who types amounts, I want to see what they come to, so that I notice a wrong number before I save.

What exists: a draft of an invoice shows its total while typing (S-1800). The window of a contract shows no value of the hours it holds. An expense for kilometers shows its amount only after saving (`Expenses`, `Amount::line()`).

New: both windows show the total, marked as not saved. The server works it out with the same code that saves, so there is one place that counts.

```gherkin
Scenario: Kilometers
  Given a rate of 0,42 EUR for a kilometer
  When Lena types 312
  Then she sees 131,04 EUR, marked as not saved, and the saved expense has the same amount

Scenario: A contract
  Given a contract with one rate of 90,00 EUR
  When Selma types a budget of 40 hours
  Then she sees 3.600,00 EUR for the hours beside the budget in money

Scenario: A contract with several rates
  Given a contract with a rate for each role
  Then no single value is shown, and the window says why

Scenario: Something that cannot be read
  When Lena types "31x"
  Then the total goes away, and the field says what is wrong

Scenario: Rates are not for everybody
  Given Emir may change the contract but not see rates
  Then neither the window nor the API shows him the value

Scenario: Nothing typed yet
  Given an empty window
  Then no total is shown, not even 0,00
```

Finance review: that the total and the saved amount come from the same calculation.

## S-1954 Tell sample tasks from real ones

Persona: Amra, who tries the program with the samples and gets her first real tasks.

User story: As a new person, I want to see which tasks are only samples, so that I do not work on one by mistake.

What exists: customers and projects of the samples carry a mark in their name (`Samples::mark()`), tasks do not (`SampleTasks`). In "My tasks" and on the start page they look like real ones. The table `sample_records` knows them all.

New: a small badge "Sample" at the task in lists, on the board, in search and on the task itself. It comes from `sample_records`, so titles are not changed and removing the samples works as today.

```gherkin
Scenario: In my tasks
  Given Amra has a sample task and a real one
  When she opens "My tasks"
  Then only the sample has the badge "Sample"

Scenario: Read aloud
  When a screen reader reads the row
  Then it says "Sample" with the title

Scenario: A renamed sample
  Given Amra changed the title of a sample task
  Then the badge stays until the samples are removed

Scenario: After removing the samples
  When Selma removes the samples
  Then no badge is left, and the real task is still there

Scenario: No samples
  Given a company that never loaded samples
  Then no list shows a badge, and none asks the table for each row

Scenario: By API
  When an app reads the tasks
  Then each has a field that says whether it is a sample, and it sees only tasks the person may see
```

## S-1955 Enter times and days the way I write them

Persona: Selma, who forgot to stop her timer yesterday and asks for a free afternoon.

User story: As a person who enters times and days, I want to type them the way I write them, so that I do not have to think about the format of the browser.

What exists: days have a field of their own in the format of the person (S-1807), which reads numbers only (`parseDay()` in `dates.ts`). Times are still fields of the browser: two in the request for leave (`Absences.vue`) and the end of a forgotten timer (`TimerBar.vue`). They follow the language of the browser, not that of the person.

New: a field for a time in the format of the person (24 hours, or 12 with AM and PM), used in these three places. The field for a day also takes words: today, tomorrow, yesterday, a weekday, "in 3 days", "in two weeks". The words come from the language files. The server gets the same spelling as today; words never reach it.

```gherkin
Scenario: A time
  Given Selma uses 24 hours
  When she types "1630" or "16:30" as the end of her timer
  Then the field shows "16:30", and the time booked ends then in her time zone

Scenario: Twelve hours
  Given Lena uses English formats with 12 hours
  When she types "4:30 pm"
  Then the field shows "4:30 PM", and the same moment is stored

Scenario: Words for a day
  Given today is Tuesday, 5.1.2027
  When Selma types "sutra" and Lena types "in two weeks"
  Then the fields show 6.1.2027 and 19.1.2027 before anything is saved

Scenario: A time that does not exist
  Given the clock goes forward in the night to 28.3.2027
  When Selma types 28.3.2027 and 02:30 as the end of her timer
  Then the field says that this time does not exist on that day

Scenario: A word nobody knows
  When Selma types "someday"
  Then the field says which spellings it takes, and her text stays

Scenario: By keyboard and right to left
  Given the page is in Arabic
  Then the field can be used with the keyboard alone, and the time stands in the right order

Scenario: The time of somebody else
  Given the timer of Emir
  Then Selma cannot stop it, by page or by API
```

Finance review: the times that end as booked minutes, on the days the clock changes.

## S-1956 Ask every employee for a passkey

Persona: Mia, who wants nobody to lose the company to a stolen password.

User story: As an administrator, I want to ask all employees for a passkey, so that a false login page gets nothing it can use.

What exists: people can register passkeys (`App\Auth\Passkeys\Passkeys`). A second factor can be required for a role or for rights that weigh more (`TwoFactorRequirement`, `EnsureTwoFactorEnrolled`). Nothing asks everybody for a passkey.

New: a setting of the company, off by default: "Every employee signs in with a passkey", with a first day it counts from. Until then people see a reminder with the day. From then on a person without a passkey can sign in with password and code, but gets only to the page where a passkey is registered. An administrator can except a person, with a reason. Portal accounts are not asked.

```gherkin
Scenario: The days before
  Given Mia switches it on with 15.2.2027 as the first day
  When Amra signs in on 3.2.2027 without a passkey
  Then she can work, and a line says that she needs a passkey from 15.2.2027

Scenario: From the day on
  Given it is 15.2.2027 and Amra has no passkey
  When she signs in with password and code
  Then she gets only to the page for passkeys, and after registering one she can go on

Scenario: Nobody locks himself out
  Given Mia has no passkey
  When she wants to switch it on
  Then the page asks her to register one first

Scenario: A device without passkeys
  Given Emir works at a computer that cannot do passkeys
  When Mia excepts him with the reason "Old workshop computer"
  Then he signs in with password and code, and the exception and its reason are in the audit log

Scenario: The address of the company changes
  Given passkeys belong to the old address
  When Mia changes the address
  Then she is told before that everybody needs a new passkey, and people can sign in with password and code to register it

Scenario: Outside people
  Given Lena has a portal account of a customer
  Then she is not asked for a passkey

Scenario: Without the right
  Given Amra is an employee
  Then she can neither change the setting nor see who has no passkey
```

Security review: all ways to sign in, the reset of a password and the exceptions included.

## S-1957 Correct a wrong note beside an issued invoice

Persona: Selma, who noted that an invoice was handed over on the wrong day.

User story: As a person who keeps the invoices, I want to correct what I noted by hand, so that the history is right and still shows what happened.

What exists: `InvoiceController::recordHandover()` stores how and when an invoice was handed over (`InvoiceDelivery`), and the history of the customer shows it. It cannot be corrected. The number of the fiscal system is entered by hand too (`Invoices::setFiscalReference()`), and nothing says when the same number stands on another invoice.

New: a note of handing over can be marked as wrong, with a reason. It stays visible, struck through, and no longer counts; a new one can be added. When the same fiscal number stands on another invoice, a hint names that invoice; saving stays possible, since a device can count anew. The invoice itself never changes.

```gherkin
Scenario: Wrong day
  Given Selma noted that INV-2027-0007 was handed over on 12.1.2027
  When she marks the note as wrong with the reason "Wrong day" and adds 11.1.2027
  Then the history shows both, the first struck through with reason, name and time
  And only 11.1.2027 counts as handed over

Scenario: Without a reason
  When she marks the note as wrong and gives no reason
  Then the field asks for one, and nothing changes

Scenario: Sent by mail
  Given an invoice that the program sent by mail
  Then this entry cannot be marked as wrong, since it was not written by hand

Scenario: The same fiscal number
  Given INV-2027-0003 has the fiscal number 118
  When Selma enters 118 on INV-2027-0009
  Then a hint names INV-2027-0003, and she can save or correct it

Scenario: A number in another company
  Given Muster GmbH has an invoice with the fiscal number 118
  Then Selma of Demo d.o.o. gets no hint

Scenario: Without the right
  Given Emir may read invoices but not issue them
  Then he sees the history, and marking a note by page or API is answered with 403
```

Finance review: that the issued invoice, its number and its file are untouched.

## S-1958 Keep down payments within the quote

Persona: Selma, who writes the second down payment for a large project.

User story: As a person who writes invoices, I want the program to stop me when the down payments together exceed the quote, so that no customer pays more in advance than was agreed.

What exists: a single down payment is checked against the quote. For all of them together there is only a warning on the draft (`advance_more` in `Advances::left()`). Separately, the draft for an order of a license offers to take off a down payment; its total then no longer fits the order, and `Orders::settles()` sends the order to a person to look at.

New: issuing a down payment is refused when all down payments of the quote, less what was credited or cancelled, come to more than the quote. A draft of a license order no longer offers down payments.

```gherkin
Scenario: Up to the last cent
  Given a quote of 10.000,00 BAM net and an issued down payment of 6.000,00 BAM
  When Selma issues a second one of 4.000,00 BAM
  Then it is issued

Scenario: One cent more
  Given the same quote and the first down payment
  When she issues one of 4.000,01 BAM
  Then it is refused, and the message says that 4.000,00 BAM are left

Scenario: After a cancellation
  Given the down payment of 6.000,00 BAM was cancelled
  Then 10.000,00 BAM are left again

Scenario: In the same moment
  Given 4.000,00 BAM are left
  When Selma and Amra each issue 4.000,00 BAM in the same moment
  Then exactly one is issued, and no number is lost

Scenario: Already too much
  Given a quote whose down payments exceed it since before this release
  Then nothing issued changes, the page names the sum, and no further down payment can be issued

Scenario: An order of a license
  Given a draft for the order of a license and a paid down payment of the same customer
  Then the draft does not offer to take it off
  And after payment the order is recognised as paid

Scenario: Without the right
  Given Emir may not issue invoices
  Then issuing by page or API is answered with 403
```

Finance review: net or gross as the limit, currencies, and quotes with several tax rates.

## S-1959 Find any task for the week, by keyboard and by API

Persona: Amra, who books her week on Friday and knows a task only by one word.

User story: As an employee, I want to find any task I may book on and enter my hours without a mouse, so that the week is done in minutes.

What exists: `TasksInWeek::find()` reads the 50 newest matches and only then looks which can be booked, so with a common word a task can stay hidden. The arrow keys stop at a cell that cannot be changed. An app cannot search for tasks to add to the week.

New: the search looks only among tasks whose work package can be booked by this person, and then takes the first ten. The arrow keys go past closed cells. The API has the same search.

```gherkin
Scenario: A common word
  Given 80 tasks with "backup" that Amra cannot book on, and one older task she can
  When she types "backup" in the week
  Then she sees the one task she can book on

Scenario: Three steps
  Given the week is open
  When she chooses the task found, types 1:30 in the cell of today and leaves it
  Then the time is saved, in no more than three steps after the search

Scenario: Past a closed day
  Given Tuesday is approved and cannot be changed
  When she is in the cell of Monday and presses the arrow to the next day
  Then she is in the cell of Wednesday, and in Arabic the other arrow does the same

Scenario: Nothing found
  When she types "xyz"
  Then the list says that no task she can book on fits, and offers to book on a work package

Scenario: By API
  Given an app with the right to read time
  When it asks for tasks for the week with "backup"
  Then it gets the same tasks as the page, at most ten

Scenario: What she may not see
  Given a task in a project Amra does not belong to, and one of another company
  Then neither the page nor the API names them, not even by number
```

Security review: that the search says nothing about tasks that cannot be seen. Finance review: that the way of booking is the one of today.

## S-1960 Trust the lists of expenses and reports

Persona: Lena, who looks for the expenses that were sent back.

User story: As a person who works with lists, I want a filter to show what it says, so that nothing is forgotten because a list left it out.

What exists: the list of expenses knows waiting, open and paid, but not rejected (`ExpenseViews`). The filter of service reports by customer goes by the customer the project has today (`ReportViews`): it leaves out reports on a person, and an old report shows the new customer of its project. Giving back an expense that is no longer there to give back reports success with 0 (`Expenses::giveBack()`).

New: a filter "Rejected". The filter by customer uses the customer that is sealed in an approved report, and that of the project for a draft; a report on a person is found when its time belongs to projects of that customer only. When nothing was given back, the page says so.

```gherkin
Scenario: Rejected expenses
  Given one of Lena's expenses was rejected with the reason "Receipt missing"
  When she chooses "Rejected"
  Then she sees it with the reason, and a way to correct and hand it in again

Scenario: The customer of an old report
  Given an approved report for Muster GmbH, whose project now belongs to Demo d.o.o.
  When Selma filters by Muster GmbH
  Then the report is there, under the name it was approved with
  And it is not there when she filters by Demo d.o.o.

Scenario: A report on a person
  Given a report on Emir with time for Muster GmbH only
  When Selma filters by Muster GmbH
  Then it is in the list

Scenario: A report with time for two customers
  Given a report on Emir with time for two customers
  Then the filter by one of them leaves it out, and the list says that reports with several customers are not shown

Scenario: Nothing to give back
  Given Amra already approved an expense that Selma still sees as waiting
  When Selma gives it back
  Then she reads that it was decided by somebody else, and the list is loaded again

Scenario: What others may not see
  Given Emir may see only his own expenses and reports
  Then no filter and no API shows him those of others or their number
```

Security review: that a filter by customer names no customer a person may not see.

## S-1961 Be forgotten in the list of late changes too

Persona: Emir, who left the company and asked for his data to be deleted.

User story: As a person whose data was deleted, I want no list to lead back to me, so that deleted means deleted.

What exists: a change of time after its day is kept in `time_entry_changes`, without a name. Its field "cell" is a hash made from the id of the person, the day, the project, the work package and the job. Who knows the ids can work out whose it is. `PersonalTime::forget()` deletes timer, repeated bookings and proposals, but does not touch these rows. The field is used only to put changes of one cell together (`EntryTotals`).

New: when a person is made nameless, each of the hashes in question is replaced by a random value, the same for the same cell, so the figures of late changes stay. A migration does it once for people who were made nameless before.

```gherkin
Scenario: Made nameless
  Given Emir has 5 late changes in 3 cells
  When his data is deleted
  Then the 5 rows are still there with 3 different values
  And none can be worked out from his id, the day and the project

Scenario: The figures stay
  Given the project showed 6:30 hours of late changes
  When Emir's data is deleted
  Then it still shows 6:30 hours

Scenario: People from before
  Given a person whose data was deleted with 0.29
  When the update has run
  Then the rows of that person are replaced as well, and running it twice changes nothing

Scenario: Others stay as they are
  Given Amra has late changes in the same project
  Then her rows are not touched

Scenario: An unfinished deletion
  Given deleting stops halfway because of an error
  Then nothing of it is kept, and it can be started again

Scenario: Without the right
  Given Selma may not delete the data of people
  Then the page and the API answer 403
```

Security review: that no other table without a name leads back in the same way.

## S-1962 See who decides on leave, and for whom it was decided

Persona: Selma, who leads a project and wonders why requests for leave do not reach her.

User story: As a lead, I want to see whether my place counts for leave, so that I ask for the right thing instead of waiting.

What exists: a company can let leads decide on leave (`Approvers`). A place given by another lead, or one older than 0.29, does not count (`Memberships::entrusted()`), which is right, but the page of the team does not say so. Separately, when a deputy decides, the audit log names the person he stands in for (`Absences::behalf()`). When that person's own absence ends in the same moment, the name can be missing.

New: the page of the team shows at each lead whether the place counts for leave and why not, to people who may manage the team or leave. An administrator can confirm a place with one click. In a decision the name of the person stood in for is worked out once, together with the right to decide, and stored in the same step.

```gherkin
Scenario: A place that does not count
  Given Emir made Selma a lead of the project
  When an administrator opens the team
  Then it says at Selma "Does not decide on leave: added by a lead"

Scenario: Confirmed
  When the administrator confirms the place
  Then new requests for leave of the team reach Selma, and the audit log names who confirmed

Scenario: A place from before
  Given a lead whose place is older than 0.29
  Then the reason says that the place is older than this rule, and it can be confirmed in the same way

Scenario: The company does not use it
  Given leads do not decide on leave in this company
  Then the page of the team shows nothing about it

Scenario: A deputy decides
  Given Amra stands in for Selma until today
  When Amra approves a request in the moment Selma's absence ends
  Then the decision either names Selma as the person stood in for, or it is refused with a reason
  And it never counts without a name

Scenario: Nobody helps himself
  Given Selma is a lead and not an administrator
  Then she sees the reason at her own place, but cannot confirm it by page or API
```

Security review: who may confirm, and the decision in the same moment on PostgreSQL.

## S-1963 Have days, figures and names of a paper read right

Persona: Mia, who gives the assistant a scanned invoice from abroad.

User story: As a person who lets papers be read, I want what is clear on the page to be filled in and what is not clear to stay empty, so that I correct less and trust more.

Edition: Business, only when the company switched on AI. Without it the same forms are filled in by hand.

What exists: `Evidence` compares each value with the line it is said to stand in. "12/04/2026" stays empty, because it can be April or December, also when another day of the same paper shows the order. "1 119,00" can be read as one figure where a table has two. "- 50,00" at the start of a line is taken as 50. The name "x.ba" counts as read where only "a@x.ba" stands. A short trade name in place of the full name holds the bank account back.

New: when another day in the same paper can be read only one way (for example 25/03/2026), its order holds for all days with the same sign. A minus at the start of a line leaves the figure empty with a note. A part of an address is no name. A bank account is offered when the short name is contained in the full name as whole words; the note says so.

```gherkin
Scenario: Another day settles it
  Given a paper with 12/04/2026 as its day and 25/04/2026 as the day it is due
  When it is read
  Then its day is proposed as 12.4.2026, with a note that the other day showed the order

Scenario: Nothing settles it
  Given a paper with only 12/04/2026
  Then the day stays empty, with a note that it can be read two ways

Scenario: Two days that contradict each other
  Given a paper with 25/03/2026 and 03/25/2026
  Then neither order is taken, and 12/04/2026 stays empty

Scenario: A minus at the start of a line
  Given a line "- 50,00"
  Then no amount of 50,00 is proposed, and the note shows the line

Scenario: A part of an address
  Given only "info@demo.example" stands on the paper
  Then "demo.example" is not proposed as the name of a company

Scenario: A short name
  Given the customer is "Muster GmbH" and the paper says "Muster" beside the bank account
  Then the account is proposed with a note that the name is shorter, and nothing is saved before Mia confirms it

Scenario: Who may
  Given Emir has no right to use the assistant
  Then the page does not offer it, and the API answers 403
```

Security review: that an account of a stranger is not proposed because of a word both names have. Finance review: days and figures.

Not in this story: figures with a space in a table of one line. Both readings are possible; the place stands beside the value and a person confirms.

## S-1964 Get one balance for leave by the hour

Persona: Lena, who takes leave by the hour and works 7 hours and 12 minutes on a normal day.

User story: As an employee with leave by the hour, I want to see one balance on every page and after the turn of the year, so that I can rely on it.

What exists: `DayParts` keeps the parts of a day as whole numbers. The carry-over calls something half a day within 15 parts (`CarryOver::ROUNDING`), the pages within half a minute, so after many absences on an uneven day the preview and the entry can differ by half a day. The audit log and the export of personal data write the part of a day with a float, though nothing is counted from it. Two more points stand in BL-248: leave in California after 31.3.2027 that was asked for before 0.29 takes one day too few, and nobody measured how long the hours of a department take over several years.

New: one rule for "half a day", in `DayParts`, used by the pages, the preview and the entry. Parts are written as whole numbers. The page that manages leave names the absences of the California case, and a person asks for them anew or corrects the balance by hand; nothing is recounted by itself. The speed is measured with 50 people over 5 years.

```gherkin
Scenario: Preview and entry are the same
  Given Lena took 17 absences by the hour on days of 7:12 hours
  When the carry-over for 2026 is shown and then done
  Then the preview, the entry and her own page show the same days

Scenario: Exactly at the edge
  Given what is left lies half a minute, and in a second case a full minute, beside half a day
  Then all three places decide each case the same way

Scenario: A carry-over from before
  Given a carry-over that was entered with 0.30
  Then it stays as it is, and the next year starts from it

Scenario: The California case
  Given an absence over 31.3.2027 in California that was asked for before 0.29
  When Selma opens the management of leave
  Then it is named with the one day it takes too few
  And no balance changes until she does something

Scenario: No such absence
  Given a company without people in California
  Then the page shows nothing about it

Scenario: Speed
  Given 50 people with absences of 5 years
  When the hours of their department are shown
  Then the answer comes within 300 ms, or the story ends with a number and a proposal

Scenario: Without the right
  Given Emir is an employee
  Then he sees his own balance only, by page and by API
```

Finance review: the edge of half a day and the case of California.

## S-1965 Take a chosen file out again and read long names

Persona: Amra, who chose the wrong receipt on her tablet.

User story: As a person who adds a file, I want to take it out again, so that I do not have to close the window and start anew.

What exists: `FileDrop.vue` is used on 13 pages. A chosen file can only be replaced. Some pages name the kinds of files, but not the largest size. In the calendar of the team a long name is cut off, and the full one is shown only under a mouse (`Team.vue`).

New: a button "Take out" beside the chosen file. Every page names kinds and largest size, from the value the server checks. A tap on a name in the calendar shows it in full.

```gherkin
Scenario: Take it out
  Given Amra chose "receipt.pdf" for an expense
  When she presses "Take out"
  Then the field is empty again, the rest of the form stays, and saving sends no file

Scenario: Too large
  Given a receipt may have 10 MB
  When she chooses one of 12 MB
  Then the field says so at once and names the 10 MB, without sending it

Scenario: By keyboard
  Given a file is chosen
  Then "Take out" can be reached and used with the keyboard, and the focus is on the field afterwards

Scenario: A long name on a tablet
  Given a person named "Amra Begovic-Hadzihasanovic" and a width of 768 px
  When a finger taps the name in the calendar
  Then the full name is shown, and a second tap closes it

Scenario: Nothing chosen
  Given an empty field
  Then there is no button "Take out"

Scenario: A file that is already saved
  Given an expense that was handed in with its receipt
  Then "Take out" is not offered, since it is only for files not sent yet

Scenario: Without the right
  Given Emir may not see the calendar of the team
  Then the page and the API answer 403, and no name is shown
```

## S-1966 Put finished tasks away without deleting them

Persona: Emir, whose board is full of tasks that were done long ago.

User story: As a person who keeps a project in order, I want to put finished tasks away, so that lists show what is still to do and nothing is lost.

What exists: tasks can be deleted and brought back for 90 days (`Issues::delete()`, `Issues::restore()`), and up to 200 can be changed together (`Bulk`). There is nothing between "in every list" and "deleted".

New: finished tasks can be archived, one, several, or all of a project that were done before a day. An archived task is left out of lists, boards and proposals, can be found with the filter "Archived" and by its number, and can be taken back. It cannot be changed while archived. Time booked on it stays and counts.

```gherkin
Scenario: All that is long done
  Given a project with 340 tasks done before 1.10.2026 and 25 open ones
  When Emir archives all that were done before that day
  Then he is told the number 340 first, the list shows the open ones, and a message offers to undo it

Scenario: An open task
  When he wants to archive a task that is not done
  Then it is refused, with the reason

Scenario: Find it again
  When Amra opens an archived task by its number or with the filter "Archived"
  Then she sees it marked as archived, with its comments, files and time

Scenario: Take it back
  When Emir takes it back
  Then it is in the lists again, with the state it had

Scenario: Time stays
  Given 12:00 hours were booked on archived tasks
  Then the figures of the project and the invoices do not change

Scenario: Nothing archived yet
  Given a project without archived tasks
  When Emir chooses the filter "Archived"
  Then the page says that there are none, and what archiving is for

Scenario: Without the right
  Given Lena may only comment on tasks
  Then archiving is not offered, the API answers 403, and she finds no archived task she could not see before
```

Security review: that search, API, files and rules treat an archived task with the rights of today.

## S-1967 See what the operator did, in a log of its own

Persona: Mia, who runs one installation for several companies.

User story: As the operator, I want backups, restores, installs and updates written to a log of the installation, so that I can prove what was done to the server without mixing it with the log of a company.

What exists: every company has its own chain in `audit_log` (`AuditLog`, `ChainVerifier`, `AuditAnchor`). What belongs to the whole installation is written into the log of the company named in `DOCTOR_OPERATOR_TENANT`; when it is not set, some of it is recorded nowhere (`routes/console.php` says so for a license).

New: a second chain for the installation, with tables and a key part of its own, checked by the same command. Backup, restore, install, snapshot, update and license are written there. The operator sees it as a list to read in the system check. The way entries of companies are hashed does not change; a test with fixed values makes sure of it before anything else is touched. Old entries stay where they are.

```gherkin
Scenario: A backup
  When Mia makes a backup
  Then the log of the installation has an entry with file name and time, and no company has one

Scenario: No operator company is set
  Given DOCTOR_OPERATOR_TENANT is empty
  When a license is installed
  Then the entry is in the log of the installation all the same

Scenario: Somebody changes an entry
  Given an entry was changed in the database
  When "projektrack:audit:verify" runs
  Then it names the log of the installation and the first entry that is wrong

Scenario: Logs of companies stay valid
  Given a log with entries of 0.30
  When the update has run
  Then the check passes for every company, and no hash has changed

Scenario: After a restore
  Given a backup of yesterday is restored
  Then the restore is written as the next entry, and the check does not report the older log as cut

Scenario: Before the first entry
  Given a new installation before its first backup
  Then the list says that nothing was recorded yet, except the install itself

Scenario: Who may see it
  Given Selma is an administrator of a company that is not the operator
  Then neither the page nor the API shows her the log or that it exists
```

Security review: the key part, the write before the tables exist (an update records before it migrates), and what a file name may tell.

## S-1968 Have a database that refuses to change the audit log

Persona: Mia, who has to show an auditor that nobody can rewrite the log.

User story: As the operator, I want the database itself to refuse a change to the audit log, so that a fault in the program or a stolen password of the application cannot rewrite it quietly.

What exists: with Docker the user of the application has only the rights to read and to add rows of `audit_log` (`entrypoint.sh`). On plain hosting there is one user who may do everything, so only the check of the chain finds a change afterwards. Deleting the data of a company keeps the log already (`DataAreas::ALWAYS_KEPT`).

New: triggers that refuse to change or delete a row, for MySQL, MariaDB, PostgreSQL and SQLite, on both logs. Some web hosts do not allow triggers: then the update goes on without them, and the system check says so. A backup is restored by writing the tables anew, so the restore and the way back of an update set the triggers again. The Docker user gets the same limits for the tables of S-1967.

```gherkin
Scenario: A change is refused
  Given plain hosting with MySQL
  When somebody runs an update or a delete on a row of "audit_log" with the user of the application
  Then the database refuses it, and the row is as before

Scenario: Adding goes on
  When people sign in and save
  Then entries are added as before, on all four databases

Scenario: The host does not allow triggers
  Given a web host where creating a trigger is refused
  When the update runs
  Then it finishes, and the system check says that the database does not protect the log, with a link to the guide

Scenario: A restore
  Given a backup of a company with triggers in place
  When Mia restores it
  Then it works, and afterwards a change of a row is refused again

Scenario: Deleting the data of a company
  When Selma deletes the data of her company for a new start
  Then it works, and the log stays complete

Scenario: The way back of an update
  Given an update that fails after the triggers were set
  Then the old state comes back in full, and the log is as it was

Scenario: Who sees the finding
  Given Amra has no right for the system check
  Then she does not see that the protection is missing
```

Security review: that a person with the right to change tables can still remove a trigger, and that the guide says so plainly. The check of the chain stays necessary.

Note for building: creating a trigger ends an open transaction on MySQL, so these tests need a database of their own and do not run together with the others.

## S-1969 Take away a signed state of the audit log each day

Persona: Mia, who keeps the backups of the installation in another place.

User story: As the operator, I want a small signed file each day that says where the audit log stood, so that I can prove later that nothing before that day was changed, even by somebody who had the whole server.

What exists: an anchor beside the database names the newest entry (`AuditAnchor`). It lies on the same server and is made with the key of the application, so who has the server can write a new one. A restore removes it.

New: once a day the program writes one line for each log (day, number of the last entry, its hash) and signs it with a key pair made only for this. The files are kept in a folder that a restore does not touch, go out with the backup, and can be downloaded by the operator. The open key is shown once to be kept elsewhere. `projektrack:audit:verify` takes such a file and says whether the log still fits it. Nothing is sent anywhere.

Waits for decision 2 of the owner.

```gherkin
Scenario: Each day
  Given the scheduler runs
  When a day has ended
  Then there is one signed file for it, with one line for each log and no names of people or companies

Scenario: The log still fits
  Given the file of 1.2.2027 and its open key from Mia's safe
  When she checks the log with it on 1.6.2027
  Then the answer says that everything up to 1.2.2027 is unchanged

Scenario: The log was written anew
  Given somebody with the whole server wrote the chain and its anchor anew
  When Mia checks with the file she keeps elsewhere
  Then the answer names the log that does not fit and the day

Scenario: Another key
  Given a file signed with a key that is not Mia's
  Then the check refuses the file and does not look further

Scenario: After a restore
  Given a backup of 10.2.2027 was restored and Mia checks with the file of 15.2.2027
  Then the answer says that the log ends before this file, and names the restore from the log of the installation

Scenario: The first day
  Given no file was made yet
  Then the page says when the first one comes and how to keep the open key

Scenario: Who may
  Given Selma is an administrator of a company that is not the operator
  Then she can neither download the files nor see the open key
```

Security review: where the closed key lies, how it is changed, and what the file proves and what it does not.

## Decisions of the owner

1. **PHP 8.5 in the Docker image** (S-1952). Recommended: yes, in 0.31. ADR-0001 already says so, the tests run on it with all databases, and active support of 8.4 ends on 31.12.2026. Plain hosting keeps 8.4 as its lowest version.
2. **A key pair for the audit log** (S-1969), the same question as decision 6 of E14. Recommended: yes, made at the update, the closed key in a file beside `.env`, the open key kept by the operator in another place. It proves something only when the open key and the files really lie elsewhere. If nobody will do that, S-1969 is left out.
3. **Which stories wait.** Recommended: the cut above. The six Must stories and as many Should stories as fit stay in 0.31; the Could stories go first, then S-1967 and S-1968 together.

Decided here, since best practice is clear: parts of a Word file that nothing refers to are dropped, not refused (S-1947); the passkey is asked from employees only and is off by default (S-1956); the same fiscal number gives a hint and stops nothing (S-1957).

## Left out, and why

- **Bringing back deleted tasks (BL-111).** Built already with S-1794: undo at once, a list of deleted tasks for 90 days, by page and API. BL-111 can be shortened.
- **The rest of BL-111:** selecting all that match, comments and followers for many, tasks from pasted text, managing labels, the order of sprints, several people on one task, import from a spreadsheet. No number is left here; archiving (S-1966) takes away the most common reason for the first. Tasks by mail belong to 0.32.
- **A limit for the size of scripts in the CI (NFR-PERF-03) and a test of two licenses installed at once (BL-028).** Both are tests without anything a person can do. They are done with S-1951 when time is left, otherwise they stay open.
- **"1 119,00" in one line (BL-247, first part).** It cannot be decided from the line. The place is shown and a person confirms.
- **BL-013, BL-014, BL-017.** E14 proposes to close BL-013 and to leave BL-014; nothing new was found.
- **Archiving closed projects (BL-062).** It touches retention and invoices and needs the accountant first.
- **BL-128, BL-206, BL-207, BL-215, BL-217, BL-219.** They wait for the accountant.
- **BL-242, BL-244, BL-246** are planned with 0.33, **BL-209, BL-216** with 0.34, **BL-241** with 0.36 (E15).
