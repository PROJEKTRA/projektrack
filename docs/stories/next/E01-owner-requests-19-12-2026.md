# Next release: stories from the requests of the product owner, 19.12.2026

Status: stories written before any code, as the product owner ordered on 19.12.2026 ("for every feature request a user story first, then the implementation"). Nothing here is built yet. The release number and its name are the owner's.

Reading rules: the format is that of `docs/stories/0.9` (persona, user story, Gherkin criteria, priority, estimate in ideal developer hours, dependencies, modules, edition, reviewers). Reviewers: `security` for permissions, isolation and files; `finance-tax` for anything that is, or prints, an invoice or a quote; `ux` for every screen; `qa` for every story. Assumptions are stated openly; where one is wrong, the story changes, not the code first.

| ID | Title | Priority | Estimate (h) | Backlog |
|---|---|---|---|---|
| S-1701 | Show a person only the projects, boards and pages they are given | Must | 30 | BL-130 |
| S-1702 | Preview every document in a window of the page | Must | 14 | BL-131 |
| S-1703 | Edit a document draft with a live preview | Should | 40 | BL-132 |
| S-1704 | A designer of the layout of documents | Should | 40 | BL-133 |
| S-1705 | The currency of an invoice draft follows the client, or can be changed by hand | Must | 12 | BL-134 |
| S-1706 | An invoice in one currency shows its totals also in a second currency | Must | 10 | BL-135 |
| S-1707 | Who bears the costs of a bank transfer is set on the invoice | Should | 8 | BL-136 |
| S-1708 | Secrets are write only: no stored value and no password field on the settings pages | Must | 6 | BL-137 |
| S-1709 | The company profile holds every field of the documents of the company | Must | 12 | BL-138 |
| S-1710 | Work package assignees are work roles, not people | Must | 16 | BL-140 |
| S-1711 | Numbering of invoices and quotes continues the real series | Must | 12 | BL-141 |
| S-1712 | One re-confirmation unlocks the protected areas for a grace period | Should | 10 | BL-142 |
| S-1713 | First setup in one guided wizard | Should | 40 | BL-143 |
| S-1714 | A short product tour per role | Could | 24 | BL-144 |
| S-1715 | Legal notes of a document are editable per tax case and language | Must | 24 | BL-145 |
| S-1716 | The icons of the collapsed sidebar are large enough | Should | 4 | BL-146 |

## S-1701 Show a person only the projects, boards and pages they are given

Status 23.12.2026: not built (a member of a project still sees its board; no grants). Blocked by the open question to the owner: "Decide whether several boards per project come first (a data model change), or whether this story stays at project level plus the grant per person."

Persona: the project lead (and the administrator) who gives work to people inside and outside the team; the team member who should see only their own work.

User story: As a project lead, I want to give each member of the team access to exactly the projects, boards and, once the wiki exists, pages I choose, so that a member sees only their own project and board and nothing else.

What exists today (facts from the code, to build on, not to redo): roles and project roles with field-level permissions (S-0906); a member sees only the projects they belong to (`Access::visible`); the search, the task list and the digest respect that (BL-124 repaired the digest and the search in this release).

Check 21.12.2026 (open question to the owner): the story assumes several boards per project, but there is one board per project (`boards` is unique per tenant and project). A grant on a board is then a grant on the project's board. Decide whether several boards per project come first (a data model change), or whether this story stays at project level plus the grant per person.

What is missing: a grant below the project. Today a member of a project sees every board of it. And a grant per person, not only per role. The wiki does not exist before release 1.3: the grant model is built so that a page is one more kind of thing it can name, and is wired in when the wiki is built.

Assumptions (the owner decides when one is wrong): a grant names one person (or one project role) and one thing (project, board, later page); "may see" and "may change" are two levels; no grant means no access (deny by default); an administrator and a project lead see all boards of their projects; the person without a grant gets the answer "does not exist" (404), as for a foreign tenant.

Acceptance criteria:

```gherkin
Scenario: A member sees only the board they are given
  Given the project "Portal" has the boards "Development" and "Finance"
  And Mia is a member of "Portal" with a grant for "Development" only
  When Mia opens the project
  Then she sees the board "Development" and not "Finance"
  And the address of the board "Finance" answers "not found"

Scenario: The other places do not leak what the board shows
  Given Mia has no grant for "Finance"
  When Mia searches for a title of a task on "Finance"
  Then the search finds nothing
  And her daily digest never names that task
  And the API answers "not found" for it

Scenario: A grant is taken back at once
  Given Mia has a grant for "Development"
  When the project lead removes the grant
  Then Mia's next request no longer shows the board
  And a notice made before is not mailed to her in the digest

Scenario: Only people who may manage the project give grants
  Given Mia is a member without the right to manage the project
  When she tries to give herself a grant
  Then the answer is "forbidden" and nothing changes

Scenario: Grants stay inside the company
  Given two companies on the instance
  Then a grant, a board and a person of the other company can neither be named nor seen
```

Priority Must. Estimate 30 h. Dependencies: S-0906, BL-124 (digest and search checks, done). Modules: `Projects`, `Work`, core (`Permissions`). Edition: Community. Reviewers: `security` (independent of the author), `ux`, `qa`. Cross-company tests are mandatory.

## S-1702 Preview every document in a window of the page

Status 23.12.2026: built (preview window for invoices, quotes, service reports, status reports and reminders; download where there is no viewer; frames only for blob:).

Persona: the accountant, the sales person and the project lead, who check a quote, an invoice or a report before they send or sign it.

User story: As a person who works with documents, I want every document, including invoices and quotes, to open in a window over the page and not in a new browser tab with a bare PDF, so that I see it, can scroll through it, and close it to land where I was.

What exists today: a PDF of a draft opens as a download or a new tab; the gap analysis names "no inline preview in the page" (`docs/product/gap-quotes-invoices.md`).

