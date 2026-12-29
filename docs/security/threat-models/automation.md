# Threat model: Automation and connections

| Field | Value |
|---|---|
| Module key | `automation`, `automation_pro`; webhooks and chat are part of the core |
| Edition | Community; `automation_pro` Business |
| Version of this model | 4 |
| Last updated | 29.12.2026 |
| Authors | security-engineer |
| Independent reviewer | Open for the whole text; security-engineer read the repairs of 25.12.2026 |
| Status | Draft |
| Related ADRs and stories | ADR-0002, ADR-0003, ADR-0007, PRD-AUTO-01 to PRD-AUTO-07, S-1712, S-1758, S-1760, S-1761, S-1885 to S-1889, S-1892, S-2013, S-2015, BL-064, BL-101, BL-104, BL-174 |

Rules: synthetic examples only; every threat has an owner, a mitigation and a test or review gate that verifies it. Open high risks block the milestone.

This model was written by reading the code. Line numbers are those of commit 427fadce. Tests named here exist; they were not run for it. Tests without a file are in `modules/Automation/tests/AutomationTest.php`; "Pro" stands for `ee/modules/AutomationPro/tests/AutomationProTest.php`, "Condition" for `modules/Automation/tests/ConditionTest.php`.

---

## 1. Scope and assets

- What the module does: a rule waits for something to happen, for a time or for a button, asks conditions and takes steps: change tasks, tell people, send a mail, call another system, ask for an approval or for AI, make an invoice draft. Other systems can call in, and webhooks tell other systems what happened.
- In scope: `modules/Automation`, `ee/modules/AutomationPro`, `app/Automation`, webhooks and chat in `app/Integrations`, `app/Support/PublicAddress.php`.
- Out of scope: approvals as evidence (Workflow model), what AI is asked (AI model), apps that sign in on behalf of people (Chat model and core), the steps of each module beyond their check of rights.

| Asset | Classification | Why it matters |
|---|---|---|
| The rights of the owner of a rule | control | A rule acts in the name of its owner while nobody looks. |
| Text a rule fills in | confidential | Titles, names, amounts can go to a mail or another system. |
| Secrets of connections and webhooks | secret | They prove that a call came from here. |
| Address of an incoming hook | secret | Whoever has it can start rules. |
| Log of runs | internal | It shows what a rule did and for which item. |
| What happened in the last 30 days | confidential | Kept so that a rule can be tried on it: names, amounts and states of all projects. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| `automation.run_manual` (project member) | Medium | Button on a task, `/automation/{rule}/start` |
| `automation.manage`, in a project (project lead) or the company (administrator) | Medium to high | `/automation`, `/automation/try`, `/automation/events`, `/automation/try/count` |
| `automation.logs.view`, in a project or the company | Medium | `/automation/log`, `/api/v1/automation/runs` |
| `automation_pro.connections.manage` (administrator) | High | `/automation/connections` |
| `core.settings.manage` (administrator) | High | `/admin/integrations`: webhooks, address of the chat tool |
| Another system with the address of a hook | Low | `POST /hooks/{token}`, without signing in |
| A system that is called | Low | Its answer to our call |
| API client | Medium, scope bound | `/api/v1/automation` with `automation:read` and `automation:write`; `/api/v1/automation-connections` with `automation_pro:read` and `automation_pro:write` |
| Scheduler | Trusted | `projektrack:automation:due` each minute, `projektrack:automation:prune` each day |

## 3. Threats

Rate likelihood (L) and impact (I) as 1 (low) to 3 (high); risk = L x I.

