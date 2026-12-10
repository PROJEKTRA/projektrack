# Open questions for the tax advisor

Projektrack decides the cautious way until these are answered. Each answer gets its date and changes the rule and its test.

| No. | Question | What Projektrack does until then | Where |
|---|---|---|---|
| 1 | Bosnia and Herzegovina: on which expenses is input tax refunded (hotel, meals, taxi, fuel)? | Hotel and meals are billed with the tax on the receipt, all others without. | `ProjectExpenses::refunded()` |
| 2 | May foreign value added tax on a receipt be left out when it is refunded in a refund procedure? | No: billed at the price paid. | `ProjectExpenses::refunded()` |
| 3 | Which exchange rate counts for a re-billed expense: of its day or of the invoice? | The rate of its day, printed on the line. | `Invoices::converted()` |
| 4 | How long must receipts be kept in Bosnia and Herzegovina, and is a scan enough? | Nothing is deleted after the first approval. | `Expenses::remove()` |
| 5 | Does re-billed travel follow the tax rate and place of the main service in every case? | Yes; the person can choose the reduced rate. | `Invoices::addExpenses()` |
| 6 | Down payment and final invoices: form and tax. | Not built. | BL-031 |
