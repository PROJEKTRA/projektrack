# Quick start: project lead

Set up a project, approve time and create a service report. Sign-in: see the employee quick start.

<!-- help: Projects::Projects Projects::Templates -->
## Create a project

1. Open **Projects** and choose **New project**.
2. Enter the **Name** and choose the **Customer**. Customer missing? Ask your controller.
3. Choose the **Billing model**. Only **Time and material** and **Mixed** can be invoiced from time.
4. Fill in **Start**, **End** and **Budget (hours)** if you know them.
5. Set **Warning from (%)**: from this share of the budget the project shows **Budget nearly used**.
6. Check the **Currency** and choose **Save**. You are now the lead of the project.

Contracts are entered by the controller. Ask for one before you assign it to work packages.

You can also begin with a finished plan: **From a template** shows ready projects, for example a website or a software rollout. Choose **Use**, then give the name, customer and start. A template also brings the workflow of the tasks, the board columns and rules. The rules are switched off: open **Automation**, read a rule and switch on what fits. To reuse a project of yours, open it and select **Save as template**. People, the customer, booked time and amounts stay out of it.

Is the next project like the last one? Open it and choose **Copy**. Give the name and the start. The copy has the work packages, milestones, links, tasks and the list for the start, and all days count from the new start. People, hours, amounts and documents are not copied.

A template can say which roles the project needs. When you use it, choose the person for each place, or **Decide later**.

**For the start of the project**: this list on the page of the project says what to settle before the work begins, such as the kickoff meeting. Tick each point; it keeps who did it and when. **Edit the list** changes the points. When all are settled, choose **Close the list**. No list yet? Choose **Add a list for the start**.

<!-- help: Projects::Project -->
## Plan work packages

1. Open the project. Under **Work packages** choose **New work package**.
2. Enter the **Name**. Use **Part of** to place it under another package.
3. Choose the **Contract** and **Service category** if they apply.
4. Enter **Planned hours**. Clear **Billable** for work you do not charge.
5. Choose **Save**.
6. Arrange packages with the arrows: **Move up**, **Move down**, **Move under the package above**, **Move one level up**. Or drag a package by the handle at its start, on a tablet with a long press: a line shows where it will stand, a frame that it goes under that package. Its new number is said above the list, and **Undo the move** puts it back.
7. Done with a package? Choose **Edit work package**, set **Status** to **Closed** and choose **Save**.

Under **Percent complete** enter how far a package is, from 0 to 100. It shows in the list, on the board and in the plan. A package with others below it takes its percent from them, weighted by planned hours; a package without planned hours weighs as much as the others do on average.

Under **Work packages**, **Board** shows the packages that have nothing under them in three columns: not started, in progress and closed. Who may change the work breakdown closes or reopens a package by dragging it or with **Move to**.

Under **Work packages**, **Paste from spreadsheet** creates several packages at once. Copy rows in your spreadsheet and paste them into the box. Columns are separated by tabs, or by semicolons if the text has no tab. Under each column say what it holds: **Name**, **Planned hours** (1:30, 1.5 or 2) or **Parent (WBS code)**, the code of a package that already exists such as 2.1; leave it empty for the top level. Tick **The first row is a header and is not used** if your rows start with column titles. The preview marks every row as correct or names the error. Up to 200 rows fit at once. All rows are created or none: nothing happens until every row is correct. After the paste, **Undo** removes exactly the new packages. It works only while nothing hangs on them: no booked time, timer or recurring booking, no milestone or dependency, and no package below them that came from elsewhere. No rate rule, surcharge rule or service report may be set for one of them either, none of them may have been edited or moved since the paste, and the paste may not be older than 24 hours (exactly 24 hours is still fine). Otherwise it says why and nothing is removed. The History of the project keeps the new packages, the paste and the undo.

Work roles: in **Edit work package** you can tick **Work roles**. Whoever holds one of those roles in the project can then book time on the package, and the time is priced by that role. Assignees you name may always book, and a package without roles is open to every member. Set the roles on each package: packages below do not inherit them. Time that was already approved does not change.

<!-- help: Projects::Project -->
## Build the team

1. Under **Team** choose the **Person** and the **Project role**.
2. Choose **Member** for people who book time. Choose **Add**.
3. Someone leaves? Choose **Remove** next to the name.

People need an account first. Your administrator invites them.

<!-- help: Timesheets::Approvals -->
## Approve time

1. Open **Approve time**. It lists submitted time in your projects, never your own.
2. For the month of one person choose the **Person** and the **Month**. The line above the table says how many entries and hours that is. The page shows up to 500 entries and says how many more there are.
3. Select entries, or use the box in the header (**Select all**).
4. All in order? Choose **Approve**.
5. Something wrong? Select the entries, type a **Reason** and choose **Return**. The person gets a notification.

Approved time never changes. Your controller books corrections.

<!-- help: ServiceReports::Reports -->
## Create a service report

1. Open **Service reports** and choose **New report**.
2. Choose the **Project** and the period with **From** and **To**. The last month is suggested.
3. Choose **Generate**. The report contains only approved time. While you choose, the window shows the report as it would print, marked **Draft** (on a narrow screen under **Preview**); nothing is stored until you choose **Generate**.
4. A message tells you if entries of the period are not approved. Approve them and generate a new report.
5. Download it as **PDF**, **XLSX** or **CSV**.

A report never changes. It carries the legal name of your company from the invoice settings, or, where none is entered, the name given when Projektrack was set up. The option **With amounts** is for the controller.

