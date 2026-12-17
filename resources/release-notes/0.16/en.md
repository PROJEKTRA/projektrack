# Release notes 0.16.0 „Ris“

As of 17.12.2026, not yet approved.

0.16 makes invoices easier to write and the screens calmer. It is named after the lynx, the shy cat of the Bosnian forests.

## What is new in 0.16

| Area              | Content                                                                                                                                                                                                                               |
| ----------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Invoice draft     | One editor for period, lines, texts, discount, references and own fields, saved in one step or not at all                                                                                                                             |
| Invoice draft     | The total stands on top; Issue invoice, Edit and Add expenses are visible, the rest is under More                                                                                                                                     |
| Invoices on phone | Quantity and price of a line stand under its description                                                                                                                                                                              |
| Lists             | Invoices and quotes: search, status and customer first; order and dates under More filters                                                                                                                                            |
| Look              | Icons in the brand's stroke weight, a short press feedback and a light edge on the main button                                                                                                                                        |
| Task board        | With rows by person, priority or parent, a card dragged into another row takes the person, priority or parent of that row                                                                                                             |
| Invoice draft     | Preview as a PDF marked "Draft", without a number and without storing anything                                                                                                                                                        |
| Projects          | History of a project: who changed what and when, from the audit log                                                                                                                                                                   |
| Projects          | Paste work packages from a spreadsheet, with a preview and an undo for 24 hours                                                                                                                                                       |
| Admin             | Policy for external sharing: quotes, sign-off requests, invoices, dunning notices and automation mails go only to allowed domains                                                                                                     |
| Look              | New fields, cards, tables and dashboard; in dialogs the title and the buttons stay in place                                                                                                                                           |
| Dashboard         | My tasks with the next seven days and the own latest notifications                                                                                                                                                                    |
| Tasks             | A click on a task in the list or on the board opens it in a panel at the side, with status and comments                                                                                                                               |
| Projects          | Portfolio: one table of all projects with grouping, sorting and filters                                                                                                                                                               |
| Projects          | Own fields on projects, on request only for people who may see the budget                                                                                                                                                             |
| Automation        | A rule can post a short message to the chat tool of the company (off until an address is added)                                                                                                                                       |
| Invoices, BiH     | Place of issue and fiscal receipt number on the invoice; the amount in KM on invoices in EUR; notices in Bosnian too                                                                                                                  |
| Invoices, BiH     | Seller outside the VAT system: notices for businesses abroad; for businesses in the EU also reverse charge                                                                                                                            |
| Tasks             | Assignee, priority and due date are changed right in the panel at the side                                                                                                                                                            |
| Tasks on a tablet | Board and calendar work with a finger, upright and held sideways; tables take less room                                                                                                                                               |
| Quotes            | Five days before an undecided quote runs out, its author and sender are told                                                                                                                                                          |
| Notifications     | Dates are written the way the reader writes them                                                                                                                                                                                      |
| Absences          | The approver sees on how many of the requested days time is booked already                                                                                                                                                            |
| Tasks             | Who is away today shows until when, where somebody is chosen                                                                                                                                                                          |
| Task list         | Priority, due and reporter filters, group headings, printing, a range of dates, chosen fields, board keys, move dates by days, copy a link with the filters, add by title, sort by column, start date and work package for many tasks; filters by the days created and changed, grouping by project also on the board, backlog keys |
| Time approval     | An entry with an hourly rate entered by hand says so                                                                                                                                                                                  |
| Board             | Add a task by its title, fold rows                                                                                                                                                                                                    |

- The fiscal receipt number can also be entered under **Edit** of a draft (for who may issue invoices).
- Seller in BiH outside the VAT system: from 90,000 KM of invoices issued in the year, a draft warns of the threshold of 100,000 KM, and also when the draft itself would reach it.
- Fields of forms have a visible line at their foot.

## Before you update

- The update changes no data of your invoices. Issued invoices stay as they are.
- The update adds one empty column to the work packages (the paste they came from); no data is changed.
- A card dragged into another row is changed only if you may assign or edit tasks of that project; otherwise the cell does not light up.
- A board of service desk tickets does not exist yet, as the module does not.
- Seller in Bosnia and Herzegovina: the ten years of retention count from the end of the business year; documents already stored keep their date.
- Seller in BiH outside the VAT system: an e-invoice to a business in the EU needs its VAT ID.
- The update also adds new tables for own project fields and the chat address.
- The update also adds one empty column to the quote versions (the day a reminder was sent); no data is changed.