| ID | Category | Threat | L | I | Risk | Mitigation | Verification | Status |
|---|---|---|---|---|---|---|---|---|
| S-01 | Spoofing | A stranger calls a hook. | 2 | 2 | 4 | 43 random characters, kept only as SHA-256 (`ee/modules/AutomationPro/Domain/Connections.php:39-40,91`). A wrong address answers 404, a right one says nothing more than that it arrived. 60 calls a minute for each caller, 64 KB. Only four texts are taken, cut and without control characters (`Connections.php:26,95-100`). | Pro "is called by other systems and sends to them" | Mitigated, AUT-5 below |
| S-02 | Spoofing | A receiver cannot tell our call from another. | 2 | 2 | 4 | HMAC-SHA256 over time and body with a secret for each connection and webhook; the secret is encrypted and shown once (`Connections.php:64-72`, `app/Integrations/Webhooks.php:110-118`). | Pro "is called by other systems and sends to them"; `tests/Feature/Integrations/IntegrationsTest.php` "calls a webhook signed, and only for what it listens to" | Mitigated |
| T-01 | Tampering | A rule is saved with a step the author was never offered, such as the inner step that closes an approval. | 2 | 3 | 6 | Every step, choice, project and word is looked up in what is offered to the author; anything else is refused, and nothing but the step and its settings is kept (`modules/Automation/Domain/Definition.php:109-154`). | "refuses a rule that does not fit together" for choices, words and projects; review for the inner step | Mitigated |
| T-02 | Tampering | Text of a user or of a hook changes the question of a rule. | 2 | 3 | 6 | Words are filled in once and never into a query (`modules/Automation/Domain/Engine.php:305-308`). Text of a mail is escaped (`ee/modules/AutomationPro/Domain/ProSteps.php:259-262`), text for the chat tool made harmless. | "posts to the chat tool only while an address is set, with the text made harmless"; Pro "is called by other systems and sends to them" | Mitigated |
| T-03 | Tampering | A stored run is used to load a foreign object. | 1 | 3 | 3 | Only the class `Happened` may come back (`Engine.php:158`). Jobs are encrypted (`modules/Automation/Domain/RunRule.php:21`). | Condition "reads what was queued before the update"; review | Mitigated |
| E-01 | Elevation of privilege | A rule does what its owner may not do. | 2 | 3 | 6 | Who saves a rule or switches it on becomes its owner, and the rule is checked against that person (`modules/Automation/Domain/Rules.php:71-114`). Steps that change tasks or make invoices ask for the right of the owner again when they run, and so does the trigger (`Engine.php:253-261`). A rule without an active owner stops. | "does only what the owner of the rule may do", "does nothing for an owner who still sees the task but may not change it any more (S-1761)" | Mitigated, rest AUT-13 |
| E-02 | Elevation of privilege | A member starts a rule for a task elsewhere. | 2 | 2 | 4 | The item must be visible to the person, belong to the project of the rule, and the right is asked for there (`Engine.php:191-200`). | "tries a rule without doing anything and starts one by hand" | Mitigated |
| I-01 | Information disclosure | A call reaches a server inside the network of the operator. | 2 | 3 | 6 | Only https and names, ports 80 and 443, only public addresses; the call goes to the address that was checked, without redirects and without a proxy (`app/Support/PublicAddress.php:21-64`). | `tests/Feature/Security/PublicAddressTest.php`; `IntegrationsTest.php` "takes no address that leads inside through IPv6"; Pro "is called by other systems and sends to them" | Mitigated |
| I-02 | Information disclosure | A webhook tells another system more than it should. | 2 | 2 | 4 | Webhooks of the company carry ids, the kind of event and its facts, not texts and no hidden values (`Webhooks.php:98-103`). | Condition "tells no other system and no template more than before" | Mitigated |
| I-03 | Information disclosure | A step mails data to an address nobody approved. | 2 | 3 | 6 | Five addresses for each step. If the company set a list of allowed domains, all others are refused and audited (`ProSteps.php:252-258`). The list is empty by default. | Pro "fails a mail step to an address outside the allowed domains, audits the refusal and mails the others (BL-101)" | Mitigated when the list is set; rest AUT-12, AUT-15 |
| I-04 | Information disclosure | A rule or its log tells what a person may not know. | 2 | 2 | 4 | Conditions and logs with such fields are closed to who may not see them, also when they start the rule by hand: they learn only whether it ran, and so whether its condition was met; a trial and a run read with the rights of the person or owner. | Condition "tells what a rule did only who may read its runs, also who starts it", "tells neither conditions nor runs to who may not know what they ask (S-1760, review)", "offers the kind of an absence only to who may see reasons, also when the right is gone later", "offers clients only to who may see them, and not to a rule of one project (S-1760, review)", "tells a rule nothing when it was moved to a project the event does not touch (S-1760, review)" | Mitigated |
| I-05 | Information disclosure | Somebody adds a connection from an open session. | 1 | 3 | 3 | Adding and removing asks for the password each time; only administrators (`ee/modules/AutomationPro/Http/routes.php:19-24`). Over the API with an own token only, since 0.29 never for a connected app. | `tests/Feature/Auth/ConfirmationGraceTest.php` "marks exactly these routes as sensitive, and no route of the API"; `IntegrationsTest.php` "lets administrators set up connections behind a fresh password, and nobody else" | Mitigated |
| I-06 | Information disclosure | Text AI wrote goes to a customer unread. | 2 | 3 | 6 | Mail, call, invoice and chat steps refuse a text with the answer of AI until somebody approved it (`Engine.php:302-304`). | Pro "asks AI only for who may, and nothing it wrote leaves without a person (PRD-AI-06, PRD-AI-07)" | Mitigated, AUT-3 below |
| I-07 | Information disclosure | The log over all rules tells of a record its reader may not see. | 2 | 3 | 6 | Only runs of rules whose log the person may read are listed or found, and a filter by record finds only records the person may see. Title and texts of a run are shown only when the person may see the record it was about, and what a step did only with the right to see what it made; otherwise the page says that a step ran and nothing else. The same holds for the log on the page of a rule and in the API (`modules/Automation/Domain/Runs.php`). | `modules/Automation/tests/RunsTest.php` "leaves out the runs of other projects without a hint, and has no page without the right", "says only that a step ran when it was about what the reader may not see", "shows nothing of an item that is gone or hidden" | Mitigated |
| I-08 | Information disclosure | What is kept to try rules on is read by somebody else, or stays too long. | 2 | 3 | 6 | The table is encrypted, holds 30 days and is emptied by the daily clean-up and a data reset; events about a person go when the person is made anonymous. A trial reads with the rights of who tries, asks for the right of the trigger and the project, and offers nothing of a record this person cannot open (`modules/Automation/Domain/Heard.php`, `Trials.php`). | `modules/Automation/tests/TrialTest.php` | Mitigated |
| I-09 | Information disclosure | A value kept for later steps carries words of AI out of the company. | 2 | 3 | 6 | The value stays marked as one of AI through waits and other steps; a step that sends it is refused until a person was shown exactly these words and said yes. The log says that something was kept, never what (S-1889). | Pro, the tests of S-1889 | Mitigated |
| R-01 | Repudiation | Nobody knows why a task changed. | 2 | 2 | 4 | The history of a task names the rule and who started it. Runs are kept for 90 days with every step. Saving, switching, pausing and deleting a rule, and every change of a connection or webhook, are in the audit log. | "sets the other fields of a task and its own fields at once, and the history names the rule (S-1761)" | Mitigated |
| R-02 | Repudiation | After a restore, rules do again what was done already. | 1 | 3 | 3 | Waiting runs are stopped and the number is audited (`modules/Automation/Domain/WaitingRuns.php:23-38`). The job of a rule is never tried twice (`modules/Automation/Domain/RunRule.php:26`). | Review | Mitigated |
| D-01 | Denial of service | Rules set each other off without end. | 2 | 3 | 6 | A rule never hears what it caused itself; a chain ends after five rules. | "keeps rules from setting each other off without end" | Mitigated |
| D-02 | Denial of service | Rules flood the system. | 2 | 2 | 4 | 200 rules for each project, 20 steps saved and 100 taken in a run, 200 items for one time, 500 runs an hour for a rule, 10,000 a day for the company (`Engine.php:44-54`). | "counts the most rules for each project and for the company by itself (S-1758, review)"; review for the limits of runs | Mitigated, AUT-4 below |
| D-03 | Denial of service | A receiver does not answer. | 2 | 1 | 2 | 10 seconds for each call, five tries, switched off after ten calls in a row that failed. | `IntegrationsTest.php` "switches a webhook off that nobody answers" | Mitigated, rest AUT-7 |
| D-04 | Denial of service | Trying rules over 30 days is used to load the system. | 2 | 1 | 2 | At most the newest 1,000 events are looked at, six counts and thirty lists a minute for a person. | Review | Mitigated |

