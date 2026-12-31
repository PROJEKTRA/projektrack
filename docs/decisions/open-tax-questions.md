# Open questions for the tax advisor

Projektrack decides the cautious way until these are answered. Each answer gets its date and changes the rule and its test.

| No. | Question | What Projektrack does until then | Where |
|---|---|---|---|
| 1 | Bosnia and Herzegovina: on which expenses is input tax refunded (hotel, meals, taxi, fuel)? | Hotel and meals are billed with the tax on the receipt, all others without. | `ProjectExpenses::refunded()`; it also decides what an expense takes from a budget of money (S-1826) |
| 2 | May foreign value added tax on a receipt be left out when it is refunded in a refund procedure? | No: billed at the price paid. | `ProjectExpenses::refunded()`; it also decides what an expense takes from a budget of money (S-1826) |
| 3 | Which exchange rate counts for a re-billed expense: of its day or of the invoice? | The rate of its day, printed on the line. | `Invoices::converted()` |
| 4 | How long must receipts be kept in Bosnia and Herzegovina, and is a scan enough? | Nothing is deleted after the first approval. | `Expenses::remove()` |
| 5 | Does re-billed travel follow the tax rate and place of the main service in every case? | Yes; the person can choose the reduced rate. | `Invoices::addExpenses()` |
| 6 | Down payment and final invoices: form and tax. Accountant, 16.12.2026: advance invoices are needed; without VAT while outside the VAT system; record the payment and link the final invoice. Open: the form for a seller in the VAT system. | Not built. | BL-031 |
| 15 | Which IT services fall under article 15(2) point 4 of the Bosnian VAT Act, and is the citation "st. 2 tač. 4 i 5" right in the official gazette? Software development, SaaS and hosting are not named there. | The notice cites it for every service to a business abroad. | `legal_notice.ba_export_service` |
| 16 | For a German adviser: content of an invoice from a seller in Bosnia and Herzegovina without a VAT ID, no German registration needed, and electronic services to consumers in the EU. | The note of section 14a(5) UStG for business customers. | `TaxEngine::notices()` |
| 20 | Which wording is usual in Bosnian, German and English for who bears the costs of a bank transfer (the payer, shared, the recipient), and may it stand beside the payment terms of an invoice for the EU market? May an invoice say that the payer or the recipient bears all charges without a term of the contract, also towards EU customers, where the payment rules may require shared charges? | Nothing is printed unless a company chooses it in the settings or on the draft. | `document.bank_charges.*`, S-1707 |
| 7 | Are fees and default interest of a reminder free of value added tax in Germany and in Bosnia and Herzegovina? | Yes, as damages: the letter shows no tax. | `Dunning::charges()` |
| 8 | From which day does a customer owe default interest when the term stands only on the invoice, and may the first reminder ask for a fee? | From the day after the due date. The company sets the fee per level; none is preset. | `Dunning::charges()` |
| 9 | Interest in leap years, and over a change of the base rate on 1 January or 1 July: by day and by period? | 365 days in every year, and the one rate of the level for the whole time. | `Dunning::charges()` |
| 10 | Bosnia and Herzegovina: rate and method of the default interest, whether it may exceed the principal, and whether a due date on a weekend moves to the next working day? | The rate the company enters, simple interest, no cap; the due date moves. | `Dunning::payable()` |
| 11 | Billing a period in advance: does the tax arise with the invoice or with the payment, and which date of supply must the invoice carry? | The invoice names the period and warns the person before issuing. | `RecurringInvoices`, `Invoices::preview()` |
| 12 | How long are sent quotes that led to no order kept (name, address and VAT ID inside the sealed content) in Germany and in Bosnia and Herzegovina? | They stay. Erasing a prospect removes everything else, including links and recipient addresses. | `Prospects::erase()`, `EraseProspectQuotes` |
| 13 | Is a ZUGFeRD invoice the right default for a new German business customer? | Yes; it can be changed on the customer. | `Prospects::start()` |
| 14 | Is it enough that a discount of one line is printed as a percent only, without its amount (§14 (4) Nr. 7 UStG and the Bosnian rules)? | The line shows the percent and the net after it; the discount on the whole also shows its amount. | `designs/lines.blade.php`, `InvoiceDoc` |
| 21 | Invoice numbers: may the next number be raised after documents were issued (a jump), and with which reason on record? | Not possible: a first number can be set only while none of that year is issued. | `CheckNumbering` |
| 22 | Bosnia and Herzegovina: must the numbering run on across years (no yearly restart)? | It restarts every year, with the year in the number. | `Numbers::take()` |
| 23 | May the format of the number change within a year (for example prefix or padding), and must the old and new format then be told to the tax office? | It may; issued documents keep their number and the counter goes on. | `Numbers::render()` |
| 24 | Registry data of the seller (register number, court, managing directors) for a seller in Bosnia and Herzegovina: which are required on an invoice? | Optional fields, printed when filled. | `Seller` |
| 25 | A cancellation after the seller profile changed: which seller data does it carry, those of the invoice or the current ones? | The current profile at the time of the cancellation. | `Invoices::cancel()` |
| 26 | Fiscal device number and the new law of the Federation of Bosnia and Herzegovina: what must the invoice carry? | Nothing printed beyond the fiscal receipt number. | `Seller` |
| 27 | Which fields of the regulation on the content of an invoice (article 107) must each invoice carry? | The fields in the legal texts confirmed by the accountant. | `Seller::complete()` |
| 28 | A German company (GmbH, UG, AG): the business-letter data of section 35a GmbHG (legal form, seat, register court and number, all managing directors, chair of the supervisory board, share capital if stated). Do invoices need all of them? | Register number, court and directors can be entered and are printed when filled in; no seat, capital or supervisory board field yet. | `Seller::data()` |

