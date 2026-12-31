# Threat model: Sign-in

| Field | Value |
|---|---|
| Module key | core (`App\Auth`) |
| Edition | Community |
| Version of this model | 6 |
| Last updated | 31.12.2026 |
| Authors | backend-engineer, from the findings of the security reviews of S-1802 and of 0.31 |
| Independent reviewer | security-engineer (the code); the text is open |
| Status | Draft |
| Related ADRs and stories | S-1802, S-1883, S-0905, PRD-ONB-08, PRD-SEC-03, `docs/security/security-baseline.md` |

Rules: synthetic examples only; every threat has an owner, a mitigation and a test or review gate that verifies it. Open high risks block the milestone. The owner of every threat is the backend-engineer.

Tests without a file are in `tests/Feature/Auth/PasskeyTest.php`.

---

## 1. Scope and assets

- What it does: a person makes a passkey on a device and signs in with it, or confirms with it who they are, instead of password and code. The device checks the person (finger, face or PIN). A company can let people in from its own networks only.
- In scope: `app/Auth/Passkeys/`, the eight routes for passkeys, the two pages that confirm who somebody is, the mails about passkeys; the list of networks (`AllowedNetworks`, checked by `EnsureSessionIsValid` on every page of an open session), the lock of an account (`LoginThrottle`), and the sign-in with another provider (`SsoController`) as far as the list and the lock hold for it.
- Out of scope: password, authenticator app and sessions (see the baseline); what another provider does before it answers; the API, which has no route for passkeys.

| Asset | Classification | Why it matters |
|---|---|---|
| The account | confidential | One step replaces the password and the second factor. |
| Public key and identifier of a passkey | personal | Not secret, but tells that a person has one. |
| The list of networks | control | Decides from where a stolen password is worth something. |
| The question in the session | control | An answer counts only for the question it was given for. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| Stranger | Untrusted | The question and the answer before the sign-in |
| Person who is signed in | Medium | Register, rename, remove, confirm |
| Somebody at an open computer | Untrusted | The same as the person, until a confirmation is asked for; after a sign-in with a second factor that is later (S-15) |
| Administrator | High | Removing the passkeys of a person together with the second factor |
| Maker of the device or its password store | Outside | May copy a passkey to other devices of the same person |

Trust boundaries: browser to application; device to browser; company to company, each with its own address.

## 3. Threats

Rate likelihood (L) and impact (I) as 1 (low) to 3 (high); risk = L x I.