Assumptions: the preview uses the browser's own PDF viewer inside a dialog of the page (no library, no third party, no CDN: the rules of the project); the page policy allows frames only for `blob:` (a local copy the page fetched itself), on every page because a visit inside the app keeps the policy of the first load, and no response of the app may be framed; on a phone and where the browser has no viewer the window offers the download; the keyboard closes it (Escape), focus returns to the button that opened it; the window title says document type and number.

Acceptance criteria:

```gherkin
Scenario: An invoice draft opens in a window
  Given an invoice draft
  When I press "Preview"
  Then a window opens over the page with the document
  And the page behind stays where it was

Scenario: Closing returns where I was
  Given the window is open
  When I press Escape or "Close"
  Then it closes and the focus is on the button I pressed

Scenario: A device without a viewer still works
  Given a browser that cannot show a PDF inside the page
  When I press "Preview"
  Then the window offers "Download" with the document name

Scenario: Only a person who may see the document gets it
  Given a person without the right to read invoices
  When they ask for the preview address
  Then the answer is "not found"

Scenario: The policy stays strict
  Then the response headers still carry the strict policy with nonces
  And no address of another origin is allowed
```

Priority Must. Estimate 14 h. Dependencies: none. Modules: `Quotes`, `Invoices`, `ServiceReports`, shared dialog component. Edition: Community. Reviewers: `security` (frame policy, rights), `ux`, `qa`; `finance-tax` because it shows invoices.

## S-1703 Edit a document draft with a live preview (first of two requests: "visual editor")

Status 23.12.2026: partly built: drafts of invoices and quotes show the unsaved document as it would print in one shared editor page, and the "new report" dialog of service reports shows the report it would generate with the same steps and preview part (from 1024 px beside the form, below as a second step), with unit tests. Missing: the browser tests of the shared editor have not run yet, a check on real tablets.

Persona: the person who writes quotes and invoices every day.

User story: As the writer of a document, I want to change a draft in an editor that shows the document as it will print, updating while I type, so that I see the result of every change and need not open a PDF to check it.

Decision of the product owner, 19.12.2026: "visual editor" means both things, as **two separate feature requests**. This story is the first: **editing with a live preview** (texts, lines, discount, references and notes on the left, the document as printed on the right, one window on a tablet in landscape and two steps on a phone). The designer of the layout is S-1704. Only drafts are edited: an issued invoice, an approved time and a sent quote version are immutable (project rule) and open read only. All amounts come from the server's money logic (integer minor units); the preview never calculates a tax or a total in the browser on its own.

Acceptance criteria:

```gherkin
Scenario: The preview follows what I type
  Given a draft invoice in the editor
  When I change the text of a line
  Then the preview shows the new text within one second
  And the totals shown are those the server calculated

Scenario: The preview is the document that will be sent
  When I issue the invoice
  Then the issued document is identical to the last preview, apart from number and date

Scenario: An issued document cannot be edited
  Given an issued invoice
  When I open it
  Then the editor is read only and offers correction or cancellation instead

Scenario: The editor works on a tablet
  Given a tablet 768 px wide upright
  Then the editor and the preview are used one after the other, never cut off
  And every control is at least 40 px high

Scenario: Several documents share the editor
  Then quotes, invoices and service reports use the same editor component with their own fields
```

Priority Should. Estimate 40 h in a first version for invoices and quotes; service reports follow. Dependencies: S-1702 (the preview window), the single invoice draft editor of 0.16, finance review of every figure. Modules: `Invoices`, `Quotes`, `ServiceReports`. Edition: Community. Reviewers: `finance-tax` and `qa` before it is done (money logic), `ux`, `security`.

## S-1704 A designer of the layout of documents (second of two requests: "visual editor")

Status 23.12.2026: partly built: invoice designs with logo position and size, font, colour, column order (only the position column can be left out), and the design is sealed with the issued document; a history of the look (who, when; own fields and uploaded files are not part of it) with restore of a version and "Restore the default", and a sample beside the form that follows the unsaved choices (from 1024 px, below as a second step; own fields as last saved). A layout changed on the general settings page makes no version of its own. The PDF of a quote and of its order confirmation follows the font, size, colour and logo of the invoice design and carries the same company footer on every page, sealed with the quote version (quotes sent before keep their look; the logo picture is the current one, as on invoices; the Word copy and the delivery note are unchanged). While invoicing is on, the service report PDF follows the same font, size, colour, logo position and size, header line and company footer on every page; an approved report serves the file stored at its approval, so it never changes and earlier ones keep their old look (Word, Excel and CSV unchanged). Header and footer blocks in their smallest form: one plain header line at the top of the first page and one footer line in the company footer of every page (up to 200 characters each), on invoices (PDF and Word copy), quotes and order confirmations, sealed, in the history. Per document type in its smallest form: on the design page a choice for invoices, quotes and service reports; quotes and reports look like invoices unless given their own color, font, size, logo position and size (sealed as before, history and restore per document type, no sample beside the form for them). Since 23.12.2026 header and footer are texts of up to four lines (200 characters), quotes and service reports with an own look can have their own (left empty: those of invoices), and a layout changed on the general settings page is kept as a version. Missing: columns, texts above and below the lines per document type, a sample beside the form for quotes and reports; not checked: the browser tests, a look on real tablets, the reviews of `finance-tax`, `ux`, `security` and `qa`.

Persona: the owner or office manager who wants quotes and invoices to look like the company, without help from the maker of the software.

User story: As the person who sets up the documents of the company, I want to arrange the layout of quotes, invoices and reports visually (logo and its place, columns of the lines table, fonts and sizes, colours of the brand, header and footer blocks), so that every document looks as the company wants and I see the result while I change it.

What exists today: a design page for invoices ("Dizajn" under invoices) with the settings of the brand; no free arrangement.

Assumptions: layouts are templates per document type and per company; a template change never changes an issued document (it is sealed with the layout it was issued with, project rule); the legal content of a document (seller data, tax lines, numbers, e-invoice data) cannot be moved or hidden by a template; fonts are self-hosted, no third party; one default template per document type is always available and cannot be deleted.

