# E25: Pages for our own knowledge, and moving projects in

Format and Definition of Done as in `E02-owner-requests-21-12-2026.md`; what holds for every story stands in `E12-documents-money-0.27.md` ("Holds for every story"). The code was read on 31.12.2026. Nothing here is built yet.

Request of the owner, 31.12.2026: run the projects of our own company in this program instead of the present external tool, and keep the internal documentation here. The plan is to be narrow: small releases that are of use at once. The older dates of this theme (PRD "1.3", 30.09.2027) no longer count; it comes right after the next release.

Requirements: PRD-KB-01, PRD-KB-02, parts of PRD-KB-04 and PRD-KB-05, part of PRD-INT-04, BL-088.

**How we know that it works**

- A person writes a first page with a heading, a list and a picture in less than 3 minutes, without reading a guide.
- A page is found by a word in its text, from every page of the program, in 3 interactions.
- All open projects of the company stand here with tasks, comments and files, the numbers of the report agree with the file, and nobody got a mail.
- One month later nobody has opened the old tool to work in it.

## What exists

Only what was seen in the code.

**For pages**

- **Markdown becomes HTML on the server** with `Str::markdown(..., ['html_input' => 'escape', 'allow_unsafe_links' => false])`: `app/Http/Controllers/AboutController.php`, `app/Help/HelpLibrary.php`, `app/Http/Controllers/Admin/UpdateController.php`. It is used only for texts that ship with the program or a signed release, never for texts of users.
- **There is no editor for rich text or Markdown.** `package.json` holds no such library. `resources/js/components/EditorLayout.vue` and `EditorPanes.vue` are a frame for documents: a bar, the fields and a preview beside them from 1024 px, two steps below that, and a question before typed text is lost. `modules/Work/resources/js/components/TextArea.vue` is a plain text field with a choice of names after "@". Descriptions and comments of tasks are shown as plain text (`modules/Work/resources/js/pages/Task.vue`).
- **Files.** `app/Files/FileStore.php` checks type, ending, size, quota and malware, writes images anew and keeps everything outside the web root. Its signed links last 5 minutes and belong to one person, and `canRead()` allows only who uploaded the file; a task therefore reads its files by a route of its own (`IssueController`).
- **Search.** A module adds itself with a `SearchSource` (`app/Search`). `modules/Work/Domain/IssueSearchSource.php` finds tasks by title and number, not by their text.
- **Rights.** `modules/Work/Domain/Access.php`: what a person may not see answers 404. A right given for the whole company opens every project.
- **Two people at once** (`lock_version`), **a text taken out of the history for good** (`Issues::emptyEvent()`), **90 days in the bin** (`Issues::KEEP_DELETED_DAYS`): `modules/Work/Domain/Issues.php`.
- **PDF** without a service outside: `app/Documents/Pdf.php`; preview in a window: `resources/js/components/PdfPreview.vue`.

**For moving projects in**

- **Import of clients** with a choice of columns, a check that saves nothing and a report: `modules/Crm/Http/CompanyImport.php`, `modules/Crm/Http/CompanyImportController.php`, `modules/Crm/resources/js/components/ImportDialog.vue`. It runs while the person waits, takes 500 rows and 2 MB, leaves out what is known, and cannot be taken back.
- **Reading of tables**: `app/Support/TableFile.php` for CSV and XLSX. Nothing reads a list from JSON.
- **Records made without telling anybody**: `modules/Work/Domain/SampleTasks.php` writes tasks directly, `Projects::create(..., sample: true)` starts no rule. `app/Samples/Samples.php` remembers what it made and removes it, unless something of the company hangs on it.
- **The usual way does tell people**: `Issues::create()` and `Issues::comment()` send notices, read "@Name" out of the text and start rules. They cannot be used for an import as they are.

Missing: a module for pages, a place for texts of users shown as HTML, a record of imports. `import_jobs` and the tables for pages are planned in `docs/architecture/data-model.md` and do not exist in the code.

## Before the code

1. **Decision record: what a page is kept as.** Proposal: Markdown as text, turned into HTML on the server at each display. It needs no library on the server, can be compared line by line, searched, exported and imported, and no HTML is ever stored. The data model plans the JSON of an editor instead, and ADR-0001 names a library that was never installed; both are corrected by this record. A visual editor can come later and still save Markdown.
2. **One component shows HTML made from words of users.** The security baseline names `SafeHtml.vue`; it does not exist, and six places in four files use `v-html` with an exception. Pages use exactly one component, and a check in the lint keeps others out.
3. **Rights per space, not per page.** S-1701 (rights for a single board or page) waits for a decision of the owner and is not needed here.
    - The space of a project follows the project: `wiki.view` and `wiki.edit` are rights in a project, as `work.view` is.
    - A space of the company has its own list: everybody who works here, or chosen people and roles, each with "reads" or "writes". It is not opened by `wiki.view`, because that right, given for the whole company, would open the pages of every project too.
    - `wiki.spaces.manage` makes spaces and changes the list. Accounts of the portal and of services never read a page.
4. **Two modules**, as `docs/architecture/modules.md` plans them: `wiki` (entry "Pages" in the menu, tab "Pages" in a project) and `imports`. Each reaches projects and tasks by contracts. Where a module is off, nothing of it is shown and its data stays.
5. **Threat models** before S-2128 (texts and links), S-2130 (files) and S-2136 (files of strangers).
6. **A real export of the present tool is looked at by the owner on his own computer.** It decides which columns S-2136 has to know. No real file, name or text comes into the repository, the tests or a screenshot; the tests use an invented file of the same shape.

## Stories

Size: S is up to one day (8 ideal hours), M up to two days (16), L up to four days (32) for one developer, with tests and review fixes.

