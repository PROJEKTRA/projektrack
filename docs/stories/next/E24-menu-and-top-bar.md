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
