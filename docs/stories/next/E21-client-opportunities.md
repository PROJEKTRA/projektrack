# E21: Opportunities before the quote (first new topic after 0.35)

Format and Definition of Done as in `E02-owner-requests-21-12-2026.md`; what holds for every story stands in `E12-documents-money-0.27.md`. The code was read on 30.12.2026. Nothing here is built before the owner starts it, and nothing of it belongs to 0.35.

## Feature request

Request of the owner, 30.12.2026: selling with opportunities on a board. Second message of the same day: extend what exists, and make nothing confusing for the user. Third: a client has ordered already, an opportunity often has not, so it does not belong under the title "Clients". Decision of the same day, after a comparison of three ways: an entry of its own in the group of the menu that exists, one record for each person or company, nothing entered twice.

**Problem.** Projektrack begins with the quote. What comes before it, the call, the mail, the first meeting, the promise to call back on Thursday, lives in a head, a mailbox or a table. So inquiries get forgotten, nobody knows what next month will bring, and nobody can say why work is lost.

**For whom.** People who sell in companies of 1 to 50 people, mostly beside other work: owners, project leads, a small sales team. Not call centres and not mass mailing.

**What it does.** The group "Sales and billing" of the menu gets the entry "Opportunities", above "Quotes", so the menu follows the way of the work: opportunities, quotes, invoices. The entry "Clients" stays where and as it is. Every chance of an order is one card with a client, a value, an expected day and one next step. The cards stand on a board, one column for each stage. From the card the quote is one click away, from the accepted quote the project is one click away, and the invoice follows as today.

**How it helps.**

1. No inquiry without a next step, and a reminder on the day of it.
2. One look says what is open, what it is worth and what is late.
3. The reasons of lost orders are counted instead of guessed.
4. Nothing is typed twice between the first call and the paid invoice.

**How we know that it works** (after one month at a pilot customer):

- A new opportunity is entered in less than 20 seconds, with three fields.
- Fewer than 1 in 10 open opportunities has no next step.
- The quote starts from the opportunity in 1 click, without typing the client again.

**Not part of it:** mass mails and campaigns, dialling and recording calls, reading somebody's whole mailbox, tracking who opened a mail, buying addresses, scoring people, several boards.

## One place for each thing

This decides every question of design below. A user never has to ask where something belongs.

| Thing                                                  | Its only place                                                                                                         | What is not built                      |
| ------------------------------------------------------ | ---------------------------------------------------------------------------------------------------------------------- | -------------------------------------- |
| A person or company                                    | One record in the list of clients that exists: a prospect until the first order, then a client, without a second entry | A second list of addresses or "leads"  |
| Chance of an order, from somebody new or from a client | Menu "Opportunities"; the page of a client lists its opportunities and opens them there                                | A copy of them at the client           |
| Price and what is offered                              | The quote                                                                                                              | Lines and prices at the opportunity    |
| What happened                                          | The history of the client (S-1834)                                                                                     | A second history                       |
| What I do today                                        | The list of the day on the first page                                                                                  | A page "My day"                        |
| Work after the order                                   | Tasks of the project                                                                                                   | Turning steps into tasks by themselves |
| A client who needs help                                | A request in the service desk (0.32)                                                                                   | Requests on the board of opportunities |
| Texts of mails                                         | S-2008, for all modules together                                                                                       | Templates only for selling             |
| An appointment for the calendar                        | S-2009                                                                                                                 | A calendar only for selling            |

**Nothing is entered twice.** Name, e-mail, phone and address are kept at the person or company only; the opportunity shows them from there. Before a new prospect is made, the window looks for the same name, number, address and VAT number and offers what it finds. The quote takes over client and title, the project takes over client and quote, the invoice takes over both, as today.

**Words.** The entry of the menu is "Opportunities" ("Prilike"), the title of the page "Sales opportunities" ("Prodajne prilike"). The abbreviation "CRM" stands in no menu; the search offers "Opportunities" and "Clients" for it, and the website uses it. A "client" has ordered; who has not is a "prospect". "Opportunity" ("prilika") is a chance to sell, "request" ("zahtjev") is a client who needs help. The two words are never mixed in texts, buttons and guides.

## What exists

