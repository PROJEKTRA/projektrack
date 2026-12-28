# Threat model: Installation on a page

| Field | Value |
|---|---|
| Module key | core (`App\Installation`) |
| Edition | Community |
| Version of this model | 1 |
| Last updated | 28.12.2026 |
| Authors | backend-engineer |
| Independent reviewer | Open |
| Status | Draft |
| Related ADRs and stories | NFR-AMP-04, S-1874, S-1875, `docs/admin/plain-hosting.md` |

Rules: synthetic examples only; every threat has an owner, a mitigation and a test or review gate that verifies it. Open high risks block the milestone.

Tests are in `tests/Feature/Install/InstallerServerTest.php` (S-1874), `tests/Feature/Install/InstallerCompanyTest.php` (S-1875) and `tests/Feature/Install/InstallCommandTest.php` (the command).

---

## 1. Scope and assets

- What it does: after the ZIP is unpacked and before anything is installed, `/install` leads through server, database and mail server, tables, keys for backups, the line for cron and the company with its first administrator. Then it closes for good.
- In scope: `app/Installation`, `app/Http/Middleware/OfferInstaller.php`, `app/Http/Controllers/InstallerController.php`, `resources/views/installer`, the entry `installer` in `routes/console.php`, what `projektrack:install` shares with the page.
- Out of scope: the panel, the file manager and FTP of the hosting; sign-in and the page that sets the password; updates.
- What is special: there is no key of the application, no database, no session and no account yet. The only proof of being the owner is to read a file of the web space.

| Asset | Classification | Why it matters |
|---|---|---|
| The installation itself | control | Who finishes the installer is its administrator. |
| Code in `storage/app/install-code.txt` | secret | Opens the installer for a day. |
| Passwords of database and mail server | secret | Typed on the page, kept in `.env` only. |
| Secret key for backups | secret | Opens every later backup. |
| Link for the password of the administrator | secret | Shown once, valid for an hour. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| Stranger who finds the address first | Untrusted | Every address of the site, before the code |
| Owner with the code | High | The steps at `/install` |
| Other accounts of a shared server | Untrusted | Files of the web space, as far as the server lets them |
| Database and mail server that were typed | Untrusted | Their answers |
| Operator with a shell | High | `projektrack:install`, at the same time as the page |

## 3. Threats

Rate likelihood (L) and impact (I) as 1 (low) to 3 (high); risk = L x I.