Under **Look of the report** you choose what stands in the report: person, work package, job role and service category, how the rows are grouped, the newest day first or last, and another language of your documents. Date, hours and description are always there, and with amounts the work package too, because the amounts are rounded for each package. The choice never changes a sum: hours and amounts are the same as without it. If you leave out the person, no name is in any of the files. If you tick the box to keep the choice, the next reports of this customer start with it, also those made for all projects at once and by automations. A new version of a report looks like the one before.

When two job roles of one work package have the same rate, an approved service report and an invoice made from the time can differ by one cent: the report rounds once for each work package and rate, the invoice once for each job role. The project page then keeps that cent as not invoiced. This is accepted rounding, not an error.

For all projects at once choose **All reports of a period**: **Create reports** makes one for every project with approved time that has none yet, and the buttons below download them as one ZIP.

To send the approved reports of a period to your customers, choose **Send by e-mail**. The window shows each customer with its reports and contacts. Ticked are the reports that did not go out yet, and the contacts of the last mail or those that get the invoices; change what you like. Each contact gets one mail with all ticked reports of its customer as PDF, in the language of the customer's documents. Under **Not sent** you see the reports that stay here, each with its reason, for example not approved or out of date. The list then shows when and to whom a report went. If a mail was not delivered to the mail server, the report says so and you can send it again. A sent mail cannot be recalled.

One report over several projects: under **Report for** choose **Customer, all projects**, then the customer. It has a sum for each project and one for all; amounts in different currencies are never added. With **Person, all projects** you get the time of one person with all customers. That report says **For internal use only**: it is not signed, not sent to a customer and not invoiced. An invoice is always made for one project.

Such a report holds only projects in which you may make reports. If others have time in the period, the page says how many, without their names, and the report cannot be approved. Someone with the right in all of them makes it then.


<!-- help: Projects::Projects Projects::Project -->
## Watch the budget

1. Open **Projects** and look at **Health**: **Good**, **Budget nearly used** or **Over budget**. With other rules (see below) also **Needs attention** or **Critical**, with the reason beside it.
2. Open a project to see the booked hours per work package.

The box **Plan and actual** at the top of the project adds up its work packages: approved hours of the planned ones, percent complete, and what you may see of cost, income and margin. A work package shows **Against the plan** once it is done or above its plan, for example +4:00 h (+10%); before that it shows what is left. The hour budget of the project counts booked hours, that of a contract approved ones.

<!-- help: Projects::Project -->
## Find out how a figure is made and what is missing

A figure says "not known" when something in it is missing. The project page tells you what, and who can repair it.

1. Under **Plan and actual** choose the question mark beside a figure, for example **Margin**. You read how it is counted, its parts with their amounts and the day. Example: income 10,000.00 less cost of the time 4,160.00 less bought from suppliers 300.00 is 5,540.00.
2. Choose a part with an arrow, for example the cost of the time, to see its sum by work package. **Show the single entries** is there only for who may see the values and cost of the whole company.
3. Below the figures open **What is missing**. Each line says what it is, where, and who can repair it. You see **Repair this**, or the name of the work package as a link, when you may do it yourself.

| Missing | What to do |
|---|---|
| Entries without a value or a cost | Set the hourly rate, then give the entries their value on the page of margins |
| Work packages without planned hours, planned cost or days | Open the work package and enter them. One with others below it takes them from there; a closed one is not asked |
| People without a working time | Set it under **Absences** > **Working hours (plan)**. Until then eight hours from Monday to Friday are assumed |
| Agreed price without a contract, time without a contract | Make the contract and name it in the work package |
| Invoices or expenses in another currency | They stay as they are. Take them into account by hand |

- What you may not see is not named: a figure with such a part is not there, and the list gives no rates.
- People without a working time are named only to who manages the project or absences.
- In a new project the list is open and says what to begin with. When nothing is missing it says so in one line.

<!-- help: Projects::HealthRules -->
## Say when a project turns amber or red

At first each project has one rule: amber from the share you set with **Warning from (%)**, red above the hour budget. Your company can add rules, and each project can have its own.

1. For all projects: open **Projects** > **Health of projects** (for whoever manages the settings). For one project: open it and choose **Health rules**.
2. Switch a rule **On** and give both limits. Amber comes first.
3. Save. The light changes at once; approved status reports keep theirs.

| Rule | What is counted | Example |
|---|---|---|
| Hours used | Booked hours of the hour budget | Amber from 80%, red above 100% |
| Budget of money used | Approved hours and expenses passed on, of the budget of money | Amber from 80%, red above 100% |
| Margin | What is left of the income after its cost. With an agreed price only what was invoiced counts as income | Amber below 20%, red below 10% |
| Late milestones | The open milestone that is late the longest | Amber from 3 days, red from 10 |
| Late work packages | The open work package whose end has passed the longest ago | Amber from 5 days, red from 15 |
| Cost at completion | How far the expected cost of the work packages with a planned cost is above that plan. What is spent on others is not in it (Business, module **Controlling**) | Amber above 5%, red above 15% |

- The worst rule counts, and under the light you read why, for example "Milestone Go-live is 4 days late".
- When something is missing for the margin or the cost at completion, for example the cost of an entry, the rule does not count, and the project, the list and the portfolio say so. Before there is income there is no margin either.
- The budget of money counts what is known: if that is already too much, the light turns, for example "At least 105% of the budget of money is used".
- The limit stands beside the reason, because 100% can be exactly the budget or a little more.
- A status report takes the light of all rules. Its author reads so when writing it: the customer sees "Needs attention" or "Critical".
- While a rule counts the budget of money, only who may see sales values can change that budget.
- **Warning from (%)** in the project counts only while neither the company nor the project has a rule for the hours.
- Everybody who may see the budget sees the same light. A reason about figures you may not see is called "A rule you may not see", and only who may see the figures can set such a rule.
- With the late rules a closed project is never late.