| Story  | What a person can do                                                | Priority | Size | Edition   | Security | Finance |
| ------ | ------------------------------------------------------------------- | -------- | ---- | --------- | -------- | ------- |
| S-2127 | Keep pages of the company and of a project apart, and say who reads | Must     | M    | Community | yes      | no      |
| S-2128 | Write a page and read it in a clear form                            | Must     | L    | Community | yes      | no      |
| S-2129 | Put pages in order, move them, delete and bring back                | Must     | M    | Community | yes      | no      |
| S-2130 | Put pictures and files on a page                                    | Must     | M    | Community | yes      | no      |
| S-2131 | Link to pages, tasks and projects                                   | Must     | M    | Community | yes      | no      |
| S-2132 | See what changed and bring an older version back                    | Must     | M    | Community | yes      | no      |
| S-2133 | Find a page by its words                                            | Must     | M    | Community | yes      | no      |
| S-2134 | Print a page or save it as PDF                                      | Should   | S    | Community | yes      | no      |
| S-2135 | Bring in Markdown and HTML files                                    | Should   | M    | Community | yes      | no      |
| S-2136 | Read a file from another tool and see what would come of it         | Must     | L    | Community | yes      | no      |
| S-2137 | Bring in projects, tasks and milestones without disturbing anybody  | Must     | L    | Community | yes      | yes     |
| S-2138 | Keep comments with their author and day                             | Must     | M    | Community | yes      | no      |
| S-2139 | Bring in the files of the tasks                                     | Should   | M    | Community | yes      | no      |
| S-2140 | Run it again without doubles, and take it back                      | Must     | M    | Community | yes      | no      |

14 stories: 11 Must, 3 Should. By these sizes at most 19 days for the first part and 14 for the second, for one developer, without the tests before the release. S-2141 to S-2149 are free.

Order: S-2127, S-2128, S-2129, S-2132, S-2130, S-2133, S-2131, S-2134, S-2135; then S-2136, S-2137, S-2140, S-2138, S-2139.

**Dependency.** A project needs a client today (`ProjectInput`, `company_id`). Internal projects therefore need "projects without a client", which BL-088 names as the theme before this one. It has to be there before S-2137 (question 3).

## Rules for all of them

1. Every action has an endpoint below `api/v1/pages` or `api/v1/imports` with a scope of its own, and it calls the same code as the page.
2. A page, a file of it or an import somebody may not see answers 404, on the page, by API, in the search, in counts and in links.
3. Text of a page is never carried out: no HTML, no script, no form, nothing loaded from another server.
4. Export and anonymization of a person cover pages, versions and imports (`PersonalRecords`). The text of a page belongs to the company and stays; the name of its author goes.
5. Reading and writing work at 768 and 1024 px, upright and sideways, by keyboard and from right to left. Each paragraph finds its own direction; code always runs from left to right.
6. The guide "What is what" gets "What is a page?", the page gets its box, the glossary the words "page" and "import" (E22). A page is knowledge that stays; a task is work that ends; a file is something made elsewhere.
7. Booking time (3 interactions) and the service report (1 click) are not touched.

---

# First part: pages

## S-2127 Keep pages of the company and of a project apart, and say who reads

Persona: Selma, who owns a company of eight people.

User story: As the owner, I want one place for what everybody should know and one for each project, so that nobody asks where something is written, and the wrong people do not read it.

What exists: `Access.php` for rights in projects; project roles with rights from `module.json`.

New: the module `wiki`, spaces and the entry "Pages". A project gets its space with its first page, so there are no empty ones. A space of the company has a name, a line of description and its list of readers and writers; it starts with "everybody reads, I write". The list of spaces shows only those the person may read.

```gherkin
Scenario: A space for everybody
  When Selma makes the space "Handbook" and keeps the list as it starts
  Then every colleague reads it, and only Selma writes in it

Scenario: A space for a few
  Given the space "Salaries" is for Selma and Lejla only
  When Emir opens the list, the search, a link to it or the API
  Then nothing says that it exists

Scenario: The space of a project
  Given Emir is a member of the project "Studio Nordlicht" and Lejla is not
  Then Emir finds the tab "Pages" there, and Lejla gets 404 for each of its pages

Scenario: The right for all projects does not open the company
  Given Mia holds wiki.view for the whole company
  Then she reads the pages of all projects, and not "Salaries"

Scenario: Without the right
  Given Emir has no wiki.spaces.manage
  When he sends a new space, or himself as a writer, by API
  Then he gets 403 and nothing changes

Scenario: Access ends at once
  When Selma takes Lejla from the list
  Then the next request of Lejla answers 404, also for a file whose link she kept

Scenario: Nobody is left
  Given Selma is the only writer of "Handbook" and her account is deactivated
  Then who holds wiki.spaces.manage can name another one, and the audit log says so

Scenario: Another company
  Given a space of another company
  Then it can be neither named, nor counted, nor opened
```

Tests. Unit: who reads and writes, for each kind of space, person and role. Integration: 404 and 403 for every route and endpoint, company against company, module off. Browser: making a space, list on a tablet. Performance: list of 50 spaces under 300 ms. Security: the table of rights above as a test, portal and service accounts, access that ends.

Not part: spaces for clients and teams, rights for a single page.

## S-2128 Write a page and read it in a clear form

Persona: Amra, who runs the office and has never seen Markdown.

User story: As somebody who knows how a thing is done, I want to write it down with headings, lists and tables, so that others can do it without me.

What exists: `EditorLayout.vue`, `Str::markdown`, the check of `lock_version`.

New: a field for the text with buttons for heading, bold, italic, list, numbered list, checklist, table, code, quote and link, each with a key, and the page as it will look beside it (below 1024 px as a second step). Buttons write the signs, so nobody has to know them. A small window asks for rows and columns of a table. From three headings on a list of them stands at the top. The page says who changed it last and when. What is typed is kept in the browser until it is saved. At most 200,000 characters.