| ID | Category | Threat | L | I | Risk | Mitigation | Verification | Status |
|---|---|---|---|---|---|---|---|---|
| S-01 | Spoofing | A stranger is faster than the owner and takes the installation. | 3 | 3 | 9 | Nothing but the code page answers without the code. 100 random bits, compared in constant time, valid for a day. | "asks for a code at every address, on a page that names nothing", "does nothing for who has not the code, whatever is sent", "makes a new code after a day, and one at once when the file is deleted" | Mitigated |
| S-02 | Spoofing | Somebody guesses the code. | 2 | 3 | 6 | Five wrong codes, then 15 minutes for everybody; counted in a file under a lock, so new cookies or addresses do not help. | "waits after five wrong codes, also for the right one and for every browser" | Mitigated |
| S-03 | Spoofing | Another site sends a form in the browser of the owner. | 1 | 3 | 3 | Cookie with SameSite=Strict and HttpOnly; a value in the form that belongs to it. | "gives the browser a cookie that no script and no other site can use" | Mitigated |
| T-01 | Tampering | The installer is opened again on an installation in use, to connect it to another database or to make another administrator. | 2 | 3 | 6 | It opens only without `.env` and key, or where it began itself; the file `storage/app/installed` closes it for good, also when `.env` is lost. A company in the database closes it too. | "answers like any unknown address for ever, also when .env is gone", "opens for nobody when a company came into the database by the command", "opens nothing where the settings come without a file, or the file came by the command", "closes the pages of the installer for an installation of the command too, at its next run" | Mitigated; before that run see INS-4 |
| T-02 | Tampering | A value with a line break or a quote writes settings of its own into `.env`. | 2 | 3 | 6 | One line only; the finished file is read back and compared before it is kept; made as a new file, never over an old one. | "refuses what would write lines of its own or change where it connects to", "never writes over an existing file" | Mitigated |
| T-03 | Tampering | The page writes into a database that belongs to something else. | 2 | 3 | 6 | A database that is not empty is refused before `.env` is written. | "changes nothing when the database holds a company, and says that the old file has to be put back" | Mitigated |
| T-04 | Tampering | Page and command, or two tabs, make the tables at the same time. | 2 | 2 | 4 | One lock for both. | "refuses while the command runs, and the command while the page does", "holds the lock while a step runs" | Mitigated |
| R-01 | Repudiation | Nobody knows who installed. | 1 | 1 | 1 | The company and its administrator are in the audit log. There is no account before that. | Review | Accepted |
| I-01 | Information disclosure | The code is read in the browser. | 2 | 3 | 6 | It is outside `public`, and the root folder refuses its files where the web root is set wrong. Mode 0600. | "keeps the code where a browser cannot open it, for its owner only"; on Apache `tests/amp/install.sh` "the code is not served" | Mitigated; other web servers with a wrong web root: INS-5 |
| I-02 | Information disclosure | Passwords, keys or the link appear again on a page, in a log or in a cache. | 2 | 3 | 6 | Never filled in again, `no-store`, marked as sensitive for traces. The secret key is sent and not kept. The link is in one answer only. | "writes no password into the log", "writes neither the password of the database nor that of an account into its files", "gives the secret key for backups once as a file and keeps only the open one" | Mitigated |
| I-03 | Information disclosure | The trial of the servers is used to look around in the network of the hosting. | 2 | 2 | 4 | Only with the code. One sentence for every failure, never the answer of the server. | "tries both before anything is kept and says a wrong one without the answer of the server" | Mitigated |
| I-04 | Information disclosure | The page tells a scanner which program and version is here. | 3 | 1 | 3 | No name and no version, also not in style and script; headers and content rules like on every page. Once closed, the address is an unknown one. | "asks for a code at every address, on a page that names nothing", "has the headers of every other page, runs no script of its own in it and is not kept by the browser" | Mitigated; that an installer waits here is visible |
| I-05 | Information disclosure | Code and passwords travel readable. | 2 | 3 | 6 | Over http the page asks for nothing, not even for the code. Exception: addresses of the own computer. Connections to the mail server need TLS with a valid certificate. | "asks for nothing over http and says how to get a certificate" | Mitigated; INS-2 |
| D-01 | Denial of service | A stranger keeps the installer waiting with wrong codes. | 2 | 1 | 2 | The owner deletes the file with the code: the new one is valid at once. | "makes a new code after a day, and one at once when the file is deleted" | Mitigated; INS-1 |
| D-02 | Denial of service | The hosting ends a request in the middle of the tables. | 2 | 2 | 4 | About ten seconds for each request, always whole migrations, and the page goes on where it stopped. | "makes the tables in steps that end in time, each of which can be sent again", "says that a step failed, without the answer of the database, and goes on after it" | Mitigated; INS-3 |
| E-01 | Elevation of privilege | Something made before the key exists stays valid later. | 1 | 3 | 3 | Without `.env` each answer gets a random key of its own, which is not kept; `.env` gets another one. | "writes the values with a new key, for its owner only"; review | Mitigated |

## 4. Residual risks

No open risk is medium or high.

| Risk | Why it may be accepted | Accepted by | Review date |
|---|---|---|---|
| INS-1 (low). A stranger can bring the wait of 15 minutes again and again. | Only before the installation; deleting the file helps at once, and who has entered the code is not stopped. | Open: product-owner | 31.01.2027 |
| INS-2 (low). The header `X-Forwarded-Proto: https` is believed, as no proxy is in the settings yet. | A browser does not send it. A proxy that sends it without TLS towards the visitor is set up wrong. | Open: product-owner | 31.01.2027 |
| INS-3 (low). When the hosting kills a request inside one migration, a half-made table can stay on MySQL and MariaDB. | No data exists yet: empty the database and go on. | Open: product-owner | 31.01.2027 |
| INS-4 (low). An installation made by the command of an older release has no closing file until the command runs again. If `.env` is lost before that, the installer opens. | It still asks for the code, and refuses the old database because it holds a company. Every update runs the command. | Open: product-owner | 31.01.2027 |
| INS-5 (low). Where the web root points to the main folder and the server ignores `.htaccess`, the code can be read in the browser, and later `.env` too. | The guide says to point the web root to `public`; the system check cannot see it before the installation. | Open: product-owner | 31.01.2027 |
| INS-6 (low). On hosting where PHP and FTP are different accounts, the owner may be unable to open the code. | The file manager of the panel or the command works. A wider mode would show the code to other accounts. | Open: product-owner | 31.01.2027 |

## 5. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 28.12.2026 | Initial model from the code of S-1874 and S-1875 | Open |
