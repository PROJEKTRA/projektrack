# Threat model: Installing a license on a customer instance

| Field | Value |
|---|---|
| Module key | core (`App\Licensing`) |
| Edition | Community core; decides which commercial modules may run (Business, Enterprise) |
| Version of this model | 1 |
| Last updated | 08.12.2026 |
| Authors | backend-engineer |
| Independent reviewer | security-engineer |
| Status | Draft |
| Related ADRs and stories | ADR-0003, docs/stories/0.9/E11-licensing.md (S-0974, S-0976), BL-048, C-11 in docs/decisions/assumptions.md, `license-sale.md` (the vendor side) |

Rules: synthetic examples only; every threat has an owner, a mitigation that links to a control in `docs/security/security-baseline.md`, and a test or review gate that verifies it. Open high risks block the milestone.

This model covers what is built: the instance id, the offline check of a signed license, installing it in Admin > License or with `projektrack:license:install`, reading it on every request, the clock watch and the domain warning. Online activation and check-in are not built (C-11); the threats that only they can close are listed as open.

---

## 1. Scope and assets

- What it does: every installation has a random instance id (`inst_` plus a ULID) in the table `instance_state` and, outside the web root, in `storage/app/private/instance-id`; the database value counts. PROJEKTRA signs a license for that id offline with Ed25519 (`license-sale.md`). The operator administrator pastes it into Admin > License, or runs `projektrack:license:install <file>`. The instance checks signature, key, content, instance id, clock and time window, and never goes back to an earlier issue (serial) of the same license. The license is checked again each time it is read, and every hour by the schedule.
- In scope: `App\Licensing\InstanceId`, `InstanceLicense`, `LicenseToken`, `LicenseKeys`, `License`, `LicenseAccess`, `LicenseWarning`, `EditionGate`; `Admin\LicenseController`; the commands `projektrack:license:install` and `projektrack:license:show`; the hourly `license-check`; tables `instance_state` and `instance_licenses`.
- Out of scope: signing and selling (`license-sale.md`), the release signature (`docs/admin/releases.md`), the operator's own access to server and database (trusted by design, see section 8).

| Asset | Classification | Why it matters |
|---|---|---|
| Public keys of PROJEKTRA in the release (`config/license-keys.php`) | internal | Decide which signatures count; a key added by an attacker would accept any license. |
| Installed license token (`instance_licenses.token`) | confidential | Customer name, seats, edition, domains, instance id (INV-15). Not a secret: bound to one instance id. |
| Instance id | internal | Binds a license to one installation. |
| Serial of each installed license | finance | A lower serial may carry more seats or a longer term. |
| `instance_state.latest_time` | internal | Latest time ever seen; detects a clock turned back. |
| Audit entries `license.installed`, `license.refused` | internal | Prove who installed or tried. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| Anonymous visitor | Untrusted | None. Admin > License needs sign-in. |
| Employee, administrator of another tenant | Medium | `GET/POST /admin/license` answers 404 (`LicenseAccess`: operator tenant only). |
| Operator administrator | High, `core.license.manage` | `GET /admin/license`, `POST /admin/license` (fresh password, `throttle:6,1`, at most 16384 characters). |
| Instance operator (shell, database) | High, trusted | `projektrack:license:install`, `projektrack:license:show`, direct database and file access, backups and restores, the system clock. |
| Customer who wants more than he paid for | Untrusted towards the licensor, but often the operator himself | Everything the operator can do. |

## 3. Data flow diagram

```mermaid
flowchart LR
  P[PROJEKTRA offline signing] -- signed text by mail or portal --> O[Operator]
  O -- paste, fresh password --> W[Admin > License]
  O -- file --> C[projektrack:license:install]
  W --> L[InstanceLicense::install]
  C --> L
  L -- keys of the release --> K[LicenseKeys]
  L --> DB[(instance_state, instance_licenses)]
  S[Hourly license-check] --> L
  R[Every request] -- current, status --> L
```

Trust boundaries:
1. Licensor to customer: only the signature crosses it; the text itself is readable and carried by any channel.
2. Browser to app: the operator administrator, behind a fresh password.
3. App to database and file system: the operator controls both and the clock. Offline, nothing on the instance can tell a legitimate operator change from a dishonest one; section 8 names what this leaves open.

## 4. Permissions and tenant scope

