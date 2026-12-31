# E26: Plan from 0.36 to 1.0

Order of the owner, 31.12.2026: the old plan does not count any more, plan in small steps, and by **01.03.2027** at the latest everything has to be finished. This file replaces the releases after 0.35 in [E07](E07-way-to-1.0.md) and [E15](E15-plan-0.31-to-0.35.md), and the dates after 0.35 in `docs/product/PRD.md` and `docs/product/roadmap.md`.

## How it is planned

- Backwards from 01.03.2027: no new function after 14.02., then two weeks for the full test, repairs, the second test and the release.
- Each release has one theme, is of use at once and stands alone. One is finished about every five days. The owner decides which one goes live; the next live one carries what was skipped.
- 0.31 to 0.35 took four days for 115 stories. The plan counts with 8 to 12 a day, because reviews, repairs and trying things out take their time.
- What needs somebody outside is ordered in the first week of January. It is what can really hold up the day.

## Releases

| Release | Name     | Finished by | Theme                          | Content                                                                                                                                                                                                       | Of use because                                                     |
| ------- | -------- | ----------- | ------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------ |
| 0.36    | Mostar   | 06.01.      | Sell and work inside           | E24 (built), fewer questions for a code S-2150, projects without a client S-2118 to S-2124, opportunities S-2090 to S-2101                                                                                    | Every inquiry and every internal project has its place             |
| 0.37    | Počitelj | 11.01.      | Pages                          | S-2127 to S-2135                                                                                                                                                                                              | The internal documentation moves in                                |
| 0.38    | Blagaj   | 15.01.      | Projects move in               | S-2136 to S-2140, one day of trial with the real export on the computer of the owner                                                                                                                          | The company works in one program                                   |
| 0.39    | Konjic   | 21.01.      | Update and proof               | S-1967 to S-1969, BL-324, BL-325, BL-290 to BL-295, BL-297, S-2020, S-2021, S-1961, BL-258                                                                                                                    | Update by a button; nobody can alter the log; ready for the tester |
| 0.40    | Stolac   | 26.01.      | Money is right, daily work     | S-1945, S-1957, S-1958, S-1725, S-1960, S-2019, S-2043, BL-261 to BL-264, S-1948, S-1953 to S-1956, S-1959, S-1962 to S-1966, S-2018, S-2022, S-2026, S-2027, S-2029                                          | The same amount on every page and paper, fewer steps every day     |
| 0.41    | Visoko   | 31.01.      | Clients: sales and service     | S-2102 to S-2114, S-2028; S-1898, S-1903, S-1904, S-1912, S-1978, S-1980, S-1983 to S-1987, S-1989, S-1995, S-1997, S-2007 to S-2012, S-2014, S-2016, S-2017; BL-313, BL-320 to BL-323                        | Opportunities and the service desk are complete                    |
| 0.42    | Livno    | 06.02.      | Plan, figures, products        | S-1923, S-1927 to S-1931, S-2030, S-2031, S-2035, S-2039, S-2040, S-2042, S-2050 to S-2059; S-1936, S-1940, S-2060, S-2062, S-2064, S-2066, S-2068 to S-2070, S-2074 to S-2089                                | The plan moves by itself, the portfolio shows the money            |
| 0.43    | Trebinje | 11.02.      | Knowledge and exchange, rest   | Second cut of the pages (E25), pages in the desk, answers from pages; calendars, plan files as XML, reports from a spreadsheet, booking batch, a server for assistants; S-1952 (PHP 8.5) if the owner says so | Projektrack talks to the other programs of the company             |
| 0.44    | Bihać    | 14.02.      | Answers from outside, the rest | What accountant, lawyer and tester answered; S-1706, S-1734 to S-1736, S-1738, S-1839, S-1858, S-2023 to S-2025; the open entries of `docs/backlog.md` below                                                  | Nothing open that depends on us                                    |
| 1.0     | open     | **01.03.**  | The complete version           | 15.02. to 28.02.: full test, penetration retest, repairs, second test, QA report, signature                                                                                                                   | Finished                                                           |

