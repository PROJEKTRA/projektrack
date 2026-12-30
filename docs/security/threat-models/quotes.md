# Threat model: Quotes

| Field | Value |
|---|---|
| Module key | `quotes` |
| Edition | Community |
| Version of this model | 4 |
| Last updated | 25.12.2026 |
| Authors | backend-engineer |
| Independent reviewer | security-engineer |
| Status | Draft |
| Related ADRs and stories | ADR-0002, ADR-0004, docs/stories/0.9/E15-should-have.md (S-0995 to S-0997), S-0987 (shared links), BL-079 |

Rules: synthetic examples only; every threat has an owner, a mitigation and a test or review gate that verifies it. Open high risks block the milestone.

---

## 1. Scope and assets

- What the module does: a person writes a quote with versions and costing, seals and sends it. The customer reads it behind a link without an account and accepts or declines. An accepted quote becomes a project with a contract, a budget and agreed rates.
- In scope: `modules/Quotes` and the contracts `ProjectStarter`, `ProjectOrigin`, `RoleRates` and `DocumentBasis` it uses.
- Out of scope: the token, the password and the limits of shared links (core, S-0987), tax rules (Invoices model).

| Asset | Classification | Why it matters |
|---|---|---|
| Costs and margin | confidential | Must never reach the customer or a person without `rates.view_cost`. |
| Prices of a customer | confidential | Competitors and other customers must not see them. |
| Sent version and the decision | evidence of a contract | Must not change afterwards. |
| Link to a quote | secret | Whoever has it can accept in the name of the customer. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| Anonymous visitor with a link | Low | `GET /s/{token}`, `/s/{token}/pdf`, `POST /s/{token}/accept`, `/s/{token}/decline` |
| `quotes.view` | Medium | `GET /quotes`, one quote, PDF, Word |
| `quotes.create`, `quotes.send`, `quotes.convert` | Medium | Write, discard; send, make a link, enter a decision; make the project (also needs `projects.create`) |
| `rates.view_cost` | High | Costs on the page, `GET /quotes/{quote}/costing`; with `quotes.create` also `POST` of a changed sheet |
| API client | Medium, scope bound | `/api/v1/quotes`, scopes `quotes:read` and `quotes:write`; costs also need `rates:read` |

## 3. Threats

Rate likelihood (L) and impact (I) as 1 (low) to 3 (high); risk = L x I.

