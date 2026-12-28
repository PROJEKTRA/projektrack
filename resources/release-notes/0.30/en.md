# Release notes 0.30.0 „Đurđevak“

Status: finished on 28.12.2026, not yet published.

0.30 is about saying what you want instead of looking for the form. It is named after the lily of the valley, small and easy to find once you know its scent.

## What is new in 0.30

| Area      | Content                                                                                                                                                                                                                       |
| --------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Assistant | On every page with a button or Ctrl and J (Business edition, with AI). You type what you want and get filled forms: tasks, customers, projects, time, expenses, absences, drafts of quotes and invoices, also several at once |
| Documents | Give the assistant a contract, a request, a receipt or a list. You see the text before it is sent, and under each value where it stands in the document                                                                       |
| Company   | Name, address, tax numbers and bank account of your own company from an old invoice or a letterhead, filled in on the page of the settings; the first setup opens it                                                          |
| Photos    | A receipt from the phone, where your company allows pictures and has a model that reads them                                                                                                                                  |
| Receipts  | A photo taken upright on a phone no longer lies on its side                                                                                                                                                                   |

## Before you update

- Make a backup first. Issued documents and approved time stay as they are.
- **Assistant:** it was the command window. Who had it set up keeps it for typed commands. Documents and pictures are off until an administrator allows each under **Admin** > **AI**.
- **What is sent:** of a document only the text you leave in, of a photo the picture itself with everything on it. Check whether your agreement with the AI provider covers that.
- **Without AI** nothing changes: every form has its page.
- **Photos already stored** as receipts stay as they are. Give one again if it lies on its side.
- **Connected apps** can no longer add or remove a connection for rules or delete a prospect over the API: the page asks a person to confirm that, so an own token of a person is needed.
- **CSV for bookkeeping:** negative amounts such as -119.00 stand as numbers, without an apostrophe before them. If your import takes the apostrophe away, that is no longer needed.
- **Mailbox for supplier invoices:** reading takes at most 256 MB of memory for each company, and a file that cannot be read is no longer left on the server. `php artisan projektrack:files:orphans` finds files that were left there before.
- If you come from 0.16, also read the notes of 0.17 to 0.29 below: this update holds all of them.