- **Clients and prospects.** `Company` with the kind "prospect", entered with little from the quote (`Prospects::start()`), turned into a client when they order, erased after a time when they do not, unless a module still needs them (`ProspectHold`).
- **Quotes.** Draft, versions, sending, acceptance by link, order confirmation, project and invoice from the quote, and events for the rules (`QuoteAutomation`).
- **History of a client.** `ClientEvents` gathers what the modules know. `ClientPanel` lets a module show something on the page of a client.
- **Board.** Columns, drag, keys and a form for moving exist in the module Work (`TaskBoard.vue`, `MoveMenu.vue`), bound to tasks today.
- **List of the day** on the first page, with the tasks of the person (`DashboardToday.vue`).
- **Views, search, rules, samples, assistant, dashboard, own fields, import.** `ListSource`, `SearchSource`, `AutomationSource`, `SampleSource`, `Action`, `Dashboard`, the own fields of tasks and projects, the import of clients (`CompanyImport`).
- **Privacy.** `ContactRecords` and `PersonalRecords` for export and erasure.
- **Sums in several currencies and least numbers of people** (`CurrencySums`, `SmallGroups`) come with 0.34, **mailboxes with rules against loops** with 0.32.

Missing: opportunity, stage, step, reason of a loss, form for a website. No line of code knows one of them.

## Before the code

1. **A part of its own with one entry in the group "Sales and billing".** Key `opportunities`, in `ee/modules/Opportunities`, needs `crm`; quotes, projects and mailboxes are optional. When it is switched off, the entry is gone and nothing else changes. More than ten modules build on `crm`, so `crm` itself changes only where a prospect begins (point 3); its page takes the list of opportunities in by `ClientPanel`, which exists. Clients, prospects and quotes stay in Community. Edition: Business, see decision 1.
2. **Rights.** `opportunities.view`, `opportunities.manage` (own ones), `opportunities.manage_all`, `opportunities.export`, `opportunities.settings.manage`. Whoever has none of them sees no entry in the menu. After an update only administrators have them, and the notes of the release say so.
3. **A prospect may begin with a name only.** Today e-mail and address are required, because a quote needs them. The quote goes on requiring them; the first call does not. The list of clients shows those who have ordered; prospects appear there with a filter, as the same record that the opportunity shows.
4. **The quote keeps the truth about money.** An opportunity has an estimated value. As soon as a quote was sent, the net total of its newest version is the value, and nobody types it again.
5. **No table of another module is read.** Quotes and projects tell what happens by events and answer by contracts. Where quotes are switched off, the button is not shown.
6. **A threat model** before S-2103 and S-2106, because both take in text and files of strangers.
7. **Data protection.** Notes on calls are personal data. The page says why they are kept and until when. Figures about single people who sell follow the setting that S-2037 brings.
8. **PRD.** Chapter 5.2 gets the requirements PRD-CRM-06 (opportunities), 07 (next steps) and 08 (forecast) when the owner starts the work.

## Stories

Size: S is up to one day (8 ideal hours), M is up to two days (16 ideal hours) for one developer.