| ID | Category | Threat | L | I | Risk | Mitigation | Verification | Status |
|---|---|---|---|---|---|---|---|---|
| I-01 | Information disclosure | Costs or the margin reach the customer through the page, the files or the sealed content. | 2 | 3 | 6 | The sealed content never holds a cost; the guest page and the files are made from it only. | `QuoteTest.php` "writes PDF and Word in the language of the customer and never shows a cost", "shows the customer the quote behind the link without costs, and takes the decision once" | Mitigated |
| I-02 | Information disclosure | A user without `rates.view_cost` reads costs. | 2 | 2 | 4 | Costs are left out of every answer, the costing needs the permission, and for a token the scope `rates:read` too. Costs such a user sends are ignored. | "hides costs and the margin from who may not see them, and keeps them when that person saves", "works over the API with the scopes it needs" | Mitigated |
| I-03 | Information disclosure | Quotes of another tenant. | 1 | 3 | 3 | Tenant scope on every table, composite foreign keys. | `CrossTenantHttpTest.php` | Mitigated |
| I-04 | Information disclosure | A project lead sees quotes for customers of other project leads. | 2 | 1 | 2 | Quotes exist before a project, so they have no project team. Who should not see them gets a role without `quotes.view`. | Review | Accepted |
| T-01 | Tampering | A sent version is changed after the customer saw it. | 2 | 3 | 6 | Models refuse changes of sent versions and their lines; the content is stored with its SHA-256 hash and checked on every read; changes make the next version. | "refuses every change of a sent version, its lines and its removal", "keeps a sent version and makes the next one from changes" | Mitigated |
| T-02 | Tampering | The customer accepts an offer that was replaced, decided or has expired, or two people decide at once. | 2 | 2 | 4 | Sending a newer version revokes the links to older ones; a decision locks the quote and checks state and day again. | "ends the link of a version that a newer one replaces", "shows a sent quote as expired the day after its last day and takes no acceptance then" | Mitigated |
| T-03 | Tampering | Text of a line runs as a formula in the costing. | 2 | 2 | 4 | Texts are written as text cells. | "exports the costing with formulas that give the totals of the quote" | Mitigated |
| S-01 | Spoofing | Somebody who got the link accepts in the name of the customer. | 2 | 2 | 4 | Links go only to known contacts or are handed over on purpose, nobody is preselected, live as long as the offer and can be ended at once; every use is logged with the link; the decision keeps through whose link it came; the creator is told about every decision. | "mails the PDF with a link only to contacts of the customer", "ends every link at once" | Residual |
| R-01 | Repudiation | The customer denies the acceptance, or a user invents one. | 2 | 2 | 4 | Name, day, note, the link used and whether it was made online or entered by which user are kept; the hash-chained audit log also holds the hash of the content and the chosen items. | "keeps through which link a decision came" | Mitigated |
| T-04 | Tampering | Somebody sends or overwrites a draft that a colleague changed meanwhile. | 2 | 2 | 4 | Saving and sending carry a hash of what was seen, on a draft also of its look with the texts of header and footer (S-1853), and are refused when it differs. | "saves and sends nothing over a change nobody saw"; `DocumentLooksTest.php` "lets a quote choose while it is a draft" | Mitigated |
| E-01 | Elevation of privilege | Somebody makes projects and rates through a quote without the right to. | 1 | 2 | 2 | `quotes.convert` and `projects.create` are both needed; runs once per quote. | "makes a project with contract, budget, packages and the agreed rates, once", `CrossTenantHttpTest.php` | Mitigated |
| T-08 | Tampering | A crafted or stale costing sheet changes a quote unseen: other prices than shown, a sum of its own, another quote or version (S-1849). | 2 | 2 | 4 | Only quantity, cost, price and discount of lines the quote has are read, as numbers within the limits of the form; sums are worked out again. The hidden mark names quote and version, both are checked. Mark and values can be forged by whoever may change the quote anyway. Nothing counts before a trial run, whose `seen`, of the quote and of the file, must fit when it is taken over; the quote is locked before anything of it is read, so nobody sends it in between; a number is judged by its form before it is read, so a huge power takes no memory; at most 1,000 rows; a line changed in both is asked for. The file is read by `TableFile` with its limits (D-01 and I-01 of `core-administration.md`). `quotes.create` and `rates.view_cost`, for a token `quotes:write` and `rates:read`. | `CostingReadTest.php` | Mitigated |
| D-01 | Denial of service | Large quotes or many files use up the server. | 1 | 2 | 2 | 200 lines per quote, amounts with an upper limit, `throttle` on files, sending and links, ten files a minute per link. | "refuses bad figures", "makes at most ten files a minute through one link" | Mitigated |
| I-05 | Information disclosure | The search finds quotes for somebody who may not see them (S-1792). | 1 | 3 | 3 | The source asks for `quotes.view` and the module, and starts from the tenant scope. | `tests/Feature/Search/GlobalSearchTest.php` | Mitigated |
| I-06 | Information disclosure | A file from inside reaches somebody it was not meant for: through the link, a copy of the quote or another quote (S-1835). | 2 | 3 | 6 | The link opens a file only by its number on that sealed version and ends with the link; 30 downloads per link and minute, each logged; drafts have no link; a file is found only through its own quote and the right to quotes; a copy of a quote takes none along. | "mails the files, offers them by the link", "lets only who writes quotes change them" | Mitigated |
| T-05 | Tampering | A file is replaced after sending, or malware goes to a customer. | 1 | 3 | 3 | Hash of each file in the sealed content, compared with the bytes before mailing and offering; the model refuses changes; a file the scan locked is neither sent nor offered, and downloads carry a sandbox policy. | "seals them with the version", "neither sends nor offers a file the virus scan found infected" | Mitigated |
| E-02 | Elevation of privilege | Somebody goes around the approval of a second person: over the API, a rule, a version of their own, a yes for something else, or by approving their own quote (S-1890). | 2 | 3 | 6 | The question is asked inside `Quotes::send()`, the only place that seals a version, and compares the hash of the draft as it is sent. The yes is for one hash, is used up once and falls with any change. Nobody answers who asked, wrote it or changed any version of it (from the audit log, which has every change). The audit log names the question, the version, its hash, the amount of the company and the rate at each step, and "sent" names the question it used; the reason stays out of it. The setting needs two active people with `quotes.approve`; changing or clearing it asks who you are and is closed to API tokens, and so is the answer for tokens of an app. Not prevented: several small quotes for one job, and two people who work together. | `modules/Quotes/tests/QuoteSecondLookTest.php` | Mitigated |

## 4. Residual risks

| Risk | Why it may be accepted | Accepted by | Review date |
|---|---|---|---|
| S-01 | A link is a simple electronic acceptance, not a signature. The seller sees who is named and can ask back before work begins. | Open: product-owner | 31.01.2027 |
| I-04 | Roles solve it today; quotes with their own access list are BL-079. | Open: product-owner | 31.01.2027 |

## 5. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 10.12.2026 | Initial model | security-engineer |
| 2 | 10.12.2026 | After the independent review: links that end, the link and hash of a decision, files per link, seen drafts | security-engineer (retest pending) |
| 3 | 21.12.2026 | S-1724: while the policy for external sharing is on, a copied link names its recipient, who is judged and kept on the link (also for sign-off links); the address is removed when a prospect is erased and with the link's log entry. Not verified: where the link is really sent. | security review of 21.12.2026 |
| 4 | 25.12.2026 | Search (S-1792) | Findings of the security review of 25.12.2026 repaired, retest open |
| 5 | 26.12.2026 | Files on a quote (S-1835) | security-engineer (review of 26.12.2026, 1 medium and 1 low repaired) |
| 6 | 26.12.2026 | Costing read back from the file (S-1849, T-08) | Findings of the security review of 26.12.2026 repaired |
| 7 | 26.12.2026 | The look of a draft is part of what was seen (S-1853, T-04) | security-engineer (review of 26.12.2026, 1 low repaired) |
| 8 | 29.12.2026 | Approval of a second person from an amount on (S-1890, E-02) | Open |