```gherkin
Scenario: Without knowing any sign
  When Amra writes a title, presses "Heading", "Checklist" and "Table 3 x 4" and fills them in
  Then she sees the page beside it as others will read it
  And after saving Emir reads it with heading, boxes and table

Scenario: Code
  When Emir pastes 20 lines as code
  Then spaces and line ends stay, long lines scroll inside the box, and a button copies all of it

Scenario: Dangerous text
  When somebody saves <script>, an <img> with onerror, a link "javascript:..." and a picture from another server
  Then the first two are shown as the letters they are, the link leads nowhere
  And nothing is loaded from another server

Scenario: Two people at once
  Given Amra and Emir opened the same page and Emir saved first
  When Amra saves
  Then she reads that Emir changed it, sees both texts, and nothing is lost

Scenario: Somebody who may only read
  Then there is no button "Edit", and the API answers 403

Scenario: Another company
  When the number of a page of another company is sent for saving
  Then the answer is 404 and nothing changes

Scenario: The connection is gone
  Given Amra has typed for ten minutes and the session ended
  When she signs in again and opens the page
  Then her text is offered to her, and only on this device

Scenario: On a tablet, from right to left
  Then a wide table scrolls inside its own box, and an Arabic paragraph beside a Bosnian one each start on their own side
```

Tests. Unit: every sign of the text becomes the expected HTML; a list of at least 40 known attacks stays harmless; the buttons in Vitest. Integration: saving, limits, versions of the database rows, both 403 and 404. Browser: writing with buttons and with keys only, both languages of reading direction, 768 and 1024 px. Performance: a page of 200,000 characters opens under 1 second, a usual one under 300 ms; text built to take long (deep lists, thousands of brackets) ends within a limit. Security: independent review of the one component that shows HTML, policy of the page unchanged.

Not part: a visual editor, ticking a box while reading, writing at the same time in one text.

## S-2129 Put pages in order, move them, delete and bring back

Persona: Emir, who looks for something and does not know what it is called.

User story: As a colleague, I want pages under pages in a sensible order, so that I find something also when I do not know its name.

What exists: moving work packages by drag, with a mouse and with a finger, before, into and after another one, never below itself (`modules/Projects/resources/js/packageOrder.ts`, `pages/Project.vue` beside it); a bin of 90 days for tasks.

New: a tree beside the page, folded where the person left it; a line above the page shows the way to it. New page "here" or "below". Moving by drag, by keys and by a form, also into another space where the person writes. Up to 8 levels. Deleting puts a page and all below it into the bin of the space for 90 days.

```gherkin
Scenario: In order
  When Amra drags "Closing the month" below "Office"
  Then it stands there for everybody, with the pages below it, and links to it still work

Scenario: Without a mouse
  When Emir uses the form "Move to" with the keyboard
  Then the same happens

Scenario: Into itself
  When somebody moves a page below one of its own pages
  Then it is refused, and nothing changes, also when two people move at the same moment

Scenario: Into a space with other readers
  Given Selma moves a page from "Salaries" to "Handbook"
  Then the window says first who will be able to read it

Scenario: Where one may not write
  Given Emir only reads "Handbook"
  Then it is not offered as a place, and the API answers 403

Scenario: Deleted by mistake
  Given a page with five pages below it was deleted yesterday
  When Amra brings it back
  Then all six stand where they were, or at the top if that place is gone

Scenario: Another company
  When a page of another company is named as the new place
  Then the answer is 404
```

Tests. Unit: loops, depth, order. Integration: moves at the same time on all databases, bin, end of 90 days with files. Browser: drag, keys, form, folded tree on a tablet. Performance: a tree of 1,000 pages under 500 ms. Security: moving never shows or gives more than both spaces allow.

## S-2130 Put pictures and files on a page

Persona: Amra, who explains a form to new colleagues.

User story: As somebody who explains a machine or a form, I want to show a picture and add the file, so that words are not all I have.

What exists: `FileStore`, `resources/js/components/FileDrop.vue`, the types of `attachments` in `config/uploads.php` (PDF, PNG, JPEG, WebP, text, CSV, XLSX, DOCX, at most 25 MB).

New: a picture by button, by drag or from the clipboard, with words for those who do not see it; other files as a list below the text. The text keeps the number of the file, never an address: the page makes the address for its reader, and who may read the page may read its files. At most 100 files for a page. A picture that no version uses any more goes with the nightly tidying after 90 days.

```gherkin
Scenario: From the clipboard
  When Amra pastes a picture of her screen into the text
  Then it stands there, is asked for its description, and Emir sees it an hour later too

Scenario: Hidden data in a photo
  Then a photo is kept without the place where it was taken

Scenario: What is not allowed
  When Emir adds an SVG, an HTML file, a program or a file with a false ending
  Then it is refused with the reason, and the text he typed is still there

Scenario: Malware
  Given the scanner is on and finds something
  Then the file is not kept and the audit log says so

Scenario: Who may not read the page
  Given Lejla got the address of a picture from Emir
  When she opens it without the right to the page
  Then she gets 404

Scenario: A number of another file is written into the text
  When somebody writes the number of a file of another page or company into the text
  Then the page shows a gap with a hint, and never the file

Scenario: No room
  Given the storage of the company is full
  Then the file is refused with the reason, and the page can still be saved
```

Tests. Unit: which files belong to a page and its versions. Integration: rights at every reading, tidying, backup and restore with files. Browser: drag, clipboard, tablet camera. Performance: a page with 30 pictures loads them as they come into view. Security: false endings, very large pictures, files of others, headers of the answer.

## S-2131 Link to pages, tasks and projects

Persona: Emir, who follows an instruction and needs the task it speaks of.