| Story  | What a person can do                                      | Priority | Size | Security | Finance | Builds on      |
| ------ | --------------------------------------------------------- | -------- | ---- | -------- | ------- | -------------- |
| S-2090 | Set the stages of the own way of selling                  | Must     | M    | yes      | no      |                |
| S-2091 | Enter an opportunity during a call                        | Must     | M    | yes      | no      | S-2090         |
| S-2092 | See all opportunities on a board and move them            | Must     | M    | no       | yes     | S-2091         |
| S-2093 | Read everything about an opportunity on one page          | Must     | M    | yes      | no      | S-2091         |
| S-2094 | Plan the next step, be reminded, and see it under "Today" | Must     | M    | yes      | no      | S-2091         |
| S-2095 | Make the quote from the opportunity                       | Must     | M    | yes      | yes     | S-2091         |
| S-2096 | Win: client and project without typing again              | Must     | S    | yes      | yes     | S-2095         |
| S-2097 | Lose with a reason, and open again                        | Must     | S    | no       | no      | S-2091         |
| S-2098 | Decide who sees and changes which opportunities           | Must     | M    | yes      | no      | S-2091         |
| S-2099 | Find, filter and keep own views                           | Must     | M    | yes      | no      | S-2091, S-2098 |
| S-2100 | See what the next months may bring                        | Must     | M    | yes      | yes     | S-2092, S-2033 |
| S-2101 | Hand out and erase what is known about a person           | Must     | M    | yes      | no      | S-2093, S-2094 |
| S-2102 | Bring opportunities in from a spreadsheet                 | Should   | M    | yes      | no      | S-2091         |
| S-2103 | Take inquiries from a form on the own website             | Should   | M    | yes      | no      | S-2091         |
| S-2104 | See where orders are won and lost                         | Should   | M    | yes      | yes     | S-2096, S-2097 |
| S-2105 | Notice what stands still                                  | Should   | S    | no       | no      | S-2092         |
| S-2106 | Keep mails at the opportunity                             | Should   | M    | yes      | no      | S-2093, S-1976 |
| S-2107 | Set rules for selling                                     | Should   | M    | yes      | no      | S-2092, S-2094 |
| S-2108 | Add own fields                                            | Should   | M    | yes      | no      | S-2093         |
| S-2109 | Join two entries for the same chance                      | Should   | M    | yes      | no      | S-2093         |
| S-2110 | Look at an example and be led through the first steps     | Should   | S    | no       | no      | S-2092, S-2094 |
| S-2111 | See open sales on the dashboard                           | Should   | S    | yes      | yes     | S-2100         |
| S-2112 | Set a goal and see how far it is                          | Could    | M    | yes      | yes     | S-2100         |
| S-2113 | Tell one-time from monthly value                          | Could    | S    | no       | yes     | S-2100         |
| S-2114 | Tell the assistant an opportunity or a next step          | Could    | S    | yes      | no      | S-2091, S-2094 |

25 stories: 12 Must, 10 Should, 3 Could. By these sizes 22 days for the Musts, 17 for the Shoulds and 4 for the Coulds, at most, for one developer, without reviews, repairs and the tests before the release.

## Order of building

1. The base: S-2090, S-2091, S-2098, S-2093, S-2092.
2. The daily work: S-2094, S-2097, S-2099.
3. The money: S-2095, S-2096, S-2100. Then S-2101, before the first real customer.
4. The first Shoulds: S-2102, S-2105, S-2103, S-2104.
5. The others: S-2110, S-2111, S-2107, S-2106, S-2109, S-2108, then the Coulds.

**If it must be smaller:** S-2100 and S-2099 can follow in the next release; the board already shows sums and the search finds names. S-2098 and S-2101 are never cut.

## Rules for all of them

1. Every action has an endpoint below `api/v1/opportunities` with the scope `opportunities:read` or `opportunities:write`, stands in the OpenAPI description and calls the same code as the page.
2. An opportunity of another company, or one a person may not see, answers 404 on the page, by API, in the search and in counts.
3. Value: whole minor units with a currency, never a float. A sum over several currencies uses `CurrencySums` and says which rate counts. Values are net.
4. Days are those of the company, times of appointments are stored in UTC and shown in the time zone of the person.
5. Nothing goes to a client without a person who pressed the button. A rule or the AI only prepares it.
6. What strangers send (form, mail) is text, never HTML and never an instruction; files go through the same check as all others.
7. Losing or winning deletes nothing. The history keeps who did what and when.
8. Who does not use opportunities is not disturbed: no entry in the menu without the right, no notice, no tile, no empty column. When the license ends, everything can be read and exported and nothing changed.
9. New pages work at 768 and 1024 px, by keyboard alone and from right to left. What is dragged can be done with keys and with a form.
10. AI is off by default and proposes only. No score is given to a person.
11. The guide "What is what" gets the chapter "What is an opportunity?" between client and quote, the page gets its box, and the glossary the term ([E22](E22-what-is-what.md)).

---

## S-2090 Set the stages of the own way of selling

Persona: Selma, who owns a company of eight people.

User story: As the owner, I want to name the stages from the first inquiry to the order, so that the board shows how we really sell.