| Action | Permission | Field-level restrictions | Tenant scope enforced by | Negative test |
|---|---|---|---|---|
| See the license, seats in use, instance id | `core.license.manage` in the operator tenant | Other tenants never see customer or seats of the installation | `LicenseAccess` (operator tenant from `DOCTOR_OPERATOR_TENANT`) | `tests/Feature/Licensing/LicenseScreenTest.php` "is closed to users without the permission", "is closed to administrators of other tenants" |
| Install a license | same, plus fresh password | none | same | "asks for the password again and installs nothing before" |
| Install from the command line | shell access | none | not tenant data; the audit entry goes to the operator tenant | `LicenseTest.php` "installs from a file, records it, and shows it" |

## 5. STRIDE analysis

Rate likelihood (L) and impact (I) as 1 (low) to 3 (high); risk = L x I. Risk 6 or higher is high.

| ID | Category | Threat (attacker, entry point, asset) | L | I | Risk | Mitigation (baseline control) | Verification (test, CI job, review) | Owner | Status |
|---|---|---|---|---|---|---|---|---|---|
| S-01 | Spoofing | A customer writes his own license, or changes seats in a real one. | 2 | 3 | 6 | Ed25519 signature over the canonical payload; only keys shipped in the release, with validity window and revocation; every changed character refused. | `LicenseTest.php` "refuses a changed seat count", "refuses every single changed character", "refuses without keys, with another key and with a revoked key", "refuses a license issued outside the validity of its key"; `LicenseScreenTest.php` "refuses a license with a broken signature" | backend-engineer | Mitigated |
| S-02 | Spoofing | Cloned instance: the database (and the id file) is copied to a second server, which then has the same instance id and runs the same license twice. | 2 | 2 | 4 | Offline none: the instance id travels with every backup by design, so a restore keeps the license. Seats are counted per installation only. The domain warning (T-04) shows a clone on another address to its own administrator, not to PROJEKTRA. | Review only | product-owner, security-engineer | Open (needs online check-in, C-11) |
| T-01 | Tampering | The operator edits `instance_licenses` (serial, license id, token) to raise seats or keep an ended license. | 2 | 2 | 4 | The row may only say what the signed token says; a mismatch counts as no license (Invalid). | `LicenseTest.php` "counts a changed row as no license"; `LicenseScreenTest.php` "shows a changed license as invalid and another address as a warning" | backend-engineer | Mitigated |
| T-02 | Tampering | Serial rollback through the application: an earlier issue of the same license (more seats, longer term) is installed over a newer one. | 2 | 2 | 4 | Serial guard per license id inside a locked transaction; an equal serial with another token is refused. | `LicenseTest.php` "never goes back to an earlier issue, not even over another license"; `LicenseScreenTest.php` "refuses with a plain reason" (older issue) | backend-engineer | Mitigated |
| T-03 | Tampering | Serial rollback outside the application: the operator deletes the `instance_licenses` row, or restores a backup made before the newer issue, then installs the earlier issue. | 1 | 2 | 2 | Offline none: the serial is kept in the same database the operator controls. A restore is logged (`backup.restored`), the install is logged (`license.installed` with serial). | Review only | product-owner, security-engineer | Open (needs online check-in, C-11) |
| T-04 | Tampering | A license bound to domain A is used on domain B. | 2 | 1 | 2 | `coversDomain` shows a warning on Admin > License; the license keeps working (ADR-0003: no lockout for an address change, reverse proxies and new names are common). | `LicenseScreenTest.php` "shows a changed license as invalid and another address as a warning" | product-owner | Open (product decision: warning or refusal) |
| T-05 | Tampering | Clock turned back at install: an ended license (or one past its grace) is installed while the clock shows a time inside its term. | 2 | 2 | 4 | `instance_state.latest_time` keeps the latest time ever seen. Since BL-048 an install is refused with reason `clock` while the clock is more than 48 hours behind it, from the screen and from the command line. Clearing `latest_time` (documented for a clock that ran into the future) needs database access, the T-03 class. | `LicenseScreenTest.php` "refuses to install while the clock is far behind the latest time seen" | backend-engineer | Mitigated |
| T-06 | Tampering | Clock turned back after install: an installed license that has ended keeps showing as active or in grace. | 2 | 2 | 4 | The hourly `license-check` logs a critical entry and Admin > License shows the clock warning; the license itself is not changed (no lockout from a wrong clock). Resetting `latest_time` needs database access (T-01 class). | `LicenseTest.php` "warns about a clock far behind, without changing the license" | product-owner | Open (product decision: warning only, or read-only while the clock is behind) |
| R-01 | Repudiation | An administrator denies having installed or tried a license. | 1 | 2 | 2 | `license.installed` and `license.refused` (with reason) with the actor, in one transaction with the install; no license without its audit entry. The command line records `license.installed` in the operator tenant and warns when no operator tenant is set; a refusal on the command line is printed, not audited. | `LicenseScreenTest.php` "installs a license and shows what it includes", "installs nothing when the audit entry cannot be written" | backend-engineer | Mitigated (command line refusals not audited: accepted, shell access is trusted) |
| I-01 | Information disclosure | Another tenant reads customer name, seats or instance id of the installation. | 1 | 2 | 2 | `LicenseAccess`: operator tenant and `core.license.manage`, plain 404 otherwise; seats are counted across tenants only for the operator. | `LicenseScreenTest.php` "is closed to administrators of other tenants", "counts full and light users of every tenant for the operator tenant" | backend-engineer | Mitigated |
| D-01 | Denial of service | Very large or many license texts to the install endpoint. | 1 | 1 | 1 | At most 16384 characters, `throttle:6,1`, fresh password; the command line reads at most 64 KiB. | `LicenseScreenTest.php` "refuses no license, a list and an oversized text" | backend-engineer | Mitigated |
| D-02 | Denial of service | A damaged instance id or a revoked key turns a paid installation into Community. | 1 | 2 | 2 | Fails closed for commercial modules, but data stays readable (`EditionGate`: read, not change); the screen names the damaged id and refuses to install on it. | `LicenseScreenTest.php` "shows a damaged instance id and refuses to install on it"; `EditionGateTest.php` "lets a commercial module be read when its license is gone, not changed"; `LicenseTest.php` "loses the license when its key is revoked" | backend-engineer | Mitigated |
| E-01 | Elevation of privilege | A tenant administrator who is not the operator installs a license, or an employee without the permission does. | 1 | 2 | 2 | `permission:core.license.manage`, `LicenseAccess` (operator tenant), `RequirePassword`. | `LicenseScreenTest.php` "is closed to users without the permission", "is closed to administrators of other tenants", "asks for the password again and installs nothing before" | backend-engineer | Mitigated |
| E-02 | Elevation of privilege | More seats used than licensed by deactivating and reactivating users around a count. | 1 | 1 | 1 | Seats are counted live on every read (`LicenseWarning`), deactivated users not billed (ADR-0003, BL-033). | `tests/Feature/Authorization/DeactivationTest.php` (license count) | product-owner | Mitigated |

