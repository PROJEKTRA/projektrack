# Quick start: administrator

Set up your company in one sitting. Installation and updates: `docs/admin/plain-hosting.md`. Your role requires two-factor sign-in: see the employee quick start. Some screens first ask for a code from your authenticator app. Each code works once; without your phone, use a recovery code.

<!-- help: admin/Users -->
## Users and roles

1. Open **Users** and choose **Invite**.
2. Enter **Name** and **Email**, choose one or more **Roles**. With **Add a project** the person is a member there from the start, with the role you choose; you see the projects whose members you manage. Then **Send invitation**. The mail names roles and projects.
3. The person gets a mail with a link to set a password. The link is valid for 7 days. If the person did not use it in time, choose **Send invitation again**. If the mail does not arrive, choose **Set password**: the account is active at once, and you give the person the password in person or by phone, never by mail. At the first sign-in the person must choose their own password.
4. Check the column **Two-factor**. It is required for **Administrator**, **Controller** and **Tax adviser**. If a person loses or replaces their phone, choose **Reset two-factor**: the person is signed out everywhere, told by mail, and sets up the second factor again at the next sign-in.
5. Use **Edit** later: name, email and roles. The old address is told of the change. You change your own data in Settings, and the last administrator keeps the role.
8. When someone leaves, choose **Deactivate** and confirm. The person can no longer sign in; open sessions, API tokens and shared links of the person end at once. The data stays, and the license no longer counts the person. **Reactivate** undoes it. You cannot deactivate yourself, the last administrator, or someone whose roles hold more than yours.

| Role | For |
|---|---|
| Administrator | Everything in the company |
| Controller | Customers, contracts, rates, month close, invoices |
| Project lead | Creating projects, customers (view) and their contacts |
| Employee | Booking own time |
| Service agent | Tasks of all projects, own time, customers (view) |
| Product owner | Planning tasks in all projects, own time |
| External | Booking own time |
| Tax adviser (read only) | An external tax adviser: invoices, their export and statements, the bank with its receipts and the cash book, and received e-invoices. Creates and changes nothing. Expense claims of staff are not included. The person counts as a full user |

Approval and service reports come with the project role, not with the role here.

Many people at once? Choose **Invite from a list**.

1. Prepare a CSV file or a spreadsheet (XLSX) with the headings **Name**, **Email** and **Roles** in the first row, at most 200 rows and 2 MB. Several roles in one cell are separated by a comma.
2. Choose the file and then **Check the file**. Every row shows **Will be invited**, **Already there** or **Wrong**, with the reason. Nothing is sent yet.
3. Choose the button with the number, for example **Invite 12 people**. Confirm with your code and choose the button again. The mails go out one after the other.

Rows that are wrong or already there are left out. Correct them and send the same file again: nobody gets a second mail. A role that holds more than yours makes its row wrong. If your plan has too few places, nobody is invited and the page says how many are missing. The file has no projects: add the people to the team in the project.

Need somebody for a project? Under **More** choose **Skills and languages** and note what a person can do and which languages they speak. The field **Name, address, skill or language** above the list then finds them by it. The person sees the entries in their profile, and they are part of the export of their data. Note only what the work needs.

Under **More** > **First and last day** you enter from when to when a person is in the company. Hours to work count only between these days, for example in the hours of a sprint: with Wednesday as the first day the week has three days. An empty day means it is not known. The account stays open after the last day; deactivate it as well. Only who manages people sees both days, and they are part of the export of the data of the person. The overtime is counted as before.

If a device is lost, **Remove passkeys** under **More** ends the sign-in with every passkey of the person. **Reset two-factor** does the same.

<!-- help: admin/Departments -->
## Departments

Under **Users** > **Departments** you group people, for example "Design" with six people and a lead. A person is in one department at most: choosing somebody of another one moves them.

You can then look at one department in **Users**, in the team calendar and in **Absences > Working hours (plan)**. There the people stand below each other with target, booked hours and overtime of the year; a click on a name opens the person.

A department gives nobody a right: what a person may see and do comes from the roles. The one exception is the lead, who may see the utilization of the team where the company shows it. For this reason nobody can make themselves the lead who may not see the utilization of others anyway. In the team calendar only departments with somebody you may see are offered; so everybody who sees a colleague there can find out their department, and its name should tell nothing confidential. When you delete a department, its people stay without one.

<!-- help: admin/Roles admin/Role -->
## Roles and rights

Open **Roles and rights**. Every role says what it is for, how many people have it and whether it asks for a second factor. **All roles side by side** shows the rights as a table.

1. Open a role. Every right has an explanation, and a mark beside it says why it is sensitive, such as **Money** or **Leaves the company**. Rights that open rates, costs and amounts come first.
2. Tick or untick rights. The bar at the bottom shows what you give and what you take. **Save changes** counts from the next click of everybody with this role.
3. Need something else? Choose **Copy**, enter a name and change the rights. You can delete an own role once nobody has it. The roles that came with the program stay.
4. **View as** shows the program the way this role sees it. The same button stands in **Users** beside every person; then the projects of that person count too. While you look, nothing can be changed. Pages about yourself, such as hours, absences and messages, stay your own. Approvals show what you may see anyway. **End preview** brings your rights back.

You can only give a right you hold yourself. An administrator can give any. The roles in projects are on the same page and count only in the project where somebody has them. The audit log keeps who changed what, and who looked as whom.

Programs use `/api/v1/roles` and `/api/v1/project-roles`, with a token of the scope `core:people`. Such a token is valid for 30 days at most.

<!-- help: admin/PersonData -->
## Data of a person, and a person who left

Open **Users** and choose **Data** beside the person. This takes the right "data protection requests" (`core.data_requests.manage`), your password and your code.

1. Somebody asks what you store about them? Choose **Download the file**. The ZIP holds one readable file for each area: account, time, absences, expenses, tasks and more. It also holds notes of absences and the bank account, so give it to that person only. Data of modules that are switched off is in it too.
2. Somebody has left and you want to keep only what the law asks for? Deactivate the person first. Then the page lists what is deleted, what stays without the name and what stays as issued.
3. Something is still open, such as time that is not approved or an expense that is not paid back? The page names it. Finish it first.
4. Type the name of the person and choose **Remove the name for good**. Lists then show "Former person" and a number. Hours still count in projects, reports and invoices.

This cannot be undone. Issued invoices, approved service reports and signatures stay as they are, with a name printed on them. The name can also stand in texts others wrote, and in backups until newer ones replace them. Names are kept for 10 years, to the end of the calendar year after the person left; change the number of years in **Settings**. Removing one earlier takes a reason, which stays in the audit log. So does a person with approved billable time that is in no approved service report; the page says how many entries that are. Ask your accountant how long your country wants the name on working time and expenses.

<!-- help: admin/ContactData -->
## Data of an outside person

A contact of a customer asks what you store about them, or wants to be removed? Search by e-mail address; it does not matter whether the contact has an account of the customer portal. Open **Users** and choose **Data of an outside person**. This takes the right for data requests (`core.data_requests.manage`) and a confirmation of who you are.

1. Enter the **E-mail address of the person** and choose **Search**. The page shows what is stored under this address, by area.
2. Choose **Download the file** for a ZIP with one readable file for each area. Give it to that person only.
3. Choose **Remove for good** and confirm. This asks for your code every time.