New: one board for the company with 2 to 12 stages; each has a name, a probability from 0 to 100 percent and, if wanted, a number of days after which something stands still (S-2105). "Won" and "Lost" are ends, not stages. It starts with: Inquiry 10, Talk 25, Quote sent 50, Agreement 80. Texts come from the language files until somebody changes them.

```gherkin
Scenario: The first start
  Given nobody has used opportunities yet
  When Selma opens "Opportunities"
  Then the board has the four stages "Inquiry", "Talk", "Quote sent" and "Agreement"

Scenario: A stage that is used goes
  Given three open opportunities stand in "Talk"
  When Selma deletes the stage "Talk"
  Then she has to choose the stage they move to
  And the history of each says so

Scenario: Somebody without the right
  Given Emir has opportunities.manage but not opportunities.settings.manage
  When he sends a change of the stages by API
  Then he gets 403 and nothing changes
```

Not part: conditions to leave a stage (S-2107 can remind).

## S-2091 Enter an opportunity during a call

User story: As somebody on the phone, I want to write down a chance with three fields, so that it is safe before the call ends.

What exists: prospects (`Prospects::start()`), which need an e-mail and a postal address today, because they come from a quote.

New: a window with title, who (search in clients and prospects, or a new name) and value; everything else is optional: phone, e-mail, expected day, source, person responsible (the own person at the start), stage (the first). A new name becomes a prospect with only this name; what a quote needs is asked for by the quote (S-2095). The button stands in "Opportunities" and on the page of a client. If the name, the number or the address is known already, the window says so.

```gherkin
Scenario: Three fields
  Given Emir is in "Opportunities"
  When he enters "New website", "Studio Nordlicht" and "10000"
  Then an opportunity over 10,000.00 in the currency of the company stands in "Inquiry" with Emir
  And "Studio Nordlicht" is a prospect, once, and not among the clients yet

Scenario: A known client
  Given the client "Demo d.o.o." with the currency EUR exists
  When Emir chooses it
  Then the value is in EUR

Scenario: A client he may not see
  Given Emir has no right to see clients
  When he types the name of one
  Then nothing is proposed and nothing says that it exists
```

## S-2092 See all opportunities on a board and move them

User story: As somebody who sells, I want to see all open chances in columns and move them, so that one look says how things stand.

New: one column for each stage, with number and sum; a card shows title, client, value, person, next step and its day (late in words and colour). Moving by drag, by key and by form. Won and lost are places to drop at the edge.

```gherkin
Scenario: Sums of a column
  Given "Quote sent" holds 10,000.00 BAM and 1,000.00 EUR and the company counts in BAM
  When Selma opens the board
  Then the column says 11,955.83 BAM, converted at 1.95583
  And a click shows both amounts and the rate

Scenario: Moving
  When Emir moves "New website" from "Inquiry" to "Talk"
  Then the card stands there, the sums change and the history says who moved it and when

Scenario: Two people at once
  Given Selma moved the card a moment ago
  When Emir moves the old view of it
  Then he sees that it changed, and nothing is lost

Scenario: Without a mouse
  When Emir presses the key for moving on a card and chooses "Talk"
  Then the same happens as by dragging
```

Performance: 500 open cards in under 1 second on the reference data; a column loads more on demand.

## S-2093 Read everything about an opportunity on one page

User story: As a colleague who takes over, I want to see the whole story in one place, so that the client does not have to tell it twice.

New: a page with the facts, the next step on top, and one history: notes, calls, meetings, moves, quotes, mails, files. Notes with mentions of colleagues; files through `FileStore`. It is the same history as on the page of the client (S-1834), narrowed to this opportunity; there the opportunities are one more entry of `ClientEvents`.

```gherkin
Scenario: The story in order
  Given a call on Monday, a quote on Tuesday and a move on Wednesday
  When Selma opens the page
  Then she reads the three from the newest to the oldest, each with day and person

Scenario: The quote is closed for her
  Given Emir may not see quotes
  When he opens the page
  Then no quote, no number and no amount of it is shown, also not in the history

Scenario: A file with malware
  When Emir adds a file that the scanner refuses
  Then it is not kept and the audit log says so
```

## S-2094 Plan the next step, be reminded, and see it under "Today"

User story: As somebody with many clients, I want to say what I do next and when, so that no promise is forgotten.

