# Threat model: License sale

| Field | Value |
|---|---|
| Module key | `licensing` |
| Edition | Vendor (only on the PROJEKTRA instance, `VENDOR_INSTANCE=true`) |
| Version of this model | 1 |
| Last updated | 08.12.2026 |
| Authors | backend-engineer |
| Independent reviewer | security-engineer |
| Status | Draft |
| Related ADRs and stories | ADR-0003, ADR-0004, docs/stories/0.9/E11-licensing.md (S-0973, S-0974, S-0975), BL-037, C-11 in docs/decisions/assumptions.md |

Rules: synthetic examples only; every threat has an owner, a mitigation that links to a control in `docs/security/security-baseline.md`, and a test or review gate that verifies it. Open high risks block the milestone.

This first version covers what is built: plans, orders, the invoice draft of an order, payment, the payload to sign, offline signing with `ee/licensing/issue.php` and entering the signed license again. The activation code, online activation, check-in and the license portal are not built (C-11) and are listed in section 8.

---

## 1. Scope and assets

- What the module does: a licensing manager on the PROJEKTRA instance adds plans and confirms an order for a CRM company. Confirming drafts the invoice at the agreed prices and creates an order in state `pending_payment` with a 14 day grace. The manager downloads the payload, signs it on a trusted machine of the licensor and enters the signed license; the order accepts only a license that is exactly the payload of its serial. A payment of the agreed invoice raises the serial and the order is signed again as `active`. Anything else (changed invoice, money given back) puts the order in `review` for a person.
- In scope: `ee/modules/Licensing` (routes, `OrderController`, `Orders`, `OverdueOrders`, `OrderNotice`, tables `license_plans`, `license_orders`, `license_order_events`), `ee/licensing/issue.php`, `App\Licensing\LicenseToken` as far as the order uses it.
- Out of scope: issuing, paying, crediting and cancelling invoices (Invoices module and its own reviews), installing a license on a customer instance (`App\Licensing`, S-0974, S-0976), tax cases (ADR-0004).

| Asset | Classification | Why it matters |
|---|---|---|
| Ed25519 private signing key and its passphrase | secret | Whoever has it can issue any license for any instance. |
| Signed license (`license_orders.token`, payload download) | confidential | Readable by design and no secret (bound to one instance id), but holds the customer name, instance id and domain (INV-15). |
| Agreed prices, seats, term and `net_minor` of an order | finance | Decide what is invoiced and what is signed. |
| State and serial of an order | finance | Decide whether `active` or `pending_payment` is signed; a lower serial must never win. |
| History `license_order_events` and audit entries `licensing.*` | internal | Prove who confirmed, signed, entered and cancelled. |

## 2. Actors and entry points

| Actor | Trust level | Entry points |
|---|---|---|
| Anonymous visitor | Untrusted | None. On any instance without `VENDOR_INSTANCE` the module is not loaded and its routes answer 404. |
| Employee without licensing rights | Medium | None (403). |
| Licensing viewer (`licensing.view`) | Medium | `GET /licensing`, `GET /licensing/orders/{order}` (without the license text) |
| Licensing manager (`licensing.subscriptions.manage`, `licensing.plans.manage`) | High, tenant scope, 2FA enforced, password confirmed again | `POST /licensing/plans`, `POST /licensing/plans/{plan}/retire`, `POST /licensing/orders`, `GET /licensing/orders/{order}/payload`, `POST /licensing/orders/{order}/license`, `/cancel`, `/invoice` |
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
  B -- payload.json download --> M[Trusted signing machine: issue.php + encrypted key file]
  M -- signed license PTKL1 --> B
  B -- POST license --> W
  B -. license file, by hand .-> C[Customer instance]