| ID | Category | Threat | L | I | Risk | Mitigation | Verification | Status |
|---|---|---|---|---|---|---|---|---|
| S-01 | Spoofing | A page that looks the same gets an answer and uses it here. | 2 | 3 | 6 | A passkey is bound to the address; the address in the answer is compared. | "works only at the address and in the company it was made for" | Mitigated |
| S-02 | Spoofing | An answer that was seen once is sent again. | 2 | 3 | 6 | Each question is answered once, within five minutes and for one purpose, also with a copy of the session. | "takes an answer once, in time and only for what was asked", "writes down an answer that is used twice (R26-9)" | Mitigated |
| S-03 | Spoofing | Somebody at an open computer adds a passkey of their own and keeps the way in. | 2 | 3 | 6 | A fresh confirmation before one is made; a mail to the person for each that comes or goes; at most ten. | "asks for a fresh confirmation before one is made", "tells the person about a new and a removed passkey, and writes down a new name (R26-2, R26-10)" | Mitigated |
| S-04 | Spoofing | After an account was taken over and recovered, a passkey of the attacker stays. | 2 | 3 | 6 | A reset by an administrator, the operator or the mail with a new password, a password set by an administrator, leaving the company and setting up a second factor remove all passkeys, after the version of the sessions moved on; one entry in the audit log says how many. A person who changes only the password or the app or signs out the other sessions is told how many passkeys still open the account. | "forgets the passkeys when the account is recovered or gets a second factor (R26-1, R26-3)", "offers the reset for a person who has a passkey but no app, and names those that stay (R26-4, R26-5)", "says that passkeys stay when the other sessions are signed out (R26-13)", "writes down and tells that all passkeys are gone (R26-14)", "removes a passkey that was made at the moment of the second factor (R26-12)" | Mitigated |
| S-05 | Spoofing | The device did not check the person, so whoever holds it signs in. | 1 | 3 | 3 | The check is demanded when a passkey is made and each time it is used. The device says itself that it did so; no proof of the maker is asked for (PK-4). | "makes no passkey when the device did not check the person" | Mitigated |
| S-06 | Spoofing | Somebody takes over the store that copies a passkey, and signs in as an administrator or in finance, or confirms as them in an open session. | 2 | 3 | 6 | Once the app is set up, and some roles have to, a passkey that can be copied stands for the password only: the sign-in asks for the code as well, and a confirmation takes only the code. A key that stays on its device does for both. The list says which can be copied. | "takes a passkey that can be copied for the password only, once the app is set up (PK-1)" | Mitigated |
| S-10 | Spoofing | A made-up forwarding header puts a stranger into the office. | 2 | 2 | 4 | Only the named proxy counts. With a proxy setting that believes everybody (`*`, `REMOTE_ADDR`, whole networks of all addresses) a list cannot be switched on, and the system check warns while one counts. | `AllowedNetworksTest`: "cannot be switched on while a proxy hides the addresses", "warns the operator while a list counts and every proxy is believed" | Mitigated |
| S-11 | Spoofing | A silent proxy gives everybody one address, and that address is allowed. | 2 | 2 | 4 | With an own address of an internal network the list is saved only after the person says that the server is used only inside it; the audit log keeps that. | `AllowedNetworksTest`: "is switched on from an address of an own network only when the person says that the server is used only there" | Mitigated |
| S-12 | Spoofing | A stolen session, remember-me cookie or token is used elsewhere. | 2 | 3 | 6 | The list is checked on each page and each call, also of apps. | `AllowedNetworksTest`: "ends an open session outside, for this device only, and opens public pages as for anybody", "holds for tokens and tells the list by API" | Mitigated |
| S-13 | Spoofing | Who tries passwords takes a new IPv6 address for each try, so that no limit for an address ever counts. | 3 | 2 | 6 | Every limit for an address counts an IPv6 network of /64 as one visitor (`SharedLinks::limitKey`), at the sign-in, the reset, the sign-up, other providers and the API. Who has a /56 or /48 still has 256 or more of them; the lock of the account holds for all. | `LimitsPerNetworkTest`; `tests/docker/stack.sh` with a running stack | Mitigated |
| S-14 | Spoofing | Docker hands visitors on with the one address of its gateway, over IPv4 or IPv6, and all share one limit and one place in a list. | 2 | 2 | 4 | `PROXY_NETWORKS` names the networks of the stack, that of the edge proxy and `fc00::/7`, to the application and the scheduler; the system check names the address, and a list cannot be switched on by somebody who comes with one. An installation with an older `compose.yaml` gets no warning; the guide says so. | `DockerFilesTest` "names every network a gateway can be on ...", `DoctorTest`; `tests/docker/stack.sh`, `edge.sh` | Mitigated |
| S-15 | Spoofing | Somebody at a computer left open right after a sign-in with a second factor uses the period it opens (S-2150). | 2 | 3 | 6 | The sign-in opens pages, never a sensitive action, the routes of the second factor or what `RequireGivenConfirmation` guards: the page Security of the own settings with all it does, the page with the data of a person and its file, approving a report, the second look at an invoice or quote. It lasts as long as the period of the company, at most 60 minutes, counts for one session, and is gone after signing out. The answer of another provider is refused when somebody signed in meanwhile. | `ConfirmationGraceTest`, group "fewer questions"; `IntegrationsTest`: "opens the protected pages only with a code of its own, and never the open period of another person (S-2150)" | Mitigated |
| T-01 | Tampering | A passkey is added at the moment in which the account is recovered or closed. | 1 | 3 | 3 | Compared under a lock with the version of the sessions and the state of the account. | "lets a reset at the same moment win (R26-6)" | Mitigated |
| R-01 | Repudiation | Nobody knows who added, renamed or removed a passkey, or that a copy was used. | 2 | 2 | 4 | Each is in the audit log, as are the removal of all of them, a sign-in with one (also when it stops at the code), a confirmation, and a refused answer with an old counter; of the last one the person gets a mail. | "names a copy of the passkey as the reason in the audit log", "tells the person that there may be a copy of their passkey (R26-15)", "tells the person about a new and a removed passkey, and writes down a new name (R26-2, R26-10)" | Mitigated |
| I-01 | Information disclosure | A stranger learns whether somebody has an account or a passkey. | 3 | 1 | 3 | The question before the sign-in names nobody; every refusal says the same. Only who knows the identifier of a passkey of the account learns that the account is locked. | "refuses with the same words whatever is wrong" | Mitigated |
| I-10 | Information disclosure | The answer from outside tells whether the password was right. | 2 | 2 | 4 | The same answer and the same counting for both. | `AllowedNetworksTest`: "answers from elsewhere as to a wrong password, and only the audit log tells the reason", "neither locks the office out nor tells a right password by the lock" | Mitigated |
| D-01 | Denial of service | Long answers or many questions slow the installation down. | 2 | 2 | 4 | An answer over 64 KB is not read; 60 questions a minute for an address, counted apart from the sign-ins. | "refuses an answer that is too long before it is read (R26-7)", "does not use up the sign-ins with questions for passkeys (R26-11)" | Mitigated |
| D-02 | Denial of service | Somebody locks a person out with wrong answers. | 1 | 2 | 2 | It counts for the lock only with the identifier of a passkey of the person, which strangers do not get. Somebody at an open computer can cause a lock of some minutes, as with wrong passwords. | "counts for the lock of the account and obeys it" | Mitigated |
| D-10 | Denial of service | Strangers lock customers of the portal out while a list is on. | 2 | 2 | 4 | Tries from outside have a counter of their own; a device that signed in before has one of its own as everywhere. An administrator sees the lock and ends it. | `AllowedNetworksTest`: "lets a customer in from the device used before while strangers outside use up the tries", "shows an administrator the lock from outside and ends it, also after an earlier lock inside" | Mitigated |
| D-11 | Denial of service | The company locks itself out: with a wrong list, with an own IPv6 address that changes by itself, or because the operator publishes an AAAA record while the list has IPv4 addresses only. | 2 | 2 | 4 | The own address must be in the list; the page suggests the /64 instead of an own IPv6 address and says why; the guide warns before the AAAA record; `SIGN_IN_ADDRESSES=off` lets everybody in again, and the system check warns until it is gone. | `AllowedNetworksTest`: "refuses a list without the own address, and what is no network", "suggests the network instead of an own IPv6 address, which changes by itself", "lets everybody in again when the operator says so" | Mitigated |
| D-12 | Denial of service | Many tries fill the cache, and the system ends it again and again or locks of the sign-in are dropped. | 2 | 3 | 6 | The cache has a limit at half of its part and drops nothing when it is full (`noeviction`): locks and jobs stay, but nobody can sign in until there is room, which is chosen over a sign-in without locks. The system check warns at four fifths. | `DockerFilesTest` "lets the cache refuse what does not fit ...", `DoctorTest` "warns before the cache is full ..."; `tests/docker/stack.sh` fills it | Mitigated |
| E-01 | Elevation of privilege | A person confirms with the passkey of somebody else, or changes theirs. | 2 | 3 | 6 | Only the own passkeys count and can be seen. | "confirms who one is with a passkey of the own", "lets a person rename and remove only their own, and holds the limit" | Mitigated |