Tenant scope holds for rules, versions, runs, connections, approvals, webhooks and calls. `tests/Feature/Tenancy/CrossTenantHttpTest.php` checks the routes of `automation`; for the others see AUT-14.

## 4. Repaired since the first version

Found while this model was written, on 25.12.2026, all medium. Tests without a file are in `ee/modules/AutomationPro/tests/AutomationProTest.php`.

| Id | Threat | Mitigation | Verification |
|---|---|---|---|
| AUT-1 | A waiting run gets the rights of who takes the rule over. | The run keeps the owner it began with and stops when that person has no account. | "goes on with a waiting run in the name of who started it, never of who took the rule over (BL-174, AUT-1)" |
| AUT-2 | What a rule sent goes away with the rule. | One audit entry for each mail (domains, count), call (connection, whether it was answered) and chat message; saving and deleting name the kinds of steps. | "leaves a lasting trace of what a rule sent and of its kinds of steps (BL-174, AUT-2)"; the entry of the chat step: review |
| AUT-3 | A title written by AI leaves by another rule. | The task keeps a mark until a person changes the title; steps that send words of it are refused before a yes, also in other rules and later. | "asks AI only for who may, and nothing it wrote leaves without a person (PRD-AI-06, PRD-AI-07)" |
| AUT-4 | One person stops all rules of the company. | At the limit of the company only the runs stop, the rules stay on, administrators hear it once a day. | `modules/Automation/tests/AutomationTest.php` "stops only the run at the limit of the company, leaves the rules on and tells the administrators once (BL-174, AUT-4)" |
| AUT-5 | The address of a hook leaks. | A connection can ask for a signature, good for five minutes and once; 60 calls a minute for a connection from wherever they come. | "takes a call only with its signature where one is asked for, and each only once (BL-174, AUT-5)", "counts the calls of a connection from all addresses together (BL-174, AUT-5)" |
| AUT-6 | A caller makes a list of receivers of one word. | One word is one address. | "takes one address at most from a word of a caller (BL-174, AUT-6)" |

