# Threat model: Administration of the company

| Field | Value |
|---|---|
| Module key | core (`App\Authorization`, `App\Users`, `App\Settings`, `App\Samples`, `App\Support\TableFile`) |
| Edition | Community |
| Version of this model | 1 |
| Last updated | 25.12.2026 |
| Authors | backend-engineer, from the findings of the security reviews of S-1785 to S-1801 |
| Independent reviewer | Open: the reviews were of the code, not of this text |
| Status | Draft |
| Related ADRs and stories | ADR-0002, ADR-0003, S-1785, S-1786, S-1787, S-1790, S-1793, S-1795, S-1796, S-1798, S-1801 |

## 1. Scope and assets

The rights of roles and people, the accounts themselves, the basics of the company (country, currency, VAT status) and the lists that come in as a file. Sign-in, second factor and sessions are in `../security-baseline.md`, section 2.

## 2. Actors and entry points

| Actor | Entry point |
|---|---|
| Administrator, or an own role with `core.roles.manage`, `core.users.manage` or `core.settings.manage` | Pages under `/admin/roles`, `/admin/users`, `/setup` |
| Token with `core:people` or `core:admin` (at most 30 days, never an app) | `/api/v1/roles`, `/api/v1/project-roles`, `/api/v1/users`, `/api/v1/company`, `/api/v1/samples` |
| Invited person | `/start` |
| Somebody with a crafted file | List of people, import of clients |

## 3. Threats

