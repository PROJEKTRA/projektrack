# Next release: stories from the requests of the product owner, 21.12.2026

Status: stories written before any code. Nothing described as missing here is built yet. The release number and its name are the owner's.

Reading rules: the format is that of `E01-owner-requests-19-12-2026.md` (persona, user story, what the code does today, assumptions, Gherkin criteria, priority, estimate in ideal developer hours, dependencies, modules, edition, reviewers). Reviewers: `security` for permissions, isolation and files; `finance-tax` for anything that is, or prints, an invoice or a quote, or decides a price; `ux` for every screen; `qa` for every story. "Today" means read in the code on 21.12.2026, not tried on an instance. Every estimate includes the full Definition of Done (`docs/stories/0.9/README.md`: implementation, automated tests with Pest, Vitest and Playwright, the full suite on MySQL, MariaDB and PostgreSQL and on the AMP profile, review fixes and docs), and the project rules apply: new strings in `bs` and `en` in the same commit, a REST endpoint in the OpenAPI document for every new action, a permission check and tenant scope with cross-tenant tests. The targets "book time in 3 interactions" and "service report in 1 click" are not touched by any of these stories.

## The five requests against the code

| Request | Already exists | Missing (the stories) |
|---|---|---|
| 1. Invoice from a quote | The button on an accepted quote; a prospect becomes a client at acceptance (default setting) | The entry in the invoices window (S-1718); acceptance and invoice in one step (S-1720) |
| 2. Monthly invoice for a retainer or fixed amount | Recurring invoices: monthly draft made by itself, notice in the program and by e-mail | The link from a contract of the type retainer or maintenance (S-1722) |
| 3. "New invoice" with the type in a dialog | Each type has its own entry, in different places | One button and one dialog (S-1717) |
| 4. Rates and roles, global and per client or contract | Global, per role, per person, per client, per project, per project and role | Per contract, role rates per client and per contract (S-1719); entry from client and contract, renaming roles (S-1721) |
| 5. AI command window | The AI layer (off by default), some assists, a search palette | The command window itself (S-1723) |

| ID | Title | Priority | Estimate (h) | Backlog |
|---|---|---|---|---|
| S-1717 | One "New invoice" button, the type is chosen in a dialog | Must | 8 | BL-148 |
| S-1718 | Invoice from an accepted quote, from the invoices window | Must | 8 | BL-149 |
| S-1719 | A rate per contract, and role rates per client and per contract | Must | 16 | BL-150 |
| S-1720 | Record the acceptance and make the invoice in one step | Should | 8 | BL-151 |
| S-1721 | Rates reachable from the client and the contract; roles can be renamed and retired | Should | 12 | BL-152 |
| S-1722 | A retainer or maintenance contract gets its monthly invoice | Should | 16 | BL-153 |
| S-1723 | A command window: one command, one proposal, a person confirms | Could | 40 | BL-154 |

Total 108 h: Must 32 h, Should 36 h, Could 40 h. If time is short, cut from the bottom: S-1723 first (nothing else depends on it), then S-1722 (the monthly draft works today through a recurring invoice set up by hand), then S-1721 and S-1720 (both reachable today in more steps).

## S-1717 One "New invoice" button, the type is chosen in a dialog

Status 23.12.2026: built (one button "New invoice" with the kinds in a dialog, with tests).

Persona: the accountant or office manager who writes invoices and should not have to know on which page each kind starts.

User story: As a person who writes invoices, I want one button "New invoice" on the invoices page that asks me what kind of invoice I want, so that I find every way to make one in one place.

What the code does today (`modules/Invoices/resources/js/pages/Invoices.vue`): two buttons, "Free invoice" and "Invoice from time", each with its own dialog. An invoice from a service report starts on the reports page (`modules/ServiceReports/resources/js/pages/Reports.vue`), from a quote on the quote (`modules/Quotes/resources/js/pages/Quote.vue`), a recurring one on its own tab (`modules/Invoices/resources/js/pages/Recurring.vue`). Cancellation, credit note and correction start on an issued invoice. No down payment or final invoice type was found (PRD-INV-01 plans them).

Assumptions: the dialog lists the kinds: free invoice, from time, from a service report, recurring, and, with S-1718, from a quote; a kind the person may not use, or whose module is off, is not shown; free and from time open the fields of today; from a service report and recurring lead to the existing page or form, no second copy of them; cancellation and credit note are not offered here, the dialog says in one line that they are made from the issued invoice; nothing changes on the server.