Acceptance criteria:

```gherkin
Scenario: The logo and the columns are arranged and shown at once
  Given the template of the invoice
  When I move the logo to the right and hide the column "Unit"
  Then the preview shows the logo on the right and no "Unit" column

Scenario: Legal content cannot be removed
  When I try to hide the tax lines or the invoice number
  Then the editor refuses and says why

Scenario: An issued document keeps its layout
  Given an invoice issued with template version 1
  When I change the template to version 2
  Then the issued invoice still prints as in version 1

Scenario: The default template can always be restored
  When I choose "Restore the default"
  Then the template is the delivered one and my version is kept in the history
```

Priority Should. Estimate 40 h for invoices and quotes. Dependencies: S-1703 (the preview), the sealing of the layout with the document. Modules: `Invoices`, `Quotes`, `ServiceReports`, core (fonts, brand). Edition: Community. Reviewers: `finance-tax` (legal content of a document, e-invoice), `ux`, `security`, `qa`.

## S-1705 The currency of an invoice draft follows the client, or can be changed by hand

Status 23.12.2026: built (currency button on the draft, notice when the client has another currency, reason on drafts from time or a report, with tests).

Persona: the accountant who writes the invoices of a client whose currency has changed (report of the product owner, 19.12.2026: after the currency of the client changed, the draft of an invoice keeps the old currency, and it cannot be changed by hand).

User story: As the person who writes an invoice, I want the draft to show the current currency of the client, or to let me choose another currency, so that I do not issue an invoice in a currency that is no longer the client's.

What the code does today (facts, read from `Invoices::changeCurrency` and `InvoiceController`): a draft takes the currency of the client (a free invoice) or of the project (a draft from time or a report) **when it is made** and keeps it; a later change of the client does not touch drafts that exist. A manual change exists ("Currency" dialog of the draft): prices are converted at the rate of the day and rounded once. **It is refused** for a draft from time, from a service report or with expenses (`currency_fixed`): their values are frozen in the report and must add up to it, so a second rounding is refused. This is probably the case of the report; it must be confirmed which draft it was.

Assumptions: a draft from time or a report keeps the currency of its **project** by design (the rates, the agreed values and the report are in it), so changing the currency of the client cannot change it; what the person needs there is a clear message that says so and the way out (change the currency of the project, or make the draft again); for a free draft, a change of the client's currency is shown on the draft as a notice "the client now has EUR, this draft is in BAM" with one button to convert; nothing is converted without the person pressing it. Answer of the owner, 19.12.2026: it was a **free invoice**. So the change by hand existed, but only as the item "Currency: BAM" in the "More" menu of the draft, where it was not found. The currency must be visible on the draft itself, as a button beside the amounts, and not hidden in a menu; for drafts from time or a report the place stays but says why it cannot be changed.

Acceptance criteria:

```gherkin
Scenario: The currency of a draft is a visible button, not a menu item
  Given a free invoice draft
  When I open it
  Then the currency stands beside the amounts as a button
  And it is not hidden in the "More" menu

Scenario: A free draft shows that the client's currency differs
  Given a free invoice draft in BAM
  And the client's currency is changed to EUR afterwards
  When I open the draft
  Then a notice says the client now has EUR
  And a button offers to convert the draft at the rate of today

Scenario: A draft from time says why its currency cannot change
  Given a draft made from time of a project in BAM
  When I open the currency dialog
  Then it says the currency belongs to the project and shows how to proceed

Scenario: Nothing is converted silently
  Then no amount of a draft changes unless I confirm the conversion
  And the rate and its day are printed on the document

Scenario: The conversion rounds once
  When I convert a free draft
  Then every price is converted and rounded once, half up, to the minor unit of the new currency
```

Note of 21.12.2026: a project that holds approved time or amounts keeps its currency (FIN-10), so "change the currency of the project" is no way out for such a draft; the dialog says so and points to a new project for further work.

Second note of 21.12.2026 (finance review): the notice and its button are not shown on a correction, whose supply was already invoiced, nor where the converted draft could not be issued (nor while it has no lines or its tax is not known yet, nor to who may not change the draft): a draft with tax stays in the currency the seller owes its tax in (a domestic draft in BAM stays in BAM although the client now has EUR). The currency button and its dialog stay.

Priority Must (a wrong currency on an invoice is a money error). Estimate 12 h. Dependencies: none. Modules: `Invoices`, CRM contract `CompanyDirectory`. Edition: Community. Reviewers: `finance-tax` and `qa` before it is done, `ux`.

## S-1706 An invoice in one currency shows its totals also in a second currency

Status 23.12.2026: built with tests on the branch next-s1706-second-currency (not merged, behind the current branch), not on this one. Blocked: "Not to be merged or released before the accountant confirms it in writing" (questions 17 and 18).

Persona: the accountant who sells in the EU market with an invoice in BAM (observation of the product owner, 19.12.2026: the invoice shows only the exchange rate, not the amount in EUR).

User story: As the person who issues an invoice in BAM to a customer in the EU, I want the document to show the net, tax and gross also in EUR at the printed rate, so that the customer and the tax office of the customer see the amounts without calculating.

What the code does today (read from `InvoiceDoc`, `Invoices::changeCurrency`): a draft that was converted prints one line "Exchange rate: 1 EUR = 1.95583 BAM (date)"; the totals stand only in the currency of the invoice. A second currency on the document does not exist.