<!-- help: Controlling::EarnedValue -->
## See what a project will cost in the end

This is part of the Business edition; the module **Controlling** has to be switched on.

1. Give each work package planned hours, a planned cost, a start and an end, and keep **percent complete** up to date. Planned cost holds time, purchases and expenses that nobody passes on, because the cost so far holds all three.
2. Open the project and choose **Earned value and forecast**.
3. **Earned value** is the planned cost times percent complete. A **cost index** below 1 means the work done has cost more than planned, a **time index** below 1 that less is done than planned by today.
4. **Cost at completion** says what the project costs when it goes on like this. Without the right to see cost you see the same in hours.

Work packages without a plan stand apart and are named, and so is what is missing when a figure is not known. Only approved time counts, so with many hours still open the cost looks better than it is. A work package closed below 100 percent keeps its percent: enter 100 percent when it is done.

<!-- help: Planning::Project -->
## Plan who works how many hours, and when

This is part of the Business edition; the module **Planning** has to be switched on, and you need the right **Plan hours of people** in the project.

1. Open the project and choose **Planned hours** > **Plan hours**.
2. Choose the work package and the person, the first and the last day, and the hours: in all, or for each week.
3. Below the fields you see before you save how much is planned for the person already and what is too much, and whether it is more than the work package has. You can save it all the same.
4. **Tentative** is for work that is not certain yet. The person is told when you confirm it.

Hours in all stand on the days the person works in the period, the same on each day: 80:00 on ten days are 8:00 a day. When the person has approved leave on two of them, they are 10:00 on eight days. An absence approved later moves nothing; open the hours and save them again to spread them anew. A plan books no time, costs nothing and does not change the planned hours of the work package.

When somebody leaves, the hours after the last day stay as open work with the name crossed out, and you get a notice. They are counted evenly over the working days of the company. Choose **Give to somebody else**; what was planned until the last day stays with the person who left. Delete hours that will not be worked, also of a closed project, or they still count as planned for the person.

<!-- help: Planning::Capacity -->
## See how much time people have

1. Open **Capacity**. Each row is a person, each column a week: hours available, hours planned, and what is free or too much. Choose 12 months, a department, a project or a work role above.
2. The row **All people below** adds them up and says how many people have too much, so a good sum hides nobody. By month a person also counts when a single week has too much; the month says how many weeks have.
3. Tentative hours are drawn in another colour. Without the tick at **Count tentative hours** they are left out.

Available are the hours to work without public holidays, company days and approved absences. A request nobody decided on yet lowers nothing; who decides on it sees a mark. Why somebody is not there is never shown.

What you see of another person depends on the company: only when it shows figures of single people, and you have the right or lead the department, do you see available hours, too much and **in other projects**. Each such look is written down, and the person can see it. Otherwise you see only the hours planned in your projects, spread evenly over the working days of the company. Departments then stand as a load in steps of ten percent, measured by the hours to work as if nobody had leave.

<!-- help: Projects::Portfolio -->
## See all projects in the portfolio

1. Open **Projects** > **Portfolio**. One table shows every project you may open: customer, project lead, status, **Health**, planned and booked hours, the next open milestone and the own fields that are shown in the list. At most 200 projects are shown, in the chosen order, and the totals cover all of them; narrow the view with the status and the own-field filters.
2. Choose **Group by**: **Customer**, **Project lead** or **Status**. Each group ends with a **Total** row with the projects, the planned and booked hours and, where you may see the budget, **Budget used**.
3. Choose a column title to sort by it, and again to reverse the order. Empty values stay last.

**Health** is the one of the project page: **Budget nearly used** from the warning share of the hour budget, **Over budget** above it. **Planned hours** are the hours planned in the work packages of the project, **Booked hours** the hours booked. **Budget used** is the booked hours as a percentage of the hour budget of the project (**Budget (hours)** in the project); you see it only for projects whose budget you may see. In a group it counts the projects with an hour budget, and it shows only if you may see the budget of each of them. If a project has several project leads, the one added first is shown. The same table is available over the API as `GET /api/v1/projects/portfolio`.

<!-- help: Quotes::Quotes Quotes::Quote -->
## Write a quote

If the module **Quotes** is on, the menu shows **Quotes**.

1. Click **New quote**, choose the customer and enter a title. For somebody who is not a customer yet, choose **New recipient** and enter name, email and address. Without an order their data is erased after the time set for the module **Customers**; you are told 30 days before.
2. Click **Edit** and add the items. For **Hours** choose a role: it brings its price, the customer's own rate where one is agreed, else the general one. Lines already in the quote keep their price. Optional and alternative items are not in the total. An alternative takes the place of the last included item above it, so put it right below that item. While you type, a preview shows how the quote will print (beside the form, on narrow screens as a second step); it saves nothing. The editor is a page of its own, as for an invoice draft: **Save** and the way back stand at the top, and leaving with unsaved changes asks first.
3. Click **Save** and read what is listed under **Before sending**.
4. Click **Send** and choose the contacts or type other addresses. They get the PDF and a link to accept or decline. Copy and blind copy get the PDF only, each in a mail of their own, so nobody sees the other addresses. You can write your own subject and message. With **Create link** you can hand over a link yourself; it is shown only once. **End links** switches all links of the quote off. The quote goes out only as you saw it: when the customer's name or address, your company details, the tax or a total changed after you opened the page, nothing is sent, and the page says what changed and shows it.