## Answers of the accountant, 22.12.2026 (written, passed on by the owner)

Seller in Bosnia and Herzegovina outside the VAT system, services to businesses abroad.

- The note on the place of taxation (article 15 of the VAT Act) is correct.
- A Bosnian and English note on the reverse charge is wanted beside the German one. Owner, 22.12.2026: the notes are written in Bosnian and English unless the invoice is in German.
- Every invoice must carry the fiscal receipt number. Built: no invoice is issued without it.
- The number series may continue as it stands. This does not answer question 22 (restart each year).

Still open: does a cancellation or a credit note need a fiscal receipt number of its own printed on it; must the number of the fiscal device be printed; for a German adviser, is the English wording enough on an invoice to a German business that is not in German.

Order confirmation (S-1731): may it show tax, is the line "This confirmation is not an invoice" enough so it does not count as one, how is a wrong one withdrawn or replaced, and how long is it kept?

Cash book (S-1733). Until the accountant answers, Projektrack decides the cautious way named after each question. No statement is made that the cash book meets a legal requirement.

- Germany and Bosnia and Herzegovina: which content, form and rhythm must a cash book and its report have (daily recording, a counted cash balance per day, signature, VAT shown per entry, a voucher per entry, a maximum amount of cash)? Today: day, number, amount, text, optional receipt number, balance after each entry; no counting record, no tax figures, no limit on cash payments.
- How late may a cash movement be entered? Today any past day is accepted while its month is not sealed; the moment of recording is stored.
- On which day is a correction dated? Today: the day of the first entry, or the day of the correction when that month is sealed.
- The entry number counts by the year in which the entry was recorded, not by the year of its day. Is that acceptable for entries of December recorded in January?
- How long must entries and sealed reports be kept? Today nothing is deleted.

Cash book, order within one day (23.12.2026): where the order of recording would show a shortage on a day, a reversal that brings money back is listed first on that day, so a corrected payment does not look like a shortage. To be confirmed by the accountant.