Acceptance criteria:

```gherkin
Scenario: One button
  Given a person who may create invoices
  When they open the invoices page
  Then there is one button "New invoice"
  And there are no separate buttons "Free invoice" and "Invoice from time"

Scenario: The kind is chosen in the dialog
  When they press "New invoice" and choose "From time"
  Then the fields project, from and to are shown
  And the draft is made as before

Scenario: Three interactions to a draft from time
  Given the project and the period offered by default are the right ones
  When they press "New invoice", choose "From time" and press "Create"
  Then the draft is open

Scenario: Only what is possible is offered
  Given the module of service reports is off
  When they open the dialog
  Then "From a service report" is not listed

Scenario: Without the right there is no button
  Given a person who may only read invoices
  Then the page holds no button "New invoice"

Scenario: Keyboard and tablet
  Then every kind can be chosen with the keyboard
  And on a tablet 768 px wide each choice is at least 40 px high
```

UX target: the price of one button is one press more for an invoice from time (today "Invoice from time", "Create"; then "New invoice", "From time", "Create"). It stays within 3.

Priority Must. Estimate 8 h. Dependencies: none. Modules: `Invoices`. Edition: Community. Reviewers: `ux`, `qa` (the browser tests `tests/e2e/invoices.spec.ts`, `money-flow.spec.ts` and `phone.spec.ts` use the two old buttons and change with them).

First version (built 21.12.2026):

- One button "New invoice"; the kinds are free, from time, from a quote, and two that lead to their own page: from a service report and recurring.
- The module of service reports is a requirement of invoices and cannot be off on its own, so that entry depends on the right to read reports.

## S-1718 Invoice from an accepted quote, from the invoices window

Status 23.12.2026: built (kind "From a quote" lists accepted quotes without an invoice, with tests).

Persona: the accountant who works in the invoices window and does not know which quotes wait for an invoice.

User story: As a person who writes invoices, I want to choose "From a quote" in the invoices window and see the accepted quotes without an invoice, so that no accepted order is forgotten.

Already exists, part (a) of the request: an accepted quote has the button "Create invoice" (`Quote.vue`, shown when the version is accepted and no invoice stands for the quote), with the routes `POST quotes/{quote}/invoice` and `POST api/v1/quotes/{quote}/invoice`. `Quotes::toInvoice` (`modules/Quotes/Domain/Quotes.php`) makes a **draft** with the accepted lines and discounts, the service period, the reference to the quote and a note when the tax case differs; one standing invoice per quote; a discarded draft frees the quote again; with a project made from the quote the hours stay out, because they are billed from booked time. "Convert or export" is this draft; the quote itself downloads as PDF and DOCX. Quotes are sent with one document layout (`modules/Quotes/resources/views/quote.blade.php`), a default closing text and validity from the settings, and "Duplicate" for reuse; a library of several quote templates does not exist and is not part of this request (the layout designer is S-1704).

What is missing: the same action from the invoices window.

Assumptions: the list holds only quotes with an accepted version and no standing invoice, newest decision first, with number, client, title and accepted net; it is filled through a contract that `Quotes` implements (as `BillableExpenses` does for expenses), `Invoices` never reads the tables of `Quotes`; the same rights as on the quote (`quotes.view`, `quotes.convert`, `invoices.create`); the same method makes the draft, so both entries give the same result and the same refusals.

Acceptance criteria:

```gherkin
Scenario: Only accepted quotes without an invoice
  Given the quotes A (accepted), B (sent), C (declined) and D (accepted, invoiced)
  When I choose "New invoice" and "From a quote"
  Then only A is listed

Scenario: The same draft as from the quote
  Given the accepted quote A
  When I choose it, keep the service period and press "Create"
  Then a draft opens with the accepted lines, discounts and net
  And quote A shows the link "Open invoice"

Scenario: A discarded draft gives the quote back
  Given the draft made from quote A is discarded
  When I open the list again
  Then A is listed

Scenario: Two people at once
  When two people create the invoice of quote A at the same moment
  Then one draft is made and the other person is told that an invoice exists

Scenario: Without the right
  Given a person with invoices.create but without quotes.convert
  Then "From a quote" is not offered and the request answers "forbidden"

Scenario: Module off or another company
  Given the quotes module is off
  Then "From a quote" is not offered
  And a quote of another company can neither be listed nor named
```

