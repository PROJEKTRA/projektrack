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
| D-01 | Denial of service | A small spreadsheet takes a process for minutes or uses up the memory of the server. | 3 | 3 | 9 | 2 MB, unpacked 20 MB and 8 MB without pictures, 1,000 parts; the width of columns is taken out before reading; parts a list is not read from are taken out, a part in another encoding than UTF-8, with a DOCTYPE, with an error or with more than 100 attributes in one element is refused, and the elements of the others are counted before the library reads them (5,000 formats, 500 formats of numbers, 40,000 rows, 2,000 conditions and so on), because one of five characters can take 5 KB of memory; a file just below these limits took at most 27 MB and 1.6 s; reading stops at row 5,000, at 40,000 cells and when the cells have taken 64 MB, so one long text in every cell does no harm; the file on the disk also goes when PHP itself gives up. | `TableFileTest.php` "stops at a small file that would take minutes or the memory", "stops at a small file whose elements take the memory or the time outside of cells", "cannot be led around what it counts", "stops at a small file whose cells all repeat one long text" | Mitigated |
| D-02 | Denial of service | Lists of people send thousands of mails to strangers and ruin the name of the mail server. | 2 | 2 | 4 | 200 rows each, ten lists in an hour for a company by page and API together, places and mails of the plan. | `PeopleListTest.php` "takes ten lists in an hour, by the page and the API together" | Mitigated |
| I-01 | Information disclosure | A crafted spreadsheet reads files of the server or calls others. | 1 | 3 | 3 | Document types are refused, pictures from outside are not loaded, nothing is unpacked to a path, no formula is calculated. | `TableFileTest.php` "reads no file of the server by an entity" | Mitigated |
| I-02 | Information disclosure | A shared view tells more than its reader may see: names in a filter, a restricted field, a number on the dashboard (S-1808, S-1809). | 2 | 2 | 4 | The list is always read with the rights of who opens it. A filter the reader may not use is left out without a word, and there is no number then. The name and the other filters are readable for all who may open the list; the window for sharing says so. Who manages the settings can remove a shared view of somebody else; noted in the audit log. | `SavedViewsTest.php` "shares a view, not what it shows", "lets who manages the settings remove a shared view of somebody who left, and nobody else" | Mitigated |
| T-01 | Tampering | Another country, currency or VAT status makes amounts or taxes of the past wrong. | 2 | 3 | 6 | Fixed once amounts or documents exist; the VAT status counts from a day; a fresh password; audit log. | `CompanyBasicsTest.php`, `VatStatusTest.php` | Mitigated |
| T-02 | Tampering | Removing the samples deletes what the company entered. | 2 | 2 | 4 | See T-08 in `crm.md` and T-07 in `work.md`. | `SamplesTest.php` | Mitigated |
| R-01 | Repudiation | Nobody knows who changed a role, a person or the basics. | 1 | 2 | 2 | Each change is in the audit log, over the API with the person of the token. | `RolePageTest.php`, `UserAdminTest.php` | Mitigated |

## 4. Residual risks

| Risk | Reason | Owner | Review |
|---|---|---|---|
| ADM-1 (low). A second open tab keeps showing the bar of the preview, or none, until its next page. | The server decides on every request; only the picture is old. | product-owner | 31.03.2027 |
| ADM-2 (low). Somebody who may manage people sees by the check of a list whether an address is in the company. | They see all people anyway. | product-owner | 31.03.2027 |

## 5. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 25.12.2026 | Initial model, with the repairs of the security review of 25.12.2026 | Retest open |
| 2 | 26.12.2026 | Saved views and their tiles (S-1808, S-1809) | Findings of the security review of 26.12.2026 repaired |
