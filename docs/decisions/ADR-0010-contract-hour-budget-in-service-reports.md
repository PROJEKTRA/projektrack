# ADR-0010: Contract hour budget in service reports: working time, not billable time

- **Status:** Accepted by the product owner, 09.12.2026: the hour budget is an internal effort budget (points 1 and 2); quotas sold to the customer (point 3) are not planned. The question for the accountant stays open.
- **Deciders:** Product owner, finance and tax review
- **Related:** ADR-0004 (money, tax engine and rounding), S-0941 (budget alerts), S-0953 (contract and hour budget in the report header), QA report 0.10 (finance review of round 2)

> **Legal disclaimer.** Statements about tax law in this ADR describe the intended software behavior. Every statement marked **[accountant]** must be confirmed by PROJEKTRA's accountant (and, for German customers, by a German tax advisor) before it is relied on.

## Context

The header of a service report shows, per contract of its rows, the hour budget of the contract, what was used of it by the end of the period and what remains. "Used" is the approved working time (`duration_minutes`, corrections included) of all people on all work packages of the contract up to the end of the period, before rounding; it is the same figure the budget alerts count (S-0941).

The rows and totals of the report show billable time: rounded per cell (one person, one work package, one day) by the rule of the contract, with its minimum. With a rounding of 15 or 60 minutes the two figures differ, and the customer reads the header next to the billable total. The finance review of round 2 found the old labels ("Budget used", "Budget remaining") open to the reading that the budget counts what is billed.

## Decision (proposed)

1. **Internal effort budgets keep raw minutes.** The hour budget of a contract stays an effort budget: the report header and the budget alerts both count approved working time before rounding, so they never disagree. This is the current behavior.
2. **The labels say what is counted.** The header now reads "Approved working time on the contract up to the end of the period, all people, before rounding" and "Remaining (by working time)", in every document language (web view, PDF, Word). Reports approved before keep their sealed labels.
3. **If budgets are customer quotas, both switch together.** Should the product owner decide that a contract budget is a quota sold to the customer (prepaid hours), it must count billable minutes (rounded, minimum included), and the budget alerts must switch to billable minutes as well, so the header, the alerts and the invoice agree. That is a change of S-0941 and of the header, not of the labels only, and is not part of 0.10.

## Open question for the accountant

- **[accountant]** A report or invoice period that spans a change of the statutory VAT rate is not split by the date of the service. In Germany the tax arises with the end of the period in which the service was performed (UStG section 13(1) no. 1 a) and the invoice has to state the time of the service (UStG section 14(4) no. 6); a rate change inside the period may require separate lines per rate and date. The same question applies to PDV in Bosnia and Herzegovina. To be confirmed: whether service reports and invoices from reports must be split at a rate change date, or whether a warning that asks for shorter periods is enough.

## Consequences

- No change of the figures; customers read what the figure is.
- Point 3 was decided against on 09.12.2026: the budget is an internal effort budget.
- Since 0.28 (S-1841) a contract can hold planned hours of a job role for each month, each quarter or the whole contract. They follow point 1: planning inside the company in working time before rounding, on no document for the customer. They are no quota sold to the customer.
- Since 0.11 (P-4, QA report 0.10, section 6) the time on a contract is the time booked on it: an entry counts at the contract its work package had when it was booked, in the header, the budget alerts and the contract totals alike, wherever the package is now.