```

Trust boundaries:
1. Browser to instance: every route behind `auth`, `verified`, `module:licensing`, `permission:*` and `RequirePassword` (`ee/modules/Licensing/Http/routes.php`).
2. Instance to signing machine: the private key never reaches the instance, its database or the repository (`LicensingServiceProvider`, `ee/licensing/issue.php`). Only the payload leaves, only the signed license comes back, and it is verified against the shipped public keys.
3. Licensing to Invoices: only through the contracts `InvoiceDrafts` and the event `InvoicePaid` (module boundary, no access to invoice tables).
4. Tenant to tenant: all three tables carry `tenant_id` with `BelongsToTenant` and composite foreign keys `(tenant_id, id)`.
5. Licensor to customer: today the license file travels by hand (C-11). No email, no online activation.

## 4. Permissions and tenant scope

| Action | Permission | Field-level restrictions | Tenant scope enforced by | Negative test |
|---|---|---|---|---|
| See orders and plans | `licensing.view` | The license text only for `licensing.subscriptions.manage` (`OrderController::show`) | Global scope | `ee/modules/Licensing/tests/OrderTest.php` "exists only on the instance of the licensor, for those who may" |
| Add or retire a plan | `licensing.plans.manage` | | Global scope, unique `(tenant_id, key)` | same file |
| Confirm, cancel, invoice again, download payload, enter license | `licensing.subscriptions.manage` | | Global scope, `findOrFail` under the scope, row locks | same file |
| Read another tenant's orders or plans | none | | Global scope | "shows no news and no plans of another company" |
| Run the module outside the PROJEKTRA instance | none | | `ModuleRegistry` skips edition `vendor`, `TenantModules::enable` refuses | "keeps news out of the public strings and vendor modules off other instances" |

## 5. STRIDE analysis

Rate likelihood (L) and impact (I) as 1 (low) to 3 (high); risk = L x I. Risk 6 or higher is high.

| ID | Category | Threat (attacker, entry point, asset) | L | I | Risk | Mitigation (baseline control) | Verification (test, CI job, review) | Owner | Status |
|---|---|---|---|---|---|---|---|---|---|
| S-01 | Spoofing | A stolen session of a manager confirms orders or enters licenses. | 1 | 3 | 3 | 2FA enforced for `licensing.*` permissions (`App\Authorization\TwoFactorRequirement`), `RequirePassword` on every licensing route, session controls (baseline 2, V6, V7). | Route middleware in `routes.php`; baseline tests for 2FA and re-authentication | backend-engineer | Mitigated |
| S-02 | Spoofing | Someone fakes a payment so that `active` is signed. | 1 | 3 | 3 | `InvoicePaid` is an in-process event, not a webhook; `Orders::paid` and `Orders::check` sign `active` only when the agreed invoice is settled in full with the agreed `net_minor` and currency (`Orders::matches`). | Tests "asks a person when the invoice is not the agreed one", "notices a payment nobody told about" | backend-engineer | Mitigated |
| T-01 | Tampering | The person signing changes seats, add-ons, status, grace or domain in the payload before signing. | 2 | 3 | 6 | `Orders::enter` decodes the license with the shipped keys and accepts it only if every field equals the payload of the order and its serial; otherwise refused. | Tests "refuses a license that was changed before it was signed", "turns an order into an invoice draft ..." (99 seats refused) | backend-engineer | Mitigated |
| T-02 | Tampering | A second, different license is signed for the same serial (for example with another `issued_at`). | 1 | 2 | 2 | One license per serial: `issued_serial` and `token` compared in `Orders::enter`; customer instances refuse a lower serial (ADR-0003 section 3). | Test "refuses a license that was changed before it was signed" (second token refused) | backend-engineer | Mitigated |
| T-03 | Tampering | Invoice changed, partly credited or money given back after payment, while the license stays `active`. | 2 | 3 | 6 | `Orders::check` daily and `Orders::paid` move the order to `review`; `Orders::payload` refuses to give a payload in `review` or `cancelled`. Accepting such an order is open (BL-037, section 8). | Test "turns an order into an invoice draft ..." (returned money, review, paid again, refund and new invoice) | backend-engineer | Mitigated, decision open |
| T-04 | Tampering | Mass assignment of status, serial or token through the order form. | 1 | 3 | 3 | `OrderController::store` validates and passes only named fields; status, serial, token, prices come from the plan and `Orders` (baseline V2 input validation). | Code review; test "does not confirm what could never be invoiced, twice, or in the future" | backend-engineer | Mitigated |
| T-05 | Tampering | Two confirmations of one instance run at the same time and create two open orders. | 1 | 2 | 2 | `Orders::confirm` locks the tenant row and refuses an instance with an open order; all state changes run on the locked order (`Orders::locked`). | Test "does not confirm what could never be invoiced, twice, ..." | backend-engineer | Mitigated |
| R-01 | Repudiation | A manager denies having confirmed, downloaded, entered or cancelled. | 1 | 2 | 2 | Every step writes `license_order_events` (cannot be deleted) and an audit entry `licensing.order.*` with number and serial in the hash chain (baseline 8). | Test "turns an order into an invoice draft ..." (history and delete refused) | backend-engineer | Mitigated |
| R-02 | Repudiation | Signing on the trusted machine leaves no audit entry; ADR-0003 asks for a queued, audited signing job. | 2 | 2 | 4 | The instance records `downloaded` before and `issued`/`activated` after signing, so every signed license that is used is attributed. Signing as an audited job on the instance is S-0973/S-0975 follow-up. | Review | security-engineer | Open |
| I-01 | Information disclosure | The license text, instance id and domain of a customer leak through logs, URLs or caches. | 1 | 2 | 2 | Audit entries hold only number and serial (`Orders::log`); the license goes only in the POST body; the payload download is `Cache-Control: private, no-store` and an attachment; the license text is shown only to managers; `license_orders.token` reviewed as no secret (baseline V14, INV-15). | `tests/Feature/Security/WebSecurityBaselineTest.php` "secrets at rest"; code review | backend-engineer | Mitigated |
| I-02 | Information disclosure | Notices to managers carry customer data into mail or other channels. | 1 | 1 | 1 | `OrderNotice` carries only the order number and a relative link. | Code review | backend-engineer | Mitigated |
| I-03 | Information disclosure | The private key or its passphrase is exposed. | 1 | 3 | 3 | Key file encrypted with secretbox under an Argon2id key (`SENSITIVE` ops), created with `x` mode and `0600`, passphrase only in the environment of the signing machine, never on an instance; `#[SensitiveParameter]` on key arguments (baseline V11). | Code review of `ee/licensing/issue.php`; release workflow refuses a release without license keys | security-engineer | Mitigated |
| D-01 | Denial of service | The daily check slows down with many orders. | 1 | 1 | 1 | One locked transaction per order, only open and active orders; volumes on the PROJEKTRA instance are small. | Review | backend-engineer | Accepted |
| D-02 | Denial of service | A mail server that is down stops a payment or the daily check. | 1 | 2 | 2 | `Orders::tell` runs after commit and catches and reports errors per manager. | Code review | backend-engineer | Mitigated |
| E-01 | Elevation of privilege | A viewer or an employee of another role signs or enters a license. | 1 | 3 | 3 | `permission:licensing.subscriptions.manage` on every write and on the payload (baseline V8 deny by default). | Test "exists only on the instance of the licensor, for those who may" | backend-engineer | Mitigated |
| E-02 | Elevation of privilege | The vendor module runs on a customer instance and lets a customer sell itself licenses. | 1 | 3 | 3 | Edition `vendor` is skipped by `ModuleRegistry` and refused by `TenantModules::enable` (`App\Licensing\EditionGate`) unless `VENDOR_INSTANCE` and the operator tenant; a customer can still not sign without the private key. | Test "keeps news out of the public strings and vendor modules off other instances" | backend-engineer | Mitigated |
| E-03 | Elevation of privilege | Cross-tenant: an order id of another tenant in a URL. | 1 | 3 | 3 | Tenant global scope, composite foreign keys (baseline V8 tenant isolation). | Test "shows no news and no plans of another company" | backend-engineer | Mitigated |