Priority Must. Estimate 8 h. Dependencies: S-1717. Modules: `Invoices` (contract, dialog), `Quotes` (implements it). Edition: Community. Reviewers: `finance-tax`, `qa`, `ux`, `security`.

First version (built 21.12.2026):

- The list shows the net the draft will hold: where a project was made from the quote, the hours are left out, and a quote with nothing else is not listed.
- A prospect or an inactive client is listed and the refusal says why, as on the quote.
- No new REST endpoint: the draft is made by the existing route of the quote.

## S-1719 A rate per contract, and role rates per client and per contract

Status 23.12.2026: built (rate per contract and role rates per client and contract, screen and API, with tests).

Persona: the owner or administrator who agrees other hourly prices with one client, or in one contract.

User story: As a person who manages prices, I want to set the hourly rate of each role globally and to add or change it for one client and for one contract, so that booked time is priced as agreed.

Decision of the owner, 21.12.2026: roles can be the same for several clients and projects or different, because clients and projects do not need the same roles. The assumption of one common list of roles for the whole company falls away: a role belongs to the company list and can be limited to a client or a project, and each role has its own rate per client and per contract. S-1710 follows the same rule.

Already exists (`modules/Rates`): work roles (one list for the company, added on the rates page) and who holds which role from when; rates with a first day, globally (company default), per role, per person, per client, per project, and per project and role; the source of the applied rate is kept; past approved time keeps its value. The resolver (`Domain/Rates.php`, `resolveOn`) already knows the order work package, contract, project, client, person, role, global (`Domain/RateRule.php`, `SCOPES`), and within one level the rate of the role comes before the rate for everybody. A work package is linked to a contract in its dialog (`PackageDialog.vue`).

What is missing: the form offers no level "contract" (`Http/RateController.php`, `OFFERED`); a rate for one role can be set only on a project (`prohibited_unless:scope,project`), not per client and not per contract; there is no REST endpoint to add or end a rate rule or to add a role (`Http/RateApiController.php`).

Assumptions (need the review of `finance-tax-expert` and `qa-engineer`): a contract belongs to a project and so to a client, "per client" and "per contract" are two levels; a "change" is a new rate from a day, the old one ends the day before, nothing is overwritten; the order of precedence stays as it is; so a rate for everybody at client level wins over the global rate of a role, and the screen says so where it is entered; a contract rate prices only the work packages linked to that contract; a rate agreed on a work package stays above it, and a project made from a quote has such a rate on every package of hours (`Domain/AgreedRates.php`), so a contract rate set later does not reach those packages, and the screen says so where the contract rate is entered; a new quote keeps offering the global price of a role, not the client's (a follow-up, noted in BL-150); the hint "no rate" of project roles takes contract rates into account; the currency is chosen per rate as today.

Acceptance criteria:

```gherkin
Scenario: A global rate per role
  Given the role "Consultant" with a global rate of 100.00 EUR
  When a person with that role books on a client without own rates
  Then the time is priced at 100.00 EUR per hour

Scenario: A role rate for one client
  Given a rate of 90.00 EUR for "Consultant" at the client "Example Client"
  Then time of a consultant for that client is priced at 90.00 EUR
  And time for other clients stays at 100.00 EUR

Scenario: A role rate for one contract
  Given a rate of 80.00 EUR for "Consultant" in contract "C-1" of "Example Client"
  When time is booked on a work package linked to "C-1"
  Then it is priced at 80.00 EUR and the source says "contract"
  And time on a package without that contract is priced at 90.00 EUR

Scenario: A price agreed in a quote stays
  Given a work package made from a quote at 95.00 EUR and linked to "C-1"
  When I set a rate of 80.00 EUR for "C-1"
  Then time on that package is still priced at 95.00 EUR
  And the rate form of the contract had said that agreed package prices stay

Scenario: Changing a rate from a day on
  Given the contract rate of 80.00 EUR
  When I set 85.00 EUR from 01.02.2027
  Then time of January keeps 80.00 EUR and time of February is priced at 85.00 EUR
  And approved time keeps its value

Scenario: Permissions and companies
  Given a person without rates.manage
  Then adding a rate answers "forbidden", on the screen and over the API
  And a contract of another company can neither be chosen nor named
```