## 6. Invisible by default checklist

- [x] New routes, downloads and shared links carry no-index headers (crawl test covers them). No new route in BL-048.
- [x] No third-party requests, no external fonts, scripts or embeds. The check is offline; nothing calls PROJEKTRA.
- [x] No product name, version or framework exposed before login. Admin > License needs sign-in and answers 404 outside the operator tenant.
- [x] Tokens never logged, never in referrer, never in outbound URLs. Logs carry license id and serial only.

## 7. Finance and AI specifics (if applicable)

- Money: none on the customer instance; seats and term come only from the signed license.
- AI: not used.

## 8. Residual risks and decisions

| Risk | Why accepted | Accepted by | Review date |
|---|---|---|---|
| S-02 cloned instance and T-03 serial rollback outside the application | An offline license cannot tell a copy or an old backup from the original; the operator controls database, files and clock. Closing it needs online activation and check-in (C-11), which is not built for 0.9. | Open: product-owner and security-engineer decide whether 0.9 ships with this, and when C-11 lands | Before the 0.9 release |
| T-04 domain binding is a warning only | ADR-0003 avoids lockouts for address changes; whether a wrong domain should refuse the install is a product and contract question. | Open: product-owner | Before the 0.9 release |
| T-06 a clock behind keeps an installed license running | A wrong clock should not lock a customer out of his own data; the alternative is read-only while the clock is behind. | Open: product-owner | Before the 0.9 release |

## 9. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 08.12.2026 | Initial model (BL-048); install refused while the clock is far behind (T-05) | |
