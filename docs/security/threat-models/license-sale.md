# Threat model: License sale

| Field | Value |
|---|---|
| Module key | `licensing` |
| Edition | Vendor: a module edition that loads only on the PROJEKTRA instance (`VENDOR_INSTANCE=true`, operator tenant) and never runs on a customer instance. |
| Version of this model | 3 |
| Last updated | 11.12.2026 |
| Authors | backend-engineer |
| Independent reviewer | security-engineer |
| Status | Draft |
| Related ADRs and stories | ADR-0003, ADR-0004, docs/stories/0.9/E11-licensing.md (S-0973, S-0974, S-0975), BL-037, BL-048, C-11 in docs/decisions/assumptions.md |

Rules: synthetic examples only; every threat has an owner, a mitigation that links to a control in `docs/security/security-baseline.md`, and a test or review gate that verifies it. Open high risks block the milestone.

This model covers what is built: plans, orders, the invoice draft of an order, payment, the payload to sign, offline signing with `ee/licensing/issue.php` and entering the signed license again. The activation code, online activation, check-in and the license portal are not built (C-11) and are listed in section 8. Version 3 adds more users, the next term, licenses bought online through a merchant of record and optional signing on the instance (PRD-LIC-08, 09). Installing a license on a customer instance has its own model (BL-048).

---

## 1. Scope and assets

- What the module does: a licensing manager on the PROJEKTRA instance adds plans and confirms an order for a CRM company. Confirming drafts the invoice at the agreed prices and creates an order in state `pending_payment` with a 14 day grace. The manager downloads the payload, signs it on a trusted machine of the licensor and enters the signed license; the order accepts only a license whose signed content, apart from `kid` and `issued_at`, is exactly the payload of its serial. A payment of the agreed invoice raises the serial and the order is signed again as `active`. Anything else (changed invoice, money given back) puts the order in `review` for a person.
- In scope: `ee/modules/Licensing` (routes, `OrderController`, `Orders`, `OverdueOrders`, `OrderNotice`, tables `license_plans`, `license_orders`, `license_order_events`), `ee/licensing/issue.php`, `App\Licensing\LicenseToken` and `LicenseKeys` as far as the order uses them.
- Out of scope: issuing, paying, crediting and cancelling invoices (Invoices module and its own reviews), installing a license on a customer instance (`App\Licensing`, S-0974, S-0976, BL-048), tax cases (ADR-0004).

| Asset | Classification | Why it matters |
|---|---|---|
| Ed25519 private signing key and its passphrase | secret | Whoever has it can issue any license for any instance. |
| Signed license (`license_orders.token`, payload download) | confidential | Readable by design and no secret (bound to one instance id), but holds the customer name, instance id and domain (INV-15). |
| `issued.log` next to the key file | internal | One line per signed license (license id, serial, kid, `issued_at`, SHA-256 of the license); matches signatures with orders. |
| Agreed prices, seats, term and `net_minor` of an order | finance | Decide what is invoiced and what is signed. |
| State and serial of an order | finance | Decide whether `active` or `pending_payment` is signed; a lower serial must never win. |
| History `license_order_events` and audit entries `licensing.*` | internal | Prove who confirmed, signed, entered, was refused and cancelled. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| Anonymous visitor | Untrusted | Only while a provider and a plan with a product ID are set up: `GET` and `POST /licensing/buy`, `GET /licensing/buy/{secret}` (throttled). Otherwise 404. On any instance without `VENDOR_INSTANCE` the module is not loaded and its routes answer 404. |
| Employee without licensing rights | Medium | None (403). |
| Licensing viewer (`licensing.view`) | Medium | `GET /licensing`, `GET /licensing/orders/{order}` (without the license text) |
| Licensing manager (`licensing.subscriptions.manage`, `licensing.plans.manage`) | High, tenant scope, 2FA enforced, password confirmed again | `POST /licensing/plans`, `POST /licensing/plans/{plan}/retire`, `POST /licensing/orders`, `GET /licensing/orders/{order}/payload`, `POST /licensing/orders/{order}/license`, `/cancel`, `/invoice` |
| Merchant of record | Trusted for what it signs | `POST /licensing/payments`, signed (Standard Webhooks); one outbound call to open its payment page |
| Invoices module | Trusted, same process | Event `InvoicePaid`, contract `InvoiceDrafts` |
| Scheduler | Trusted | `projektrack:licensing:check` daily at 06:00 |
| Person at the signing machine | High, outside the application | `php ee/licensing/issue.php keygen` and `issue` with `LICENSE_KEY_PASSPHRASE` |

