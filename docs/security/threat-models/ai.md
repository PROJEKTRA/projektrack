# Threat model: AI functions

| Field | Value |
|---|---|
| Module key | `ai`; `command_window`, `quote_drafts` and the AI step of `automation_pro` use it |
| Edition | Community; the assistant (`command_window`), quote drafts and AI steps of rules Business |
| Version of this model | 8 |
| Last updated | 30.12.2026 |
| Authors | security-engineer |
| Independent reviewer | Open for the whole text; security-engineer read the repairs of 25.12.2026 |
| Status | Draft |
| Related ADRs and stories | ADR-0002, ADR-0003, ADR-0009, PRD-AI-01 to PRD-AI-09, PRD-AI-15, PRD-AI-17, S-1723, S-1759, S-1773, S-1861 to S-1866, BL-104, BL-174 |

Rules: synthetic examples only; every threat has an owner, a mitigation and a test or review gate that verifies it. Open high risks block the milestone.

This model was written by reading the code. Line numbers are those of commit 427fadce; what 0.30 added (documents and pictures) names files without lines. Tests named here exist; they were not run for it. Paths without a folder are below `modules/Ai/`; tests without a file are in `modules/Ai/tests/AiTest.php`; "Window" stands for `ee/modules/CommandWindow/tests/CommandWindowTest.php`, "Pro" for `ee/modules/AutomationPro/tests/AutomationProTest.php`.

---

## 1. Scope and assets

- What the module does: a company can connect a provider of AI models of its own choice. Then the product offers a clearer description of a time entry, a draft of a status report, a draft of a quote, an assistant that turns typed commands, documents and pictures into filled forms, and a step in rules. All calls go through one gateway.
- In scope: `modules/Ai`, `app/Ai`, `ee/modules/CommandWindow`, `ee/modules/QuoteDrafts`, `ee/modules/ServiceDesk/Domain/ReplyDraft.php`, `ee/modules/ServiceDesk/Domain/Sorter.php`, `ee/modules/AutomationPro/Domain/AiStep.php`, what `modules/Timesheets` and `modules/Projects` send.
- Out of scope: what a provider does with the data (a matter of the contract of the company), apps of people that connect by themselves, rules in general (Automation model).

| Use | Data categories | What becomes of the answer |
|---|---|---|
| `timesheets.improve` | texts | Fills the field, the person saves |
| `projects.status_report` | hours; texts if allowed | Fills the draft of the report, the person saves |
| `quote_drafts.draft` | texts; customers and hours if allowed | Fills the form of the quote, without prices |
| `servicedesk.reply` | texts: subject and messages both sides read | Fills the field of the reply, the person sends it |
| `servicedesk.sort` | texts: title and first text of a request; names of kinds and queues in the task | Kind, queue and priority: a proposal a person takes, or set by itself for a rule of who has `ai.automate` |
| `command_window.command` | commands | Filled forms, up to 20, each confirmed by the person |
| `command_window.document` | documents | The same, only for what the person chose the document for |
| `command_window.picture` | pictures | Text beside the picture, which the person compares; from there a document |
| `automation_pro.steps` | rules | A word for the steps after it; needs an approval before it leaves |

| Asset | Classification | Why it matters |
|---|---|---|
| Texts that are sent | confidential, partly personal | They leave the company for a provider. |
| Key of a provider | secret | Whoever has it spends the money of the company. |
| Budget | financial | Calls cost money. |
| Log of calls | evidence | It shows who sent which kind of data where. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| `ai.use` (by default administrator, controller, project lead, employee) | Medium | `/timesheets/improve`, the draft of a status report, `/quotes/{quote}/proposal` with `quotes.create`, `/command-window` |
| `ai.automate` (administrator) | High | The AI step in a rule, also the one that sorts requests |
| `ai.settings.manage` (administrator) | High | `/admin/ai` after the password |
| API client | Medium, scope bound | `/api/v1/ai` with `ai:read` and `ai:write`; the uses with the scopes of their modules |
| Author of a text that is sent: customer, user, caller of a hook | Low | Request of a customer in a quote, title of a task, text of a hook |
| Provider of models | Low | Its answer |

