# Quick start: controller

From customer to paid invoice. Your role requires two-factor sign-in: see the employee quick start.

<!-- help: Crm::Companies Crm::Company Crm::History -->
## Customer and contract

1. Open **Customers**, choose **New customer** and enter **Name** and **Billing address**.
2. Under **Tax** choose the **Tax status**. Enter the **VAT ID** or **Tax number**.
3. Under **Invoicing** set **Document language**, **Currency**, **Payment term (days)** and **Invoice format**.
4. Add a contact with email and turn on **Receives invoices**. Choose **Save**.
5. Open the project under **Projects** and choose **New contract**.
6. Enter **Number**, **Contract type**, **Budget (hours)** and **Round up to (minutes)**. Choose **Save**.

Type the telephone number of a contact as you like: it is kept as typed. For Bosnia and Herzegovina, Germany, Austria and the United States the page shows it in the form of the country, to readers from elsewhere with the country code, and a tap on it calls. A number without its area or country code, or one the program cannot tell apart, is shown as typed. A remark can stand behind the number. Of two numbers with a slash between them the first one is called: better add a second contact or write the second number as a remark in brackets.

Rounding and the minimum booking are worked out when time is approved, for all that one person books on one day for the same work. The nearest rule counts: the contract, else the customer, else the company, each of the two by itself. Example: the company rounds up to 15 minutes, a customer to 30 and one contract to 6. Of 35 minutes 45 are billed, 60 for that customer and 36 on that contract. The same holds for time on requests of the service desk: three requests of 10 minutes at 15 are 30 billed minutes on one day and 45 on three days. The report names the requests of a day in one line, without the minutes of each.

An administrator sets the rule of the company in the settings under **Projects**. The rule of a customer is on its page under **Rounding of billed time**, with the right to manage contracts of the whole company. A new contract says **As the customer** and shows the value that counts; you can choose another. A contract made from a quote does the same. If the customer pays rounded time, write it in the quote: by itself it does not say so. Contracts from before keep their own rule. Approved time never changes, also when more time is approved later for the same day.

A contract can also have a **Budget (amount)**, without tax and in the currency of the project. You see it with the rights to see budgets and hourly rates. The approved billable time at its rates and the approved expenses the customer pays count against it. An expense belongs to a project: it counts at the contract only when the project has no other. What cannot be counted stands beside the figures, for example time without a rate or an amount in another currency.

**Warnings (percent)** say at which share of a budget the project leads and those who manage contracts are told, for hours and for the amount separately: up to five numbers, for example 50, 80. Without a number nobody is told. A budget never stops work.

**Planned hours** under a contract say how many hours it has: the **Whole contract** each month or each quarter, for example ten hours of support a month, or one job role each month, each quarter, or for its whole term (that of the whole contract is its budget of hours). For the whole contract the page also shows what is booked and not approved yet, and so does each request of the service desk whose task is on this contract. Approved time counts for the month of its day, also when it is corrected later; a new month begins at midnight in the time zone of the company. On a request these hours are read by who may see budgets and by who leads the project; everybody else reads only whom to ask once they are used up. A contract that has ended, is closed or has not started yet offers no hours: the request and the page of the project say so, and the page keeps showing what was used. A rule can start when they run low, for example to ask for an approval. The page of the project then shows used and left hours of this month, this quarter or the contract. What counts is approved working time before rounding; time without a job role counts for the first one the person was given in the project, and a person without a role counts for none. Hours left are not carried over, and a contract that starts in the middle of a month has the full hours of that month. The warnings of the contract hold for these hours too, once for each period. This is planning inside your company: it stands on no document, and nobody is stopped from entering time. A job role with hours in a contract cannot be deleted.

While you enter the tax data, a sentence under **Tax** says how an invoice to this customer would be taxed today, and why. If something is missing, such as the VAT ID, it says so; you can still save. If another tax status fits the country better, **Use it** takes it over. This is a preview: the invoice decides again on its own day. You see it with the right to change tax data, when quotes or invoices are switched on. A service without tax from Bosnia and Herzegovina to a business in the EU needs the VAT ID of the customer.

If the list of customers says that some have a tax status that does not fit the country, choose **Show them**, open each one and correct the tax status. Until then no invoice is issued to them. **Show all** brings back the whole list.

Is the VAT ID of a business in another EU country real? Ask the public register. An administrator switches this on in the settings.

1. Open the customer and find **VAT number at the public register**.
2. Choose **Check now**. The text beside it says what is sent and where.
3. Read the state: **Valid**, **Valid, but under another name**, **Not valid** or **Not checked**. With another name, compare name and address with the customer. When the register names the days a number is valid, they stand in the answer, and an invoice is judged by the day of its service. If the register gives no answer, nothing is known about the number: ask again later.

The answer is kept as proof: when, by whom, at which register, with its **Reference** if there is one, and under **Answer as it came** the original. A company in Bosnia and Herzegovina gets an answer without a reference. If the number, name or address, or your own number, changes, the customer counts as not checked again; the old proof stays. The answer never changes the tax and never stops an invoice. Nothing is asked by itself, not when you save, import or issue.

Many customers at once: under **Customers** choose **Import CSV**. It takes a CSV file and a spreadsheet (XLSX), at most 2 MB, 500 rows and 60 columns, with headings in the first row. A CSV file is UTF-8. Of a spreadsheet the first sheet is read, without a password; numbers are taken as you see them, so a postal code such as 01067 keeps its zero. **Check the file** shows the new, existing and faulty rows with the reason; nothing is saved yet. Under **Columns** choose which column holds what; name, street and city are needed. **Import new customers** then creates the new ones only. A customer with the same name or VAT ID is never changed, not even an archived one. For a longer list, split the file. The customers are saved 50 at a time: if the import stops, the message says how many were created; send the same file again and it goes on from there.

