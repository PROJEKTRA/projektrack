# Threat model: Sign-up and own addresses

| Field | Value |
|---|---|
| Module key | core (`App\Tenancy`) |
| Edition | Community |
| Version of this model | 3 |
| Last updated | 25.12.2026 |
| Authors | backend-engineer, from the findings of the security review of S-1776 and S-1777 |
| Independent reviewer | Open: the review was of the code, not of this text |
| Status | Draft |
| Related ADRs and stories | ADR-0002, ADR-0003, NFR-WL-02, S-1776, S-1777, `docs/stories/next/E07-way-to-1.0.md` |

Rules: synthetic examples only; every threat has an owner, a mitigation and a test or review gate that verifies it. Open high risks block the milestone.

Tests without a file are in `tests/Feature/Tenancy/SignUpTest.php` (sign-up) and `tests/Feature/Tenancy/OwnAddressTest.php` (addresses).

---

## 1. Scope and assets

- What it does: where the operator names a domain (`SIGNUP_DOMAIN`), a stranger can open a workspace with a link in a mail. An administrator can prove an address of the own domain by a TXT entry and then use it. The bundled web server asks the application whether it may get a certificate for an address.
- In scope: `app/Tenancy/{SignUps,Workspaces,Addresses,PlanLimit,TenantUrls}.php`, `app/Branding/SetMailSender.php`, the routes under the sign-up domain, `/admin/addresses`, `/api/v1/addresses`, the question of the web server, `deploy/` for Caddy.
- Out of scope: sign-in, roles and tenant scope themselves; paying for a workspace; mail in the name of an own domain.

| Asset | Classification | Why it matters |
|---|---|---|
| Name, mail address and company of a request | personal | Typed by a stranger, perhaps about somebody else. |
| Link in the mail | secret | Whoever has it opens the workspace and sets the password of its administrator. |
| The main address of a workspace | control | Links in mails, also those that set a password, lead there. |
| Reputation of the mail server and room for certificates | operations | Shared by all workspaces of the installation. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| Stranger | Untrusted | The form and the link at the domain of the sign-up |
| Administrator of a workspace that opened itself | Low towards the operator, high in the own workspace | Everything of the Community modules, `/admin/addresses`, `/api/v1/addresses` with `core:admin` |
| Other workspaces | Untrusted for each other | The same host names |
| Name server of a domain | Untrusted | The answer to the question for the TXT entry |
| Web server of the operator | Trusted with the key | The question about certificates |
| Operator | High | Settings, `projektrack:tenant:people`, `projektrack:tenant:release-address`, the system check |

## 3. Threats

Rate likelihood (L) and impact (I) as 1 (low) to 3 (high); risk = L x I.