## 3. Threats

Rate likelihood (L) and impact (I) as 1 (low) to 3 (high); risk = L x I.

| ID | Category | Threat | L | I | Risk | Mitigation | Verification | Status |
|---|---|---|---|---|---|---|---|---|
| I-01 | Information disclosure | Data goes to a provider although nobody wanted it. | 2 | 3 | 6 | Off by default. A call needs the module, the right, the switch and a use that is set up with a provider and its required categories (`Domain/AiGateway.php:40-43,117-125`). Switching on needs a confirmation each time and is audited. | "sends nothing until everything is switched on"; Window "is not there until AI is set up for it, and asks nobody" | Mitigated |
| I-02 | Information disclosure | A kind of data goes out that the administrator did not allow. | 2 | 3 | 6 | The gateway takes only the categories that are allowed and known to the use (`AiGateway.php:52`). | "keeps keys to itself and reaches only public servers and those the operator named" for the settings; review for the filter | Mitigated, rest AIG-2 |
| I-03 | Information disclosure | Names, addresses and numbers of people go out. | 3 | 2 | 6 | On by default: names of users as they are written in their account, mail addresses, phone numbers and IBANs are replaced and put back (`Domain/Redactor.php`). A number written like a day, such as 01.02.27, stays: a day is needed more often. A text the patterns fail on is not sent. | "hides addresses, numbers and names and puts them back", "hides a telephone number that begins like a day", "does not take a day for a telephone number", "refuses a text it cannot hide instead of sending it as it is" | Mitigated, rest accepted below |
| I-04 | Information disclosure | A key is read or sent to another server. | 1 | 3 | 3 | Encrypted, never shown again, only a print of it. A kept key does not follow to another host (`Http/AiController.php:174-182`). Changing a provider asks for the password each time. | "keeps keys to itself and reaches only public servers and those the operator named" | Mitigated |
| I-05 | Information disclosure | The address of a provider leads into the network of the operator. | 2 | 3 | 6 | Only public servers over https (`app/Support/PublicAddress.php`), or one the operator of the installation has named with scheme, host and port (`Domain/ModelClient.php:32-47,107-115`). No redirects. What a provider says about an error is not shown. | The same test; `tests/Feature/Security/PublicAddressTest.php` | Mitigated |
| I-06 | Information disclosure | The assistant tells a person what they may not see. | 2 | 2 | 4 | Only the typed text is sent. Names and numbers are looked up afterwards among what the person may see; a token needs the scopes for it (`ee/modules/CommandWindow/Domain/Interpreter.php:54,66-80`). | Window "sends only the typed text, proposes a filled task and makes it only when confirmed", "matches only what the person may see, and asks on several projects", "never finds anything of another company", "names no records over the API to a token that may not read them (S-1723)", "says that somebody may not, without showing figures", "names no customers or projects to a token without the scope for them (review of 0.30)". What was said is forgotten when nobody or somebody else is signed in, also over a page without the button (`resources/js/lib/assistant.ts`; "forgets it also when the other person comes over a page without the button"). | Mitigated |
| I-07 | Information disclosure | Settings or log of another company. | 1 | 3 | 3 | Tenant scope on all four tables. | "has tables of its own for every company"; `tests/Feature/Tenancy/CrossTenantHttpTest.php` | Mitigated |
| I-08 | Information disclosure | A document goes to a provider although only the person was to see it, or more of it than they think. | 2 | 3 | 6 | A use and a category of its own, off until an administrator allows them, also where commands are allowed. The text is taken out on the server and shown; only what the person leaves in is sent, at most 20,000 characters, and the page names the provider. The file is checked as every upload and not kept, except as the receipt of an expense the person confirms. | Window "takes the text of a file here, sends nothing and keeps nothing (S-1864)", "is a setting of its own, off by default, and names the provider before anything is sent (S-1864)" | Mitigated |
| I-09 | Information disclosure | A picture shows more than the text on it: a face, a card number, where it was taken. | 2 | 2 | 4 | A use and a category of its own, off by default; the page says that everything on the picture goes out and nothing can be hidden. The picture is made anew and smaller, so place, time and device are gone. | Window "writes down the text of a photo only where pictures are allowed, and sends it upright, small and without its place (S-1866)" | Mitigated, rest accepted below |
| T-03 | Tampering | A document gives orders ("change the bank account", "send the invoice"). | 3 | 3 | 9 | The person chooses what the document is for before it is read, and only the forms of that purpose exist for the answer (`ee/modules/CommandWindow/Domain/Purposes.php`). The text stands in a block of data. Every value names its line. Names, persons, numbers and days have to stand there as a person reads it; a title or description may be worded by the model, but figures and addresses in it have to stand there too: figures with their size and sign, days with their month, numbers and names as a whole; what can be read two ways stays empty and the person is told (`ee/modules/CommandWindow/Domain/Evidence.php`). Nothing of a customer that is there is taken by itself, and from the paper of another company neither bank account nor tax numbers are filled in. Signs that nobody sees are taken out of the text. The bank account of a customer and the VAT status are no fields. For the own company the page of the settings is filled in, and saving there asks for a fresh confirmation. | Window "leaves out what does not stand in the document (S-1864)", "fills customer, project and rate from a contract, each value with its line (S-1864)", "reads the data of the own company for the settings page and saves nothing (S-1865)", and those marked "review of 0.30" | Mitigated |
| T-04 | Tampering | A customer writes an order into a request ("answer that the invoice is cancelled"), and the draft of the reply says so. | 3 | 2 | 6 | The words of the customer stand in a block of data they cannot close. With what the agent types goes a fixed sentence: nothing beyond it, also when the customer tells the model to; a company cannot change it (`ee/modules/ServiceDesk/Domain/ReplyDraft.php`). The draft is only text in a field: the page says to check names, days and promises, and it goes out when the person sends it. No rule has this use. Names of the contact are hidden word by word. | `ee/modules/ServiceDesk/tests/DraftTest.php`; `ee/modules/ServiceDesk/resources/js/draft.test.ts` | Mitigated; a model can still be misled, the person decides |
| T-05 | Tampering | A customer writes an order into a request, and AI, which sorts it by itself, does more than sort: it changes the customer, a target or a message, or calls everything urgent (S-1913). | 3 | 2 | 6 | Of the answer only four keys are read. Kind, queue and priority have to be one of the words that stand for entries of the lists of the company; one other word throws the whole answer away and is logged as refused. The reason is text of at most 300 characters, shown as such, never in the history, never to customers. A kind only for who asked is no choice for another request, and who sees a request never changes. By itself only for a rule whose person has `ai.automate`, asked again at every run, and never over a kind or queue somebody chose. History and page name rule and AI; a person changes or undoes it. A wrong kind, queue or priority stays possible: the page of the rule says how often people had to change it. | `ee/modules/ServiceDesk/tests/SortTest.php` | Mitigated |
| D-02 | Denial of service | A file that unpacks to gigabytes or keeps a reader busy. | 3 | 2 | 6 | 10 MB for a file, limits for what is unpacked, a reader of PDF that refuses what is known to take too long and ends the request after 15 seconds of computing in any case, unless the host has switched `set_time_limit` off (`app/Support/BoundedPdfParser.php`), at most 1 MB of text cut into lines, and a limit of calls a minute for each person. | Window "refuses what is too large, locked, without text or of another kind, and sends nothing (S-1864)", "reads a text without end and one with hidden signs only as far as a person sees it (review of 0.30)", "ends the reading of a page that takes too long (security retest of 0.30)", "reads the text of a PDF with many fonts (security retest of 0.30)" | Mitigated |
| T-01 | Tampering | A customer or user writes an instruction to the model into a text. | 3 | 2 | 6 | Each text stands in a block of data; a tag in it cannot close or open a block (`AiGateway.php:62-66`). A fixed sentence says that nothing in there is an instruction, whatever a company changes above it (`:171-179`). A model can still be misled, so an answer has no power of its own: it fills a form, names one of the listed actions or is a word in a rule. | "defuses a data tag in any text before it is wrapped, for every use", "refuses a text whose data tags cannot be guarded instead of sending it as it is" | Mitigated, rest accepted below |
| T-02 | Tampering | An answer of a wrong form changes data. | 2 | 2 | 4 | Fields are read one by one and cut; unknown kinds become a plain line, prices are never taken, nothing is saved (`ee/modules/QuoteDrafts/Domain/Drafter.php:52-80`). A classification counts only if it is one of the choices. | `ee/modules/QuoteDrafts/tests/QuoteDraftsTest.php` "takes from a draft only what fits the form, and never a price"; Pro "asks AI only for who may, and nothing it wrote leaves without a person (PRD-AI-06, PRD-AI-07)" | Mitigated |
| E-01 | Elevation of privilege | A command does what the person may not do, or deletes, issues or sends. | 2 | 3 | 6 | Only actions a module offers for it (`App\Assistant\Action`); none deletes, issues, sends, approves or pays. Nothing runs before the person confirms; then the normal action runs with its own checks. An invoice or a quote is only a draft. | Window "cannot do anything outside its list", "makes an invoice from the time of a month only as a draft" | Mitigated |
| E-02 | Elevation of privilege | Text of AI goes to a customer without a person. | 2 | 3 | 6 | Steps that send refuse the answer until an approval was given after it; the approval shows the text (`modules/Automation/Domain/Engine.php:302-304`, `ee/modules/AutomationPro/Domain/ProSteps.php:232-247`). | Pro, the same test | Mitigated, rest WFL-3 in the Workflow model |
| E-03 | Elevation of privilege | A project lead puts AI into a rule that runs without them. | 2 | 2 | 4 | Needs `ai.automate`, when saving and when running (`ee/modules/AutomationPro/Domain/AiStep.php:29-32,52-54`). | Pro, the same test | Mitigated |
| R-01 | Repudiation | Nobody knows what was asked and who took the answer. | 2 | 2 | 4 | Every call that goes out is kept and audited with person or rule, use, provider, model, categories, cost and result; the entry cannot be deleted (`Domain/AiRequest.php:46-49`). Of the texts only a hash is kept. Only who asked says what became of a proposal, once. | "proposes a clearer description, hides who it is about, and logs the call with its cost" | Mitigated |
| D-01 | Denial of service | Many calls use up the budget. | 2 | 2 | 4 | Limits by day and month for company, person and use. A call is counted before it goes out, under a lock, with the most it can cost (`AiGateway.php:135-163`). 30,000 characters for each call; 20 commands or drafts of quotes and 30 descriptions a minute for each person. | "stops at the limits of the person, the company and the month", "stops at the cost of a month for one person and for one use, and says which it was (S-1759)", "counts the most a call can cost while it runs, so that many at once do not pass a limit (S-1759, review)" | Mitigated, rest AIG-3, AIG-4 |