- What goes: the contact at customers, and the address on links, status reports and quotes that led to nothing. A quote led to nothing when no version was accepted and all were declined or ended more than 90 days ago. Open links for the address end. In automation, the address and the full name go from the log of rules, from questions for an approval and from what is kept to try rules on; a rule that still waits with the name stops.
- What stays as proof: to whom invoices, reminders and open or accepted quotes went, with their links, who was asked for an approval, and what was signed.
- From the customer portal also go the account, the messages, answers and files of the person, and the address on mails. The requests stay under their number, with "Former contact" and the booked time. Replies of your team and notes stay. In time that was already handed in the subject can still stand in the text, and so on service reports and invoices; files somebody copied to the task stay as well. In the file for the person, uploaded files are listed by name only.
- If you remove the name of a contact with an account under **Users** instead, the page of the person says the same, and that the contact at the customer stays. Remove that one here.
- Before you remove, the page warns you when a customer would be left without anybody who gets the invoices, when a private person is a customer themselves, and when somebody of your company uses the address. The account of a person of your company is not touched. For the portal it lists requests that are still open and replies in which the name stands: read those and remove the text if needed.

Removing cannot be undone. The name can still stand on documents, in texts and in backups. If the person uses several addresses, search for each. The address appears neither in the address of a page nor in the audit log; the log keeps who did it, when, how many entries there were in each area, and the numbers of the customers.

Programs use `POST /api/v1/outside-people/data` and `POST /api/v1/outside-people/remove`, with a token of the scope `core:privacy`.

<!-- help: admin/Settings -->
## Settings

1. Open **Settings** in the main menu. Each group has its own **Save**.
2. Under **General** set **Organization language**, **Regional format** and **Time zone**.
3. Under **Time tracking** set **Description required from (minutes)** (0 turns it off) and **Warn from (minutes per day)**. Under **Projects** set **Round up to (minutes)** and **Minimum booking (minutes)**: they count where neither the contract nor the customer says otherwise.
4. Under **Customers** set **Payment term of new customers (days)**. It is filled in when a customer is created; existing customers keep theirs.
5. Under **Customers** you also turn on **Check VAT numbers at the public register**. It is off at first, and then no register is ever contacted. When it is on and somebody chooses **Check now** at a customer, the VAT ID of the customer goes to the register of the European Commission (VIES), together with your own if it is one of an EU country. If your own VAT ID is German, the German Federal Central Tax Office is asked instead, and the name and address of the customer go there too. Nothing is sent without that click.
6. Do you work alone? Under **General** turn on **I approve my own time and expenses**. What you hand in is approved at once and can be invoiced, and the audit log notes that nobody else looked at it. When another person who could approve joins the company, the setting turns itself off and you are told; what was approved stays approved.

<!-- help: admin/Settings -->
## Confirming who you are

Protected pages ask for a code of your authenticator app or a recovery code (without two-factor sign-in: your password).

- Signing in with a code, a recovery code or a passkey counts as a confirmation. Signing in with the password alone, or with an account of another provider that asks for no code here, does not.
- One confirmation opens all protected pages for 15 minutes. Each protected action starts the time again, but never more than 60 minutes after the confirmation; then you are asked again.
- To change the period, open **Settings**, under **General** set **Stay confirmed (minutes)** (5 to 60) and **Save**. A longer period asks you to confirm first.
- Sensitive actions ask every time, however recently you signed in or confirmed: cancelling, crediting and correcting an invoice and changing its fiscal receipt number after issue; every change of users, their roles and their two-factor sign-in; removing the data of an outside person; new API tokens; connections, sign-in providers, apps, webhooks, the chat address, the settings, models and uses of AI, the mailbox for e-invoices and automation connections; a new secret in the settings; your account for paying back expenses; erasing a prospect; the data reset pages. One confirmation serves one such action. If the question opens over your form, confirm and press the button again.
- Issuing invoices and inviting people ask once: after the first one you can go on for 5 minutes with the same action without another code. An invitation always asks when it gives projects or a role with weight: one that needs two-factor sign-in, or that touches money, security or something final. So does an invitation from a list or one sent again.
- Right after signing in, a few things still ask once: **Security** in your own settings, opening the data of a person, approving a service report, and deciding on an invoice or quote as the second person.
- Every confirmation and every period it opens is in the audit log.

<!-- help: admin/Settings -->
## Invoice settings

1. Under **Invoices** enter **Legal name on invoices**, **Street and number**, **Postal code** and **City**.
2. Enter **Tax number** or **VAT ID** and choose the **VAT status**.
3. Enter **Bank**, **IBAN** and **BIC**.
4. For e-invoices fill in **Contact person (e-invoices)**, **Phone (e-invoices)** and **Email (e-invoices)**.
5. Have an accountant check the legal notices. Only then turn on **Legal notices confirmed by an accountant**. Without it no invoice with a notice, for example reverse charge, can be issued.
6. Choose **Save**. Invoice numbers are given without gaps per year. Prefix, first number and format can be set here.

<!-- help: admin/Languages admin/Strings admin/Brand -->
## Languages and brand

1. Open **Languages**. Under actions choose **Activate** or **Deactivate**.
2. Choose **Edit texts** for your own wording. Keep the placeholders in braces.
3. Need another language? Choose **Copy a language**, then **Export**, translate and **Import**.
4. Open **Brand**. Set **Product name**, **E-mail sender name**, **Logo**, **Icon of the browser tab** and **Primary color**, then **Save**. The icon is a square image of its own, so a wide logo does not spoil it; without one the tab shows the logo.

Under **Own addresses** enter your **Legal notice**, **Privacy** and **Terms**, only with https. They stand at the foot of the sign-in and of every page a customer opens by a link, and in the menu of each person. **Help** takes an address with https or an e-mail address and stands in the help of the program. What you leave empty is not shown.

With a license of the Enterprise edition, or one with the add-on for it, **Show the line of the maker** can be switched off. When the license ends, the line is back. **About** always shows the licenses of the program and its parts, in every edition.

Français, Español, العربية and فارسی are marked **Preview**: translated by machine and not yet checked. Activate one and people can choose it in their profile. It cannot be the organization language, and documents to customers never use it. Texts you change under **Edit texts** are used at once. Exports for the accountant, the bank file and what rules send use the organization language then. For a version of your own for people, copy the preview as a regional language, for example `fr-FR`; for the organization and its documents such a copy counts as a preview too.

Dates in another calendar or numbers in other digits are the choice of each person: **Settings** > **Profile** > **Regional format**. The organization can choose digits only.

Legal notes of invoices: under the texts of a language search for `legal_notice` and change the sentence. Each tax case has its own sentence, and it needs the right to override legal notices. New invoices use it; issued ones keep their text. Have your accountant confirm every change.

The sidebar is dark. If your logo is dark too, tick **Light background behind the logo**. **The logo on the sidebar** shows at once how it looks, also with a file you have just chosen. Documents do not change.

<!-- help: ServiceReports::Templates -->
## Word templates for service reports

A customer wants the service report in its own form? Open **Service reports** and choose **Word templates**. You need the right to change the settings of the company.

1. Under **Start from a template that works** choose the language and **Download the template**.
2. Change it in your word processor: logo, fonts, text, header and footer. Insert pictures as PNG or JPEG; drawings in the SVG format are not taken. Leave the placeholders, for example `${number}`, as they are. The list at the end of the page says what each one stands for and which are needed.
3. `${rows}`, `${sums}` and `${signature}` each need a line of their own. The program puts its tables there, so every file says the same.
4. Under **Upload a template** choose the file, then the customer and the language, or all. Choose **Save template**.
5. Choose **Sample** and look at the file with invented data before the next report goes out.

A report takes the nearest template: that of its customer in its language, then that of the customer, of the language, and last the one for all. The new one replaces the old one for the same choice. Approved reports keep their files, also when you change or remove the template.

Office programs sometimes leave parts in a file that nothing in the document refers to, for example from an older version. The page says how many there are. No report gives them out, also not from a template you uploaded earlier.

A template is only for the DOCX file. The PDF keeps the look of the program, and it is the PDF that goes out by e-mail. A report on a person never takes a template.

Refused are files with macros, comments or tracked changes, with hidden text (also in footnotes, or hidden by a style), with text in a header or footer that is switched off, with pictures or fields taken from elsewhere, and files over 5 MB. The message says what to change.

