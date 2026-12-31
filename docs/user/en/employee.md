# Quick start: employee

Book your week and submit it. You need an account and a place in the team of a project.

## Set your password

1. Open the link in the mail with the subject "Reset your password". It is valid for 60 minutes.
2. Enter a long password twice and choose **Reset password**.
3. Choose **Log in** with your email address and password.
4. Link expired? Choose **Forgot your password?** on the sign-in page and request a new one.

<!-- help: auth/Start -->
## Check your name, language and time zone

If you were invited, the page **Welcome** opens once, right after your password and before any other page.

1. Check **Name**, **Language** and **Time zone**. They are filled in; language and time zone come from your browser when your company offers them.
2. Choose **Save and continue**. The language counts at once, for the mails to you as well.
3. No time? Choose **Not now**. Then the language and time zone of your company count, and the page does not come back.

You change all three later under **Settings** > **Profile**.

<!-- help: settings/Security -->
## Turn on two-factor sign-in

1. Open the menu with your name, then **Settings** > **Security**.
2. Confirm with your password if you are asked.
3. Enter your password and choose **Enable 2FA**.
4. Scan the QR code with your authenticator app, or copy the setup key. Choose **Continue**.
5. Enter the 6-digit code and choose **Confirm**.
6. Save the **2FA recovery codes** in a password manager. They are shown only once.

New phone? Open **Settings** > **Security**, enter a code of the old app or a recovery code under **New phone**, choose **Set up new app** and scan the QR code with the new phone. The old app works until you confirm the new one. Then save the new recovery codes; the old ones no longer work.

Each recovery code works once. Signing in, opening **Security** and starting the change take one each, so keep at least three.

A new password made of one or two common words is refused, also with digits and signs around them, such as "Sunshine2026!": take a longer phrase of several unrelated words.

<!-- help: settings/Security -->
## Sign in with a passkey

A passkey opens your account with the fingerprint, the face or the PIN of your device instead of the password.

1. Open **Settings** > **Security** and find **Passkeys**.
2. Choose **Add a passkey**, give it a name by which you recognise the device, then **Continue**. Your device asks for the rest.
3. Next time choose **Sign in with a passkey** on the sign-in page.

If you have set up the app for codes, a passkey that stays on its device needs no code. One that your password manager can copy to your other devices does: then the code is asked for as well. Your password stays and always works.

You get a mail for every new or removed passkey. Lost a device? Choose **Remove** beside its passkey. Setting up a second factor removes the passkeys made before; add them again afterwards. A passkey counts only at the address where you made it, and it is offered only when your browser and that address allow it.

<!-- help: Timesheets::Week Timesheets::Day -->
## Book your week

1. Open **Timesheet**. Each row is a work package, each column a day.
2. Row missing? Choose it under **Add a work package**. The field appears if you have many packages.
3. Click a cell and type the time: `1:30`, `1,5` or `1.5` are all one hour and a half.
4. Press Tab or an arrow key. Each cell is saved at once.
5. Type what you did in the field **Description** below the table. Your company can require it.
6. Wrong value? Choose **Undo** to take back the last change, or empty the cell.

| Key | Does |
|---|---|
| Arrow up, arrow down | Previous or next row |
| Enter | Next row |
| Arrow left, arrow right | Previous or next day, from the start or end of the text |
| Tab | Next field |

A red total marks a long day. A day never takes more than 24 hours. A locked month takes no time.

Do you work in several job roles on one project? Then the work package has a row for each role, and each row names its role after the work package. Book in the row of the role you worked in; the timer takes the row you choose. The role stays with the entry and the person who approves sees it. You choose the role in the same way for a recurring booking and without a network, and on a task under **Job role**. Where no role is named, your main role counts: the first one in your list. That is so for recurring bookings made before you could choose a role. A role is missing? Ask your controller; roles are set under **Hourly rates**.

Quicker, from any page: press **Ctrl+K** and type the time, words of the work package and what you did, for example `0:30 website call`. Choose the line with Enter. The time is added to what you have on that day, and the message offers **Undo** for some seconds. `yesterday 1.5 website` books the day before. If your company asks for a description and you typed none, it is asked for.

<!-- help: Timesheets::Week Timesheets::Day -->
## Use the timer

1. Choose a **Work package** above the table, then **Start timer**.
2. Add a **Description** when you are done and choose **Stop and book**. Whole minutes are added to the cell of the day.
3. Over midnight, each day gets its part.
4. Started by mistake? Choose **Discard**. Nothing is booked.
5. Forgot to stop? Enter **Stopped at** before **Stop and book**. Only the time up to then is booked.

