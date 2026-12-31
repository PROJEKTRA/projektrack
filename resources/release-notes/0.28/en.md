# Release notes 0.28.0 „Šeboj“

Status: finished on 26.12.2026, published in release 0.29.0 of 28.12.2026.

0.28 is about what leaves your company and who decides on it: documents are checked and looked through before they go out, and work goes on when somebody is away. It is named after the wallflower, known from the old love songs of Bosnia.

## What is new in 0.28

| Area       | Content                                                                                                                                                  |
| ---------- | -------------------------------------------------------------------------------------------------------------------------------------------------------- |
| E-invoices | Checked by the official rules of EN 16931 and XRechnung before they are issued, where the service for it is set up. A refusal is said in words           |
| Invoices   | A second look before an invoice or a reminder goes to a new address. Texts and extra files of emails can be deleted after a time you choose              |
| Reports    | You choose what stands in a service report, its order and its language. The approved reports of a period go to customers by email, looked through before |
| Quotes     | You read a changed costing (XLSX) back into the quote. You see every change and the new total before it counts                                           |
| Contracts  | Planned hours of a job role for each month, each quarter or the whole contract, with what is used and left                                               |
| Projects   | You drag a work package to its place and can take the move back. The draft of a status report names time added or taken away after the period            |
| Time       | Tasks as rows in the week. With Ctrl+K you book time from any page                                                                                       |
| Approvals  | A deputy approves time and expenses while somebody is away, where you allow it                                                                           |
| Absences   | The team calendar for one project and for a whole year. Carrying over leave names the days in open requests. Project leads can decide on absences        |
| Lists      | Filters and saved views for expenses to approve, service reports and the team calendar, with a last month that moves on                                  |

## Before you update

- Make a backup first. Issued documents and approved time stay as they are.
- **Official check of e-invoices:** it needs a KoSIT service that whoever runs your server sets up beside the program. It is off by default. E-invoices issued earlier were never checked by the official rules.
- **Language of a report:** you can now choose it. An invoice is in the language of the customer, so a report with amounts in another language cannot be invoiced. Make a new version: it is in the language of the customer again.
- **Sending reports:** this needs the new right "Send service reports". Administrators, controllers and project leads who may approve reports get it with the update, roles you made yourself do not. Check who has these roles.
- **Deputies:** they approve time and expenses only after you switch it on in the settings of the absences. Until then they decide only on absences.
- **New addresses:** an invoice or a reminder asks for a second look, and if needed for the password, when the address is new for the customer or was added in the last 24 hours. So it also asks for the first invoice to a customer you have just added. Programs that use the REST API send such addresses in `confirmed_recipients`; without it they are refused.
- **Leave carried over:** before 0.28, people who came in the new year got the days of a full year before it. Check the carry-over of January and correct such numbers by hand. If days change after a carry-over from before 0.28, the page offers the change only once you have carried over again. That replaces numbers entered by hand; the window names them before.
- **Emails of invoices:** texts and extra files are deleted only when you set a time: 72 to 96 months in Germany, 120 elsewhere, counted from the end of the year. Without it everything stays.
- If you come from 0.16, also read the notes of 0.17 to 0.27 below: this update holds all of them.