Matching between BAM and EUR (S-1728, 23.12.2026). Built with the fixed rate 1.95583 and the booking day; nothing is written off. Open for the accountant:

- A tolerance for a payment that differs from the converted amount by a few minor units, and the write-off of cents left open (example: 200.00 EUR paid with 391.16 BAM leaves 0.01 EUR open). Today nothing is tolerated or written off.
- Booking of exchange differences. Today none is booked; money above the converted amount stays unallocated on the payment.
- Bank fees, also those taken from the payment before it arrives. Today they are not booked.
- May 10.00 BAM paid with 5.11 EUR count as paid? 5.11 EUR is 9.99 BAM at the fixed rate; 10.00 BAM is 5.11 EUR rounded half up. Today it counts as paid.
- Which day and rate does the books and the VAT record need for such a payment (booking day or value day)? Today the booking day.

Invoices of suppliers (S-1748, review of 24.12.2026). For the accountant:

- A small business (or a company outside the VAT system) receives a service from abroad without tax and owes the tax itself. Is that tax part of the cost? Today only the total of the invoice counts.
- Domestic tax that cannot be deducted, for example on a hotel or a meal: a registered company books such a supplier invoice net here, but the same receipt entered under Expenses counts with its tax. Which one is right, and must a person be able to say it per invoice? Today: net for every domestic invoice.
- A down payment invoice and the final invoice for the whole amount are both counted. The page warns of a part paid before. Should the result subtract it?
- Which day decides the month of the cost in the result: the day of issue or the day or end of the service? Today: the day of issue.

Cash book (S-1733, review of 24.12.2026). For the accountant:

- The right entry of a sealed month is dated today, like its reversal. Is that how the books want it, or with the day of the first entry in a note?
- The book stays in its first currency. After a change of the company currency it cannot be closed and a new one started. Is that needed, and how is the change booked?

Data of people (S-1765, S-1766, review of 25.12.2026). For the accountant and, where marked, for a lawyer:

- For how many years after somebody left must working time, wages, absences and expenses be kept with the name, in Bosnia and Herzegovina (both entities), in Germany and in Austria? Do the hours for payroll count as wage records that are kept for good (FBiH, law on accounting and audit, article 49, to be checked)? Does the time begin with the last payment or correction when that falls into a later year than the day of leaving? Today: a setting of the company, 10 years to the end of the calendar year; earlier only with a reason that the audit log keeps.
- Is a voucher or a time record good when it says "Former person" and a number after that time? Today: yes, the records stay and only the name goes.
- Should a balance of overtime or vacation that is left be shown before the name is removed? Today: no.
- Is the reason of a paid-out overtime part of the wage records and to be kept with the name? Today: yes, it stays, and only the name in it goes.
- Lawyer: must the answer to a request for access hold the receipts themselves, the cost rate of the person and computed balances? Today: receipts by name only, the rate and the saved entries, no computed balances.
- Lawyer: is the removal of the name enough as an erasure, while documents issued before and backups still hold it?

Language of the books (S-1773, review of 25.12.2026). For the accountant:

- The cash book and the export for the accountant are written in the language of the person who downloads them, if somebody has read that language: today bs, en or de. The same sealed month can so exist in three languages. Must a company in the Federation of Bosnia and Herzegovina always write them in an official language (law on accounting and audit, article 39, wording to be confirmed)?
- Is Bosnian or English good enough for a German seller (AO, section 146 (3): a living language, translations on demand; HGB, section 239 (1))?

Licenses sold, extended and bought online (S-1775, finance review 25.12.2026). Until the accountant answers, every one of these invoices is a draft that a person issues.