<!-- help: admin/License Licensing::Orders Licensing::Order -->
## License

1. Open **License**. Without a license the installation runs as **Community**, without a limit of users or time.
2. To install one, send the **Instance ID** to the licensor.
3. Choose the **License file** or paste the **License text**, then **Install license**. It is checked without an internet connection.
4. To try Business first, choose **Start the 30 days**. This works once per installation; afterwards the Business functions are read-only and your data stays.
5. For more users choose **Add users**: send the text to the licensor, then install the new license file.

**License sale** (only on the installation of the licensor): **New order** drafts the invoice. On the order, **Add users** and **Renew now** draft the next one; the license changes once it is paid.

<!-- help: admin/Doctor -->
## System check

1. Open **System check** and choose **Check now**.
2. Reload the page after a minute. Solve **Critical** first, then **Warning**. Each problem says what to do.

**License** and **System check** are shown only to administrators of the company that operates the installation.

<!-- help: admin/Updates -->
## Updates

Shown only to administrators of the company that operates the installation.

1. Open **Updates**. The page shows the version that runs, newer versions and security notices, if somebody switched looking for them on.
2. Get the ZIP of the new version with `SHA256SUMS` and `SHA256SUMS.sig`. Put the three files into the folder `storage/releases` with the file manager of your host. Do not rename them.
3. Choose **Check**. The result appears after a minute: whether the maker signed the release, what is missing on the server, how long the update takes and what it changes.
4. Is there no key for backups yet, choose **Make the key for backups** and save the file away from the server. You see it only once.
5. Choose **Update now** and enter your password. Leave the page open. The pages close for everybody for some minutes, then the new version runs.
6. Is all well, choose **All is well: delete the way back**. After 24 hours that happens by itself.

If something fails, the version from before runs again by itself, with the data from before, and you get an e-mail.

**By hand**, for example with PostgreSQL:

1. Make a backup and copy it off the server: `php artisan projektrack:backup`
2. Close the pages: `php artisan down`
3. Unpack the ZIP into a new folder. Copy `.env` and `storage/app` from the old one.
4. In the new folder: `php artisan projektrack:install`
5. Let the domain and the scheduler point to the new folder.

If step 4 fails, restore the database from the backup and run `php artisan up` in the old folder.

<!-- help: Absences::Manage Absences::Approvals Absences::WorkingTime Absences::Overtime Absences::UsualTimes -->
## Absences

1. Switch **Absences** on in **Admin > Modules**. In the guided setup, or with **Holidays and usual week** in **Absences > Vacation and holidays**, choose the public holidays of the company and the hours of a usual week. Enter the vacation days per year in **Admin > Settings**.
2. In **Absences > Vacation and holidays** enter the days of a person, the days from last year and other holidays where they differ.
3. The usual week is the target of everybody without a working time of their own. Both count from a day: hours handed in before it, and locked months, keep their target. Absences after it are counted anew, and who is concerned gets a notice.
4. Add days the government declares off under **Company days off**. In the Federation of Bosnia and Herzegovina the day after New Year or Labour Day is added by itself when one of their two days is a Sunday; no other holiday is moved.

Choose the region of the public holidays in **Holidays and usual week**: the Federation of Bosnia and Herzegovina, Republika Srpska, one of the 16 German states (with a choice of its own for Augsburg, the Catholic places of Bavaria, and the places with Corpus Christi in Saxony and Thuringia; the municipality knows what it belongs to), the United States (federal, California, Florida, Illinois, Massachusetts, New Jersey, New York, Pennsylvania, Texas or Washington) or **No public holidays**. Time on the public holidays of the region also gets the holiday surcharge, where one is agreed: look at your rates when you change from the federal days to a state. For one person who works elsewhere, choose their own under **Public holidays** in **Absences > Vacation and holidays** > **Edit**; **As the company** keeps the choice of the company. The tables hold the days the law names. In Republika Srpska the day after New Year or Labour Day is added when the second of the two days is a Sunday. Other days of the churches, and holidays of other towns, are not in the tables: enter them under **Company days off**. They count for absences but give no holiday surcharge.

Who may approve holds the permission `absences.approve` in a role of the company, by default administrators and controllers. Leading a project is not enough. They open **Absences** > **To approve**, select requests and click **Approve**, or enter a reason and click **Reject**. Somebody else decides on their own absences. An absence that has begun is cancelled in **Team**: click the day of the person and enter a reason.

To let one person decide for another, choose **Who approves** in **Absences > Vacation and holidays** > **Edit**. That person needs no further right. While they are away, the deputy of their absence decides too. With **Confirm approvals of chosen persons** in the settings, somebody with the right for the whole company has the last word.

Under **Who approves** you can also choose **The leads of the projects**: then whoever leads a project of the person decides, and one of them is enough. Who has no project, or leads all of them alone, asks everybody with the right. A lead decides only on people whom somebody with the right to choose members in the whole company has put into the project, by default administrators and controllers. No lead gets a say about a person by adding them: when a lead adds somebody, or makes somebody else a lead, it does not count here, and everybody with the right decides. The same holds for everybody who was in a project before version 0.29, people and leads. To change that, an administrator adds both the person and the lead to the project once more, each with the same role; nothing else changes for them. For somebody who may create projects or choose their members this choice does not count either: everybody with the right decides.

With **Deputies approve time and expenses** in the settings of the module, the deputy named in an approved absence can also approve the time and expenses the absent person may approve, from the first to the last day of the absence. The deputy never decides on own time or expenses and gets no other right: no paying back and no access to projects. If the role of the absent person requires two-factor authentication, the deputy needs it too. The log says who decided and for whom. A half day off lends the right for the whole day. Somebody who is back early, or whoever decides on their absences, ends it with **End deputy**: the absence stays as it is. The setting is off until you switch it on. With Advanced automation the setting also covers approvals that rules ask for; when the deputy may not answer because the request or the rule is their own, the owner of the rule is told.

**Carry over** in **Absences > Vacation and holidays** turns the days left of the last year into **From last year** for everybody. Days in requests that nobody has decided on yet are listed first and are not carried. If such a request is rejected or cancelled later, the page offers the rest for each person; nothing changes until you choose it. If somebody takes days of the old year after the carry-over, the page says that fewer are left and corrects the number for that person, so no day counts twice. Before you confirm, the window shows how many days go over and names: whose number entered by hand is replaced, who came during the last year without a number of their own (the whole vacation of the company counts for them), and who took more than there was (nothing is taken off the new year). Nothing is carried for people added in the new year: enter what they bring along. You can carry over from December on. Whether days left end is a question of law and contract, and a contract cannot go below the law: ask before you let them lapse. Days carried over can also end during the year; Projektrack does not end them and warns nobody.

With **Leave by the hour** in the settings of the module, vacation, personal reasons and time off for overtime can also be taken from one time to another on one day. The hours count as the part of the day the person works: with a day of 8 hours, 2 hours are a quarter of a day; with a day of 6 hours, 6 hours are a whole one. The person needs a working time, their own or the usual week. Hours have no deputy, and in the team calendar the person counts as there. Hours past midnight need one request for each day. The person counts as there also when the hours fill the day. In some countries, for example Germany and Bosnia and Herzegovina, leave by law is taken by the day. Projektrack does not know which days these are and does not check it: approve vacation by the hour only for people who have more days than the law gives, and only from those. When you set another working time, the window shows what is left before and after; days stay days, so when the person works on more or fewer days of the week, enter the new vacation of the year by hand. Count each part of the year for itself: what was earned before stays. Absences by the hour are counted anew as the part of the new day, and the person is told.

Give the permission `absences.view_reasons` only to people who may know about sick leave. When nobody else may approve the absences of a person, they are approved at once, and the audit log says so. Who manages vacation sees how much everybody has left, so together with the team calendar they can tell vacation from other absences.

