# Open questions for the tax advisor

Projektrack decides the cautious way until these are answered. Each answer gets its date and changes the rule and its test.

| No. | Question | What Projektrack does until then | Where |
|---|---|---|---|
| 1 | Bosnia and Herzegovina: on which expenses is input tax refunded (hotel, meals, taxi, fuel)? | Hotel and meals are billed with the tax on the receipt, all others without. | `ProjectExpenses::refunded()` |
| 2 | May foreign value added tax on a receipt be left out when it is refunded in a refund procedure? | No: billed at the price paid. | `ProjectExpenses::refunded()` |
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