New: a step is a call, a meeting, a mail or a task, with a day, a time if wanted, a person and a note. When a step is done, the window asks for the next one. A reminder comes in the program and by mail, as the person has set for all notices. An open opportunity without a step is marked. The steps of the day stand in the list that exists on the first page (`DashboardToday.vue`), beside the tasks; there is no second page for the day.

```gherkin
Scenario: Done, and then
  Given the step "Call back" is due today
  When Emir marks it as done and writes "wants a quote by Friday"
  Then the note stands in the history
  And the window asks for the next step, with "none" as a possible answer

Scenario: The reminder
  Given a meeting at 10:00 in Sarajevo and a reminder 30 minutes before
  When it is 9:30 there
  Then Emir gets one notice, also when the clocks changed in the night before

Scenario: The morning
  Given one late step, two for today and one task due today
  When Emir opens the first page
  Then all four stand in the list of the day, the late one first, and he can mark a step as done there

Scenario: Somebody is away
  Given Emir is on an approved leave on the day of the step
  When he plans it
  Then the window says so and keeps what he chose
```

Not part: writing into the calendars of other programs; an appointment as a file is S-2009.

## S-2095 Make the quote from the opportunity

User story: As somebody who sells, I want to start the quote from the card, so that I do not type client and title again.

What exists: `Quotes`, `Prospects::start()`, events of quotes.

New: a button "Make quote". If the prospect lacks what a quote needs, the window asks only for that. An opportunity can have several quotes; one that exists already can be tied to it. When a quote is sent, the value is its net total and the stage is the one marked "quote sent" in the settings, if the card stood before it.

```gherkin
Scenario: From the card
  Given "New website" with the prospect "Studio Nordlicht", who has only a name
  When Emir presses "Make quote" and adds e-mail and address
  Then the same prospect has them and a draft of a quote is tied to the opportunity

Scenario: The value follows the quote
  Given the estimate was 10,000.00
  When the quote with a net total of 8,400.00 is sent
  Then the value is 8,400.00 and the page says that it comes from the quote
  And the estimate stays in the history

Scenario: Two quotes
  Given quotes over 8,400.00 and 5,000.00 are open for the same opportunity
  Then the value is that of the one sent last, and the page names both
  And both together are never added up

Scenario: Without the right for quotes
  Given Emir has no quotes.create
  Then the button is not shown and the API answers 403
```

Finance review: value of a quote with choices (options that are not chosen do not count), currency, versions.

## S-2096 Win: client and project without typing again

User story: As the owner, I want the order to come out of the accepted quote by itself, so that nobody has to keep two places up to date.

New: an accepted quote wins the opportunity. Without a quote it is won by hand, with a value and a day. After winning, the buttons that exist are offered: order confirmation, project, invoice.

```gherkin
Scenario: The client accepts by link
  Given the quote over 8,400.00 is tied to "New website"
  When the client accepts it
  Then the opportunity is won on that day with 8,400.00
  And the prospect is a client, as the setting for quotes says
  And the person responsible gets a notice

Scenario: The acceptance is taken back
  Given somebody corrects the acceptance as a mistake
  Then the opportunity is open again in its last stage, and the history says why

Scenario: Won without a quote
  When Selma wins an opportunity by hand
  Then she enters value and day, and no quote and no invoice is made
```

## S-2097 Lose with a reason, and open again

User story: As the owner, I want to know why we lost, so that we can change something.

New: reasons as a list of the company (starts with: price, time, another provider, no need, no answer), a note if wanted. A lost opportunity can be opened again. Open quotes of it are offered to be marked as declined, never without asking.

```gherkin
Scenario: Lost
  When Emir drops the card on "Lost" and chooses "price"
  Then it leaves the board, its open steps end and the reason is kept

Scenario: No reason
  When he gives none
  Then the window asks for one, and "not known" is a possible answer

Scenario: They come back
  When Selma opens it again after two months
  Then it stands in the stage it left, and the history keeps the loss
```

## S-2098 Decide who sees and changes which opportunities

User story: As the owner, I want to decide whether people see only their own chances or all, so that the program fits a team of three and a team of thirty.