## 5. Residual risks

No open risk is high or medium.

| Risk | Why it may be accepted | Accepted by | Review date |
|---|---|---|---|
| AUT-7 (low). Answers of systems that are called are read without a limit of size (`Connections.php:72`, `Webhooks.php:117-118`, also `modules/Ai/Domain/ModelClient.php:51-55`), so the receiver decides how much a worker reads within the time limit of the call. | Administrators choose the receivers. Repair: the limited body the chat step already uses (`app/Integrations/Chat.php:140-149`). | Repaired in 0.24: answers are kept up to 1 MB, a longer one ends the call; `modules/Ai/tests/AiTest.php` "keeps an answer of a provider up to a length, and ends the call beyond it" | 25.12.2026 |
| AUT-8 (low). Addresses of connections and webhooks are stored in plain text and shown whole (`ee/modules/AutomationPro/Domain/Connection.php:39`, `app/Integrations/Webhook.php:36`, `app/Http/Controllers/Admin/IntegrationController.php:307`), though many receivers put a key into them. The address of the chat tool is encrypted. | Only administrators see them. Repair: encrypt them, show the host. | Repaired in 0.24: addresses are encrypted, pages and programs see the host only; "keeps addresses and what waits unreadable in the database, and shows the host only" | 25.12.2026 |
| AUT-9 (low). The step that tells people does not ask whether they may still see the item (`modules/Automation/Domain/BasicSteps.php:60-74`, `modules/Work/Domain/WorkAutomation.php:149-158`). A person who watched a task and left the project gets its title when the rule uses it. | The text is written by the author of the rule. Repair: leave out who may not see the item, as `TellPeople` does. | Repaired in 0.24: only who may see the task is told; "tells the people of a task only while they may see it" | 25.12.2026 |
| AUT-10 (low). When a worker dies in a step, the run keeps the state "running" or is not there at all, and nobody is told (`RunRule.php:21-49`, `Engine.php:151,391-396`). A mail may have left without a trace. | Rare. Repair: `failed()` in the job closes the run and tells the owner; the scheduler closes old running ones. | Repaired in 0.24: a run is saved before its first step and closed after an hour without an end; "closes a run whose worker died and tells the owner" | 25.12.2026 |
| AUT-11 (low). The state of a waiting run lies in plain text in the database for up to 366 days: names, text of a hook, answer of AI (`modules/Automation/Domain/Run.php`, `Engine.php:272`). The same data in jobs is encrypted. | Same protection as tasks. Repair: encrypt the column. | Repaired in 0.24: the state is encrypted; "encrypts what is there already when it is updated" | 25.12.2026 |
| AUT-12 (low). Every project lead may mail any address and use every connection of the company in a rule (`ProSteps.php:107,122-123`); the step to the chat tool asks for `core.settings.manage`. | A lead may read and export the same data. Repair: a right of its own for steps that send, or the hint to set the list of domains. | Repaired in 0.24: mail and call steps need `automation_pro.send`; "lets rules send only for who holds the right to". Every role that managed rules got the right with the update, project leads too, so nothing stops by itself: the company takes it away where it is not wanted | 25.12.2026 |
| AUT-13 (low). Whether the owner may still manage rules is asked when a rule is saved, not when it runs (`Rules.php:73-74`, `Engine.php:101-137`). Mail and call steps ask for no right at all (`ProSteps.php:250-285`). A project lead who becomes a plain member keeps sending data of tasks by the old rules. | The rule reads only what the person may still see. Repair: ask for `automation.manage` in the project of the rule at the start of a run, and pause the rule as for an owner who is gone. | Repaired in 0.24: asked when a run begins and goes on; "pauses a rule whose owner may not manage rules any more" | 25.12.2026 |
| AUT-15 (low, what is left of AUT-5 and AUT-6). Without a signature the address of a hook stays its only key: a caller who has it starts rules, can pause one by 500 calls an hour, and picks one receiver where a rule answers the sender. Calls are not audited. | The signature and the list of allowed domains close it; the guides say when to use them. | Repaired in 0.24: calls and refused calls are audited once an hour. Without a signature the address stays the only key, as the guide says | 25.12.2026 |
| AUT-16 (low). A title that somebody changes in the very seconds in which another step of an approved rule runs counts as changed by the rule, and the new one is sent. | Needs the exact moment; the history names who changed it. | Repaired in 0.24: only steps that change the item refresh what was approved | 25.12.2026 |
| AUT-17 (low). The yes for an answer of AI counts for the whole run: when several people are asked about the same answer one after the other, the last one decides, also after a no before. | The last person was shown the text and said yes, so nothing leaves unread. Repair: a no stays until the next step of AI. | Repaired in 0.24: a no stays until the next step of AI; "sends no answer of AI that somebody refused, and leaves the owner out where others are asked" | 25.12.2026 |
| AUT-14 (low). The test over all routes with ids of another company leaves out licensed modules (`tests/Feature/Tenancy/CrossTenantHttpTest.php:390-392`) and routes of the core; the tests of `automation_pro` and of the integrations have no such case for connections, approvals and webhooks, and those of `quote_drafts` none for quotes. | The scope is there in the code of every model. Repair: one test that opens, decides and deletes with ids of another company. | Repaired in 0.24: "knows nothing of the connections and approvals of another company"; quote drafts read through the tenant scope of quotes | 25.12.2026 |

## 6. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 25.12.2026 | Initial model from the code of `next-1-0` | Open |
| 2 | 25.12.2026 | Medium findings repaired | security-engineer, the repairs only |
| 3 | 25.12.2026 | Low risks repaired (S-1779, S-1780) | security-engineer, see `docs/qa/0.24.md` |
| 4 | 29.12.2026 | One log for all rules, trials on what happened, kept values (S-1885 to S-1889, S-1892, S-2013, S-2015) | Open |
