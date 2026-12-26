# From the first customer to the first invoice

You add a customer, work an hour for them and send the invoice. It takes about a quarter of an hour. Trying it out with invented names? Then stop after the preview in step 8 and discard the draft: an issued invoice has a real number and stays.

You need the rights of an administrator, a colleague who approves your time, and the data of your company in the settings of the invoices.

## 1. Add the customer

1. Open **{crm:title}** and choose **{crm:new}**.
2. Enter **{crm:field.name}** and the address under **{crm:section.billing}**.
3. Under **{crm:section.tax}** choose the **{crm:field.tax_status}**. The sentence below says how an invoice would be taxed. A business in Bosnia and Herzegovina also needs its VAT or tax number (JIB).
4. Choose **{crm:save}**.

## 2. Create the project

1. Open **{projects:title}** and choose **{projects:new}**.
2. Enter a **{projects:field.name}** and choose your customer under **{projects:field.company}**.
3. Choose **{projects:save}**. The page of the project opens, and you lead it.

## 3. Say what there is to do

1. On the page of the project choose **{projects:new_package}**.
2. Enter a **{projects:field.name}**, for example "Consulting", and choose **{projects:save}**.

Time is booked on work packages, so every project needs at least one.

## 4. Set the price of an hour

1. Open **{rates:title}** and choose **{rates:new}**.
2. As **{rates:field.kind}** take **{rates:kind.sales}**, and under **{rates:field.scope}** choose **{rates:scope.company}** and your customer.
3. Enter **{rates:field.rate}** and the day it starts, then choose **{rates:save}**.

## 5. Book an hour

1. Open **{timesheets:title}**. A row is a work package, a column is a day.
2. Click the field of today in the row of your project and type `1`. It is saved when you leave the field.
3. Write what you did into **{timesheets:note}** below the table.

## 6. Submit and approve

1. Choose **{timesheets:submit}**.
2. Nobody approves their own time. Ask a colleague who may approve to open **{timesheets:approvals.title}**, tick the entry and choose **{timesheets:approvals.approve}**.

Only approved time reaches an invoice. You work alone? Then write the hour as a line of a free invoice: **{invoices:new_kind.free}** in the next step.

## 7. Make the invoice from the time

1. Open **{invoices:title}**, choose **{invoices:new}** and then **{invoices:new_kind.time}**.
2. Choose the project and the period, then **{invoices:create}**.
3. The draft shows the hour, the price, the tax and the reason for the tax.

## 8. Check and issue

1. Choose **{invoices:draft.preview}** and read the invoice as your customer will see it.
2. In Bosnia and Herzegovina choose **{invoices:fiscal}** and enter the number of the receipt.
3. Choose **{invoices:finalize}**. You confirm with the code of your app. The invoice gets its number and does not change any more.

## 9. Send it and note the payment

1. Choose **{invoices:send.title}**, or hand the PDF over yourself.
2. When the money is there, choose **{invoices:pay}** and enter the amount. The invoice is paid.
