# E23: Projects without a client (0.36)

Format and Definition of Done as in `E02-owner-requests-21-12-2026.md`; what holds for every story stands in `E12-documents-money-0.27.md`. The code was read on 31.12.2026, as it is for 0.35. Nothing of this belongs to 0.35.

Request of the owner, 31.12.2026: a company also works for itself. It builds a product, runs a campaign, organises itself. Today every project must have a client, so such work is kept with the own company as its client, or not at all.

**Solution.** The client becomes optional. A project is **for a client** or **internal**. Tasks, boards, plan, time, approvals, documents and products work the same for both. There is no new module and no new entry in the menu.

| What                 | When                                                                             |
| -------------------- | -------------------------------------------------------------------------------- |
| Project for a client | Somebody outside the company orders and pays                                     |
| Internal project     | Work for the own company: product, campaign, organisation, training              |
| Product              | Holds several projects that build the same thing; they can be internal ones, too |

## Stories

| Story  | What a person can do                                       | Priority | Size | Edition   | Security | Finance | Builds on |
| ------ | ---------------------------------------------------------- | -------- | ---- | --------- | -------- | ------- | --------- |
| S-2118 | Make a project without a client                            | Must     | L    | Community | yes      | yes     |           |
| S-2119 | Keep internal hours and expenses out of what clients pay   | Must     | M    | Community | no       | yes     | S-2118    |
| S-2120 | Find internal projects and tell them apart                 | Must     | M    | Community | no       | yes     | S-2118    |
| S-2121 | Add the client later, or take it off                       | Must     | M    | Community | yes      | yes     | S-2119    |
| S-2122 | Be sure that nobody outside sees an internal project       | Must     | S    | Community | yes      | no      | S-2118    |
| S-2123 | Start own work from a template                             | Should   | S    | Community | no       | no      | S-2118    |
| S-2124 | Read what an internal project is, and see it at the choice | Should   | S    | Community | no       | no      | S-2118    |

S is up to one day, M up to two days, L up to three days. By these sizes at most 12 days for one developer: 10 for the Musts, 2 for the Shoulds, without reviews, repairs and the tests before the release.

## The data model

1. **One fact in one column.** `projects.company_id` may be null, and null means internal. There is no second column for the kind: two columns could contradict each other, and every reader would have to know which one counts. The API and the pages show `kind` (`client` or `internal`), read from this column and stored nowhere.
2. **No client, no bill.** Without a client the billing model is always `internal`. The model `Project` sets it when it is saved, so no way of writing can miss it. The figures (`Figures.php:421`), the health (`HealthRules.php:336`) and the invoices (`Invoices.php:258`) know this value already.
3. **A client with the billing model `internal` stays allowed**, for work given for free and for the projects that companies keep this way today. The value stays, its label becomes "Not charged", because "internal" names the kind from now on.
4. **An internal project has no contract.** A contract is an agreement with a client. Time on a contract counts as work at an agreed price (`Revenue.php:222`), and that would be wrong here.
5. **A work package of an internal project is never billable.** `WorkPackage` ensures it when it is saved, and `ProjectDirectory` answers `billable: false` for every package of an internal project. So the approval of time is right even if a row says something else.
6. **Rights stay as they are.** Who may make a project may make an internal one. Changing between the two says who pays, so it takes `projects.contracts.manage`, as changing the client does today.

**Migration.** One statement, `foreignUlid('company_id')->nullable()->change()`, and no change of data. The foreign key and the index stay; with null the key is not checked, on all four databases. The same change to a column with a foreign key runs on all of them already (`2026_12_26_110000_create_license_changes_and_checkouts.php:26`, `2027_01_14_100000_reports_over_projects.php:22`). SQLite rebuilds the table, and `projects` has children that are deleted with it, so the test counts packages, members and contracts before and after.

**Going back.** `down()` changes nothing and says so in a comment, because the column cannot be closed again without losing internal projects. A failed update restores the snapshot, from before the first internal project. Later the way back is the backup, as for every release (`docs/admin/plain-hosting.md`): the older version refuses the newer database. So this file does not promise that 0.35 can run with internal projects.