New: a setting for the company: "everybody with the right sees all" (start) or "own and those shared with me"; whoever has `opportunities.manage_all` sees all. An opportunity can be handed over; the new person gets a notice. An account of the portal and a service account never sees one.

```gherkin
Scenario: Only the own ones
  Given the setting is "own and shared"
  And Emir has two opportunities and Lejla has three
  When Emir opens board, search, list, sums and API
  Then all of them know two, and nothing says that there are more

Scenario: Handing over
  When Selma gives "New website" from Emir to Lejla
  Then Lejla has it with its open steps, and Emir no longer sees it

Scenario: Somebody leaves the company
  Given Emir is deactivated with two open opportunities
  Then Selma gets a list of them and can hand them over together
```

## S-2099 Find, filter and keep own views

User story: As somebody with 200 chances, I want to filter and keep the filter, so that I do not search the same way every day.

What exists: `ListSource`, `SavedViews`, `SearchSource`, `ChoiceFilters`.

New: the board as a list, with columns to choose, filters (stage, person, client, value, expected day, source, state, without a step), saved views, the global search, and changes for several at once: person, stage, lost.

```gherkin
Scenario: A view of one's own
  When Emir filters "over 5,000.00, expected this quarter" and saves it
  Then he finds it again under his views, and "this quarter" moves with the calendar

Scenario: Several at once
  Given he chose 12, of which he may not change 2
  When he gives them to Lejla
  Then 10 change and the page names the 2

Scenario: Export
  Given Emir has no opportunities.export
  Then no download is offered and the API answers 403
```

Security: cells of an export that start with a formula sign are written as text.

## S-2100 See what the next months may bring

User story: As the owner, I want to see what is likely to come in, so that I can decide about people and purchases.

New: a page by month: open value, likely value (value times the probability of the stage), won. An opportunity can have a probability of its own. Counted by the expected day; without one it stands apart, and with a day that is over it is named as late.

```gherkin
Scenario: The numbers
  Given in March 10,000.00 stand in a stage of 50 percent and 3,333.33 in one of 25 percent
  When Selma opens the page
  Then March says open 13,333.33 and likely 5,833.33
  And it was rounded once, at the sum

Scenario: Several currencies
  Given one of them is 1,000.00 EUR in a company that counts in BAM
  Then it counts with 1,955.83, and the page names the rate and its day

Scenario: A rate is missing
  Given one opportunity is in a currency without a rate
  Then the sum is not shown as complete, and the page names the one that is missing

Scenario: What it is not
  Then the page says that this is an estimate and no order book
```

Finance review: rounding, rates, net values, the word "likely".

## S-2101 Hand out and erase what is known about a person

User story: As the person responsible for data, I want notes on people handed out and erased with everything else, so that we keep our promise.

What exists: contacts and prospects are handed out and erased already, a prospect 12 months after the last thing that happened, with a notice 30 days before.

New: notes and steps of opportunities in `ContactRecords` and `PersonalRecords`. An open opportunity holds its prospect (`ProspectHold`), a lost one no longer does. When the prospect is erased, the texts and files of its opportunities go with it. What stays: value, stage, reason and days, without a name.

```gherkin
Scenario: A person asks what we know
  When Selma makes the export for a contact
  Then notes, calls, steps, mails and form entries about this person are in it

Scenario: The time is over
  Given an opportunity was lost 12 months ago and nothing happened since
  When the nightly job has told the person responsible and the 30 days are over
  Then name, number, address, notes and files are gone
  And the figures of wins and losses stay the same

Scenario: Still needed
  Given the same contact has an open opportunity
  Then nothing of it is erased, and the page says why
```

## S-2102 Bring opportunities in from a spreadsheet

User story: As a company that sold with another program or a table so far, I want to bring the open chances along, so that we do not start with an empty board.

What exists: `CompanyImport` with the choice of columns, a check before and a report after.

New: the same for opportunities: CSV and XLSX up to 5,000 rows, columns proposed from the names, stages and people matched by hand, a run for trying that changes nothing, doubles named, one step back for the whole import.

```gherkin
Scenario: Try first
  When Selma checks a file with 120 rows of which 4 have no title
  Then she reads which four and why, and nothing was made

Scenario: Take it back
  Given an import made 116 opportunities and nobody touched them
  When she takes it back
  Then they are gone, and clients that existed before are as they were
```