## 6. Invisible by default checklist

- [x] New routes and the payload download carry the global no-index headers; all are behind sign-in.
- [x] No third-party requests: the module sends nothing outside the instance; signing is offline.
- [x] No product name, version or framework exposed before login: on other instances the routes are 404.
- [x] Tokens never logged, never in referrer, never in outbound URLs: the license goes only in a POST body and in the page of a manager.

## 7. Finance and AI specifics

- Money: prices are decimal strings with four places from the plan, the agreed amount of an order is `net_minor` in integer minor units and compared with the invoice in minor units. Invoices are drafted, issued, credited and cancelled only by the Invoices module; an order never deletes an issued invoice (`Orders::cancel` refuses). Order numbers come from `Numbers` (`LO`), gapless per tenant.
- AI: none.

## 8. Residual risks and decisions

| Risk | Why accepted | Accepted by | Review date |
|---|---|---|---|
| No activation code and no activation email (S-0975, BL-037). ADR-0003 section 4 defines the code as a secret to download a license from the licensing service, which is deferred (C-11). Open: whether the email carries the license file instead of a code until online activation exists, who receives it (the company's billing email, its invoice recipients or a named customer admin on the order) and when (on `pending_payment`, on `active`, or both). Once decided: queued mail, the code or file never logged, and this model updated. | Today the manager hands over the license file; no secret is mailed. | Open: product owner | 31.01.2027 |
| Signing is not an audited job on the instance (R-02). | The instance attributes download and entry of every license; the key stays off the instance. | Open: security-engineer, product owner | 31.01.2027 |
| An order whose invoice was changed or partly credited goes to `review` and cannot be accepted; partial credits that change seats are not supported. Until then: credit and refund the rest, invoice again. | Safe default: nothing is signed that was not paid as agreed. | Open: product owner (BL-037) | 31.01.2027 |
| Grace runs from the confirmation, not from the issue date of the invoice; payment terms longer than the grace are not supported. | Grace in the license and on the order agree. | Open: product owner (BL-037) | 31.01.2027 |
| Prepaid terms that start later and the day of supply of the onboarding are not supported (`starts_on` not in the future). | The invoice states today as the day of supply; no term is invoiced that has not started. | Open: accountant (BL-037) | 31.01.2027 |
| No REST endpoint for the licensing screens (API-first). | Used only by PROJEKTRA's own managers in the browser. | Open: product owner | 31.01.2027 |

## 9. Change log

| Version | Date | Change | Reviewer |
|---|---|---|---|
| 1 | 08.12.2026 | Initial model: plans, orders, payment, offline signing, entering the license | security-engineer |
