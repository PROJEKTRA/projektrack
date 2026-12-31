# Release notes 0.29.0 „Kadifa“

Status: finished on 28.12.2026, published on 28.12.2026.

0.29 is about documents that look the way your customers want them, and about time counted as it really was. It is named after the marigold in front of Bosnian houses.

## What is new in 0.29

| Area      | Content                                                                                                                                                        |
| --------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Reports   | Your own Word templates for service reports, for a customer, a language or both. The program fills in rows and sums, so the DOCX file says the same as the PDF |
| Documents | Looks with a name: color, font, logo and texts for single customers, or for one draft of an invoice or a quote                                                 |
| Invoices  | A copied or corrected invoice keeps the amount of its time to the cent and shows it as hours and minutes                                                       |
| Absences  | Leave by the hour for vacation, personal reasons and time off for overtime, where you allow it. The balance shows days and hours                               |
| Team      | Departments with a lead, to look at the team calendar, the hours of a year and the list of users for one of them                                               |
| Holidays  | Six more states of the USA, and the holidays only some places in Bavaria, Saxony and Thuringia have                                                            |
| Customers | Telephone numbers of contacts are shown in the form of their country, and a tap calls them                                                                     |

## Before you update

- Make a backup first. Issued documents and approved time stay as they are.
- **Leave by the hour:** it is off. Switch it on in the settings of the absences. In some countries leave by law is taken by the day, and the program does not check it: approve hours only from days beyond it.
- **Balances of leave:** they stay as they are. When you change the working time of a person, the window now shows the vacation before and after.
- **Word templates:** a template with macros, comments, or pictures and parts from elsewhere is refused, and the page says why. Look at the sample before a report goes to a customer. The PDF keeps the look of the program.
- **Departments:** they are for looking only and give nobody a right.
- **Holidays in the USA:** the program counts the days on which the offices of the state close. Your company may agree on other days: enter those as company days off. In California the holiday of March 31 moves to 10 April from 2027. Look at absences over 31 March 2027 that were asked for before the update: they take one day too few.
- **Overtime in the USA:** the page of overtime names the states whose own rules the program does not know. Check there by hand.
- **Holidays of single places in Germany:** choose the region again if your company is in Augsburg, in a Catholic place of Bavaria, or in a place with Corpus Christi in Saxony or Thuringia.
- **Queue:** before the update let the queue run empty when you come from 0.20 to 0.28: rules for absences that wait there count the days in the old way.
- **Connected apps** can no longer add or remove a connection for rules or delete a prospect over the API: the page asks a person to confirm that, so an own token of a person is needed.
- **CSV for bookkeeping:** negative amounts such as -119.00 stand as numbers, without an apostrophe before them. If your import takes the apostrophe away, that is no longer needed.
- **Mailbox for supplier invoices:** reading takes at most 256 MB of memory for each company, and a file that cannot be read is no longer left on the server. `php artisan projektrack:files:orphans` finds files that were left there before.
- **Leads who decide on absences:** where you choose the leads of the projects for a person, only projects count into which an administrator or controller has put that person. When a lead added them, or when they were in the project before this update, everybody with the right decides. To let the leads decide, add both the person and the lead to the project once more.
- If you come from 0.16, also read the notes of 0.17 to 0.28 below: this update holds all of them.