- Bosnia and Herzegovina: on which day does the tax arise when a next term is billed before it begins (articles 17 and 19 of the VAT Act)? Example: a term of one year for 2,882.50 BAM plus 490.03 BAM tax, drafted 45 days before it begins. Extends question 11.
- Which date of supply does the first order of a license carry, one day or the period of the license? The same for users added in the middle of a term, and for customers in Germany.
- E-invoice: is the day of delivery (BT-72) right for a next term, or only the period (BG-14)?
- Is a renewal that is paid before its term begins an advance invoice (question 6)?
- Sales through a merchant of record: does PROJEKTRA invoice the merchant the price before or after the fee, and which document is the basis?
- A refund after the tax period of the invoice is closed: cancellation or credit note, and in which period?

Change of the VAT status of the company (S-1787, 25.12.2026). Built: the status counts from a day, the last day of the service decides, a period with the change in it is not issued as one invoice, and an invoice in advance waits until the new status counts. For the accountant (Bosnia and Herzegovina) and a German adviser:

- Bosnia and Herzegovina: which day decides the tax when the invoice or the payment comes before the registration and the service after it, and the other way round (articles 17 and 19 of the VAT Act)?
- Bosnia and Herzegovina: is a period with the first day of the registration in it split, or taxed as a whole by its last day? Is the first day always the one in the decision of the tax authority?
- Germany: when are hours or a maintenance contract agreed parts, so that two invoices are right?
- Germany: the sale that crosses the yearly limit of a small business is taxed itself. Is a status by day enough when there are several sales on that day?
- Germany: payments received in advance as a small business for a service after the change. How is the first invoice corrected or completed?
- Input tax on services received before the change with an invoice after it, and its later correction: is a hint enough? Today the day of the service decides.
- Bosnia and Herzegovina: may or must the VAT number stand on an invoice for a service before the registration? Today it is printed when filled in.
- Is the price agreed with a private customer in a quote the total price after the change? Today the draft warns, and the invoice shows the tax of the day of the service. Also for a lawyer.
- Issued invoices of the time after a first day in the past: cancel and issue again, or a correction document, and in which tax period? Today they are named, and a person corrects them.

VAT number at the public registers and the tax case of a client (S-1791, S-1799, 25.12.2026). Built: rule set 2026.3 asks for the VAT number of a business client in the EU also from a registered company in Bosnia and Herzegovina (rule BA.13); the answer of a register is kept unchanged, and it never changes the tax. For the accountant:

- Bosnia and Herzegovina: which proof does the tax authority want that a client in the EU is a taxable person, the number alone or an answer of the register? The register gives no reference to a company outside the EU.
- Germany: is the qualified answer over the interface, kept with the raw text, its hash, time and person, enough as proof, and for how long must it be kept? How often is a check expected for a client with regular invoices? Today a hint after 30 days.
- Germany: what must a company do when name or address "do not match" while the number is valid? Today it is shown, and nothing is stopped.
- Does a number that was valid at the time of the service and not valid at the time of the invoice, or the other way round, change the tax case?
- Bosnia and Herzegovina: may an invoice without tax go to a business in the EU that has no VAT number, for example a small business, and with which other proof? Today it is refused, also when a person chooses the case.
- Bosnia and Herzegovina: a service before the registration, invoiced after it. Is the sentence "On the day of the service the issuer was not registered" right, and does the VAT number stand on this document?

How a client gets invoices, and what counts as delivered (S-1803, 25.12.2026). Built: a client has a way of delivery (e-mail, a portal of the client, paper); with a portal or on paper a person records the day and the kind of the handover. The program warns, and stops nothing. For the accountant and a German adviser:

- When does an invoice count as received by a portal or by post (extends question 8)? Must fee, interest and the first reminder wait until a handover is recorded? Today the list of reminders shows that none is recorded, and a person decides. When the handover is later than the due day: does interest count from the due day or from the handover (§ 286 (3) BGB)?
- Germany: a business client in the country with an invoice on paper or as a plain PDF. Is a warning enough, or must the program stop it from 2027 or from 2028? Should it ask for the turnover of the year before (limit of 800,000 EUR, § 27 Abs. 38 UStG)?
- Germany: may a service of 2026 that is invoiced in January 2027 still go out on paper?
- Germany: when may an invoice to a public client still be on paper, and does the exception for small businesses hold there as well? The warning about the e-invoice does not appear for a small business and for amounts up to 250 EUR with tax.
- May the handover of a cancelled invoice still be recorded, and how is a wrong entry corrected? Today both can be recorded, and an entry stays.
- Bosnia and Herzegovina: which proof of delivery is asked for, and from when do the planned rules for electronic invoices apply?

