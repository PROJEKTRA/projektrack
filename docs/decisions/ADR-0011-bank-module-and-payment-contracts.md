# ADR-0011: The bank module keeps what the bank reported, and records payments through contracts

- **Status:** Proposed, 21.12.2026, after the review of the solution architect and the finance and tax expert; accepted by the product owner with the stories S-1727 to S-1730.
- **Deciders:** Product owner, solution architect, finance and tax review
- **Related:** S-1727, S-1728, ADR-0004 (money), ADR-0002 (modules)

> **Legal disclaimer.** Statements about law describe the intended behavior. Every statement marked **[accountant]** must be confirmed in writing before the software is relied on for it.

## Context

Companies receive statements as files from their bank. The software must show them, keep them as the bank reported them, and later propose which invoice or expense a payment belongs to. Invoices and expenses live in other modules, which Bank may not read or write directly.

## Decision

1. **A module `Bank`** requires only the core; `invoices` and `expenses` are optional. Each of those modules owns the contract that Bank calls to record a payment, with the right check inside it. Bank owns its own match rows.
2. **A transaction is immutable.** Only its status and the reason for ignoring it change; a delete is refused. A wrong match is undone by a correcting entry, never by editing the transaction. Original files are kept with their hash until the end of the legal retention period, then purged by the retention job **[accountant]** (8 years in Germany; Bosnia and Herzegovina to be confirmed).
3. **Duplicates:** the bank's entry reference with day and amount, else the statement and the position of the entry; two real payments of one day stay two. A statement under a known identity with other content is refused, not merged.
4. **Balances are chained by date**, not by the order of import; a gap is refused with the difference named; a statement without balances is stored as unverified.
5. **Files are read as streams:** a document type declaration is refused, nothing is fetched, size, depth and the number of entries are bounded; amounts are decimal text, never floats.
6. **IBANs** are stored encrypted with a keyed hash for lookup; the IBAN check is one shared helper of the core. A domestic account number is accepted as such and is not turned into an IBAN until the accountant confirms the rule **[accountant]**.
7. **Both days are kept.** The booking day is the default day of a payment; the value day serves dunning and interest and is never in the future. A payment in another currency than the invoice needs a confirmed rate **[accountant]**. Built 23.12.2026 for BAM and EUR only (fixed rate): the module converts, `Invoices` is given the amount in the currency of the invoice and still refuses a mismatch.
8. **The first version is not a ledger.** "Paid" means that a bank credit was matched; it is not a cash book, not a certified book and not a tax basis.

## Consequences

Matching needs two small contracts in `Invoices` and `Expenses` (S-1728) and a nullable source key on invoice payments so that a payment is recorded once. The statement files hold personal data of third parties: the module is for administrator and controller only, nothing of a statement is written to the audit log except counts, and the files never leave the server.