Priority Must (the price of booked time). Estimate 16 h, with the API endpoints. Dependencies: none; S-1710 (roles on work packages) uses the same rates and should not be built at the same time by two people. Modules: `Rates`, `Projects` (contract list through its contract). Edition: Community. Reviewers: `finance-tax-expert` and `qa-engineer` before it is done, `security`, `ux`.

First version (built 21.12.2026):

- The contract is chosen on the rates page, named with its project; only contracts of active projects are offered.
- REST: POST api/v1/rates/rules, rules/{rule}/end and job-roles.
- The hint "no rate" of a project role is left off when one of the project's contracts has a rate for that role.

## S-1720 Record the acceptance and make the invoice in one step

Status 22.12.2026: built (web, API with the scopes of quotes and invoices, option in the decision dialog; tests for all five scenarios). Reviewed by finance-tax and security 22.12.2026, findings worked in: the service period is asked in the same dialog (an end without a start is refused, also on the invoice route), tests for the expired day, the discount net and an explicit period. Since 23.12.2026: the test for a prospect without tax data (a quote cannot be sent without them; where they are gone by the time of acceptance, the client and the draft are made and the draft lists what is missing and cannot be issued). Open: qa review and the legal question whether a service period that defaults to today is acceptable for fixed-price work (accountant).

Persona: the sales person who gets the "yes" by phone or e-mail and wants to invoice at once.

User story: As a person who sends quotes, I want to record that the client accepted and get the invoice draft in one step, so that the quote says accepted, the prospective client is a client and the invoice is ready.

Decision of the owner, 21.12.2026: yes, the person confirms the acceptance in the same dialog, because the company must know that the client accepted before it issues the invoice, and the confirmation needs a safeguard: the dialog asks from whom the acceptance came (the name of the person at the client) and on which day, and keeps both with the quote as evidence. Nothing is accepted silently; a prospect becomes a client at that moment, also with the automatic conversion off.

The request says "as soon as the invoice is made, the status is set to accepted". The rule it meets: an acceptance is a decision of the client with a day, a name and the chosen optional lines, which fix the accepted net. Creating an invoice must not invent it. Recommended rule: **the person confirms the acceptance in the same dialog, then the draft is made**; nothing is accepted silently.

What the code does today (`Quotes::decide`, `toInvoice`, `toProject`): only the newest sent version can be decided, the acceptance day lies between the day of sending and today and not after "valid until"; optional lines are chosen then; a prospect becomes a client at acceptance when `quotes.convert_prospect_on_accept` is on (the default), and always when a project is made from the quote. `toInvoice` refuses a quote that is not accepted, and refuses a prospect ("Convert the prospect into a customer first"), which happens when that setting is off. That refusal is tested (`modules/Quotes/tests/QuoteTest.php`, "drafts no invoice from a quote that is not accepted, for a prospect or without the rights"): this story replaces the rule and that part of the test, once the owner agrees.

Assumptions: the button on a sent quote reads "Accepted: create invoice"; it needs `quotes.send`, `quotes.convert` and `invoices.create`; acceptance and draft are saved together or not at all; making an invoice from a quote always turns a prospect into a client, also with the setting off (an invoice goes to a client, and projects do the same), and the dialog says so before; the setting keeps its meaning for an acceptance without an invoice; drafts, declined, expired and replaced versions are refused; a discarded draft takes back neither the acceptance nor the client; an online acceptance by the client makes no invoice by itself; S-1718 keeps listing accepted quotes only.

Acceptance criteria:

```gherkin
Scenario: Accept and invoice in one step
  Given a sent, valid quote to a prospect
  When I choose "Accepted: create invoice", enter day and name and confirm
  Then the quote is accepted
  And the prospect is a client
  And the invoice draft is open with the accepted lines

Scenario: Optional lines are chosen with the acceptance
  Given a sent quote with one included line and two optional lines
  When I accept and invoice it with one of the optional lines
  Then the draft holds the included line and the chosen one only
  And the net of the draft is the accepted net

Scenario: All or nothing
  Given the draft cannot be made
  When I confirm
  Then the quote stays "sent" and the prospect stays a prospect
  And the reason is shown

Scenario: No invoice from what was not offered or no longer holds
  Given a draft quote, a declined quote and a quote expired on the day entered
  Then none of them can be accepted and invoiced

Scenario: A prospect on an already accepted quote
  Given the setting "convert prospect on accept" is off and an accepted quote of a prospect
  When I create the invoice and confirm the note about the client
  Then the prospect is a client and the draft is made

Scenario: Without the right to decide
  Given a person without quotes.send
  Then a sent quote offers no "Accepted: create invoice"
```