Down payment and final invoice (S-1823, 26.12.2026). Built only for sellers in Bosnia and Herzegovina outside the VAT system: the down payment is an invoice of its own with a number of the same series, and the final invoice shows the whole, each paid down payment less and what is left. For the accountant:

- Bosnia and Herzegovina, outside the VAT system: is this form right, and does each of the two documents need a fiscal receipt of its own, and over which amount?
- Does a down payment count for the limit of turnover on the day it is paid or on the day of the service?
- Bosnia and Herzegovina, in the VAT system: which document is written at the payment, with which tax and in which period, and how does the final invoice take it off?
- The seller enters the VAT system between the down payment and the final invoice. Is the tax due on the whole or on the rest? Today the final invoice is stopped.
- A down payment that is not paid when the work is done: cancel it, or name it on the final invoice as open? Today it has to be settled or cancelled first.
- Germany: down payments of a small business, and of a company in the VAT system (tax at the payment, § 13 (1) no. 1 a sentence 4 UStG; final invoice, § 14 (5) UStG). Not offered before the answer.
- Fiscal receipt: the program asks for its number before the document is issued, so before the customer pays. Is a receipt over money not yet received right, or should a pro forma ask for the money and the down payment invoice follow the payment? This is the most important question.
- Fiscal receipt of the final invoice: over the rest or over the whole, is the receipt of the down payment reversed first, and does its number have to stand on the final invoice?
- Value in KM on an invoice in euros: today that of what is left to pay, so that both documents add up to the whole. Right, or the whole, or both?
- Turnover over the end of the year: a down payment of 30,000 KM in December and the rest of 70,000 KM in January. Today the new year holds 70,000 KM; by the day of the service it would hold 100,000 KM and reach the limit.
- Books: is a down payment income on the day it is issued, or an advance received until the service is done? The export names it "Down payment" and keeps the income account.
- Content: does the final invoice have to name the day of payment too, and may "tax 0.00" stand there for a seller outside the VAT system?
- Cents: with 17 % VAT three down payments of 33.33, 33.33 and 33.34 carry 5.67 of tax each, together 17.01, while the whole of 100.00 carries 17.00. The final invoice is then one cent below zero and is refused. Which document takes the cent? To be answered and tested before down payments open for sellers in the VAT system.
- E-invoice of a final invoice with several down payments: the total paid before stands in its field, the single payments and their tax only in the notes. By what we read, Germany accepts that until 30.06.2030 (letter of the Ministry of Finance of 15.10.2026, read in a secondary source). Is that right, and what has to stand there afterwards?
- Reminders: may fees and default interest be asked on a down payment that is not paid?
- Germany, as the country of the customer: when does the customer owe the tax on a down payment (§ 13b UStG), and which day does the document need for it?

Service reports (S-1840, 26.12.2026):

- Is a report without the names of the people enough as an annex to an invoice in Germany and in Bosnia and Herzegovina, when the contract does not ask for names? The usual look names them; leaving them out is a choice of the company.

Mails with invoices (S-1845) and leave (S-1846), 26.12.2026:

- Germany: is the mail an invoice goes with a business letter to keep for six years (§ 147 (1) and (3) AO, § 257 HGB)? Is a list of hours sent along an accounting record to keep for eight years instead? Then the 72 months are too short for the extra file.
- Germany: the time does not end while the papers still matter for a tax that can be assessed (§ 147 (3) AO). Is a hint in the settings enough, or does the deletion need a way to be stopped?
- Bosnia and Herzegovina: do mails and their extra files fall under the ten years confirmed for invoices on 16.12.2026? The program takes it so.
- Leave: may the limit on carried days also cut leave the law gives (§ 7 (3) BUrlG in Germany, the labour laws of the entities in Bosnia and Herzegovina)? The program applies the limit to all days.