User story: As a reader, I want to go from the text to the task or page it speaks of, so that I do not search for it.

What exists: the choice of names after "@" (`TextArea.vue`), names and state of tasks by the contract `modules/Work/Contracts/Tasks.php`.

New: a button "Link", or "[[" in the text, opens a search over the pages, tasks and projects the person may see. The text keeps kind and number; the reader sees the title of today, for a task also its number and whether it is done. An address on the web opens in a new tab and tells the other side nothing. Below a page stands "Linked from".

```gherkin
Scenario: A name changes
  Given "Handbook" links to the page "Holidays"
  When that page is named "Leave" and moved
  Then the link says "Leave" and leads there

Scenario: A task
  When Emir links the task NORD-12 and it is done later
  Then the page shows its number, its title and that it is done

Scenario: Something the reader may not see
  Given the page links to a task of a project Lejla does not see
  When she reads the page, its PDF or its API answer
  Then she reads "something you have no access to", without title and number

Scenario: Linked from
  Given three pages link here, one of them in a space closed to Emir
  Then Emir sees two, and nothing says that there are three

Scenario: The aim is gone
  Given the linked page was deleted
  Then the link says so, and it works again when the page comes back

Scenario: Another company
  When the number of a page or task of another company is written by hand
  Then it reads like something that does not exist
```

Tests. Unit: reading of links from the text, titles with brackets. Integration: rights of the reader, not of the writer, for page, PDF and API; tasks or projects switched off. Browser: choice by keys, tablet. Performance: 100 links on a page with one question to each module. Security: titles that are closed to the reader never leave the server.

Not part: showing pages on the page of a task or a client.

## S-2132 See what changed and bring an older version back

Persona: Selma, who answers for what stands in the handbook.

User story: As somebody who relies on a page, I want to see what was changed and by whom, so that a mistake is no loss.

What exists: `lock_version`, `emptyEvent()` as the example for taking a text out for good.

New: each saving is a version with day, person and a note if wanted; savings of the same person within 10 minutes are one. Two versions can be compared line by line, new and gone in words and colour. Bringing one back makes a new version. Who holds `wiki.spaces.manage` can empty a version for good, when a password or something private stood in it.

```gherkin
Scenario: What changed
  Given version 4 of "Backup" by Emir and version 5 by Amra
  When Selma compares them
  Then she sees the two lines that went and the three that came

Scenario: Back again
  When Amra brings version 4 back
  Then it is version 6, and version 5 stays

Scenario: A picture that was taken out
  Given version 4 had a picture that version 5 no longer has
  When version 4 comes back
  Then the picture is there

Scenario: A password was written down
  When Selma empties versions 2 to 4
  Then their text is gone from the page, the search and the API, and the audit log says who emptied which, without the text
  And the page says that backups still hold it until they expire

Scenario: Who only reads
  Then Lejla reads the versions of a page she may read, and is not offered to bring one back; the API answers 403

Scenario: Another company
  When the number of a version of another page or company is sent
  Then the answer is 404

Scenario: A person left
  Given Emir was made anonymous
  Then his versions stay, with "Former person" and a number in place of his name
```

Tests. Unit: comparison of lines, also with very long ones and with Arabic. Integration: joining within 10 minutes, bringing back while somebody else writes, emptying in all places. Browser: comparing on a tablet. Performance: 200 versions of a page listed under 300 ms; the comparison has a limit of time. Security: compared text is shown as letters, never as HTML.

## S-2133 Find a page by its words

Persona: Emir, who remembers two words and nothing else.

User story: As a colleague, I want to type two words and find the page that holds them, so that I need no tree at all.

What exists: `app/Search/GlobalSearch.php`, `SearchSource`, `app/Support/Contains.php` for text with "%" and "_", the field in the top bar (`resources/js/components/HeaderSearch.vue`) and the window it opens (`CommandPalette.vue`).

New: a `SearchSource` for pages, over title and text; hits in the title come first. Searching inside "Pages" also shows the words around the hit, filters by space and by who changed it. Several words have to stand in the page, in any order. Text is searched as it was written, without its signs.

```gherkin
Scenario: A word in the text
  Given "Closing the month" holds the words "bank statement"
  When Emir types "statement bank" into the field at the top
  Then the page is among the hits, with the name of its space

Scenario: Closed spaces
  Given only "Salaries" holds the word "bonus"
  When Emir searches for it
  Then nothing is found, and no number tells that something is hidden

Scenario: Just changed, just deleted
  When a word is added and saved, and another page is deleted
  Then the first is found at once and the second no longer

Scenario: Signs with a meaning
  When somebody searches for "100%", "a_b" or a quote sign
  Then exactly these letters are looked for

Scenario: A token
  Given a token without the scope to read pages
  Then the search by API returns no page

Scenario: Another company
  Then no word of another company is ever found
```

Tests. Unit: words of a text without its signs, words around a hit. Integration: the same hits on SQLite, MariaDB, MySQL and PostgreSQL. Browser: from the top bar to the page. Performance: 5,000 pages with 5,000 characters each, p95 under 300 ms. Security: rights inside the query, not after it; words around a hit shown as letters.

Not part: hits with other forms of a word, searching inside files.

## S-2134 Print a page or save it as PDF

Persona: Lejla, who trains people beside a machine.

User story: As somebody who trains people in a hall without a computer, I want the page on paper, so that it hangs beside the machine.

What exists: `Pdf::render()`, `PdfPreview.vue`.

New: "PDF" opens the preview, with the name of the company, title, version and day; the browser prints a page without menu and buttons.