Prices can also be worked on in a spreadsheet: download **Costing (XLSX)**, change quantity, cost, price or discount, save it as XLSX and choose **Read a changed costing** under **Costing**. The page shows every change with the new total before you take it over. It names lines that are only in the file or only in the quote and leaves both alone. If somebody changed the same line in the quote meanwhile, you decide for each. Do not add or remove columns; texts and sums of the file are not read. A sent quote gets a new version. You need the right to see costs.

A sent quote no longer changes. **New version** starts from it; when you send that one, the older links stop working. **Duplicate** starts a new quote with the same items, for the same or another customer.

When the customer answers by telephone or on paper, click **Enter decision**. After the acceptance click **Create project**: you get the project with a contract, the budget, a work package per service item and the agreed hourly rates.

<!-- help: Expenses::Approvals -->
## Approve expenses

Open **Expenses** > **To approve**. You see the expenses of others on the projects you lead. Open the receipt, select the expenses and click **Approve**, or enter a reason and click **Reject**. Somebody else decides on your own expenses, and only the company decides on those of other project leads.

An approved expense no longer changes. If it was approved by mistake, select it under **Approved**, enter a reason and click **Give back**. That works until an invoice holds it.

Who may approve in the company also marks approved expenses as paid back: select them under **Approved**, choose the day and click **Mark as paid back**. The day is not in the future and not before the approval. The amounts do not change. **Show** filters the list by open or paid back, and **Export CSV** saves what is shown. All shows the expenses of the month they were spent in, Paid back those paid back in the month shown, and Open every approved expense not paid back yet, from any month. You may add a reference of the payment (up to 120 characters, for example the bank reference); it is shown beside the day. The file holds the expense id, quantity, rate, who approved and when, who paid back, the receipt, the reference, and the amount and tax both in minor units and as decimals of the currency. To take the mark back, select the expenses, enter a reason and click **Undo paid back**. The undone payment stays with the expense, with its day, reference, who, when and why, and only the payment that stands counts. A paid back expense cannot be given back before the mark is taken back.

<!-- help: Work::Backlog Work::Board Work::Reports Work::ProjectSettings -->
## Plan tasks and sprints

If the module **Tasks** is on, the menu shows **Tasks**.

1. Click **New task**, choose the project and the type. An epic holds tasks, a sub-task belongs to a task.
2. Put the tasks in order under **Backlog**: drag them or use the arrows.
3. Click **New sprint**, enter start and end, and move tasks into it. **Start sprint** starts it today; a project runs one sprint at a time.
4. Under **Board** choose **Set up board**: the columns, the most tasks a column should hold, and whether it shows all open tasks (Kanban) or only the running sprint (Scrum).
5. Click **Close sprint** at the end and choose where open tasks go. **Reports** shows the burndown of each sprint and what the team gets done on average.

**Display** above the board sets what a card shows, its edge colour, wide or compact cards and rows. It stays on your device; **Share with the team** makes it what others see until they choose their own. In **Set up board** you also say how many days a finished card stays on a Kanban board. **Reports** also shows, for the last twelve weeks, how many tasks stood in each stage and how many days each finished task took. On a phone or tablet, press and hold a card, then drag it. When rows are by person, priority or parent, a card dragged into another row takes the person, priority or parent of that row. Column, row and place change together: if the workflow or your permissions refuse one part, nothing changes, the card stays where it was and the message tells why.

To change several tasks at once, select them in the list and click **Change tasks**. Every task is changed for itself; the message names those that were not changed and why.

Did somebody write a password into a task by mistake? Take it out of the task first. Then open **History** on the page of the task and choose **Remove the old text** beside the entry. This works for the title, the description and own fields, entry by entry. The entry stays, with who and when; the text is gone for good, also where other entries of the same field repeat it. Whoever may delete tasks in the project can do this. The audit log keeps that it was done. Change the password all the same: others may have seen it.

Deleted tasks and comments are removed for good after 90 days. A task with booked time keeps its number and title.

<!-- help: Work::Deleted -->
## Bring back a deleted task

**Delete** on the page of a task does not ask first, because you can take it back.

1. Just deleted? Choose **Undo** in the message that appears.
2. Later, open **Tasks** > project > **Backlog** and choose **Deleted tasks** at the bottom. The list shows who deleted each task and when.
3. Choose **Bring back** beside the task.

This works for 90 days, for everybody who may delete tasks in the project. The task returns with its number, comments, files and links. If the task above it was deleted, it stands on its own; if its sprint is closed or gone, an open task goes to the backlog. A task with tasks below it cannot be deleted. Booked hours are not touched.

<!-- help: Projects::Plan -->
## Plan over time

Open the project, then **Plan**. You see work packages, tasks and milestones as bars over time.

1. Drag a bar to move it, or its ends to change the length. You can also type the dates beside it, or use the arrow keys.
2. Select **New milestone** for a day by which something must be reached.
3. Drag the dot beside a bar onto another bar for a dependency, or select **Dependency**. A red dashed arrow means: these dates do not fit. Nothing moves by itself.
4. Select **Export** for a PDF to print or a picture.

A work package with packages below it always covers them. In **Tasks** you also find the views **Calendar** and **Timeline**.

<!-- help: Projects::History -->
## See who changed what

Open the project, then **History**. You see, newest first, when and by whom the project, its contracts and its work packages were created or changed, and which fields were changed. The history keeps the names of the fields, not their old and new values. A field you may not see, for example the money budget without the right to see it, appears as **Restricted field**. An own field of your company that you may not see is left out completely. Everyone who may open the project may open its history.