## 3. Data flow diagram

```mermaid
flowchart LR
  B[Browser of the manager] -- HTTPS, session, 2FA, password confirmed --> W[PROJEKTRA instance: Licensing]
  W --> DB[(license_orders, events, audit log)]
  W -- InvoiceDrafts --> I[Invoices module]
  I -- InvoicePaid --> W
  S[[Scheduler: licensing:check]] --> W
  B -- payload.json download --> M[Trusted signing machine: issue.php + encrypted key file + issued.log]
  M -- signed license PTKL1 --> B
  B -- POST license --> W
  B -. license file, by hand .-> C[Customer instance]
```

Trust boundaries:
1. Browser to instance: every route behind `auth`, `verified`, `module:licensing`, `permission:*` and `RequirePassword` (`ee/modules/Licensing/Http/routes.php`).
2. Instance to signing machine: unless signing on the instance is switched on (S-05), the private key never reaches the instance, its database or the repository (`LicensingServiceProvider`, `ee/licensing/issue.php`). Only the payload leaves, only the signed license comes back, and it is verified against the shipped public keys. The signing machine itself is outside every control of the instance (R-02, I-03).
3. Licensing to Invoices: only through the contracts `InvoiceDrafts` and the event `InvoicePaid` (module boundary, no access to invoice tables).
4. Tenant to tenant: all three tables carry `tenant_id` with `BelongsToTenant` and composite foreign keys `(tenant_id, id)`.
5. Licensor to customer: a directly sold license travels by hand (C-11); one bought online is mailed to the buyer and can be downloaded at the secret address of the purchase. No online activation.
6. Merchant of record to instance: only messages with a valid signature that are at most five minutes old count; the return of the buyer's browser changes nothing (`Polar::read`).

## 4. Permissions and tenant scope

Tenant isolation rests on three things: the tenant global scope of `BelongsToTenant` on every query, `findOrFail` under that scope (an order of another tenant answers 404, never 403), and a module that runs only for the operator tenant of the PROJEKTRA instance (`App\Licensing\EditionGate`).

| Action | Permission | Field-level restrictions | Tenant scope enforced by | Negative test |
|---|---|---|---|---|
| See orders and plans | `licensing.view` | The license text only for `licensing.subscriptions.manage` (`OrderController::show`) | Global scope | `ee/modules/Licensing/tests/OrderTest.php` "lets a viewer see orders but change nothing and never see the license" |
| Add or retire a plan | `licensing.plans.manage` | | Global scope, unique `(tenant_id, key)` | same test (dataset) |
| Confirm, cancel, invoice again, download payload, enter license | `licensing.subscriptions.manage` | | Global scope, `findOrFail` under the scope, row locks | same test (dataset) |
| Read or change another tenant's orders, or pay them | none | | Global scope, `findOrFail` 404, `Orders::paid` finds only orders of the current tenant | "finds no order of another tenant, neither by its page nor by its invoice", "shows no news and no plans of another company" |
| Run the module outside the PROJEKTRA instance | none | | `ModuleRegistry` skips edition `vendor`, `TenantModules::enable` refuses | "keeps news out of the public strings and vendor modules off other instances" |

## 5. STRIDE analysis

Rate likelihood (L) and impact (I) as 1 (low) to 3 (high); risk = L x I. Risk 6 or higher is high. "Baseline" means `docs/security/security-baseline.md`.

