# Quick start: controller

From customer to paid invoice. Your role requires two-factor sign-in: see the employee quick start.

<!-- help: Crm::Companies Crm::Company -->
## Customer and contract

1. Open **Customers**, choose **New customer** and enter **Name** and **Billing address**.
2. Under **Tax** choose the **Tax status**. Enter the **VAT ID** or **Tax number**.
3. Under **Invoicing** set **Document language**, **Currency**, **Payment term (days)** and **Invoice format**.
4. Add a contact with email and turn on **Receives invoices**. Choose **Save**.
5. Open the project under **Projects** and choose **New contract**.
6. Enter **Number**, **Contract type**, **Budget (hours)** and **Round up to (minutes)**. Choose **Save**.

<!-- help: Rates::Rates Rates::Surcharges -->
## Rates

1. Open **Hourly rates** and choose **New rate**.
2. Choose **Applies to**, then **Rate per hour**, **Currency** and **From**. Choose **Save**.
3. The most specific rate wins. Set rates before time is approved.
4. Use **End** to close a rate. Approved time that has a value keeps it.

A rate can also hold for one **Contract**, and on a project, client or contract for one job role only (**Only for job role**). A contract rate prices the work packages linked to that contract; a price agreed on a work package, for example from a quote, stays.

Rate in another currency than the project? Under **Exchange rates** choose **New exchange rate**. A rate may be at most 31 days older than the work day. BAM and EUR are fixed.

Surcharges for Saturday, Sunday, public holidays, night and on-call work: open **Hourly rates** > **Surcharges** and choose **New surcharge**. Enter percent of the rate or an amount per hour and who it applies to. A holiday replaces the weekend; night and on-call come on top. Time has no clock time, so use a work package of its own for night or on-call work. Enter 0 where a customer pays none. The customer sees the surcharge in the report and on the invoice. Public holidays come from the module **Absences**, by the region of the person who worked.

<!-- help: Signoff::Signoffs -->
## Approval by the customer

If the module **Customer sign-off** is on, the menu shows **Customer sign-off** with every approved service report.

1. Choose **Send to customer**, tick the contacts and send, or choose **Create link** and hand the link over yourself.
2. The customer reads the report without an account, writes a comment or approves it with their name. You get a notice.
3. **History** shows who did what and when. The IP address and the fingerprint of the report are shown to those with the right `signoff.view_evidence`.
4. **Withdraw** ends every link. When the time of the report changes, it can no longer be approved: make a new version and ask again.

<!-- help: EinvoiceInbound::IncomingInvoices EinvoiceInbound::IncomingInvoice EinvoiceInbound::Mailbox -->
## Incoming invoices

If the module **Incoming e-invoices** is on, the menu shows **Incoming invoices**. It reads XRechnung as XML and ZUGFeRD or Factur-X as PDF. A PDF without invoice data is refused.

1. Choose the file and **Upload**, or let your suppliers send it to your mailbox for e-invoices.
2. Read the invoice. **Please check** names what does not add up, a buyer that is not you, and a second invoice with the same number. It never stops you.
3. Check the proposal for project, work package and cost category, change it or add rows, then choose **Confirm costs**. What you leave out belongs to no project.
4. Not yours? Choose **Reject** and give a reason. The file is kept, and you can still confirm costs later if it was a mistake.

The project shows confirmed costs as **Cost of suppliers** next to the cost of the hours, for who may see costs. The overview **Contribution margin** counts hours only. Companies that get no input tax back book the amount with tax, and so does everybody for tax of another country.

An administrator sets up the mailbox under **Mailbox for e-invoices**: mail server, user name and password of a mailbox used only for invoices. New mails are read every 15 minutes. Anybody can write to this address: compare the bank account before you pay.

<!-- help: Timesheets::Periods -->
## Month close and corrections

