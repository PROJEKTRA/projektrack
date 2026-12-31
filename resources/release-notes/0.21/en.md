# Release notes 0.21.0 „Đul“

Status: finished on 25.12.2026, published in release 0.29.0 of 28.12.2026.

0.21 is a step towards 1.0: the data of a person in one file, the name of a person who left removed, every page checked for accessibility, and an easier start. It is named after đul, the rose of the Bosnian sevdalinka songs.

## What is new in 0.21

| Area            | Content                                                                                                         |
| --------------- | --------------------------------------------------------------------------------------------------------------- |
| Data protection | **Users** > **Data**: everything you store about a person as a ZIP of readable files                            |
| Data protection | Remove the name of a person who left; hours and expenses still count, issued documents stay as they are         |
| Data protection | You set for how many years a name is kept after somebody left (10 years); removing it earlier asks for a reason |
| API             | A scope of its own for the data of people, for 30 days at most and only with a code                             |
| Accessibility   | Every page is checked for screen readers and contrast; links are readable in the dark view too                  |
| Speed           | Lists, boards, the timeline and reports of tasks stay fast, also with 50,000 tasks                              |
| Help            | Tours through tasks, workflows and rules (question mark at the top)                                             |
| Documentation   | Search without the internet, and a card of one page (A4) for each role                                          |
| Security        | An address for reports of security problems of your installation, if you set one (`SECURITY_CONTACT`)           |

## Before you update

- Make a backup first. Issued documents stay as they are.
- If you come from 0.16, also read the notes of 0.17 to 0.20 below: this update holds all of them.
- Removing a name cannot be undone. Ask your accountant first how long working time and expenses have to be kept with the name.