| ID | Category | Threat (attacker, entry point, asset) | L | I | Risk | Mitigation (baseline control) | Verification (test, CI job, review) | Owner | Status |
|---|---|---|---|---|---|---|---|---|---|
| S-01 | Spoofing | A stolen session of a manager confirms orders or enters licenses. | 1 | 3 | 3 | 2FA enforced for `licensing.*` permissions (`App\Authorization\TwoFactorRequirement`), `RequirePassword` on every licensing route, session controls (baseline section 2, section 1.1 rows "Multi-factor", "Re-authentication", "Session"). | `tests/Feature/Auth/EnforcedTwoFactorTest.php` "requires two-factor as soon as a role grants a sensitive permission"; route middleware in `routes.php` | backend-engineer | Mitigated |
| S-02 | Spoofing | Someone fakes a payment so that `active` is signed. | 1 | 3 | 3 | `InvoicePaid` is an in-process event, not a webhook; `Orders::paid` and `Orders::check` sign `active` only when the agreed invoice is settled in full with the agreed `net_minor` and currency (`Orders::matches`) (baseline section 1.1 row "Finance integrity"). | Tests "asks a person when the invoice is not the agreed one", "notices a payment nobody told about" | backend-engineer | Mitigated |
| S-03 | Spoofing | Signing key stolen: forged licenses for any instance. | 1 | 3 | 3 | Response: mark the `kid` `revoked` in `config/license-keys.php`, never only `retired` (a retired key still verifies a token whose `issued_at` is backdated into its validity, `app/Licensing/LicenseKeys.php` lines 33 to 46), ship an emergency release, reissue every license under a new `kid`. Until check-in exists, offline customers are protected only after they install that release (section 8) (baseline section 1.1 rows "Tokens", "Cryptography"; section 13). | `tests/Feature/Licensing/LicenseTest.php` "refuses without keys, with another key and with a revoked key", "loses the license when its key is revoked"; the response itself: review gate | security-engineer | Open |
| S-04 | Spoofing | Somebody sends a false message of the merchant of record to get a license, or repeats a real one. | 2 | 3 | 6 | HMAC compared in constant time, age at most five minutes, every message id taken once (`license_provider_events`), amount and currency compared with the agreed ones, otherwise `review`. | Tests "takes only what the provider signed, just now, for licenses", "asks a person when another amount arrives" | backend-engineer | Mitigated |
| S-05 | Spoofing | Signing on the instance is switched on and the server is taken over: the attacker signs licenses. | 1 | 3 | 3 | Off by default. Key file encrypted and outside the web root, a key of its own that can be revoked alone (`docs/admin/licensing.md`). The passphrase is in `.env` of the same server, so the encryption does not help against a full takeover. | Review | product owner | Open: see section 8 |
| T-01 | Tampering | The person signing changes seats, add-ons, status, grace, check-in or domain in the payload before signing. | 2 | 3 | 6 | `Orders::enter` decodes the license with the shipped keys and compares the whole signed content, apart from `kid` and `issued_at`, with the payload of the order and its serial; otherwise refused. The instance never records a changed license; a changed license handed to a customer outside the instance is not prevented (R-02, section 8) (baseline section 1.1 row "Tokens"). | Tests "refuses a license that was changed before it was signed", "refuses a license with any other signed field, not only the fields it reads", "turns an order into an invoice draft ..." (99 seats refused) | backend-engineer | Partly mitigated |
| T-02 | Tampering | A second, different license is signed for the same serial (for example with another `issued_at`). | 1 | 2 | 2 | One license per serial: `issued_serial` and `token` compared in `Orders::enter`; customer instances refuse a lower serial (ADR-0003 section 3). | Test "refuses a license that was changed before it was signed" (second token refused) | backend-engineer | Mitigated |
| T-03 | Tampering | Invoice changed, partly credited or money given back after payment, while the license stays `active`. | 2 | 3 | 6 | `Orders::check` daily and `Orders::paid` move the order to `review`; `Orders::payload` refuses to give a payload in `review` or `cancelled`. Accepting such an order is open (BL-037, section 8) (baseline section 1.1 row "Finance integrity"). | Test "turns an order into an invoice draft ..." (returned money, review, paid again, refund and new invoice) | backend-engineer | Mitigated, decision open |
| T-04 | Tampering | Mass assignment of status, serial or token through the order form. | 1 | 3 | 3 | `OrderController::store` validates and passes only named fields; status, serial, token, prices come from the plan and `Orders` (baseline section 1.1 row "Input validation"). | Code review; test "does not confirm what could never be invoiced, twice, or in the future" | backend-engineer | Mitigated |
| T-05 | Tampering | Two confirmations of one instance run at the same time and create two open orders. | 1 | 2 | 2 | `Orders::confirm` locks the tenant row and refuses an instance with an open order; all state changes run on the locked order (`Orders::locked`). | Test "does not confirm what could never be invoiced, twice, ..." | backend-engineer | Mitigated |
| R-01 | Repudiation | A manager denies having confirmed, downloaded, entered, tried to enter or cancelled. | 1 | 2 | 2 | Every step writes `license_order_events` and an audit entry `licensing.order.*` with number and serial. A refused license writes `licensing.order.refused` after the rollback, without the license. The model refuses to delete an event, but a query-builder delete and the `cascadeOnDelete` of a deleted tenant bypass model events: the real guarantee is the hash chain of the audit log (baseline section 8). | Tests "turns an order into an invoice draft ..." (history and delete refused), "keeps a refused license in the audit log, without the license"; `tests/Feature/Audit/AuditLogTest.php` | backend-engineer | Mitigated |
| R-02 | Repudiation | Signing on the trusted machine leaves no audit entry on the instance; an insider with the key file and the passphrase can sign outside any order (ADR-0003 asks for a queued, audited signing job). | 2 | 3 | 6 | The instance records `downloaded` before and `issued`/`activated` after signing, so every license that is entered is attributed. `issue.php` appends a line per signed license to `issued.log` next to the key file (license id, serial, kid, `issued_at`, SHA-256 of the license; never the license or the key). That log is local and can be changed by the same person, so it is not tamper-evident. | Test "issues with the tool of the licensor what the instance accepts" (`tests/Feature/Licensing/LicenseTest.php`); review | security-engineer | Accepted for 0.9.1 by the product owner on 8.12.2026 (section 8) |
| R-03 | Repudiation | `GET /licensing/orders/{order}/payload` changes state (writes a `downloaded` event and an audit entry) on a GET without a CSRF token: a link on another site, followed by a signed-in manager, writes a false `downloaded` entry. The payload itself cannot be read by the other site. | 1 | 1 | 1 | `SameSite=Lax` cookies, fresh password, 2FA (baseline section 5, section 1.1 row "CSRF"). Not changed: moving the download behind a POST is open. | Review | backend-engineer | Open |
| I-01 | Information disclosure | The license text, instance id and domain of a customer leak through logs, URLs or caches. | 1 | 2 | 2 | Audit entries hold only number and serial (`Orders::log`, `Orders::refused`); the license goes only in the POST body; the payload download is `Cache-Control: private, no-store` and an attachment; the license text is shown only to managers; `issued.log` holds only a hash of the license; `license_orders.token` reviewed as no secret (baseline section 4, section 1.1 row "Data protection", INV-15). | `tests/Feature/Security/WebSecurityBaselineTest.php` "secrets at rest"; tests "lets a viewer see orders but change nothing and never see the license", "keeps a refused license in the audit log, without the license", "issues with the tool of the licensor what the instance accepts" | backend-engineer | Mitigated |
| I-02 | Information disclosure | Notices to managers carry customer data into mail or other channels. | 1 | 1 | 1 | `OrderNotice` carries only the order number and a relative link. | Code review | backend-engineer | Mitigated |
| I-04 | Information disclosure | The address of a purchase is guessed or leaks and shows the license. | 1 | 2 | 2 | 43 random characters, only their hash is stored, no-referrer and noindex on every page; the license works only for its instance id. | Test "sells a license online" (404 for another secret) | backend-engineer | Mitigated |
| I-03 | Information disclosure | The private key or its passphrase is exposed on the signing machine. | 1 | 3 | 3 | Key file encrypted with `sodium_crypto_secretbox` under a key from `sodium_crypto_pwhash` (Argon2id13, `SODIUM_CRYPTO_PWHASH_OPSLIMIT_SENSITIVE`, `SODIUM_CRYPTO_PWHASH_MEMLIMIT_MODERATE`, random salt); file created with mode `x` and `chmod 0600`; `#[SensitiveParameter]` on key arguments. The passphrase is read with `getenv('LICENSE_KEY_PASSPHRASE')`: it is visible to other processes of the same user and may land in shell history, so it is set per session and never written to a file. On Windows `chmod` only sets the read-only flag; the folder of the key file needs an NTFS ACL for one user. Supply chain: `issue.php` loads `vendor/autoload.php` of its checkout, so every Composer package runs with the decrypted key in memory; the signing machine uses a checkout at a reviewed tag, `composer install --no-dev` from the lock file, and nothing else (baseline section 9, section 1.1 row "Cryptography"). | Review gate before each signing session (checkout tag, lock file, ACL, passphrase handling); no automated test | security-engineer | Open |
| D-01 | Denial of service | The daily check slows down with many orders. | 1 | 1 | 1 | One locked transaction per order, only open and active orders; volumes on the PROJEKTRA instance are small. | Review | backend-engineer | Accepted |
| D-02 | Denial of service | A mail server that is down stops a payment or the daily check. | 1 | 2 | 2 | `Orders::tell` runs after commit and catches and reports errors per manager. | Code review | backend-engineer | Mitigated |
| D-03 | Denial of service | No throttle on the licensing routes. | 1 | 1 | 1 | Only managers with 2FA and a fresh confirmation with a code reach them (baseline section 2). | Review | backend-engineer | Accepted |
| D-04 | Denial of service | Many purchases are opened and never paid. | 2 | 1 | 2 | 10 a minute per address; an open purchase holds no number, invoice or order. | Review | backend-engineer | Mitigated |
| E-01 | Elevation of privilege | A viewer or an employee of another role signs, enters or cancels, or sees the license. | 1 | 3 | 3 | `permission:licensing.subscriptions.manage` or `licensing.plans.manage` on every write and on the payload; the license text only for managers (baseline section 3, section 1.1 row "Deny by default"). | Tests "lets a viewer see orders but change nothing and never see the license" (all seven routes), "exists only on the instance of the licensor, for those who may" | backend-engineer | Mitigated |
| E-02 | Elevation of privilege | The vendor module runs on a customer instance and lets a customer sell itself licenses. | 1 | 3 | 3 | Edition `vendor` is skipped by `ModuleRegistry` and refused by `TenantModules::enable` (`App\Licensing\EditionGate`) unless `VENDOR_INSTANCE` and the operator tenant; a customer can still not sign without the private key. | Test "keeps news out of the public strings and vendor modules off other instances" | backend-engineer | Mitigated |
| E-03 | Elevation of privilege | Cross-tenant: an order id of another tenant in a URL, or a payment told in another tenant. | 1 | 3 | 3 | Tenant global scope, `findOrFail` 404, composite foreign keys, operator-only module (section 4; baseline section 3, section 1.1 row "Tenant isolation"). | Tests "finds no order of another tenant, neither by its page nor by its invoice", "shows no news and no plans of another company" | backend-engineer | Mitigated |

