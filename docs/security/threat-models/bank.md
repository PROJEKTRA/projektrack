# Threat model: Bank

| Field | Value |
|---|---|
| Module key | `bank` |
| Edition | Community |
| Version of this model | 1 |
| Last updated | 29.12.2026 |
| Authors | security-engineer |
| Independent reviewer | open (finance-tax-expert for the money, backend-engineer for the facts) |
| Status | Draft |
| Related ADRs and stories | ADR-0004, PRD-SEC-02, S-1727, S-1728, S-1730, S-1732, S-1733, S-1749, S-1872, S-1882 |

Rules: synthetic examples only; every threat has an owner, a mitigation and a test or review gate that verifies it. Open high risks block the milestone. The owner of every threat is the backend-engineer.

Tests without a path are in `modules/Bank/tests/`.

---

## 1. Scope and assets

- What the module does: it takes in statement files of the bank, proposes which payment belongs to which invoice, expense or supplier invoice, and books only what a person confirms. It makes a transfer file for expenses and keeps the cash book. It has no connection to a bank and sends no money.
- In scope: `modules/Bank`, its pages, its endpoints under `/api/v1/bank`, the kept files.
- Out of scope: invoices, expenses and supplier invoices (reached only through contracts), the online banking of the company.

| Asset | Classification | Why it matters |
|---|---|---|
| Account numbers of the company, payers and employees | finance, personal | Fraud and wrong transfers. |
| Transactions with names and texts | finance, personal | Show who pays whom, also third parties and wages. |
| Original statement files and receipts | finance, personal | Hold everything, unmasked. |
| Transfer file | finance | A changed account number sends money to a stranger. |
| Matches and cash book | finance | Decide what counts as paid; evidence for the tax office. |
| Remembered payers | personal | Link an account to a customer. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| Anonymous or shared-link visitor, portal user | Untrusted, low | None |
| Employee without a right of the bank | Medium | None |
| Tax adviser | Medium, reads only | Pages and endpoints with `bank.view` |
| Finance user | High | All pages, import, matching, transfer file, cash book |
| Tenant admin | High, tenant scope | As finance user, bank accounts |
| Instance operator | High | Database, `.env`, change of the application key |
| Connected app | Low | Endpoints with `bank:read` and `bank:write`, no downloads |
| Bank file | Untrusted content | Import of CAMT.053, MT940 and CSV |

## 3. Data flow diagram

```mermaid
flowchart LR
  P[Person] -- statement file --> W[Web app]
  A[App or token] -- HTTPS --> W
  W --> DB[(Database)]
  W --> F[Private files]
  W -- contracts --> M[Invoices, expenses, supplier invoices]
  W -- transfer file --> P
  P -- upload by hand --> B[Online banking]
```

Trust boundaries:
1. Statement file to the application: the content is not trusted.
2. Tenant to tenant.
3. Bank to other modules: contracts check their own rights and scopes.
4. Transfer file on the computer of the person: outside the control of the application.

## 4. Permissions and tenant scope

Every query has the global tenant scope; foreign keys between the tables of the bank hold the tenant too.

| Action | Permission | Scope of a token | Restrictions | Negative test |
|---|---|---|---|---|
| See accounts, transactions, cash book | `bank.view` | `bank:read` | Account number masked | `BankTest`, "shows the accounts and the transactions only to those with the right, and never across tenants" |
| Add an account | `bank.accounts.manage` | `bank:write` | Number and currency never change | `BankApiTest`, "adds an account by API, shows four characters of it and refuses the same IBAN again" |
| Import | `bank.import` | `bank:write` | 20 a minute | `BankApiTest`, "imports a file with the write scope and refuses it with a read scope or without the right" |
| Match, undo | `bank.match` and the right to record payments | `bank:write`, `invoices:write` | At most 50 at once | `MatchingTest`, "books nothing for a user without the right to record payments, and the transaction stays open" |
| Pay out expenses | `bank.match`, `expenses.approve` | `bank:write`, `expenses:write` | Never the own expenses | `PayoutTest`, "needs the right to match and the right to mark expenses paid, and never pays the own expenses" |
| Pay a supplier invoice | `bank.match` and the right on the invoice | `bank:write` and the scopes of that module | Only the proposed one | `SupplierPayoutTest`, "needs the right to match here and the right on the invoices there" |
| Download statement, receipt, cash book | `bank.view` | Own token only, never an app | Fresh password on the page, audited | `BankApiTest`, "gives the original of a statement to a person, never to an app, and has no endpoint for payments" |
| Transfer file | `bank.view` and the right to pay expenses back | No endpoint | Fresh password, audited | `TransferTest`, "asks for a recent password before the file or a changed account, and serves no file without the expenses module" |
| Cash entry, correction, seal | `bank.cash.write` | `bank:write` | Sealed months are closed | `CashBookTest`, "shows the cash book only with the right to see the bank and lets only the right to write it change it" |

## 5. STRIDE analysis

L and I from 1 to 3; risk = L x I; 6 or more is high. The risk is the one before the mitigation. "Closed" means that the control stands in the code and a test for it exists.