1. Open **Month close** and go to the month. Check how many entries are not approved.
2. Approved time wrong? Choose **Correct**, enter **Right time** and **Reason**, then **Save**. You cannot correct your own time.
3. Choose **Lock month**. It now takes no bookings, changes or corrections.
4. Need to change something? Choose **Reopen month** and give a **Reason**.

<!-- help: Invoices::Invoices Invoices::Invoice -->
## Invoice from time

1. Open **Invoices**, click **New invoice** and choose **From time**.
2. Choose **Project**, **Service from** and **Service to**, then **Create draft**.
3. Check the lines. Use **Edit** to add your own.
4. Solve everything under **Before the invoice can be issued:**.
5. Choose **Issue invoice**. Confirm with a code from your authenticator app; you come back to the draft.
6. Choose **Issue invoice** again and confirm. The invoice gets its number and never changes.

Before issuing you can open **Preview**: the draft as a PDF with the mark "Draft" across the page and no number. Nothing is stored and no number is used; it is not a valid invoice.

No project time? Under **New invoice** choose **Free invoice**. An accepted quote without an invoice is under **From a quote**. A draft you do not need: **More**, then **Discard draft**.

<!-- help: Invoices::Recurring -->
## Recurring invoices

For retainers, maintenance and subscriptions open **Invoices** > **Recurring invoices** and click **New recurring invoice**.

1. Enter title, customer, the first day of the first period, the rhythm and the lines. The first day may lie in the past: every period since then gets a draft.
2. Choose whether the draft is made at the beginning of the period or after it.
3. When a draft is made, you get a notice. Check it and issue it as usual; nothing is issued by itself.

New prices count from the next draft on. To end it, enter the last day of a period as **Last day**. If a draft could not be made, the list says why, and Projektrack tries again every hour. A draft you delete is not made again.

With a draft at the beginning of the period you bill in advance. The preview says so, and the invoice can be issued at once. Whether the tax is due with the invoice or with the payment depends on your country: ask your tax advisor once.

<!-- help: Invoices::Invoice Invoices::Invoices -->
## Send, e-invoice, payment

1. Download the **PDF**. With **ZUGFeRD** the XML is inside it. **XRechnung** adds the button **XML**. **Preview** opens the same document in a window over the page; where the browser cannot show it (many phones), the window offers the download. It is there for quotes, status reports, service reports and reminders too.
2. Choose **Send by email**. The contacts that receive invoices are ticked; add other addresses, copies, an own subject and message or one extra file (up to 10 MB). Each address gets its own mail. **Sent by email** shows the state, and **Send again** repeats a failed mail. With XRechnung the XML is attached too.
3. Choose **Record payment** and enter **Amount** and **Date**. Part payments are possible.
4. **Open items** lists what is not paid yet, with days overdue.

XRechnung needs the **Leitweg-ID** and an email contact of the customer, and your contact data and **IBAN** in the settings. E-invoices are not yet checked with the official validators: check them before you rely on them.

The **Edit** editor of a draft changes everything at once and saves it in one go: period, lines, opening and closing text (the invoice design gives the default), a discount on the whole draft, purchase order and ship-to, and your own fields. A discount can also go on a single line (**Discount %**). The **Internal note** is for your team only and can also be changed later. Above the list you can search, filter, sort and **Export CSV**.

<!-- help: Dunning::Dunning -->
## Remind of overdue invoices

If the module **Dunning** is on, the menu shows **Reminders**.

1. **Overdue invoices** shows each one with its last and next reminder. You can select those whose next reminder is due.
2. Click **Create and send**: the contacts that get the invoices receive the letter and the invoice. With **Create only** you download the PDF under **Issued reminders** and post it yourself.
3. Disputed? Click **Put on hold** and enter a reason. Nobody is reminded until that day or until you click **Take off hold**.

Record payments first: the reminder asks for what is open at that moment. An issued reminder never changes.

Fee and interest are asked for in the letter but not added to the invoice, so **Open items** shows the invoice amount only. Book what comes in for them in your accounting. The interest starts after the last day to pay; a due date on a weekend or public holiday moves to the next working day. Under **Levels** private customers have an interest rate of their own: without one, they are asked for no interest.