## 6. Invisible by default checklist

- [x] New routes and the payload download carry the global no-index headers; all are behind sign-in.
- [x] No third-party requests without activation: only with a provider set up the server opens its payment page (product, amount, e-mail address, return address). No script or frame of the provider is loaded.
- [x] No product name, version or framework exposed before login: on other instances the routes are 404.
- [x] Tokens never logged, never in referrer, never in outbound URLs: the license goes only in a POST body and in the page of a manager; audit entries and `issued.log` hold no license.

## 7. Finance and AI specifics

- Money: prices are decimal strings with four places from the plan, the agreed amount of an order is `net_minor` in integer minor units and compared with the invoice in minor units. Invoices are drafted, issued, credited and cancelled only by the Invoices module; an order never deletes an issued invoice (`Orders::cancel` refuses). Order numbers come from `Numbers` (`LO`), gapless per tenant.
- AI: none.

## 8. Residual risks and decisions

| Risk | Why it may be accepted | Accepted by | Review date |
|---|---|---|---|
| Insider signs outside an order (R-02): a person with the key file and the passphrase signs any payload and hands it to a customer; the instance never sees it and `issued.log` can be changed by the same person. Needs signing as an audited job or a second person at the signing machine. | Few people hold the key; `issued.log` and the instance's history make honest mistakes visible; a customer gets only the license from the order page. The audited signing job of ADR-0003 comes later. | Product owner, 8.12.2026, for 0.9.1 (QA report 0.9, section 6) | 31.01.2027 |
| Signing key stolen (S-03): revocation reaches offline customers only with a release until check-in exists (C-11). | Key file encrypted, signing machine offline. | Open: product owner | 31.01.2027 |
| ADR-0003 section 3 describes signing as a queued job with an audit record; 0.9 signs offline with `issue.php`. The ADR is to be amended for offline signing. | Interim tool until signing on the instance. | Open: product owner (amend the ADR) | 31.01.2027 |
| No activation code and no activation email (S-0975, BL-037). ADR-0003 section 4 defines the code as a secret to download a license from the licensing service, which is deferred (C-11). Open: whether the email carries the license file instead of a code until online activation exists, who receives it (the company's billing email, its invoice recipients or a named customer admin on the order) and when (on `pending_payment`, on `active`, or both). Once decided: queued mail, the code or file never logged, and this model updated. | Today the manager hands over the license file; no secret is mailed. | Product owner, 8.12.2026: moved to 0.10 together with online activation | 31.01.2027 |
| Signing on the instance (S-05): needed only to deliver online purchases at once. | Off by default; separate key; documented trade-off. | Open: product owner decides before switching it on | 31.01.2027 |
| Refunds, changed seats and disputes at the merchant of record are not booked here; the order goes to `review`. | Nothing is signed until a person looked. | Open: product owner | 31.01.2027 |
| State-changing GET for the payload download (R-03). | Only a false `downloaded` entry is possible. | Open: product owner, security-engineer | 31.01.2027 |
| A license file reused on a cloned customer instance with the same instance id. | Belongs to installing a license on a customer instance: own threat model, BL-048. | Open: security-engineer | 31.01.2027 |
| An order whose invoice was changed or partly credited goes to `review` and cannot be accepted; partial credits that change seats are not supported. Until then: credit and refund the rest, invoice again. | Safe default: nothing is signed that was not paid as agreed. | Open: product owner (BL-037) | 31.01.2027 |
| Grace runs from the confirmation, not from the issue date of the invoice; payment terms longer than the grace are not supported. | Grace in the license and on the order agree. | Open: product owner (BL-037) | 31.01.2027 |
| Prepaid terms that start later and the day of supply of the onboarding are not supported (`starts_on` not in the future). | The invoice states today as the day of supply; no term is invoiced that has not started. | Open: accountant (BL-037) | 31.01.2027 |
| No REST endpoint for the licensing screens (API-first). | Used only by PROJEKTRA's own managers in the browser. | Open: product owner | 31.01.2027 |

## 9. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 08.12.2026 | Initial model: plans, orders, payment, offline signing, entering the license | security-engineer (findings F1 to F8) |
| 2 | 08.12.2026 | Findings F1 to F8: whole payload compared, refused licenses audited, `issued.log`, stolen key, key handling, viewer and cross-tenant tests, CSRF note, throttle, BL-048; decisions of the product owner on R-02 and the activation email | security-engineer (re-review, no open findings) |
| 3 | 11.12.2026 | More users, next term, online purchase, optional signing on the instance: S-04, S-05, I-04, D-04, boundary 6 | Open: security-engineer |