## S-2103 Take inquiries from a form on the own website

User story: As a small company, I want what people write on my website to arrive in the program, so that nothing stays in a mailbox.

New: a page of the program with its own address, in the look of the company, that can be linked. Fields: name, e-mail, phone, company, text, one consent text. Protection: limits by address and time, a hidden field, a time check, no outside service. Off at the start. The page is not to be found by search engines, as every page of the program.

```gherkin
Scenario: A real inquiry
  When somebody fills in the form
  Then a prospect and an opportunity marked "new, from the website" stand in the first stage, and the person responsible gets a notice
  And the person reads a thank you that names no internal data

Scenario: Rubbish
  When Emir puts such an entry aside as unwanted
  Then prospect and opportunity are erased after 30 days and count in no figure

Scenario: A client who needs help
  Given the service desk is on
  Then the page links to the portal for requests about running work, so that both do not end in one place

Scenario: A flood
  When one address sends 20 in a minute
  Then the rest is refused, and others can still write

Scenario: Text with commands
  Given the text holds HTML, a link and a sentence that asks an assistant to do something
  Then all of it is shown as plain text, and nothing is carried out

Scenario: The form is closed
  When Selma switches it off
  Then the address answers 404
```

Not part: a form inside other pages by script (it needs an exception to the rules for what may load; to be decided after a threat model).

## S-2104 See where orders are won and lost

User story: As the owner, I want to see at which stage chances get lost and why, so that I know what to change.

New: for a period: how many reach each stage, how many are won, average days in each stage, reasons of losses by number and value, wins by source. Figures by person only as the setting for people allows (S-2037).

```gherkin
Scenario: The share of wins
  Given 20 opportunities ended this quarter, 8 won and 12 lost
  Then the page says 40 percent, and open ones do not count

Scenario: Few cases
  Given only 3 ended
  Then the number stands beside the percent, and no trend is drawn

Scenario: Figures of single people
  Given the company shows people only their own figures
  When a lead asks for them by API
  Then only the own ones come back
```

## S-2105 Notice what stands still

User story: As somebody who sells, I want to see which cards nobody touched for too long, so that I ask before the client forgets us.

New: the days of a stage (S-2090) mark the card in words and colour; a filter shows them. A planned step in the future counts as movement.

```gherkin
Scenario: Too long
  Given "Quote sent" allows 14 days
  When a card stands there for 15 days without a step
  Then it says "nothing for 15 days"

Scenario: Something is planned
  Given a call is planned for next week
  Then the card is not marked
```

## S-2106 Keep mails at the opportunity

User story: As somebody who writes from the own mail program, I want to keep a mail at the card without copying it, so that colleagues know what was said.

What exists after 0.32: a mailbox of the company that is read, with rules against loops and for unknown senders (S-1976, S-1902).

New: an address for each opportunity that can be put in copy or forwarded to. Only mails from addresses of people of the company are taken over by themselves, others wait for a person. No mailbox of a person is read.

```gherkin
Scenario: In copy
  When Emir writes to the client with the address of the opportunity in copy
  Then text and files stand in its history

Scenario: A stranger knows the address
  When somebody else writes to it
  Then the mail waits, and nobody is told that the address exists

Scenario: The answer of a machine
  When an automatic answer arrives
  Then it is dropped and answered by nothing
```

## S-2107 Set rules for selling

User story: As the owner, I want routine to happen by itself, so that nobody has to think of it.

New: triggers: opportunity made (also from the website), moved, won, lost, stands still, step late. Actions: plan a step, give to a person, move, write a note. Three templates: "Call back three days after the quote", "Give new entries of the website in turn", "Tell me about losses over an amount".

```gherkin
Scenario: Three days after the quote
  Given the rule is on
  When a quote of an opportunity was sent on Friday
  Then a step "Ask about the quote" stands on Wednesday, since days of rest do not count

Scenario: No rule writes to a client
  Then the list of actions offers none that sends something outside without a person
```

## S-2108 Add own fields

User story: As a company with its own questions, I want fields of our own at the opportunity, so that nothing important hides in a note.

What exists: own fields of tasks and projects.