Compare **Rows read** with your list. A CSV file with a quote (") that is not closed is refused, with the line where it opens. What the file leaves out starts with the values of a new customer: your country, your currency, your payment term. If the file has a column for the country, every row needs one. A business abroad is recognised by its VAT ID; without one the row is faulty until the column **Tax status** says what the customer is. The check shows how many new customers have which tax status. These columns take the codes: country as two letters (BA, DE), tax status `domestic`, `eu_business`, `non_eu_business`, `private`, `exempt` or `public_sector`, kind `customer`, `prospect`, `partner` or `supplier`, invoice format `pdf`, `zugferd`, `xrechnung_cii` or `xrechnung_ubl`. Without the column **Tax status** a private person in your own country is entered as domestic. An imported contact receives invoices; an email without a person is kept under the name of the customer.

A question mark beside a field says what the field is for, with an example.

**How invoices get there** says how this customer wants invoices: **By email**, **In a portal of the customer** or **On paper**. Without a choice it is email.

**History** on the page of a customer shows in one list what happened with them: quotes sent and accepted or declined, projects started and closed, approved service reports, invoices issued, sent, paid and cancelled, reminders, and requests opened, closed and opened again, the newest first. Choose a kind or a year; the address of the page keeps the choice. You see only what your rights allow. A request stands there with its number and title, never with messages or notes; one that only the person who asked may see has just its number. Read the requests before you call about an invoice. They are part of the Business edition. For projects closed before this version the planned end stands as the day, when it is over.

<!-- help: Rates::Rates Rates::Surcharges Rates::WorkRoles -->
## Rates

1. Open **Hourly rates** and choose **New rate**.
2. Choose **Applies to**, then **Rate per hour**, **Currency** and **From**. Choose **Save**.
3. The rate set for one time entry comes first, then the most specific rate. Set rates before time is approved. While no rate fits a project, its page says so.
4. Use **End** to close a rate. Approved time that has a value keeps it.
5. A sales rate must be above 0: mark work you do not charge as not billable in its work package. A cost rate may be 0.

A person can work in a project in another job role than in the company. The value of the time then takes the role in the project, the cost the role in the company.

A rate can also hold for one **Contract**, and on a project, customer or contract for one job role only (**Only for job role**). A contract rate prices the work packages linked to that contract; a price agreed on a work package, for example from a quote, stays.

Rate in another currency than the project? Under **Exchange rates** choose **New exchange rate**. A rate may be at most 31 days older than the work day. BAM and EUR are fixed.

Surcharges for Saturday, Sunday, public holidays, night and on-call work: open **Hourly rates** > **Surcharges** and choose **New surcharge**. Enter percent of the rate or an amount per hour and who it applies to. A holiday replaces the weekend; night and on-call come on top. Time has no clock time, so use a work package of its own for night or on-call work. Enter 0 where a customer pays none. The customer sees the surcharge in the report and on the invoice. Public holidays come from the module **Absences**, by the region of the person who worked.

Work roles: open **Work roles** (in the menu next to **Hourly rates**, or the tab of the same name). Each role shows who holds it and from when, the projects where somebody works in it, the number of work packages assigned to it and where else it is named. Search by role, person or project. **New job role**, **Assign to a person**, **Add to a project**, **End** and **Remove** change who has it.

Choose **Rename** to change a name, or **Retire** to stop using a role. A retired role cannot be given to a person or package or used for a new rate; time already booked, rates and issued invoices keep it. **Bring back** makes it available again.

**Delete** works only for a role without history: no rate, no time or timer, no recurring booking, no quote line, and no approved time of a person while they held it. Its assignments to people, projects and work packages are removed with it, after you confirm the list. A work package without another role is then open to everybody on the project. A role with history says where it is named; retire it instead.

Rates at a customer and a contract: the customer page and the contract dialog list, per job role, the hourly rate that holds today and where it comes from; **Add rate** opens the rate dialog with that level chosen. Only who manages sales rates sees them. A rate of one person or one work package is not in this list.

<!-- help: Quotes::Quote -->
## Files with a quote

On a draft quote choose **Add file** under **Files**: PDF, pictures, Word, Excel, text or CSV, up to 25 MB each and 10 files. The arrows change the order. The PDF of the quote lists their names, the email carries them, and the page behind the link offers them for download. When they are larger than 10 MB together, the email carries only the link and says so; a copy (CC, BCC) then says that the files are not with it. After sending, the files cannot change; a new version takes them along and there you can change them. A copy of a quote does not take the files along, because it can be for another customer. A file the virus scan locked is neither mailed nor offered.

<!-- help: Quotes::Quote -->
## Order confirmation and delivery note

Order confirmation: on an accepted quote, **Make order confirmation** gives the accepted lines and total a number of their own (OC-...). It is made once and does not change; **Preview order confirmation** shows it before. The format of the number is set under Settings > Quotes. The customer must be an active customer, not a prospect. The invoice draft made from the quote names the confirmation.

Delivery note: on an accepted quote, **Make delivery note** takes the quantities handed over (what is left is filled in; 0 leaves a line out). A wrong note is taken back with **Take back** and a reason. It shows no prices, gets its own number (DN-...) and is named on the invoice made from the quote. If an invoice draft already names it, discard the draft before you take the note back.

<!-- help: Signoff::Signoffs -->
## Approval by the customer

If the module **Customer sign-off** is on, the menu shows **Customer sign-off** with every approved service report.

1. Choose **Send to customer**, tick the contacts and send, or choose **Create link** and hand the link over yourself.
2. The customer reads the report without an account, writes a comment or approves it with their name. You get a notice.
3. **History** shows who did what and when. The IP address and the fingerprint of the report are shown to those with the right `signoff.view_evidence`.
4. **Withdraw** ends every link. When the time of the report changes, it can no longer be approved: make a new version and ask again.

<!-- help: EinvoiceInbound::IncomingInvoices EinvoiceInbound::IncomingInvoice EinvoiceInbound::Mailbox -->
## Incoming invoices

If the module **Incoming e-invoices** is on, the menu shows **Incoming invoices**. It reads XRechnung as XML and ZUGFeRD or Factur-X as PDF. A PDF without invoice data is refused there: enter that invoice by hand.

1. Choose the file and **Upload**, or let your suppliers send it to your mailbox for e-invoices.
2. Read the invoice. **Please check** names what does not add up, a buyer that is not you, and a second invoice with the same number. It never stops you.
3. Check the proposal for project, work package and cost category, change it or add rows, then choose **Confirm costs**. What you leave out belongs to no project.
4. Not yours? Choose **Reject** and give a reason. The file is kept, and you can still confirm costs later if it was a mistake.
5. Was the same purchase entered as an expense already? The page asks. **Same cost** means only the invoice counts in the result, **Two costs** that both do.

The project shows confirmed costs as **Cost of suppliers** next to the cost of the hours, for who may see costs. The overview **Contribution margin** counts hours only. Companies that get no input tax back book the amount with tax, and so does everybody for tax of another country. Sales tax of the United States is always part of the cost.

An invoice on paper or in a plain PDF: choose **Enter by hand**, fill in supplier, number, date, due date, currency, total without tax, tax (0 when there is none) and total with tax, and add the PDF or a photo if you have it. Total without tax plus tax must be the total with tax, else nothing is saved. When the supplier has an invoice with that number already, you are warned and nothing is saved until you press **Save anyway**; for the result it still counts as one cost. **Country of the supplier** decides, with your tax status, whether the tax is a cost: leave it as in the customer list, or choose another country for a foreign supplier who is not in the list. The invoice is marked **By hand** and then works like a received one. It cannot be changed: reject a wrong entry and enter it again. A credit note cannot be entered by hand.

An invoice shows **Payment open** or **Paid** with the day. A payment confirmed on the bank account page makes it paid (see **Bank accounts and statements**). For a bill paid in cash, by card, from another account or long ago choose **Mark as paid** on the invoice, or tick several in the list first (**Only open invoices** shows what is left, the box in the heading ticks all of it). Enter the **Day of the payment** and a **Note** if you like: the whole open amount counts as paid, for all chosen invoices or for none. No money is moved and the result does not change. **Take the payment back** on the invoice opens it again; a payment the bank made is taken back on the bank account page. A paid invoice cannot be rejected until its payment is taken back.

One bill counts once in the result: the same supplier, the same number (capital letters and spaces do not matter), the same kind and the same year of issue. A credit note, or a bill of another year with that number, counts on its own.

An administrator sets up the mailbox under **Mailbox for e-invoices**: mail server, user name and password of a mailbox used only for invoices. New mails are read every 15 minutes. Anybody can write to this address: compare the bank account before you pay.

<!-- help: Timesheets::Periods -->
## Month close and corrections

1. Open **Month close** and go to the month. Check how many entries are not approved.
2. Approved time wrong? Choose **Correct**, enter **Right time** and **Reason**, then **Save**. You cannot correct your own time. The exception: you work alone, and **I approve my own time and expenses** is on in the settings.
3. Choose **Lock month**. It now takes no bookings, changes or corrections.
4. Need to change something? Choose **Reopen month** and give a **Reason**.

<!-- help: Invoices::Invoices Invoices::Invoice -->
## Quick actions and status tabs

1. On the **Dashboard**, the large buttons at the top (**Write invoice**, **Upload receipt**, **Assign payments**) open the real dialog or page in one click. You see only those you may use. **Upload receipt** opens a new expense.
2. In **Invoices**, the tabs **All**, **Draft**, **Open**, **Overdue** and **Paid** each show how many invoices they hold. A tab keeps your search and the other filters; **Open** also counts the overdue ones.

<!-- help: Invoices::Invoices Quotes::Quotes Projects::Portfolio Work::Board -->
## Save a view of a list

1. Set the filters and the order of the invoices, the quotes, the portfolio, the expenses to approve, the service reports, the team calendar or a board as you need them.
2. Under **Saved views** choose **Save this view** and give it a name.
3. Choose who sees it: **Only me** or **Everybody who may open this list**.

Choose **Last month** or **This month** in place of a month by name, and the view moves on with the calendar: opened in August, **Last month** is July. A report whose period only touches the month is shown as well.

Whoever opens a shared view sees only what their own rights allow. **Put on the dashboard** shows on the dashboard how many entries the view has today, up to twelve views; boards have no such figure. If a filter no longer fits, for example because the customer was removed, the view opens without it and says so. Only who made a view changes or removes it.

<!-- help: Dashboard -->
## Result of the period

The card **Result of the period** on the **Dashboard** shows income, expenses and result for each of the last 12 months, net, in your company's currency. **Show as table** lists the figures.

- **Income**: issued invoices by their issue date, paid or not. Credit notes and cancellations take off in the month they were issued.
- **Expenses**: approved expenses by the day spent, without the tax you get back. With **Incoming e-invoices** on, also supplier invoices you have not rejected, by their issue date.
- **Not counted**: drafts, expenses not yet approved, amounts in other currencies without a rate on the document, and costs not recorded here, such as salaries or rent. It is not your profit for the books.
- **The same cost twice**: a purchase entered as an expense and received as a supplier invoice counts twice until you answer the question on the page of that invoice. It is asked for an approved expense of the same amount and currency, at most 10 days from the day of the invoice. **Same cost** means only the invoice counts, **Two costs** that both do. The records do not change, and you can take the answer back. You need the rights to process incoming invoices and to approve expenses.
- **Euros in a company with KM**: an invoice in euros that states its value in KM counts at that fixed rate, and the card says so.
- **Who sees it**: only who may see invoices and approve expenses for the whole company, and see incoming invoices when that module is on. By default these are administrators and controllers. It needs **Invoices**, and **Expenses** or **Incoming e-invoices**.

<!-- help: Invoices::Invoices Invoices::Invoice -->
## Create an invoice

1. Open **Invoices**, click **New invoice** and choose **From time**.
2. Choose **Project**, **Service from** and **Service to**, then **Create draft**.
3. Check the lines. Use **Edit** to add your own. Hours on a contract with an agreed price (fixed price, retainer, maintenance, hour package) are left out, and the draft says how many: what was agreed is invoiced with the contract. A service report is what the client approved, so nothing is left out of it: with such hours in it, the draft is refused and names the contract. Make a report only of the contract or work package billed by the hour.
4. Solve everything under **Before the invoice can be issued:**.
5. Choose **Issue invoice**. Confirm with a code from your authenticator app; you come back to the draft. For more invoices in the next 5 minutes you need no new code.
6. Choose **Issue invoice** again and confirm. The invoice gets its number and never changes.

Before issuing you can open **Preview**: the draft as a PDF with the mark "Draft" across the page and no number. Nothing is stored and no number is used; it is not a valid invoice.

No project time? Under **New invoice** choose **Free invoice**. An accepted quote without an invoice is under **From a quote**. A draft you do not need: **More**, then **Discard draft**.

The **Contract number** stands on the invoice and in the e-invoice. It is filled in when all time on the draft was booked on one contract; otherwise enter it under **Edit** if the customer needs it.

<!-- help: Invoices::Invoices Invoices::Invoice Quotes::Quote -->
## Down payment and final invoice

A down payment asks for a part before the work is done. For now only companies in Bosnia and Herzegovina outside the VAT system can write one. It is not offered to others, because the rules for them are not settled yet.

1. Choose **New invoice**, then **Down payment**. Choose a project or a customer.
2. Enter the agreed sum and a percentage, or just an amount. Under **Contract or order it is for** say what it belongs to.
3. Issue it like any invoice: it gets a number of the same series. Record the payment when the money arrives.
4. When the work is done, write an invoice for the whole. Under **Edit**, at **Take off down payments**, tick the down payment. The invoice shows the whole, each down payment with number and day, and what is left to pay.

From an accepted quote: choose **Down payment** on the quote. The quote stays open for its final invoice.

- Each down payment is taken off once, and only when it is paid. Cancel or credit what is not paid first.
- One down payment cannot be spread over several invoices. If you invoice every month, ask for no more than one invoice will hold.
- You credited a final invoice in full and write a new one? The old invoice still holds the down payment, so the draft warns you and says how to free it.
- The down payments are more than the final invoice? Give the difference back first, with a credit note to the down payment.
- A down payment that an issued invoice takes off cannot be cancelled before that invoice is. Once it is, the down payment is free again.

<!-- help: Invoices::Recurring -->
## Recurring invoices

For retainers, maintenance and subscriptions open **Invoices** > **Recurring invoices** and click **New recurring invoice**.

1. Enter title, customer, the first day of the first period, the rhythm and the lines. The first day may lie in the past: every period since then gets a draft.
2. Choose whether the draft is made at the beginning of the period or after it.
3. When a draft is made, you get a notice. Check it and issue it as usual; nothing is issued by itself.

New prices count from the next draft on. To end it, enter the last day of a period as **Last day**. If a draft could not be made, the list says why, and Projektrack tries again every hour. A draft you delete is not made again.

With a draft at the beginning of the period you bill in advance. The preview says so, and the invoice can be issued at once. Whether the tax is due with the invoice or with the payment depends on your country: ask your tax advisor once.

**Retainer and maintenance contracts:** on the project, **Set up monthly invoice** next to the contract fills the dialog with the customer, the contract number and its dates; you type the amount. Under **Recurring invoices** you also see which active contracts have none. No draft is made for a period that starts before the contract or reaches past its end. A closed contract gets drafts only for periods up to its end date, and none without an end date. The reason stands at the recurring invoice. A draft from time says when its contract is already billed this way.

<!-- help: Invoices::Invoice Invoices::Invoices -->
## Send, e-invoice, payment

1. Download the **PDF**. With **ZUGFeRD** the XML is inside it. **XRechnung** adds the button **XML**. **Preview** opens the same document in a window over the page; where the browser cannot show it (many phones), the window offers the download. It is there for quotes, status reports, service reports and reminders too.
2. Choose **Send by email**. The contacts that receive invoices are ticked; add other addresses, copies, an own subject and message or one extra file (up to 10 MB). Each address gets its own mail. **Sent by email** shows the state, and **Send again** repeats a failed mail. With XRechnung the XML is attached too. An address that is no contact of the customer and never got an invoice of theirs is named before anything goes out: check it, tick **The addresses are right** and send again; Projektrack may ask for your password or code as well.
3. Choose **Record payment** and enter **Amount** and **Date**. Part payments are possible.
4. **Open items** lists what is not paid yet, with days overdue.

Under **Settings**, **Invoices** the company can say after how many months the text and the extra file of mailed invoices are deleted. Without it nothing is deleted; the invoice, and to whom and when it was sent, always stay.

XRechnung needs the **Leitweg-ID** and an email contact of the customer, and your contact data and **IBAN** in the settings. Before an invoice is issued, Projektrack checks sums, tax, units and addresses of the e-invoice by the rules of the format. What is wrong is said in words under **Before the invoice can be issued:**, and **Solve** leads to where it is put right. **Checks of the e-invoice** says which checks are made; where your server also has the official rules, **Check now** asks them at once, and an invoice they refuse is not issued. If the official check gave no answer, the issued invoice says so, for your company only. A plain PDF is not checked in this way.

The **Edit** editor of a draft is a page of its own. It changes everything at once, shows beside it how the invoice will print while you type (on narrow screens as a second step) without saving anything, and saves it in one go: period, lines, opening and closing text (the invoice design gives the default), a discount on the whole draft, purchase order and ship-to, and your own fields. **Save draft** keeps the changes, **Finish** saves them and goes on to issuing the invoice, and leaving with unsaved changes asks first. A discount can also go on a single line (**Discount %**). The **Internal note** is for your team only and can also be changed later. Above the list you can search, filter, sort and **Export CSV**. **Payment term (days)** is empty for the term of the customer; type a number, or pick the day in **Due date if issued today**, and the two stay in step. The due date of the invoice is counted in calendar days from the day it is issued. Drafts made from time, a report, a quote or a recurring invoice start with the term of the customer.

Under the lines the editor shows **Net**, the tax for each rate and **Gross**, with the **Discount** if there is one, shortly after you stop typing. While a line is incomplete, the last total stays, greyed. Nothing is saved by this, and the tax is decided when the invoice is issued. If the tax cannot be decided yet, the reason stands there instead of tax and total.

A customer who gets invoices in a portal or on paper shows **Mark as handed over in the portal** or **Mark as sent on paper** next to the mail. Download the file, hand it over yourself, and note the day and the number of the receipt. Nothing is sent by this. With XRechnung hand over the XML file: it is the invoice. Reminders say when no delivery was noted: they start more safely with a proof.

<!-- help: Dunning::Dunning -->
## Remind of overdue invoices

If the module **Dunning** is on, the menu shows **Reminders**.

1. **Overdue invoices** shows each one with its last and next reminder. You can select those whose next reminder is due.
2. Click **Create and send**: the contacts that get the invoices receive the letter and the invoice. With **Create only** you download the PDF under **Issued reminders** and post it yourself. When an address is new for the customer, the page names it: check it, tick it and send again.
3. Disputed? Click **Put on hold** and enter a reason. Nobody is reminded until that day or until you click **Take off hold**.

Record payments first: the reminder asks for what is open at that moment. An issued reminder never changes.

Fee and interest are asked for in the letter but not added to the invoice, so **Open items** shows the invoice amount only. Book what comes in for them in your accounting. The interest starts after the last day to pay; a due date on a weekend or public holiday moves to the next working day. Under **Levels** private customers have an interest rate of their own: without one, they are asked for no interest.

<!-- help: Invoices::Invoice -->
## Cancel

1. Open the issued invoice and choose **Cancel invoice**. Confirm with a code from your authenticator app.
2. A cancellation with its own number is issued. Its time can be billed again.
3. Payment recorded? Reverse it first with a negative payment: **Record payment** is shown on a paid invoice too.

<!-- help: Invoices::Invoice -->
## Correct, copy and currency

1. An issued invoice is never changed. Choose **Correct** and confirm with a code from your authenticator app: the invoice is cancelled by a cancellation with its own number, and a new draft with its lines opens. Fix the draft and issue it. The time and service report stay with the new draft, which names the invoice it replaces; if you discard the draft, they can be billed again.
2. **Copy** makes a new draft with the same customer and lines from any invoice, as a template. The draft can be changed until it is issued. Time lines keep their amount to the cent until you change their hours, price or discount.
3. On a draft with manual lines choose **Currency** (BAM, EUR or USD): every price is converted at the exchange rate of today. BAM and EUR have the fixed rate 1.95583; for USD enter the rate under **Rates** > **Exchange rates** first. The question shows the rate, its day and the total before and after. The rate is printed on the invoice, with its day. A line whose price you did not change since gets back exactly the price it had when you return to the first currency; when all lines do, no rate is printed. A draft from time or a service report keeps the currency of its project; copy it to change the currency. A draft with expenses, of a down payment or from an order keeps its currency too, and the page says why. A price that was agreed in a quote or in a recurring invoice can be converted, but the page does not suggest it.

<!-- help: Rates::Rates Rates::Margin -->
## Rates of a role and of one entry

1. A project rate can hold for one job role only: under **Only for job role** choose the role. People in that role get it before the rate for everybody of the same level.
2. A job role ends on a day: time after it takes the rates without the role.
3. With the right to set entry rates, one time entry gets its own rate before it is approved. After approval its value is frozen. The rate was given for the minutes you saw. If minutes are added to the entry later, it ends and the usual rate counts again; fewer minutes or another text do not change it. Check the entry before you approve, and set the rate again if it is meant for all minutes. The person who set the rate gets a notice, and the audit log keeps the old one. Approved time is different: if it is corrected later, all of its minutes keep the rate it was approved with, one set by hand too.
4. **Contribution margin** shows value, cost and margin of every entry under **Per entry**.
5. The page of a project shows the **Margin** of each contract and work package, in amount and percent, to who may see hourly rates and costs: sales value less cost and what suppliers billed. For a fixed price, a retainer, maintenance and an hour package it takes what was invoiced so far instead. An invoice you write by hand, without a project, counts when it names the number of the contract. While time has no value or no cost, the margin is "not known" and the page says how many entries are missing. **Plan and actual** at the top of the page adds all of it up for the project.
6. Expenses of employees that the customer does not pay stand beside the cost of the project, not in it. When they shall count, enter the first day under **Admin** > **Settings** > **Projects**, for example 2027-01-01: earlier ones stay beside it, so margins from before that day do not change.

<!-- help: Rates::Rates -->
## Several job roles of one person in a project

1. Open **Hourly rates**, find **Job roles in projects** and choose **Add to a project**. Choose the person, the project and the job role. Repeat it for every role the person works in on that project.
2. Give each role its price with **New rate**: choose the project under **Applies to** and the role under **Only for job role**. A role without a price says **No rate for this role: the other rates apply**.
3. The person now books in one row for each role. The role stays with the entry, the person who approves sees it, and the service report and the line of an invoice made from time carry it.
4. The first role in the list is the main one. It counts where no role is chosen: time booked from a task, recurring bookings, time booked without a network and time booked before the roles were given.
5. **Remove** takes a role away. Booked time keeps it, but no new time can be booked in it.

Rounding and the minimum billing count once for each person, work package, role, day and contract, as each role is a line with its own price.

## Second look: a second person approves before it goes out

When your company has set an amount, a quote or an invoice from that amount on goes out only after a second person approved it. Below the amount nothing changes.

1. On the draft, choose **Ask for approval** under **Second look**. Everybody who may approve gets a notice, and it stands on their dashboard.
2. The other person opens the draft and chooses **Approve**, or **Refuse** with a reason. Nobody can approve what they wrote, changed or asked for; for a quote this counts for all its versions. If everybody with the right has worked on the draft, an administrator gives the right to one more person.
3. After the approval, send the quote or issue the invoice as always. An invoice gets its number only then.

An approval is for exactly what was shown. When a price, a text, the tax case or the day it is due changes, ask again. Only the number of the fiscal receipt may be added afterwards. Each approval counts once. It has no end and cannot be withdrawn: if you change your mind, tell the person who sends it, or change the draft. After a no, the same draft can be asked about again, also with somebody else; the history shows both answers.

The approval says that a second person looked at the document. It is not a legal or tax check.

A quote counts with everything the customer could choose, without tax. An invoice counts with tax and before down payments are taken off. A quote or an invoice in a currency without a rate from the last 31 days always needs the approval. The amount is rounded as on the document before it is compared.

**Discounts are not seen by the amount.** What counts is the amount after every discount. An invoice of 10,000.00 with a discount of 100 % comes to 0.00 and needs no approval, and neither does one with a line of 10,000.00 and a line of -9,500.00. If your company wants a second look at large discounts, agree on it: the software does not ask for it.

The amounts in a rule and in the second look are not always the same:

| Document | In the condition of a rule | In the second look |
|---|---|---|
| Final invoice of 2,340.00 with a down payment of 1,170.00 taken off | 1,170.00 | 2,340.00 |
| Sent quote of 3,000.00 with an option of 2,000.00 | 3,000.00 | 5,000.00 |

A quote is measured without tax and an invoice with it. With an amount of 1,000.00 for both, a quote of 900.00 needs no approval, but its invoice of 1,053.00 does.

Cancellations, corrections and credit notes from the amount on need it as well: the window says so and offers **Ask for approval**. After the approval, do it again with the same reason and the same amounts. The credit notes on one invoice are added up: from the one on that reaches the amount together with those before, each needs an approval.

A repeated invoice waits as a draft, and whoever may approve is asked at once. What was issued before the company switched this on stays as it is.

<!-- help: Invoices::Invoice -->
## Before issuing, numbers and credit notes

1. The draft lists **Please check before issuing:** when the tax country differs from the billing address, or when time on the draft was corrected after drafting. Draft again to bill a correction. It also says when the register called the VAT ID on this invoice not valid or knows it by another name, or, while the check is switched on, when a business in another EU country was not checked in the last 30 days. You can issue all the same.
2. **Issue invoice** issues exactly what you saw. If anything changed meanwhile, the draft asks you to look again.
3. A draft is issued in the document language the customer has at that moment.
4. Under settings for invoicing set the **Invoice number prefix** and the **First invoice number** (without a year of their own only before the first invoice), and the same for cancellations. Without a format of your own, the two prefixes must differ, and a prefix the other series already used this year is refused. To continue a series from another system, enter the **Year of the first numbers** (this year or the next) with the first numbers: they count for that year only, for invoices and cancellations alike, and cannot change any more once a number of that year is issued. Once numbers exist, a new first number without a year is refused because it would do nothing. The **Format of invoice numbers** (and of cancellations) is built from `{prefix}`, `{year}` or `{yy}` and `{number}` or `{number:3}` (at least three digits), joined by `-`, `/` or nothing, for example `{prefix}-{year}-{number:3}` gives RE-2026-003. The year is required and the numbers start again every year. A new format applies to documents issued afterwards; issued documents keep their number. Quotes have their own prefix, format and first number under the settings for quotes. A `/` in a number becomes `-` in the name of a file. Projektrack makes sure no number is issued twice and none is skipped within a year; it cannot check the numbers of your earlier system. Ask your accountant before you change the format during a year.
5. A credit note that was wrong: open it, choose **Take back credit note** and give the reason. A cancellation with its own number takes it back; nothing is deleted. The invoice is open again. An invoice credited in full shows **Credited in full**.
6. Every issued document can be downloaded as **Word**. The Word file is a copy and says so under its title; the PDF or e-invoice stays the document of record.
7. Seller in Bosnia and Herzegovina: an invoice cannot be issued without the **Fiscal receipt number** (BF). Enter it with the button of that name on the draft. The legal notes are printed in English and Bosnian; on a German document in German and Bosnian.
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

For an accepted quote, **Create invoice** makes a draft with the same lines and discounts; with a project the hours are left to booked time. When you enter the acceptance of a sent quote, **Also create the invoice draft** does both in one step: you give the name of the person who accepted and the day, the draft opens, and a prospect becomes a customer. If the draft cannot be made, nothing is saved and the reason is shown.

<!-- help: Bank::Accounts Bank::Account -->
## Bank accounts and statements

Open **Bank** (switch the module on first).

1. Choose **New account**, give a name and the currency, and enter the IBAN (or the domestic account number if there is none). The IBAN is checked by its digits and stored encrypted.
2. Open the account and choose **Import a statement**. Take the statement file from your online banking in the format CAMT.053 (XML) or MT940, up to 10 MB.
3. The transactions appear as the bank reported them. They cannot be changed or deleted afterwards. A file imported twice adds nothing; two equal payments of one day stay two.
4. A file is refused, with the reason, when it is not a statement, belongs to another account or currency, overlaps a statement already imported, or does not follow the balance of the statement before or after it. Import the missing statement first.

Only administrators and controllers see this page: statements show private payments. CSV files: if your bank offers no CAMT.053 or MT940, import its CSV file. Choose the file, then choose once which column holds the day, the amount (or money in and money out in two columns), the purpose and the name of the other side, the format of the day and the decimal mark. The choice is remembered for the account. A CSV file has no balances, so it is marked unverified; an entry that is in two overlapping CSV files is taken in once. A CSV file may not overlap a statement with balances.

Matching: for each payment received the page proposes the invoice it most likely pays: **Clear** when the invoice number is in the reference and the amount is what is open, **Number agrees** when the amount differs (a partial payment), **Only the amount agrees** when exactly one open invoice has that amount. The proposal stands directly below its payment. Nothing is booked until you press **Confirm**; the payment is then recorded on the invoice with the day of the bank. A payment above what is open leaves the rest unallocated. **Take back** books a negative payment; both stay in the history. You need the right to match payments and the right to record payments on invoices. Payments in another currency than the invoice are not matched. **Split by hand** on a payment received that is open or partly matched lets you choose one or more open invoices in the currency of the account by number or customer and enter an amount for each; the page shows what is left of the payment, and **Confirm** books all of it or nothing.

BAM and EUR: a payment in one of them can pay an invoice in the other at the fixed rate 1 EUR = 1.95583 BAM. It is proposed only when the reference names the invoice number (otherwise use **Split by hand**), is shown with the rate and the booking day, and is confirmed one by one, never with others. A payment that equals the converted open amount settles the invoice; more settles it and leaves the rest of the payment unallocated; less is converted and always leaves at least 0.01 open. Nothing is written off and no exchange difference or bank fee is booked. Other currencies are not matched.

When two or more proposals are **Clear**, **Confirm several** shows them as a list with the total; **Book** then records each payment by itself. One that changed in the meantime is not booked and the message says how many; two payments for one invoice are never in the list. When the bank names the payer's account, tick **Remember this payer as this customer** before you confirm: a later payment from that account is then proposed for the one open invoice of that customer with the same amount (**Remembered payer**), also when another customer has an invoice of that amount. It is only a proposal: check it and confirm. **Forget the remembered payer** on such a payment, or **Take back** on the match it was learned from, removes it. CSV files name no payer account.

Paying back expenses: each person saves the account for paying back (Expenses, **Account for paying back**; the password is asked, the IBAN is stored encrypted and shown only with its last four characters). On the bank account page the panel **Transfer file for expenses** lists the people with approved expenses that are not paid back yet. Choose them and the day and make the file: a SEPA transfer file for an EUR account (only for accounts in the SEPA area), a plain list for another currency. Nothing is sent and nothing is marked as paid: the expenses stay open until the payment shows in the statement, so do not make a second file for the same people. A person whose open expenses are already in an earlier file is marked with its day, and a warning shows when you choose them; the file can still be made. An account changed in the last 7 days is marked: check it with the person before you pay.

Expenses paid from the account: for money that went out, the page proposes the approved expenses of one person that it pays back: everything open, what was open when the transfer file was made, or one expense of exactly that amount. The sum must agree to the cent and be in the currency of the account. **Clear** means the money went to the account the person saved; **Name and amount agree** and **Only the amount agrees** need a check. Nothing is marked until you press **Mark as paid back**; the expenses then carry the booking day of the bank. **Take back** opens them again, and both stay in the history. You need the right to match payments and the right to approve expenses for the whole company; your own expenses are never proposed to you. If your bank books several transfers as one total, mark those expenses as paid back under **Approvals** instead.

Supplier invoices paid from the account (needs **Incoming e-invoices**): when an outgoing payment names the number of an unpaid supplier invoice and is exactly its open amount in the currency of the account, the page proposes that invoice. The amount alone proposes nothing, and where two invoices fit, or another copy of the same bill is paid already, none is proposed. **Mark as paid** sets the invoice to paid on the booking day of the bank; **Take back** opens it again, and both records stay. You need the right to match payments and the right to assign incoming invoices. Part payments, one payment for several invoices and payments in another currency are not matched yet.

The original file of a statement can be downloaded from the list of statements (**Original file**); the password is asked and the download is noted in the log.

Receipts: on the account, **Add receipt** attaches a PDF or photo (up to 10 MB) to a transaction; it is kept and cannot be removed. **Only payments without a receipt** shows the money that went out and has none yet. Opening a receipt asks for your password.

<!-- help: Bank::Cash -->
## Cash book

1. Open **Cash book** in the menu, or the tab **Cash book** on the Bank page. **Balance now** is what should be in the box.
2. **New entry**: enter the day, **Cash in** or **Cash out**, the amount, the receipt number and what it was for. The day cannot be in the future.
3. The balance is shown after each entry and never goes below zero: an entry that would take it below zero, also one dated back, is refused. Within a day the entries count in the order in which you record them.
4. A mistake is not edited or deleted. **Correct** asks for a reason, writes a reversing entry and, if you wish, the right entry. Both and the first one stay. The reversing entry carries the day of the first one, or today when that month is sealed.
5. When a month has ended, **Seal the month** keeps its report (opening balance, entries, closing balance) with a check value. Afterwards nothing can be dated into that month or before it, and this cannot be undone. Seal months with entries in their order.
6. **Export CSV** and **Export PDF** give the month shown; your password is asked. A month that is not sealed is marked as such in the PDF.

There is one cash book, in the currency of the company. Writing it needs the right to write the cash book (administrator and controller); who may see the bank may read it.

<!-- help: Invoices::Catalog Invoices::Invoice -->
## Saved texts and products

Saved texts: in the editor of a draft, **Save as a block** keeps the opening or the closing text under a name for the language of the invoice, and **Insert a saved text** copies it into the field. The text is a copy: changing or removing a block never changes a document. The same saved texts are offered in the editor of a quote, in the language of the customer, for people who may also create invoices. The pencil beside a block renames it or changes its text. Blocks can also be kept for the internal note of a draft (**Edit note** on the draft); that note is never printed.

Products and services: under **Invoices › Products and services** you keep items with a text, unit, net price, currency, language and tax class. In the editor of a draft, **Add a line from the catalogue** adds a line with those values. The line is a copy: a later change or removal in the catalogue never changes a draft or an issued document.

The editor of a quote offers the same choice as **Add a line from the catalogue**, with the items in the currency of the quote and the language of the customer, for people who may also create invoices. The position is a copy and remembers which item it came from; items with a negative price are not offered there.

On the page of the catalogue, **Export CSV** gives all items as a file (UTF-8, semicolon). **Import CSV** adds items from such a file with the columns name, description, unit (piece, hour, day, flat), unit_price, currency, locale and rate_class, at most 2 MB and 1,000 rows. **Check the file** shows the errors of each row first. All rows are imported or none. An import only adds: a row whose name, language and currency are already in the catalogue is an error, so change an existing item on the page.

Stock: tick **Keep stock of this item** in the dialog of an item. The stock is shown in the list; select the number to see the movements and to record **Goods received** or a **Correction** (which may be negative and needs a reason). A movement is never changed or deleted: take a mistake back with a correction.

A delivery note lowers the stock of its lines that were taken from such an item, and taking the note back puts the goods back. A note, or a correction, that would take the stock below zero is refused, unless the item has **The stock may go below zero** ticked (off by default). The quantity of a line moves as it stands, so keep the unit of the item on that line. An item with movements cannot be removed; untick its stock if you no longer count it.

<!-- help: Timesheets::TeamUtilization -->
## See the utilization of teams

Open **Timesheet** > **Utilization** > **Utilization of teams**. Each row is a department or the whole company, each column one of the last twelve months that are over. The share is the sum of the hours for customers divided by the sum of the available hours, in whole percent, not the average of the people. People count in the department they were in on the last day of the month. Hours not approved yet are drawn apart where enough people have some.

At the start everybody sees only their own utilization, so your company first has to switch this on under **Who sees figures of people**. You also need the right **See the utilization of others**, which no role has at the start. Who leads a department sees this one without it. Where fewer than 3 people other than you have hours for customers the cell says **too few people**, and so does another department when the hidden one could be worked out from it. Who manages the settings enters a **target in percent** for the company or a department here, and changes on **Who sees figures of people** whether single people are shown.

<!-- help: Controlling::Dashboard Controlling::Arrange -->
## Put your own dashboard together

The **start page** is the same for everybody and shows what waits for you today. A **dashboard** is a page of your own beside it, with the figures you look at most: what a project earned, how many hours were booked, how busy the team was. It only shows figures that are in Projektrack already and changes none of them. It is not the bookkeeping: for figures of invoices see **Result of the period**, for one project see its own page.

1. On the start page select **Put a dashboard together** (needs the module Controlling).
2. Give it a name and add cards. Only figures you may see are offered. The question mark on a card says what the figure counts.
3. Choose for each card how it is shown (number, chart by month or small table), for which period, for everything or for one project or customer, and how wide it is. **This month** moves on by itself.
4. Move a card with the arrows, or with the arrow keys once the card is selected. A dashboard has at most 12 cards, and you can have 10 dashboards.
5. **Open it in place of the start page** makes it the first page you see. The start page stays one tab away. **As at the beginning** removes all your dashboards again.

Every card is counted again for whoever looks, with the rights of that moment. If you lose a right, the card is simply gone; it comes back with the right. **Not known** means something is missing, for example an entry without a rate, and never means zero. Amounts in two currencies are never added up. Looking at figures of single people is written down, as on every other page.

<!-- help: Controlling::Share Controlling::Offered -->
## Share a dashboard

Share a dashboard when several people should look at the same page, for example the leads on Monday. You need the right **Share dashboards and reports**.

1. Open your dashboard and select **Share**.
2. Choose **Everybody in the company**, departments or people, and save. Below you read how many get it, and which cards some of them will not see because of their rights. They are not told, and you are not told who.
3. **End sharing** takes it away from all others at once. Ending and removing also work when you no longer have the right to share, or without a valid license.

**What is shared, and what is not:** only which cards stand where. Never a number. Each card is counted for whoever looks, so Amra may see the margin of all projects and Selma only the booked hours of hers. Nobody outside the company, no customer and no link can open it.

Who gets a dashboard finds it under **Shared with you** on the start page, can put it **beside the start page**, open it first, or **copy it**. What you change later changes for all; a copy stays as it was. When the owner has left the company, who manages the settings finds the dashboard in the same place under **Owner has left** and takes it over or removes it.

<!-- help: Controlling::Reports -->
## Take a report along as spreadsheet or PDF

Open **Reports** in the menu. A dashboard is for looking, a report is for taking along: to the tax adviser, into a meeting or into a folder. There are four:

| Report | What it says | What it does not say |
|---|---|---|
| **Hours by project** | booked, approved and billable hours | whether they were invoiced |
| **Margin by customer** | what the work brought less what it cost | the profit: rent and other costs of the company are not in it |
| **Utilization by month** | your hours for customers of your available hours; for departments with the right to see them | anything about a single other person |
| **Value of the work by month** | what approved work is worth in the month it was done | the invoices of that month or the money received; its two columns are never added |

1. Choose the report, the period and, where it is offered, one customer or project, and select **Show**.
2. Select **Spreadsheet (XLSX)** or **PDF**. The file holds what the page shows, for everything you may see.

In the spreadsheet amounts, hours and percentages are numbers you can go on counting with. An amount has its currency in the column beside it, hours are written twice: as a number (1.50) and as hours and minutes (1:30). Each currency has its own total. A cell that is not known is **empty**, never 0, and a line below the table says how many there are. Columns you may not see are not in the file. Every file is written to the audit log with your name, the report and the period.

**Three amounts that are easily mixed up:** **Income** on the start page is the sum of the issued invoices. **Value of the time** is what approved hours are worth, invoiced or not. **Income of the work, for the margin** is that value for contracts by the hour, and for an agreed price what was invoiced, in the month of the invoice. So in a month with cost and no invoice yet the margin of an agreed price is negative, and high in the month of the invoice. Every file begins its notes with what the report is not.

Example: Demo d.o.o. brought 10,000.00 BAM in the first quarter and cost 4,460.00 BAM, so the margin says 5,540.00 and beside it BAM.

<!-- help: Controlling::Schedules -->
## Reports by mail

A report can come by itself, for example the hours of last week every Monday at 7:00.

1. Open **Reports** and select **Send by mail**, then **New schedule**.
2. Choose the report, its period, when it goes out and who gets it. **On the third working day of the month** counts Monday to Friday without public holidays, so late entries are in. Times are those of the company.
3. Save. The list shows the next time, the last one, and how many people get nothing now because the right is missing.

**Who gets what:** each person gets an own report, made at that moment with their own rights. The same schedule can therefore bring Amra 40 projects and Selma three. Who has lost the right gets nothing and is not told. Only accounts of the company can be chosen; a report for a customer you send yourself.

**What is in the mail:** hours by project and value of the work by month come as a file. **Margin by customer** and **Utilization by month** come only as a link, as they are about cost and people. The text of the mail never holds an amount. Who has changed the e-mail address and not confirmed it yet gets the link, not the file.

If the server was off at that time, one mail follows, for the day it was meant for. If the owner of a schedule leaves the company, nothing more is sent: who manages the settings and may open these reports is told and takes it over or removes it. If the owner loses the right to look at these reports or to share, the others get nothing. You need **Share dashboards and reports** to send to others; to yourself you may send without it.

<!-- help: Controlling::Revenue -->
## See what was invoiced and what can be

This is part of the Business edition; the module **Controlling** has to be switched on. You also need the rights to see invoices and the value of time.

Open **Revenue** and choose the months and whether the rows are customers, projects or months. All amounts are net.

- **Invoiced** counts every issued document in the month of its date. A credit note or a cancellation takes off in the month it was issued, so an old month never changes. A down payment and its final invoice together count once. Expenses passed on stand below, on a line of their own.
- **Approved, not invoiced** is work you can invoice today, at the rate fixed with the approval. Hours on a draft are still in it and marked. A contract with an agreed price has only its approved hours here, without a value: it brings what you invoice, not what was worked.
- **Handed in, not approved, about** is an estimate at the rate of the day of work, by the rules of today. Time that was not handed in, or was sent back, is not counted.

Good to know:

- The two columns for hours show today, not the end of the period, and hold hours only: expenses still to be passed on are not in them. Older approved hours that are on no invoice are named below the table.
- An invoice written by hand and a down payment take no hours off, so the same work can stand in two columns. A down payment counts when it is issued.
- An invoice credited in full keeps its hours: they are not offered again. If the work is to be invoiced again, cancel the invoice instead.
- Hours follow the kind of contract of today, also in old months. Hours of an internal project without a contract are not shown. A contract by the hour in a project with a fixed price is shown here, but an invoice from time cannot be drafted for it: write it by hand.
- Amounts are rounded for each month, work package and rate, so they can differ from an invoice or the dashboard by a cent.

Choose a customer to see its projects, and a project to see its work packages. **Write an invoice** starts a draft. Example: 70:00 of 100:00 approved hours at 100.00 are invoiced, and 5:00 wait for approval. The row says 7,000.00, 3,000.00 and 500.00.

Whether an invoice is **paid** is another question: see the status in **Invoices**. If you may see invoices in one project only, the page and its sums hold that project alone.

<!-- help: Controlling::RevenueForecast -->
## See what will probably be invoiced

Open **Revenue** > **Expected revenue**. It shows the next six months, each part in a column of its own:

- **Approved, not invoiced, less down payments**: hours you can invoice today, all in the first month. A down payment that no invoice has taken off yet is taken off here, so this can be below zero.
- **Recurring invoices**: in the month of their day, up to the end of the contract. A draft that waits counts until it is issued.
- **Planned hours left**: planned less approved hours of open work packages by the hour, spread over the working days that are left, at the rate of the day. The rate is that of the person responsible for the work package, else one that holds for everybody.
- **Rest of agreed prices**: the budget of the contract less what was invoiced, in the month the contract ends. A contract with a recurring invoice is in that column only.

What should have come before stands in the first month as **late**. Example: 3,000.00 approved, a recurring invoice of 500.00 and 60:00 planned hours at 100.00 make 9,500.00 in April.

**Not in the sum** names what has no month or no value: hours without a rate, work packages without an end, contracts without an end. Open and accepted quotes stand there as well: an open quote is not an order. Expected revenue is not money received either; it says what you will invoice, not when it is paid.
