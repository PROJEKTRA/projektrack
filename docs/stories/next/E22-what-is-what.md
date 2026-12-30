# E22: What is what (0.35)

Format and Definition of Done as in `E02-owner-requests-21-12-2026.md`; what holds for every story stands in `E12-documents-money-0.27.md`.

Request of the owner, 30.12.2026: say clearly what each thing is in which part of the business, keep it in the documentation and the guides, and help people in the program with a box or the like where it fits.

## What exists

- "?" on every page with the chapters of the guides about that page, a search and use without a network (`HelpPanel.vue`, `HelpLibrary`, comments `<!-- help: ... -->` in `docs/user`).
- A small question mark at difficult fields (`FieldHint.vue`), one sentence below the title of a page (`Heading.vue`), a hint in empty lists (`EmptyState.vue`), tours.
- The list of terms for people who write and translate (`docs/product/glossary.md`).

Missing: a place that says what a quote, a contract or a request **is**, when one uses it, how it differs from its neighbour, and what comes next. The guides say how, not what.

## The way of the work

This is the order in which everything is explained. A thing that is not built yet is never explained as if it were there: the opportunity gets its chapter with E21.

| Part of the business | Things                                                     | Question it answers                        |
| -------------------- | ---------------------------------------------------------- | ------------------------------------------ |
| Win work             | prospect, client, contact, quote, order confirmation       | Who wants something, and what do we offer? |
| Agree                | contract, rate, budget                                     | What was agreed, and at which price?       |
| Do the work          | project, work package, task, product                       | What has to be done, and by whom?          |
| Help a client        | request                                                    | What does the client need from us now?     |
| Record               | time, expense, absence                                     | What was worked and spent?                 |
| Prove                | service report, sign-off, delivery note                    | How do we show it, and who confirmed it?   |
| Get paid             | down payment, invoice, cancellation, credit note, reminder | What does the client pay?                  |
| Pay others           | incoming invoice, supplier                                 | What do we pay?                            |

Pairs that people mix up, each explained once, in both chapters with the same words: prospect and client; quote and order confirmation; quote and contract; project and product; work package and task; task and request; service report and invoice; cancellation and credit note; expense and incoming invoice; budget and rate; role in the company and role in a project.

## Stories

| Story  | What a person can do                                                           | Priority | Size | Edition   | Security | Finance |
| ------ | ------------------------------------------------------------------------------ | -------- | ---- | --------- | -------- | ------- |
| S-2115 | Read in one guide what is what, along the way of the work                      | Must     | M    | Community | no       | yes     |
| S-2116 | See beside the title what a page is about, and in an empty list where to begin | Must     | M    | Community | yes      | no      |
| S-2117 | Get one sentence at a choice that people mix up                                | Should   | S    | Community | no       | yes     |

## S-2115 Read in one guide what is what

Persona: Amra, who starts in an office on Monday and has never used such a program.

User story: As somebody new, I want one short guide that says what each thing is and what comes after it, so that I put things in the right place at the first try.

New: a guide "What is what" (`docs/user/{en,bs,de}/terms.md`), the first in the list of guides. It begins with the way of the work on one screen, then one chapter for each thing, always in the same form, at most about 90 words: **What it is** (one sentence), **When you use it**, **Not to be mixed up with**, **What comes next**, and an example of one invented order that goes through the whole guide. A chapter names its pages, so the "?" of a page shows it first. Chapters about parts of the Business edition say so. The words are those of `glossary.md`, which gets what is missing in it (prospect, order confirmation, delivery note, sign-off, request, product, credit note where missing).

```gherkin
Scenario: From a page
  Given Amra is on the page of the quotes
  When she opens "?"
  Then the first chapter is "What is a quote?", and after it come the chapters on how to work with quotes

Scenario: Searching for the difference
  When she types "storno" into the search of the help
  Then she finds the chapter that tells cancellation and credit note apart

Scenario: The same order from beginning to end
  When she reads the guide
  Then the example goes from the prospect over quote, contract, project, time and service report to the paid invoice, with the same names and amounts that add up

Scenario: A word is wrong
  Given a term in the guide differs from the name the program shows on that page
  Then a test fails
```

Finance review: the chapters about quote, contract, down payment, invoice, cancellation, credit note, reminder. They explain and give no advice on tax.

## S-2116 See beside the title what a page is about

User story: As somebody who opens a page for the first time, I want a small box that says what belongs here, so that I need not ask a colleague.

New: a quiet question mark beside the title of the main pages (clients, client, quotes, quote, projects, project, contract, tasks, service desk, products, week, expenses, service reports, sign-offs, invoices, incoming invoices, reminders, rates). It opens a box with two or three sentences, "Not to be mixed up with", and "Read more", which opens the help at that chapter. Empty lists say the same in one sentence, with the button to begin. Nothing opens by itself, nothing covers the page, and there is nothing to close every day. The text of the box is in the language files, so the company can change it as all other texts.

```gherkin
Scenario: The box
  When Amra presses the question mark beside "Service reports"
  Then she reads that a report proves work and is no invoice, and that the invoice is made from it

Scenario: By keyboard and by screen reader
  When she reaches it with Tab and presses Enter
  Then the box opens, is read out, closes with Escape, and the focus is where it was

Scenario: On a tablet, from right to left
  Then the box fits into 768 px, and in Arabic it opens at the right side

Scenario: A part is switched off
  Given the company has no quotes
  Then no box names quotes as the next step

Scenario: Somebody who does not need it
  Then the page is as fast and as tall as before
```

Security: no box says anything about data or rights of the person; the text is the same for everybody.

## S-2117 Get one sentence at a choice that people mix up

User story: As somebody in a hurry, I want one sentence where I have to choose, so that I do not make the wrong thing.

What exists: `FieldHint.vue`.

New: a hint only at these places: prospect or client in a new quote; cancel or credit note on an invoice; work package or task when something new is made in a project; billing model of a contract; expense or incoming invoice when a receipt is uploaded; request or task in the service desk. Where such a sentence exists already, it stays.

```gherkin
Scenario: Cancel or credit note
  Given an invoice went out with a wrong amount
  When Selma opens the choice
  Then one sentence for each says when it is right, in the words of the guide
```

Not part: a tour for each page, videos, a chat, texts that open by themselves.

## Rule for all that comes later

A story that brings a new thing with a name of its own is finished only when the guide, the glossary and the box say what it is, in which part of the business it belongs, and what it is not. This is part of the Definition of Done from now on.
