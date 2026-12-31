# Release notes 0.14.0 „Povelja Kulina bana“

State: 14.12.2026, published on 15.12.2026.

0.14 lets you design your invoices and keep the logo of each customer, and completes the way from a quote to an invoice. It is named after the charter of 1189 on free trade in Bosnia.

## What is new in 0.14

| Area                     | Content                                                                                                                                                                                                                                                                          |
| ------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Invoice design           | Invoices > Design: color, font, text size, place and size of the logo, side of the address, order of the columns, a text above and below the lines, with a preview. Changing it needs an administrator and a fresh password. An issued invoice keeps the look it was issued with |
| Own fields on invoices   | Up to 10 fields of your own (text, number, date, choice), filled in on the draft. Printed fields appear on the PDF, in the Word file and in the e-invoice                                                                                                                        |
| Customer logo            | Upload, replace and remove the logo on the page of a customer                                                                                                                                                                                                                    |
| Quote to a new recipient | A quote for somebody who is not a customer yet: **New recipient** in the dialog of a new quote. Accepting the quote makes them a customer. Data of a recipient without an order is erased after the set time (12 months), with a notice 30 days before                           |
| Invoice from a quote     | **Create invoice** on an accepted quote: a draft with the same lines and discounts, for the service period you choose                                                                                                                                                            |
| Discounts and texts      | A discount per line and on the whole invoice; opening and closing text and an internal note per invoice                                                                                                                                                                          |
| Sending by e-mail        | Quotes and invoices to typed addresses, with copies, an own subject and message; one extra file with an invoice                                                                                                                                                                  |
| Lists                    | Search, filters, order and export to CSV or Excel for quotes and invoices, also over the REST API. **Duplicate** makes a new quote from an existing one                                                                                                                          |
| REST API                 | `/api/v1/invoices/design` and `/api/v1/invoices/{invoice}/fields`                                                                                                                                                                                                                |

## To know before you update

- The update changes the database, so it comes as a signed release.
- Cancellations and credit notes do not carry the texts above and below the lines.
- The e-invoice with these texts and fields was checked against the XML schema, not with the official XRechnung validator.
- A new quote no longer preselects a customer.
- The roles administrator, controller and project lead that see customers get the right to enter a new recipient (`crm.prospects.create`).