Leave by the hour (S-1854) and holidays (S-1856, S-1860), 26.12.2026:

- Germany: may vacation by the hour be agreed for days beyond the legal ones, in which form, and which days are used up first when nothing was said? By LAG Baden-Württemberg (06.03.2019, 4 Sa 73/18) parts of days do not fulfil leave by law. Does the same hold for the half days the program has always had?
- Federation of Bosnia and Herzegovina and Republika Srpska: may annual leave be taken by the hour at all, also at the wish of the worker, beside the first part of at least 12 working days in the Federation and two weeks without a break in Republika Srpska?
- Fewer hours or fewer days of the week in the middle of the year: how is leave earned before counted, and with which pay (Germany: C-415/12, BAG 9 AZR 53/14, 9 AZR 406/17, 9 AZR 486/17)? The program changes no number of days; the company enters it.
- The hours of a day fall after an absence by the hour was approved: may it cost more of a day than when it was granted? The program counts it so and tells the person.
- USA: may hours be taken from the leave of exempt employees without a risk for their status (29 CFR 541.602), and do state laws on paid sick leave ask for smaller units?
- USA: the program counts the days on which the offices of a state close. Texas has two lists (12 or 10 days), Illinois may move Juneteenth in 2027, Pennsylvania sets its days each year. Do private customers in California want 10 April or the Friday before it?
- Germany: does the holiday surcharge follow the place of work (§ 3b EStG names it) instead of the region of the person or the company? Which municipalities count for the holidays of single places, and who looks at the lists each year (Bavaria changed its list from 2025)?

Documents with a look or template of one's own (S-1850, S-1853, S-1857), 26.12.2026:

- May a second name stand in the header or footer beside the legal one, and is the tax number in the footer of the page enough?
- Does a service report as an annex to an invoice have to name the supplier, also in a Word template of one's own? Which of the two files is the record when the DOCX and the PDF look different?
- The document prints time as hours and minutes, the e-invoice has minutes at a price for sixty of them. Is that one invoice for an examiner?
- Leave by the hour on a short day: two hours on a Friday of four hours cost half a day of leave, which the balance shows as 3:36 where the average day has 7:12. Is that the rule for leave counted in working days, and how should the page say it?
- When somebody changes the number of working days in a week, the days of leave of the year are not counted anew by the program; it shows the vacation before and after, and a person changes the number. Is that enough, or does the law ask for a conversion?

Papers read by the assistant, and receipts (S-1862 to S-1866), 28.12.2026. Built: the assistant fills in only what stands on the paper and can be read one way; a person checks and saves it.

- Bosnia and Herzegovina: is the VAT number always the JIB without its first digit, and may the program point out when it is not? Which of the two must an invoice show?
- A receipt with a tip: is the tip part of the expense without tax, and which proof does it need (Germany: § 4 (5) no. 2 EStG)?
- A receipt with several tax rates: is one total of the tax enough, or is it needed for each rate?
- A receipt from abroad in EUR: always without input tax, or marked for the refund procedure?
- A receipt in a foreign currency: the rate of which day and which source (Germany: § 16 (6) UStG; Bosnia and Herzegovina: the central bank)?
- Must an expense say whether a card of the company or private money was used? There is no such field.
- May a photo or a PDF replace the paper in Germany and in Bosnia and Herzegovina?
- A new VAT number of a customer: a correction, or a change from a day on?
- An invoice made from a quote: which day of service counts when nobody names one? The program takes the day of the invoice.
- Germany: new business customers start with a plain PDF. Is that acceptable from 1.1.2027 (§ 27 (38) UStG)?