| ID | Category | Threat | L | I | Risk | Mitigation | Verification | Status |
|---|---|---|---|---|---|---|---|---|
| S-01 | Spoofing | Somebody opens a workspace in the name of another person. | 2 | 2 | 4 | Nothing exists before the link in the mail was confirmed; what was typed is not in the mail; not confirmed means deleted after 24 hours. | "opens a workspace only after the link in the mail was confirmed", "puts nothing that was typed into the mail", "forgets a request nobody confirmed after 24 hours" | Mitigated |
| S-02 | Spoofing | A workspace uses a domain that is not its own. | 2 | 3 | 6 | The address opens nothing before the entry with a random value was found; a proved one is taken for all others. | "opens the workspace at an own address only after the domain was proved", "leaves an address to whoever proves it, and a proved one to nobody else" | Mitigated |
| S-03 | Spoofing | A free workspace writes mails that look like those of the operator or of a bank. | 3 | 2 | 6 | The sender carries the name of the installation, not of the workspace; 50 mails a day. | "lets a workspace nobody pays for send only few mails a day, in the name of the installation" | Mitigated; the text of a mail stays theirs, SGN-1 |
| T-01 | Tampering | A stolen session or token makes a domain of the attacker the main address and gets the links that set passwords. | 2 | 3 | 6 | Only with a fresh password, never by API; in the audit log. | "asks for the password again before the main address changes", "does the same over the API" | Mitigated |
| T-02 | Tampering | A request with another host name or port leads the link in the mail to somebody else. | 2 | 3 | 6 | The link is made from the settings, not from the request, and is not kept in the session. | "writes the link with the address of the settings and keeps it out of the session" | Mitigated |
| I-01 | Information disclosure | The form tells whether an address is known here. | 3 | 1 | 3 | The same answer in every case, also when too many mails were asked for. | "says the same for an address that is used here already", "sends nothing to robots and only few mails to one address, and does not say so" | Mitigated |
| I-02 | Information disclosure | The question about certificates lists customers, or shows that this is the program. | 2 | 2 | 4 | Answers only with the key; without it like any unknown path. New addresses are random. | "answers the question about certificates like any unknown path", "answers the web server only for proved addresses of active workspaces, and nobody else" | Mitigated; certificates themselves are public, see SGN-4 |
| D-01 | Denial of service | Robots open workspaces until disk, mail or certificates run out. | 3 | 2 | 6 | A hidden field, 10 requests an hour for a subscriber, 20 workspaces and 200 mails a day for the installation, 3 mails a day for a mailbox; the system check says when the day is full. | "opens only so many workspaces a day, and tells the operator", "counts a mailbox once, whatever stands behind the plus, and a subscriber by the block of addresses" | Mitigated, rest SGN-2, SGN-3 |
| D-02 | Denial of service | A name server that never answers holds processes. | 2 | 2 | 4 | One check at a time for a workspace; 20 a minute. | "looks for one entry at a time, and proves ten addresses a day at most" | Mitigated |
| E-01 | Elevation of privilege | Who signed up gets rights of the operator or commercial modules. | 2 | 3 | 6 | Such a workspace counts as one with a plan: no system check, no commercial modules, no AI server in the own network, no seat of the license. | "gives nobody who signed up the rights of the operator", "gives the free plan none of the commercial modules, whatever the installation has", "counts nobody of such a workspace as a user of the license, and offers it no server of the own network" | Mitigated |
| E-02 | Elevation of privilege | An own address takes rules for browsers to other hosts of the domain. | 1 | 2 | 2 | `includeSubDomains` only at the address of the installation. | "tells browsers about other hosts of a domain only at the address of the installation" | Mitigated |
| R-01 | Repudiation | Nobody knows who entered, proved or removed an address. | 1 | 2 | 2 | Each is in the audit log. | Review | Mitigated |
| D-03 | Denial of service | A stranger with a free workspace sends small crafted spreadsheets, invites thousands or uses up the public VAT registers for everybody. | 3 | 3 | 9 | Spreadsheets: see D-01 in `core-administration.md`. Ten lists of people in an hour and 50 mails a day for a free workspace. The registers: 200 questions a day for a company, 60 a minute for the installation. | `TableFileTest.php`, `PeopleListTest.php` "takes ten lists in an hour, by the page and the API together", `VatRegisterTest.php` "asks no more than a day allows for one company" | Mitigated |

## 4. Residual risks

No open risk is medium or high.

| Risk | Why it may be accepted | Accepted by | Review date |
|---|---|---|---|
| SGN-1 (low). A free workspace can still write 50 mails a day with a text of its own to strangers. | The sender names the installation, the operator can close the workspace. | Open: product-owner | 31.01.2027 |
| SGN-2 (low). A stranger can use up the 3 mails a day of an address that is not theirs, so its owner cannot sign up that day. | Tomorrow it works again; more mails would be the greater harm. | Open: product-owner | 31.01.2027 |
| SGN-3 (low). Each free workspace may keep 10 GB of files, 20 new ones a day. | The operator is told when the day is full and sees the room. A smaller quota for the free plan is an option of the operator. | Repaired in 0.24: 1 GB for a workspace nobody pays for (`UPLOAD_QUOTA_FREE_MB`); "gives a workspace nobody pays for less room for files" | 25.12.2026 |
| SGN-4 (low). A domain that lapses and gets another owner still opens the workspace, and its links in mails lead there, until somebody removes it. | The new owner sees the page to sign in only. The operator frees it with `projektrack:tenant:release-address`. Repair: look for the entry again from time to time. | Repaired in 0.24: administrators are told once when an own address leads elsewhere; nothing is removed by itself; "tells the administrators once when an own address leads to another server" | 25.12.2026 |
| SGN-5 (low). The authority for certificates limits how many a domain gets in a week. | 20 new workspaces a day can be more than that, and then new ones get no certificate until the next week. The guide says to use a wildcard certificate where many are expected; on plain hosting it is needed anyway. | Open: product-owner | 31.01.2027 |

## 5. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 25.12.2026 | Initial model from the code and the review of `next-1-0` | Open |
| 2 | 25.12.2026 | Low risks repaired (S-1779, S-1780) | security-engineer, see `docs/qa/0.24.md` |
| 3 | 25.12.2026 | What a stranger reaches with a free workspace: file reader, lists of people, VAT registers (S-1795, S-1799, S-1801) | Findings of the security review of 25.12.2026 repaired, retest open |