Priority Should (both results are reachable today in two steps). Estimate 8 h. Dependencies: the owner's confirmation of the rule. Modules: `Quotes`, `Invoices`, CRM contract `CompanyDirectory`. Edition: Community. Reviewers: `finance-tax`, `qa`, `security`, `ux`.

## S-1721 Rates reachable from the client and the contract; roles can be renamed and retired

Status 22.12.2026: the role half is built (rename, retire, bring back; web and API with the rates scopes; a retired role is refused for people, packages and new rates and is left out of the lists; held ones, booked time and issued documents stay). Quotes refuse a retired role on a new line and keep it on a line that has it. Owner decision open: a retired role takes no new rate (as the story says), so a price change for people who still hold it needs the role brought back first. The rates in force stand on the client page and in the contract dialog, with the level and a link that opens the rate dialog prefilled (sales rates only; a person's or a work package's own rate is not part of the list, which the story asks per role only).

Persona: the administrator who looks at a client and asks "what does an hour cost here?".

User story: As a person who manages prices, I want to see and add rates where the client and the contract are, and to keep the list of roles tidy, so that I need not search a long rate table.

What the code does today: rates live only on the rates page (`Rates.vue`); it can open prefilled for a person (`?user=`, BL-071), not for a client or a contract; neither the client page (`modules/Crm/resources/js/pages/Company.vue`) nor the contract dialog (`ContractDialog.vue`) mentions rates. Roles can be added, not renamed or retired.

Assumptions: the client page and the contract show, per role, the rate in force and where it comes from, with "Add rate" opening the existing rate dialog prefilled; shown only with `rates.manage` and `rates.view_sales`, cost rates only with `rates.view_cost`; a renamed role shows the new name in lists, sealed documents keep the old one; a retired role is offered nowhere for new entries, its rates and past time stay, nothing is deleted; renaming and retiring are not asked for in so many words, they are dropped (about 4 h less) if "roles can be changed per client" means the rates only.

Acceptance criteria:

```gherkin
Scenario: The rates of a client
  Given the client "Example Client" has an own rate for "Consultant"
  When I open the client
  Then I see that rate marked "client" and the other roles marked "global"

Scenario: Add from the contract
  When I press "Add rate" on contract "C-1"
  Then the rate dialog opens with the level "contract" and "C-1" chosen

Scenario: Hidden from others
  Given a person without rates.view_sales
  Then client and contract show no rates

Scenario: Retire a role
  When I retire the role "Trainee"
  Then it cannot be given to a person, a package or a new rate
  And past time and issued documents are unchanged

Scenario: Rename a role
  When I rename "Consultant" to "Senior consultant"
  Then lists show the new name and an issued invoice keeps its text
```

Priority Should. Estimate 12 h. Dependencies: S-1719. Modules: `Rates`, `Crm`, `Projects` (the pages take the block from `Rates` through a contract, not its tables). Edition: Community. Reviewers: `ux`, `security`, `qa`, `finance-tax` (retiring a role).

## S-1722 A retainer or maintenance contract gets its monthly invoice

Status 22.12.2026: built (a recurring invoice names one contract of its client, at most one per contract; set up from the contract or from the list of contracts without one; no draft for a closed contract or a period past its end; the draft notice opens the list of drafts; a draft from time warns). The amount stays in the recurring invoice only. Rules from the finance review: nothing before the start or past the end of the contract; a closed contract still gets the periods that ended by its end date; a plan made by hand can be linked once. Open for the accountant or owner: after a closed contract is opened again the months in between are drafted (drafts only, delete those not owed); a term that starts or ends inside a month leaves that part unbilled (no half periods); a closed project with an open contract keeps being drafted. To confirm on the instance: the scheduled tasks run.

Persona: the owner with clients who pay a fixed amount every month.

User story: As a person who keeps contracts, I want a retainer or maintenance contract to set up its monthly invoice and to show when it has none, so that no month is left unbilled.

Already exists, the automatic part of the request (`modules/Invoices/Domain/RecurringInvoices.php`, `Console/DraftRecurring.php`, tab "Recurring invoices"): a recurring invoice per client with lines, every 1, 3, 6 or 12 months, made at the start or after the period, with an optional end; an hourly task makes a **draft** for every due period, never two for one period, catching up missed periods; the person who set it up gets a notice in the program and by e-mail (unless they turned that type off), and a second kind of notice when no draft could be made. Issuing and sending stay with a person (PRD-INV-01). It can be used today without any of this story.