<!-- help: Timesheets::Recurring -->
## Recurring bookings

For time that comes back every week, for example a daily meeting, open **Recurring bookings** in your week and click **New recurring booking**. Choose the work package, the days and the hours.

Projektrack proposes these days, but books nothing by itself. Select the right ones under **To confirm** and click **Book selected**. With **Do not book** a proposal disappears. Holidays, absences and locked months are left out.

A recurring booking keeps its job role. If that role is taken away from you in the project, the booking says so and books nothing: delete it and make a new one with another role.

Under **What you worked on**, the day view lists tasks you changed or commented on that day without booked time. **Take over** puts the task into the description; you enter the hours.

<!-- help: Timesheets::Week -->
## Time on tasks in the week

1. A work package with time on tasks has an arrow in front of it. Click it: each task stands below with its time for each day, and **Without a task** as the last row. The work package shows the sum.
2. Enter time on a task as in any other cell. The work package changes by the same, and **Undo** takes back both.
3. A task is missing? Choose **Add a task**. Your open tasks are listed; type a key or words of the title to find others. Only tasks in work packages you may book on are found.
4. The note below the table belongs to the task of the cell. Where a task has several notes on one day, change them on the task.
5. A closed row works as before: you enter the time of the whole work package. It can not have less than its tasks. If you empty it, the time on its tasks is gone too.

<!-- help: Timesheets::Week -->
## Submit

1. Check the week. Use **Previous week**, **This week** and **Next week** to move.
2. Choose **Submit week**.
3. A whole month at once? Open **Calendar**, choose the month and click **Submit month**. Beside the button you see how many hours and days go in, and below it the working days without time. They do not stop you. Days of other months in the same week stay drafts.
4. If your company asks for a description and an entry has none, nothing is submitted. The message names the days.
5. Submitted and approved time is shown in grey below the cell. You can no longer change it.

<!-- help: Timesheets::Week -->
## Returned entries

1. You get a notification with the reason. The cell has a red border.
2. Click the cell. Below the table you see **Returned:** and the reason.
3. Correct the time or the **Description**.
4. Choose **Submit week** again.

Approved time wrong? Tell your controller, who books a correction.

<!-- help: Absences::Absences Absences::Team -->
## Absences

If the module **Absences** is on, the menu shows **Absences**.

1. Click **New absence**, choose the type, the first and the last day and, if you like, a deputy. The form shows who of your projects is away as well, and milestones and sprints in these days. Where your company allows it, choose **By the hour** for vacation, personal reasons or time off for overtime and enter from when to when, without an unpaid break: only time you would have worked; your balance then shows days and hours.
2. Click **Send the request**. Weekends, public holidays and company days off are not counted.
3. You are told about the decision. You can cancel until the absence begins.

Only you and authorized people see the type. Others see "Absent" in the team calendar. A whole approved day off takes no time booking; public holidays are shown, but block nothing.

If you are the deputy of somebody who approves, and your company lets deputies approve time and expenses, the page **Absences** says for whom and until when. **Approve time** and **Expenses** > **Approve** then also list what waits for that person, marked with their name. If you are back early yourself, choose **End deputy** beside your absence. **Approvals** then also shows what rules ask that person, with their name above it, and your answer is kept as given by you for them. You cannot answer about your own request, for a rule you wrote, or where you answered yourself already.

**Team** shows the team calendar. Choose **One month**, **Three months** or **Year**, and under **People of** a project to see only its members, or a **Department** where the company has some. The row **At work** says for each day how many of the people shown work; half a day counts half. In the view of a year each person has one row with the days absent of each month, and **Fewest on a day** names the day on which the most people are missing; remote work, journeys and training are no days absent; click a month to open it. Under your own name, and under those whose reasons you may see, stand the hours that are left to work; an asterisk means that no working time is set and 8 hours from Monday to Friday are assumed. With a project chosen, everybody counts on their days in it, also who has left it since.

**Working hours (plan)** shows your agreed hours, what you booked and your overtime up to yesterday. To use overtime, ask for an absence of the type **Time off for overtime**.

<!-- help: Expenses::Expenses -->
## Enter expenses

If the module **Expenses** is on, the menu shows **Expenses**.