## 4. Residual risks

| Risk | L | I | Risk | Why it may be accepted | Accepted by | Review date |
|---|---|---|---|---|---|---|
| PK-1. The store of a device may copy a passkey to all devices of the person. Who takes over that store signs in as this person, when they have not set up the app. | 1 | 2 | 2 (low) | Without the app the password alone is enough, so a copied passkey is no weaker. Roles that ask for a second factor (as delivered administrator and controller) open nothing before the app is set up; other roles, for example a project lead or an own role with money, may be held without the app when the company does not ask for it. With the app see S-06. The list says which passkeys can be copied, and the person can remove them. | Open: product-owner | 31.01.2027 |
| PK-2. Devices whose counter always says 0 do not show that there is a copy. | 1 | 3 | 3 (low) | Common with stores that copy, and for those S-06 holds. A counter that goes back is refused, written down and told to the person. | Open: product-owner | 31.01.2027 |
| PK-3. A passkey that stays on its device replaces both factors in one step. | 1 | 3 | 3 (low) | The step needs the device and the person, and cannot be typed into a false page. Roles that ask for a second factor still set up the app first. | Open: product-owner | 31.01.2027 |
| PK-4. That the person was checked, and that a passkey cannot be copied, is what the device says; no proof of the maker is asked for. | 1 | 3 | 3 (low) | Registering a passkey asks for a fresh confirmation, with the code once the app is set up, and the person gets a mail for each. So only the person can register a device or program that lies about it, against the rule of their company. Asking for a proof would tell the program which device somebody has and shut out most of them. | Open: product-owner | 31.01.2027 |
| PK-5. Passkeys stay after a new password, a new app and signing out the other sessions. | 1 | 3 | 3 (low) | None of these says that a passkey is lost. The message names how many still open the account and to remove those the person does not know. | Open: product-owner | 31.01.2027 |
| PK-6. Who gets the address of a company after its contract for it ended could ask devices for the passkeys made there. | 1 | 1 | 1 (low) | The answer opens nothing without the program and its database. A company that changes its address registers new passkeys there. | Open: product-owner | 31.01.2027 |
| PK-7. Within 5 minutes of an invoice the person issued, somebody at the open computer can issue other drafts; within 5 minutes of an invitation, invite an address of their own with roles that touch neither money nor security. | 1 | 3 | 3 (low) | Asked for by the owner on 31.12.2026: the questions for each step held up daily work. An issued invoice can be cancelled, the approval limit still holds, at most 30 a minute, and each step is in the audit log; an invited person is in the list of people. | Open: product-owner | 31.01.2027 |

## 5. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 25.12.2026 | Initial model from the code and the review of S-1802 | Open |
| 2 | 26.12.2026 | Findings of the second review: a passkey that can be copied is one factor once the app is set up (S-06), removal of all passkeys is written down and told, risks rated with L x I, PK-4 to PK-6 added | Open |
| 3 | 29.12.2026 | Sign-in networks (S-1883), other providers, findings F1, F2 and F4 of the review of 0.31 | Open |
| 4 | 29.12.2026 | Limits by /64 (S-13), gateways of Docker over IPv6 and at the edge proxy (S-14), own IPv6 address and AAAA record (D-11), full cache (D-12): findings M1, M2, M3, M7 and M8 of the review of S-1949 and S-1950 | Open |
| 5 | 29.12.2026 | Accounts of customers sign in on the same page and reach only the portal; they get no passkeys, because every page of them is closed to the portal. Accounts of the type Service are refused by every way to sign in. Both in `service-desk.md` (S-03, E-01, E-02) | Open |
| 6 | 31.12.2026 | A sign-in with a second factor opens the protected pages, issuing and simple invitations ask once for 5 minutes (S-15, PK-7): S-2150 and its review | Open |
