# Threat model: Products, shared roadmaps and ideas

| Field | Value |
|---|---|
| Module key | `product` |
| Edition | Business |
| Version of this model | 3 |
| Last updated | 30.12.2026 |
| Authors | backend-engineer |
| Independent reviewer | security-engineer: review of version 1 done on 30.12.2026 (6 medium, 7 low, repaired); retest open |
| Status | Draft |
| Related ADRs and stories | ADR-0003, ADR-0014, S-1937, S-1941, S-1942, S-2065, S-2071, S-2072, S-2073 |

Rules: synthetic examples only; every threat has an owner, a mitigation and a test or review gate that verifies it. Open high risks block the milestone.

---

## 1. Scope and assets

- What the module does: a company plans products over several projects: goals, initiatives, releases, a backlog, notes of a release and ideas. A roadmap can be shown to somebody outside by a link, and an answer to an idea can go to contacts of customers by mail.
- Customers send ideas in the portal and follow them there, and read ideas that are marked for all customers.
- In scope: `ee/modules/Product`, its use of shared links, of the contacts of customers and of the contracts of the module Work.
- Out of scope: shared links in general (model Quotes), tasks and their projects (model Work), AI in general (model AI), the portal itself, its accounts and requests (model Service desk).

| Asset | Classification | Why it matters |
|---|---|---|
| Plan of a product: titles, days, goals | confidential | It says what a company will do and what is late. |
| Titles and figures of tasks in projects the reader may not open | confidential | A project may be closed on purpose, for example one for another customer. |
| Who asked for an idea: customer and contact | personal, confidential | It names customers and what they lack. |
| Internal note of an idea | confidential | It says what the company thinks of a wish or a customer. |
| Link to a roadmap | secret | Whoever has it reads the page. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| Shared-link visitor | Untrusted, bound to a token | `/s/{token}`: view |
| `product.view` | Medium | Pages and API of products |
| `product.ideas.submit` | Medium | Write an idea, vote, add a file |
| `product.ideas.manage` | Medium, reaches outside | Decide, answer, mail to contacts |
| `product.manage` | Medium | Write the plan; what stands outside only together with `product.roadmaps.share` |
| `product.roadmaps.share` | Medium, reaches outside | Mark entries for outside, make and withdraw links |
| API client | Medium, bound by scopes | `/api/v1/products`, scopes `product:read`, `product:write`, `product:share` for what leaves the company, `crm:read` for names of customers and `ai:write` for proposals |
| Account of a customer | Low | `/portal/ideas`: read, send an idea, vote. No endpoint of the API and no other page |

## 3. Data flow

Trust boundaries:

1. Browser or app to the instance: session or token, right and scope on every route.
2. Company to company: every table has `tenant_id`, a scope on every query and composite foreign keys.
3. Product to project: tasks are read only through the contracts of the module Work, which leave out what the person may not open.
4. Instance to a customer: the page behind a link, a mail with an answer, and the pages of ideas in the portal. All are made from a list of what may be in them, never by leaving something out of a full record.

## 4. Threats

Rate likelihood (L) and impact (I) as 1 (low) to 3 (high); risk = L x I. The owner of all of them is the backend-engineer.

