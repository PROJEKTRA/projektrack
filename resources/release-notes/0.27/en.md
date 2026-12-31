# Release notes 0.27.0 „Jaglac“

Status: finished on 26.12.2026, published in release 0.29.0 of 28.12.2026.

0.27 is about money: how you ask for it, how you work it out and how you see that it is right. It is named after the primrose, one of the first to announce spring.

## What is new in 0.27

| Area                  | Content                                                                                                                                                                                                |
| --------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Company of one person | You can approve your own time and expenses, and so invoice them. It ends by itself when somebody comes who can approve                                                                                 |
| Down payment          | An invoice before the work and a final invoice that takes it off. For now only for sellers in Bosnia and Herzegovina outside the VAT system                                                            |
| Invoices              | The contract number on the invoice and in the e-invoice. What is wrong with an e-invoice is said in words, with a link to where it is solved. Changing the currency of a draft shows the amounts first |
| Time                  | You hand in a whole month from the calendar. Rounding and the minimum booking are set for the company, a customer or a contract                                                                        |
| Contracts             | A budget of money beside the hours, with warnings of its own                                                                                                                                           |
| Projects              | The margin of every contract and work package, and how much of the work is done. Service categories of your own with their tax class                                                                   |
| Hourly rates          | The page of a project says where a rate is missing                                                                                                                                                     |
| Reports               | One service report for a customer over all projects, or on one person                                                                                                                                  |
| Quotes                | Files on a quote, in the email and behind the link                                                                                                                                                     |
| Customers             | The history of a customer: quotes, projects, reports, invoices, payments and reminders in one place                                                                                                    |
| Expenses              | A payment that was undone stays visible. The same cost from an invoice and from expenses counts once                                                                                                   |

## Before you update

- Make a backup first. Issued documents and approved time stay as they are.
- **Rounding:** contracts that are there keep their own rule. A new contract, also one from a quote, takes the rule of the customer, else that of the company. Until you set a rule, every minute counts.
- Payments of expenses undone before 0.27 are only in the audit log.
- For projects closed before 0.27 the history of a customer shows the planned end as the closing day.
- If you come from 0.16, also read the notes of 0.17 to 0.26 below: this update holds all of them.