## What is refused, and why

| What                                                           | Answer for an internal project                            | Reason                                                                            |
| -------------------------------------------------------------- | --------------------------------------------------------- | --------------------------------------------------------------------------------- |
| Invoice from time, invoice from a report, down payment         | Not offered; the API answers 422 and says why             | An invoice needs somebody who pays, with an address and a tax status              |
| Quote                                                          | Nothing to do: a quote has a client and makes its project | A quote is an offer to somebody                                                   |
| Contract                                                       | Not offered; 422                                          | An agreement needs two sides                                                      |
| Service report of the project, of a package or a person in it  | Not offered; 422; a batch leaves the project out          | It proves work to a client, gets a number and leads to a signature and an invoice |
| Report on all time of one person                               | Works as today and holds internal hours                   | It is for the inside and is never sent                                            |
| Sending a status report                                        | Approve and download work; sending is not offered; 422    | Only contacts of the client may get it, and there are none                        |
| Asking a client in a rule                                      | Refused as today: no client                               | There is nobody to ask                                                            |
| Request of the service desk, and the usual project of a client | Not offered, as today                                     | Only projects of the same client are                                              |
| Portal                                                         | Shows no project, no name and no number of it             | A contact sees only what belongs to the own company                               |
| Expense that a client pays                                     | The choice is not there and is stored as no               | Nobody pays it                                                                    |

## What has to change

Paths are from the root of the repository. First the type changes: `company_id` is `string|null` in `ProjectDirectory`. The analysis of the code then names every reader that expects a client, and slice 1 is done when it names none. Null stays null and never becomes an empty text. An array is not asked with null as its key, because PHP 8.5 warns about it.

### Pages and contracts that expect a client

The list of projects, the portfolio, the page of a project and the figures would fail for everybody as soon as one internal project exists. The others would show or hand on an empty client.

| Place                                                                                                     | What happens there                                                                   |
| --------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------ |
| `modules/Projects/Http/ProjectView.php:63,73,104,109,155,159`                                             | List and page: name only where there is a client, no rates of contracts, no rounding |
| `modules/Projects/Http/PortfolioView.php:115,127,145`                                                     | Portfolio: the group "Internal", last                                                |
| `modules/Projects/Http/ProjectController.php:39,121,122`                                                  | Filter by kind; the form does not add an empty client                                |
| `modules/Projects/Http/StatusReportController.php:73`                                                     | No contacts                                                                          |
| `modules/Projects/Domain/ProjectFigures.php:137,208,211`                                                  | Figures by client: one row "Internal" with an id of its own                          |
| `modules/Projects/Domain/ProjectAutomation.php:48,49`                                                     | Rules: the word for the client says "Internal", the condition gets an empty list     |
| `modules/Projects/Domain/Directory.php:135,236,253`                                                       | Hands out null everywhere; today one place says an empty text and the others the id  |
| `modules/Projects/Contracts/ContractRates.php:22,32` and `modules/Rates/Domain/RatesInForce.php:41,61,72` | Take null; the level of the client falls away                                        |
| `ee/modules/Signoff/Http/SignoffController.php:35,36,77`                                                  | No addresses                                                                         |

### Money and time