| ID | Category | Threat | L | I | Risk | Mitigation | Verification | Status |
|---|---|---|---|---|---|---|---|---|
| S-01 | Spoofing | A link to a roadmap is guessed or found. | 1 | 2 | 2 | Shared links of the core: 256 random bits, kept only as a hash, an end, password, limits. Unknown, ended and withdrawn links look the same. | `RoadmapShareTest`: the link ends; password and lock | Mitigated |
| T-01 | Tampering | A person votes several times, also from two windows at once. | 2 | 1 | 2 | A unique key over idea and person; the second vote is taken as the first one. | `IdeaTest`: once only | Mitigated |
| T-02 | Tampering | An idea is decided by somebody who may only suggest. | 2 | 2 | 4 | A right of its own on the route. | `IdeaTest`, `IdeaAnswerTest`: who may not | Mitigated |
| T-03 | Tampering | Ids of a product, idea, contact or project of another company or product are sent. | 2 | 3 | 6 | Every lookup goes through the scope of the company and through the product of the address; a contact must belong to the customer named. | `IdeaTest`: another product and another company | Mitigated |
| T-04 | Tampering | The notes of a release are changed after customers read them. | 1 | 2 | 2 | A published version refuses change and deletion; a correction is a new version. | `NotesTest`: keeps version 1 | Mitigated |
| R-01 | Repudiation | Nobody knows who shared a roadmap or sent an answer. | 2 | 2 | 4 | Links are in the log of the core with the person; marking and unmarking an entry, decisions and answers are in the audit log; each mail has a row with its state. | `RoadmapShareTest`: who put an entry outside; `IdeaAnswerTest` | Mitigated |
| I-01 | Information disclosure | The page behind a link holds more than it shows: hidden entries, their number, exact days, names or figures. | 3 | 3 | 9 | An entry must be marked for outside and is not at first. The answer is built field by field from what was chosen; days become quarters on the server. The page never says that there is more. | `RoadmapShareTest`: the least at first, quarters; the whole answer is searched for what must not be in it | Mitigated |
| I-02 | Information disclosure | The link shows a later state than the person who made it had in mind, or somebody who may not share changes what stands outside: a title, days, a state, the name of a goal or product. | 3 | 2 | 6 | Who may not share, person or app, cannot change what stands outside, bring it back or open a closed product with it; taking away is always possible. The form says that changes are seen at once. | `RoadmapShareTest`: changed outside only by who may share | Mitigated |
| I-03 | Information disclosure | Names of customers reach people who may not see customers. | 3 | 2 | 6 | Names are looked up only for people with `crm.view`, and for apps only with `crm:read`; the others get a number. Names are not copied into the idea, its history or a task made of it. | `IdeaTest`: who may not see customers; `IdeaAnswerTest`: an app that may not read customers; `IdeaWorkTest`: names of customers | Mitigated |
| I-04 | Information disclosure | An internal note is mailed or shown outside. | 2 | 3 | 6 | Two columns, two fields and two names; the mail is made of the answer only, and the job is not given the note. | `IdeaAnswerTest`: an internal note | Mitigated |
| I-05 | Information disclosure | Somebody learns of a customer through a mail to several people. | 2 | 3 | 6 | One mail for each contact, no copy, no number of votes or of others who asked. | `IdeaAnswerTest`: planned | Mitigated |
| I-06 | Information disclosure | A sum, a place in the backlog or a refusal tells of tasks the reader may not open. | 2 | 2 | 4 | Hidden projects are left out of sums, lists and places; the right to see tasks counts, not that to see the project. A refusal names no number to who may not see the tasks. A company can switch whole figures on (`product.whole_figures`); then the page says that others are in it. | `MeasureTest`, `BurnTest`, `BacklogTest`: whose name one may know | Mitigated |
| I-07 | Information disclosure | Titles of finished internal tasks end up in notes for customers. | 2 | 2 | 4 | Only a person publishes; tasks with the label for inside are not offered; AI gets the text a person has in front of them and nothing else, and an app needs `ai:write`. The page asks to read the draft first. | `NotesTest` | Mitigated |
| I-08 | Information disclosure | A file of an idea carries malware or is opened by a stranger. | 2 | 2 | 4 | Files go through the check of uploads of the core and are read through the idea only. | `IdeaTest`: files | Mitigated |
| I-09 | Information disclosure | A task form tells who may not see products the name of a product or release through a refusal. | 2 | 1 | 2 | One sentence for all of them, also for an app without a scope for products. | `ReleaseTest`: tells who may not see products nothing | Mitigated |
| I-10 | Information disclosure | A link stays out though the policy for addresses outside became stricter. | 2 | 2 | 4 | Links to roadmaps are in the report of links outside the policy and end with "revoke all". | `RoadmapShareTest`: among the links outside the policy | Mitigated |
| I-11 | Information disclosure | A link cannot be ended because the license is over. | 2 | 2 | 4 | Withdrawing and unmarking need no license; making and marking do. The same for links to reports for approval. | `RoadmapShareTest`, `SignoffTest`: without a license | Mitigated |
| I-12 | Information disclosure | The link of a closed product goes on showing it. | 2 | 1 | 2 | Only active products are shown, and no link is made to a closed one. | `RoadmapShareTest`: a product that was closed | Mitigated |
| I-13 | Information disclosure | The time of a team for a release tells that one person is away: by a share set to 0 or 50, or in a team of two. | 2 | 2 | 4 | Absences are taken as one share of the whole team and from everybody alike, so setting the time of a person changes only the usual hours. No figure with fewer than two people besides the reader. Names and shares only for who manages the product, of projects they may open. | `ReleaseTimeTest`: tells nobody who is away | Mitigated |
| I-14 | Information disclosure | A customer reads of another one in the portal: its name, words, files, who voted, or that an idea exists. | 3 | 3 | 9 | Every query starts from the customers of the visitor. An idea of others is there only when it is marked and its product is open; title for outside, state, answer and own vote are put together field by field. Everything else is 404. The number of votes only where the product shows it, and the list is in the order of time, not of votes. | `PortalIdeaTest`: two contacts of one customer and one of another in each test; the whole answer is searched for names, text, files, note and ids | Mitigated |
| I-15 | Information disclosure | An idea of the team is shown to a customer because staff named this customer on it. | 2 | 3 | 6 | Whose idea it is comes only from sending it in the portal, in a column of its own that no form of the team sets. | `PortalIdeaTest`: where staff named the customer | Mitigated |
| I-16 | Information disclosure | The answer to one customer holds a name and goes to all when the idea is marked. | 2 | 2 | 4 | The window for marking shows title, state and answer as they will be read and asks for names; the title is not proposed from the inner one. Marking can be taken back at once, without a license too. | Review of the page; `PortalIdeaTest`: taken back | Mitigated |
| I-17 | Information disclosure | A person of the company who may not see customers learns from the author of an idea or from its history who the customer is. | 2 | 2 | 4 | Accounts of customers are not named: "A customer" stands there. The name comes with the right to see customers. | `PortalIdeaTest`: the whole answer for Emir | Mitigated |
| I-18 | Information disclosure | A mail with the answer, or what a contact is handed out about themselves, holds the words of another customer. | 2 | 3 | 6 | The title of a mail is chosen by who gets it and kept with the mail: the inner one only for the customer who sent the idea or whom the team named on its own idea, else the title for outside, else no mail. The same for both exports. | `PortalIdeaTest`: never mails them the words of another customer | Mitigated |
| I-19 | Information disclosure | The words of a customer stay in the audit log or with a mail to a colleague after the person is erased. | 2 | 2 | 4 | The log names an idea by its id, never by its title; the erasure takes the title out of the mails too. | `PortalIdeaTest`: takes away the words of a person who is erased | Mitigated |
| D-01 | Denial of service | A release with a long history makes the picture of its days slow or holds its row for long. | 2 | 1 | 2 | At most 400 days and 5,000 tasks; only what an event touches is counted anew, outside of the transaction; plain rows; the days of a release that is out are kept, not counted again and not read in lists. | `BurnTest`: 400 days, a big release in time, days in a list; performance budget | Mitigated |
| D-02 | Denial of service | An answer mails hundreds of contacts by mistake, or the same answer again and again. | 2 | 2 | 4 | The people are shown before sending; who has this answer already does not get it again; 20 decisions a minute at most; the limit of mails of the company counts; the policy for outside addresses is asked again when the mail leaves. | `IdeaAnswerTest`: the same answer once, without an end, a mail that waited | Mitigated |
| D-03 | Denial of service | One account floods a product with ideas or votes. | 2 | 1 | 2 | 10 ideas an hour for an account, counted while its row is locked; 60 requests a minute; one vote for each account. No files can be sent (BL-269). | `PortalIdeaTest`: the eleventh | Mitigated |
| E-01 | Elevation of privilege | Turning an idea into work makes a task in a project the person may not write in. | 2 | 2 | 4 | The module Work checks its own right in the project; nothing is made when it refuses, and the idea stays as it was. | `IdeaWorkTest`: no right in the project; cannot open what it became | Mitigated |
| E-02 | Elevation of privilege | An account of a customer reaches the plan. | 1 | 3 | 3 | The core keeps such accounts out of every page and endpoint that is not marked for them; of this module only the five routes of `/portal/ideas` are. | `ProductTest`: an account of a customer; `PortalGateTest` | Mitigated |
| E-03 | Elevation of privilege | Somebody of the company looks as a contact and votes or writes in their name. | 1 | 2 | 2 | The preview of the core refuses every change, and the page asks once more whether the account itself is there. Reading takes the own right to see products. | `PortalIdeaTest`: who looks as a contact | Mitigated |