Assumptions (need the review of `finance-tax-expert` before anything is built): the converted amounts are an **information** on the document, the legal total stays in the currency of the invoice; they are computed from the totals (not line by line) with the printed rate and rounded once, half up, to the minor unit of the second currency; the second currency is chosen per invoice (default: the currency of the client's market, none for a home customer); an issued invoice keeps the rate and the converted amounts it was issued with (sealed); some states require the tax in their own currency, so the tax line is shown in the second currency as the first thing; the e-invoice data stay in the currency of the invoice.

Acceptance criteria:

```gherkin
Scenario: Totals in a second currency
  Given an invoice in BAM with the second currency EUR and the rate 1 EUR = 1.95583 BAM
  When the document is shown or printed
  Then net, tax and gross also stand in EUR, rounded once to the cent
  And the line with the rate and its day stays

Scenario: The legal total does not change
  Then the amount to pay is the one in BAM
  And the EUR amounts are marked as information

Scenario: An issued invoice keeps its second amounts
  Given an invoice issued with the rate of its day
  When the rate changes later
  Then the issued invoice still shows the old amounts

Scenario: No second currency, nothing shown
  Given an invoice without a second currency
  Then the document looks as before
```

Priority Must for exports to the EU. Estimate 10 h. Dependencies: S-1705 (the currency and the rate on the draft). Modules: `Invoices`, core (exchange rates). Edition: Community. Reviewers: `finance-tax-expert` and `qa-engineer` before it is done (money, tax, rounding), `ux`.

## S-1707 Who bears the costs of a bank transfer is set on the invoice

Status 23.12.2026: built (setting, choice on the draft, printed sentence, e-invoice note, sealed, API). Open: the wording waits for the accountant (question 20: "The sentences are a proposal until question 20 ... is answered").

Persona: the accountant who invoices a customer abroad and wants the full amount to arrive (observation of the product owner, 19.12.2026: there is no setting for who bears the transaction costs).

User story: As the person who issues an invoice, I want to set who bears the costs of the bank transfer (the customer, the seller or both), so that the payment details say it and the customer knows that the full amount must arrive.

What the code does today: no such setting exists (no field, no text on the document).

Assumptions: three choices with the usual banking meaning: the customer bears all costs (the full amount must arrive), shared (each bears the costs of the own bank), the seller bears all; a default per company in the settings of invoices, changeable per invoice while it is a draft; the choice prints as one sentence near the bank details, in the language of the document; it is **information**, it changes no amount and no tax; a received payment that is lower by bank costs is handled by the existing payment note, not by this story; open question for the accountant: the usual wording per language (bs, de, en).

First version (built 21.12.2026):

- A fourth choice "not stated" is the default: nothing is printed until a company chooses one in the settings or on a draft.
- Cancellations and credit notes ask for no payment and hold no choice.
- The sentences are a proposal until question 20 in `docs/decisions/open-tax-questions.md` is answered.

Acceptance criteria:

```gherkin
Scenario: The default comes from the settings
  Given the settings of invoices say "customer bears all costs"
  When I make a draft
  Then the draft has that choice

Scenario: The choice is changed on a draft
  When I choose "shared" on a draft
  Then the document prints the sentence for "shared" near the bank details

Scenario: An issued invoice keeps its choice
  Given an invoice issued with "customer bears all costs"
  When the default in the settings changes
  Then the issued invoice still says the same

Scenario: No amount changes
  Then net, tax and gross are the same for every choice
```

Priority Should. Estimate 8 h. Dependencies: none. Modules: `Invoices`. Edition: Community. Reviewers: `finance-tax-expert` (wording), `ux`, `qa`.

## S-1708 Secrets are write only: no stored value and no password field on the settings pages

Status 23.12.2026: built (a secret setting shows set or not set, the input opens on Replace). Open: the mail settings page, "only after the owner's decision"; the reported refusal of the page was not reproduced.

Persona: the administrator who fills in the settings of the company, also with the help of an assistant program that refuses a page it takes for one with a password field (change request of the product owner, 19.12.2026; the cause is not yet known, see the correction below).

User story: As an administrator, I want secrets (API keys, tokens, mail passwords) to be shown only as "set" or "not set" with a "Replace" button, and the general settings page to hold no password field, so that no stored secret is ever rendered into a form and the company data can be filled in without touching a secret.

What the code does today (read on 19.12.2026, to be confirmed on the staging instance):
- `/admin/settings` is built from the settings schemas of the core and the modules (`resources/settings/settings.schema.json`, `modules/*/settings.schema.json`). A field is rendered as a password field only when its schema marks it `x-secret`. **No schema in the repository marks a field `x-secret` today**, so the settings page has no secret field of its own.
- The page sits behind a fresh password (`RequirePassword`, route group of `admin/settings`). That confirmation page has a password input. This is probably the password input the change request describes: it belongs to the gate, not to the form of the settings. The gate is a fresh password today, not a TOTP code; the request says TOTP, which must be clarified.
- There are **no SMTP or mail server fields in the user interface**: mail is set in the installation (`config/mail.php`, environment). The SMTP field in the request was an assumption (see the correction), so there is nothing to move.
- Other password inputs exist on `Integrations` (the client secret of a sign-in provider), `Users` (new password) and the dialog of an AI provider. They are write only already in the sense that the stored value is not sent back.
- The settings page shows a stored secret as a placeholder "set" or "not set" but still renders a password field.

Assumptions: the general rule of the project holds ("a secret is stored encrypted, never sent to the browser"); the generic rendering of a secret setting changes from a password field to a status line plus a "Replace" button that opens the input; the mail server settings are a **new** page (`/admin/mail`, see BL-137) with the same pattern, only if the owner wants mail settings in the user interface at all (today they are set at installation); the integrations page keeps its place.

Acceptance criteria:

```gherkin
Scenario: The settings page holds no password field
  Given an administrator with a fresh password confirmation
  When I open /admin/settings
  Then the page holds no input of type password
  And a secret setting, if one is declared, shows "set" or "not set" and a "Replace" button

Scenario: A stored secret is never rendered
  Given a secret that is set
  When I open the page
  Then neither the value nor a masked copy of it is in the page or the response

Scenario: Replace
  When I press "Replace", enter a new value and save
  Then the secret is stored encrypted and the status stays "set"
  And the audit log records the name of the secret, not the value

Scenario: An empty field keeps the secret
  Given a secret that is set
  When I save the page without pressing "Replace"
  Then the secret is unchanged

Scenario: Mail still works
  Given mail is sent today
  Then it is sent in the same way after the change
```

Priority Must (security and usability). Estimate 6 h for the generic pattern; the page for mail settings is extra and only after the owner's decision. Modules: core (`Settings`, `SettingsController`, `Settings.vue`). Edition: Community. Reviewers: `security-engineer` (independent of the author), `ux`, `qa`. **Correction of 19.12.2026 (owner):** the SMTP field was never seen, it was an assumption that stood in the change request as a fact. What was seen: the browser tool refused to read and fill `/admin/settings` ("a password box is showing on this page, or this page could not be checked"), and the same refusal came in the client form after the postal code "70176" was typed. So the trigger may be a short numeric value, not a password field. Candidates named by the owner: `input type="password"`, `autocomplete` "current-password" or "one-time-code", a field named like password, secret, token, api_key, pin or code, a short numeric field.

What the code shows for these candidates (read on 19.12.2026): no setting is secret, so the settings page renders no `type="password"` of its own and no `new-password` autocomplete; the only field whose name matches a candidate is `postal_code` of the company profile (the name contains "code"), a short numeric value in a Bosnian address, the same kind of value that triggered the refusal in the client form. So the likely trigger is the postal code field, not a secret. This is a **hypothesis** until the page is checked with the tool.

So the first task of this story is a diagnosis, not a move of fields: reproduce the refusal on the page, find the field, and only then decide the repair (for the postal code: `autocomplete="postal-code"` and `inputmode="numeric"`, so that it does not look like a one-time code; for a real password field: write only as above). If no such field is found, nothing is moved and S-1708 shrinks to the write-only pattern for secrets that may be declared later.

**Result of 21.12.2026 (built, not released).** Checked on a local instance: `/admin/settings` has no input of type password, no `autocomplete` attribute and no secret field; the page is opened by a one time code, not by a password (the text above says otherwise and is out of date). In the built-in browser of the assistant the page was read and filled, a postal code included, without a refusal, so the reported refusal was not reproduced and no field was renamed. Built: a secret setting shows "set" or "not set" and "Replace"; the server side (never sent, empty keeps it, only the name in the audit log) was there already. Still open: the mail settings page (owner's decision).

## S-1709 The company profile holds every field of the documents of the company

Persona: the owner of a company who issues the first invoices from Projektrack (change request of the product owner, 19.12.2026, list of fields of the own company).

User story: As the owner, I want the company profile to hold every field that the documents of the company need, and invoices, quotes, service reports and the imprint to read them from there, so that every document shows correct data of the seller in the languages of the instance.

What the code does today (read from `modules/Invoices/settings.schema.json` on 19.12.2026): the profile of the seller has `legal_name`, `street`, `postal_code`, `city`, `region`, `tax_number`, `vat_id`, `vat_status`, `bank`, `iban`, `bic`, `remittance`, `late_fee`, `contact` with name, phone and email, numbering, design and account numbers. **Not found in the schema, to be checked one by one before anything is added:** the country of the seller, a registration number of the commercial register, the number of the fiscal device, the director, a display name of the brand for documents, a default currency for customers in another market, a default term of payment, the bank cost choice (BL-136), a default note for reverse charge. Which service reports and the imprint read the same fields must also be checked.

Rules for the data (hard): the real data of the company (identifiers, bank account, names, phone) are entered by the owner in the running instance only. They do not go into the repository, tests, seeds, screenshots, the documentation or a commit message. Tests and the demo data use synthetic values. This story and the request carry no real value.

Acceptance criteria:

```gherkin
Scenario: Every field can be saved
  Given an administrator
  When I fill in the fields of the company and save
  Then each value is stored and shown again after a reload
  And each field is checked by its own rule (the IBAN by its check digits, the BIC by its form, the e-mail by its form)

Scenario: The documents read the profile
  Given a filled profile
  When an invoice, a quote and a service report are shown as PDF in bs and en
  Then the seller block of each shows the same data from the profile
  And the imprint reads it too

Scenario: The note for reverse charge
  Given an EU business customer with a valid VAT id and reverse charge
  Then the invoice carries the note of the profile in the language of the document

Scenario: The default term of payment
  Given the default term is 14 days
  When I make a draft
  Then the due date is 14 days after the issue date until I change it

Scenario: An issued document keeps what it showed
  Given an invoice issued with a seller block
  When the profile changes later
  Then the issued invoice still shows the old seller data

Scenario: No real data in the repository
  Then the tests and seeds use synthetic values only
```

Status 21.12.2026 (built, not released): the register number, the register court and the managing directors are settings of the seller, sealed with the document only when filled in (older documents and their hashes stay as they were), printed in the four designs, the quote and the Word files, and written to the e-invoice as BT-30 and BT-33; the IBAN (country, length, check digits), the BIC and the contact e-mail are checked when they are changed, so a value stored before the check does not block saving. Not built (waits): the note for reverse charge (accountant, S-1715), the fiscal device number, the imprint (owner), and the legal name of the profile in the service report. Since 23.12.2026: the default term of payment (company setting, 14 days) prefills new customers only, and a draft can hold its own term. The e-invoice change is not checked by the official validators here: the CI sample run does it.

Priority Must (the first invoices are issued from this data). Estimate 12 h with the checks of every field and the PDF tests. Dependencies: S-1707 for the bank cost choice, BL-034 (the accountant confirms the legal texts and the reverse charge note). Modules: `Invoices`, `Quotes`, `ServiceReports`, core (imprint). Edition: Community. Reviewers: `finance-tax-expert` (mandatory fields of the seller, reverse charge, numbering) and `qa-engineer`, `i18n-localization-expert` (the notes in bs, de, en), `security-engineer` (no real data, bank data).

Note for S-1710 to S-1716: they come from the change request of 19.12.2026 (changes 4 to 10) on the staging instance of version 0.16. The facts below were read in the code on 19.12.2026 and are to be confirmed on the instance where it says so. No real data of the company is in this file.

## S-1710 Work package assignees are work roles, not people

Status 22.12.2026: built (table of package roles in Projects, contract JobRoleCatalog answered by Rates, booking narrowed to holders of a role or named assignees, the role of the package taken as the default job where a person holds several, dialog field, API field, history). Reviewed by finance-tax and qa 22.12.2026, no critical or high finding; tests added. Owner decisions open: (1) a person who holds several jobs may still pick another held job than the one of the package (the grid shows a row per job); the story says the package role prices the time only when it is one of the person's roles, so this is left as it is; (2) a reduction of a draft or a corrected entry is refused after the roles of the package changed so that the person no longer qualifies (same as on a closed package); (3) people without any role in the project are shut out of a package with roles, also for expenses (the dialog says so); (4) the check of the held roles is not date-aware; (5) the contract minimum may count twice when the timer and the grid use different jobs on one day. Also open: no inheritance to sub-packages, roles are not copied by templates and pasting.

Persona: the project lead who plans work packages and prices time by role (change 4).

User story: As a project lead, I want to assign a work package to work roles (for example designer, developer, tester) and not to named people, so that time booked on the package is priced by the role and any person who holds that role can book on it.

Decision of the owner, 21.12.2026: roles can be the same or different per client and project (see S-1719); a package is assigned to roles of its client or project, and the price of booked time comes from the role rate of that client or contract.

What the code does today: the dialog of a work package ("Izvršioci") lists people (`assignee_ids` in `PackageDialog.vue` and `WorkPackageAssignee` by `user_id`). The responsible person ("Odgovorna osoba") is a person and stays so. The work roles with hourly rates exist on the user list and the rate card ("Cijena sata i radna uloga").

Assumptions (need the review of `finance-tax-expert` and `qa-engineer`: they decide the price of booked time): a package can hold roles, people or both during a transition; time booked on a package by a person is priced by the role of the person when it is one of the roles of the package, else by the rule that exists today; a person who holds no role of the package may not book on it unless the package also names the person; existing assignments of people stay and are shown; nothing already booked and approved changes (approved times are immutable); the same roles as in the rate card, no second list.

```gherkin
Scenario: A package is assigned to roles
  Given the roles "Designer" and "Developer"
  When I assign a package to both roles
  Then every person holding one of the roles can book time on it

Scenario: Time is priced by the role
  Given a package assigned to "Developer" and a person holding that role
  When the person books 60 minutes
  Then the time is priced with the rate of the role "Developer"

Scenario: The responsible person stays a person
  Then the field "Odgovorna osoba" lists people

Scenario: Old assignments stay
  Given a package assigned to a person before the change
  Then the person is still shown and may still book

Scenario: Approved time does not change
  Given approved time on a package
  When I change its roles
  Then the approved time keeps its value
```

Priority Must. Estimate 16 h. Modules: `Projects`, `Timesheets`, `Rates`. Edition: Community. Reviewers: `finance-tax-expert`, `qa-engineer`, `ux`.

## S-1711 Numbering of invoices and quotes continues the real series

Persona: the owner who has issued documents outside Projektrack and continues the series in it (change 5).

User story: As an administrator, I want to set the number format of each document type (prefix, year part, padding, next number), so that Projektrack continues the real series without a gap or a jump.

What the code does today: the settings of invoices hold a prefix (`number_prefix`), a first number (`number_start`) and the same for cancellation notes. No setting for the year part or the padding was found; the instance numbers an invoice with four digits. Quotes: to be checked. The rule of the project stands: gapless numbering per tenant and document type.

Assumptions: the format is a pattern with parts (prefix, year, running number with padding), for example prefix + year + three digits; the next number can be raised but never lowered below the highest number issued; the running number may restart each year or not (a setting); a change of the pattern applies to documents issued afterwards and never to an issued one; the check of the legal accountant on numbering stays (`legal_texts_confirmed`).

```gherkin
Scenario: The format is set
  Given the pattern "prefix-year-three digits" and the next number 3
  When I issue an invoice in 2026
  Then its number is the prefix, 2026 and 003, joined as the pattern says

Scenario: Quotes have their own series
  Then quotes have their own pattern and next number

Scenario: The next number cannot go back
  Given the highest issued number is 5
  When I set the next number to 3
  Then the settings are refused and say why

Scenario: No gap and no duplicate
  When two invoices are issued at the same time
  Then they get consecutive numbers

Scenario: An issued document keeps its number
  When I change the pattern
  Then issued documents keep their numbers
```

Status 21.12.2026 (built, not released; it must be released before the first invoice of 2027, or that invoice waits). Ruling of the finance review: gapless numbering stays with the integer counter, the text is only printed from it. Built: settings `number_pattern` and `cancellation_pattern` (tokens `{prefix}`, `{year}`, `{yy}`, `{number}`, `{number:1..6}`; separators `-`, `/` or none; one running number and a year token are required), `number_start_year` (the year the first numbers count for), and for quotes `number_prefix`, `number_pattern`, `number_start`, `number_start_year`. Without a format every number stays byte for byte as before. The first number of a year cannot change once a number of that year is issued (the setting is refused). Two series without a prefix in either format, or with one prefix without a letter, are refused. Issued invoices carry `series_period` and `series_value` (what the number counts), which the nightly check reads for a sealed number; older documents are read from `PREFIX-YEAR-NNNN`, so no backfill was needed. Also refused after the reviews: a first number without a year once numbers exist, a start year that is neither this nor the next year, and a prefix directly next to the running number (`A1`+`2` and `A`+`12` would print the same). Known and accepted: the series columns are not part of the sealed content, so a database change that swaps two of them is not seen by the nightly check (a changed value is); the series follows the tenant time zone at the moment of issuing. Not built: the numbering that does not restart each year (the accountant has not confirmed it), raising the next number after documents were issued (accountant), a reason field when a first number is set mid-way. A `/` becomes `-` in file names.

Priority Must (the first real invoices continue the series). Estimate 12 h. Modules: `Invoices`, `Quotes`, core settings. Edition: Community. Reviewers: `finance-tax-expert` (numbering law, no gaps), `qa-engineer`. If the settings are on `/admin/settings`, S-1708 applies.

## S-1712 One re-confirmation unlocks the protected areas for a grace period

Status 23.12.2026: built, not released: the period is a company setting (5 to 60 minutes, default 15), starts again with each protected action and ends 60 minutes after the confirmation at the latest; sensitive actions need a confirmation given for them, used once within 5 minutes (issuing, cancelling, crediting, correcting, the fiscal number after issue; users, roles and two-factor reset; API tokens, connections, providers, webhooks, mailbox, new secrets; a change of the company's bank details (bank, IBAN, BIC, also when cleared); linking a sign-in account; payee account; erasing a prospect; data reset pages; a longer period, also by leaving the field empty); every confirmation and period is in the audit log and gives the session a new ID; API tokens and two-factor sign-in behave as before. The findings of the security review (M1, M2, L1 to L4) are worked in, with tests. Not built: "trust this device for 30 days" (optional in the assumptions). Open for the owner: whether project members and project roles, the bank downloads (with the transfer file) and deletion of everyday records should also ask each time. Not run yet: the full Pest run, the browser tests, the retest by `security-engineer` and the reviews of `ux` and `qa`.

Persona: the administrator who is asked for a new code again and again within minutes (change 6).

User story: As an administrator, I want one re-confirmation to unlock all protected areas for a grace period, and to be asked only for really sensitive actions, so that I do not wait for the next code every time.

What the code does today (read, to be confirmed on the instance): `/admin/settings`, `/admin/users` and other areas are behind a fresh password (`RequirePassword`); changing the fiscal receipt number asks for the password again (message `errors.fiscal_confirm`). The request says TOTP code; the code says password for these; which gates ask for a one-time code is to be checked.

Assumptions: one confirmation opens all protected areas for a grace period of 15 minutes by default, sliding while the person works, configurable by the administrator (5 to 60 minutes); always asked again, regardless of the grace period, for secrets, users and roles, issuing and cancelling an invoice and deleting data; not asked for editing a field of a draft such as the fiscal receipt number; "trust this device for 30 days" at sign-in is a separate, optional step and needs the review of `security-engineer` (ASVS L3 for authentication, sessions and permissions); every re-confirmation and every grace period is in the audit log.

```gherkin
Scenario: One confirmation, several areas
  Given I confirmed within the grace period
  When I open the settings and then the users
  Then I am not asked again

Scenario: The grace period slides
  When I keep working
  Then the period starts again with each protected action

Scenario: Sensitive actions always ask
  Given I confirmed a minute ago
  When I issue an invoice
  Then I am asked again

Scenario: A draft field does not ask
  When I change the fiscal receipt number of a draft
  Then I am not asked for a confirmation

Scenario: The period is configurable
  When the administrator sets 30 minutes
  Then the grace period is 30 minutes
```

Priority Should. Estimate 10 h. Modules: core (authentication, `RequirePassword` gates), `Invoices`. Edition: Community. Reviewers: `security-engineer` (independent of the author), `ux`, `qa`.

## S-1713 First setup in one guided wizard

Status 22.12.2026: built as a guided page (/setup) over the steps of the getting-started list in the order of a first setup, with three new steps (logo and colours, invoice numbers, legal notes), progress, skip and resume; each step opens its own page. Since 23.12.2026: it opens by itself once, when an administrator of a new company first reaches the dashboard (companies that exist at the update are not sent there). Not built: the forms shown inside the wizard.

Persona: the first administrator of a new tenant (change 7).

User story: As the first administrator, I want one guided wizard for the first setup, so that I do not have to find eight separate pages and see what is still open.

What exists today: the pages Postavke, Brend, Dizajn fakture, Cijene sata, Radne uloge, Korisnici, Klijenti, Projekti and numbering are separate. A component `TourStep.vue` exists in the frontend; whether it serves this is to be checked.

Assumptions: steps (1) company profile, (2) brand and invoice design, (3) numbering, (4) work roles and hourly rates, (5) invite people and assign roles, (6) first client, (7) first project with work packages, (8) the accountant confirms the legal notes; each step is the existing page or its form shown in the wizard, not a copy; the wizard starts at the first sign-in of the first administrator, has progress, can be skipped and resumed; afterwards a checklist on the dashboard shows the open steps; no step is mandatory; a person without the permission of a step sees it as done by somebody else or hidden.

```gherkin
Scenario: The wizard starts once
  Given the first administrator signs in the first time
  Then the wizard opens at step 1

Scenario: Skip and resume
  When I skip the wizard at step 3
  Then I can resume at step 3 from the dashboard

Scenario: The checklist shows what is open
  Given steps 1 and 2 are done
  Then the dashboard lists steps 3 to 8 as open

Scenario: Steps use the real forms
  When I save step 1
  Then the company profile is saved as on its own page
```

Priority Should. Estimate 40 h. Dependencies: S-1709, S-1711. Modules: core, `Crm`, `Projects`, `Rates`, `Invoices`. Edition: Community. Reviewers: `ux`, `i18n`, `qa`, `product-owner`.

## S-1714 A short product tour per role

Status 23.12.2026 (built, not released): a small card of four to six steps chosen by what the person may do (permissions of enabled modules), with a link to each place, Next, Back, Skip and Escape; finished or skipped is remembered per person (web and API route), restart from the help panel; strings in bs, en and de. People who existed before the update see it once too. Not checked: the browser tests, a look on real tablets, the reviews of `ux`, `i18n` and `qa`; other languages than bs, en and de fall back.

Persona: a first-time user: administrator, project lead, team member, accountant (change 8).

User story: As a new user, I want a short tour that shows the most important places for my role, so that I find booking time, my tasks, approvals, quotes and invoices without help.

Assumptions: 4 to 6 steps per role; skippable at every step; restartable from the help menu; every text is a string in bs and en (and the other languages) as any string; the tour never blocks the screen behind a modal that cannot be closed (Escape and a visible close button always work); it works on a tablet in both orientations; it is not shown again after it was finished or skipped; no external service.

```gherkin
Scenario: The tour fits the role
  Given a team member signs in the first time
  Then the tour shows booking time and my tasks
  And it does not show the administration

Scenario: Skip at any time
  When I press Escape or "Skip"
  Then the tour closes and does not start again by itself

Scenario: Restart
  When I choose "Start the tour" in the help menu
  Then the tour of my role starts

Scenario: Nothing is blocked
  Then I can use the page behind the tour step
```

Priority Could. Estimate 24 h. Modules: core. Edition: Community. Reviewers: `ux`, `i18n`, `qa`.

## S-1715 Legal notes of a document are editable per tax case and language

Written answer of the accountant, 22.12.2026 (passed on by the owner): the note on services to a business abroad is correct for this seller; a Bosnian and English note on the reverse charge is wanted beside the German one; every invoice must carry the fiscal receipt number; the number series may continue. Owner, 22.12.2026: the notes are written in Bosnian and English unless the invoice is in German. This replaces points (2) and (3) of the oral answer below.

Status 22.12.2026: built for a seller in Bosnia and Herzegovina: no invoice is issued without the fiscal receipt number; notes in English and Bosnian (a German document: German and Bosnian as before); the German reverse charge wording stays on German documents; quotes follow the same languages. Texts per tax case and language can already be changed by who holds the right to override legal notices (text editor of the language); a test shows that new invoices use the changed sentence, issued ones keep theirs and the change is audited. Open: whether a cancellation or credit note needs a fiscal receipt number of its own on the document (BL-128), and whether the number of the fiscal device must be printed.


Persona: an administrator of any company that uses Projektrack, and the accountant who confirms the texts (change 9 and the reported answer of the accountant).

User story: As an administrator, I want to edit the legal notes of invoices per tax case and per document language, with the current texts as defaults, so that every company prints its own correct notes and an invoice is printed in one language.

What was found on the instance (staging 0.16, draft preview, client in the EU, document language English): the note of the seller's country is printed twice, in English and in Bosnian; the reverse charge note is printed only in German. To be confirmed in the code which texts are fixed in the language files (`invoices:legal.*`) and which are editable.

Answer of the accountant, given **orally** and reported by the owner on 19.12.2026. It is not yet in writing: the owner asks the accountant for a written confirmation (see BL-034), and the notes below are not built, and no default text is changed, before it exists: (1) the note of Bosnia and Herzegovina is correct for the seller, but the company is one tenant of many, so the texts must be editable per tax case (domestic, EU business, non-EU business, private person, exempt, public sector) and per document language, with the current texts as defaults; (2) the reverse charge note does not need to be German, it is printed in the document language; (3) the fiscal receipt number is not mandatory, the fiscal receipt is printed separately by the fiscal device: keep the field as an option and drop the "must enter before issuing" warning, and do not block or remind when it is empty; (4) numbering continues the series (S-1711).

Assumptions: a text is chosen by tax case and document language and printed once; German wording only for a German document; a missing text for a language falls back to the default of the product in that language, never to another language; an issued invoice keeps the texts it was printed with; a change of a text is audited; the defaults for a new language come from the language files; the legal check of the texts stays with the accountant (`legal_texts_confirmed`).

```gherkin
Scenario: A note is printed once, in the document language
  Given an invoice to an EU business customer, document language English
  Then the note of the seller is printed once, in English
  And the reverse charge note is printed in English, with the legal basis

Scenario: German only for a German document
  Given the document language is German
  Then the reverse charge note is printed in German

Scenario: The texts are editable
  When the administrator edits the note for "EU business" in English
  Then the next invoice for that case uses the new text

Scenario: Defaults and fallback
  Given no own text for a case and language
  Then the default of the product in that language is used

Scenario: The fiscal receipt number is optional
  Given an invoice draft without a fiscal receipt number
  When I issue it
  Then no warning blocks or nags me

Scenario: An issued invoice keeps its texts
  When a text is changed later
  Then the issued invoice still prints the old text
```

Priority Must (legal texts of the first real invoices). Estimate 24 h. Dependencies: BL-034 (confirmation by the accountant), S-1709. Modules: `Invoices`, `Quotes`, core (languages). Edition: Community. Reviewers: `finance-tax-expert` (mandatory), `i18n-localization-expert`, `qa-engineer`.

## S-1716 The icons of the collapsed sidebar are large enough

Status 23.12.2026: built (larger targets and icons, dividers, tooltip, active item; browser test).

Persona: any user of a collapsed navigation, on a tablet in particular (change 10).

User story: As a user, I want the icons of the collapsed sidebar to be large and easy to tell apart, so that I hit the right item and know where I am.

Assumptions: icons 20 to 24 px, click target at least 40 by 40 px (WCAG 2.2, target size); more space between items and a visible divider between the groups (work, time, finance, administration); a tooltip with the name on hover and on keyboard focus; the active item is clearly marked; it works with right to left languages; touch devices have no hover, so the name is also shown on a long press or in the open sidebar.

```gherkin
Scenario: Size of the target
  Given the sidebar is collapsed
  Then every item has a click target of at least 40 by 40 px
  And its icon is at least 20 px

Scenario: Groups are visible
  Then a divider separates the groups

Scenario: Name on focus
  When an item gets keyboard focus or hover
  Then a tooltip shows its name

Scenario: The active item is clear
  Then the active item is highlighted in the collapsed sidebar
```

Priority Should. Estimate 4 h. Modules: core (`AppSidebar.vue`, `NavMain.vue`). Edition: Community. Reviewers: `ux`, `qa` (screens at 768 and 1024 px in both orientations).
