# Threat model: Updating a customer instance from the page

| Field | Value |
|---|---|
| Module key | core (`App\Update`) |
| Edition | Community |
| Version of this model | 3 |
| Last updated | 30.12.2026 |
| Authors | devops-engineer |
| Independent reviewer | security-engineer, review of 30.12.2026 (0 critical, 0 high, 6 medium, 13 low); retest open |
| Status | Draft |
| Related ADRs and stories | docs/stories/next/E14-platform-0.31.md (S-1876 to S-1880), `docs/admin/releases.md`, `docs/admin/plain-hosting.md`, `license-install.md` |

Rules: synthetic examples only; every threat has an owner, a mitigation and a test or review gate that verifies it. Open high risks block the milestone.

This model covers what is built: the signed list of versions and security notices, the check of a release, the snapshot of the database, the exchange of the files by the scheduler, going back by itself and by hand, and the key for backups made on the page. The update of the Docker stack is not part of it.

---

## 1. Scope and assets

- What it does: a release in `storage/releases` is checked against the keys that shipped with the version that runs. On request of an administrator of the operator the scheduler exchanges the program and changes the database. A small script outside both versions (`storage/update/run.php`) does the steps and takes them back.
- In scope: `App\Update\*`, `App\Backup\BackupKeys`, `Admin\UpdateController`, the commands `projektrack:update:*`, the first lines of `artisan`, `storage/releases`, `storage/update`, `storage/snapshots`, `storage/framework/maintenance.php`, `deploy/release/version-list.*`.
- Out of scope: how the maker keeps the signing key (`docs/admin/releases.md`), the host's own access to files and database.

| Asset | Classification | Why it matters |
|---|---|---|
| Public release keys (`resources/release/public-keys.txt`) | internal | Decide what may run as the program. |
| The files of the program | internal | Whoever writes them runs code with all data. |
| Snapshot and its key (`storage/snapshots`) | secret | Everything of all companies, with the key beside it, for a day at most. |
| Code of the update (`storage/update/state.json`) | secret | Passes the page for maintenance while the update runs. |
| Secret half of the key for backups | secret | Opens every backup. Never stored here. |
| Audit entries `update.*`, `backup.key_created` | internal | Prove who did what. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| Anonymous visitor | Untrusted | The page for maintenance, with or without a guessed code. |
| Administrator of another company | Medium | All of `/admin/updates` answers 404. |
| Administrator of the operator | High | `GET /admin/updates`, `/progress`; `POST check`, `withdraw`; `POST look`, `start`, `confirm` and `key` with a fresh password for this step alone. No route of the API. |
| Whoever serves the list or a ZIP | Untrusted | The answers to the two kinds of requests, where looking is switched on. |
| Another user of the same server | Untrusted | Files that are readable for all. |
| The host, an operator with a shell | High, trusted | Files, database, `projektrack:update:back`, `php storage/update/run.php`. |

## 3. Data flow diagram

```mermaid
flowchart LR
  M[Maker, signs offline] -- list, ZIP, SHA256SUMS.sig --> R[storage/releases]
  A[Administrator of the operator] -- fresh password --> P[Admin > Updates]
  P -- request, run.php --> U[storage/update]
  C[Scheduler] --> S[run.php]
  U --> S
  R -- checked copy --> N[storage/update/new]
  S -- own process --> O[Old version: backup, snapshot, put back]
  S -- exchange --> F[Files of the program]
  S -- own process --> V[New version: change the database]
  O <--> D[(Database)]
  V --> D
  O --> K[storage/snapshots]
  S -- code over the web --> W[Web server]
```

Trust boundaries: from the outside into `storage/releases` (nothing there is trusted before the signature); from the web into the scheduler (only the request, never a path or a command); from the version that runs into the new one (only after the check of a private copy).

## 4. Threats and mitigations

