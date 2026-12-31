# E15: Plan of 0.31 to 0.35

> The releases after 0.35 and their dates are replaced by [E26](E26-plan-0.36-to-1.0.md) since 31.12.2026. What is written here stays as the record of the earlier plan.

Written on 29.12.2026 by order of the owner, and widened the same day: as many stories as possible up to 0.35. Every story is written out with its criteria. The owner accepted this schedule on 29.12.2026. Nothing here is built before the owner starts it.

| File                                  | Release                           | Stories       | Core     |
| ------------------------------------- | --------------------------------- | ------------- | -------- |
| [E14](E14-platform-0.31.md)           | 0.31 Platform, and rules for 0.33 | 26 (18 and 8) | 18 and 8 |
| [E20](E20-repairs-0.31.md)            | 0.31 Repairs                      | 26            | 6        |
| [E16](E16-service-desk-0.32.md)       | 0.32 Service desk                 | 43            | 30       |
| [E17](E17-service-automation-0.33.md) | 0.33 Service desk, automation     | 41            | 19       |
| [E18](E18-controlling-0.34.md)        | 0.34 Controlling, resources       | 45            | 22       |
| [E19](E19-products-0.35.md)           | 0.35 Products                     | 42            | 17       |
| Together                              |                                   | 223           | 120      |

The core is what a release needs to be useful and safe. The other 103 stories are ready and wait in groups. A story of a group may be pulled into a release that has room; a story of the core is not dropped without the owner.

## The core of each release

| Release | Core                                                                                                                                   | Number |
| ------- | -------------------------------------------------------------------------------------------------------------------------------------- | ------ |
| 0.31    | S-1867 to S-1884; S-1944, S-1946, S-1947, S-1949, S-1950, S-1951                                                                       | 24     |
| 0.32    | S-1893 to S-1897, S-1899 to S-1902, S-1905, S-1970 to S-1977, S-1979, S-1981, S-1982, S-1988, S-1990 to S-1994, S-1996, S-1998, S-1999 | 30     |
| 0.33    | S-1885 to S-1892; S-1906 to S-1911, S-1913 to S-1916, S-2000 to S-2006, S-2013, S-2015                                                 | 27     |
| 0.34    | S-1917 to S-1922, S-1924 to S-1926, S-2032 to S-2034, S-2036, S-2037, S-2041, S-2044 to S-2049                                       | 21     |
| 0.35    | S-1932 to S-1935, S-1937 to S-1939, S-1941 to S-1943, S-2061, S-2063, S-2065, S-2067, S-2071 to S-2073                                 | 17     |

## The groups that wait

They come after 0.35, as releases of their own, and 0.36 and 0.37 of [E07](E07-way-to-1.0.md) count on. The owner sets the order. 1.0 needs all of what is a Must or a Should.

| Group                     | Stories                                                                                                                            | Number |
| ------------------------- | ---------------------------------------------------------------------------------------------------------------------------------- | ------ |
| Plan and people over time | S-1927 to S-1930, S-2035, S-2051 to S-2057                                                                                         | 12     |
| Repairs and everyday work | S-1945, S-1948, S-1952 to S-1969, S-2018 to S-2029                                                                                 | 32     |
| Service desk, rest        | S-1898, S-1903, S-1904, S-1978, S-1980, S-1983 to S-1987, S-1989, S-1995, S-1997, S-1912, S-2007 to S-2012, S-2014, S-2016, S-2017 | 23     |
| Controlling, rest         | S-1923, S-1931, S-2030, S-2031, S-2039, S-2040, S-2042, S-2043, S-2050, S-2058, S-2059                                             | 11     |
| Products, rest            | S-1936, S-1940, S-2060, S-2062, S-2064, S-2066, S-2068 to S-2070, S-2074 to S-2089                                                 | 25     |

Six stories in the first group are a Must (S-1927 to S-1930, S-2055, S-2056): the plan that moves by itself, the critical path, baselines and several projects in one plan. They wait only because 0.34 cannot hold them.

S-1952 (PHP 8.5 in the image) joins the core of 0.31 when the owner has decided on it.

## Order

1. The main branch is merged into `next-0-31` first: it lacks the last repairs of 0.30.
2. 0.31 before 0.32. S-1947, S-1949, S-1950 and S-1951 (Word files, Docker stack) are done before anybody from outside gets an account. S-1877 to S-1880 go out together or not at all.
3. In 0.32 the decision record ADR-0012 (a request is a task) and the threat model of the portal come before the code, and S-1970 (an account of the portal reaches only the portal) before the first invitation.
4. 0.32 before 0.33. 0.34 needs neither and can change places with them.
5. 0.35 needs little of the others: S-2071 needs the portal of 0.32; S-1942 works with the hours of the team that are counted today and gets better with S-1925.
6. After each release there is a stop until the owner goes on.

## State of 0.31

S-1867 to S-1875 and S-1881 to S-1883 are written on `next-0-31`. S-1876 to S-1880 are written on `next-0-31-update` and not merged; S-1878 to S-1880 are not proven, no update was seen from start to end. S-1884 is not started. Open are the change of the key on PostgreSQL and MariaDB, the threat models of the sign-in and the bank, and all reviews.

## Left out

- PRD-US-04 (links to pay): needs a payment provider.
- Microsoft 365, the knowledge base, the rest of PRD-AI-11 and BL-241 (approvals and requests without a network): 0.36.
- BL-128, BL-206, BL-207, BL-217: wait for the accountant. S-2023 to S-2025 (leave that lapses) are written and wait for the accountant too.
- What each file left out stands at its end, with the reason.

## Documents to correct when the work starts

- PRD: PRD-SD-07 against ADR-0010 (hours of a contract); PRD-ONB-06 and PRD-CORE-04 name the portal as Community, PRD-SD-01 as Business.
- `docs/architecture/data-model.md`: section 16 (desk and project, table for public messages), `contacts.portal_user_id`, `release_items`.
- `docs/architecture/modules.md`: rights of the service desk and of products.
- Backlog: BL-105 is done (S-1810), of BL-053 only the money is left (S-2031), BL-229 holds a hash of the id, not the id.