<!-- help: Projects::StatusReports -->
## Write a status report

Open the project, then **Status reports**, then **New report**. Choose the period, the health of the project and write the highlights, the risks and the next steps. Next to your text the page shows the hours booked, approved and planned and the milestones of the period. While the report is a **Draft** these figures are live and you may edit or delete it. **Approve** seals the report: the figures are written down as they are at that moment and neither the report nor its figures can be changed or deleted afterwards. To correct it, make a **New version** of the approved report, which starts as a new draft. While the report is a draft, the page also shows the hours **booked up to the end of the period** (all days up to the last day of the period, also those before it) and, in a note, how many of them were **entered after the period had closed**, with their hours: these late entries are included in the figure. An entry counts by the day it was first entered; one that was merged with another or edited keeps that day. What was **added to or taken from** such older entries after the period had ended stands in a note of its own; time moved to another work package counts as both. Changes are added up for each person, day and work package, and only the rest is named: what was put back counts as nothing, and 3:00 hours that were emptied and entered again as 4:00 count as 1:00 hour added. The job role makes no difference. For periods that ended before this was introduced, the note names the day from which changes are known. Where corrections bring the late minutes to zero or below, the note names the entries without hours. The period closes at the end of its last day in the time zone of the company. An approved report does not show them and keeps its sealed figures; make a **New version** to report late entries. The hours **up to the report date** are the totals of the project up to the time shown on the report; the hours **on the days of the period** are only those worked from the first to the last day of the period, both included. A report approved before the hours of the period were shown has only the totals up to the report date. There are no amounts of money in a status report. With the right to send, **Send by e-mail** on an approved report mails its PDF, made from the sealed figures, to contacts of the customer that have an e-mail address: choose up to five and add a short note if you wish. Nobody else can be named, a report can be sent to at most 50 addresses a day (you, at most 100 in all), and the sending is recorded without the addresses. Under the report the page shows how many mails went out and when the last one did, and says when a mail could not be sent, for example because the contact was removed in the meantime. A sent mail cannot be recalled.

Booked hours include time that is not yet approved and time returned for correction. Approved means approved on the timesheet; it is not the billable hours and not the invoiced hours, so a report is not proof for billing. Hours of the period are assigned by the day worked, not by the day of booking or approval. The totals are as of the time shown on the report, not as of the end of the period, so they do not equal the sum of the periods. Time booked, approved or corrected after the approval of a report is not in it: approve after the time of the period is approved and the month is locked, and make a new version if it changes. While a draft still has time of its period that is not approved, the page says how many entries that are and repeats it when you approve; approving is still possible.

When the administrator has switched on AI for status reports, a draft has **Suggest text** in its edit dialog. It fills the highlights, risks and next steps that are still empty from the figures, the milestones and the report before; text you wrote stays as it is, and nothing is saved until you press Save. The report goes to your customer, so always read the suggestion and correct it before you save and approve: it may be wrong or incomplete. AI is optional and each suggestion is logged.

<!-- help: Automation::Rules Automation::Rule Automation::Runs AutomationPro::Approvals AutomationPro::Approval -->
## Let rules do the work

The administrator switches on the module Automation. Open **Automation > New rule**.

1. Choose what starts the rule, for example "A task changes its status", and for which project. The whole company is for administrators.
2. Under **Only if**, write a condition in the language of the task search, such as `priority = high and assignee is empty`. Leave it empty for all. For invoices, absences and time, choose conditions from a list instead, for example "Amount (gross) is at least 5000 BAM". All must hold. Amounts are compared only in the same currency, so make one rule for each currency. Hours are those of the whole week that stand, also when it is handed in in parts.
3. Add steps: assign, change the status, set or empty fields, comment, create a task, tell somebody. Fields the company added are offered too; one that a project does not use is left out and named in the log. Words like `{{task.key}}` fill themselves in. A step cannot set the due date before the start; the rule is not saved until the two fit. A comment written by a rule names the rule.
4. **Try it** shows what the rule would do, without doing it. Choose something that happened in the last 30 days, or type the values yourself. For every condition it says what was asked, what the value was and whether it holds. **Last 30 days** says how often the rule would have run and how many mails it would have sent. Only what you may see is offered, and what happened before the update is not there. The values told with the event are those of then; a task is searched as it is today.
5. Save, then switch it on.

A rule may do only what its owner may do. Whoever saves it or switches it on becomes the owner. The log below the rule shows every run. A rule that runs too often is paused and you get a notice. When the rules of the whole company run more than 10,000 times in a day, they stand still until there are fewer; the rules stay on and administrators get a notice. A title that a rule wrote with words of AI is sent to nobody outside until you have changed the title or somebody has approved it. A run that waits goes on with the rights of who owned the rule when it began.

Quotes can start rules too: sent, accepted, declined, three days before the last day without an answer, and ended without an answer. Conditions are the net amount and the customer. Two templates are ready: **Ask after a quote before it ends** and **Tell the project lead when a quote is accepted**. When a rule did not run, its log says which condition did not hold and what the value was.

Projects start rules when they are created, put on hold, taken up again or closed; conditions are the customer and the kind of billing. In the step **Create a task**, choose **The project it happened in** to put the task into that project. The template **Create the first tasks of a new project** does this. When a task changes, your own fields can start a rule as well.

Rules also start when an invoice draft is made or an invoice is cancelled, when an absence is refused or cancelled, and when time is approved or sent back. The kind of an absence and the reason for a no are never told. Time that is decided on together counts as one event for each person, with all of its hours.