Under **Absences > Working hours (plan)** choose a person and **Set working time**: the hours of each day of the week from a day on. From then on the page shows target, booked hours and overtime up to yesterday. Public holidays and company days have no target; approved absences count as worked, **Time off for overtime** uses the overtime up. **Change overtime** adds hours brought along or takes away hours paid out. Somebody else sets your own working time. When somebody has left, the balance ends on their last day, the day you deactivated the person. Days off for overtime after that day still use the overtime up, and hours you pay out later still count. If the last working day was another one, correct it with **Change overtime**; the person stays in the list. If you activate somebody again, the time between counts no hours to work.

Companies in the United States also have **Absences > Overtime for payroll**: booked hours by work week, regular, at one and a half and at double the rate. Set a status for each person first, and for an employee with overtime the rules that count: the federal ones (over 40 hours a week) or those of Alaska, California or Colorado. The federal rule also counts in most other states; the window names them. Connecticut, Kentucky, Nevada, Oregon, Puerto Rico and Rhode Island have rules of their own that Projektrack does not support: work these hours out with your payroll provider. Single trades can have other limits, and your payroll provider has the last word.

## Quotes

1. Switch **Quotes** on in **Admin > Modules**. The data of your company comes from the settings of the invoices.
2. In **Admin > Settings** set how many days a new quote is valid and its closing text, for example the terms of payment.
3. If a second person has to approve large quotes, set the amount under **Quotes need a second person from this amount on**, and the same for invoices in their settings. It is off until you enter an amount. At least two people need the right **Approve quotes of others** or **Approve invoices of others**; administrators and controllers have it. Changing the amount later or taking it away asks who you are and is written into the audit log. Each document is measured alone: several small ones for one job are not added up, but the credit notes on one invoice are. The amount is in the currency of the company, which cannot be changed after the first quote, invoice or exchange rate. It does not see large discounts: only what is left after them counts. The approval says that a second person looked at the document; it is not a legal or tax check.

Costs, margin and the costing (XLSX) are only for people with the permission `rates.view_cost`. By default administrators, controllers and project leads see all quotes.

<!-- help: Expenses::Rates -->
## Expenses

1. Switch **Expenses** on in **Admin > Modules**.
2. Open **Expenses** > **Rates** and add what a kilometer and a day away are worth. Without a rate nobody can enter them. For a new amount end the old rate and add a new one; expenses keep the rate of their day. A rate entered by mistake can be deleted while no expense uses it.

Projektrack does not know the rates of the law. Ask your tax advisor which per diems and mileage are free of tax.

Approved expenses the customer pays for go on an invoice: open a draft and click **Add expenses**. The invoice adds its own tax. The tax on the receipt is left out only where your company gets it back: when you are registered for value added tax, when the receipt is in the currency of your country and, in Bosnia and Herzegovina, not for hotels and meals. Everything else is billed at the price paid. Ask your tax advisor about pass-through items, which Projektrack does not bill without tax.

Only a person with the approval permission in the company decides on the expenses of a project lead; two leads of a project cannot approve each other.

An expense that is already on an issued invoice is taken off by cancelling or correcting the invoice, not by a credit note: a credit note leaves the expense billed.

<!-- help: Dunning::Levels -->
## Dunning

Needs the Business edition.

1. Switch **Dunning** on in **Admin > Modules**.
2. Open **Reminders** > **Levels of reminders**. The proposed levels count once you save them. For each level set the days after the due date, the days to pay, the fee and the default interest a year. Texts you leave empty are those of Projektrack.

Ask your lawyer or tax advisor which fees and interest you may charge. Projektrack does not check them. The interest runs from the day after the due date on the amount that is open on the day of the reminder, with 365 days a year. Fee and interest are only asked for in the letter; the invoice itself does not change.

<!-- help: Workflow::Workflows Workflow::Workflow Work::Types Work::Fields -->
## Tasks and workflows

Switch **Tasks** and **Workflows** on in **Admin** > **Modules**.

1. Open **Workflows**. The shipped ones cannot be deleted; **New workflow** makes your own from a template.
2. Change statuses and steps and choose **Publish**. Where you remove a status with tasks in it, choose the status that takes them over. Tasks always follow the published version.
   - **Who**: everyone, the assignee, the reporter, people with a chosen role in the project, or only the project lead. The project lead may take every step.
   - **Not the person who took the step before**: a check by a second person. It also holds for the project lead and for rules. Before the first step, the person who made the task counts. For a step of a rule, its owner and who pressed its button count as well. A task that gets another type starts anew when its status would need this check. Who may change workflows or the types of tasks can also change the check; the audit log keeps it. Where tasks would get around the check, a project lead cannot choose another workflow.
   - **Needs first**: what the task must have, for example a description, booked time or an own field. A field that is not asked for in the task does not hold up the step.
   - **Needs first: An approval** (with Advanced automation): nobody can take the step by hand, not on the board, not with several tasks at once and not by a program. The task page offers **Ask for approval** instead. Who approves is said by one rule under **Automation**, from the template **Ask for approval of a change**; without such a rule, or with two that fit, nobody is asked and the page says so. Only who may change workflows can set up this rule. After the last yes the task takes the step in the name of who gave it. Nobody approves the step they asked for, and everybody counts once. A no is final for this request: ask again after it. If nobody answers in time, only an approval that the rule asks for under **Otherwise** can still open the step. A task that gets a type with another workflow starts anew when its status is behind an approval there. If Advanced automation is switched off later, the step stays closed and the workflow says so: switch it on again or take the requirement away.
   - **Tell about it**: who gets a notice of the step. Everyone gets one, and only those who may see the task. The person who takes the step gets none.

   Under **Versions** you open an earlier version. **Restore** puts it into the form as a proposal; only when you choose **Publish** does it become a new version. Earlier versions stay.

   In the **Diagram** you move a status with the mouse, a finger or the arrow keys. Drag from the circle at the edge of one status to another one to add a transition; you give its name in the list. The arrangement is kept when you publish.
3. Open **Tasks** > **Types of tasks** and choose the workflow of each type. With another workflow, all tasks of the type move onto it: to the status of the same name, else to the first one of the same group.

A project can use other types and workflows, and has its own short name in the task numbers: **Tasks** > project > **Settings**.

Under **Tasks** > **Own fields** you add what your company wants to know of a task: a text, a number, a date, a person, or a choice from a list. Choose the types and projects it is asked for; choose none for all. A required field has to be filled in for every new task. The kind of a field stays; a choice you remove is no longer offered but stays in the tasks that have it.

Deleted tasks and comments are removed for good after 90 days. A task with booked time keeps its number and title, so the time still says what it was for.

<!-- help: ServiceDesk::Settings ServiceDesk::Kinds ServiceDesk::Targets -->
## Service desk and customer portal

With the **Service desk** module, contacts of your customers send requests in a portal of their own. Each request becomes a task, and your team answers it there. Accounts of customers cost nothing: they do not count as people of your license.

**First steps of the service desk** stands above the queues until every step is done or skipped: a project for the requests, kinds of requests, a mailbox, service times and the first contact. Each step leads to its page. Choose **Skip this step** for one you do not need, for example the mailbox when customers only write in the portal; **Open again** brings it back. Afterwards the steps stand under **Service desk** > **Portal settings**.

To look around first, choose **Add a sample**: an invented customer with three kinds of requests and four requests, marked **Sample**. Nobody gets a mail or a notice, no service time runs, and its kinds are not offered in the portal. **Remove the sample** takes it away; what you use or changed of it stays as your own, and the program names it. The sample needs the rights to set up the portal, to manage kinds of requests and to change customers.