<!-- help: Invoices::Invoice -->
## Cancel

1. Open the issued invoice and choose **Cancel invoice**. Confirm with a code from your authenticator app.
2. A cancellation with its own number is issued. Its time can be billed again.
3. Payment recorded? Reverse it first with a negative payment. **Record payment** is shown only while an amount is open.

<!-- help: Invoices::Invoice -->
## Correct, copy and currency

1. An issued invoice is never changed. Choose **Correct** and confirm with a code from your authenticator app: the invoice is cancelled by a cancellation with its own number, and a new draft with its lines opens. Fix the draft and issue it. The time and service report stay with the new draft, which names the invoice it replaces; if you discard the draft, they can be billed again.
2. **Copy** makes a new draft with the same customer and lines from any invoice, as a template. The draft can be changed until it is issued.
3. On a draft with manual lines choose **Currency** (BAM, EUR or USD): every price is converted at the exchange rate of today. BAM and EUR have the fixed rate 1.95583; for USD enter the rate under **Rates** first. The rate is printed on the invoice, with its day. A draft from time or a service report keeps the currency of its project; copy it to change the currency.

<!-- help: Rates::Rates Rates::Margin -->
## Rates of a role and of one entry

1. A project rate can hold for one job role only: under **Only for job role** choose the role. People in that role get it before the rate for everybody of the same level.
2. A job role ends on a day: time after it takes the rates without the role.
3. With the right to set entry rates, one time entry gets its own rate before it is approved. After approval its value is frozen.
4. **Contribution margin** shows value, cost and margin of every entry under **Per entry**.

<!-- help: Rates::Rates -->
## Several job roles of one person in a project

1. Open **Hourly rates**, find **Job roles in projects** and choose **Add to a project**. Choose the person, the project and the job role. Repeat it for every role the person works in on that project.
2. Give each role its price with **New rate**: choose the project under **Applies to** and the role under **Only for job role**. A role without a price says **No rate for this role: the other rates apply**.
3. The person now books in one row for each role. The role stays with the entry, the person who approves sees it, and the service report and the line of an invoice made from time carry it.
4. The first role in the list is the main one. It counts where no role is chosen: time booked from a task, recurring bookings, time booked without a network and time booked before the roles were given.
5. **Remove** takes a role away. Booked time keeps it, but no new time can be booked in it.

Rounding and the minimum billing count once for each person, work package, role, day and contract, as each role is a line with its own price.

<!-- help: Invoices::Invoice -->
## Before issuing, numbers and credit notes

