# Release notes 0.17.0 „Stećak“

Finished on 24.12.2026, published in release 0.29.0 of 28.12.2026.

0.17 brings the bank into the product and makes invoicing shorter. It is named after the stećci, the medieval stone monuments of Bosnia and Herzegovina.

## What is new in 0.17

| Area            | Content                                                                          |
| --------------- | -------------------------------------------------------------------------------- |
| Bank            | Bank accounts and statement import from CAMT.053, MT940 or CSV files             |
| Bank            | Payments are proposed for invoices and expenses; nothing is booked unasked       |
| Bank            | Transfer file for expenses and receipts on bank transactions                     |
| Bank            | Confirm several clear proposals at once, or split a payment by hand              |
| Bank            | A payer can be remembered as a customer; it stays a proposal you confirm         |
| Cash book       | Entries are only added, a month can be closed, CSV and PDF export                |
| Invoices        | One button New invoice, also from an accepted quote; status tabs with counts     |
| Invoices        | Own number formats, payment QR code, bank charges, company data on every page    |
| Invoices        | Saved texts, catalogue of products and services, optional stock                  |
| Catalogue       | CSV export and import; catalogue items also as lines of a quote                  |
| Design          | History of the look with restore; one header line and one footer line            |
| Design          | Invoices, quotes and service reports each with their own look if wanted          |
| Editor          | Invoice and quote drafts on their own page, with the preview beside it           |
| Command window  | Business, with AI set up: one typed command, one proposal that you confirm       |
| Payment term    | A term per invoice draft in days or as a due day; a company default for new ones |
| Bank            | A payment in BAM or EUR can be matched to an invoice in the other, confirmed     |
| Design          | Header and footer of up to four lines, also their own for quotes and reports     |
| Roles           | A tax adviser role that reads invoices and the bank and changes nothing          |
| Menu            | A search field on top with its shortcut; a thin line marks the current page      |
| Quotes          | Order confirmation and delivery notes; accept and draft the invoice in one step  |
| Quotes          | Quote and order confirmation PDFs follow the look of the invoice design          |
| Rates and roles | Rates per contract, role rates per client, work roles on work packages           |
| Rates and roles | Work roles page: who holds each role and where; rename, retire, delete unused    |
| Documents       | Preview in a window of the page; live preview while you edit a draft             |
| Dashboard       | Quick actions and the result of the period per month                             |
| Setup           | Guided setup and a short tour of the product                                     |
| Security        | One confirmation opens protected areas for a period; sensitive steps ask anew    |
| Brand           | An icon of the browser tab, apart from the logo                                  |
| Projects        | Health and hour budgets only for people who may see the budget                   |
| Sharing         | With the sharing policy on, a copied link names the person it is for             |

- Recurring invoices can be set up from a retainer or maintenance contract.
- The currency of an invoice draft stands beside the amounts, with a notice when the customer now has another one.
- Where you keep stock for an item, a delivery note lowers it. Taking the note back restores it.

## Before you update

- Make a backup first. Issued documents stay as they are.
- The setup guide opens by itself only for companies created from now on; existing ones are not redirected.
- The new tax adviser role is given to nobody until you assign it.
- Switch on the module Bank under Admin > Modules. Administrators and controllers get its rights; roles of your own get none.
- Seller in Bosnia and Herzegovina: an invoice can be issued only with its fiscal receipt number.
- Issuing or cancelling an invoice and changes to people, roles, secrets or bank details ask for confirmation every time. For other protected areas, one confirmation lasts for the period you set (5 to 60 minutes, 15 by default).
- Everyone sees the short product tour once, also people who already use the product.
- Health and hour budgets are now hidden from people without the right to see the budget, also over the API.
- Service reports and status report PDFs that are new no longer show hour budgets.
- While a sharing policy is set, copying a link asks for an address.
- A work package with work roles can be booked on only by people who hold one of them or are named on it.
- Check the sentence about bank charges with your accountant before you use it.