| Place                                                                                                            | What happens there                                                                 |
| ---------------------------------------------------------------------------------------------------------------- | ---------------------------------------------------------------------------------- |
| `modules/Invoices/Domain/Invoices.php:147,255,349`                                                               | Refuse with a reason before anything is read, with the project locked              |
| `modules/Invoices/Http/InvoiceController.php:175,392,393`                                                        | Offers only projects of clients; a down payment for an internal one is refused     |
| `modules/Invoices/Http/InvoiceTime.php:61`                                                                       | The assistant offers only projects of clients                                      |
| `modules/Projects/Domain/WorkBreakdown.php:82`                                                                   | Pasted packages are billable today without asking                                  |
| `modules/Projects/Domain/Templates.php:154,218`                                                                  | A template makes packages billable when it says nothing; see S-2123                |
| `modules/Projects/Domain/SampleProjects.php:62,69`                                                               | Samples always have a client; one internal sample is added                         |
| `modules/Projects/Http/WorkPackageController.php:39,203`                                                         | "Billable" is refused in an internal project                                       |
| `modules/Projects/Http/ContractController.php:77`                                                                | No contract in an internal project                                                 |
| `modules/Projects/Domain/Figures.php:421`                                                                        | Cost is shown, income and margin are left out, not shown as "unknown"              |
| `modules/Rates/Domain/Rates.php:74,268`, `Surcharges.php:53`                                                     | No level of the client; the cost of an hour is valued as before                    |
| `modules/Rates/Domain/Margins.php:54`                                                                            | No margin, as today for this billing model                                         |
| `modules/Expenses/Domain/Expenses.php:374`                                                                       | Stored as not paid by a client, whatever was sent                                  |
| `modules/Expenses/Http/ExpenseController.php:331`, `EnterExpense.php:99`                                         | "The client pays" is on by default today; not asked here                           |
| `modules/ServiceReports/Domain/Reports.php:77`                                                                   | Refuse; `ReportBatch.php:51` leaves the project out instead of naming it as failed |
| `modules/ServiceReports/Http/ReportController.php:73`, `ReportTemplateController.php:180`, `ReportViews.php:121` | Offer only projects and names of clients                                           |
| `ee/modules/Signoff/Http/SignoffController.php:91`                                                               | A link for a signature has no check of the client; it gets one                     |
| `ee/modules/Controlling/Domain/Revenue.php:65,97,112`                                                            | Internal projects are no part of the page about revenue                            |
| `ee/modules/Controlling/Domain/RevenueForecast.php:126,149`                                                      | The same                                                                           |
| `ee/modules/Controlling/Domain/Reports.php:119,127`                                                              | By client: one row "Internal", so the sum stays right                              |

### Input, status reports, tasks and the rest

| Place                                                                                            | What happens there                                                                      |
| ------------------------------------------------------------------------------------------------ | --------------------------------------------------------------------------------------- |
| `modules/Projects/Http/ProjectInput.php:57,71,76,83`                                             | Takes `kind`; see S-2118                                                                |
| `modules/Projects/Domain/Projects.php:83,85`, `Contracts/CustomerHold.php:19`                    | Asks the modules also when the client is taken off, with the project locked; see S-2121 |
| `ee/modules/ServiceDesk/Domain/RequestsOfProject.php:15`                                         | Takes null; a request of the client holds the project                                   |
| `modules/Projects/Http/CreateProject.php:66,75`                                                  | The assistant asks for the kind; a client is not required for "internal"                |
| `modules/Projects/Http/ProjectApiController.php:190,201,207,213`, `TemplateApiController.php:30` | `kind`; `company_id` may be null; the description of the API is made again              |
| `modules/Projects/Http/PortfolioViews.php:49`, `PortfolioController.php:37,78`                   | Filter by kind, also in saved views and by API                                          |
| `modules/Projects/Domain/SendStatusReport.php:93,119`, `StatusReportMails.php:50`                | Refuse without a client, also a mail that waits when the client is taken off            |
| `modules/Projects/Domain/StatusReportDraft.php:94,95`                                            | No name of a client to hide                                                             |
| `modules/Work/Domain/Access.php:20`, `Pql/PqlWords.php:109,111,211`                              | The search of tasks offers names of clients only                                        |
| `modules/Work/resources/js/components/NewProject.vue:33,43`                                      | The short form asks for the kind; without a client it cannot be sent today              |
| `modules/Projects/resources/js/components/PackageDialog.vue:53,281`                              | "Billable" is on by default today; not there in an internal project                     |
| `modules/Projects/resources/js/components/ProjectDialog.vue:59,65,210,217`                       | The choice of the kind; today the first client of the list is filled in                 |
| `Project.vue:668`, `Projects.vue:269,273`, `Portfolio.vue:407,414`                               | "Internal" where the client stands                                                      |
| `modules/Expenses/resources/js/pages/Expenses.vue:82,134,442`                                    | Follows the project that is chosen                                                      |
| `database/seeders/E2eSeeder.php:268`, `PerformanceSeeder.php:96`                                 | Internal projects among the data for the tests                                          |
| `docs/architecture/data-model.md:1095`, a new decision ADR-0015                                  | Written with the first slice                                                            |