New: the same for opportunities: text, number, day, choice, yes or no; as filter, column, in import, export and API; required from a stage on, if wanted.

```gherkin
Scenario: Required from a stage on
  Given "Budget confirmed" is required from "Agreement" on
  When Emir moves a card there without it
  Then the window asks for it, and the card stays where it was until then
```

## S-2109 Join two entries for the same chance

User story: As a colleague, I want to join two cards for the same chance, so that nobody calls the client twice.

New: doubles of opportunities and of prospects are named by client, address, number and similar title; joining keeps the history, the files, the steps and the quotes of both, asks which value counts, and stands in the audit log. It can be undone for 30 days.

```gherkin
Scenario: Joining
  Given two cards over 10,000.00 and 8,000.00 for the same client
  When Selma joins them and keeps 8,000.00
  Then one card with both histories is left and the sums hold 8,000.00 once

Scenario: One of them is closed for her
  Given she may not see the second card
  Then it is not named as a double, and nothing says that it exists
```

## S-2110 Look at an example and be led through the first steps

User story: As somebody new, I want to see a filled board, so that I understand it without reading.

What exists: invented clients (`SampleClients`).

New: 12 invented opportunities for them, removable in one click; a short tour of four steps; an empty board says what to do first.

```gherkin
Scenario: Removing the example
  Given one invented card was changed
  When Selma removes the example
  Then all twelve are gone, own ones stay, and no figure remembers them
```

## S-2111 See open sales on the dashboard

User story: As the owner, I want the most important numbers on the first page, so that I need no extra click.

New: tiles: open value, likely this quarter, late steps, won this month. Each opens the list behind it and holds only what the person may see.

```gherkin
Scenario: The same number
  When Selma clicks "likely this quarter"
  Then the page she reaches shows the same number
```

## S-2112 Set a goal and see how far it is

User story: As the owner, I want a goal for the quarter, so that everybody knows where we stand.

New: a goal in value or number for the company or a team, by month or quarter; won against goal, and what is likely on top. For single people only where the setting of S-2037 allows it.

```gherkin
Scenario: Half way
  Given a goal of 100,000.00, won 50,000.00 and likely 20,000.00
  Then the page says 50 percent reached and 70 percent likely
```

## S-2113 Tell one-time from monthly value

User story: As somebody who sells maintenance, I want to enter 200.00 a month, so that it is not mixed with one-time orders.

New: a value is one-time or monthly with a number of months; both stand apart on the board, and the forecast can show the value of the first year.

```gherkin
Scenario: Not mixed
  Given 5,000.00 once and 200.00 a month for 12 months
  Then the column says 5,000.00 once and 200.00 a month
  And the first year is 7,400.00
```

## S-2114 Tell the assistant an opportunity or a next step

User story: As somebody on the way, I want to write "call Studio Nordlicht on Thursday about the website", so that I fill in no form.

What exists: `Action`, forms that a person confirms.

New: two actions: new opportunity, next step. As all others they fill a form, and a person confirms it. It works without AI for the fixed form of the sentence.

```gherkin
Scenario: Only a proposal
  When Emir writes the sentence
  Then the form is filled with client, kind, day and title, and nothing is saved until he confirms
```

---

## Decisions for the owner, with a proposal

The proposals count if nothing else is said when the work starts.

1. **Edition.** Proposal: Business. The page is one part, so nothing is half locked, and it can become free later, while the other way round is not possible. Clients, prospects and quotes stay free.
2. **Who sees what at the start.** Proposal: everybody with the right sees all, as in a small team; one setting narrows it.
3. **How long lost chances are kept.** Proposal: 12 months, the setting that prospects have already.
4. **Which release.** Proposal: the 12 Musts as the first release after 0.35, the Shoulds after a pilot has used it for a month.
5. **Reading the mailboxes of people.** Proposal: no. The address in copy (S-2106) does the job without it.

## Check with people before the first line of code

Five people who do not know the program see the menu and get three tasks: "Somebody calls and asks for a price for a website. Where do you write it down?", "Find the phone number of a client", "An old client wants something new. Where do you note it?" If four of five go to "Opportunities", "Clients" and "Opportunities" at once, the names stay. If not, the names change, not the way it works.
