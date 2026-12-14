# Release notes 0.14.0

State: 14.12.2026, not yet approved.

0.14 lets you design your invoices and keep the logo of each customer.

## What is new in 0.14

| Area                   | Content                                                                                                                                                                                                                                                                          |
| ---------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Invoice design         | Invoices > Design: color, font, text size, place and size of the logo, side of the address, order of the columns, a text above and below the lines, with a preview. Changing it needs an administrator and a fresh password. An issued invoice keeps the look it was issued with |
| Own fields on invoices | Up to 10 fields of your own (text, number, date, choice), filled in on the draft. Printed fields appear on the PDF, in the Word file and in the e-invoice                                                                                                                        |
| Customer logo          | Upload, replace and remove the logo on the page of a customer                                                                                                                                                                                                                    |
| REST API               | `/api/v1/invoices/design` and `/api/v1/invoices/{invoice}/fields`                                                                                                                                                                                                                |

## To know before you update

- The update changes the database, so it comes as a signed release.
- Cancellations and credit notes do not carry the texts above and below the lines.
- The e-invoice with these texts and fields was checked against the XML schema, not with the official XRechnung validator.