1. Open the page of a customer under **Customers**. In **Customer portal** choose **Set project**: new requests of this customer become tasks there, in the work package you choose. The package decides which contract the time belongs to. Everybody who sees the project reads the titles of its tasks, so a project of its own for requests is best. Without a project, requests wait under **Service desk** > **To be placed** until somebody chooses one.
2. Next to a contact choose **Invite**. The person gets a mail with a link to set a password; it works for 7 days. **Send again** makes a new link and ends the old one. An address of your own staff cannot be used.
3. A contact sees only the own requests. Tick **Sees all requests of the customer** for somebody who needs an overview.
4. **Service desk** > **Kinds of requests**: for each kind, write its name and up to 20 questions in the languages of your customers. A question can fill an own field of the task. **As the customer sees it** shows the form before you save. Without kinds, the portal offers a general request.
5. **Service desk** > **Portal settings**: the text that greets customers, whether they read only the team or also the name of who answers, whether they need a second step to sign in, and what they read for each status of your tasks. Under **Days in which customers can open a closed request again** you set how long **Not solved** is offered; 14 days unless you change it, 0 for never. **Limits** keep one person or one broken machine from stopping the service desk for all: requests and messages of one account in an hour, new requests of one sender by mail in a day, and mails of all customers in a day. In the portal the text stays in the form and the page says when it goes on; mails above a limit wait under **Unknown senders**. Files of customers have half of your storage, so your own files always find room. You get a notice once a day when a limit is reached, and when 80 % of that half is used.
6. **Service desk** > **Add queue**: a queue for everybody, for example the urgent requests of one customer, with its own order. **New**, **Mine**, **Waiting for the customer** and **To be placed** are always there. Each person finds in a queue only requests of projects they see.
7. **Service desk** > **Service times**: within what time you answer and solve. First add **Hours of service**: the week, the time zone, the public holidays of a region, and own days, for example until noon on 24 December. Without the absence calendar, enter public holidays as own days; do the same with holidays the calendar does not know, such as religious ones. Then **Add targets**: minutes to the first reply and to the solution for each priority, for all customers, for one customer or for one contract. The contract counts before the customer, and the customer before all; a contract counts while it runs on the day the request arrives. A target of 60 minutes with service until 16:00 means: what arrives on Friday at 15:30 is due on Monday at 08:30. Open requests keep the targets they arrived with. Two things change them: another priority, while they are not missed, and a work package of another contract. The minutes used so far still count. A time that is never reached within your hours of service is refused. Without targets nothing is shown as late. Under **Portal settings** you mark statuses in which **The service time stands still**, for example while a part is on order; while a request waits for the customer it always does. The mark counts from now on, also for requests that are in the status already. When you change hours of service, open requests are counted by the new ones from that moment on. This needs the right **Manage response times**. Customers never see targets.
8. **Automation** > **New rule**: hand requests up before somebody notices too late. A rule can start when **A target of a request is close**, when **A target of a request was missed** and when **Nobody has taken a request for a time**; you set that time beside the targets under **Nobody has it after**, it is for your team only and no promise to the customer. The step **Hand the request to a queue or a person** gives it on, at once or after more minutes of service while it is still open. In a queue nobody has it, until somebody there takes it. Example: a queue "Second level" with the mark **Holds only what a rule hands to it** and a **Head of the queue**; the rule "missed" sets the priority to the highest, tells the head, and after 60 minutes hands the request to that queue. Time that stands still does not count for this either. The history of the request says which rule did it. A request without a project starts no rule; who leads the project of the customer is told of its targets.
9. Requests can also be given out by a rule, so that none lies there until somebody looks. Under **Service desk** > **Change queue** tick the **People of the queue** and choose its head. Then add a rule: it starts when **A request of a customer has arrived in its project**, and its step **Give the request out in a queue** gives it to somebody **in turn**, or to the **least busy**: who has the fewest open requests. You can name a second and a third way for when nobody fits. Whoever is away, has left the project or may not work on requests is passed over and keeps the place in the turn; nobody reads why. When nobody can take it, it stays in the queue and the head is told. What somebody has already stays with them. In the same step you can ask for the right person first: **the person in charge of the customer** (choose them with **Edit** on the page of the customer, also from outside the queue), somebody **with the skills the kind of request needs** (tick them under **Kinds of requests**; they come from the profiles of the people of your queues), or **who speaks the language of the contact**. Once the order has asked for skills, nobody without them gets the request: it stays in the queue, and the head reads what is missing. When a person in charge leaves, **Customers** names the customers nobody is in charge of. Customers read the name of their person only when you turn on **Show customers who is in charge of them** in the **Portal settings**.
10. Somebody goes on vacation? Turn on **Deputies take over requests** in the **Portal settings**. It works with an approved absence of whole days that names a deputy (module **Absences**). On the first day the deputy gets one message, and the requests whose target ends before the return; the others stay. What is given to the person meanwhile, and requests a customer writes about, go to the deputy, and the history says for whom. Back again, the person takes them back in one click on the page of the service desk, or leaves them there; nothing moves by itself. When the deputy may not open a request, it stays and the head of its queue is told. When the deputy is away too, it goes back to the queue. A head of a queue has a deputy in the same way. Everybody reads only until when somebody is away, never why.
11. Customers do not answer? Under **Automation** > **New rule** start from **Remind customers who do not answer**. The rule begins when **A request waits for an answer of the customer**. It waits as many days of service as you set, then writes to the contact in their language. The days are those of your service times: holidays and closed days do not count, and nothing leaves outside the hours of service. When the customer answers, the rule ends. When somebody of your team writes, the days begin anew. **Closing is a second step and off at the start:** first turn on **Rules may close requests of customers who do not answer** in the **Portal settings**, then **Remind and close quiet requests** is offered as well. A rule closes only a request that was reminded before, and the notice says how it is opened again: whoever answers within the days you set for that opens the same request, later it becomes a new one that names the old one. Requests of the highest priority stay open unless the rule names them. Such a rule needs the right to answer customers. **What is the difference?** This reminder asks for an answer to a request; the reminder of an invoice asks for a payment and has a page of its own.
12. How satisfied are your customers? In the **Portal settings** turn on **Ask customers how satisfied they are**, for all or only for some kinds of requests. 24 hours after a request was closed, its contact gets one question in their language, by e-mail and in the portal: one of five steps, and a comment if they like. Opening the link counts nothing, only the button does, so a virus scanner gives no rating. The answer can be changed for 14 days with the same link. When the request is opened again before the 24 hours are over, nobody is asked, and neither is anybody about a request a rule closed because no answer came. Each person is asked at most once in 30 days, and **Do not ask me again** ends the questions for that address; other mails go on. The page of the request shows the answer, or why nobody was asked, and who has the request gets a notice. Behind the link stand only number and title, and in the portal each person sees only the own rating. **What is the difference?** A rating says how the customer feels about a request; **Targets met** says whether you kept to the time you promised. It is about the request, not about a person of your team.
13. AI can sort requests by kind, queue and priority. First allow the use **Sort requests** under **Administration** > **AI**; it is off until you do. From then on your team can ask for a proposal on the page of a request. To have it for every new request, add a rule: it starts when **A request of a customer has arrived in its project**, and its step is **Let AI sort the request**. Start with **Only propose**: a person takes it with one click. The page of the rule says how many of the last 100 answers were taken or left without a change; when that is good enough, choose **Set it by itself**. The step is there only for who may let AI work by itself (administrators at first). By itself AI never replaces a kind or a queue that somebody chose, and it chooses only from your lists: an answer with anything else is thrown away. If AI is off, over its limit or does not answer, the request arrives all the same, the next step of the rule is taken, and the log says why nothing was sorted. Requests without a project start no rule.

People of a customer find **Help** in the portal: how to write, follow a request and stop mails. They reach only the portal. They never see notes, comments, estimates, prices, files of the task or other customers. To check it, open **Administration** > **Users** and look at the program as that person.