Service desk, and time booked on requests (S-1899 to S-1905, S-1982), 30.12.2026. For the accountant and, where marked, for a lawyer:

| No. | Question | What Projektrack does until then | Where |
|---|---|---|---|
| 29 | An invoice line made from booked time names the work package and the rate; which requests were worked on stands in the service report. Is that enough as the extent and kind of the service (Germany: § 14 (4) no. 5 UStG, § 31 UStDV; Bosnia and Herzegovina: article 55 of the VAT Act, article 107 of the regulation; what does it ask for?), and must the invoice then name the report? To be answered before the first invoice of time on requests. | The line names package and rate; the report can go along as an annex. | S-1905, extends question 27 |
| 30 | Accountant and lawyer: may the subject of a request stay in booked time, reports and invoices when the person behind it asks for erasure (Art. 17 (3) (b) GDPR), and for how long? Germany: 8 years for invoices since 2025 (§ 14b UStG, § 147 AO). Is a signed service report a voucher with the same time to keep it? Bosnia and Herzegovina: which time, and which article? | It stays in time that was handed in and in what was made of it. | S-1982 |
| 31 | Time booked after the last day of a contract: may it be billed on that contract at the old rate? | It goes to the contract of the work package, also after its end. | S-1905 |
| 32 | Rounding and the minimum: for each day, work package and role, or for each request? What does the contract with the customer have to say? | For each person, work package, role, day and contract. | S-1836, S-1905 |
| 33 | Lawyer: when a contract has a penalty for a missed target, does the record of the program count as evidence, and does an answer on the telephone count as the first reply? | Only a written message counts as the first reply. The program works out no penalty. | S-1899, S-1900 |
| 34 | Must a project be closed and a new one opened when its customer changes, also for work without requests, so that finished invoices and reports keep their customer? | A project that holds requests of its customer cannot change it; any other can. | S-1905 |
| 35 | Lawyer: do the replies of staff to a person belong into the answer to a request for access? | They are not in the file, and neither are internal notes. | S-1982 |

Second look before a quote or an invoice goes out (S-1890, S-1891), 30.12.2026. It is a rule of the company and no check of the law. For the accountant:

| No. | Question | What Projektrack does until then | Where |
|---|---|---|---|
| 36 | Does the approval belong to the voucher, to the description of the procedures or to neither, how long must it be kept in Bosnia and Herzegovina and in Germany, and may the name of who approved go before that time ends? | The audit log keeps who approved which version, amount and limit. | S-1890, S-1891 |
| 37 | Federation of Bosnia and Herzegovina: can it serve as the check of documents before they are booked (law on accounting and audit, article 13 (6), wording to be confirmed), or is that a step of its own? | The guide says that it is no legal or tax check. | S-1891 |
| 38 | Must an export for an examiner show the approval beside the document? | It stands at the document and in the audit log, not in the export for the accounting. | S-1891 |
| 39 | Are these rules right for the limit: quotes without tax and with every option, invoices with tax and before down payments, credit notes on one invoice added up, discounts not seen? | As named. | S-1890, S-1891 |
| 40 | Does an approval need an end, for example the end of the month? | It has none and counts once, for exactly what was shown. | S-1890, S-1891 |
| 41 | Is an exchange rate up to 31 days old, also one worked out through EUR, good enough for this limit and for controlling? | Yes. Without such a rate the document always needs the approval. | `ExchangeRates::MAX_AGE_DAYS` |

Figures of projects (S-1917 to S-1919, S-2034), 30.12.2026. They are for steering and no books. For the accountant and, where marked, for a lawyer:

| No. | Question | What Projektrack does until then | Where |
|---|---|---|---|
| 42 | Does the planned cost hold expenses that nobody passes on, beside time and purchases, and from which day do they count? | The cost so far holds them, by the day they were spent, and the pages say so. | `EarnedValue`, S-1918 |
| 43 | A purchase that is sold on, in a contract by the hour: bought for 300.00, invoiced for 360.00. Does it raise the income? | No: the income is the value of the approved time, and only the cost counts the 300.00. | S-1917 |
| 44 | Discounts and credit notes out of goodwill on invoices of time: do they lower the income of the project? | No, for the same reason. | S-1917 |
| 45 | Down payments and invoices in advance count as income in the month they are issued. Is a note enough that this is no income of the books? | They count so. | S-1917, beside the questions on S-1823 |
| 46 | Expenses count by the day they were spent, purchases by the day of the invoice, time by the day of work. Can months be compared like this? | They count so. | S-1917, extends the question on S-1748 |
| 47 | Germany: may the tax on a receipt from another country with the euro count as refunded? | Yes, like tax of the own country, because only the currency of the receipt is known. | `ProjectExpenses::refunded()`, extends question 2 |
| 48 | Sums of a closed period use the exchange rate of its last day, issued invoices keep their own. Is that right for reports that stand beside the books? | As named. | S-2033 |
| 49 | Does time off that uses up overtime lower the available hours in the utilization, as other leave does? | Yes. | S-1919, S-2034 |
| 50 | Lawyer or data protection officer: does showing the utilization of teams or of single people need the consent of the works council in Germany, and what do the GDPR and the data protection law of Bosnia and Herzegovina ask for? | At first everybody sees only the own figures; the company switches more on. | S-2036, S-2037 |

Numbers of documents (S-1870), 30.12.2026. For the accountant:

| No. | Question | What Projektrack does until then | Where |
|---|---|---|---|
| 51 | Bosnia and Herzegovina: may an invoice and a credit note carry the same number when each has a series of its own? | No: the program refuses two formats that could give the same number. | `CheckNumbering` |

An update that is taken back (S-1878), 30.12.2026. The documents issued since the update no longer exist in the data, and their numbers are given again. For the accountant:

| No. | Question | What Projektrack does until then | Where |
|---|---|---|---|
| 52 | Is it right to enter such an invoice again with the same number, day and content, or must the numbers used since stay unused and the gap be explained by the list in the audit log (Germany: § 14 (4) no. 4 UStG and the rules on keeping books electronically; Bosnia and Herzegovina: the books of issued invoices, and invoices already reported to a fiscal device)? | Each company gets the list of these numbers, enters what its clients already have again first, in the same order, and so gets the same numbers. | S-1878 |

Revenue, expected revenue, dashboards and reports (S-1920, S-2032, S-2047 to S-2049), 30.12.2026. They are for steering and no books. For the accountant:

| No. | Question | What Projektrack does until then | Where |
|---|---|---|---|
| 53 | Is work that is done and approved but not invoiced at the end of a year shown in the books, and at which value? | The page of the revenue shows what is open today, not on the last day of a period that is over, and says so. | S-1920 |
| 54 | Do expenses that are passed on belong into the revenue of reports, or apart from it? | They stand on a line of their own; the sum of all names both. | S-1920 |
| 55 | An invoice credited in full: is its work settled, or can it be invoiced again? | Its hours are not offered again. Who wants to invoice them again cancels the invoice instead. | S-1920 |
| 56 | A cancellation in January of an invoice of December lowers January. Is that right for reports beside the books, or does the old year change? | It takes off in the month it was issued, also over the end of a year. | S-1920, S-2047 |
| 57 | The margin of work at an agreed price: by the date of the invoice, or by the progress of the work at the end of the year? | By the date of the invoice. | S-2048, S-2049 |
| 58 | May the reports "Margin by customer" and "Value of the work by month" go to the tax adviser as working papers, with the note in the file that says what they are not? | Both can be saved as spreadsheet or PDF. The note stands on the page and at the beginning of the file, also when the file comes by mail. | S-2049 |

Still to answer before they are built: exempt services with their reasons (S-1839), and sellers in other countries of the EU (S-1858).
