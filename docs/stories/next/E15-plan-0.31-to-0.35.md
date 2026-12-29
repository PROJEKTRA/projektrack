# E15: Plan of 0.31 to 0.35

Written on 29.12.2026 by order of the owner. Titles and cuts; the stories with their criteria are written when a release starts, as `E07-way-to-1.0.md` says. Nothing here is built before the owner starts it. Every story is of size M (up to two days for one developer) or smaller; what turns out larger is split.

## 0.31 Platform

The stories stand in [E14](E14-platform-0.31.md), S-1867 to S-1884.

| Part                               | State                                                                                                                         |
| ---------------------------------- | ----------------------------------------------------------------------------------------------------------------------------- |
| S-1867 to S-1875, S-1881 to S-1883 | Written on `next-0-31`. Open: change of the key on PostgreSQL and MariaDB, threat models of the sign-in and the bank, reviews |
| S-1876, S-1877                     | Written on `next-0-31-update`, not merged                                                                                     |
| S-1878 to S-1880                   | Written there, not proven: no update was seen from start to end                                                               |
| S-1884                             | Not started                                                                                                                   |

Added: BL-251, BL-253, BL-257 (amounts and the draft of a quote), then BL-238 (Docker and CI), which should be done before people from outside get an account in 0.32, and PHP 8.5 if the owner decides so.

Cut, in this order: BL-238, S-1884. S-1877 to S-1880 go out together or not at all.

## 0.32 Service desk

| Story  | Title                                                      | Requirement           |
| ------ | ---------------------------------------------------------- | --------------------- |
| S-1893 | A contact of a customer gets an account of the portal      | PRD-SD-01, PRD-ONB-06 |
| S-1894 | Kinds of requests with forms of their own                  | PRD-SD-01             |
| S-1895 | A customer sees and answers the own requests               | PRD-SD-01             |
| S-1896 | A request is a task with internal notes and public replies | PRD-SD-04             |
| S-1897 | Queues                                                     | PRD-SD-04, BL-091     |
| S-1898 | Prepared replies and macros                                | PRD-SD-04             |
| S-1899 | Hours of service, and targets by priority and contract     | PRD-SD-03             |
| S-1900 | The clock of a target: pause, warning, breach              | PRD-SD-03             |
| S-1901 | A mail becomes a request, a reply lands in it              | PRD-SD-02             |
| S-1902 | Replies go out by mail, without loops                      | PRD-SD-02             |
| S-1903 | Incident, service request, problem, change, major incident | PRD-SD-08             |
| S-1904 | A catalog of services for each customer                    | PRD-SD-08             |
| S-1905 | Time on a request goes into the report and the invoice     | PRD-SD-08             |

Before the code: a decision record whether a request is a task of the module Work (proposed, since workflows, rules, time and files are there) or a thing of its own, and a threat model of the portal and of incoming mail. `UserType::Portal` exists and holds no permission yet. The reader of mailboxes of `EinvoiceInbound` is offered through a contract, never used through its classes. Tests show that a portal account sees no request of another company, no internal note and no price.

Mailboxes by IMAP and webhook. Microsoft 365 goes to 0.36, where its calendar is, and needs an account outside. Cut: S-1904, then S-1898.

## 0.33 Service desk, automation

S-1885 to S-1892 of [E14](E14-platform-0.31.md), and:

| Story  | Title                                                                      | Requirement            |
| ------ | -------------------------------------------------------------------------- | ---------------------- |
| S-1906 | A question about satisfaction after a request is closed                    | PRD-SD-06              |
| S-1907 | Report on the targets by customer and contract                             | PRD-SD-06              |
| S-1908 | A request uses up the hours of the contract                                | PRD-SD-07              |
| S-1909 | Approvals in several steps and side by side, by portal or link             | PRD-SD-09              |
| S-1910 | Requests are given out: in turn, least busy, skill, person of the customer | PRD-SD-10              |
| S-1911 | Warning, escalation, reminder, closing with a notice                       | PRD-SD-10, BL-237      |
| S-1912 | Duplicates are joined, follow-up tasks made                                | PRD-SD-10              |
| S-1913 | AI sorts a request and drafts the reply; a person sends it                 | PRD-AI-10              |
| S-1914 | Deputies for requests and queues                                           | PRD-ABS-05             |
| S-1915 | Templates of rules and workflows for service                               | PRD-AUTO-05, PRD-WF-03 |
| S-1916 | Requests in the history of a customer                                      | PRD-CRM-05             |