Three conditions can be asked of every rule: **When it happened** (days, hours, public holidays), **Role of who did it**, and **Contract of the project**. The time and the holidays of the company count, and what matters is when it happened, not when the rule runs. A trial and the log say only whether the role is one of those you chose, not which role a colleague has. For the night, choose **is outside** the hours of the day.

**What rules did**, a button on the page of the rules, shows the runs of all rules whose log you may read, newest first. Filter by result, days, rule or record, for example `PORT-12`. The history of a task links to the run that changed it. Where a step was about something you may not see, or that is gone, the page says only that a step ran. A run shows as the rule was then: runs from the time when a rule belonged to another project, or asked something you may not know, are left out. Runs are kept for 90 days, skipped ones for 7. Runs from before the update are not found by record.

Rules that start "By hand" appear as a button in the task.

**Advanced automation** (Business) adds rules on a schedule, if/else, waits, approvals, e-mails and other systems. On the page of a new rule, start from a template: it fills in the rule, you choose the person or project that is missing. The steps **Send an e-mail** and **Send to another system** need a right of their own. If they are not offered to you, ask your administrator.

With **Advanced automation**, the step **Keep a value for later steps** holds a short text for the steps after it, also over a wait: give it a name, for example `order`, and write `{{kept.order}}` where you need it. The log says only that something was kept, not what. A value with words of AI in it goes out of the company only after somebody approved exactly these words. An answer to an approval can start a rule of its own: approved, refused or not answered in time. The rule learns the subject and the outcome, never the comment, and the subject only when its owner may see what the first rule was about.

With **Advanced automation** and the module Quotes, the step **Draft a quote** makes a draft for a customer with one line: text, quantity and price. It takes the tax and the texts of the company like a quote you start yourself. The owner of the rule must be allowed to create quotes. Nothing is sent: a person opens the draft, checks it and sends it.

If a rule asks you for an approval, you get a notice and see it on the dashboard. Open **Approvals**, then approve, or refuse with a reason. The page shows everybody who is asked the texts that go out after a yes, with receivers and prices; they are sent as they stand there, also when somebody changes the task in the meantime. An approval is not a check by a second person: the owner of the rule can be asked too, but not about an answer of AI where somebody else is asked as well. No answer in time counts as no. A question goes away a year after the answer; the audit log keeps what was decided. 
An approval can ask in up to five steps, one after the other: in the step **Ask for an approval** choose **Add another** under the further steps, and give each its people and its days. In one step, one yes is enough or everybody has to agree. Nobody is asked before it is their turn; a no ends everything. **Show all steps** shows who said what and who comes after. When something that would be sent is changed in the meantime, an approval in several steps begins anew with the first, and those already asked read why. After ten beginnings it stops: start the rule again when the texts are final. Whoever set the rule off is not asked about their own request; when a step names nobody else, the rule stops. They see the question, the outcome and the reasons, but not the text that is sent after a yes. A deputy whom a step names answers only for themselves. The task itself shows only **Waiting for approval**, without names.

A step can also ask the customer: under **Who is asked** choose **Contacts of the customer** and write the question exactly as they will read it. Without an address it goes to who sent the request; other addresses must be contacts of the customer of the request, or of the project of the task. A private request is asked about only with the person who sent it. Each contact gets an e-mail with a link of their own, and who has an account of the customer portal finds the question on the first page there too. They see only this text, not the other steps, names or notes. Opening the link decides nothing. Behind it they enter their name and choose **Yes**, or **No** with a reason; the page says that it cannot check who they are. The answer is kept with name, time and exactly the text that was shown, and never changes. After a year the approval is deleted with it; the audit log keeps the decision. When the data of the contact is removed, name, address and comment go and the decision stays. When the text is changed before the answer, the customer is asked anew. When the contact is removed, gets another address or loses the access to the portal, the link ends and the owner of the rule is told, also when the e-mail could not be sent. Asking a customer needs the same right as sending an e-mail, and words written by AI reach the customer only after people of the company approved them in a step before. The same is true for a web address that comes in with a filled-in word, such as the title of a request.

<!-- help: Product::Products Product::Product -->
## Plan a product over several projects

A **product** (Business edition) gathers the projects of all teams that build it. Open **Products**.

1. Choose **Create product**. Give it a name, a short key for lists, the person who is responsible, and its projects. You are proposed as responsible.
2. A project works for one product. If it already works for another, the page names that product.
3. **Choose projects** on the page of the product changes them later. Projects you may not open are not named; they stay in the product when you save.
4. **Close product** keeps everything readable and lets nobody change it. The projects and tasks go on as they are. **Open again** takes it back.

Everybody with the right "View products" sees every product. Of its projects each person reads only those they may open.

**What a product counts in**: under **Edit product** choose points, sizes XS to XL, hours or the number of tasks. All sums of the product use it. A change changes no task, and points never become hours. The company sets how many points a size counts, under Settings. Where a product counts in sizes, its tasks have a field **Size**. A sum says from how many tasks it comes; **Show those without an estimate** lists the others.

<!-- help: Product::Goals -->
## Write goals and see progress nobody types

Open a product, then **Goals**. A goal says what the product is to reach.

1. Choose **Write a goal**: title, why, period and the person who is responsible. A goal can stand below another one; there are two levels.
2. In an initiative choose the **Goal** it serves.
3. The progress is the work done of all work of these initiatives, and of the goals below. Nobody types it. "No work yet" means that there is nothing to count, not 0 percent. Dropped initiatives do not count. A dropped goal does not count in the goal above it.
4. **Close goal** says how it ended: reached, not reached or dropped, with one sentence why. The progress of that day is kept, and later changes to tasks do not change it. **Open again** counts anew. Correcting how it ended keeps the progress of the day it was closed.

