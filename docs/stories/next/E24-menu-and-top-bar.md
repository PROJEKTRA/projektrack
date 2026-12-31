# E24: Menu and top bar

Format and Definition of Done as in `E02-owner-requests-21-12-2026.md`.

Request of the owner, 31.12.2026, after the first look at 0.35: tidy up the corner with the logo, and fill the empty bar above the page, with a search for example.

| Story  | What a person can do                                 | Priority | Size | Edition   | Security | Finance |
| ------ | ---------------------------------------------------- | -------- | ---- | --------- | -------- | ------- |
| S-2125 | See the whole logo and the whole name in the menu    | Must     | S    | Community | no       | no      |
| S-2126 | Search from the middle of the top bar, on every page | Must     | S    | Community | no       | no      |

## S-2125 See the whole logo and the whole name in the menu

Persona: Amra, whose company has a wide logo with its name in it.

User story: As an administrator, I want my logo to be complete and readable in the menu, so that the program looks like ours.

What exists: logo and name share one line. A wide logo leaves no room, and the name ends in dots. A dark logo needs the switch "light background behind the logo" (S-1820), which nobody looks for.

```gherkin
Scenario: A wide logo
  Given a logo that leaves no room for the name beside it
  Then the logo has a line of its own and the whole name stands below it

Scenario: A square logo
  Then logo and name stay side by side, as before

Scenario: The narrow menu
  Then only the first square of the logo is shown, and a screen reader still hears the name

Scenario: A dark logo without a background
  Given Amra chooses a dark logo with transparent ground on the page of the brand
  Then the light background is switched on by itself, the preview shows it, and she can switch it off

Scenario: Without a change
  Then a logo that is already saved keeps its switch as it is
```

## S-2126 Search from the middle of the top bar, on every page

Persona: Emir, who jumps from page to page all day.

User story: As a person, I want the search in the bar above the page, so that it is always in the same place and the bar is of use.

What exists: the search field stands in the menu below the logo (S-1742), a phone has a magnifier in the bar. In the narrow menu the field is only an icon.

```gherkin
Scenario: On a tablet and a computer
  Then the search field stands in the middle of the bar with its shortcut, with the menu open or narrow
  And there is no second one in the menu

Scenario: Opening it
  When Emir clicks it, or presses Ctrl+K
  Then the search opens with the cursor in it

Scenario: On a phone
  Then the magnifier stays

Scenario: Little room
  Given a tablet of 768 px with the menu open and a long title
  Then field, title and icons stand on one line and nothing is cut off at the edge
```

## S-2150 Fewer questions for a code

Persona: Amra, administrator and owner of a small company, who signs in, invites people and issues invoices in one go.

User story: As an administrator, I want to be asked for a code only when it adds safety, so that I do not wait for the next code again and again.

What exists (S-1712, live since 0.29): one confirmation opens the protected areas for 5 to 60 minutes. Two things still ask too often. Signing in with password and code is not a confirmation, so the first protected page asks at once for another code, and the same code is never taken twice, so the person waits for up to 30 seconds. And every issued invoice, every invitation and every change of a role asks anew, because a confirmation is used up by one action.

```gherkin
Scenario: Right after signing in
  Given Amra has signed in with her password and a code, or with a passkey
  When she opens the settings within the period of the company
  Then she is not asked again

Scenario: Signed in without proof
  Given she comes back by "remember me", or signed in through another provider without a code here
  When she opens the settings
  Then she is asked as today

Scenario: Several of the same kind
  Given she has confirmed to issue an invoice
  When she issues the next one within 5 minutes
  Then she is not asked again
  And inviting a person asks once for itself
  But an invitation with projects or with a role that touches money, security or something final asks each time

Scenario: What always asks
  When she deletes data, changes a bank account, makes a token, replaces a secret or gives a role
  Then she is asked each time, as today

Scenario: An open computer right after the sign-in
  When somebody opens the page Security of the own settings, opens the data of a person, approves a report or gives the second look
  Then a confirmation is asked for, because the sign-in alone does not count there

Scenario: It can be seen later
  Then the audit log names what opened the period and every action done in it
```

Priority Must for 0.36. Size M. Edition: Community. The second part loosens a rule made on purpose, so it needs the yes of the owner. Review by security before it is merged.

Status: built on 31.12.2026 with the yes of the owner. Reviewed by security: three medium and eight low findings in two rounds, all repaired or written down in `docs/security/threat-models/sign-in.md` (S-15, PK-7).