1. Click **New expense** and choose the type, the day and the project.
2. For mileage and per diems enter the kilometers or days. For everything else enter the amount you paid, and the value added tax of your own country if the receipt shows it. Leave the tax empty for receipts from other countries.
3. Drop a photo or PDF of the receipt on the area at the top (or click it to choose) and click **Save**.
4. Select the expenses and click **Hand in**.

Until you hand an expense in, only you see it. If it comes back, you read the reason in the list, correct it and hand it in again. An expense that was approved once can be corrected but not deleted.

<!-- help: Expenses::PayeeAccount -->
## Account for paying back

1. Open **Expenses** and **Account for paying back**.
2. Enter the account holder and the IBAN, then save. Your password is asked.

The IBAN is stored encrypted and only its last characters are shown.

<!-- help: Work::Task Work::Tasks -->
## Work on tasks

If the module **Tasks** is on, **Tasks** lists those of your projects. Choose **Me** under **Assignee** to see your own.

1. Open a task. **Take it** makes an unassigned task yours.
2. Choose the next step under **Status**, or drag the card on the **Board**. If something is missing, the page names it. Some steps need an approval: choose **Ask for approval** there. Until it is given the task shows **Waiting for approval**; after the last yes it moves by itself.
3. Write a comment. Type **@** and choose a name to tell a member of the project. Attach files under **Files**. A comment written by a rule says so beside the name and the time, for example: by the rule "Follow up".
4. **Start timer** measures your time on the task, on its page or in the panel. **Stop and book** puts it on the task and in your timesheet. Only one timer runs: when you start it on another task, the time so far is booked first. Did you forget to stop it? Open **Timesheet** and enter when you stopped.

A click on a task in the list or on the board opens it in a panel at the side, so the list stays in view. The panel shows the status, the comments and **Open the full task**. Under **Change status to:** you find the next steps; further steps are on the page of the task. **Assignee**, **Priority** and **Due date** are changed right in the panel. Where somebody is chosen, a colleague who is away today shows until when, never why.

With one project chosen, type the title of a new task into the line **Title of a new task** above the list and choose **Add**. The board has the same line and puts the task into the sprint it shows. When your company asks for more, the dialog opens with the title already in it.

A task can have a **Checklist**: add a point, tick it off when it is done. The card on the board shows how many are ticked. On **Tasks**, the view **Board** shows the tasks you searched for over all projects, and **New task** lets you make the project at once, if you may make projects.

You hear of changes to tasks you work on, created or commented. **Stop watching** ends that for one task; under **Settings** > **Notifications** you choose how you are told.

If your company books time, the task has a section **Time**: enter the day and the hours and click **Book time**. If you have several job roles in the project, choose one under **Job role**; the usual one is already chosen. The time goes into your timesheet, on the work package of the task. You submit it there with the rest of the week. **Remove** takes it back as long as it was not submitted. The name of the task then leaves the text in your timesheet too, unless other time of the same task still stands there. What you wrote yourself stays.

<!-- help: ServiceDesk::Requests ServiceDesk::Request ServiceDesk::Enter -->
## Answer requests of customers

If the module **Service desk** is on and you may see it, **Service desk** shows the requests of customers in your projects, sorted into queues.

- **New** is what nobody has yet, the oldest first. **Mine** is what you have, **Waiting for the customer** is where the next word is theirs. The number says how many are in each.
- **Take it** makes you the assignee. If two people choose the same request, one gets it and the other reads who has it.
- Open a request from a queue and go on with **Next request**, without going back to the list. When you take it, it leaves **New**, and the way goes on from there.
- **New request**: enter a request while the customer is on the phone. Choose customer and contact, write what they said and set the time of the call: the request counts from then. In the night in which the clock is put back, an hour comes twice: the first one counts. If the caller is no contact, write their name and add the contact later on the page of the request. The customer reads it in the portal with the note **entered by the team**.

1. Open a request. Above stand the steps of its task, such as moving it to the next status. Everything else is on the page of the task: **Open task**.
2. The part **Request of the customer** shows who asked, the answers of the form and all messages.
3. **Reply to the customer** is read by the customer, in the portal and by mail. It cannot be changed or taken back; write a second reply to correct something. Tick **We wait for an answer of the customer** when you asked something.
4. **Internal note** is a comment of the task. The customer never sees it.
5. **Time**: type the minutes, for example 45, and **Book time**. They go into your timesheet, onto the work package of the request, and from there into the service report and the invoice, once. The report says "R-1042: Printer does not print", or your note instead of the subject. For a request that is only for who asked, it says only the number. While the request has no project, choose it here too: your minutes stay. The customer sees no time in the portal.