Whoever sent an invitation is told when it is accepted. On their first page, contacts are offered a second step to sign in; they can say **Not now**.

**Close account** signs the person out at once and stops all mails. The requests stay with the customer; choose who gets the answers from now on. Requests only the requester may see are not handed over; the program says how many. If you remove a contact or deactivate the account under **Users**, access and mails end as well. An account deactivated under **Users** can only be invited again by somebody who may manage people, also with a new address. An account closed with **Close account** can be opened again by everybody who may invite. Whoever has used the portal cannot be deleted under **Users**, only deactivated.

Before you reply, the page of a request says so when nobody at the customer would read it: no account and no e-mail reaches anyone.

A project that holds requests of a customer cannot change to another customer: their time would be billed to the wrong one. Close it and open a new project. If the project of a customer is closed or belonged to another customer already, new requests wait under **Service desk** until you choose a project. The task of a request only the requester may see is called "Request" with its number, because everybody in the project reads the title. When you archive a customer, all its accounts close; the program asks before. A contact that gets another address keeps signing in with the old one until you invite the new one. Requests only the requester may see stay with the old account; the program says how many.

A text that must not stand in a message, such as a password, is removed on the page of the request with **Remove text**. Both sides then read when it was removed. This needs the right **Set up the portal and the queues**.

**When the license ends**, staff and customers can still read all requests. Nothing new can be sent: **Reply** and **New request** are gone, and customers read that they should contact you directly, with the help address from **Brand**. Nothing goes to customers by mail. You can still take back: **Close account**, untick **Sees all requests of the customer**, and **Remove text** work. Mails stay in the mailbox and become requests with the time they arrived once a license is there again. Targets that ended meanwhile show as missed; nobody gets notices about old ones. **When you switch the module off**, the program first says how many open requests and accounts of the portal it concerns. Customers then cannot get in; tasks and their time stay. After switching on again everything is as before.

### Requests from programs, and news for other systems

**What it is for:** Your monitoring notices a fault before the customer does. It reports it itself, and the request goes the same way as every other one: into the project of the customer, with its time for the reply. The other way round, another system can learn at once that a request has changed.

- **A program reports a fault:** make an API token under your account with the access **Answer requests of customers and set up the service desk**. The program sends the customer, the kind, the subject and the text. The request shows that it came **by a program (API)**, and no contact gets a mail unless the program names one and asks for a receipt. Contacts who see all requests of the customer read it in the portal. If the kind asks for something, the program has to answer it too. If the program sends the same report again with the same key, there is still only one request. The token can do what its person can do, no more.
- **Another system is told:** add a webhook (see "Sign-in, apps and webhooks") with the events **Request of a customer: created**, **public answer**, **solved** or **target missed**. The public answer carries its text, because the customer has it already. Choose only an address you trust with it. If you remove the text later, it also goes from the calls the program keeps, but not from the other system.
- **Stays inside:** internal notes and requests only the requester may see. No webhook tells of them, not even their number.

**What is the difference?** The **public answer** goes to the customer; an **internal note** is a comment of the task for your team. Programs use a different address for each, so nothing goes out by a wrong setting. How to do it: `docs/api/developer-guide.md`.

<!-- help: ServiceDesk::Mailboxes -->
## Requests by mail

Customers can also write to an address of yours, for example a mailbox only for support. This needs the right **Manage mailboxes for requests**, and the page asks for your password.

1. Open **Service desk** > **Mailboxes** and choose **Add mailbox**. Enter the address customers write to, the mail server (IMAP), user name and password. Some providers need a password for apps.
2. **Test** only tries the connection. **Test and save** saves the mailbox when the connection works. The password is stored encrypted and never shown again.
3. Under **Also mails since** you can choose a day. If it stays empty, only mails from now on are read.
4. Choose **Send a test mail**. When it comes back, the page says that sending and receiving work.

Up to 5 mailboxes are read every 5 minutes. Nothing in the mailbox is changed. A mailbox that is read for e-invoices cannot be used here. If a mailbox cannot be read for 30 minutes, everybody with this right gets a notice, and another one when it works again. The page says which server refuses and why.

The mail of a contact becomes a request of its customer. The sender gets a receipt, at most 5 in an hour. A mail over 15 MB is not taken in: the page shows sender and subject, and you read it in the mailbox. Programs, files with a double ending and other files that are not allowed stay in the mailbox; the request names them with the reason. The same happens to a picture of more than 25 megapixels (20 for PNG and WebP), or when the pictures of one mail have more than 75 together.

If a mail to a customer cannot be delivered, the notice about it goes to the address your mails leave from. To see it on the request, add this address here as a mailbox, or forward it to one.

<!-- help: AutomationPro::Connections -->
## Connect other systems

With the module Advanced automation, open **Connections**.

- **Outgoing**: enter an https address. Rules can send to it. The secret appears once; the receiver checks with it the header `X-Signature`: `t=<time>,v1=<HMAC-SHA256 of "<time>.<body>">`.
- **Incoming**: you get an address once. Another system sends JSON to it with `title`, `text`, `from` and `link`, and a rule with the trigger "Another system calls" takes over. With **Calls must be signed** you also get a key once: every call then needs the header `X-Signature`, made as for outgoing calls, at most 5 minutes old, and each counts once.

Without a signature, whoever has the address can start the rule. Does the rule write to the address in `from`? Then ask for the signature, or set the list of allowed domains for sharing: otherwise the caller chooses who gets a mail from you. If it leaks, delete the connection and make a new one.

The address of an outgoing connection is kept encrypted; the page shows only its host. The receiver may answer with up to 1 MB. A longer answer ends the call, and the step counts as failed.

Who may let rules send to the outside holds the right `automation_pro.send`. It covers the steps **Send an e-mail** and **Send to another system**. Without it a person can still make rules, but not with these two steps. New companies give it to administrators and project leads. With the update to 0.24, every role that could manage rules got it once. A role it is taken from later does not get it back.

<!-- help: AutomationPro::Accounts -->
## Let rules run as an account that belongs to nobody

A rule does what its owner may do. When that person leaves, the rule stops. With the module Advanced automation, a rule of the whole company can run as a **service account** instead.

1. Open **Service accounts**, give the account a name and choose its roles. You can give only roles whose rights you have yourself, and never the one of the administrator. Give as few as the rules need: a role of your own for it is best.
2. Open the rule. Under **Runs as**, choose the account and press **Set who it runs as**.

Nobody can sign in with such an account. It has no password, no address and no token, needs no license and appears in no list of people. It is never asked for an approval. A message to **The owner of the rule** reaches nobody then, and the step fails: choose people instead. The history of a task names the account and the rule.

Whoever changes such a rule or switches it on needs the right **Use and manage service accounts** and every right the account has. Anybody who manages rules of the company can switch it off. A connected app can only switch it off. When a step fails, or the account cannot be used any more, all administrators get a notice, because there is no owner to tell. A rule without a usable account stands still until you let it run as a person or another account.

A company can have five accounts. Making, changing and deleting one, and letting a rule run as one, asks for your password each time and is in the audit log. Connected apps cannot do it. With the update to 0.33 administrators get the new right once.

<!-- help: Ai::Ai -->
## AI

Nothing goes to an AI provider until you want it to. Everything works without AI.

1. Switch **AI** on in **Admin** > **Modules** and open **AI**. Confirm your password.
2. Choose **Add a model**. Enter the address, the name of the model, your key and the prices of your provider. The key is never shown again. A model in your own network is allowed by the operator of the server first: `AI_INTERNAL_ORIGINS` in `.env`.
3. Choose **Use AI**, read the notice and confirm it. Set how many calls a day and how much a month are allowed, for the company and for each person. Each use can have limits of its own. Enter the prices of the provider: without them the cost is 0 and limits of cost do not work. What a rule asks counts for the company and the use, not for a person. Before a call the most it can cost is reserved. If the call breaks off after it was sent and no answer comes, that amount stays counted: the provider may still charge it.
4. Under **What it is used for** switch on what you need, with its model and the data that may be sent. **Try it** asks the model for one word.