```gherkin
Scenario: On paper
  When Amra opens "PDF" for a page with a table, a picture and code
  Then all three are there, nothing is cut off, and the foot says version, day and number of the page

Scenario: Arabic
  Then the PDF of an Arabic page runs from right to left

Scenario: Closed links and pictures
  Given Lejla may not see a linked task
  Then her PDF does not name it

Scenario: Without the right
  Then a PDF of a page she may not read, or of another company, answers 404

Scenario: A very long page
  Then after a limit of time she reads that the page is too long for a PDF and can print it from the browser
```

Tests. Unit: none of its own. Integration: content of the PDF, reading right, no request to another server while it is made. Browser: preview, print view. Performance: 20 printed pages under 5 seconds. Security: pictures only from the own file store; addresses in the text, such as a file on the server or an internal address, are never fetched.

Not part: a whole space as one PDF, DOCX files.

## S-2135 Bring in Markdown and HTML files

Persona: Selma, who has a folder of notes from ten years.

User story: As a company with notes in files, I want to bring them in together, so that we do not copy a hundred pages by hand.

What exists: no class that reads HTML files was found in `app` or `modules`, only readers of XML. The Business part turns HTML mails into plain text with limits against text that takes minutes (`ee/modules/EinvoiceInbound/Contracts/MailHtml.php`); the way can be taken over, the class cannot, as Community must not need it.

New: files `.md`, `.html` or a ZIP with folders and pictures, into a space or below a page. First a trial that shows the tree that would come and what gets lost. Folders become pages, links between the files become links between the pages, pictures of the ZIP come along. HTML is turned into the text of a page at once and never kept. The import can be taken back as long as nobody changed its pages. At most 500 pages and 100 MB unpacked.

```gherkin
Scenario: A folder of notes
  Given a ZIP with 40 Markdown files in 5 folders and 12 pictures
  When Selma looks at the trial and brings it into "Handbook"
  Then 45 pages stand in the same order, with their pictures, and links between them work

Scenario: HTML from elsewhere
  Given an HTML file with a table, a script, a form, hidden text and a picture on the web
  Then the page has the table as a table and none of the others, and the report names what was left out

Scenario: The same names
  Given "Handbook" has a page "Holidays" already
  Then the new one is marked in the trial, and no page is ever written over

Scenario: A ZIP that is a trap
  When a ZIP holds names such as ../../x, a ZIP in the ZIP, or a gigabyte packed into a few kilobytes
  Then it is refused as a whole before anything is written

Scenario: Without the right
  Given Emir writes in the space and has no wiki.import
  Then he is not offered it, and the API answers 403

Scenario: Another company
  When a space or page of another company is named as the place
  Then the answer is 404

Scenario: It breaks off
  Given the server stops after 20 pages
  Then the import goes on by itself, and no page stands there twice
```

Tests. Unit: a set of invented files with the expected text for each, letters of old files that are not UTF-8. Integration: trial saves nothing, going on, taking back. Browser: from the file to the finished tree. Performance: 500 pages in under 5 minutes on plain hosting. Security: the list of attacks of S-2128 through HTML and Markdown, traps in ZIP files, no request to another server.

---

# Second part: moving projects in

## What becomes of what

| In the file                 | Here                                                                                                                                                  |
| --------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------- |
| Project                     | Project, with a client or none; currency and way of billing are asked once for all and can be changed for each                                        |
| Task list or group          | Work package (start), because only a task with a work package takes time; or an epic, if chosen                                                       |
| Task, sub-task              | Task and sub-task. There are three levels here: what lies deeper becomes a sub-task of the same task, and the report counts it                        |
| Status                      | A status of the workflow, matched once for each word of the file. A status that needs an approval or a second person is not offered                   |
| Priority                    | One of the five, matched once for each word                                                                                                           |
| Assignee                    | By e-mail address: the person here. Otherwise the name stays as a text on the task                                                                    |
| Due and start day           | The same day, without a shift by time zones                                                                                                           |
| Made and finished on        | Kept, so that charts do not show all work on the day of the import                                                                                    |
| Milestone                   | Milestone of the project. It needs a day: one without is named and left out. The task keeps its name as a label, as tasks have no link to a milestone |
| Comment                     | Comment with its author and day (S-2138)                                                                                                              |
| File                        | File of the task, from a ZIP (S-2139)                                                                                                                 |
| Hours, costs, rights, rules | Not brought in, and the report says so                                                                                                                |

**The neutral file.** Either up to four CSV files (projects, tasks, milestones, comments) or one JSON file with these four lists. A list in JSON is a table as well: each entry a row, each name a column, matched in the same way. A task names its project, its group and its parent by the numbers of the file. The description with an invented example stands in the guide, so that anybody can bring the export of any tool into this form. No tool is named in the program or in the guide.

## S-2136 Read a file from another tool and see what would come of it

Persona: Selma, who wants to move 30 projects on a quiet Friday.

User story: As the owner, I want to see what the program makes of my file before it makes anything, so that I dare to press the button.

What exists: the choice of columns, the check and the report of `CompanyImport`; `TableFile` for CSV.

New: the module `imports` with a page for administrators in four steps: files, columns, words and people, result. Columns are proposed by their names. Each word for a status and a priority is matched once. People are matched by their address; for others the page offers "keep as a name" or "is this person". The choice is kept for the next run of the same source, which gets a name. The result shows for each project: what is new, known, left out and why, and three tasks as they will look. At most 10,000 tasks and 50,000 comments and 20 MB for a run; more goes in several runs. The file lies where nobody can load it and is deleted after 7 days or at the end.

