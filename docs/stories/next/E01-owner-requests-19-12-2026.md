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

## S-1701 Show a person only the projects, boards and pages they are given

Persona: the project lead (and the administrator) who gives work to people inside and outside the team; the team member who should see only their own work.

User story: As a project lead, I want to give each member of the team access to exactly the projects, boards and, once the wiki exists, pages I choose, so that a member sees only their own project and board and nothing else.

What exists today (facts from the code, to build on, not to redo): roles and project roles with field-level permissions (S-0906); a member sees only the projects they belong to (`Access::visible`); the search, the task list and the digest respect that (BL-124 repaired the digest and the search in this release).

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

Persona: the accountant, the sales person and the project lead, who check a quote, an invoice or a report before they send or sign it.

User story: As a person who works with documents, I want every document, including invoices and quotes, to open in a window over the page and not in a new browser tab with a bare PDF, so that I see it, can scroll through it, and close it to land where I was.

What exists today: a PDF of a draft opens as a download or a new tab; the gap analysis names "no inline preview in the page" (`docs/product/gap-quotes-invoices.md`).

Assumptions: the preview uses the browser's own PDF viewer inside a dialog of the page (no library, no third party, no CDN: the rules of the project); a page of the same origin is allowed in the policy for frames only for this path; on a phone and where the browser has no viewer the window offers the download; the keyboard closes it (Escape), focus returns to the button that opened it; the window title says document type and number.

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

Priority Must (a wrong currency on an invoice is a money error). Estimate 12 h. Dependencies: none. Modules: `Invoices`, CRM contract `CompanyDirectory`. Edition: Community. Reviewers: `finance-tax` and `qa` before it is done, `ux`.

## S-1706 An invoice in one currency shows its totals also in a second currency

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

Persona: the accountant who invoices a customer abroad and wants the full amount to arrive (observation of the product owner, 19.12.2026: there is no setting for who bears the transaction costs).

User story: As the person who issues an invoice, I want to set who bears the costs of the bank transfer (the customer, the seller or both), so that the payment details say it and the customer knows that the full amount must arrive.

What the code does today: no such setting exists (no field, no text on the document).

Assumptions: three choices with the usual banking meaning: the customer bears all costs (the full amount must arrive), shared (each bears the costs of the own bank), the seller bears all; a default per company in the settings of invoices, changeable per invoice while it is a draft; the choice prints as one sentence near the bank details, in the language of the document; it is **information**, it changes no amount and no tax; a received payment that is lower by bank costs is handled by the existing payment note, not by this story; open question for the accountant: the usual wording per language (bs, de, en).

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

Persona: the administrator who fills in the settings of the company, also with the help of an assistant program that cannot work on a page with a password field (change request of the product owner, 19.12.2026).

User story: As an administrator, I want secrets (API keys, tokens, mail passwords) to be shown only as "set" or "not set" with a "Replace" button, and the general settings page to hold no password field, so that no stored secret is ever rendered into a form and the company data can be filled in without touching a secret.

What the code does today (read on 19.12.2026, to be confirmed on the staging instance):
- `/admin/settings` is built from the settings schemas of the core and the modules (`resources/settings/settings.schema.json`, `modules/*/settings.schema.json`). A field is rendered as a password field only when its schema marks it `x-secret`. **No schema in the repository marks a field `x-secret` today**, so the settings page has no secret field of its own.
- The page sits behind a fresh password (`RequirePassword`, route group of `admin/settings`). That confirmation page has a password input. This is probably the password input the change request describes: it belongs to the gate, not to the form of the settings. The gate is a fresh password today, not a TOTP code; the request says TOTP, which must be clarified.
- There are **no SMTP or mail server fields in the user interface**: mail is set in the installation (`config/mail.php`, environment). So "move the SMTP fields" has nothing to move yet.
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

Priority Must (security and usability). Estimate 6 h for the generic pattern; the page for mail settings is extra and only after the owner's decision. Modules: core (`Settings`, `SettingsController`, `Settings.vue`). Edition: Community. Reviewers: `security-engineer` (independent of the author), `ux`, `qa`. Open question to the owner: where exactly was the SMTP field seen, and is the "password input" the confirmation page of the gate?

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

Priority Must (the first invoices are issued from this data). Estimate 12 h with the checks of every field and the PDF tests. Dependencies: S-1707 for the bank cost choice, BL-034 (the accountant confirms the legal texts and the reverse charge note). Modules: `Invoices`, `Quotes`, `ServiceReports`, core (imprint). Edition: Community. Reviewers: `finance-tax-expert` (mandatory fields of the seller, reverse charge, numbering) and `qa-engineer`, `i18n-localization-expert` (the notes in bs, de, en), `security-engineer` (no real data, bank data).