| ID | Category | Threat | L | I | Risk | Mitigation | Verification | Status |
|---|---|---|---|---|---|---|---|---|
| E-01 | Elevation of privilege | Somebody gives a role or a person rights they do not hold. | 2 | 3 | 6 | Only rights the actor holds can be given or taken; a person with more rights cannot be changed; checked inside the transaction. The administrator role may give any right. | `RolePageTest.php`, `UserAdminTest.php` | Mitigated |
| E-02 | Elevation of privilege | The preview of another person or role is used to act in their name, or shows more than the viewer may see. | 2 | 3 | 6 | Rights are those both have; every request that changes something is refused; the API carries no session and knows no preview; start and end are in the audit log. | `PreviewTest.php`, `PreviewSessionTest.php` | Mitigated |
| E-03 | Elevation of privilege | A stolen token takes over an account by changing its address and asking for a new password. | 2 | 3 | 6 | Over the API the address changes only while the invitation is unused; no answer holds a password, a link or a second factor. | `PeopleListTest.php` "changes the address by the API only while the invitation is unused" | Mitigated |
| E-04 | Elevation of privilege | The company loses its last administrator. | 1 | 3 | 3 | Refused on the page and by the API. | `UserAdminTest.php`, `RolePageTest.php` | Mitigated |
| S-01 | Spoofing | The first page of a new person is a way around the second factor or a password that has to be changed. | 1 | 3 | 3 | Both come first; the page changes only the own name, language and time zone. | `StartPageTest.php` "opens no way around the second factor" | Mitigated |
| S-02 | Spoofing | A password made of common words with small changes is guessed. | 2 | 3 | 6 | Refused when it is set, everywhere a password is set. The rule needs no outside call. | `SignInSecurityTest.php` | Mitigated |
| D-01 | Denial of service | A small spreadsheet takes a process for minutes or uses up the memory of the server. | 3 | 3 | 9 | 2 MB, unpacked 20 MB, 1,000 parts. Since 0.28 the program reads the first sheet itself (`App\Support\XlsxSheet`) instead of having a library build the whole workbook: only the parts with the names of the sheets, their places, the texts, the formats of numbers and the cells of the first sheet are opened, each once, from the front to the end, together at most 8 MB. A part whose first line says anything but the version and UTF-8, or one with a DOCTYPE, an error, more than 100 attributes in one element or more than 500 namespaces is refused (`App\Support\PlainXml`). Reading stops at row 5,000, at 40,000 cells, at 8 MB of text in the cells, at a text of more than 32,767 characters and when the formats of the cells together cost too much. The attacks of four review rounds, some of which took more than a minute before, end in seconds and below 96 MB. What a spreadsheet program does not read (remarks, elements of other programs) counts for nothing, and a cell with two values or two cells in one place are refused, so a number read is the number shown. The file on the disk also goes when PHP itself gives up. | `TableFileTest.php` "stops at a small file that would take minutes or the memory", "takes no more time or memory for a small file full of elements a list does not need", "cannot be led around what it counts", "stops at a small file whose cells all repeat one long text", "reads the number a spreadsheet program reads, whatever stands beside it" | Mitigated |
| D-02 | Denial of service | Lists of people send thousands of mails to strangers and ruin the name of the mail server. | 2 | 2 | 4 | 200 rows each, ten lists in an hour for a company by page and API together, places and mails of the plan. | `PeopleListTest.php` "takes ten lists in an hour, by the page and the API together" | Mitigated |
| D-03 | Denial of service | One token keeps the server busy with large questions to the list of figures (S-2044). | 2 | 2 | 4 | One question at a time for a person (otherwise 429), 10 a minute, at most 50,000 numbers (figures times months times projects), refused before any work with a sentence that names the limit; at most 10,000 rows, ten years, by month or person two; projects, packages and contracts are read once for all months. | "refuses a question that is too large before any work, and a second one while the first still runs", "reads many projects at once as each of them alone" | Open: review |
| I-01 | Information disclosure | A crafted spreadsheet reads files of the server or calls others. | 1 | 3 | 3 | Document types are refused, pictures from outside are not loaded, nothing is unpacked to a path, no formula is calculated. | `TableFileTest.php` "reads no file of the server by an entity" | Mitigated |
| I-02 | Information disclosure | A shared view tells more than its reader may see: names in a filter, a restricted field, a number on the dashboard (S-1808, S-1809). | 2 | 2 | 4 | The list is always read with the rights of who opens it. A filter the reader may not use is left out without a word, and there is no number then. The name and the other filters are readable for all who may open the list; the window for sharing says so. Who manages the settings can remove a shared view of somebody else; noted in the audit log. | `SavedViewsTest.php` "shares a view, not what it shows", "lets who manages the settings remove a shared view of somebody who left, and nobody else" | Mitigated |
| I-03 | Information disclosure | A department shows people, or that a department exists, to somebody who sees neither (S-1855). | 2 | 2 | 4 | A department gives no right; the one exception is the lead, who may see the utilization of the team where the company shows it (timesheets.md, I-06 and E-03). A list by department is the list the viewer has anyway, only shorter; offered are departments with somebody they see, any other answers as if it did not exist. Who sees a colleague there can find out the name of their department with it, so names of departments are not confidential. | `DepartmentTest.php`, `AbsenceTest.php` "offers only departments with somebody the viewer sees" | Mitigated |
| I-04 | Information disclosure | The list of figures answers somebody without the right, or tells of what is hidden. | 2 | 3 | 6 | Each figure names its rights and scopes; the right is asked in every project; a sum over projects says how many of the projects the person may open are not in it, and nothing of others. | `modules/Projects/tests/FigureListTest.php` | Open: review |
| T-01 | Tampering | Another country, currency or VAT status makes amounts or taxes of the past wrong. | 2 | 3 | 6 | Fixed once amounts or documents exist; the VAT status counts from a day; a fresh password; audit log. | `CompanyBasicsTest.php`, `VatStatusTest.php` | Mitigated |
| T-02 | Tampering | Removing the samples deletes what the company entered. | 2 | 2 | 4 | See T-08 in `crm.md` and T-07 in `work.md`. | `SamplesTest.php` | Mitigated |
| T-03 | Tampering | Links of the company on the sign-in page (help, legal notice, privacy, terms; S-1884) lead people to a foreign or harmful address. | 2 | 2 | 4 | Only who may change the brand sets them, with an audit entry. Allowed is https, for help also an e-mail address. The server fetches nothing from there; the page opens them without telling where it came from (`noopener noreferrer`). | `OwnLinksTest.php` | Mitigated |
| I-05 | Information disclosure | The sign-in page tells strangers more than it has to: the address of the help, or which license the company has (S-1884). | 2 | 1 | 2 | Before sign-in only legal notice, privacy and terms are there. Whether the line of the maker is shown goes to the page About alone, and whether it may be switched off is decided by the license on the server, for page and API. | `OwnLinksTest.php` "switches the line of the maker off with the right license" | Mitigated |
| R-01 | Repudiation | Nobody knows who changed a role, a person or the basics. | 1 | 2 | 2 | Each change is in the audit log, over the API with the person of the token. | `RolePageTest.php`, `UserAdminTest.php` | Mitigated |

## 4. Residual risks

| Risk | Reason | Owner | Review |
|---|---|---|---|
| ADM-1 (low). A second open tab keeps showing the bar of the preview, or none, until its next page. | The server decides on every request; only the picture is old. | product-owner | 31.03.2027 |
| ADM-2 (low). Somebody who may manage people sees by the check of a list whether an address is in the company. | They see all people anyway. | product-owner | 31.03.2027 |
| ADM-3 (low). An unknown figure, or one of a module that is off, answers 422, one without the right 403. A token can learn so which modules are on. | No value is told, and the list of modules is no secret inside a company. | product-owner | 31.03.2027 |

## 5. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 25.12.2026 | Initial model, with the repairs of the security review of 25.12.2026 | Retest open |
| 2 | 26.12.2026 | Saved views and their tiles (S-1808, S-1809) | Findings of the security review of 26.12.2026 repaired |
| 3 | 26.12.2026 | Spreadsheets are read by the program itself (D-01) | Findings of four rounds of the security review of 26.12.2026 repaired, retest closed |
| 4 | 26.12.2026 | Departments (I-03) | security-engineer (review of 26.12.2026, no finding) |
| 5 | 30.12.2026 | List of figures (D-03, I-04), the lead of a department sees the utilization of the team (I-03) | security-engineer (pending) |
| 6 | 30.12.2026 | Links of the company and the line of the maker (S-1884) | Open |