<!-- help: Product::Initiatives Product::Initiative -->
## Gather epics of several teams under an initiative

An **epic** holds tasks of one project. An **initiative** is a large plan with epics and single tasks of several projects. Open a product, then **Initiatives**.

1. Choose **Create initiative** and give it a title, start, end and the person who is responsible.
2. Choose **Add epics and tasks**. An epic counts with all its tasks, so a task of it cannot be added a second time.
3. A task or epic is in one initiative at most. If it is in another one already, you are asked whether to move it. A task that gets an epic of another initiative moves there with it.
4. The page shows how much of the work is done, and beside the planned days the first and the last day of the tasks. It says when the work goes on after the planned end.
5. A deleted initiative can be brought back for 90 days. Its epics and tasks stay in any case.

The page of an epic or a task shows the initiative it belongs to.

<!-- help: Product::Roadmap -->
## Show the plan as a roadmap

Open a product, then **Roadmap**. The page **Products** has the roadmap of all products.

1. **Line of time** shows initiatives as bars and releases as marks, by month or by quarter. Move or stretch a bar with the mouse. With the keyboard: put the focus on a bar, press an arrow key to move it by a month (with Shift only its end), then Enter to keep it or Escape to take it back. **Change days** opens the same as a form.
2. Initiatives without days stand in the list **Without days**. **Set days** puts them on the line of time.
3. **Now, next, later** shows a direction without promising days. Move a card with the mouse, with a finger, or with **Move**. Choose lanes by goal, product, team or person. An initiative of two teams stands in both lanes and counts once in the number above.
4. The column is set by hand. When the days say something else, the card says so, and nothing is moved by itself.
5. Filters and the look of the page can be kept under **Saved views**, for you or for all.

<!-- help: Product::RoadmapShares -->
## Share the roadmap with a customer

Open the roadmap and press **Share**. The button is there only for people who may share roadmaps.

1. Tick the entries that may be shown outside. At first none is. The mark counts at once, also for links that are out already. From then on only people who may share roadmaps can change what is read there: title, days, state, column and goal. Anybody who may manage products can still take the entry away.
2. Choose what is shown besides the title: dates by quarter or by day, state, product, goal. At first nothing of it is on.
3. The preview is the page of the customer, word for word. It never says that there are other entries.
4. Enter who it is for, how many days the link holds and, if you want, a password. **Make link** shows the address once: copy it and send it.

Below you see every link with its last visit and can withdraw it. Withdrawing and unticking work also when the license has ended. A link also ends when the account of the person who made it is closed.

<!-- help: Product::Backlog Product::Order -->
## Order one backlog over all projects of a product

Open a product, then **Backlog**. It shows the open tasks of all its projects in one order.

1. Drag a task to another place, or choose **Move**: one place up or down, to the top, to the end, or to a place by number. The order inside each project stays as it is.
2. Say how far a task is refined: **New**, **In discussion** or **Ready**. Under **Edit product** you choose what a task needs before it is ready: a description, a checklist with acceptance criteria, an estimate. Without it the task stays as it was, and the page says what is missing.
3. Filter by project and by state to see what is ready to begin.
4. Who may order the tasks of a project can take over the order of the product, here under **Order in the projects** or in the backlog of the project. You see the old and the new places first. On the same day it can be undone.

Tasks of projects you cannot open are not shown.

<!-- help: Product::Releases Product::Release -->
## Plan a release and put tasks into it

Open a product, then **Releases**.

1. Choose **Plan a release**. Give the name, the version, the start and the planned day.
2. On the page of the release choose **Add tasks**. Find tasks and epics by key or by words of the title. An epic brings all its tasks that have no release of their own.
3. You can also set **Release** in a task, or for many tasks at once in the task list. A task is in one release at most.
4. To take tasks out, tick them and choose **Take out of the release**.
5. **Drop release** asks where the open tasks go: to another release or to the backlog. What is done stays, and no task is deleted.

Whoever may change a task may put it into a release. Its dates are changed only by those who may manage products. Every change stands in the history of the task and of the release. A project leaves a product only when none of its tasks is in an open release or an initiative.

The figures count tasks of the projects you may open. If your company shows whole figures, the page says when work in other projects is counted too.

**The release is out**: choose **Release**, enter the real day (today or earlier) and say where the open tasks go. The page keeps how much was done of all that was planned, and how many days it was later or earlier. Later changes to tasks do not change that. By mistake? On the same day **Take back** opens the release again, with or without the tasks that were moved, as long as no notes are published.

**Work day by day**: the page of a release shows all work and the work done for each day, so new work is seen and not only finished work. **What is left** turns the picture round, **Table** shows the numbers. After two weeks of finished work the page estimates an end from the pace of the last four weeks. When the release is out, the picture stays as it was that day. If you enter an earlier day, it ends on that day. The pace counts only what was finished in these weeks. Without an estimate for the open tasks there is no estimated end. With more than 5,000 tasks the days are not drawn; the figures stay complete.

**Work and time of the team**: while a release is still to come, its page compares the open work with the time the team has.

- A product that counts in **hours** shows the hours of the people in its projects until the planned day, and how many are too much or left over. Working times, public holidays and approved absences are in it. Not in it is work for other projects.
- **Set the time** says how much of their time each person has for this release. 0 means that the person does not work on it.
- A product that counts in **points** or **tasks** shows how many sprints are needed at the pace of the last three, and how many are left.
- Open tasks without an estimate are named and are in no figure. As long as there are some, the page never says that it fits.
- Absences count as the average of the whole team, so nobody learns here who is away. With fewer than two people besides you there is no figure.