## 5. Invisible by default

- [x] New routes and the shared page carry the headers of the core against indexing (crawl test).
- [x] No request to third parties, no fonts or scripts from outside.
- [x] An ended link names neither company nor roadmap.
- [x] Tokens are shown once and are not in the log.

## 6. AI

Making sentences for notes sends the text in the field and the language, nothing else. It is off until the company switches it on, logged by the core, and the answer is a proposal a person has to take, save and publish.

## 7. Residual risks

| Risk | Why it may be accepted | Accepted by | Review date |
|---|---|---|---|
| Whoever has the link can pass it on | The same as a printed page; a password and an end are there. | Open: product-owner | 31.03.2027 |
| Text a person writes into a title can name a customer | No software can tell; the preview shows the page before the link is made. | Open: product-owner | 31.03.2027 |
| The title of a task without the label for inside can get into notes for customers | No software can tell what a title gives away; the page asks to read the draft, and only a person publishes. | Open: product-owner | 31.03.2027 |
| A draft of notes can carry titles from projects another reader of the draft may not open, and this person can send it to the AI | The offer of tasks is filtered for each person; what a writer saved is a text of the product, and the page asks to read it before it goes on. | Open: product-owner | 31.03.2027 |
| In a small team the sum of a short period can show that somebody is away, not who | Sprints show the same sum of the team. | Open: product-owner | 31.03.2027 |
| Everybody of a customer with access to the portal reads the ideas of this customer, also who sees only the own requests | The story says so, and the form tells the writer before sending. | Open: product-owner | 31.03.2027 |
| Every customer with access reads the name of a product that is open for ideas | The window says so. Choosing customers is BL-270. | Open: product-owner | 31.03.2027 |
| Every product is open to all who have `product.view` until S-2060 | Said in the plan of the release. | Open: product-owner | 31.03.2027 |

## 8. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 29.12.2026 | Initial model | security-engineer, 30.12.2026 |
| 2 | 30.12.2026 | Repairs of the review: who changes what stands outside, reports and ends of links, scopes for customers and AI, answers once, limits; tests named as proof instead of a review | open |
| 3 | 30.12.2026 | Ideas in the portal (S-2071): I-14 to I-19, D-03, E-02, E-03 and three residual risks | open |