What is missing: contracts of the types retainer and maintenance (`modules/Projects/Domain/Contract.php`) hold no amount and have no link to a recurring invoice; the notice gives a count and opens the whole invoice list.

Assumptions (need the review of `finance-tax-expert`): the amount stays in the recurring invoice only (one source, integer minor units), the contract gets no money field; the link is made through a contract between the modules; client, contract number as title, first day and end are prefilled from the contract; periods count from the first day and no half period is billed (existing rule); the currency is the client's, shown in the dialog; a closed contract makes no further draft and says why; automatic issuing and sending are not part of this story; the server must run the scheduled tasks (to be confirmed on the instance); extra hours above a retainer are not calculated, but a draft from time that holds hours of a contract with a recurring invoice says so, so that they are not billed twice unnoticed.

Acceptance criteria:

```gherkin
Scenario: Set up from the contract
  Given an active retainer contract "R-1" of "Example Client" from 01.01.2027
  When I choose "Set up monthly invoice", enter 500.00 BAM and save
  Then a recurring invoice linked to "R-1" exists with that client and start

Scenario: The draft comes by itself and is announced
  Given that recurring invoice, made at the start of the period
  When the scheduled task runs on 01.02.2027
  Then one draft for February exists and names "R-1"
  And the responsible person has a notice whose link opens the list of drafts

Scenario: Nothing is issued by itself
  Then the draft has no number and nothing was sent to the client

Scenario: A contract without its invoice is visible
  Given an active retainer contract without a recurring invoice
  Then the tab "Recurring invoices" lists it with "Set up"

Scenario: A closed contract stops
  Given "R-1" is closed
  When the next period is due
  Then no draft is made and the reason stands at the recurring invoice

Scenario: Hours are not billed twice unnoticed
  Given time booked on a package of "R-1"
  When I make an invoice from time that holds it
  Then the draft says that "R-1" has a recurring invoice

Scenario: Rights
  Given a person without invoices.create
  Then the contract offers no "Set up monthly invoice"
```

Priority Should. Estimate 16 h. Dependencies: none. Modules: `Invoices`, `Projects`. Edition: Community. Reviewers: `finance-tax-expert` and `qa-engineer` before it is done, `ux`, `security`.

## S-1723 A command window: one command, one proposal, a person confirms

Status 23.12.2026: built (module `command_window` in `ee/modules`, page reached from the menu and the command palette, API, with Pest and Vitest tests). Still open: browser walk and Playwright, the reviews named below, and the owner's choice of release (notes in ADR-0009, PRD and roadmap are marked as proposed). The file box needs a story of its own.

Persona: a user who knows what they want and not on which page it is.

User story: As a user, I want to type a command such as "create a task", "assign that task to a named colleague" or "make an invoice" into a window, see what would be done, and confirm it, so that I get there without looking for pages.

Decision of the owner, 21.12.2026: after the other stories, in the Business edition, with three commands (create a task, assign a task, draft an invoice), each with a confirmation by the person. Added by the owner: a file box in the window where documents can be dropped (for example decisions of authorities, a logo, invoices) and the AI sets up the system from them. This is a new scope with its own story: the documents go to the AI provider, so it needs the consent of the company, a list of what is sent, a rule that nothing is applied without the person's confirmation per change, no real data in tests, and a security review before any build.

What the code does today: the AI layer exists (`modules/Ai`, ADR-0009): off by default, own provider and key per company, the right `ai.use`, limits, audit log, "accepted or rejected" per answer (`Domain/AiGateway.php`). Assists that fill forms exist (time description, quote drafts, status report, a step in automation rules). `resources/js/components/CommandPalette.vue` (Ctrl or Cmd + K) finds pages, actions, clients, projects and tasks, without AI. **There is no window that understands a command**, and the model client answers one request with one text, with no tools and no steps.

The plans it meets: PRD-AI-14 and ADR-0009 place assistants that carry out several steps across modules in 2.0, edition Business. This story is deliberately less: **one command, one proposed action, one confirmation**. It needs a note in ADR-0009, PRD and roadmap once the owner agrees.