1. The draft lists **Please check before issuing:** when the tax country differs from the billing address, or when time on the draft was corrected after drafting. Draft again to bill a correction.
2. **Issue invoice** issues exactly what you saw. If anything changed meanwhile, the draft asks you to look again.
3. A draft is issued in the document language the customer has at that moment.
4. Under settings for invoicing set the **Invoice number prefix** and the **First invoice number** (without a year of their own only before the first invoice), and the same for cancellations. Without a format of your own, the two prefixes must differ, and a prefix the other series already used this year is refused. To continue a series from another system, enter the **Year of the first numbers** (this year or the next) with the first numbers: they count for that year only, for invoices and cancellations alike, and cannot change any more once a number of that year is issued. Once numbers exist, a new first number without a year is refused because it would do nothing. The **Format of invoice numbers** (and of cancellations) is built from `{prefix}`, `{year}` or `{yy}` and `{number}` or `{number:3}` (at least three digits), joined by `-`, `/` or nothing, for example `{prefix}-{year}-{number:3}` gives RE-2026-003. The year is required and the numbers start again every year. A new format applies to documents issued afterwards; issued documents keep their number. Quotes have their own prefix, format and first number under the settings for quotes. A `/` in a number becomes `-` in the name of a file. Projektrack makes sure no number is issued twice and none is skipped within a year; it cannot check the numbers of your earlier system. Ask your accountant before you change the format during a year.
5. A credit note that was wrong: open it, choose **Take back credit note** and give the reason. A cancellation with its own number takes it back; nothing is deleted. The invoice is open again. An invoice credited in full shows **Credited in full**.
6. Every issued document can be downloaded as **Word**. The Word file is a copy and says so under its title; the PDF or e-invoice stays the document of record.
7. Seller in Bosnia and Herzegovina: enter the **Fiscal receipt number** on the draft before issuing. A number entered later is kept with the document but not printed on it.
8. An invoice in EUR also shows the amount in KM at the rate 1.95583. In another document language the legal notices are printed in Bosnian too.
9. Under settings for invoicing enter the **Register number**, the **Register court** and the **Managing directors** if your documents must show them. Each is printed on invoices, quotes and the Word file when filled in; the register number goes into the e-invoice, with the court and the directors as additional legal information. The **IBAN**, the **BIC** and the **E-mail** of the contact are checked when you change them: the IBAN by country, length and check digits, the BIC by its form. A domestic account number is not an IBAN: write it into the field for the bank.
9. Outside the VAT system, billing a business abroad, the invoice says that the service is not taxed in BiH, and for a business in the EU that the recipient is liable. Confirm the wording of the notices with your accountant.
10. Outside the VAT system, a draft warns once the invoices issued in the year reach 90,000 KM (the threshold is 100,000 KM). Only invoices issued in Projektrack count; cancelling an invoice of last year does not lower this year. It also warns when issuing the draft itself would reach 100,000 KM.

<!-- help: Invoices::SalesTax -->
## Sales tax in the United States

For companies in the United States. Open **Invoices** > **Sales tax**.

1. Choose **Add rate**: first the state, then counties, cities and districts, each with the first digits of its ZIP codes. Take the rates from the tax office of the state.
2. Turn on **Services are taxable here** only where the state taxes services.
3. Enter only states where you have to collect the tax. Everywhere else none is charged.
4. A rate changes? Add the new one with its first day. Issued invoices keep theirs.

**Sales tax by place** gives you the figures for your returns. Projektrack does not know the law and does not file returns: ask your tax advisor where you have to collect.

<!-- help: Invoices::Accounting -->
## Export for your accountant

Open **Invoices** > **Accounting** and choose the period.

- **CSV** and **XLSX** hold all issued documents and payments for a spreadsheet. **IIF** is for desktop accounting programs and holds only your own currency.
- **Statement of account** gives a customer a PDF with what was billed, what was paid and what is open.

For an accepted quote, **Create invoice** makes a draft with the same lines and discounts; with a project the hours are left to booked time.

## Bank accounts and statements

Open **Bank** (switch the module on first).

1. Choose **New account**, give a name and the currency, and enter the IBAN (or the domestic account number if there is none). The IBAN is checked by its digits and stored encrypted.
2. Open the account and choose **Import a statement**. Take the statement file from your online banking in the format CAMT.053 (XML), up to 10 MB.
3. The transactions appear as the bank reported them. They cannot be changed or deleted afterwards. A file imported twice adds nothing; two equal payments of one day stay two.
4. A file is refused, with the reason, when it is not a statement, belongs to another account or currency, overlaps a statement already imported, or does not follow the balance of the statement before or after it. Import the missing statement first.

Only administrators and controllers see this page: statements show private payments. Matching: for each payment received the page proposes the invoice it most likely pays: **Clear** when the invoice number is in the reference and the amount is what is open, **Number agrees** when the amount differs (a partial payment), **Only the amount agrees** when exactly one open invoice has that amount. Nothing is booked until you press **Confirm**; the payment is then recorded on the invoice with the day of the bank. A payment above what is open leaves the rest unallocated. **Take back** books a negative payment; both stay in the history. You need the right to match payments and the right to record payments on invoices. Payments in another currency than the invoice are not matched.