If somebody else has answered while you were writing, you see that answer first and then send yours again. A file of the customer goes to the files of the task with **Add to the task**; files of the task never go to the customer by themselves.

**Draft with AI** (if your company uses it and you may use AI): choose **Reply to the customer**, type in a few words what the reply has to say, for example "new cartridge comes tomorrow", and choose **Draft a reply**. The draft comes in the language of the customer and fills the empty field. If you have written something already, your words stay and the draft stands below; **Add it to my reply** puts it after them. Check names, days and promises: the customer gets the text only when you choose **Send reply**, and it goes out in your name. If you empty the field, the draft is kept nowhere. The AI provider gets the subject and the messages both sides read, never internal notes, hours, prices, targets or other requests; open **What was sent to** to read it.

**Sorting with AI** (if your company uses it): the kind, the queue and the priority say how your team handles a request. On the page of a request choose **Propose with AI**. AI reads the title and the first text and names one entry of each of your lists, with a reason of one sentence. What it is not sure of stays empty, and the page says which. **Take it** sets the values in your name, **Change** lets you choose others, **Dismiss** leaves everything as it is. If a rule of your company lets AI set the values by itself, the page and the history say so, with the name of the rule; **Undo** brings back what stood there before, but not over something that was changed since. Who has the request keeps it. AI never changes the customer, the contract, a target or a message, and customers do not see any of it. A request without a project has no priority of its own yet, so only kind and queue are proposed.

**Search** finds a request by its number, the customer, who asked, or a word in the subject, the messages and the internal notes; so does the search of the program, where R-1042 leads straight to it. **More filters** narrows the list down, for example to one customer and **Older than** 7 days, or by **How it came**: portal, by mail, phone, on site or other. Keep such a list under a name and put it on your start page. **Export** writes what is shown into a file.

**Time left**: if your company has set service times, a request shows how much time is left for the first reply and for the solution, and the list has the column **Next target**. What is due first stands at the top. Only the hours of service count. The first message to the customer ends the time for the first reply; an internal note does not. Solving the request ends it too; then you read **Solved without a reply**. An answer in the last minute still meets the target. While the request waits for the customer, the time stands still, and it goes on when they answer; it also stands still in a status your company marked for it. You get one notice before the time runs out and one when it has run out. While nobody has the request, those who lead the project get them. A target that was missed stays missed, also when you solve the request later; the page shows by how much. The **History** says when other targets began to count, when a target was missed and how many minutes were used. If the priority changes, the new target counts, less the minutes used so far. Customers never see any of this.

**The customer says so**: in the portal a customer can choose **It is solved**. The request closes and you get a notice. If the workflow asks for something before closing, such as a comment, the request stays with you with the note **Customer: solved** and its time stands still until you close the task. With **Not solved** the customer opens a closed request again: you have it again, and the time goes on where it stood. When that is no longer possible, the customer sends a new request, and it names the old one. A message after closing is kept, and the request stays closed; open the task again if there is more to do.

**To be placed** lists requests of customers without a project. Open one, choose project and work package, and **Put into a project**. **History** shows who did what and when.