With them BL-242, BL-244 and BL-246, and BL-049 (update of a status by link) beside S-1909. BL-241 (approvals and requests without a network) goes to 0.36. 19 stories, the largest of the five releases. Cut: S-1892, S-1916, S-1912. Moved out: PRD-US-04 (needs a payment provider), what is left of PRD-AI-11 (0.36; papers are read since 0.30), automatic replies from the knowledge base (0.36).

## 0.34 Controlling, resources

| Story  | Title                                                             | Requirement            |
| ------ | ----------------------------------------------------------------- | ---------------------- |
| S-1917 | Plan and actual of project, contract and work package             | PRD-CTL-01             |
| S-1918 | Earned value and cost at completion                               | PRD-CTL-02             |
| S-1919 | Utilization of people and teams                                   | PRD-CTL-03             |
| S-1920 | Revenue: invoiced, approved, open, forecast                       | PRD-CTL-04             |
| S-1921 | Rules for the health of a project                                 | PRD-CTL-05             |
| S-1922 | Shared dashboards                                                 | PRD-CTL-06             |
| S-1923 | Own reports, saved                                                | PRD-CTL-06             |
| S-1924 | Reports sent on a schedule, as spreadsheet and PDF                | PRD-CTL-06             |
| S-1925 | Capacity and plan by week, less absences                          | PRD-CTL-07, PRD-ABS-07 |
| S-1926 | People on work packages, load and too much of it                  | PRD-GANTT-05           |
| S-1927 | The plan moves by itself with calendars and absences              | PRD-GANTT-03           |
| S-1928 | Critical path and slack                                           | PRD-GANTT-04           |
| S-1929 | Baselines: plan, actual, forecast                                 | PRD-GANTT-04           |
| S-1930 | Several projects in one plan                                      | PRD-GANTT-07           |
| S-1931 | AI warns about budget and margin and answers questions on figures | PRD-AI-12              |

One place counts each figure (`Figures`, `Progress`, `Budgets` exist); reports read it and count nothing anew. Every figure has a test against invoices and approved time. What a person may not see (cost, margin, salary) stays out of shared dashboards and mailed files. Finance review for all but S-1922, S-1928 and S-1930. BL-209 and BL-216 with it. Cut: S-1923, S-1931.

## 0.35 Products

| Story  | Title                                              | Requirement            |
| ------ | -------------------------------------------------- | ---------------------- |
| S-1932 | Product, goals, initiatives above epics            | PRD-PM-01              |
| S-1933 | Releases with dates and notes                      | PRD-PM-01              |
| S-1934 | Roadmap by month and quarter                       | PRD-PM-02, PRD-VIEW-01 |
| S-1935 | Now, next, later, and lanes                        | PRD-PM-02              |
| S-1936 | Dependencies between teams                         | PRD-PM-02              |
| S-1937 | A link to the roadmap for reading                  | PRD-PM-02              |
| S-1938 | Ranked backlog with its state of refinement        | PRD-PM-03              |
| S-1939 | Estimates in points, sizes or hours                | PRD-PM-03              |
| S-1940 | RICE, WSJF, MoSCoW, value and effort               | PRD-PM-03              |
| S-1941 | Ideas from the team and the portal, votes, answers | PRD-PM-04              |
| S-1942 | A release against the capacity of the team         | PRD-PM-05              |
| S-1943 | Burnup and burndown of a release                   | PRD-PM-05              |

Needs the portal of 0.32 (S-1941) and the capacity of 0.34 (S-1942). Epics, sprints, ranks and estimates of tasks exist (`IssueTypes`, `Sprints`, `Rank`). Cut: S-1936, S-1940.

## Order

0.32 comes before 0.33 and 0.35. 0.34 needs nothing of 0.32 or 0.33 and can change places with them. After each release there is a stop until the owner goes on.