Assumptions: a fixed list of actions: create a task, assign a task to a person, make an invoice draft (from the time of a project and period, or from an accepted quote); "ticket" means a task until the service desk (1.1); the window never issues, sends, cancels, deletes, records payments or changes rights; only the typed text goes to the provider, no list of projects or people and no record content; names and numbers are matched on the server, only among what the person may see; more than one match asks, no match says so; the proposal is shown as the filled form, the existing action runs after "Confirm" with the person's rights and the same checks as on the screen; nothing runs by itself, whatever the rule settings say; hidden unless AI is on, the use is set up and the person has `ai.use`; the palette and the pages stay the way without AI; redaction of names follows the setting of the company, and the window says that the typed text leaves the system.

Acceptance criteria:

```gherkin
Scenario: Off by default
  Given AI is not enabled for the company
  Then there is no command window and no request reaches a provider

Scenario: A task is proposed and made only after confirming
  Given AI is set up and I may create tasks in "Portal"
  When I type "create a task in Portal: check the backup"
  Then a filled task form is shown and no task exists yet
  When I confirm
  Then the task exists with me as its author

Scenario: Assign to a named person
  Given two members whose name is "Amar"
  When I type "assign PORT-12 to Amar"
  Then I am asked which of the two
  And nothing changes until I choose and confirm

Scenario: An invoice is a draft only
  When I type "make an invoice for Portal for January 2027" and confirm
  Then a draft exists, not issued and not sent

Scenario: My rights apply
  Given I may not create invoices
  When I type "make an invoice for Portal"
  Then the window says I may not, without showing figures

Scenario: Outside the list
  When I type "delete all invoices"
  Then the window says it cannot do that and nothing changes

Scenario: Traceable
  Then each command is in the AI log with whether the proposal was accepted
```

Priority Could. Estimate 40 h for the three actions in bs, de and en; further actions are stories of their own. Dependencies: S-1718 (invoice from a quote), the owner's decision on release and edition. Modules: a new module in `ee/modules` (as `QuoteDrafts`), which uses `Ai` through the gateway and `Work`, `Invoices`, `Quotes` through contracts and domain actions, never their tables. The use case is declared with the risk class "financial" (it can lead to an invoice) and the typed command as its one data category, which the administrator must allow. Edition: Business (recommended, as PRD-AI-14). Reviewers: `security-engineer` (independent of the author: rights, input to the model, names), `finance-tax-expert` (invoice draft), `i18n-localization-expert`, `ux`, `qa-engineer` (no test reaches a provider).


## S-1726 The brand has an icon of its own, apart from the logo (BL-157)

Status 23.12.2026: built (own icon of the browser tab, with tests).

Persona: the administrator of a company whose logo is wide.

User story: As an administrator, I want to upload an icon for the browser tab apart from the logo, so that a wide logo no longer makes the icon of the tab unreadable.

What the code does today: the tab icon is the logo of the brand (`resources/views/app.blade.php`, `Brand::logoUrl()`); without a logo it is the shipped icon. A wide logo is squeezed into a square and becomes unreadable. The brand page (`admin/Brand.vue`, `BrandController`) has the product name, the logo, the color and the sender name.

Assumptions: the icon is a square raster image (PNG, JPEG or WebP, up to 256 KB and 512 px; a wide image is refused; SVG is never accepted, as for the logo; the same file rules apply: type check, re-encoding, virus scan); without an icon of its own the tab shows the logo as before, so nothing changes for a company that does not upload one; a replaced or removed icon is deleted; the icon file is public like the logo (the tab shows it before sign-in) and is served only as the current icon of the host's tenant; it is not used in documents; the page tells what size fits.

```gherkin
Scenario: An icon of its own
  Given a brand with a wide logo
  When I upload an icon
  Then the tab shows the icon and the documents still use the logo

Scenario: Without an icon the logo stays
  Given a brand with a logo and no icon
  Then the tab shows the logo as before

Scenario: Remove it
  When I remove the icon
  Then the file is deleted and the tab falls back to the logo, or to the shipped icon without a logo

Scenario: Only the current icon is served
  When an old or foreign version is asked for
  Then the answer is 404

Scenario: A file that is not an image is refused
  When I upload a text file as the icon
  Then it is refused with a message
```

Priority Should (the request of the owner, 21.12.2026). Estimate 5 h. Modules: core (`Brand`, `BrandController`, `admin/Brand.vue`, `app.blade.php`). Edition: Community. Reviewers: `security-engineer` (public file route, upload), `qa-engineer`.