The name of 1.0 is a decision of the owner. Names of towns that are kept for special releases are not used above.

The stories of 0.43 are written until 25.01.; all others exist. Backlog entries for 0.44: BL-028, BL-048, BL-126, BL-225, BL-238, BL-240, BL-251, BL-259, BL-260, BL-265 to BL-271, BL-281, BL-296, BL-310 to BL-312, BL-322, and the rests BL-052, BL-060, BL-063, BL-064, BL-078 to BL-084, BL-086, BL-104, BL-107, BL-113, BL-114, BL-200, BL-202 to BL-204, BL-210. Every other entry that is still marked open belongs here too, except those that wait for somebody outside (below). Each is checked against the code first; what is done already is closed.

## Beside the program

| What                                                                                         | When                                                                              |
| -------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------- |
| Moving our own projects and tickets in                                                       | After 0.38, first one small project, then all                                     |
| Guides for administrators and users in bs, en and de                                         | They exist and grow with every release; read as a whole from 15.02. to 20.02.     |
| A place for Projektrack on the website of the company: what it is, pictures, prices, contact | Text and design by 31.01., online by 14.02.; prices and terms come from the owner |

## Orders to people outside

| Who                                                  | What                                                                                                                               | Order by   | Answer by                                 |
| ---------------------------------------------------- | ---------------------------------------------------------------------------------------------------------------------------------- | ---------- | ----------------------------------------- |
| Accountant                                           | Questions 1 to 58 in `docs/decisions/open-tax-questions.md`, first the fiscal number on down payment, cancellation and credit note | **05.01.** | 22.01.                                    |
| Penetration tester                                   | The whole program with portal and update                                                                                           | **08.01.** | Test 01.02. to 12.02., again until 24.02. |
| Lawyer, data protection                              | Periods of keeping, terms, agreements, figures about people                                                                        | 08.01.     | 05.02.                                    |
| German tax adviser                                   | File for the accounting office, details of invoices                                                                                | 08.01.     | 22.01.                                    |
| Payment provider, with prices and terms of the owner | Account and a test purchase, for the sale of licenses                                                                              | 08.01.     | 05.02.                                    |
| Hosting                                              | Backup in a second place, address for the signed list of versions (needed for 0.39)                                                | 11.01.     | 18.01.                                    |
| Five test people with a tablet                       | Walk through the daily work                                                                                                        | 11.01.     | 25.01. to 05.02.                          |
| Native speakers fr, es, ar, fa                       | Read the texts                                                                                                                     | 11.01.     | 12.02., otherwise "preview" stays         |

Without an answer a part stays switched off, and the QA report says so. The days needed are our estimate; nobody was asked yet.

## Not possible by 01.03.2027

They depend on contracts, authorities or partners and not on our work: bank feed (S-1729), sign-in by the company directory (BL-231), the network for e-invoices, an adapter for fiscal devices in BiH, a data region in the United States, SOC 2, a market with extensions of others, programs for phones in the stores, payroll and general ledger (BL-072), full inventory (BL-073). The owner decides whether they become the first plan after 1.0.

## Rules that stay

- Story with criteria first, then tests, then code; money, tax and time are reviewed by finance and QA, rights and files by security.
- While building only the tests of the story; the full suite once per release in the CI; before each live release all five kinds of tests on the very commit.
- If a release is late, its Should stories move on, never tests or security. If two releases in a row are late by more than three days, the owner is told the same day what no longer fits.

## Risks

| Risk                                                       | What we do                                                                          |
| ---------------------------------------------------------- | ----------------------------------------------------------------------------------- |
| Answers from outside come late                             | Orders in the first week; every such part has a switch and does not stop the others |
| The trying out by the owner takes longer than building     | One live release a week, with a list of what to look at, at most one hour           |
| 0.42 is the largest theme and changes the plan of projects | It starts with the parts others need; the moving plan comes behind a switch         |
| Findings of the penetration test after 12.02.              | Two weeks without new functions                                                     |