Keys: **/** goes to the search. **j** and **k** go to the next request and the one before, in the list and on a request. **t** takes it, **r** replies to the customer, **m** writes an internal note, **b** books time, **o** opens the task. **?** shows all keys.

<!-- help: ServiceDesk::Mails ServiceDesk::Mail -->
## Mails that wait for you

**Service desk** > **Unknown senders** holds the mails that did not become a request by themselves: nobody knows the address, it belongs to contacts of several customers, the mail server doubts the sender, or the mail answers a request from another address. Whoever wrote them has got no answer. You need the right to work on requests.

1. Open a mail and read why it waits. The address is what the mail says; it does not prove who wrote it.
2. **Make a request**: choose the customer. With **Add the sender as a contact** the person gets a receipt and the answers by mail. This box needs the right to change contacts. If the mail names an earlier request of this customer, the new one shows which.
3. **Add to a request**: enter the number. The customer then reads the text in this request.
4. **Spam** puts it aside. **Block** sends all further mails of the address, or of all unknown senders of its domain, straight to spam. Contacts of customers are never blocked by a domain. Before you block the address of a contact, the page names the contact. Under **Blocked** you take a block back.
5. Five or more mails of one sender stand together, for example when a machine of a customer sends alarms all night: the first ones became requests, the rest waits. **Look at them** shows each; **Remove all of this group** removes them with one yes. Mails that came meanwhile stay, and in your mailbox all of them stay.

What nobody decides on is removed after 30 days with its files. The **Log** says for 90 days which mails came and what became of them.

Mails to customers can be answered. The answer comes to the request, marked "by mail". Text of earlier mails is folded below it. A request by mail counts its time from when the mail arrived, and an answer by mail lets the time go on that stood still while you waited for the customer; an absence notice changes nothing. Write in the program, not from your own mail program: what staff write to the mailbox does not go to the customer. A mail with "Approved" is only a message; it approves nothing.

If a customer sends 10 mails in 10 minutes, for example because two programs answer each other, automatic mails about this request stop for an hour and the person who works on it is told. Your own answers still go out. If a mail comes back undelivered, the request says so, and nothing more goes to this address until somebody chooses **The address is right**.

<!-- help: Work::Tasks -->
## Find tasks

Click **Search with a query** to ask for exactly what you need. The list below the input shows what fits next; the arrow keys and Enter choose.

| Query | Finds |
|---|---|
| `assignee = currentUser() AND due <= +7d` | your tasks of the next seven days |
| `status != Done ORDER BY priority DESC` | everything open, the most important first |
| `project IN ("Web shop", Portal) AND assignee IS EMPTY` | what nobody has yet in two projects |
| `status WAS "In progress" AND text ~ invoice` | what somebody worked on before, with a word |
| `status CHANGED AFTER -1d` | what moved since yesterday |

Words such as AND, IN and ORDER BY are English in every language. Names of fields and values work in each language your company uses. Names with spaces stand in quotes.

**Keep this filter** saves what the list shows and how: the filters or the query, the kind of view, the columns and the sorting, for you or for everybody in the company. It opens the same on every device. If you change something afterwards, the saved filter stays as it was until its owner chooses **Save changes**; **Keep as a new filter** makes another one. Everybody sees only the tasks they may see. **Put on the dashboard** shows the number of tasks there. **Save as Excel file** or **Save as CSV** writes the list into a file, 10,000 tasks at most.

Keys: **/** goes to the search, **c** creates a task, **j** and **k** move through the list, **x** selects a task and **?** shows all keys. There you can also switch them off.

<!-- help: Timesheets::Calendar -->
## See your month

Open **Timesheet** > **Calendar**. Every day shows its hours and entries, every row the total of the week. Click a day to change it. **Submit month** sends all entries of that month for approval at once.

<!-- help: Timesheets::Utilization -->
## See how busy you were

Open **Timesheet** > **Utilization** and choose a month, a quarter or days of your own. **Available hours** are your hours to work without public holidays, company days and approved absences. **Booked share** is what you booked of them, **Utilization** what of them went to customers. Hours count as you worked them, not as an invoice rounds them, and a correction counts in the week of the work.

Where no hours were available, the page says **not known** and not 0 percent. More than 100 percent means that you worked longer than your working time. If the page says that 8 hours from Monday to Friday were taken, no working time is entered for you: ask the person who looks after absences. Of a month that still runs only the days up to today count. Whether anybody else can open this page about you is said under **Who sees figures of people**; at the start nobody can.

<!-- help: Timesheets::Privacy -->
## See who sees figures about you

Open **Timesheet** > **Utilization** > **Who sees figures of people**. The page says in plain words what your company shows about the work of people. At the start everybody sees only their own utilization. Your company can switch on the utilization of teams: whole percent for months that are over, without names, and only where at least 3 people other than the one who looks have hours in it. It can also switch on single people. When this is changed, or fewer people are enough, everybody gets a notice.

If your company shows single people, your own page of utilization lists who looked at yours in the last year, on how many days and when last. The page also says what stays possible: where you are the only one who works in a project, the hours of the project are yours.

<!-- help: Timesheets::Offline -->
## Book without a network

For the train, the cellar or the customer without a network. Use it only on devices of your own.

1. With a network, open **My day** > **Without a network** and choose **Switch on for this device**.
2. On the way, open the same page. Choose the work package, enter the time and choose **Add time**. It waits on this device.
3. Back in the network it is booked by itself, beside what is already there. What could not be booked stays in the list with the reason.

Logging out removes everything from the device. With the menu of the browser you can put the page on the home screen of your phone.

## Short tour and help

After your first sign-in a small card shows four to six places you may use. The page stays usable beside it. **Next** and **Back** move through it, **Skip** or **Esc** closes it, and then it does not start by itself again. The question mark at the top explains the page you are on; there **Start the tour** shows the card again.

