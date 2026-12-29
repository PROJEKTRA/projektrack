# Threat model: Sign-in with a passkey

| Field | Value |
|---|---|
| Module key | core (`App\Auth`) |
| Edition | Community |
| Version of this model | 2 |
| Last updated | 26.12.2026 |
| Authors | backend-engineer, from the findings of the security review of S-1802 |
| Independent reviewer | security-engineer (the code); the text is open |
| Status | Draft |
| Related ADRs and stories | S-1802, S-0905, PRD-ONB-08, PRD-SEC-03, `docs/security/security-baseline.md` |

Rules: synthetic examples only; every threat has an owner, a mitigation and a test or review gate that verifies it. Open high risks block the milestone. The owner of every threat is the backend-engineer.

Tests without a file are in `tests/Feature/Auth/PasskeyTest.php`.

---

## 1. Scope and assets

- What it does: a person makes a passkey on a device and signs in with it, or confirms with it who they are, instead of password and code. The device checks the person (finger, face or PIN).
- In scope: `app/Auth/Passkeys/`, the eight routes for passkeys, the two pages that confirm who somebody is, the mails about passkeys.
- Out of scope: password, authenticator app and sessions (see the baseline); sign-in by a company directory (not built); the API, which has no route for passkeys.

| Asset | Classification | Why it matters |
|---|---|---|
| The account | confidential | One step replaces the password and the second factor. |
| Public key and identifier of a passkey | personal | Not secret, but tells that a person has one. |
| The question in the session | control | An answer counts only for the question it was given for. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| Stranger | Untrusted | The question and the answer before the sign-in |
| Person who is signed in | Medium | Register, rename, remove, confirm |
| Somebody at an open computer | Untrusted | The same as the person, until a confirmation is asked for |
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
| T-01 | Tampering | A passkey is added at the moment in which the account is recovered or closed. | 1 | 3 | 3 | Compared under a lock with the version of the sessions and the state of the account. | "lets a reset at the same moment win (R26-6)" | Mitigated |
| R-01 | Repudiation | Nobody knows who added, renamed or removed a passkey, or that a copy was used. | 2 | 2 | 4 | Each is in the audit log, as are the removal of all of them, a sign-in with one (also when it stops at the code), a confirmation, and a refused answer with an old counter; of the last one the person gets a mail. | "names a copy of the passkey as the reason in the audit log", "tells the person that there may be a copy of their passkey (R26-15)", "tells the person about a new and a removed passkey, and writes down a new name (R26-2, R26-10)" | Mitigated |
| I-01 | Information disclosure | A stranger learns whether somebody has an account or a passkey. | 3 | 1 | 3 | The question before the sign-in names nobody; every refusal says the same. Only who knows the identifier of a passkey of the account learns that the account is locked. | "refuses with the same words whatever is wrong" | Mitigated |
| D-01 | Denial of service | Long answers or many questions slow the installation down. | 2 | 2 | 4 | An answer over 64 KB is not read; 60 questions a minute for an address, counted apart from the sign-ins. | "refuses an answer that is too long before it is read (R26-7)", "does not use up the sign-ins with questions for passkeys (R26-11)" | Mitigated |
| D-02 | Denial of service | Somebody locks a person out with wrong answers. | 1 | 2 | 2 | It counts for the lock only with the identifier of a passkey of the person, which strangers do not get. Somebody at an open computer can cause a lock of some minutes, as with wrong passwords. | "counts for the lock of the account and obeys it" | Mitigated |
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

## 5. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 25.12.2026 | Initial model from the code and the review of S-1802 | Open |
| 2 | 26.12.2026 | Findings of the second review: a passkey that can be copied is one factor once the app is set up (S-06), removal of all passkeys is written down and told, risks rated with L x I, PK-4 to PK-6 added | Open |
| 3 | 29.12.2026 | Accounts of customers sign in on the same page and reach only the portal; they get no passkeys, because every page of them is closed to the portal. Accounts of the type Service are refused by every way to sign in. Both in `service-desk.md` (S-03, E-01, E-02) | Open |