```gherkin
Scenario: The trial
  Given a file with 30 projects, 1,200 tasks and 8 people, 2 of them unknown here
  When Selma goes to the last step
  Then she reads how many of each would be made, which 14 rows have an error and why, and that two people stay as names
  And nothing was made, and nobody heard of it

Scenario: Words that are not known
  Given the file uses "Waiting for client" and the workflow has no such status
  Then she has to choose one before she can go on, and the proposal is one that is not finished

Scenario: Days that can be read in two ways
  Given the column holds 03/04/2026
  Then the page asks once which part is the month and shows the result for three rows

Scenario: Letters
  Given a file that is not UTF-8
  Then it is refused with a hint how to save it, instead of names with wrong letters

Scenario: A circle
  Given task 5 is part of 7 and 7 is part of 5
  Then both are named as errors, and the others are not touched by it

Scenario: Without the right
  Given Emir leads a project and has no imports.run
  Then the page is not there, and page and API answer 403

Scenario: Only what one may see
  Given Selma's colleague may run imports and not see clients
  Then no name of a client is proposed or confirmed, and each project that names one is marked "client to be chosen by somebody who may"

Scenario: Another company
  When the number of a file, a run, a client or a person of another company is sent
  Then the answer is 404

Scenario: Text that means more elsewhere
  Given a title starts with "=" or holds HTML
  Then it is shown as these letters, and the report as a file is safe to open in a spreadsheet
```

Tests. Unit: columns, words, days, levels, circles; CSV and JSON with the same content give the same result. Integration: the trial leaves every table as it was. Browser: all four steps on a tablet and by keyboard. Performance: the trial for 10,000 tasks in under 60 seconds on plain hosting, in the background, within the memory of a small server. Security: JSON that nests very deep, very long cells, the file cannot be read by others and is gone after the end.

## S-2137 Bring in projects, tasks and milestones without disturbing anybody

Persona: Selma, whose people start on Monday at 8.

User story: As the owner, I want all projects to stand here on Monday morning, and nobody to have 300 messages in the mailbox.

What exists: `SampleTasks`, `Projects::create()` with the sign for samples and `Plan::milestone()` (both in `modules/Projects/Domain`). A work package needs no contract and is billable unless somebody says otherwise; a project can have the way of billing "internal" (`Project::BILLING_MODELS`).

New: contracts of `projects` and `work` for bringing in, written by the module that owns the tables: no notice, no rule, no message to another system, no "@Name" that is carried out, no follower who did not ask. It runs in the background in small steps and goes on after a stop; the page shows how far it is. One import at a time for a company. People who are not in a project are added with a role that Selma chooses among those she may give; if she chooses "add nobody", their name stays as a text. Work packages that come from groups are not billable in an internal project; in all others Selma has to choose, for all or for each project, and the page says that this decides what can be invoiced later. No contract, no budget and no rate is made. The day of making and finishing is that of the file. Each task says in one line that it was brought in, when and from which source.

```gherkin
Scenario: The numbers agree
  When the import of 30 projects, 1,186 tasks and 40 milestones has ended
  Then the report says the same numbers as the trial, and each project shows its tasks in the order of the file

Scenario: Nobody hears of it
  Given rules, a connection to another system and people with notices by mail and in the daily summary
  When everything has been brought in
  Then no mail, no notice, no message and no run of a rule came of it, also not in the summary of the next morning
  And the page said so before the start

Scenario: From then on as always
  When Emir gives one of these tasks to Amra on Monday
  Then she gets her notice

Scenario: The charts stay true
  Given 900 tasks were finished over two years
  Then the chart of the project shows them in their months, not on the day of the import

Scenario: The server stops in the middle
  Given 600 tasks were made
  When the server is back
  Then the import goes on with number 601, and no task stands there twice

Scenario: Somebody is not known here, or has left
  Given a task belongs to an address without an active account
  Then the task belongs to nobody, and the name stands on it as a text; no account is made and nobody is invited

Scenario: More than one may give
  Given a role holds a right Selma does not hold
  Then it is not offered, and the API refuses the start and names the role

Scenario: What can be invoiced later
  Given "Office move" is internal and "New website" is billed by the hour
  When Selma has not said whether the work packages of "New website" are billable
  Then she cannot start
  And those of "Office move" are not billable, whatever she says for the others

Scenario: The right is taken away meanwhile
  Given Selma loses the right while the import runs
  Then it stops after the running step, and the page says why

Scenario: Another company
  Given two companies import at the same moment
  Then each finds only its own, also when both files use the same numbers
```

Tests. Unit: groups, levels, order, days over a change of the clocks. Integration: nothing in the lists of mails, notices, rules and messages; going on after a stop at any step, on every database. Browser: start, progress, report. Performance: 5,000 tasks within 15 minutes with the queue that a cron job starts every minute; other people work as fast as before. Security: rights are asked at each step, company against company, audit log with numbers and without texts.

Finance review: currency, way of billing and billable work packages of projects that were brought in.

Not part: bringing tasks into a project that was made here by hand. The trial names projects of the same name.

## S-2138 Keep comments with their author and day

Persona: Emir, who takes over a task that is two years old.

User story: As somebody who takes over a task, I want to read who said what two years ago, so that I do not ask again.

What exists: `IssueComment` with an author who must have an account, and a day. A comment can be changed by whoever is its author.

New: a comment that was brought in keeps the name and the day of the file and a sign "brought in". If the address belongs to a person here, it is tied to that person. Otherwise the name is only a text, the comment belongs to nobody's own words and nobody can change it; deleting stays possible for who may. Formatted text becomes plain text, with the address of each link behind its words. A comment longer than 10,000 characters becomes several in order. No e-mail address of somebody unknown is kept.

```gherkin
Scenario: In the old order
  Given a task with 12 comments of 4 people from 2024 and 2025
  Then they stand in this order, each with its name and its day, and each with the sign "brought in"

Scenario: Nobody puts words into the mouth of another
  Given Selma brought in a comment with the name "Mia K."
  Then Selma cannot change its text, by page or by API, and the sign cannot be taken off

Scenario: A name in the text
  Given a comment holds "@Emir Hadžić"
  Then Emir gets no notice, also when somebody opens or saves the task later

Scenario: HTML in the comment
  Then only its words come in, and a script or hidden text does not

Scenario: Somebody asks to be forgotten
  Given "Mia K." never had an account
  When Selma replaces this name in the whole import
  Then it is gone from every task and comment as author, and she is told that texts may still hold it

Scenario: Who may not see the task
  Then the comments answer 404, for another project and another company alike
```

