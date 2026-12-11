# Quick start: employee

Book your week and submit it. You need an account and a place in the team of a project.

## Set your password

1. Open the link in the mail with the subject "Reset your password". It is valid for 60 minutes.
2. Enter a long password twice and choose **Reset password**.
3. Choose **Log in** with your email address and password.
4. Link expired? Choose **Forgot your password?** on the sign-in page and request a new one.

## Turn on two-factor sign-in

1. Open the menu with your name, then **Settings** > **Security**.
2. Confirm with your password if you are asked.
3. Enter your password and choose **Enable 2FA**.
4. Scan the QR code with your authenticator app, or copy the setup key. Choose **Continue**.
5. Enter the 6-digit code and choose **Confirm**.
6. Save the **2FA recovery codes** in a password manager. They are shown only once.

New phone? Open **Settings** > **Security**, enter a code of the old app or a recovery code under **New phone**, choose **Set up new app** and scan the QR code with the new phone. The old app works until you confirm the new one. Then save the new recovery codes; the old ones no longer work.

Each recovery code works once. Signing in, opening **Security** and starting the change take one each, so keep at least three.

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

## Use the timer

1. Choose a **Work package** above the table, then **Start timer**.
2. Add a **Description** when you are done and choose **Stop and book**. Whole minutes are added to the cell of the day.
3. Over midnight, each day gets its part.
4. Started by mistake? Choose **Discard**. Nothing is booked.
5. Forgot to stop? Enter **Stopped at** before **Stop and book**. Only the time up to then is booked.

## Recurring bookings

For time that comes back every week, for example a daily meeting, open **Recurring bookings** in your week and click **New recurring booking**. Choose the work package, the days and the hours.

Projektrack proposes these days, but books nothing by itself. Select the right ones under **To confirm** and click **Book selected**. With **Do not book** a proposal disappears. Holidays, absences and locked months are left out.

Under **What you worked on**, the day view lists tasks you changed or commented on that day without booked time. **Take over** puts the task into the description; you enter the hours.

## Submit

1. Check the week. Use **Previous week**, **This week** and **Next week** to move.
2. Choose **Submit week**.
3. Submitted and approved time is shown in grey below the cell. You can no longer change it.

## Returned entries

1. You get a notification with the reason. The cell has a red border.
2. Click the cell. Below the table you see **Returned:** and the reason.
3. Correct the time or the **Description**.
4. Choose **Submit week** again.

Approved time wrong? Tell your controller, who books a correction.

## Absences

If the module **Absences** is on, the menu shows **Absences**.

1. Click **New absence**, choose the type, the first and the last day and, if you like, a deputy. The form shows who of your projects is away as well, and milestones and sprints in these days.
2. Click **Send the request**. Weekends, public holidays and company days off are not counted.
3. You are told about the decision. You can cancel until the absence begins.

Only you and authorized people see the type. Others see "Absent" in the team calendar. A whole approved day off takes no time booking; public holidays are shown, but block nothing.

**Working time** shows your agreed hours, what you booked and your overtime up to yesterday. To use overtime, ask for an absence of the type **Time off for overtime**.

## Enter expenses

If the module **Expenses** is on, the menu shows **Expenses**.

1. Click **New expense** and choose the type, the day and the project.
2. For mileage and per diems enter the kilometers or days. For everything else enter the amount you paid, and the value added tax of your own country if the receipt shows it. Leave the tax empty for receipts from other countries.
3. Add a photo or PDF of the receipt and click **Save**.
4. Select the expenses and click **Hand in**.

Until you hand an expense in, only you see it. If it comes back, you read the reason in the list, correct it and hand it in again. An expense that was approved once can be corrected but not deleted.

## Work on tasks

If the module **Tasks** is on, **Tasks** lists those of your projects. Choose **Me** under **Assignee** to see your own.

1. Open a task. **Take it** makes an unassigned task yours.
2. Choose the next step under **Status**, or drag the card on the **Board**. If something is missing, the page names it.
3. Write a comment. **@Name Surname** tells a member of the project. Attach files under **Files**.

You hear of changes to tasks you work on, created or commented. **Stop watching** ends that for one task; under **Settings** > **Notifications** you choose how you are told.

If your company books time, the task has a section **Time**: enter the day and the hours and click **Book time**. The time goes into your timesheet, on the work package of the task. You submit it there with the rest of the week. **Remove** takes it back as long as it was not submitted.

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

**Keep this filter** saves the query, for you or for everybody in the company. Everybody sees only the tasks they may see. **Put on the dashboard** shows the number of tasks there. **Save as Excel file** or **Save as CSV** writes the list into a file, 10,000 tasks at most.

Keys: **/** goes to the search, **c** creates a task, **j** and **k** move through the list, **x** selects a task and **?** shows all keys. There you can also switch them off.