<!-- help: Product::Notes -->
## Write the notes of a release

Open a release, then **Notes**.

1. **Make a draft** puts the titles of finished tasks into groups: new, better, repaired. Keys, names of people, open tasks and tasks with the label "internal" are not in it. The company can choose another label in Settings.
2. Make the sentences good and **Save draft**. If you make a draft again later, your text stays and what is new stands beside it. Read the draft before you publish: a title can say something that is not for customers. If somebody else saved the draft meanwhile, yours is not saved and theirs stays.
3. Write the text for each language of the company. **Publish** names the ones that are missing; you can publish without them.
4. A published version is kept as it is. A correction becomes version 2, and both can be read.

Where AI is switched on, **Make sentences** proposes a text. It is used only when you take it, and nothing is published by itself. Who may only see the product reads published notes and no draft.

<!-- help: Product::Ideas Product::Idea -->
## Collect ideas and vote

Open a product, then **Ideas**.

1. **Suggest an idea** needs a title only. While you type, ideas that sound alike are shown: vote for one of them if it says the same.
2. The button with the arrow is your vote. Press it again to take it back. Everybody has one vote, and whoever suggests an idea has voted for it.
3. If a customer asked, name the customer and the contact. Nothing is sent to them. Who may not see customers reads only how many asked.
4. Files such as a sketch can be added on the page of the idea.

Whoever may decide about ideas sets the state: new, considered, planned, done or declined. Until then the author can change the text.

**Answer an idea**: open it and press **Decide**. Choose the state and write the answer; an idea that is declined needs one. The window shows who hears of it: people of the company get a notice, and contacts who asked get a mail in the language of their customer. Untick a contact who should not get one. The mail holds the title, the state and the answer, nothing else.

The **internal note** is a second field. Only those who decide about ideas read it, and it is in no mail. When an idea is done, the published notes of a release can be taken as the answer.

**Ideas from customers**: with the **Service desk** module, contacts of your customers can send ideas for a product in the portal. Press **Ideas from customers** on the page of the ideas and switch it on for the product. This takes the right to decide on ideas.

- What is what: an **idea** is a wish for the product. Something that does not work, or a question, is a **request** and belongs to the service desk. The portal says this to customers too.
- An idea from the portal shows its customer beside it, to everybody who may see customers. Everybody of this customer with access to the portal reads its text, state and answer. Nobody changes the words of a customer.
- Naming a customer on an idea of your team shows them nothing.
- **Show to all customers** on the page of an idea: write a title for outside. All customers in the portal then read this title, the state and the answer, and can support the idea. They never read the text, the files, the internal note or who asked. The window shows what they read; look for names that are not for others.
- Whether customers see the number of votes is set for each product. Without it, they see only their own.
- Customers read a new state and answer in the portal as soon as you save. A contact who only voted is offered for the mail and not ticked. When you end the access of a contact, their ideas and votes stay, and no mail goes to them any more.
- One account can send 10 ideas within an hour.

**Make it work**: turns an idea into an epic, a task or an initiative. Title and text are taken over, and you can change them first. **Link work** points to a task that is there already. The idea and the work then show each other: the task says from which idea it is and how many votes that has, never which customer asked. The state of the idea changes only when you tick the box.

<!-- help: ServiceDesk::TargetReport -->
## Show a customer how many targets were met

Open **Service desk** > **Targets met**. It is part of the Business edition. The page answers one question: how often did you keep to the time you promised? **Service times** is where that time is set; this page only counts.

1. Choose the days, for example those of last month. Each customer and contract has a row, of the projects you see.
2. "38 of 40, 95.0 %" means: 40 first replies were counted, 38 of them came in time. A request that is still open and whose time has run out counts as late. One that still has time counts nowhere yet.
3. A target counts on the day it was met or on the day its time ran out. Each request is judged by the target it began with, also when the targets were changed since. Another priority changes the target only while it is not missed. A request that was solved without a reply counts among the solutions, not among the first replies. A request a rule closed because nobody answered counts as solved on that day, and what a rule wrote is no first reply.
4. Of fewer than 10 there is no percentage: it would say more than is known.
5. **2 late** lists these requests: by how much, and why their time stood still. "0:00 hours of service" means that the reply came after closing time.
6. **As a file** gives the same numbers for a spreadsheet, with the time zone and the day it was made. Opening a request again or moving it to another contract also changes earlier months. Keep the file you sent.

There are no figures by person, on purpose.

<!-- help: ServiceDesk::RatingReport -->
## See how satisfied customers are

Open **Service desk** > **Satisfaction**. It is part of the Business edition. The page shows what contacts answered when they were asked about a closed request. An administrator turns the question on in the **Portal settings**.

1. Choose the days, for example those of last month. "85 % satisfied, 20 of 50 answered" means: 50 questions went out, 20 people answered, and 17 of them chose 4 or 5 of 5.
2. Below stand the same numbers for each customer and each kind of request, and for each month if you chose more than one. Choose a name to see only this one.
3. The list begins with who is least satisfied, with the comment. The number leads to the request.
4. A question counts in the month in which the request was closed. If somebody changes the answer, only the last one counts. A question whose mail did not arrive does not count. A past month can still change: answers can be given or changed for 14 days after the question.
5. Of fewer than 10 answers there is no percentage: it would say more than is known.
6. **As a file** gives the numbers for a spreadsheet, without the comments.

You see the customers of the projects you see. There are no figures by person, on purpose: a rating is about the request, not about who worked on it.