Every change of the settings, models and uses asks you to confirm who you are, each time. **Try it** does not.

**Hide personal data before sending** replaces names of users and customers, e-mail addresses, phone numbers and IBANs. Inactive customers are included; the module **Customers** has to be on for this. A name Projektrack does not know stays in the text, so allow only data you may pass on, and check whether you need a data processing agreement.

You see who used AI, for what and at what cost. The texts are not kept. The instructions to the model are texts ending with `_prompt` under **Admin** > **Languages**.

With Advanced automation, the step **Ask AI** is offered to people with the right "AI in rules". Put **Ask for an approval** after it when its answer goes into an e-mail, a webhook or an invoice: otherwise the rule stops there.

With the service desk, the use **Draft of a reply to a customer** writes drafts that a person reads and sends. For it the messages of your customers go to the provider: say so in the privacy notice for your customers before you switch it on.

The use **Sort requests** sends the title and the first text of a request, and the names of your kinds and queues. Internal notes, prices and data of the contract never go. In the **Portal settings** you can write a **Note on AI and data**: customers read it where they write a new request.

For the **Assistant** (Business edition) switch on the module **Assistant**, then under **What it is used for** each of these you want. The window of the assistant is there only with the first one: documents and pictures need it as well. Documents and pictures are off at first, also where the assistant was set up before:

- **Assistant**: what people type. Data: **Commands typed to the assistant**.
- **Assistant: documents**: the text of a document a person gives. The person sees the text and can shorten it before it is sent. The file itself is not sent and not kept, unless the person keeps a receipt with an expense.
- **Assistant: photos and scans**: the picture itself is sent, because reading it is what the model does. Nothing on a picture can be hidden, whatever you chose above. It needs a model that reads pictures; most models for text alone answer with an error.

The assistant can do nothing by itself. What a person confirms goes through the same checks and rights as on the page.

<!-- help: admin/Modules -->
## Switch parts on and off

Open **Modules** and choose **Switch on** or **Switch off**. The data of a module stays when it is switched off. Some modules need another one, and some need a license of the Business edition; the page says which.

<!-- help: admin/Integrations -->
## Sign-in, apps and webhooks

Open **Connections**.

1. **Sign-in with other accounts**: enter the address, client ID and secret of your OpenID Connect provider, and enter the address shown here at the provider. Nobody gets an account this way: you still invite people, and each person connects the account once under **Settings** > **Connected accounts**.
2. **Apps (OAuth 2.0)**: register a program that asks people for access. It works with the rights of the person, within what you allow here, and never does what asks for a fresh password, such as issuing invoices.
3. **Webhooks**: an https address that is called when something happens. The call says what happened to which item, not what is in it; only the public answer to a request carries its text. Check the header `X-Signature` with the secret. The address is kept encrypted and only its host is shown again. Answer with at most 1 MB; with a longer answer the call counts as not delivered.
4. **Chat**: the incoming webhook address of a room of your chat tool. Then rules can use the step **Post to the chat**. The address is kept encrypted and only its host is shown again; **Send test message** says whether it arrives. Without an address nothing is sent. Only people who may manage settings can use the step, and at most 30 messages go out in ten minutes; more are held back. Only public https addresses work, and the text goes as plain text: markup, links and mentions are made harmless.

Secrets are shown once. The REST API is described in `docs/api/openapi.json`.

<!-- help: admin/Audit -->
## Audit log

Open **Audit log** to see who did what and when. Filter by person, action and day, and export as CSV or XLSX. Entries cannot be changed. **Check now** proves that none is missing; if the check fails, leave the database as it is and contact your operator.

<!-- help: admin/ExternalSharing -->
## External sharing

You can limit shared links and mails with documents, such as quotes, invoices, dunning notices, sign-off requests and mails of automation rules, to the addresses of chosen domains.

1. Open **Settings** and enter **Allowed domains for external sharing**, separated by commas, for example `example.com, partner.example`, then **Save**. Only the domain after the @ is compared, in any case. Subdomains are listed on their own. Empty means no restriction.
2. From then on, sending to an address of another domain is refused with a message that names the allowed domains, and the refusal is written to the audit log (domain and number, never the address). A mail that waited when you changed the rule is not sent either. A step of an automation rule that mails an address outside the rule fails and says so in the run log.
3. Open **External sharing** to see the open links that were mailed or copied for an address outside the allowed domains. Choose **Revoke** for one or **Revoke all**. The person can no longer open them; each revocation is in the audit log.

While the rule is set, copying a link of a quote or a sign-off request asks for the address it is meant for; an address outside the allowed domains is refused, and the address is kept with the link. The program cannot check where you then send it. Links copied before this had no address and are not checked. The rule does not apply to the invitations of your own staff.

<!-- help: admin/SignInNetworks -->
## Sign in only from your networks

If your company works from fixed places only, let people in from there only. A stolen password is then of no use elsewhere.

1. Open **Sign-in networks** and confirm your password. The page shows the address you come from now.
2. Choose **Add a network**. Your own address is filled in for the first one. Give each one a name, for example the office. Enter one address (`203.0.113.7`) or a whole network (`203.0.113.0/24`, `2001:db8:10::/48`), then **Save networks**.

- Ask your internet provider first whether your address stays the same. If it changes, enter the network it comes from, or do without the list.
- A list without your own address is refused, so you cannot lock yourself out from the page.
- If the page shows an address of an internal network (such as `10.0.0.7` or `192.168.1.20`), it asks you to confirm that the server is used only inside your own network. If it can also be opened from the internet, do not confirm: then everybody may seem to come from this one address, and the list keeps nobody out. Ask whoever runs the server first.
- From elsewhere everybody gets the same answer as for a wrong password, also with a passkey or by another provider. The audit log names the address as the reason when the password was right: then somebody else may know it, so set a new one.
- Whoever leaves the network with an open session has to sign in again.
- The list also holds for guests of the company, tokens and connected apps. A program with an address of its own needs that address in the list.
- Customers with an account for the portal, shared links, signatures and answers to quotes work from everywhere.
- People who work on the road need a VPN of the company that leads through one of the networks.

If the office gets a new address and nobody comes in any more, whoever runs the server lets everybody in again with a line in `.env`, see the installation guide.

<!-- help: admin/Addresses -->
## Address of the workspace

Your people and your customers can open the workspace at an address of your own domain, for example `projects.your-company.example`. You need access to the settings of the domain at the provider where you registered it.

1. Open **Address**, enter the address under **Add an address** and choose **Add**. It opens nothing yet.
2. Make the two entries the page shows at your domain provider: a TXT entry, which proves that the domain is yours, and a CNAME entry, which leads here. **Copy** takes each value.
3. Choose **Check now**. New entries can take up to an hour to become visible; then check again. From then on the address opens your workspace.
4. Choose **Make main address** if links in e-mails should use it. Links that were sent before go on working as long as their address stays in the list.

The address also needs a certificate. Whether it comes by itself depends on the server; ask whoever runs it. Open the new address once before you make it the main one. People sign in again at a new address. If you sign in with an identity provider, or connect services such as a calendar, add the redirect address the program shows there to them as well, because it contains the address of the workspace.

**Remove** ends an address at once. The main address, and the one you are using now, cannot be removed. After a removal you can also delete its entries at the domain provider.

Once a week the program looks where your addresses lead. If one leads elsewhere at two looks in a row, administrators get a notice. Check the entries at your domain provider, or remove the address if you no longer use it. Nothing is removed by itself. A protection service in front of the address looks the same; then there is nothing to do.

<!-- help: Invoices::Design -->
## Invoice design

Open **Invoices** > **Design**. You confirm your password first.

