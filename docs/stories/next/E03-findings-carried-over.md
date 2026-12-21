# Next release: stories from findings carried over

Status: stories written before the code. The release number and its name are the owner's. Format and Definition of Done as in `E02-owner-requests-21-12-2026.md`.

## S-1724 A link copied by hand names the person it is for (BL-127, finding R16-SEC-7)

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