| ID | Category | Threat | L | I | Risk | Mitigation | Verification | Status |
|---|---|---|---|---|---|---|---|---|
| S-01 | Spoofing | A made-up statement marks invoices as paid. | 2 | 3 | 6 | The file must name the account; balances must add up and follow the neighbours; CSV is marked as unverified; a person confirms; the original is kept with its hash | `BankTest`, "refuses a statement of another account, another currency, an overlap and a changed statement under the same number" | Closed, rest see BNK-1 |
| T-01 | Tampering | The account of an employee is changed before a transfer file is made. | 2 | 3 | 6 | Fresh password for the change; the screen marks accounts changed this week; old and new end in the audit log | `TransferTest`, "leaves a payee outside the SEPA area out of the XML file and marks an account changed this week" | Closed |
| T-02 | Tampering | The browser sends other amounts or invoices than were shown. | 2 | 3 | 6 | Amounts are asked again on the server, under a lock | `MatchingTest`, "refuses an amount or an invoice the person did not see, and a payment of another account" | Closed |
| T-03 | Tampering | A payment is taken in or booked twice. | 2 | 2 | 4 | Unique keys for file, statement and transaction; lock on account and transaction | `BankTest`, "takes the same file twice without a second transaction"; `PayoutTest`, "books a payment once and an expense once, also when two payments fit it" | Closed |
| T-04 | Tampering | A cash entry or a sealed month is changed in the database. | 1 | 3 | 3 | Numbers without a gap, hash of the sealed month, daily check | `CashBookTest`, "raises an alarm for a sealed month that changed or is gone" | Closed |
| R-01 | Repudiation | Nobody knows who booked, made a transfer file or took a file. | 2 | 2 | 4 | Audit entry for each of them, without a full account number; the hash of the transfer file | `TransferTest`, "puts the recipients, the end of their accounts and the hash of the file into the audit, and the change of an account with its old and new end" | Closed |
| I-01 | Information disclosure | Account numbers are read from a copy of the database. | 2 | 3 | 6 | Encrypted, with a keyed hash to find them; the hash of a payer is of its company | `MatchingTest`, "keeps the remembered payer under a hash of its own company, not the one the accounts use" | Closed; names and texts see BNK-2 |
| I-02 | Information disclosure | Another company reads payments by a guessed id. | 1 | 3 | 3 | Tenant scope on every query | `BankTest`, "shows the accounts and the transactions only to those with the right, and never across tenants" | Closed |
| I-03 | Information disclosure | An XML file reads files of the server or calls other addresses. | 2 | 3 | 6 | A document type is refused, no network access while reading | `BankTest`, "refuses a document type declaration, text that is not XML and XML that is not a statement" | Closed |
| I-04 | Information disclosure | A name runs as a formula when the person opens an export. | 1 | 2 | 2 | Such texts get a mark in front | `TransferTest`, "writes a plain list for an account in another currency, and keeps names from acting as formulas" | Closed |
| D-01 | Denial of service | A huge or deeply nested file uses up the server. | 2 | 2 | 4 | 10 MB, depth 24, 400 statements, 20000 entries, 20 imports a minute | `BankTest`, "refuses a statement nested too deeply inside, with too many statements or entries, and a bad period" | Closed |
| D-02 | Denial of service | Remembered payers are lost when the key is changed with a wrong earlier key. | 1 | 2 | 2 | Nothing of a company is deleted while the account of one of its payments cannot be read; the command says how many stay, and the next run with the right key finds them | `MatchingTest`, "forgets no payer of a company while the account of one of its payments cannot be read (review of 0.31)" | Closed |
| E-01 | Elevation of privilege | A token books more than its scopes say, through another module. | 2 | 3 | 6 | The scope of the other module is needed too | `MatchingTest`, "confirms and takes back over the API only with both scopes, bank and invoices, and books the amount of the proposal" | Closed |
| E-02 | Elevation of privilege | A company made a role of its own, and it gets rights of the bank by itself. | 1 | 3 | 3 | Only the built-in roles get them | `CashBookTest`, "gives the roles a company made itself no right of the bank when the module is switched on" | Closed |

## 6. Invisible by default checklist

- [x] New routes and downloads carry no-index headers (middleware for every response; no shared links in this module).
- [x] No third-party requests: the module calls no address.
- [x] No product name, version or framework before login: the module has no public page.
- [x] Tokens never logged, never in a referrer, never in outbound URLs: the module makes none.

## 7. Finance and AI specifics

- Money is integer minor units. Transactions, matches and cash entries are never deleted: a match is taken back with a negative payment, a cash entry with a reversing entry. Cash numbers have no gap within a year.
- BAM and EUR are matched at the fixed rate, one confirmation at a time.
- AI: the module uses none and gives none of its data to a provider.

## 8. Residual risks and decisions

| Risk | Why accepted | Accepted by | Review date |
|---|---|---|---|
| BNK-1. A person or app with `bank:write` and `invoices:write` can take in a made-up file and confirm it. | The bank signs no file. The kept original, the mark for CSV and the audit log show it later. Give apps only `bank:read`. | open (owner) | 30.06.2027 |
| BNK-2. Names and payment texts are readable in the database. | They are needed to search and match. Backups are encrypted. | open (owner) | 30.06.2027 |
| BNK-3. The transfer file can be changed on the computer before it is uploaded. | Outside the application. The person compares count and total at the bank; the audit log holds the hash. | open (owner) | 30.06.2027 |
| BNK-4. Who has `bank.view` sees all accounts of the company, also payments of wages. | One right for all accounts; it is marked as sensitive. | open (owner) | 30.06.2027 |

## 9. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 29.12.2026 | Initial model | open |