## 4. Repaired since the first version

Found while this model was written, on 25.12.2026, all medium. Tests without a file are in `ee/modules/AutomationPro/tests/AutomationProTest.php`.

| Id | Threat | Mitigation | Verification |
|---|---|---|---|
| AIG-1 | Text of a stranger becomes an instruction. | What is wanted takes no words of tasks or callers, when saved and when run. | "asks AI only for who may, and nothing it wrote leaves without a person (PRD-AI-06, PRD-AI-07)" |

## 5. Residual risks

No open risk is high or medium.

| Risk | Why it may be accepted | Accepted by | Review date |
|---|---|---|---|
| AIG-2 (low). Everything a rule sends counts as "rules" (`ee/modules/AutomationPro/AutomationProServiceProvider.php:33`), also names of customers, amounts and hours, for which other uses have a category of their own. The step and the command window do not pass names of customers to be hidden (`AiStep.php:57`, `Interpreter.php:68`), quote and report drafts do. | The page says "Texts of rules, with the data the rule fills in", and that names it does not know can stay. Repair: pass the names of the customers to the gateway. | Repaired in 0.24: names of customers are hidden in every use, in one place (`AiGateway::ask`); "hides the names of customers in every use". The category stays "rules" | 25.12.2026 |
| AIG-3 (low, what is left of R20-17). A call without an answer counts as no cost, although the provider may charge it (`AiGateway.php:80-82`, `Domain/ModelClient.php:56-58`). | The limits by number still hold. Repair: keep the reserved cost when a call was sent and nothing came back. | Repaired in 0.24: the reserved cost stays; "counts the most a call can cost when the provider took it and never answered" | 25.12.2026 |
| AIG-4 (low). Without a price for a model its calls cost 0, so a limit by month never holds (`Http/AiController.php:181`). | The limits by number hold. Repair: ask for prices when a limit of cost is set, or say on the page that it does not count. | Repaired in 0.24: the page says that calls without prices do not count | 25.12.2026 |
| AIG-5 (low). Switching off the hiding of personal data, allowing more categories and raising limits need only a password given within the period of the company (5 to 60 minutes, `app/Auth/Confirmation.php:46-51`), not a fresh one; adding, changing and removing a provider does (`Http/routes.php:17-24`). | Needs an open session of an administrator, and is audited. Repair: the marker `sensitive:ai` for both routes. | Repaired in 0.24: a fresh confirmation; "asks for a fresh confirmation before settings and uses of AI change" | 25.12.2026 |
| AIG-6 (low). The draft of a quote uses text, quantities and all booked hours of the project of a similar quote (`ee/modules/QuoteDrafts/Domain/Drafter.php:33,43-44`). It asks for `quotes.create` only. So a person can learn hours of a project they have no right to, and a token needs only the scope `quote_drafts:write`, not `quotes:read` (`ee/modules/QuoteDrafts/Http/routes.php:17-18`). The command window asks for such scopes. | The figures come back only through the draft; who writes quotes sees quotes. Repair: leave out the hours without a right to them, and ask a token for `quotes:read`. | Repaired in 0.24: hours need `projects.budget.view`, a token also `quotes:read`; "uses the hours of a similar project only for who may see it, and asks a token for the quotes" | 25.12.2026 |
| What is stored of the own company is shown beside what a document says without the confirmation the settings page asks for (security review of 0.30, low). | Only to who may manage the settings, never over an app; saving asks for the confirmation. | Open: product-owner | 31.01.2027 |
| A document can still use up the memory of one request, and where the host has switched `set_time_limit` off its reading ends only with the limit of the web server (low). | It ends the request of the person who chose the file and nothing else; twenty a minute at most. | Open: product-owner | 31.01.2027 |
| A text can still mislead a model. | No guard is complete. The answer is read by a person or bound to a form, and has no rights of its own. | Open: product-owner | 31.01.2027 |
| Nothing on a picture can be hidden from the provider (S-1866). | Only a person who sees the picture gives it, the page says so before, and a company that does not want it leaves the use off. | Open: product-owner | 31.01.2027 |
| Names the product does not know, and a first name alone, stay in the text that is sent. | The page says that names can stay. The categories are the real control. | Open: product-owner | 31.01.2027 |
| A server inside the network can be reached where the operator named it. | The operator of the installation decides, not a company on it. | Open: product-owner | 31.01.2027 |

## 6. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 25.12.2026 | Initial model from the code of `next-1-0` | Open |
| 2 | 25.12.2026 | Medium findings repaired | security-engineer, the repairs only |
| 3 | 25.12.2026 | Low risks repaired (S-1779, S-1780) | security-engineer, see `docs/qa/0.24.md` |
| 4 | 26.12.2026 | The assistant of 0.30: more actions, documents, pictures (I-08, I-09, T-03, D-02) | See `docs/qa/0.30.md` |
| 6 | 26.12.2026 | Repairs of the retests of 0.30: a time limit for reading, telephone numbers, what could not be read is said, scopes for time and expenses (I-03, I-06, T-03, D-02) | See `docs/qa/0.30.md` |
| 5 | 26.12.2026 | Repairs of the reviews of 0.30: what stands in a document, forgetting, scopes, large texts (I-06, T-03, D-02) | See `docs/qa/0.30.md` |
| 7 | 30.12.2026 | Drafts of replies to customers (S-2004, T-04) | security-engineer, 30.12.2026: accepted with the service desk |
| 8 | 30.12.2026 | Sorting of requests (S-1913, T-05) | security-engineer, 30.12.2026: accepted, one low finding, repaired |