### Works as it is, and gets a test

Rounding (`Roundings.php:56`: the rule of the company), approval of time (`Timesheets.php:697`: the package decides), utilization (`Utilization.php:70`: frozen with the approval), history of a client (`ProjectEvents.php:34`), hold of a prospect (`ProspectProjects.php:18`), projects for requests (`Placing.php:32,46`), asking a client (`Questions.php:57,158`), mails with reports (`ReportMails.php:212`), repeated invoices (they need a contract), cards (`Cards.php:96`), search (name and number only), incoming invoices (their company is the supplier), planning and products (they never ask for the client).

---

## S-2118 Make a project without a client

Persona: Selma, who owns a company of eight people and builds a product beside the work for clients.

User story: As the owner, I want to start a project of our own with only its name, so that I need not enter my own company as a client.

What exists: the window for a new project asks for client, billing model and currency, and fills in the first client of the list (`ProjectDialog.vue`). The API, the templates, the short form in the tasks and the assistant ask for the client, too.

New: the first choice is "For a client" or "Internal". With "Internal" the fields for client and billing model are gone, the currency is that of the company, and the name is enough. The API takes `kind`. Without it everything is as before: a new project without `company_id` is refused, so a program that forgets the client never makes an internal project by mistake.

```gherkin
Scenario: Only a name
  Given Selma chooses "Internal"
  Then the fields for the client and the billing model are not there
  When she enters "Shop 2.0" and saves
  Then the project exists, she leads it, and "Internal" stands where the client would stand

Scenario: For a client
  When she chooses "For a client" and names none
  Then the window asks for the client, as before

Scenario: The same everywhere
  When a project is made with kind "internal" by API, from a template, as a copy, in the short form of the tasks or by the assistant
  Then it has no client and the billing model "internal"

Scenario: A program that forgets the client
  When a project is sent by API without company_id and without kind
  Then the answer is 422 and no project is made

Scenario: Both at once
  When kind "internal" is sent together with a company_id
  Then the answer is 422

Scenario: After the update
  Given projects with clients, numbers, budgets and billing models
  When the update has run
  Then none of these values has changed, and each project has its packages, members and contracts

Scenario: No client yet
  Given a new company without one client
  Then its first project can be an internal one
```

Tests: the migration with data on all four databases, with the rows of the children counted before and after; every way of making a project; each page of the first table above opened with one internal project in it.

## S-2119 Keep internal hours and expenses out of what clients pay

User story: As the person who writes invoices, I want internal hours never to be offered for billing, so that I cannot bill work that nobody ordered.

What exists: each package says whether it is billable, and it is on by default. The approval of time freezes this. The utilization counts by it.

New: in an internal project nothing is billable, and there is no switch for it. Forms do not show it, the API refuses it, and pasted packages, templates and samples follow. Expenses are paid by the company. The project shows its cost to whoever may see cost, and neither income nor margin.

```gherkin
Scenario: A new package
  Given the internal project "Shop 2.0"
  When Emir adds a package
  Then "Billable" is not there, and the package is not billable

Scenario: Pasting ten packages
  When he pastes ten rows
  Then none of them is billable

Scenario: By API
  When a package with "billable": true is sent to it
  Then the answer is 422 and says why

Scenario: Writing an invoice
  When Selma makes an invoice from time
  Then "Shop 2.0" is not in the list, and by API the answer is 422 with the reason

Scenario: Utilization
  Given Emir works 24 hours for clients and 16 hours for "Shop 2.0" of 40 hours
  Then his utilization is 60 percent

Scenario: What it costs
  Given 16 approved hours at a cost of 30.00 each, and an expense of 50.00
  When somebody with the right to see cost opens the project
  Then the cost is 530.00, and neither income nor margin stands there, also not as "unknown"

Scenario: An expense
  When Emir enters an expense for "Shop 2.0"
  Then he is not asked whether the client pays, and it is never offered for an invoice
```

