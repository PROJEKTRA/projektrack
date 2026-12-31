# Release notes 0.25.0 „Ljubičica“

Status: finished on 25.12.2026, published in release 0.29.0 of 28.12.2026.

0.25 helps a company in its first days: roles, people, the first client and the first invoice. It is named after the violet, one of the first flowers in Bosnian meadows in spring.

## What is new in 0.25

| Area       | Content                                                                                                                                                                                                                                                                              |
| ---------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
| Roles      | **Admin > Roles and rights** says in plain words what each role may do and where a right is risky. You give and take rights, copy a role under a new name, and view the program as a role or a person without changing anything. New are service agent and product owner             |
| Setup      | The basics of the company stand on one page: country, currency, language, time zone and VAT status. A second page holds the public holidays and the usual week. An empty company can start with sample data and remove it again                                                      |
| People     | An invitation names the projects of the new person. You invite up to 200 people from one list, which is checked before anything is sent. The new person checks name, language and time zone once                                                                                     |
| Clients    | While you enter a client, a sentence says which tax an invoice will have and why. You check the VAT number of a client in the EU at the public register with one click, if the company has switched this on, and the answer stays as proof. The import reads spreadsheets (XLSX) too |
| Invoices   | You see net, discount, tax and total while you enter the lines of a draft                                                                                                                                                                                                            |
| VAT status | The VAT status of the company counts from a day. A service before that day keeps the old tax, also on an invoice written later                                                                                                                                                       |
| Search     | The search also finds contacts, quotes and invoices, for each person only what they may see                                                                                                                                                                                          |
| Tasks      | You bring a deleted task back with **Undo**, or within 90 days from the list of deleted tasks of the project                                                                                                                                                                         |
| Own fields | Saving the fields of projects no longer drops fields you may not see, and the history no longer names them                                                                                                                                                                           |
| Passwords  | A new password made of one or two very common words is refused                                                                                                                                                                                                                       |
| API        | People, roles, the basics of the company, holidays, the usual week and sample data can be managed by the API too                                                                                                                                                                     |

## Before you update

- Make a backup first. Issued documents stay as they are.
- Is your company registered for VAT in Bosnia and Herzegovina? Then an invoice without tax to a business in the EU needs the VAT number of the client. Without it the invoice cannot be issued. Add missing numbers in good time; the form of the client says when one is missing.
- The list of clients shows whose tax status does not fit the country. No invoice is issued to them until it is corrected.
- Did the VAT status of your company change while services from before the change were still to be invoiced? Versions up to 0.24 could put a wrong tax on such an invoice, and correcting an older invoice could tax an expense twice. Check these invoices with your accountant.
- Up to 0.24, choosing another region of public holidays also moved the target hours of past months. Now the change counts from a day.
- Tokens for the API: roles and people need the scope `core:people`; such a token is valid for 30 days at most. Setting the usual week and the holidays needs `core:admin`.
- Very common words are refused as new passwords. Existing passwords go on working.
- If you come from 0.16, also read the notes of 0.17 to 0.24 below: this update holds all of them.