Press **?** for **Keyboard shortcuts**: the keys of the page you are on, and those that work everywhere. The single keys rest while you write in a field, and a tick there switches them off.

The help you have opened once also shows without a network. It is deleted from the device when you sign out.

The whole documentation has three tutorials under **Step by step**: from the first customer to the first invoice, a week of an employee, and a project from start to report.

## Search and jump

Press **Ctrl+K** (**Cmd+K** on a Mac) or click the field **Search** in the middle of the top bar (the magnifier on a phone) to open the search. Type a word: the pages of the menu and a few actions are narrowed at once, and from two characters on your customers and their contacts, projects, tasks, quotes and invoices are found too, only those you may open. A contact is found by name or email address and opens the customer. The arrow keys and **Enter** choose, **Esc** closes.

<!-- help: CommandWindow::CommandWindow -->
## Assistant

In the Business edition, where your company has set up AI for it, the bar at the top of every page has the button of the assistant. **Ctrl** and **J** open it as well. Type what you want, for example "ticket for Emir: renew the certificate, due Friday" or "two hours on the website yesterday", and tap the arrow or press **Enter**. You can ask for several things at once.

You see one filled form for each thing. Change what is wrong, choose where several customers, projects or people fit, and leave out what you do not want. If the wrong customer or project was found, the others are in the same list. The person you named is chosen as soon as the project is known; where nobody in it is called so, that is said below the field. Nothing happens until you choose **Confirm**, and then with your own rights. A quote or an invoice is only a draft, and its tax and number come from the program. The assistant never issues, sends, cancels, approves or deletes anything: then it names the page where you do that. When you sign out, what was said is gone.

You can also give it a document, with the paper clip or by dropping it on the window:

1. The document is read in Projektrack. Nothing is sent yet.
2. Choose what it is for: a new customer, a project, tasks, an expense, a quote, or the data of your own company.
3. Read the text. It goes to the AI provider named there: take out what nobody needs to see. Then choose **Fill the forms**.
4. Under each value you see the place in the document it was taken from. What was not found, or cannot be read for certain, stays empty, with a note. Compare amounts, days and numbers.

An e-invoice is read exactly by Projektrack, and a list of customers opens the import: nothing goes to AI. A bank account of a customer is never taken from a document. Data of your own company are filled in on the page of the settings, and only saving there keeps them; the VAT status you always choose yourself.

A photo or a scan can be given where your company allows pictures. A scan inside a PDF has no text: take a photo of it instead. The picture itself is sent, with everything that can be seen on it. Then you see what was read, beside the picture. Compare the two before you go on. With an expense the document is kept as the receipt, unless you clear **Keep the document as the receipt**.

What you type and the text you leave in are sent to the AI provider of your company; your lists and records are not. Everything works without the assistant on its own page.

<!-- help: notifications/Index settings/Notifications settings/Profile settings/Appearance -->
## Notifications and profile

The bell shows your notifications. Under **Settings** > **Notifications** you choose per type whether it also reaches you by e-mail at once, in one daily digest (a single e-mail at about 7:00 in your time zone) or not at all; security notices always come at once. **Profile** holds your name, e-mail address and language, **Appearance** the light or dark look.

Every field for a day takes the date in your own format and calendar, as chosen in **Profile**. Type it, or open the calendar with the sign in the field.

**Compact display** under **Appearance** moves lists, tables and forms closer together, so you see more at once. The text keeps its size. The choice counts on all your devices.

**Profile** also shows the skills and languages your company noted about you. Your administrator changes them.

<!-- help: settings/Apps settings/ApiTokens -->
## Other accounts, apps and API tokens

Under **Settings** > **Connected accounts** you connect the account of your company, if your administrator set it up. After that you sign in with it instead of your password; the second factor stays. You also see the apps you allowed to act for you, and end their access.

An API token lets a program of yours work with your rights. Choose only the access it needs and few days. The token is shown once. If it leaks, choose **Revoke**.

A reset of your password ends all of them.

<!-- help: Dashboard About -->
## Dashboard

The dashboard shows what you work with: your time, your projects and what waits for you. What you see depends on your rights. Administrators also find the steps to get started there. With the module **Expenses** on, **Upload receipt** at the top opens a new expense. **About**, in the menu with your name, shows what is new.

**In my projects** lists the last ten changes in the projects you belong to: what, who and when, with a link. You see only what the history of the project would show you.
