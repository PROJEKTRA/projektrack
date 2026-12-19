# Next release: stories from the requests of the product owner, 19.12.2026

Status: stories written before any code, as the product owner ordered on 19.12.2026 ("for every feature request a user story first, then the implementation"). Nothing here is built yet. The release number and its name are the owner's.

Reading rules: the format is that of `docs/stories/0.9` (persona, user story, Gherkin criteria, priority, estimate in ideal developer hours, dependencies, modules, edition, reviewers). Reviewers: `security` for permissions, isolation and files; `finance-tax` for anything that is, or prints, an invoice or a quote; `ux` for every screen; `qa` for every story. Assumptions are stated openly; where one is wrong, the story changes, not the code first.

| ID | Title | Priority | Estimate (h) | Backlog |
|---|---|---|---|---|
| S-1701 | Show a person only the projects, boards and pages they are given | Must | 30 | BL-130 |
| S-1702 | Preview every document in a window of the page | Must | 14 | BL-131 |
| S-1703 | A visual editor with a live preview for every document draft | Should | 40 | BL-132 |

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

## S-1703 A visual editor with a live preview for every document draft

Persona: the person who writes quotes and invoices every day.

User story: As the writer of a document, I want to change a draft in an editor that shows the document as it will print, updating while I type, so that I see the result of every change and need not open a PDF to check it.

Assumptions (open question to the owner, because "visual editor" can mean two things): the first version is **editing with a live preview** (texts, lines, discount, references and notes on the left, the document as printed on the right, one window on a tablet in landscape and two steps on a phone); a **designer of the layout** (logo position, columns, fonts) is a second step and not part of this story. Only drafts are edited: an issued invoice, an approved time and a sent quote version are immutable (project rule) and open read only. All amounts come from the server's money logic (integer minor units); the preview never calculates a tax or a total in the browser on its own.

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