1. Choose the layout, the color, the font and the font size. In the **Custom** layout you also choose where the logo and the customer address stand.
2. Change the order of the columns of the lines. Only the position number can be left out.
3. Add a text above the lines and below the totals. **Header text** and **Footer text** are plain text of up to four lines and 200 characters each, for invoices, quotes and service reports: the header at the top of the first page, the footer below the company data on every page. They are kept, sealed and restored like the rest of the look, and also stand on cancellations and credit notes.
4. Add your own fields, for example a cost centre. They are filled in on each draft with **Additional fields**; only fields marked for printing appear on the invoice and in the e-invoice.
5. The sample beside the form (from a width of 1024 pixels; on narrower screens under **Preview**) follows your choices while you change the look, before you save. It shows your own fields as they were last saved, and its payment code holds nothing to pay. **Show sample** opens it in a tab of its own.
6. **QR code for payment**: choose no code, a code generated from the invoice, or your own picture from your bank. The generated code is printed on invoices in euros with an account (IBAN) of a SEPA country and holds the amount and the invoice number. Your own picture (PNG or JPG) is printed as it is; check it with your banking app first. Credit notes, cancellations and the Word copy carry no code. Accounts in Bosnia and Herzegovina are not in SEPA yet: upload the code your bank gave you.

The foot of every page of an invoice shows your company name and address, tax number, VAT ID, bank and account.

**Quotes and service reports.** At the top of the page choose **For**: quotes and service reports are **Same as invoices** until you clear that box and give them their own color, font, font size, logo position, logo size, header text and footer text (a text left empty is that of invoices); the history names the document that changed, and **Restore the default** acts on the document you chose.

**Looks for customers.** Under **For** > **Customers** you can keep up to 20 looks with a name of their own, for customers who know you by another look. Choose one on the page of the customer (**Look of the documents**) or on a draft of an invoice or a quote: the look of the draft counts first, then that of the customer, then that of the company. The service reports (PDF), reminders and delivery notes of the customer have its look too. Only the look changes: name, address, tax data, bank and order stay the same, and so does the logo. Before you delete a look the page says how many customers have it; they take the look of the company, while issued invoices, sent quotes and approved reports keep theirs. An invoice made from a quote has the look of the customer, not the one chosen on the quote. A deleted look can not be brought back from the history.

**History.** Each change of the look keeps the design as it was before, with the time and the person; the page lists the last ten. A change of the layout on the general settings page is kept there too. **Restore** brings one back, **Restore the default** sets the delivered design; the design you had is kept in the history. Your own fields and your uploaded payment code stay.

The required content and the legal notices are the same in every design. An issued invoice keeps the design and the values it was issued with. The PDF of a quote and of its order confirmation follows the font, font size, color and logo choices (the logo position with the **Custom** layout only) and has the same foot on every page; a sent quote keeps the design it was sent with. While invoicing is on, the PDF of a service report follows the same choices, header text and foot; an approved report keeps the look it was approved with (Word, Excel and CSV are unchanged).

<!-- help: Projects::Fields -->
## Own fields on projects

Open **Projects** > **Own fields**. You need the right to change the settings.

1. Choose **Add field**, enter a **Name** and choose the **Type**: text, number, date or choice from a list (one choice per line). The type cannot be changed later.
2. Tick **Required** to ask for the field when a project is created and whenever the field is sent from the project form. The same holds when a project starts from a template or an accepted quote: the dialog asks for the field and a missing value is refused with the name of the field. If a required field is restricted, only people who may see it can start such a project; for everybody else the start is refused and nothing is created.
3. Tick **Restricted** for values that only people who may see the project budget can read and change. Everybody else neither sees the field nor can filter by it.
4. Tick **Show as a column in the project list** to show the value in the list. Above the list you can filter by the fields; a filter keeps the projects with exactly this value.
5. Use the arrows to change the order, then **Save**.

People fill in the fields in the form of the project, and may change them when they may change the project. A field you remove disappears from every project together with its values. Each change to the fields and to their values is in the audit log, with the name of the field and never its value.

Restricted fields stay closed for people who may not see the budget. If you may change the settings but not see the budget, this page only says that there are further fields; they stay as they are when you save. The **History** of the project leaves out every own field the reader may not see, with no hint that something is missing, also after the field was renamed or removed. The audit log still names the fields.

Work packages and contracts can have fields of their own too: choose them under **Fields of**. They stand in the window of the work package or the contract and follow the same rules. A new field on contracts never changes an invoice that was issued.

<!-- help: Projects::Categories -->
## Service categories

Open **Projects** > **Service categories**. You need the right to change the settings.

1. Every work package can have a category, and service reports add up the hours of each. Six categories ship with the program. Enter a **Name** to call one something else, or open **Other names in single languages** for the languages of your documents.
2. Choose **Add a category** for one of your own, for example training or translation.
3. Mark **Hidden for new work packages** for what you do not need. Work packages that have it keep it. A category that ships or that is in use cannot be deleted.
4. The arrows set the order in which work packages offer them.
5. Where your country has more than one tax class for services, choose the **Tax class**. Lines of an invoice made from time of this category take it, and time with different classes never shares a line. Which service has which rate is for you and your tax adviser to decide. The draft of the invoice says when a line of time has another class than the standard one.
6. Choose **Save**.

Approved reports, drafts and issued invoices stay as they are.

<!-- help: admin/Setup admin/Basics -->
## First setup

In a new company it opens by itself, once, when an administrator first reaches the **Dashboard**. Later, on the **Dashboard**, under **Getting started**, choose **First setup**. It lists the steps of the first setup in order and shows what is done. Choose **Open** to do a step on its own page, or **Skip this step**; a skipped step counts for the whole company. Come back whenever you like: the link stays while a step is open.

The first step is **Basics of the company**: country, currency, language, time zone and VAT status on one page. When you change the country, currency and time zone follow by themselves; nothing is kept before you choose **Save**. The currency is fixed as soon as there are amounts, the country as soon as a document with taxes was issued. The page then says why.

When the VAT status changes, enter the first day of the new one. Without documents you may leave the day empty; the status then counts from the beginning. Services before that day are taxed by the old status, also when you write the invoice later. If the status changes inside a service period, write one invoice for the hours or agreed parts up to that day and one from it; for one completed work enter the day it was finished as the period. An invoice in advance waits until the new status counts. When invoices for the time from that day on are already issued, the page names them and asks before it saves; correct them afterwards with **Correct**, or ask your accountant first. To correct a wrong day, set the old status again for the same day, then enter it anew.

Want to look around before you enter your own data? The setup page offers **Sample data** while the company has no customer and no project.

1. Choose **Add sample data**. You get three invented customers, two projects with work packages and fifteen tasks. The names of the customers and projects end in "(sample)". No people, hours, amounts or documents are made, and no mail is sent.
2. Try the program with them.
3. Choose **Remove sample data** and confirm. This cannot be undone; your own data stays.

Do not turn samples into real data and do not book real hours on them: if something of yours hangs on a sample, or a customer, contact, project, package or task was rewritten, nothing is removed and the page lists what stands in the way. Delete it, or change it back. Checklists and other details added to a sample go with it. If you have no customer or project of your own by then, their numbers start at 1 again. The audit log keeps who added and removed the samples.

<!-- help: admin/DataReset -->
## Data reset (preview)

The operator switches it on for one company with `DATA_RESET_COMPANY=<company slug>` on the server (only on an instance with one company) and gives the right to one administrator with two-factor with `php artisan projektrack:data-reset:grant <e-mail> --company=<slug>` (`...:revoke` takes it back; a new password, address or second factor ends it). That administrator opens `/admin/data-reset` by its address (it is not in the menu) and confirms the password. Choose the areas and people to keep; the preview shows what a reset would delete and keep. Nothing is deleted by it.