Finance review: the billable flag at approval, the cost without income, the utilization.

Tests: the examples above worked out by hand; an internal project beside one for a client changes no figure of the latter.

## S-2120 Find internal projects and tell them apart

User story: As the owner, I want to filter by internal and client projects, so that I see how much we work for ourselves.

New: the filter "All, For clients, Internal" in the list of projects, in the portfolio and in the reports by project and client, also in saved views and by API. Where a client would stand, "Internal" stands, never an empty place. A sum by client has one group "Internal" at the end.

```gherkin
Scenario: The filter
  Given five projects for clients and two internal ones that Emir may see
  When he chooses "Internal"
  Then he sees two, and a saved view keeps the choice

Scenario: Never empty
  Then list, portfolio, page of the project and downloads say "Internal" in the language of the person

Scenario: A report by client
  Given 100 hours for clients and 20 hours in internal projects
  When Selma groups by client
  Then the last row is "Internal" with 20 hours, and the sum is 120

Scenario: Margin by client
  Then "Internal" shows its cost and no margin, and the total says that this cost is part of it

Scenario: A client called "Internal"
  Given a client has this name
  Then both rows stay apart
```

Finance review: the total of the report "Margin by client" with cost that has no income.

Tests: the sum of the groups equals the sum without groups, on all databases; the lists stay within the time allowed with the reference data.

## S-2121 Add the client later, or take it off

User story: As a project lead, I want to turn an internal project into work for a client and back, so that I need not start again.

What exists: whoever has `projects.contracts.manage` can change the client. Modules can object (`CustomerHold`); only the service desk does today.

New, adding a client: the window asks for the client and the billing model. Nothing else changes by itself. The packages stay as they are, so the hours stay out of what is billed until a person switches a package to billable. **Time that was approved stays as it was approved**, always, because approved time is never changed. Time that is not approved yet follows its package at the approval. The window says both before saving. The currency stays, once the project holds time or money.

New, taking the client off: refused while the project has a contract, a quote, a service report, an invoice (also a draft or a cancelled one) or a request. The message names the first of them with its number, or only its kind for a person who may not see it. Each module answers for its own tables by `CustomerHold`, asked again while the project is locked, and new documents take the same lock. If nothing objects, all packages become not billable, and time and expenses that are not approved yet become free of charge. One exception, as today: on a day of which a part was approved as billable, the first approval decides for the whole day; no invoice can take it while the project is internal. Approved hours and expenses that a client would have paid are named with their number first; whoever goes on gives up billing them, and the audit log says so.

```gherkin
Scenario: From internal to a client
  Given "Shop 2.0" has 40 approved hours and 5 hours that wait for approval
  When Selma adds the client "Demo d.o.o." and the billing model "time and material"
  Then an invoice from time finds nothing yet
  When she switches the package to billable and the 5 hours are approved
  Then the invoice has 5 hours, and the 40 are never in it

Scenario: A project with an invoice
  Given an invoice of the project was cancelled
  When Emir takes the client off
  Then it is refused and the message says that there is an invoice

Scenario: A document he may not see
  Given Emir may not see quotes
  Then the message says "a quote" without its number

Scenario: Two people at once
  Given Selma makes an invoice while Emir takes the client off
  Then only one of the two succeeds, and there is never an invoice of an internal project

Scenario: Hours that would have been billed
  Given 12 approved billable hours are on no invoice
  When Emir takes the client off
  Then he reads "12 hours cannot be billed as long as the project is internal" and has to confirm it
  And by API the answer is 422 until the request says that it is confirmed

Scenario: The own company as a client
  Given a project of the own company with the billing model "internal", without a contract or an invoice
  When Selma chooses "Internal"
  Then the project has no client, and nothing else of it is lost

Scenario: History
  Then the history of the project says who changed the client and the kind, and when
```

Security review: the rights, what the messages tell, the lock. Finance review: nothing approved changes, nothing billable is lost without a person who said so.

Tests: each of the refusals; both orders of two people at once, on MySQL, MariaDB and PostgreSQL; partly approved days, where the first approval decides for the whole day.