Tests. Unit: from formatted to plain text, long texts, days with and without a time zone. Integration: changing refused in all ways, export and anonymization of a person with an account. Browser: the task with old and new comments. Performance: 50,000 comments within 30 minutes; a task with 300 comments opens as before. Security: text of strangers is data, also for the assistant when AI is on: it is never taken as an order.

## S-2139 Bring in the files of the tasks

Persona: Lejla, whose drawings hang on the tasks of the old tool.

User story: As a team, we want the drawings and contracts to hang on the tasks as before, so that nobody goes back to the old tool for them.

What exists: `Issues::attach()` with at most 50 files for a task, the types and 25 MB of `attachments`, 500 MB a day for one person, 10 GB for a company (all in `config/uploads.php`, except the 50). A ZIP is refused as an attachment today. The server has a limit of its own for one upload (32 MB in `deploy/docker/php.ini`, often less on plain hosting).

New: one or more ZIP files, and a column that says which file belongs to which task. One ZIP may have up to 500 MB, or what the server takes if that is less; the page shows this number before anybody chooses a file. For larger ones the guide says how to split a ZIP and how the operator raises the limit. Each file goes through the same check as any other. Several ZIPs one after the other are fine, since only what is missing is added. The trial compares size and number with what is free and says which limit has to be raised first. Whatever cannot come in is named with task, name and reason, as a list to load.

```gherkin
Scenario: They are where they belong
  Given 400 files in two ZIPs
  When both were brought in
  Then each hangs on its task under its old name, and the report says 400

Scenario: Some may not come in
  Given 9 files are of a kind that is not allowed and 2 are larger than 25 MB
  Then 389 come in, and the list names the 11 with the reason and their task

Scenario: A ZIP larger than the server takes
  Given the server takes 32 MB and the ZIP has 200 MB
  Then the page says so before it is sent, with both numbers and the two ways out

Scenario: No room
  Given the files need 12 GB and 8 GB are free
  Then the trial says so before anything starts

Scenario: More than a day allows
  Given the files are larger than one person may load in a day
  Then the trial says so, and the import can go on the next day where it stopped

Scenario: A trap
  When the ZIP holds paths that lead out, a ZIP in the ZIP, or far more data than it says
  Then nothing of it is unpacked, and the audit log says why

Scenario: Malware
  Given the scanner finds something in 1 file
  Then this one is left out and named, and the others come in

Scenario: Without the right, or of another company
  Then adding a ZIP to the run of somebody else answers 404
```

Tests. Unit: names with other letters and other slashes. Integration: limits, scanner that does not answer, going on, no file without a record after a stop. Browser: choosing, progress, list of what is missing. Performance: 1,000 files with 1 GB in the background without more than 256 MB of memory. Security: independent review of the unpacking, all traps as tests.

## S-2140 Run it again without doubles, and take it back

Persona: Selma, who does this for the first time.

User story: As the owner, I want to try, correct and repeat, so that the first run does not have to be the perfect one.

What exists: `Samples` remembers what it made and asks the foreign keys whether something hangs on it.

New: a record of each run and of each thing it made, with the number from the file and the name of the source. What is known is left alone; only what is missing is made, so on the last day a second run brings what was new since the first. A thing whose row in the file changed since is named, not changed. For 30 days a run can be taken back, for each project as a whole: if somebody has worked in it since (time, change, comment, file, page), it stays and the page says what hangs on it. Taking back needs the name of the source typed once.

```gherkin
Scenario: The same file twice
  When Selma brings in the same file again
  Then the report says 0 new, and no project, task, comment, file or milestone stands there twice

Scenario: The last day
  Given 20 tasks and 35 comments were added in the old tool since the first run
  When she brings in the new file under the same name of the source
  Then exactly these come in, and what was changed here meanwhile stays as it is

Scenario: No numbers in the file
  Given the file has no numbers of its own
  Then project, group, title and day tell a thing, and two that are the same in all four are named in the trial

Scenario: Deleted here on purpose
  Given Emir deleted 5 tasks that were brought in
  When the file is brought in again
  Then they do not come back, and the report names them

Scenario: Taken back
  Given nobody has worked in 28 of 30 projects
  When Selma takes the run back
  Then these 28 are gone with tasks, comments and files, and the 2 others are named with what hangs on them
  And clients, people, and everything made by hand are as they were

Scenario: Booked time is never lost
  Given somebody booked an hour on one of the tasks
  Then its project cannot be taken back

Scenario: Without the right, or of another company
  Then the list of runs is not there, and a number of a run of another company answers 404
```

Tests. Unit: what counts as the same. Integration: two runs at once, taking back at every state of a project, files gone from the storage, backup and restore between two runs. Browser: repeat and take back. Performance: a second run over 10,000 known tasks in under 5 minutes. Security: taking back asks for `imports.run` and the rights to delete, and stands in the audit log with numbers.

---

## The day of the move

1. Accounts and roles of all colleagues first; then "projects without a client".
2. The trial runs in the real program, since it saves nothing. Real data never goes to a test server.
3. One small project first, looked at by its lead, taken back if something is wrong. Then all.
4. Both tools side by side for at most two weeks, with work only here. On the last day the second run.
5. The old tool becomes read-only, and its full export is kept as a file by the owner. What was not brought in is found there.

## Proposed cut into two releases