| Id | Threat | Risk without | Mitigation | Verified by | Status |
|---|---|---|---|---|---|
| UP-01 | A changed or foreign ZIP is taken into use. | High | Ed25519 signature over the hash of the ZIP; name and `VERSION` inside must match; nothing is opened before. | `ReleaseCheckTest`: "refuses a release that was changed" | Closed |
| UP-02 | The ZIP is exchanged between check and use. | High | The update copies the three files into a folder with rights 0700, checks the copy and unpacks from it. | "checks once more from a copy nobody else can change"; rights in `tests/amp/update.sh` | Closed |
| UP-03 | A path in the ZIP leads outside, or a link does. | High | All names are checked before the first file is written; links are refused; files are only created, never overwritten. | "lets no path in the ZIP lead outside" | Closed |
| UP-04 | An old release with a known hole is offered as new, or an old list hides a notice. | Medium | Only higher versions; the list carries its time and is refused when older than the one seen. Its age counts from the day the maker made it, not from the last answer: with a list older than 14 days nothing is said to be well, also when the same old one is served again and again. While looking is on, the system check warns of a list that is old, not genuine or never came. So the maker signs a fresh one at least every week. Not covered: a signed release that is newer than mine but itself named in a notice is not marked (BL-290). | `VersionListTest`: "does not say that all is well while the same old list is served again and again", "says since when it knows nothing new after 14 days"; `ReleaseCheckTest`: "refuses the same version and an older one" | Closed; BL-290 open |
| UP-05 | The request for the list tells who runs which version. | Medium | Off by default, and a fresh password to switch it on; the request for the list holds no name, number or version; https only, no redirects. The address of the server is seen, and the page says so. When the ZIP is fetched, its address names the version that is wanted, so the server of the files can tell that this one is older. | "asks nobody until an administrator switches it on" | Closed for the list; accepted for the ZIP |
| UP-06 | Another company, or a stolen session of the operator, starts an update, deletes the way back or switches looking on. | High | Operator only, others get 404; a fresh password for each of these steps alone: the one given for the key of the backups starts no update; at most 5 tries a minute; audit entry. | `PageTest`: "starts within a minute after a fresh password", "answers 404 to every other company", "deletes snapshot, key and the version before when the update is confirmed"; `ConfirmationGraceTest`: "does not start an update with the password given for the key of the backups" | Closed |
| UP-07 | The snapshot is read by somebody else. | High | Rights 0600 in a folder 0700, encrypted; deleted on confirmation, after going back, and after 24 hours by the scheduler or when the page of the updates is opened; critical finding of the system check when older. The plain text that a step ended in the middle leaves in `storage/framework` (0700) is deleted when the update has gone back. Key and file lie in one folder for that day. On the server that adds little: whoever reads all files of this user reads the database password in `.env` as well. It does add something for a copy off the server: a backup of the files by the host takes both and keeps them for longer than a day. The guide asks to leave the folder out. When cron stops after the update and nobody opens the page, nothing deletes or warns. | `SnapshotTest`, `PageTest`: "goes back for 24 hours at most", "leaves no plain data of a step that was ended in the middle", "never deletes a snapshot that is still needed, and warns" | Open: the owner accepts or not |
| UP-08 | The page for maintenance is passed with a guessed code. | Medium | 256 random bits for one update, compared in constant time, only its hash in the file the web server reads; it opens no more than the sign-in page to everybody. | `RunTest`: "opens nothing for a wrong code" | Closed |
| UP-09 | An update stops half way and data is changed by two versions. | High | State written and flushed before each step; the scheduler goes back without code of the new version; pages closed and jobs stopped until the old version answers; whoever still works in the database is waited for, then ended (MySQL and MariaDB). | `RunTest`: every step failed and ended; `tests/amp/update.sh`: killed in every step, on its way back and at its end, on MariaDB, MySQL and SQLite | Proven in the CI on b1313a60; it has to pass again on the commit of the release |
| UP-10 | After going back, numbers, issued documents, approved time or the audit chain differ. | High | Every table is compared by count and hash with the snapshot, and these four are compared and named; the anchors of the audit log outside the database come back as they were. | `SnapshotTest`, `tests/update/snapshot.sh` | Closed |
| UP-11 | Going back by hand brings back access that was taken away since. | Medium | Before the tables are dropped the program reads who was closed or deleted and who changed the password since; it keeps that encrypted beside the snapshot until it is done. These accounts stay closed; the changed password stays and a new one has to be set. Tokens, shared links, grants, passkeys, invitations and "stay signed in" end for everybody, waiting jobs are dropped. The command says how many, and names the tables it could not read. What stays: rights, roles and authenticator apps changed since are as before, and personal data deleted since is back; command and guide say so. | `SnapshotTest`: "opens nothing again that was closed since", "sends nothing twice when people have worked since" | Repaired; what stays is open: the owner accepts or not |
| UP-12 | Errors with data reach the mail, the state, the page or a log that stays. | Medium | The mail holds two versions and the step; the state holds no message; messages go only into `storage/logs/update.log` (0600). The message of a failed query holds no bound value, on any connection. The database itself can still quote one value in its own words, so the log is deleted when an update is confirmed, when the next one begins, and a day after its last line. | "writes a mail with the step that failed", "names no value of a row when the data cannot be put back", "deletes snapshot, key and the version before when the update is confirmed" | Closed |
| UP-13 | The key for backups is replaced, so older backups cannot be read, or its secret half stays on the server. | High | Made only where none is set; the secret is shown once and is not in `.env`, log or audit entry. | "makes the key for backups once" | Closed |
| UP-14 | Two updates, the installer and the nightly backup work at once. | Medium | Locks held for the whole time, also by a child whose parent was ended. | "runs one update at a time", "lets jobs that run end first", "shows everybody the page for maintenance" | Closed; the inherited lock only on Linux |
| UP-15 | The signing key of the maker is stolen. | High | Not closed here: rotation of keys in `docs/admin/releases.md`. | Review | Accepted, see `docs/admin/releases.md` |
| UP-16 | The server of the files sends without end and fills the disk or the memory. | Low | A transfer ends as soon as more comes than there may be: 500 MB for the ZIP, 2 MB for the list, the checksums and each signature; nothing is unpacked on the way; nothing of it stays. | `ReleaseCheckTest`: "stops a file larger than a release can be while it comes in, and leaves nothing behind"; `VersionListTest`: "stops an answer that is larger than a list can be, while it comes in" | Closed |
| UP-17 | The host took away a function of PHP: the update ends with a fatal error in each run of the scheduler, and with it all jobs, mails and backups. | High | What can be missed is asked before it is called; the check names every other function that is missing; a request that nobody works on can be withdrawn on the page. | `RunTest`: "also runs where the host took functions away"; `ReleaseCheckTest`: "names a function that the host took away"; `PageTest`: "withdraws a request that nobody works on" | Closed |
| UP-18 | A bad download (another file, an address that leads elsewhere) stays, counts as the newest version and keeps later ones away, security updates included. | High | Only an answer 200; the three files are fetched into a folder of their own and move only when they are genuine; a file that is not genuine never counts as there. | `ReleaseCheckTest`: "keeps no download that is not genuine, and fetches it again the next time" | Closed |
| UP-19 | The notes of a ZIP that is not genuine stand on the page as words of the maker, or a damaged one breaks the page. | Medium | Notes and version are read once, after the signature was right, and kept with the result, with a limit of size; the page opens no ZIP. | `ReleaseCheckTest`: "shows nothing out of a file that is not genuine, and the page stays well with one that is cut off" | Closed |
| UP-20 | Confirming, the deletion after a day and going back meet, and the snapshot is gone while it is needed. | High | One lock for asking, withdrawing, going back, deleting and the update itself; each looks at the state only when it has the lock. | `PageTest`: "asks for nothing and deletes nothing while an update works" | Closed |
| UP-21 | One person of the operator undoes a day of work of all companies, and nobody learns what is gone or which numbers are given twice. | Medium | An audit entry in each company without an actor and with "console" as source: the numbers of documents given since, how many entries of the audit log were cut off, the number and hash of the last one. Its administrators get a message with the numbers. Each company learns of its own only. | `PageTest`: "tells each company what was undone, with the numbers, and names nobody"; `SnapshotTest`: "opens nothing again that was closed since, and knows what was given since" | Closed; the reuse of numbers is a question to the tax adviser |
| UP-22 | Another program of the server holds the lock of the scheduler, and no job runs. | Low | The lock is readable for its owner only; a skipped turn that is no update is written to `storage/logs/schedule.log`, once an hour. | `RunTest`: "says once an hour when somebody else takes the turn of the scheduler" | Closed; the rights only on Linux |
| UP-23 | SQLite: a request that began before the pages were closed still writes, as nobody is waited for or ended there. The same for workers or cron lines of their own beside the scheduler on MySQL, which can come back during the change of the database. | Low | None in the program. The guide knows one cron line and no workers; the snapshot is read in one transaction. | None | Open, see BL-296 |

## 5. Privacy

No data leaves the installation. The snapshot holds all personal data for up to 24 hours on the same server as the database, for the purpose of taking back the update. The audit entries name the administrator who started it. While an update is taken back by hand, the hashes of passwords changed since lie encrypted beside the snapshot; the file goes with it.

## 6. Abuse cases

- Somebody writes `storage/update/due` and a script beside it: on a plain host that needs the rights of the user that runs the program, who can change the program itself. In the Docker stack the program is read-only and `storage` is not, so there the scheduler runs nothing from `storage`.
- A shared server where the web server and the scheduler run as different users: refused by the check, as the files would have to be open for both.
- A database that is shared with another program: going back would make its tables anew too. The guide says that the database has to belong to this program alone; the program cannot tell its tables from others.

## 7. Failure and recovery

Three failures of going back leave the pages closed and the snapshot in place; `storage/update/state.json` says what to do. The backup made before the update is the last way (`docs/admin/plain-hosting.md`, Backup).

## 8. Assumptions and open points

- The host does not end processes within the few minutes of the update; when it does, the next run goes back.
- Open: the retest of the repairs; `tests/amp/update.sh` on the commit of the release; the words of the owner on UP-07 and UP-11.