## S-2122 Be sure that nobody outside sees an internal project

User story: As the owner, I want an internal project to be invisible outside, so that no client reads what we plan.

What exists: the portal shows requests and ideas of the own company and no list of projects. Employees see a project as members or with the right for all.

New: no way leads outside: no sending of a status report, no link for a signature, no question to a client. For employees nothing changes.

```gherkin
Scenario: The portal
  Given a contact of "Demo d.o.o." with an account
  When the contact opens each page of the portal and looks through its answers
  Then neither the name nor the number of "Shop 2.0" is in any of them

Scenario: The status report
  Given an approved status report of "Shop 2.0"
  Then it can be downloaded, "Send" is not there, and by API the answer is 422

Scenario: A mail on its way
  Given a status report waits to be sent
  When the client is taken off before it leaves
  Then it is not sent, and the sender is told

Scenario: A colleague without the right
  Given Lejla is no member and has no right for all projects
  Then she finds "Shop 2.0" neither in the list, nor by search, nor by API

Scenario: A product with a public view
  Given "Shop 2.0" belongs to a product whose plan is shared by a link
  Then the shared page shows only the texts written for outside
```

Security review: every way out, with a test for each.

Tests: a walk through all routes of the portal and all shared links with an internal project in the data.

## S-2123 Start own work from a template

User story: As somebody with a new own project, I want to start from a template, so that I do not begin with an empty page.

What exists: the gallery has a template for marketing and one for the plan of a product, among seven with the billing model "internal".

New: only what is missing. Those two get the names "Marketing campaign" and "Product development", and a third one, "Organisation of the company", is added, with phases, tasks and a board. A template of own work starts with "Internal" chosen, and a person can change that. A template kept from an internal project says nothing about billable, so a project for a client made from it does not lose its billable hours in silence.

```gherkin
Scenario: The gallery
  When Selma makes an internal project
  Then these three stand first, and each has phases, tasks and a board

Scenario: Everything can be changed
  When she starts from "Marketing campaign"
  Then she can rename, move and delete each part

Scenario: From own work to a client
  Given a template was kept from an internal project
  When Emir starts a project for a client from it
  Then its packages are billable, as with every other template
```

Tests: the check of the shipped templates in all languages.

## S-2124 Read what an internal project is, and see it at the choice

User story: As somebody new, I want one sentence at the choice, so that I choose right the first time.

New: one sentence at "For a client" and one at "Internal" (`FieldHint.vue`); in the guide "What is what" the chapter on projects explains both and the pair "internal project and product"; the glossary gets the term; the guide for project leads says how a client is added and taken off, and how to move projects that were kept with the own company as client.

```gherkin
Scenario: The choice
  When Amra opens a new project
  Then one sentence for each says when it is right, in the words of the guide

Scenario: Searching
  When she types "own project" into the search of the help
  Then she finds the chapter

Scenario: Without billing
  Given the company has switched off invoices
  Then no sentence speaks of invoices
```

Tests: those of the guides and terms (E22).

## Order of building

1. **S-2118, first and alone.** The migration, the rules in `Project` and `WorkPackage`, the type of `ProjectDirectory` with all its readers, the refusals that keep money right, the decision and the data model. After it no page fails and nothing internal can be billed. It is not shipped without S-2119, S-2121 and S-2122.
2. **Side by side:** S-2119 (packages, expenses, figures), S-2122 (status reports, signature, portal) and S-2120 (filters, portfolio, reports). They share only the language files and the description of the API, which are put together at the end.
3. **S-2121,** when S-2119 is there. Each module adds its own answer to `CustomerHold`.
4. **S-2123, then S-2124,** with the screenshots.

The first slice changes contracts that opportunities ([E21](E21-client-opportunities.md)) use when an order becomes a project, so it comes before the money part of E21 begins.

## Until then

Enter the own company as a client of the kind "Partner", choose the billing model "internal", and switch off "Billable" in the packages. Make no contract in such a project. After the update one choice turns it into an internal project (S-2121).

Not part: projects for two clients, a client for single packages, own rates between departments, a budget for all own work together, sharing an internal project with somebody outside.
