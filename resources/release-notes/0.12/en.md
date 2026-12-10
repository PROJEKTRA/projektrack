# Release notes 0.12.0

State: 10.12.2026, approved by the product owner. The wording of the BiH notices may change after the accountant's answers in a patch release.

0.12 makes the first real use possible: the first employee, the first client and the first invoice of PROJEKTRA in Projektrack.

## New in 0.12.2

- Invoices: **Correct** an issued invoice in one step (cancellation and a new draft with its lines) and **Copy** any invoice as a template.
- Invoices: **Currency** of a draft (BAM, EUR, USD) with prices converted automatically at the rate of the day; the rate is printed on the invoice.
- Currency (BAM, EUR, USD), country and region are picked from a list: for customers, projects and rates. Regions for Bosnia and Herzegovina, Croatia, Serbia, Germany, Austria and Switzerland. Palestine and Kosovo are listed as states.
- Settings > Security: **New phone**. Move two-factor sign-in to a new phone with a code of the old app or a recovery code, without another administrator.

## New in 0.12.1 (10.12.2026)

- Admin > Users: **Set password**. An administrator sets a temporary password for a person whose invitation did not arrive. The account is active at once, the person is told by mail and chooses their own password at the first sign-in.
- Admin > Users: **Reset two-factor** for a person who lost or replaced their phone.
- About: **What's new** shows the notes of every release, newest first.

## What is new in 0.12

| Area            | Content                                                                                                                                                                                |
| --------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Invoices        | The project number and name on the PDF, the Word copy and the e-invoice (BT-11), also on cancellations and credit notes                                                                |
| Invoice designs | Settings > Invoicing > Invoice design: Classic, Modern or Business, with the company logo and brand color. Each issued invoice keeps its design                                        |
| Invoice sample  | Before the first invoice, a sample of the chosen design with your own seller data and a made-up customer; nothing is numbered or stored                                                |
| Reverse charge  | Invoices from Bosnia and Herzegovina to businesses in the EU carry the reverse charge notice next to the export notice. Customers in Germany keep their German line                    |
| Invitations     | New users get an invitation of their own: who invited, the roles, a link valid for 7 days. Admin > Users can send it again                                                             |
| Users           | Edit name, email and roles of a person. Send a link to set a new password; nobody sees the password. Delete a person without booked data. An invitation that ran out can be sent again |
| Users           | Hourly rate and job role straight from Admin > Users. The last sign-in of each person, with a link to their sign-ins in the audit log                                                  |
| Modules         | Admin > Modules switches modules on and off for the organisation, with what each requires. Also over the API                                                                           |
| Dashboard       | Charts of hours per week (billable and not billable, own or of the team) and net invoiced per month, each with a table view                                                            |
| Service reports | "Chart" shows the billed time of a report per person and per work package. Also over the API                                                                                           |
| System check    | Warns when mails do not leave the server or the queue stands still, and sends a test mail                                                                                              |
| Getting started | Asks for the seller data before the first invoice. Service reports are made with amounts by default                                                                                    |
| Projects        | A deactivated person is no longer offered or added as project member                                                                                                                   |

## Repairs

- Open invitations and password links end with a new password, a new address or a deactivation; at most one invitation a minute per person.
- A string bundle answering late no longer hides the module texts on the first page after sign-in.
- The dashboard stays fast with many time entries.
- Updated date library (nesbot/carbon 3.15.2) for two published security advisories.

## Upgrade notes

- The update has database changes (invitations, contract of time entries). Install it as a signed release: `./projektrack update`.
- A draft invoice previewed before the update is refused once as changed; open the preview again and issue it.

## Known limits

- The wording of the BiH notices and the e-invoice category for exports to the EU wait for the accountant.
- Down payment and final invoices are not built.
- Inviting a user is not in the API yet (the API can unlock a user).

## Still planned

| Planned                                                                          | Target                          |
| -------------------------------------------------------------------------------- | ------------------------------- |
| License prices per module and bundles                                            | 0.13                            |
| Accounting package (payroll first) and inventory management, as optional modules | after 1.0                       |
| Down payment and final invoices                                                  | not fixed, needs the accountant |

## Install and update

`docs/admin/server.md`, `docs/admin/docker.md` or `docs/admin/plain-hosting.md`. Verify a release first: `docs/admin/releases.md`.