| Release                 | Stories          | Of use at once because                                                                    |
| ----------------------- | ---------------- | ----------------------------------------------------------------------------------------- |
| First: "Pages"          | S-2127 to S-2135 | The internal documentation can move in the same week; it needs nothing of the second part |
| Second: "Projects move" | S-2136 to S-2140 | The company works in one program from the next Monday on                                  |

Both have numbers of their own after the next release; the owner names them. Pages come first because they depend on nothing, and "projects without a client" gets time to be finished.

**If the first must be smaller:** S-2135, then S-2134 move behind the second. S-2127, S-2128, S-2129, S-2130, S-2132 and S-2133 are the least that is of use (at most 14 days). **If the second must be smaller:** S-2139 follows later; a further run then adds only the files. S-2140 is never cut: without it nobody dares the first run.

## Second cut of the pages, not written out

| What                                                                              | Requirement          |
| --------------------------------------------------------------------------------- | -------------------- |
| Visual editor (writing in the page as it looks), callouts, content from elsewhere | PRD-KB-02            |
| Ticking a box of a checklist while reading                                        | PRD-KB-02            |
| Comments on a page and at a place in the text, names after "@", following a page  | PRD-KB-04            |
| Templates for pages (minutes, decisions, instructions, profile of a project)      | PRD-KB-04            |
| Lists of tasks, state of a project, budget and sub-pages inside a page            | PRD-KB-03            |
| Spaces for a client or a team, rights for a single page                           | PRD-KB-01, S-1701    |
| DOCX files out, a whole space as PDF, a whole space out as Markdown               | PRD-KB-05            |
| Special export files of other wikis                                               | PRD-KB-05            |
| A page in several languages                                                       | PRD-KB-06            |
| Writing together at the same moment                                               | PRD-KB-07            |
| Pages for clients in the portal, proposals from pages while a request is written  | PRD-SD-05            |
| Summaries and answers from pages with AI, optional and off at the start           | PRD-AI-13, PRD-AI-11 |
| Pages shown on a task or a client                                                 | new, to `backlog.md` |
| Import: hours, project plan files, into a project made by hand                    | PRD-INT-04           |

## Questions only the owner can answer

1. **Is a text field with buttons and a preview enough for the first release?** The PRD asks for an editor in which one writes in the page as it will look. Recommendation: yes. It gives all kinds of content at once and the texts stay the same when the visual editor comes. Before the release three colleagues who do not know the program write a page with a table; if two of them need help, the visual editor is the first story of the second cut.
2. **How far back shall projects come along?** Recommendation: all open ones and those finished in the last 12 months. Older ones stay in the export that the owner keeps. This means fewer personal data, fewer files and a faster start.
3. **May the second release wait until projects without a client exist?** Recommendation: yes, and in that order. The other way, all internal projects under the own company as a client, would have to be cleaned up afterwards and would mix internal work into the figures of clients.

## Risks

| Risk                                                                                                                                                                                        | What is done about it                                                                                                                                                                                                     |
| ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| **Script in a page (stored XSS).** For the first time words of users are shown as HTML, and one bad page would act with the rights of an administrator who reads it.                        | No HTML is kept, input is escaped, dangerous links are dropped, one single component, the strict policy of the page stays as it is, a list of attacks as tests for typing, import, comparison and PDF, independent review |
| **Kinds of files.** ZIP, HTML and Markdown are refused today; an import opens the door.                                                                                                     | Own kinds only for these two imports, read and never kept or served, every file inside through the usual check, SVG and HTML stay refused as attachments                                                                  |
| **Size.** Traps in ZIP files, a full disk, time limits of plain hosting.                                                                                                                    | Unpacked size, number and depth are limited and counted while reading; small steps that go on after a stop; the trial compares with what is free                                                                          |
| **Rights.** A page that names a closed task, a search that counts hidden hits, a right for all projects that opens more than meant.                                                         | Rights of the reader decide at every display; company spaces have their own list; 404 everywhere; tests between people, projects and companies                                                                            |
| **Words in the name of others.** An import could make anybody say anything.                                                                                                                 | Sign "brought in" that cannot be removed, no change of the text, the audit log names who ran it                                                                                                                           |
| **A flood of messages.** The usual way of making tasks tells people and starts rules.                                                                                                       | A way of its own without any of it, and a test that counts mails, notices, rules and messages: all 0                                                                                                                      |
| **The real export looks different.** Nobody here has seen it yet.                                                                                                                           | The owner looks at it before S-2136 starts; what does not fit is changed in the file, not guessed by the program                                                                                                          |
| **Long texts.** Descriptions allow 50,000 characters, their column was made as a short text type, which holds 65,535 bytes on MySQL and MariaDB: long Arabic or Cyrillic texts may not fit. | To be checked with a test on both databases before S-2137; pages get a larger column from the start                                                                                                                       |
| **Scope.** Each function of a wiki asks for the next one.                                                                                                                                   | The table of the second cut; nothing of it starts before both releases are in use                                                                                                                                         |

## Documents to correct when the work starts

- `docs/product/PRD.md`: release of PRD-KB-01, 02, 04, 05 and PRD-INT-04, and the row 1.3 with its date in the list of releases; PRD-ZERO-05 (documentation in the wiki).
- `docs/product/roadmap.md`: the row 1.3 and the later mentions of it.
- `docs/stories/next/E07-way-to-1.0.md`: the theme "Knowledge and exchange" is split; the sentence that BL-088 is no part of 1.0.
- `docs/backlog.md`: BL-088 and BL-130.
- `docs/architecture/data-model.md`: section 18 (what a page is kept as) and the tables of imports, whose key has to be the source and not the single run; `docs/architecture/modules.md`: rights of `wiki` and `imports`.
- `docs/security/security-baseline.md`: `SafeHtml.vue`, and the kinds of files.
- ADR-0001: the editor library that is named and not used.
