# Next release: stories from findings carried over

Status: stories written before the code. The release number and its name are the owner's. Format and Definition of Done as in `E02-owner-requests-21-12-2026.md`.

## S-1724 A link copied by hand names the person it is for (BL-127, finding R16-SEC-7)

Status 23.12.2026: built (quotes and sign-offs, screen and API, with tests).

As the person who is responsible for what leaves the company
I want that a link to a quote or a sign-off can only be copied for a named address of an allowed domain
so that the policy for external sharing also holds for links that are not mailed by the system.

Today (read in the code on 21.12.2026): "copy link" on a quote and on a service report sign-off makes a link without any address. The policy never judges such a link, and the list of links outside the policy cannot show it.

Assumptions (the owner decides when one is wrong): the address is asked for only while the policy is on; the system cannot check that the link is really sent to that address, the address is a named record that the policy judges; links made before stay as they are.

```gherkin
Scenario: The policy is off
  Given no allowed domains are set
  When I copy the link of a quote
  Then I get the link without being asked for an address

Scenario: The policy is on and no address is given
  Given only "customer.test" is allowed
  When I copy a link without an address
  Then no link is made and the form asks for the address

Scenario: An address outside the allowed domains
  Given only "customer.test" is allowed
  When I copy a link for "spy@evil.example"
  Then no link is made, I read which domains are allowed
  And the refusal is in the audit log with the domain only

Scenario: An allowed address
  Given only "customer.test" is allowed
  When I copy a link for "buyer@customer.test"
  Then I get the link and it keeps that address
  And the audit entry of the link names me, the time and the domain

Scenario: The policy gets stricter later
  Given I copied a link for "buyer@customer.test"
  When the allowed domains no longer contain "customer.test"
  Then the list of links outside the policy shows that link with the address, who made it and when
```

Priority Should. Estimate 6 h. Dependencies: BL-061. Modules: core (`SharedLinks`), `Quotes`, `Signoff`. Edition: Community and Business (sign-off). Reviewers: `security` (independent of the author), `ux`, `qa`.

First version: built as written for quotes and service report sign-offs, on the screen and over the API (field `recipient`). The address is kept on the link (`shared_links.recipient`); the audit entry holds the domain only.

## S-1725 A report and the invoice from the same time show the same amount (BL-129, finding R16-FIN-17)

Status 23.12.2026: not built (the invoice from time still has one line per job role). Blocked: "Waits for the owner" (the two points to confirm below).

As the person who sends invoices
I want that the invoice made from time comes to the same amount as the signed service report
so that the customer never pays a cent more or less than they signed.

**Waits for the owner.** Ruling of the finance review of 21.12.2026 (no accountant needed, a rounding convention under ADR-0004): on every document the minutes of one work package at one hourly rate are added up and rounded once, half up; the job role, the person and the contract never split that group. Only the invoice made from time deviates today.

To confirm before any code:

1. Job roles with the same rate on one work package become **one** invoice line that names each role with its hours (today: one line per role, decided on 18.12.2026). The minimum billing per role and day stays.
2. "Not invoiced" of a project becomes the approved time that is on no issued invoice, rounded the same way. Then value = invoiced + not invoiced no longer holds to the cent across several invoices.

Issued invoices and approved reports do not change. Invoices drafted before the change keep one line per role (a marker on the invoice). "Cancel and re-issue" and copy rebuild hours and may differ by a cent as today, with the existing warning.

```gherkin
Scenario: Two roles at one rate
  Given Developer 1 minute and Tester 1 minute at 80.00 EUR on one work package
  When I approve a service report and make an invoice from the same time
  Then both come to 2.67 EUR and nothing of it stays "not invoiced"

Scenario: An invoice issued before the change
  Given an invoice with one line per role
  When the project page is opened after the change
  Then the invoice is unchanged and nothing of its time shows as "not invoiced"

Scenario: A rate change in the month
  Given Developer at 80.00, Tester at 80.00 and from the 15th at 90.00, 1 minute each on two days
  When I make the invoice from the time
  Then it has one line per rate and comes to the amount of the report
```

Priority Should. Estimate 10 h. Modules: `Invoices` (draft from time, `BilledTime`), `Projects` (figures). Reviewers: `finance-tax`, `qa`; tests first.
