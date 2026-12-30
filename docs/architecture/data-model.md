# Projektrack data model

Status: Phase 0 baseline, 16.11.2026. Owner: solution architecture.

This document defines the complete logical data model of Projektrack across all modules, including modules that ship in later releases (0.10, 1.0, 1.1, 1.2, 1.3, 2.0). The goal is that every later release can add tables and nullable columns (expand), but never has to change or break a table that ships in 0.9. Physical migrations are written per module and per release; this document is the contract they follow.

Related decisions: ADR-0002 (module system), ADR-0003 (editions, licensing, license keys), ADR-0004 (money, tax engine, rounding), ADR-0005 (i18n and RTL), ADR-0006 (multi-tenancy, SaaS, white label), ADR-0007 (workflow and automation engine), ADR-0008 (e-invoicing), ADR-0009 (AI provider layer), and `docs/decisions/assumptions.md`. Where this document and an ADR differ in a detail, the ADR governs the behavior and this document is corrected.

---

## 1. Principles

### 1.1 Tenant ownership

- Every table is either **instance-scoped** (shared reference data and registries, no `tenant_id`) or **tenant-owned** (`tenant_id` NOT NULL). There is no third kind, with one documented exception (1.1.4).
- `tenant_id` is the first column of every composite index on a tenant-owned table. Queries without a tenant predicate are rejected by the central tenant scope (ADR-0006) and by a static analysis rule.
- **Tenant-safe foreign keys**: every tenant-owned table carries a unique index on `(tenant_id, id)`, and foreign keys between tenant-owned tables reference `(tenant_id, <parent>_id)` against that index. A row can therefore never point to a parent of another tenant, even if application code has a bug. This works identically on MySQL 8.4, MariaDB 11.4 and PostgreSQL 16.
- Layered configuration exception (1.1.4): `settings`, `string_overrides`, `feature_flag_overrides`, `brand_profiles` and `document_templates` allow `tenant_id` NULL meaning "instance default". Instance defaults are readable by every tenant and writable only by instance administrators. The resolver always reads tenant row first, then instance row, then the shipped default.
- In the diagrams below, `tenant_id` is shown only in the Core diagrams. **Every entity in every other diagram is tenant-owned and carries `tenant_id` unless the constraint table marks it as instance-scoped.**

### 1.2 Identifiers

Decision: **ULID primary keys** (`char(26)`, Crockford base32, generated in the application) for all entity tables.

| Option | Verdict |
|---|---|
| Auto-increment bigint everywhere | Rejected as public identifier: enumerable (conflicts with "invisible by default"), collides when moving a tenant from the shared database to a dedicated database, cannot be generated offline by the PWA. |
| UUID v4 | Rejected: random order fragments B-tree indexes on MySQL/MariaDB InnoDB. |
| UUID v7 in native `uuid` type | Rejected: no native type on MySQL/MariaDB; would need vendor-specific handling. |
| **ULID as `char(26)`** | **Chosen**: time-ordered (good index locality), portable across all three databases with the same type, safe to expose in URLs and API, generated client-side for offline capture, first-class support in the framework. |

Exceptions:
- **Append-only log tables** that are never referenced by other rows and never exposed by ID (`audit_log`, `automation_run_logs`, `webhook_deliveries`, `shared_link_accesses`, `license_check_ins`, `sla_timer_events`) use `bigint` identity for insertion speed and natural ordering.
- **Instance-scoped catalogs** keyed by a stable string (`modules.key`, `permissions.key`, `currencies.code`, `country_packs.code`, `ai_use_cases.key`, `ai_data_categories.key`) use that string as primary key.
- **Pure pivot tables** use a composite primary key.
- **Human-facing numbers** (invoice `INV-2026-0001`, issue key `PTK-123`, quote `Q-2026-014`) are separate, unique-per-tenant columns and never replace the ULID.

### 1.3 Data types (portable subset)

Only types that behave the same on MySQL 8.4, MariaDB 11.4 and PostgreSQL 16 are used. Vendor-specific SQL lives only in the tested adapter layer (full-text search, JSON path queries, advisory locks).

| Logical type in this document | Physical type | Notes |
|---|---|---|
| `ulid` | `char(26)` | ASCII collation on MySQL/MariaDB for compact indexes. |
| `string` | `varchar(n)`, n at most 191 when indexed | Keeps index size within limits on every engine and row format. |
| `text` | `text` | Never indexed directly; searched through the search adapter. |
| `int` / `bigint` | `integer` / `bigint` | Signed. |
| `bool` | `boolean` | `tinyint(1)` on MySQL/MariaDB through the schema builder. |
| `decimal` | `decimal(p,s)` | Only for quantities, exchange rates and scores, never for money. |
| `date` | `date` | Calendar dates in the local calendar of the business fact (booking date, invoice date). |
| `datetime` | `datetime` / `timestamp without time zone` | Always UTC. The MySQL `timestamp` type is not used (year 2038 limit, implicit conversion). |
| `json` | `json` | Stored and read as a document. Never filtered with vendor JSON operators outside the adapter layer. Anything that must be filtered or sorted is a real column. |
| `char2` / `char3` | `char(2)` / `char(3)` | ISO 3166-1 alpha-2 country, ISO 4217 currency. |
| `hash` | `char(64)` | Lowercase hex SHA-256. |
| `enc` | `text` | Application-level encrypted value (envelope encryption, key outside the database). |

Native `ENUM` types, database triggers, stored procedures, partial indexes, generated columns and check constraints with vendor syntax are not used. Enumerations are `varchar(32)` validated by the domain layer. Where a conditional unique constraint is needed, the "nullable claim key" pattern is used: a nullable column that holds a value only while the row is active, combined with a normal unique index (all three engines allow multiple NULLs in a unique index).

### 1.4 Money

- Amounts are **integers in minor units** (`bigint`, suffix `_minor`) plus a `char(3)` ISO 4217 currency column on the same row or on the parent document. Never float, never decimal.
- The number of minor digits per currency comes from the instance-scoped `currencies` table (EUR 2, BAM 2, USD 2, JPY 0, KWD 3).
- **Unit prices and hourly rates** may carry more precision than the currency and are stored as `decimal(19,4)` (columns `rate`, `unit_price`, `unit_cost`), handled as arbitrary-precision decimals in code (ADR-0004). Every computed amount (line net, valuation, tax) is rounded once at the rounding points defined in ADR-0004 (default `HALF_UP`, VAT per rate group) and stored as integer minor units.
- Percentages and tax rates are integers in **parts per million** (`_ppm`): 19 % = 190000, 17 % = 170000, 8.875 % = 88750. This covers US sales tax rates with three decimals, which basis points cannot represent, as used in ADR-0004.
- Exchange rates are `decimal(20,10)` (`from_currency`, `to_currency`, `rate_date`, `source`) and are always copied onto the document or valuation that used them, together with the converted amount. Converted amounts are never recomputed later.
- Every financial document stores both document currency amounts and tenant base currency amounts.

### 1.5 Durations and time

- Durations are **integer minutes** (`_minutes`). Where a raw and a rounded value both matter (time entries), both are stored (`duration_minutes`, `billable_minutes`).
- Instants are `datetime` in **UTC** (`_at` suffix). Display uses the user or tenant time zone; documents use the time zone of the tenant that issues them.
- Business dates are `date` (`_date` or `_on` suffix) in the local calendar where the fact happened (a booking on 31.10. stays on 31.10. regardless of the viewer's zone).
- Business-hour calculations (SLA, auto-scheduling) are done in the time zone of the business calendar, so daylight saving changes are handled by the calendar, not by stored offsets.
- Storage is always Gregorian; Jalali and Hijri are display-only.

### 1.6 Soft delete versus immutability

| Category | Rule | Examples |
|---|---|---|
| Master data | Soft delete (`deleted_at`), restorable, excluded by default scope. Hard purge only by retention job or GDPR erasure. | companies, contacts, projects, work packages, issues, pages, boards |
| Personal data | GDPR/CCPA erasure replaces personal fields with pseudonyms and sets `anonymized_at`; the row and its references remain so financial and audit records stay consistent. | users, contacts, inbound_messages, ai_request_payloads |
| Financial and legal records | **Immutable after finalization.** No update of business columns, no delete, no soft delete. Corrections only through new rows (cancellation invoice, credit note, correction time entry, new report version). Status columns move forward only. | invoices, invoice_lines, number_allocations, payments, einvoice_documents, service_report_versions, quote_versions after sending, licenses |
| Evidence | Append-only, never updated except technical delivery status. | audit_log, signoffs, acceptances, ai_requests, license_check_ins, webhook_deliveries |
| Drafts | Hard delete allowed while in draft and owned by the actor; the deletion itself is audited. | draft time entries, draft invoices without number, draft quotes |

Immutability is enforced in the domain layer (no update path), verified by tests, and made tamper-evident by content hashes and the audit hash chain. Database triggers are not used (portability).

Editable aggregates carry `lock_version int` for optimistic locking (concurrent editing, offline sync).

### 1.7 Translatable master data

- UI strings live in language packs, not in the database. Only **tenant-defined master data** is stored translated.
- Pattern: base table holds language-neutral columns plus a `key`; a sibling table `<entity>_translations` holds `(tenant_id, <entity>_id, locale, name, description, ...)` with a unique index on `(<entity>_id, locale)`.
- Resolution order follows the string fallback chain: requested locale, tenant locale, `bs`, `en`. A missing translation never shows a raw key.
- System-shipped master data (default issue types, default statuses, tax notices) references string identifiers (`name_string`, for example `work:issue_type_bug`) instead of translation rows, so language packs and admin string overrides apply. A tenant can replace the string reference with its own translations at any time.
- Documents store the **document locale** used to render them, independent of the creator's UI language.

### 1.8 Audit hash chain

- `audit_log` is append-only per tenant with a gapless per-tenant `seq`.
- `hash = HMAC-SHA256(chain_key[key_id], prev_hash || canonical_json(entry without id and hash))` (security baseline 8.2). The chain key is derived from the application key, so database write access alone cannot produce valid hashes; `key_id` lets entries written before a key rotation verify. Canonical JSON: sorted keys, UTF-8, no insignificant whitespace, no floats, timestamps in UTC with microseconds. `context` is stored as canonical JSON text so every engine returns it unchanged.
- Writers serialize through `audit_chain_heads` (one row per tenant, `SELECT ... FOR UPDATE` inside the business transaction), which works on all three engines. The audit entry commits atomically with the change it describes.
- `audit_checkpoints` periodically store `(seq, hash)` signed with the instance key and optionally exported off-system, so truncation of the tail is also detectable.
- A verification command recomputes the chain and reports the first broken link.
- Covered: logins and authentication events, permission and role changes, financial records, exports, settings, module and feature changes, AI calls, shared link access, license changes.
- Personal data in audit entries is minimized (identifiers, not content). IP addresses are stored for security events and pruned according to the retention policy.

### 1.9 Versioned snapshots

Documents that leave the system or carry legal weight are frozen as versions:

- A version row stores `version_no`, a canonical JSON **snapshot** of everything needed to re-render it (including buyer and seller data, rates, texts, locale), `content_hash`, and the rendered files (with their own SHA-256).
- A frozen version is never updated. Changes create version `n+1` that points to the version it supersedes.
- Applies to: service report versions, quote versions, invoices (single version, immutable), e-invoice documents, workflow versions, automation rule versions, page versions, baselines, prompt template versions, licenses.

### 1.10 Common columns and conventions

- Every entity table: `id`, `tenant_id` (if tenant-owned), `created_at`, `updated_at`, `created_by` and `updated_by` (user ULID or NULL for system actors).
- Polymorphic references use `<name>_type` (a stable morph alias such as `time_entry`, never a class name) plus `<name>_id`.
- **Cross-module references**: a foreign key constraint is declared only towards a module listed in the referencing module's `requires`. References to optional or later modules are **soft references**: an indexed ULID column without a database constraint, kept consistent through domain events and the module contract (ADR-0002). Example: `time_entries.issue_id` exists from 0.9 although issues ship in 1.0.
- Table names are plural snake_case, owned by exactly one module, and prefixed by domain where ambiguity is possible.
- Expand/contract migrations only: new columns are nullable or have defaults; renames and drops happen at the earliest one minor release after the code stopped using them.

### 1.11 Search, files and large content

- Searchable text is indexed through the search adapter (database full-text on AMP, Meilisearch when configured). Search documents carry `tenant_id` and permission filters.
- Binary content never lives in the database. `files` stores metadata, the storage key and SHA-256; content lives on the local disk or S3-compatible storage under a per-tenant prefix.

---

## 2. Core A: tenancy, identity and access

```mermaid
erDiagram
    tenants {
        ulid id PK
        string slug UK
        string name
        string status
        char2 country_code
        string default_locale
        char3 base_currency
        string timezone
        string region
        string isolation_mode
        string edition
        datetime created_at
    }
    tenant_domains {
        ulid id PK
        ulid tenant_id FK
        string host UK
        string kind
        bool is_primary
        string tls_status
        datetime verified_at
    }
    brand_profiles {
        ulid id PK
        ulid tenant_id FK
        string product_name
        ulid logo_file_id
        ulid favicon_file_id
        json tokens
        string email_sender_name
        string email_sender_domain
        bool show_powered_by
        bool logo_light
    }
    users {
        ulid id PK
        ulid tenant_id FK
        string email_normalized
        string display_name
        string user_type
        string status
        string locale
        string format_locale
        string timezone
        string password_hash
        int session_version
        bool is_contractor
        bool is_exempt
        datetime last_login_at
        datetime anonymized_at
        datetime deleted_at
    }
    user_invitations {
        ulid id PK
        ulid tenant_id FK
        string email_normalized
        ulid role_id FK
        json project_assignments
        hash token_hash UK
        datetime expires_at
        datetime accepted_at
    }
    auth_factors {
        ulid id PK
        ulid tenant_id FK
        ulid user_id FK
        string kind
        enc secret
        datetime confirmed_at
        datetime last_used_at
    }
    passkeys {
        ulid id PK
        ulid tenant_id FK
        ulid user_id FK
        string name
        string address
        text credential_id
        hash credential_hash
        json credential
        datetime last_used_at
    }
    sso_providers {
        ulid id PK
        ulid tenant_id FK
        string protocol
        string name
        enc config
        bool enforce
        bool jit_provisioning
    }
    user_identities {
        ulid id PK
        ulid tenant_id FK
        ulid user_id FK
        ulid sso_provider_id FK
        string subject
    }
    user_sessions {
        string id PK
        ulid tenant_id FK
        ulid user_id FK
        string device_label
        string ip_hash
        datetime last_activity_at
        datetime reauthenticated_at
    }
    roles {
        ulid id PK
        ulid tenant_id FK
        string key
        string name_string
        string name "own role: as the company wrote it"
        string description
        string template_key
        bool is_system
        string licensed_user_type
    }
    role_translations {
        ulid id PK
        ulid role_id FK
        string locale
        string name
        text description
    }
    permissions {
        string key PK
        string module_key
        string risk_level
        string description_string
    }
    role_permissions {
        ulid role_id PK
        string permission_key PK
    }
    user_roles {
        ulid user_id PK
        ulid role_id PK
        ulid tenant_id FK
    }
    field_permissions {
        ulid id PK
        ulid tenant_id FK
        ulid role_id FK
        string entity_type
        string field
        string access
    }
    project_roles {
        ulid id PK
        ulid tenant_id FK
        string key
        string name_string
        bool is_system
    }
    project_role_translations {
        ulid id PK
        ulid project_role_id FK
        string locale
        string name
    }
    project_role_permissions {
        ulid project_role_id PK
        string permission_key PK
    }
    user_groups {
        ulid id PK
        ulid tenant_id FK
        string name
        ulid lead_user_id FK
        string external_ref
    }
    user_group_members {
        ulid user_group_id PK
        ulid user_id PK
    }

    tenants ||--o{ tenant_domains : "served at"
    tenants ||--o| brand_profiles : "branded by"
    tenants ||--o{ users : owns
    tenants ||--o{ roles : defines
    tenants ||--o{ project_roles : defines
    tenants ||--o{ sso_providers : configures
    tenants ||--o{ user_invitations : issues
    users ||--o{ auth_factors : has
    users ||--o{ passkeys : has
    users ||--o{ user_identities : "linked to"
    sso_providers ||--o{ user_identities : authenticates
    users ||--o{ user_sessions : opens
    users ||--o{ user_roles : holds
    roles ||--o{ user_roles : "granted via"
    roles ||--o{ role_permissions : bundles
    permissions ||--o{ role_permissions : "part of"
    roles ||--o{ role_translations : "named in"
    roles ||--o{ field_permissions : restricts
    project_roles ||--o{ project_role_translations : "named in"
    project_roles ||--o{ project_role_permissions : bundles
    permissions ||--o{ project_role_permissions : "part of"
    user_groups ||--o{ user_group_members : contains
    users ||--o{ user_group_members : "member of"
```

| Table | Key constraints and indexes | First release |
|---|---|---|
| tenants | Instance-scoped. `slug` unique; `region` and `isolation_mode` (shared, dedicated_db) drive routing (ADR-0006). | 0.9 |
| tenant_domains | Instance-scoped lookup table (host to tenant) with `tenant_id`. `host` unique across the instance; `kind` = random, alias, custom. | 0.9 |
| brand_profiles | Layered: `tenant_id` NULL = instance brand. Unique `(tenant_id)`. 0.9 stores tenant profiles only; the instance brand comes from `config/brand.php`. `tokens` is `primary_color` (#rrggbb) for now; the favicon follows (S-0911). | 0.9 |
| users | Unique `(tenant_id, email_normalized)`; index `(tenant_id, status, user_type)` for license counting. `user_type` = full, light, portal, service. Soft delete plus anonymization. `session_version` (S-0903) moves on when other sessions are signed out or the password is changed or reset; sessions of an older version end. `deactivated_at` (BL-033) is set for a leaver: no sign-in, sessions, API tokens and shared links end, not counted for the license; null again on reactivation. | 0.9 |
| auth_factors | `kind` = totp, recovery_codes. Secrets encrypted. | 0.9 |
| passkeys | Unique `(tenant_id, credential_hash)`; `address` is the host the passkey was made at and the only one it opens; `credential` holds the public key and the counter (S-1802). | 0.26 |
| sso_providers, user_identities | Unique `(sso_provider_id, subject)`. OIDC in 0.9 data model, UI in 1.0; SAML and SCIM Enterprise. | 1.0 |
| roles, role_translations | Unique `(tenant_id, key)`; unique `(role_id, locale)`. Role templates seeded per tenant. | 0.9 |
| permissions | Instance-scoped, synced from `module.json` on module install. | 0.9 |
| field_permissions | Unique `(role_id, entity_type, field)`. Default for financial fields: hidden. | 0.9 |
| project_roles | Used by `project_members` (Projects). | 0.9 |
| user_groups | Teams and departments; used by absences, queues, approvals. `external_ref` for SCIM groups. | 0.9 |

---

## 3. Core B: platform services

```mermaid
erDiagram
    modules {
        string key PK
        string version
        string edition
        string source
        string signature_status
        json manifest
        datetime installed_at
    }
    tenant_modules {
        ulid id PK
        ulid tenant_id FK
        string module_key FK
        bool enabled
        json approved_capabilities
        datetime enabled_at
        ulid enabled_by
    }
    feature_flags {
        string key PK
        string module_key FK
        string default_state
        json rollout
        datetime expires_at
    }
    feature_flag_overrides {
        ulid id PK
        ulid tenant_id FK
        string flag_key FK
        ulid user_id
        string state
    }
    settings {
        ulid id PK
        ulid tenant_id FK
        string scope_type
        ulid scope_id
        string key
        json value
        int lock_version
    }
    language_packs {
        string locale PK
        string version
        int completeness_pct
        string direction
        datetime installed_at
    }
    tenant_languages {
        ulid id PK
        ulid tenant_id FK
        string locale
        string name
        string direction
        string based_on
        bool is_custom
        bool is_active
        int revision
        ulid changed_by
    }
    string_overrides {
        ulid id PK
        string scope
        ulid tenant_id FK
        string locale
        string identifier
        text value
        hash source_hash
        bool needs_review
        ulid updated_by
    }
    audit_chain_heads {
        ulid tenant_id PK
        bigint last_seq
        hash last_hash
    }
    audit_log {
        bigint id PK
        ulid tenant_id FK
        bigint seq
        datetime occurred_at
        string actor_type
        ulid actor_id
        string action
        string subject_type
        ulid subject_id
        json changes
        string ip_address
        ulid correlation_id
        hash prev_hash
        hash hash
    }
    audit_checkpoints {
        ulid id PK
        ulid tenant_id FK
        bigint seq
        hash hash
        text signature
        datetime created_at
    }
    outbox_events {
        ulid id PK
        ulid tenant_id FK
        string event_name
        int schema_version
        string aggregate_type
        ulid aggregate_id
        json payload
        ulid causation_id
        int causation_depth
        datetime occurred_at
        datetime dispatched_at
    }
    notifications {
        ulid id PK
        ulid tenant_id FK
        ulid user_id FK
        string type
        string subject_type
        ulid subject_id
        json data
        datetime read_at
        datetime emailed_at
    }
    notification_preferences {
        ulid id PK
        ulid tenant_id FK
        ulid user_id FK
        string type
        string channel
        string frequency
    }

    modules ||--o{ tenant_modules : "enabled per tenant"
    modules ||--o{ feature_flags : declares
    feature_flags ||--o{ feature_flag_overrides : "overridden by"
    language_packs ||--o{ string_overrides : "customized by"
    tenants ||--o{ tenant_languages : "offers"
    audit_chain_heads ||--o{ audit_log : chains
    audit_log ||--o{ audit_checkpoints : "anchored by"
    notification_preferences }o--o{ notifications : governs
```

| Table | Key constraints and indexes | First release |
|---|---|---|
| modules | Instance-scoped registry. `signature_status` = verified, unsigned, invalid. | 0.9 |
| tenant_modules | Unique `(tenant_id, module_key)`. Disabling keeps data. | 0.9 |
| feature_flags, feature_flag_overrides | Flags instance-scoped; overrides layered (tenant or user). | 0.9 |
| settings | Layered. Unique `(tenant_id, scope_type, scope_id, key)`; `scope_type` = tenant, user, project, module. Values validated against the module settings schema. `scope_id` is an empty string for tenant scope (not null, so the unique key holds on every database); only values that differ from the schema default are stored (S-0912). | 0.9 |
| language_packs | Instance-scoped. | 0.9 |
| tenant_languages | Tenant-owned. A row only where the tenant differs from the shipped languages: a deactivated language (`is_active` false) or its own language copied from `based_on` (`is_custom`). Unique `(tenant_id, locale)`; `revision` increments with every change to the language's strings and is part of the browser bundle version (S-0921). | 0.9 |
| string_overrides | Layered (`scope` = instance or tenant, ADR-0005). Unique `(scope, tenant_id, locale, identifier)`; `source_hash` flags overrides whose English source changed after an update. Legal notice strings need a dedicated permission to override. | 0.9 |
| audit_log | Unique `(tenant_id, seq)`; index `(tenant_id, subject_type, subject_id)`, `(tenant_id, actor_id, occurred_at)`. Append-only. | 0.9 |
| audit_chain_heads, audit_checkpoints | One head per tenant; checkpoint daily and on demand. | 0.9 |
| outbox_events | Index `(dispatched_at, occurred_at)`; written in the same transaction as the change; dispatcher marks delivered. Retention 30 days after dispatch. | 0.9 |
| notifications | Index `(tenant_id, user_id, read_at)`. Digest mode via `frequency`. | 0.9 |

---

## 4. Core C: files, documents, sharing and integration

```mermaid
erDiagram
    files {
        ulid id PK
        ulid tenant_id FK
        string disk
        string storage_key
        string original_name
        string mime_type
        bigint size_bytes
        hash sha256
        string scan_status
        string context
        date retain_until
        ulid uploaded_by
    }
    file_attachments {
        ulid id PK
        ulid tenant_id FK
        ulid file_id FK
        string attachable_type
        ulid attachable_id
        string purpose
        int sort_order
    }
    document_templates {
        ulid id PK
        ulid tenant_id FK
        string kind
        string engine
        string locale
        string name
        ulid file_id FK
        int version_no
        bool is_default
    }
    document_template_assignments {
        ulid id PK
        ulid tenant_id FK
        ulid document_template_id FK
        string kind
        ulid company_id
        string locale
        int priority
    }
    text_blocks {
        ulid id PK
        ulid tenant_id FK
        string key
        string usage
        bool is_active
    }
    text_block_translations {
        ulid id PK
        ulid text_block_id FK
        string locale
        string title
        text body
    }
    document_deliveries {
        ulid id PK
        ulid tenant_id FK
        string document_type
        ulid document_id
        string channel
        string recipient
        string status
        string provider_message_id
        datetime sent_at
    }
    shared_links {
        ulid id PK
        ulid tenant_id FK
        hash token_hash UK
        string purpose
        string subject_type
        ulid subject_id
        string password_hash
        int max_uses
        datetime expires_at
        datetime revoked_at
    }
    shared_link_accesses {
        bigint id PK
        ulid tenant_id FK
        ulid shared_link_id FK
        datetime accessed_at
        string ip_address
        string action
    }
    api_tokens {
        ulid id PK
        ulid tenant_id FK
        ulid user_id FK
        string name
        hash token_hash UK
        json scopes
        datetime last_used_at
        datetime expires_at
        datetime revoked_at
    }
    oauth_clients {
        ulid id PK
        ulid tenant_id FK
        string name
        string client_type
        hash secret_hash
        json redirect_uris
        json allowed_scopes
        int rate_limit_per_minute
        bool is_first_party
    }
    oauth_grants {
        ulid id PK
        ulid tenant_id FK
        ulid oauth_client_id FK
        ulid user_id FK
        json scopes
        hash access_token_hash
        hash refresh_token_hash
        datetime expires_at
        datetime revoked_at
    }
    webhooks {
        ulid id PK
        ulid tenant_id FK
        ulid oauth_client_id FK
        string url
        json event_names
        enc signing_secret
        bool active
        int failure_count
    }
    webhook_deliveries {
        bigint id PK
        ulid tenant_id FK
        ulid webhook_id FK
        ulid outbox_event_id
        int attempt
        int response_status
        string status
        datetime next_attempt_at
    }
    saved_views {
        ulid id PK
        ulid tenant_id FK
        ulid owner_id
        string list
        string name
        json address
        bool shared
    }
    saved_view_tiles {
        ulid id PK
        ulid tenant_id FK
        ulid view_id FK
        ulid user_id FK
    }
    idempotency_keys {
        ulid id PK
        ulid tenant_id FK
        ulid user_id
        string key
        hash request_hash
        int response_status
        ulid resource_id
        datetime expires_at
    }

    files ||--o{ file_attachments : "attached as"
    files ||--o{ document_templates : "template file"
    document_templates ||--o{ document_template_assignments : "assigned by"
    text_blocks ||--o{ text_block_translations : "translated in"
    shared_links ||--o{ shared_link_accesses : logs
    oauth_clients ||--o{ oauth_grants : issues
    oauth_clients ||--o{ webhooks : registers
    webhooks ||--o{ webhook_deliveries : attempts
```

| Table | Key constraints and indexes | First release |
|---|---|---|
| files | Index `(tenant_id, sha256)` for deduplication; `scan_status` = pending, clean, infected, skipped, unscanned (the scanner could not judge this one file; the rescan goes on without it), missing (the stored bytes were not found by the rescan). Storage key under `tenants/{tenant_id}/`, random, without file name ending. `context` names the upload rules used (`config/uploads.php`, S-0909). Downloads only through signed URLs. | 0.9 |
| file_attachments | Index `(tenant_id, attachable_type, attachable_id)`. | 0.9 |
| document_templates | Layered (instance defaults). `kind` = service_report, quote, invoice, credit_note, dunning, email, costing_sheet. `engine` = docx, html. | 0.9 |
| document_template_assignments | Resolution: company plus locale, then locale, then default, by `priority`. | 0.9 |
| text_blocks | Used by quotes, invoices, emails. | 0.10 |
| document_deliveries | Index `(tenant_id, document_type, document_id)`. | 0.9 |
| shared_links | Token at least 128 bits, only the hash is stored. Default expiry 30 days. `purpose` = report_signoff, quote_acceptance, roadmap, portal_invite, download, csat. | 0.9 |
| second_looks | Questions to a second person before a quote or an invoice goes out (S-1890, S-1891): `record_type`, `record_id`, `action` (send, finalize, cancel, credit), `version` of a quote, `mark` (hash of what was shown), amount, `status` (open, approved, refused, replaced), who asked and answered, `used_at`. `details` and `reason` are encrypted. A yes counts once. | 0.33 |
| api_tokens | Personal access tokens with scopes. 0.9 uses the token library's column names: `token` (SHA-256 of the secret, unique), `abilities` (scopes), `tokenable` (the user); revoking deletes the row (audited), so there is no `revoked_at` (S-0913). | 0.9 |
| oauth_clients, oauth_grants | Apps, ecosystem plugins, MCP clients. | 1.0 |
| webhooks, webhook_deliveries | HMAC-signed; SSRF-checked target; exponential retry; disabled after repeated failure. | 1.0 |
| saved_views, saved_view_tiles | `list` = invoices, quotes, portfolio or `board:<project id>`; unique `(tenant_id, owner_id, list, name)`. `address` holds filters, order and groups as the address of the list takes them and is checked by the rules of the list each time the view is opened. A tile puts a view on the dashboard of one person (S-1808, S-1809). | 0.26 |
| idempotency_keys | Unique `(tenant_id, user_id, key)`. Used by the API and by PWA offline sync. | 0.9 |

---

### Added in 0.26

| Table | What | Story |
|---|---|---|
| users | `skills`, `languages` (lists of words, part of the personal export, emptied when a person is anonymised), `compact` (the display of the person on every device). | S-1813, S-1816 |
| departments | `name` (unique per tenant), `lead_id`; `users.department_id` puts a person into one at most. Kept in place of `user_groups` for this: a person has one department, and it gives no right but one: its lead may see the utilization of the team (S-2036). Deleting one empties the column. | S-1855 |
| department_stays | Since when a person is in which department, or in none: `user_id`, `department_id` (nullable, without a foreign key, as one that was deleted stays for the months before), `valid_from`; unique `(tenant_id, user_id, valid_from)`. Only `Departments::move()` writes it; the utilization of teams reads it (S-2036). | 0.34 |
| brand_profiles | `logo_light`: a light ground behind the logo on the dark sidebar. | S-1820 |
| project_checks | The points to settle before a project starts, in order, with who settled them and when. `projects.checks_closed_at` closes the list. | S-1805 |
| project_fields, project_field_values | `object` = project, work_package or contract; a value belongs to exactly one of the three (`project_id`, `work_package_id`, `contract_id`). | S-1811, S-1812 |
| invoice_deliveries | `delivered_on` and `reference`: an invoice handed over in the portal of the client or on paper. | S-1803 |

## 5. CRM

```mermaid
erDiagram
    companies {
        ulid id PK
        string number
        string name
        string legal_name
        string kind
        string status
        string document_locale
        char3 currency
        ulid payment_term_id FK
        ulid price_list_id FK
        ulid account_owner_id
        string einvoice_format
        string delivery_channel
        string leitweg_id
        datetime deleted_at
    }
    company_tax_profiles {
        ulid id PK
        ulid company_id FK
        string tax_status
        char2 country_code
        string vat_id
        string vat_id_status
        string tax_number
        string region_code
        date valid_from
        date valid_to
    }
    vat_id_validations {
        ulid id PK
        ulid company_id FK
        string vat_id
        string own_vat_id
        string register
        boolean qualified
        boolean valid
        json about
        json told
        string reference
        ulid checked_by FK
        datetime checked_at
        text answer
        string answer_hash
    }
    tax_exemption_certificates {
        ulid id PK
        ulid company_id FK
        string jurisdiction_code
        string certificate_no
        ulid file_id
        date valid_from
        date valid_to
    }
    company_sites {
        ulid id PK
        ulid company_id FK
        string name
        ulid address_id FK
        datetime deleted_at
    }
    addresses {
        ulid id PK
        string owner_type
        ulid owner_id
        string kind
        string line1
        string line2
        string city
        string region
        string postal_code
        char2 country_code
    }
    contacts {
        ulid id PK
        ulid company_id FK
        string first_name
        string last_name
        string email_normalized
        string phone
        string position
        string locale
        ulid portal_user_id
        datetime anonymized_at
        datetime deleted_at
    }
    payment_terms {
        ulid id PK
        string key
        int net_days
        int discount_days
        int discount_ppm
        string name_string
    }
    payment_term_translations {
        ulid id PK
        ulid payment_term_id FK
        string locale
        string name
        text document_text
    }
    price_lists {
        ulid id PK
        string name
        ulid company_id FK
        char3 currency
        date valid_from
        date valid_to
        bool is_default
    }
    price_list_items {
        ulid id PK
        ulid price_list_id FK
        string item_type
        string sku
        string unit
        decimal unit_price
        decimal unit_cost
    }
    price_list_item_translations {
        ulid id PK
        ulid price_list_item_id FK
        string locale
        string name
        text description
    }
    crm_activities {
        ulid id PK
        ulid company_id FK
        string subject_type
        ulid subject_id
        string kind
        datetime occurred_at
    }

    companies ||--o{ company_tax_profiles : "taxed as"
    companies ||--o{ vat_id_validations : "checked by"
    companies ||--o{ tax_exemption_certificates : holds
    companies ||--o{ company_sites : operates
    companies ||--o{ contacts : employs
    company_sites ||--o| addresses : "located at"
    companies ||--o{ addresses : "billed at"
    payment_terms ||--o{ companies : "default for"
    payment_terms ||--o{ payment_term_translations : "translated in"
    price_lists ||--o{ price_list_items : contains
    price_list_items ||--o{ price_list_item_translations : "translated in"
    companies ||--o{ price_lists : "priced by"
    companies ||--o{ crm_activities : "timeline of"
```

| Table | Key constraints and indexes | First release |
|---|---|---|
| companies | Unique `(tenant_id, number)`; index `(tenant_id, name)`. `kind` = customer, supplier, partner, prospect. `leitweg_id` is the routing ID for public-sector e-invoices (ADR-0008), overridable on the contract and copied to the invoice as buyer reference (BT-10). `einvoice_format` = pdf, zugferd, xrechnung_ubl, xrechnung_cii. | 0.9 |
| company_tax_profiles | Validity ranges, no overlap per company (domain check). `tax_status` = domestic, eu_business, non_eu_business, private, exempt, public_sector (ADR-0004). Invoices snapshot the profile, so later changes never alter issued documents. | 0.9 |
| vat_id_validations | Unchangeable answers of public registers about the VAT number of a client (S-1799). | 0.25 |
| tax_exemption_certificates | US sales tax exemption. | 1.0 |
| addresses | Index `(tenant_id, owner_type, owner_id, kind)`. Address format per country rendered by locale data. | 0.9 |
| contacts | Unique `(tenant_id, company_id, email_normalized)` when email present. `portal_user_id` soft link to `users` with `user_type` portal. | 0.9 |
| payment_terms | System terms (Net 15/30/45/60, due on receipt) use `name_string`. | 0.9 |
| price_lists, price_list_items | Hourly rates are not here: they live in `rate_rules` with `price_list_id`. Items cover fixed items, materials and licenses. | 0.9 (hourly), 0.10 (items for quotes) |
| crm_activities | Projection rebuilt from domain events; never authoritative. | 0.9 |

---

## 6. Projects

```mermaid
erDiagram
    projects {
        ulid id PK
        string key
        string number
        string name
        ulid company_id FK
        ulid project_lead_id
        string status
        string project_type
        string billing_model
        date start_date
        date end_date
        int budget_minutes
        bigint budget_minor
        char3 currency
        string health
        ulid template_id FK
        ulid business_calendar_id
        datetime deleted_at
    }
    project_members {
        ulid id PK
        ulid project_id FK
        ulid user_id
        ulid project_role_id
        date joined_on
        date left_on
        boolean added_in_project
    }
    contracts {
        ulid id PK
        ulid project_id FK
        ulid company_id
        ulid parent_contract_id FK
        string number
        string contract_type
        string status
        date start_date
        date end_date
        int budget_minutes
        bigint budget_minor
        char3 currency
        json budget_warnings
        int rounding_minutes
        int minimum_minutes
        string leitweg_id
        ulid signed_file_id
    }
    contract_role_quotas {
        ulid id PK
        ulid contract_id FK
        ulid job_role_id
        string period
        int quota_minutes
        json told
    }
    contract_budget_alerts {
        ulid id PK
        ulid contract_id FK
        string budget
        int threshold_pct
        datetime created_at
    }
    client_roundings {
        ulid id PK
        ulid company_id FK
        int rounding_minutes
        int minimum_minutes
    }
    service_categories {
        ulid id PK
        string key
        string name
        json names
        bool hidden
        string rate_class
        int sort_order
    }
    service_category_translations {
        ulid id PK
        ulid service_category_id FK
        string locale
        string name
    }
    work_packages {
        ulid id PK
        ulid project_id FK
        ulid parent_id FK
        ulid contract_id FK
        string wbs_code
        string path
        int depth
        int sort_order
        string name
        ulid owner_id
        string status
        int planned_minutes
        bigint planned_cost_minor
        date start_date
        date end_date
        int percent_complete
        bool billable
        ulid service_category_id FK
        string scheduling_mode
        datetime deleted_at
    }
    work_package_assignees {
        ulid work_package_id PK
        ulid user_id PK
        int planned_minutes
    }
    milestones {
        ulid id PK
        ulid project_id FK
        ulid work_package_id FK
        string name
        date due_date
        string status
        bool billing_relevant
    }
    plan_dependencies {
        ulid id PK
        ulid project_id FK
        string predecessor
        string successor
        string kind
        int lag_days
    }
    baselines {
        ulid id PK
        ulid project_id FK
        string name
        datetime captured_at
        ulid captured_by
    }
    baseline_items {
        ulid id PK
        ulid baseline_id FK
        string item_type
        ulid item_id
        date start_date
        date end_date
        int planned_minutes
        bigint planned_cost_minor
    }
    resource_assignments {
        ulid id PK
        ulid work_package_id FK
        ulid user_id
        date period_start
        date period_end
        int planned_minutes
    }
    project_templates {
        ulid id PK
        json payload
    }
    checklists {
        ulid id PK
        string owner_type
        ulid owner_id
        string kind
        string title_string
    }
    checklist_items {
        ulid id PK
        ulid checklist_id FK
        string key
        int sort_order
        datetime completed_at
        ulid completed_by
        datetime skipped_at
    }

    projects ||--o{ project_members : staffs
    projects ||--o{ contracts : "governed by"
    contracts ||--o{ contracts : "call-off of"
    contracts ||--o{ contract_role_quotas : limits
    contracts ||--o{ contract_budget_alerts : raises
    projects ||--o{ work_packages : structures
    work_packages ||--o{ work_packages : "parent of"
    contracts ||--o{ work_packages : funds
    service_categories ||--o{ work_packages : classifies
    work_packages ||--o{ work_package_assignees : "assigned to"
    projects ||--o{ milestones : marks
    projects ||--o{ plan_dependencies : sequences
    projects ||--o{ baselines : snapshots
    baselines ||--o{ baseline_items : contains
    work_packages ||--o{ resource_assignments : "resourced by"
    project_templates ||--o{ projects : instantiates
    checklists ||--o{ checklist_items : contains
```

| Table | Key constraints and indexes | First release |
|---|---|---|
| projects | Unique `(tenant_id, key)`, unique `(tenant_id, number)`; index `(tenant_id, company_id, status)`. `billing_model` = time_and_material, fixed_price, retainer, hour_package, mixed, internal. | 0.9 |
| project_members | Unique `(project_id, user_id, project_role_id)`. | 0.9 |
| contracts | Unique `(tenant_id, number)`. `contract_type` = framework, call_off, time_and_material, fixed_price, hour_package, retainer, maintenance. Default thresholds 70/90/100. | 0.9 |
| client_roundings | Unique `(tenant_id, company_id)`; null is as the company, whose rule is a setting (`projects.rounding_minutes`, `projects.minimum_minutes`). On `contracts` null is as the client. The rule that counted is frozen on `time_entries` at the first approval (S-1836). Always rounded up. | 0.27 |
| time_entry_changes | Minutes that came to or went from a day after it was over: `project_id`, `cell`, `place`, `work_date`, `minutes`, `entered_at`, `changed_at`. `cell` is a hash of person, work package, day and job role, `place` the same without the job role (S-2041, null in older rows), by which changes are added up: they name nobody, but who knows the ids can work it out, so the rows count as personal data. No text and no reason. Goes with the project and with the data reset (S-1848). | 0.28 |
| utilization_targets | Unique `(tenant_id, scope)`; `scope` is the id of a department or `company`. `percent` is the target of the share of hours for customers, 1 to 100; no row means no target (S-2036). | 0.34 |
| controlling_dashboards | Dashboards a person put together: `owner_id`, `name`, `cards` as JSON (id, figure, form, size, rows, filter, period). No value is kept: every card is counted for who looks. Checked against the list of figures on saving and again on reading (S-2048). | 0.34 |
| controlling_dashboard_uses | Unique `(tenant_id, user_id, dashboard_id)`; the dashboards a person has beside the start page, `first` opens in place of it. Goes with the dashboard and the person (S-2048). | 0.34 |
| controlling_schedules | A report by mail at fixed times (S-1924): report, filter, period, file, when. `at_time` is the time of the company, `next_at` UTC and null while it stands still. No figure. | 0.34 |
| controlling_schedule_people | Who gets it; unique per schedule and person. Only accounts of the company. | 0.34 |
| controlling_deliveries | One report for one person at one time: unique `(tenant_id, schedule_id, user_id, due_at)`, status `queued`, `sent`, `empty`, `left_out`, `failed`; kept 90 days. | 0.34 |
| controlling_dashboard_shares | Who may look at a dashboard besides its owner: `user_id`, `department_id`, or neither for everybody of the company. Asked at every look; goes with the dashboard, the person and the department (S-1922). | 0.34 |
| service_categories | Unique `(tenant_id, key)`; a row only once the company changed the list, what ships is in the code. `rate_class` goes to the invoice lines made from time. | 0.27 |
| contract_role_quotas | Unique `(tenant_id, contract_id, job_role_id, period)`; without a job role the hours of the whole contract for a month or quarter (S-1908), of which `RoleQuotas::put()` keeps one each; `period` = month, quarter, term. `told` = first day of a period to the highest percentage told for it. The job role is kept while a row names it (S-1841). | 0.28 |
| contract_budget_alerts | Unique `(tenant_id, contract_id, budget, threshold_pct)`, `budget` = hours, money (notices), hours_rules, money_rules (automation): each alert fires once. | 0.9 |
| work_packages | Materialized path (`path` = zero-padded sort keys) plus `parent_id`; index `(tenant_id, project_id, path)`. `wbs_code` (1, 1.1, 1.1.2) recomputed on move. Portable tree without recursive CTE dependency. `scheduling_mode` = manual, auto. | 0.9 |
| milestones | | 0.9 (list), 1.0 (Gantt) |
| plan_dependencies | Unique `(tenant_id, project_id, predecessor, successor)`, both as `type:id` (package, milestone, issue; no foreign key, what is gone is left out); cycle check in the domain. FS, SS, FF, SF with lead/lag in calendar days, as a plan knows days and no hours. Nothing is moved by a dependency before 1.2; one that does not hold is marked. | 1.0 |
| baselines, baseline_items | Immutable once captured. | 1.2 |
| planning_allocations, planning_days | Built 30.12.2026 (S-1926): hours of a person on a work package from a first to a last day, in all (`minutes`) or as entered for each week (`minutes_per_week`), tentative or confirmed, with the minutes of each day as they were spread when somebody saved them. Nothing moves them later. `user_id` is null when the account was deleted, `left_on` keeps the last day then; hours after a person left are counted as open when they are read, evenly over the working days of the company. `lock_version` refuses a change of what somebody else changed meanwhile. Unique `(tenant_id, allocation_id, day)`; index `(tenant_id, project_id, end_date)`, `(tenant_id, user_id, end_date)`, `(tenant_id, day)`. | 0.34 |
| project_templates | Templates of the company only; the shipped ones are JSON files in `modules/Projects/resources/templates`. `payload` = format 1: name and description (a text, or texts by language), packages, milestones, dependencies, days counted in working days, and a part per module (tasks and board, rules). Portable as a file; read with care when a project is made, never trusted. A project does not point back to its template. | 1.0 |
| checklists | `owner_type` = tenant (getting started), project (kickoff), user (welcome). | 0.9 |

---

## 7. Time

```mermaid
erDiagram
    time_entries {
        ulid id PK
        ulid user_id
        date work_date
        int duration_minutes
        int billable_minutes
        datetime started_at
        datetime ended_at
        ulid project_id
        ulid contract_id
        ulid work_package_id
        ulid issue_id
        ulid service_category_id
        ulid job_role_id
        text description
        bool billable
        string status
        string entry_kind
        ulid corrects_entry_id FK
        ulid timesheet_period_id FK
        string source
        ulid client_uuid
        string billing_status
        int lock_version
        datetime locked_at
    }
    timers {
        ulid id PK
        ulid user_id
        ulid job_role_id
        datetime started_at
        datetime paused_at
        int accumulated_minutes
        ulid work_package_id
        ulid issue_id
        text description
    }
    timesheet_periods {
        ulid id PK
        ulid user_id
        string period_type
        date start_date
        date end_date
        string status
        int total_minutes
        datetime submitted_at
        int lock_version
    }
    timesheet_approvals {
        ulid id PK
        ulid timesheet_period_id FK
        ulid project_id
        ulid approver_id
        int step_no
        string decision
        text comment
        datetime decided_at
        ulid approval_request_id
    }
    period_locks {
        ulid id PK
        string period_key
        string scope_type
        ulid scope_id
        datetime locked_at
        ulid locked_by
        datetime unlocked_at
        text unlock_reason
    }
    time_correction_requests {
        ulid id PK
        ulid time_entry_id FK
        ulid correction_entry_id FK
        ulid requested_by
        text reason
        string status
        ulid decided_by
        datetime decided_at
    }
    recurring_booking_rules {
        ulid id PK
        ulid project_id
        ulid work_package_id
        int duration_minutes
        string recurrence
        string participant_scope
        text description
        date valid_from
        date valid_to
    }
    recurring_booking_proposals {
        ulid id PK
        ulid recurring_booking_rule_id FK
        ulid user_id
        date work_date
        string status
        ulid time_entry_id FK
    }
    booking_rules {
        ulid id PK
        string scope_type
        ulid scope_id
        string rule_key
        json config
    }
    expense_rates {
        ulid id PK
        string type
        string name
        decimal rate
        char3 currency
        date valid_from
        date valid_to
    }
    expenses {
        ulid id PK
        ulid user_id
        ulid project_id
        string type
        date spent_on
        string description
        decimal quantity
        ulid rate_id FK
        decimal unit_rate
        bigint amount_minor
        bigint tax_minor
        char3 currency
        bool rebillable
        ulid receipt_id
        string status
        datetime submitted_at
        ulid decided_by
        datetime decided_at
        datetime approved_at
        string reject_reason
    }
    working_time_models {
        ulid id PK
        string name
        int weekly_minutes
        string overtime_rule
    }
    working_time_model_days {
        ulid id PK
        ulid working_time_model_id FK
        int weekday
        int target_minutes
    }
    user_working_time_models {
        ulid id PK
        ulid user_id
        ulid working_time_model_id FK
        date valid_from
        date valid_to
    }
    time_account_balances {
        ulid id PK
        ulid user_id
        string period_key
        int target_minutes
        int actual_minutes
        int absence_minutes
        int balance_minutes
    }

    time_entries ||--o{ time_entries : "corrected by"
    timesheet_periods ||--o{ time_entries : groups
    timesheet_periods ||--o{ timesheet_approvals : "decided in"
    time_entries ||--o{ time_correction_requests : "subject of"
    recurring_booking_rules ||--o{ recurring_booking_proposals : proposes
    recurring_booking_proposals |o--o| time_entries : "confirmed as"
    expense_rates |o--o{ expenses : "counted at"
    working_time_models ||--o{ working_time_model_days : defines
    working_time_models ||--o{ user_working_time_models : "assigned via"
```

| Table | Key constraints and indexes | First release |
|---|---|---|
| time_entries | Index `(tenant_id, user_id, work_date)`, `(tenant_id, work_package_id, work_date)`, `(tenant_id, contract_id, work_date)`, `(tenant_id, project_id, status)`. Unique `(tenant_id, client_uuid)` for offline idempotency. `status` = draft, submitted, approved, rejected. `entry_kind` = regular, correction, reversal. `source` = manual, timer, recurring, import, api, ai_suggestion. `billing_status` = unbilled, reported, invoiced, written_off. `issue_id` is a soft reference (Work module, 1.0). After approval only `billing_status` changes. | 0.9 |
| timers | Unique `(tenant_id, user_id)`: one running timer per user. | 0.9 |
| timesheet_periods | Unique `(tenant_id, user_id, period_type, start_date)`. | 0.9 |
| timesheet_approvals | One row per approver decision (per project lead, optional customer sign-off). `approval_request_id` soft link to the engine from 1.0 (ADR-0007). | 0.9 |
| period_locks | Unique `(tenant_id, period_key, scope_type, scope_id)`; `period_key` = `YYYY-MM`. Unlock is audited and never edits approved entries. | 0.9 |
| time_correction_requests | A correction creates a reversal and a new correction entry; original stays unchanged. | 0.9 |
| recurring_bookings, recurring_booking_answers | Built in 0.13 in place of the rules and proposals in the diagram: a rule of one person with days of the week as bits (Monday 1), minutes, validity and, since 0.18, the job role it books in (`job_role_id`, null: the main one). Proposals are computed and not stored; an answer (booked or not) is unique per `(tenant_id, recurring_booking_id, work_date)`, so nothing is booked twice. | 0.13 |
| booking_rules | Mandatory fields, max hours warnings, minimum booking. | 0.9 |
| expenses, expense_rates | The types are fixed in code: mileage and per diem count at a rate, hotel, transport, meals and other take the amount of a receipt. `status` = draft, submitted, approved, rejected; approved ones do not change. `approved_at` is the first approval: from then on the expense and its receipt are never deleted. Which invoice holds an expense is in `invoice_expenses`, not here. | 0.13 |
| undone_expense_payments | A payment of an expense that was taken back, moved here from `expense_payments` with its id, plus who, when and why; append only. Sums, exports and the bank read only `expense_payments` (S-1832). | 0.27 |
| invoice_expenses | Owned by the invoices module. Unique `(tenant_id, active_key)`: one standing invoice per expense, like `invoice_times`. `spent_on` is the day of the expense, for the check against the service period. | 0.13 |
| absence_away_periods | The days between leaving and coming back, one row for each time a person is activated again; no hours to work are counted in them. | 0.24 |
| absence_working_times, absence_time_adjustments | Built in 0.13 in the absences module in place of the models in the diagram: the minutes of each weekday per person from a day on, unique `(tenant_id, user_id, valid_from)`. Adjustments (overtime brought along or paid out) are append-only, the reason is encrypted. | 0.13 |
| time_account_balances | Not stored: target, booked and absent minutes are computed on every view. | later, when a tenant needs it |

---

## 8. Rates

```mermaid
erDiagram
    currencies {
        char3 code PK
        int minor_unit
        string symbol
        bool is_active
    }
    exchange_rates {
        ulid id PK
        char3 from_currency FK
        char3 to_currency FK
        decimal rate
        date rate_date
        string source
        ulid created_by
    }
    job_roles {
        ulid id PK
        string key
        string name_string
        bool is_active
    }
    job_role_translations {
        ulid id PK
        ulid job_role_id FK
        string locale
        string name
    }
    user_job_roles {
        ulid id PK
        ulid user_id
        ulid job_role_id FK
        date valid_from
        date valid_to
    }
    project_job_roles {
        ulid id PK
        ulid tenant_id
        ulid project_id
        ulid user_id
        ulid job_role_id FK
        datetime removed_at
    }
    rate_rules {
        ulid id PK
        int level
        string rate_kind
        ulid work_package_id
        ulid contract_id
        ulid project_id
        ulid company_id
        ulid price_list_id
        ulid user_id
        ulid job_role_id FK
        ulid service_category_id
        decimal rate
        char3 currency FK
        date valid_from
        date valid_to
    }
    surcharge_rules {
        ulid id PK
        string kind
        string calc_mode
        int value_ppm
        bigint amount_minor
        char3 currency
        int window_start_minute
        int window_end_minute
        string scope_type
        ulid scope_id
        date valid_from
        date valid_to
    }
    surcharge_rule_translations {
        ulid id PK
        ulid surcharge_rule_id FK
        string locale
        string name
    }
    time_entry_valuations {
        ulid id PK
        ulid time_entry_id
        string rate_kind
        ulid rate_rule_id FK
        int source_level
        bool is_override
        text override_reason
        decimal rate
        char3 currency
        int minutes_valued
        bigint base_amount_minor
        bigint surcharge_minor
        bigint amount_minor
        decimal fx_rate
        bigint base_currency_amount_minor
        datetime valued_at
        datetime superseded_at
    }
    time_entry_surcharges {
        ulid id PK
        ulid time_entry_valuation_id FK
        ulid surcharge_rule_id FK
        bigint amount_minor
    }

    currencies ||--o{ exchange_rates : "base of"
    currencies ||--o{ rate_rules : "denominates"
    job_roles ||--o{ job_role_translations : "translated in"
    job_roles ||--o{ user_job_roles : "held via"
    job_roles ||--o{ project_job_roles : "held in a project via"
    job_roles ||--o{ rate_rules : prices
    rate_rules ||--o{ time_entry_valuations : "applied in"
    surcharge_rules ||--o{ surcharge_rule_translations : "translated in"
    time_entry_valuations ||--o{ time_entry_surcharges : includes
    surcharge_rules ||--o{ time_entry_surcharges : "applied as"
```

| Table | Key constraints and indexes | First release |
|---|---|---|
| currencies | Instance-scoped, seeded from ISO 4217. | 0.9 |
| exchange_rates | Unique `(tenant_id, from_currency, to_currency, rate_date, source)`. `source` = fixed, manual, `import:<provider>`. BAM/EUR fixed rate 1.95583 seeded with `source` = fixed and not editable (A-10, ADR-0004). | 0.9 |
| job_roles, user_job_roles | The "Role" level of the rate hierarchy (Junior Consultant, Senior IT Project Lead, Technical Architect). Distinct from permission roles. | 0.9 |
| rate_rules | The price list entries of ADR-0004 section 12. `level` 2 to 8 = work package, contract, project, customer, employee, role, tenant default (level 1 = manual rate on the valuation, permission `timesheets.set_rate`). Within a level an entry may be generic or qualified by `user_id` or `job_role_id`. Index `(tenant_id, rate_kind, level, valid_from)` plus one index per scope column. Domain check: no overlapping validity for the same scope and qualifier. Entries used in a snapshot can only be ended, never edited. `rate_kind` = sales, cost. | 0.9 |
| surcharge_rules | Built in 0.13. `kind` = saturday, sunday, holiday (by the day), night, on_call (only with the scope work_package, entries have no clock time). `mode` = percent or amount per hour. `scope` = work_package, project, company, tenant, most specific wins. Applied surcharges are frozen in `time_entry_valuations.surcharges` with `base_rate`; `rate` holds both, so every document rounds as before. No time_entry_surcharges table. | 0.13 |
| time_entry_valuations | The rate snapshot of ADR-0004 (rate, source level, rule, currency, exchange rate) kept as a separate row per entry and rate kind, so sales and cost snapshots and their history do not widen `time_entries`. One active row per `(time_entry_id, rate_kind)`, enforced with the nullable claim key pattern (`active_key`). Unapproved entries are revalued (the row is superseded); the row is frozen on approval and approved, reported or invoiced entries are never revalued, which makes rate changes non-retroactive by construction. `source_level` is shown in the UI as the source of the applied rate. Cost valuations are hidden by field permission. | 0.9 |

---

## 9. Service reports

```mermaid
erDiagram
    report_presets {
        ulid id PK
        string key
        string name_string
        string scope_type
        string default_period
        json columns
        json grouping
        json sorting
        bool show_amounts
        string locale_mode
        ulid document_template_id
        json formats
        bool is_system
    }
    report_preset_translations {
        ulid id PK
        ulid report_preset_id FK
        string locale
        string name
    }
    service_reports {
        ulid id PK
        string number
        ulid report_preset_id FK
        ulid project_id FK
        json project_ids
        int left_out
        string scope_type
        ulid scope_id
        date period_start
        date period_end
        string status
        string document_locale
        ulid current_version_id
        ulid created_by
    }
    service_report_versions {
        ulid id PK
        ulid service_report_id FK
        int version_no
        json snapshot
        hash content_hash
        int total_minutes
        bigint total_amount_minor
        char3 currency
        bool frozen
        datetime approved_at
        ulid approved_by
        ulid supersedes_version_id FK
    }
    service_report_version_entries {
        ulid service_report_version_id PK
        ulid time_entry_id PK
        int minutes
        bigint amount_minor
    }
    service_report_files {
        ulid id PK
        ulid service_report_version_id FK
        string format
        ulid file_id
        hash sha256
        datetime rendered_at
    }
    service_report_signoffs {
        ulid id PK
        ulid service_report_version_id FK
        ulid shared_link_id
        string decision
        string signer_name
        string signer_email
        text comment
        string ip_address
        datetime decided_at
    }
    service_report_batches {
        ulid id PK
        ulid report_preset_id FK
        date period_start
        date period_end
        string status
        ulid zip_file_id
        string delivery
    }
    service_report_batch_items {
        ulid id PK
        ulid service_report_batch_id FK
        ulid service_report_id FK
        string status
        text error
    }
    service_report_schedules {
        ulid id PK
        ulid report_preset_id FK
        string scope_filter
        string cron
        string recipient_mode
        bool active
        datetime last_run_at
    }
    service_report_imports {
        ulid id PK
        ulid file_id
        json column_mapping
        string status
        bool dry_run
        json result_summary
    }
    service_report_import_rows {
        ulid id PK
        ulid service_report_import_id FK
        int row_no
        json source_data
        ulid time_entry_id
        string status
        text error
    }

    service_report_deliveries {
        ulid id PK
        ulid mail_id
        ulid service_report_id FK
        string recipient
        string status
        ulid sent_by FK
    }

    report_looks {
        ulid id PK
        ulid company_id UK
        json look
    }

    service_reports ||--o{ service_report_deliveries : "mailed in"
    report_presets ||--o{ report_preset_translations : "translated in"
    report_presets ||--o{ service_reports : generates
    service_reports ||--o{ service_report_versions : "versioned as"
    service_report_versions ||--o{ service_report_versions : supersedes
    service_report_versions ||--o{ service_report_version_entries : covers
    service_report_versions ||--o{ service_report_files : "rendered as"
    service_report_versions ||--o{ service_report_signoffs : "signed via"
    report_presets ||--o{ service_report_batches : "run in"
    service_report_batches ||--o{ service_report_batch_items : contains
    service_reports ||--o{ service_report_batch_items : "produced by"
    report_presets ||--o{ service_report_schedules : "scheduled by"
    service_report_imports ||--o{ service_report_import_rows : contains
```

Templates for service reports are `document_templates` with `kind` = service_report (Core C); presets reference them and `document_template_assignments` resolve per customer and language.

| Table | Key constraints and indexes | First release |
|---|---|---|
| report_presets | System presets: work package, employee, project with all employees, contract, customer. Default period previous month, default sort by date. | 0.9 |
| service_reports | Unique `(tenant_id, number)`; index `(tenant_id, scope_type, scope_id, period_start)`. `status` = draft, approved, signed_off, invoiced, superseded. | 0.9 |
| service_report_versions | Unique `(service_report_id, version_no)`. Frozen versions are immutable; `snapshot` holds all rows, totals (per role, service category, work package, employee, grand total) and budget consumption as rendered. | 0.9 |
| service_report_version_entries | Traceability from report to time entries; drives `time_entries.billing_status` = reported. | 0.9 |
| service_report_files | One file per format per version (docx, pdf, xlsx, csv). XLSX totals are formulas. | 0.9 |
| service_report_deliveries | One row for each report and address; the rows of one mail share `mail_id`. `status` = queued, sent, failed. The address is replaced after 365 days (S-1837). | 0.28 |
| report_looks | Unique `(tenant_id, company_id)`. What the reports of a customer show, their groups, order and language; no row for the usual look. A report keeps its own look in its frozen content (S-1840). | 0.28 |
| document_looks | Unique `(tenant_id, name)`; `options` has the layout and the choices of the design page. At most 20 for each tenant. `invoices.document_look_id` and `quotes.document_look_id` name the one chosen for a draft without a foreign key: one that was deleted counts as none, and what was issued has its look in the snapshot (S-1853). |
| customer_looks | Unique `(tenant_id, company_id)`; goes with the customer and with the look. |
| report_templates | Unique `(tenant_id, place)`; `place` = customer and language, `-` for all of them. The file is in `files` with the context `report_templates`; a new one for the same place deletes the old one. An approved report keeps its own file, so nothing refers to a template (S-1850). | 0.29 |
| signoff_requests, signoff_events, signoff_deliveries | Built in 0.13 in place of service_report_signoffs in the diagram, owned by the signoff module (`ee/modules/Signoff`), which reads reports only through the contract `ReportDocuments`. One request per report version, unique `(tenant_id, report_id)`; an approved one does not change. Events are append-only evidence: kind, name, time, comment, SHA-256 of the report content, the link, and the IP address (encrypted). | 0.13 |
| service_report_batches | ZIP or email for all reports of a period. | 0.9 |
| service_report_schedules | Month-end generation, sent to project lead for review. | 0.10 |
| service_report_imports | Column mapping wizard, dry run, idempotent re-run per row. | 0.10 |

---

## 10. Quotes

Built in 0.13 (S-0995 to S-0997), smaller than the target model below. Every table carries the tenant in its foreign keys:

| Table | What it holds |
|---|---|
| quotes | Number, title, customer, currency, the project made from it. |
| quote_versions | One version: status (draft, sent, accepted, declined; expired is computed from the last day), last day, discount, texts, net, the sealed content with its SHA-256 hash, and the decision (day, name, note, user or online, and `decided_link_id`, the link it came through). Only a draft changes. |
| quote_lines | Kind (hours, fixed, material, license), role, quantity, price, cost, discount, tax rate class, included, optional or alternative, and whether the customer took it. |
| quote_deliveries | One mail to one address, whether it was sent, and `shared_link_id`, the link in it. |

Acceptance, conversion and discounts are columns, not tables. Sections, text blocks, attachments and the import of a costing follow (backlog BL-079).

Target model:

```mermaid
erDiagram
    quotes {
        ulid id PK
        string number
        ulid company_id
        ulid contact_id
        ulid owner_id
        string status
        ulid current_version_id
        date valid_until
        char3 currency
        string document_locale
        ulid project_id
    }
    quote_versions {
        ulid id PK
        ulid quote_id FK
        int version_no
        string status
        bigint net_minor
        bigint discount_minor
        bigint tax_minor
        bigint gross_minor
        bigint cost_minor
        bigint margin_minor
        json buyer_snapshot
        hash content_hash
        datetime sent_at
        datetime frozen_at
        ulid document_file_id
    }
    quote_sections {
        ulid id PK
        ulid quote_version_id FK
        string title
        int sort_order
    }
    quote_lines {
        ulid id PK
        ulid quote_version_id FK
        ulid quote_section_id FK
        string line_type
        ulid job_role_id
        ulid service_category_id
        ulid price_list_item_id
        text description
        decimal quantity
        string unit
        decimal unit_price
        decimal unit_cost
        int discount_ppm
        bigint line_net_minor
        bool is_optional
        string alternative_group
        bool is_selected
        string tax_category_code
        int sort_order
    }
    quote_discounts {
        ulid id PK
        ulid quote_version_id FK
        string calc_mode
        int value_ppm
        bigint amount_minor
        string label
    }
    quote_acceptances {
        ulid id PK
        ulid quote_version_id FK
        ulid shared_link_id
        string decision
        string signer_name
        string signer_email
        json selected_options
        text comment
        string ip_address
        datetime decided_at
    }
    quote_costing_exports {
        ulid id PK
        ulid quote_version_id FK
        ulid file_id
        hash checksum
        datetime exported_at
    }
    quote_costing_imports {
        ulid id PK
        ulid quote_version_id FK
        ulid file_id
        json diff
        string status
        ulid result_version_id FK
    }
    quote_conversions {
        ulid id PK
        ulid quote_version_id FK
        ulid project_id
        ulid contract_id
        json created_objects
        string idempotency_key
        datetime converted_at
    }

    quotes ||--o{ quote_versions : "versioned as"
    quote_versions ||--o{ quote_sections : groups
    quote_versions ||--o{ quote_lines : contains
    quote_sections ||--o{ quote_lines : holds
    quote_versions ||--o{ quote_discounts : applies
    quote_versions ||--o{ quote_acceptances : "decided via"
    quote_versions ||--o{ quote_costing_exports : "exported as"
    quote_versions ||--o{ quote_costing_imports : "adjusted by"
    quote_versions ||--o| quote_conversions : "converted by"
```

| Table | Key constraints and indexes | First release |
|---|---|---|
| quotes | Unique `(tenant_id, number)`. `status` = draft, sent, accepted, declined, expired. | 0.10 (0.9 should-have) |
| quote_versions | Unique `(quote_id, version_no)`; frozen when sent. Displayed as Q-2026-014 v2. | 0.10 |
| quote_lines | `line_type` = hours_by_role, fixed, material, license, text. Optional and alternative items via `is_optional`, `alternative_group`. Cost columns hidden by field permission. | 0.10 |
| quote_files | Unique `(tenant_id, quote_version_id, file_id)`; order by `position`. Only those of a draft change; later versions point to the same file (S-1835). | 0.27 |
| quote_acceptances | Online acceptance evidence; append-only. | 0.10 |
| quote_costing_exports, quote_costing_imports | XLSX with formulas; re-import produces a new version, never edits a sent one. | 0.10 |
| quote_conversions | Unique `(quote_version_id)` and `(tenant_id, idempotency_key)`: one-click conversion runs once. | 0.10 |

---

## 11. Invoicing A: documents, numbering, payments, dunning

```mermaid
erDiagram
    invoices {
        ulid id PK
        string number
        ulid number_allocation_id FK
        string invoice_type
        string status
        ulid company_id
        ulid project_id
        ulid contract_id
        json seller_snapshot
        json buyer_snapshot
        char3 currency
        decimal fx_rate
        date issue_date
        date service_period_start
        date service_period_end
        date due_date
        string document_locale
        string buyer_reference
        string purchase_order_ref
        bigint net_minor
        bigint tax_minor
        bigint gross_minor
        bigint base_gross_minor
        bigint open_minor
        ulid cancels_invoice_id FK
        hash content_hash
        datetime finalized_at
        ulid finalized_by
        string official_check "passed or missing, null when nobody was asked (S-1838)"
    }
    invoice_lines {
        ulid id PK
        ulid invoice_id FK
        int position
        string line_type
        text description
        decimal quantity
        string unit
        decimal unit_price
        int discount_ppm
        bigint net_minor
        string tax_category_code
        int tax_rate_ppm
        ulid tax_rate_id
        ulid service_category_id
        ulid work_package_id
    }
    invoice_line_sources {
        ulid id PK
        ulid invoice_line_id FK
        string source_type
        ulid source_id
        int minutes
        bigint amount_minor
        string claim_key UK
    }
    invoice_tax_lines {
        ulid id PK
        ulid invoice_id FK
        string tax_category_code
        int rate_ppm
        bigint taxable_minor
        bigint tax_minor
        string exemption_reason_code
        string notice_string
    }
    invoice_cancellations {
        ulid id PK
        ulid original_invoice_id FK
        ulid cancellation_invoice_id FK
        ulid reissued_invoice_id FK
        text reason
        datetime cancelled_at
    }
    down_payment_deductions {
        ulid id PK
        ulid final_invoice_id FK
        ulid down_payment_invoice_id FK
        bigint net_minor
        bigint tax_minor
    }
    number_sequences {
        ulid id PK
        string document_type
        string series_key
        string format
        string reset_policy
        string period_key
        bigint next_value
    }
    number_allocations {
        ulid id PK
        ulid number_sequence_id FK
        string period_key
        bigint value
        string formatted
        string document_type
        ulid document_id
        datetime allocated_at
    }
    recurring_invoice_plans {
        ulid id PK
        ulid company_id
        ulid contract_id
        string recurrence
        date next_run_on
        date end_on
        string mode
        bool active
    }
    recurring_invoice_plan_lines {
        ulid id PK
        ulid recurring_invoice_plan_id FK
        text description
        decimal quantity
        decimal unit_price
        string tax_category_code
    }
    tenant_bank_accounts {
        ulid id PK
        string label
        enc iban
        string bic
        string bank_name
        char3 currency
        bool is_default
        bool show_epc_qr
    }
    payments {
        ulid id PK
        ulid company_id
        date received_on
        bigint amount_minor
        char3 currency
        string method
        string reference
        string source
        ulid bank_account_id FK
        ulid payment_link_id FK
    }
    payment_allocations {
        ulid id PK
        ulid payment_id FK
        ulid invoice_id FK
        bigint amount_minor
        datetime reversed_at
    }
    payment_links {
        ulid id PK
        ulid invoice_id FK
        string provider
        string provider_ref
        string status
        datetime expires_at
    }
    dunning_levels {
        ulid id PK
        int level_no
        int days_after_due
        int pay_within_days
        bigint fee_minor
        int interest_ppm
        json texts
    }
    dunning_notices {
        ulid id PK
        ulid invoice_id FK
        ulid company_id FK
        string invoice_number
        int level_no
        int days_after_due
        date issued_on
        date pay_until
        char3 currency
        bigint open_minor
        bigint fee_minor
        bigint interest_minor
        bigint total_minor
        text snapshot
        hash content_hash
        ulid issued_by
    }
    dunning_deliveries {
        ulid id PK
        ulid dunning_notice_id FK
        string recipient
        string status
        ulid sent_by
    }
    dunning_holds {
        ulid id PK
        ulid invoice_id FK
        string reason
        date until
        ulid held_by
    }
    accounting_exports {
        ulid id PK
        string format
        date period_start
        date period_end
        ulid file_id
        string status
    }
    accounting_export_items {
        ulid id PK
        ulid accounting_export_id FK
        string document_type
        ulid document_id
    }

    invoices ||--o{ invoice_lines : contains
    invoice_lines ||--o{ invoice_line_sources : "billed from"
    invoices ||--o{ invoice_tax_lines : "taxed in"
    invoices ||--o| invoice_cancellations : "cancelled by"
    invoices ||--o{ down_payment_deductions : deducts
    number_sequences ||--o{ number_allocations : allocates
    number_allocations ||--o| invoices : numbers
    recurring_invoice_plans ||--o{ recurring_invoice_plan_lines : contains
    payments ||--o{ payment_allocations : "split into"
    invoices ||--o{ payment_allocations : "settled by"
    invoices ||--o{ payment_links : "payable via"
    tenant_bank_accounts ||--o{ payments : receives
    invoices ||--o{ dunning_notices : "reminded by"
    dunning_notices ||--o{ dunning_deliveries : "mailed as"
    invoices ||--o| dunning_holds : "on hold by"
    accounting_exports ||--o{ accounting_export_items : contains
```

| Table | Key constraints and indexes | First release |
|---|---|---|
| invoices | Unique `(tenant_id, number)` when set; index `(tenant_id, company_id, status)`, `(tenant_id, due_date, status)`. `invoice_type` = standard, time_and_material, fixed_price, down_payment, final, recurring, credit_note, cancellation. Number, snapshots, amounts and `content_hash` set in the finalize transaction; afterwards only `status` and `open_minor` change. As built, a down payment has `advance` set, and `taken_off_by_id` names the final invoice that takes it off (one only, freed when that invoice is cancelled); `net_minor`, `tax_minor` and `gross_minor` of a final invoice are what is left, the whole stands in the sealed content (S-1823). `origin` says quote or order for a draft made from one; a converted line keeps `prior_price` and `prior_currency` until its price changes (S-1830). | 0.9, 0.27 |
| invoice_lines, invoice_tax_lines | Immutable after finalize. Tax lines grouped per category and rate (multiple rates per invoice). `billed_minutes`: the minutes behind the hours of a copied time line, until its hours, price or discount change (S-1857). | 0.9 |
| invoice_line_sources | `source_type` = time_entry, expense, service_report_version, quote_line, milestone, subscription_item. `claim_key` = `source_type:source_id` while the invoice is not cancelled, NULL after cancellation: a unique index prevents double billing on every engine. | 0.9 |
| invoice_cancellations | A cancellation invoice mirrors the original with negated amounts; the original is never changed except `status`. US tenants see "credit memo" labels on the same structure. | 0.9 |
| number_sequences | Unique `(tenant_id, document_type, series_key, period_key)` (ADR-0004 section 10). Row locked with `SELECT ... FOR UPDATE` during finalize; the increment rolls back with the transaction, so numbers are gapless. Default format `INV-{YYYY}-{####}`, yearly reset (A-09); period key from the tenant time zone date of finalization. | 0.9 |
| number_allocations | Unique `(number_sequence_id, period_key, value)` and unique `(tenant_id, document_type, formatted)`. Gap report available. | 0.9 |
| recurring_invoices | Built in 0.13 as one table: customer, first day, months, last day, in advance or after, currency, lines as JSON, `periods_done`. Draft and count are written in one transaction, so a period is never billed twice. The tables `recurring_invoice_plans` and `recurring_invoice_plan_lines` in the diagram are the target model; `auto_finalize` is not built: a person issues every invoice. | 0.13 |
| tenant_bank_accounts | IBAN encrypted at rest, printed on invoices; EPC QR optional. | 0.9 |
| bank_accounts, bank_statements, bank_transactions | Built in S-1727 by the module `Bank`. The account of the company with its IBAN encrypted and a keyed hash for lookup (the seller's IBAN on invoices stays a setting of `Invoices`). A statement is one imported file (hash of the file, identity in the file, balances); a transaction is what the bank reported in signed integer minor units, with both days, kept as it came: only `status` and `ignore_reason` may change, a delete is refused. No duplicate by the bank's entry reference with day and amount, or by statement and position. Balances are chained by date. `bank_matches` (S-1728, invoices): the part of a transaction that paid an invoice, naming invoice and payment by id only; it is taken back by a negative payment and marked reversed, never changed or deleted. A match between BAM and EUR also keeps what was booked on the invoice and its currency, the rate and the booking day (empty for one currency); `amount_minor` stays the part of the transaction and taking back uses the stored values. `bank_rules` (S-1728): the account of a payer as a keyed hash and the customer it stands for by id only, made when a person asks while confirming; one customer per account, forgotten on request or when the match it came from is taken back; it only narrows a proposal. `bank_payouts` (S-1728, expenses): one row per expense that an outgoing transaction paid back, naming the expense and its paid mark by id only, the rows of a transaction adding up to it; taking it back removes the mark through the contract `ExpensePayouts` and marks the rows reversed. `bank_supplier_payouts` (S-1749): the supplier invoice an outgoing transaction paid in full, naming invoice and payment by id only through the contract `SupplierInvoices`, which the commercial module implements; without it nothing is proposed. Taken back, the row is marked reversed. | 1.0 |
| cash_entries, cash_months | S-1733, module `Bank`: one cash book per company in one currency. An entry (signed integer minor units, day, gapless number of type `cash_entry`) is never changed or deleted; a reversal names the entry it takes back, at most once. In the order of day and recording the balance is never below zero, checked under the lock of the company. `cash_months` keeps the report of a sealed month as text with its hash; no entry is dated into a sealed month or before it. | 1.0 |
| invoice_stock_movements (and stock_kept, stock_negative, stock_quantity on invoice_catalog_items) | S-1741, module `Invoices`: stock of catalogue items in whole ten-thousandths, the precision of delivery quantities. A movement (receipt, correction with a reason, delivery, delivery_reversal) is only added, never changed or deleted. The stock on the item is read and written under the lock of the item, together with the movement. It goes below zero only where the item allows it. A delivery note moves through the contract `DeliveryStock` in its own transaction; its movements carry the id and number of the note (no foreign key to the other module). An item with movements is not removed. | 1.0 |
| payments, payment_allocations | Partial payments; reversal by `reversed_at`, never delete. Payment received drives license activation on the PROJEKTRA tenant. | 0.9 (manual), 0.10 (open items) |
| payment_links | Provider adapters (tenant is the merchant). | 1.1 |
| dunning_levels, dunning_notices, dunning_deliveries, dunning_holds | Owned by the dunning module (`ee/modules/Dunning`), which reads invoices only through the contract `OpenInvoices`. Unique `(tenant_id, invoice_id, level_no)` per notice and `(tenant_id, invoice_id)` per hold. A notice never changes; `snapshot` is sealed with `content_hash`. Saving the levels replaces them all, so notices keep the number and the days instead of a foreign key. | 0.13 |
| accounting_exports | DATEV booking batch CSV, CSV, IIF. | 0.10 (CSV), 1.3 (DATEV) |

---

## 12. Invoicing B: tax engine and e-invoicing

```mermaid
erDiagram
    country_packs {
        string code PK
        string version
        char2 country_code
        string name_string
        string rounding_mode
        json mandatory_fields
    }
    tenant_tax_profiles {
        ulid id PK
        string country_pack_code FK
        string vat_status
        string vat_id
        string tax_number
        string ein
        date valid_from
        date valid_to
    }
    tax_categories {
        string code PK
        string name_string
        string en16931_code
    }
    tax_rates {
        ulid id PK
        string country_pack_code FK
        string jurisdiction_code
        string tax_category_code FK
        string rate_kind
        int rate_ppm
        date valid_from
        date valid_to
        bool is_tenant_override
    }
    tax_cases {
        ulid id PK
        string country_pack_code FK
        string key
        string tax_category_code FK
        string notice_string
        bool requires_buyer_vat_id
        string exemption_reason_code
    }
    tax_case_rules {
        ulid id PK
        ulid tax_case_id FK
        int priority
        string seller_country
        string customer_tax_status
        string place_of_supply
        string service_type
        json extra_conditions
    }
    tax_nexus_settings {
        ulid id PK
        string jurisdiction_code
        bool has_nexus
        string registration_no
        date valid_from
    }
    retention_policies {
        ulid id PK
        string country_pack_code FK
        string document_type
        int retention_years
        string legal_basis_string
    }
    invoice_tax_decisions {
        ulid id PK
        ulid invoice_id
        ulid tax_case_id FK
        json inputs
        string reason_string
        bool overridden
        ulid overridden_by
        text override_justification
        datetime decided_at
    }
    einvoice_documents {
        ulid id PK
        ulid invoice_id
        string format
        string syntax
        string profile
        ulid xml_file_id
        ulid pdf_file_id
        hash xml_sha256
        string validation_status
        datetime generated_at
    }
    einvoice_validations {
        ulid id PK
        ulid einvoice_document_id FK
        ulid incoming_invoice_id FK
        string validator
        string validator_version
        string result
        json messages
        datetime validated_at
    }
    inbound_addresses {
        ulid id PK
        string purpose
        string address
        enc credentials
        bool active
    }
    incoming_invoices {
        ulid id PK
        ulid inbound_address_id FK
        string source
        string format
        ulid original_file_id
        hash original_sha256
        ulid supplier_company_id
        string supplier_invoice_no
        date issue_date
        date due_date
        char3 currency
        bigint net_minor
        bigint tax_minor
        bigint gross_minor
        string status
        datetime received_at
    }
    incoming_invoice_lines {
        ulid id PK
        ulid incoming_invoice_id FK
        int position
        text description
        decimal quantity
        bigint net_minor
        int tax_rate_ppm
    }
    incoming_invoice_allocations {
        ulid id PK
        ulid incoming_invoice_id FK
        ulid incoming_invoice_line_id FK
        ulid project_id
        ulid work_package_id
        string cost_category
        bigint amount_minor
        bool proposed
        ulid confirmed_by
    }
    fiscal_references {
        ulid id PK
        ulid invoice_id
        string system
        string reference
        string status
        json payload
        datetime fiscalized_at
    }

    country_packs ||--o{ tenant_tax_profiles : "applied by"
    country_packs ||--o{ tax_rates : defines
    country_packs ||--o{ tax_cases : defines
    country_packs ||--o{ retention_policies : defines
    tax_categories ||--o{ tax_rates : categorizes
    tax_categories ||--o{ tax_cases : categorizes
    tax_cases ||--o{ tax_case_rules : "selected by"
    tax_cases ||--o{ invoice_tax_decisions : "chosen in"
    einvoice_documents ||--o{ einvoice_validations : "checked by"
    inbound_addresses ||--o{ incoming_invoices : receives
    incoming_invoices ||--o{ incoming_invoice_lines : contains
    incoming_invoices ||--o{ incoming_invoice_allocations : "assigned to"
    incoming_invoice_lines ||--o{ incoming_invoice_allocations : "split into"
    incoming_invoices ||--o{ einvoice_validations : "checked by"
```

| Table | Key constraints and indexes | First release |
|---|---|---|
| country_packs | Instance-scoped, shipped as modules (`taxpack_de`, `taxpack_ba`, `taxpack_eu` in 0.9; `taxpack_us` in 1.0). Versioned; tenants pin to the installed version. | 0.9 |
| tenant_tax_profiles | Validity ranges; `vat_status` = registered, small_business, exempt, not_registered. | 0.9 |
| tax_categories | Instance-scoped: S, Z, E, AE (reverse charge), K, G, O (outside scope), L, M, plus US sales tax codes. | 0.9 |
| tax_rates | Shipped rates are instance-scoped (`tenant_id` NULL, layered); tenant overrides with `is_tenant_override`. Unique `(country_pack_code, jurisdiction_code, tax_category_code, rate_kind, valid_from)`. | 0.9 |
| tax_cases, tax_case_rules | Data for the decision table of ADR-0004 (first matching row wins, no match = `MANUAL_REVIEW_REQUIRED`). Keys as in ADR-0004, for example `DE_DOMESTIC_STANDARD`, `EU_B2B_REVERSE_CHARGE`, `NON_EU_B2B_OUTSIDE_SCOPE`, `DE_SMALL_BUSINESS`, `BA_DOMESTIC_STANDARD`, `BA_EXPORT_SERVICE_B2B`, `US_SALES_TAX`. Notices are string identifiers (translatable; overriding legal strings needs a dedicated permission). The rule class of each pack ships in code; tables hold the versioned data. | 0.9 |
| invoice_tax_decisions | Unique `(invoice_id)`. Records the `TaxContext` inputs, decision, `rule_ref`, reason string and any override with justification (minimum 20 characters). Frozen at finalization. | 0.9 |
| retention_policies | GoBD for DE; BA per accountant confirmation. | 0.9 |
| tax_nexus_settings | US only. | 1.0 |
| einvoice_documents | Unique `(invoice_id, format)`. `format` = zugferd (Factur-X), xrechnung_ubl, xrechnung_cii, peppol_bis (2.0); `profile` = EN16931 (default), BASIC, EXTENDED, XRECHNUNG. Generated after the finalize commit by a queued job (ADR-0008); immutable once generated. | 0.9 |
| einvoice_validations | One row per validation level that ran (`validator` = xsd, projektrack_rules, kosit_service) with version, so the report states honestly which levels ran (ADR-0008). Incoming invoices use the same table and are never blocked by results. | 0.9 |
| incoming_mailboxes, incoming_mails | Built in 0.13 in place of inbound_addresses in the diagram, owned by einvoice_inbound. One mailbox per tenant, password encrypted; read over IMAP, never changed. `incoming_mails` says what became of each mail (sender and subject encrypted), kept for 90 days. | 0.13 |
| incoming_invoices, incoming_invoice_allocations, incoming_invoice_payments | Built in 0.13. Original stored unchanged, unique `(tenant_id, original_sha256)`; the same number of the same supplier is only a warning, because a corrected invoice may carry it. The invoice as read is kept in `content` with its hash, so there is no table of lines; nothing read from it changes afterwards. Amounts of a credit note are negative. An allocation holds the amount in the currency of the invoice and, frozen at the rate of its day, in that of the project. Projects read the sums through the contract `PurchasedCosts`. An invoice typed in by a person (S-1748) has `syntax` = manual, no fingerprint and maybe no file. A payment (S-1749 from the bank, S-1754 by hand with an encrypted note) is a row next to the invoice; `active_key` holds the invoice while the payment counts and is unique per tenant, so an invoice is paid once; taken back, the key is empty and the row marked reversed. | 0.13 |
| incoming_same_costs | The answer of a person whether an expense and an incoming invoice are the same cost, one for each pair. `active_key` holds the expense while the answer is yes and is unique per tenant, so one invoice only stands for it. The expense is of another module, so there is no foreign key; expenses read the answers through the contract `ReplacedExpenses`. Rejecting the invoice removes a yes (S-1833). | 0.27 |
| incoming_invoice_allocations | Proposed (rules or AI) until confirmed by a person. | 0.10 (AI proposals 1.1) |
| fiscal_references | `system` = external (A-05: "issued via external fiscal system"), or an adapter key (BA, HR) from 2.0. | 0.9 |

---

## 13. Work: issues, boards, sprints

```mermaid
erDiagram
    issue_types {
        ulid id PK
        string key
        string name_string
        string icon
        int hierarchy_level
        bool is_subtask
    }
    issue_type_translations {
        ulid id PK
        ulid issue_type_id FK
        string locale
        string name
    }
    project_issue_types {
        ulid project_id PK
        ulid issue_type_id PK
        ulid workflow_definition_id
    }
    issue_priorities {
        ulid id PK
        string key
        string name_string
        int sort_order
    }
    issue_priority_translations {
        ulid id PK
        ulid issue_priority_id FK
        string locale
        string name
    }
    issues {
        ulid id PK
        ulid project_id
        string issue_key
        int issue_no
        ulid issue_type_id FK
        ulid parent_id FK
        string summary
        text description
        ulid status_id
        string status_category
        ulid workflow_version_id
        ulid priority_id FK
        ulid assignee_id
        ulid reporter_id
        ulid work_package_id
        ulid sprint_id FK
        ulid release_id
        string size
        decimal estimate_value
        string estimate_unit
        int original_estimate_minutes
        string rank
        date due_date
        datetime resolved_at
        int lock_version
        datetime deleted_at
    }
    issue_counters {
        ulid project_id PK
        int next_no
    }
    issue_history {
        ulid id PK
        ulid issue_id FK
        ulid actor_id
        string field
        text old_value
        text new_value
        datetime changed_at
    }
    issue_link_types {
        ulid id PK
        string key
        string outward_string
        string inward_string
    }
    issue_links {
        ulid id PK
        ulid issue_link_type_id FK
        ulid source_issue_id FK
        ulid target_issue_id FK
    }
    issue_comments {
        ulid id PK
        ulid issue_id FK
        ulid author_id
        ulid author_contact_id
        string visibility
        text body
        datetime edited_at
        datetime deleted_at
    }
    issue_watchers {
        ulid issue_id PK
        ulid user_id PK
    }
    labels {
        ulid id PK
        string name
        string color
    }
    issue_labels {
        ulid issue_id PK
        ulid label_id PK
    }
    custom_fields {
        ulid id PK
        string key
        string field_type
        string entity_type
        bool is_required
        json config
    }
    custom_field_translations {
        ulid id PK
        ulid custom_field_id FK
        string locale
        string label
        text help_text
    }
    custom_field_options {
        ulid id PK
        ulid custom_field_id FK
        string key
        int sort_order
    }
    custom_field_option_translations {
        ulid id PK
        ulid custom_field_option_id FK
        string locale
        string label
    }
    custom_field_contexts {
        ulid id PK
        ulid custom_field_id FK
        ulid project_id
        ulid issue_type_id
    }
    custom_field_values {
        ulid id PK
        ulid custom_field_id FK
        string entity_type
        ulid entity_id
        string value_string
        decimal value_number
        date value_date
        ulid value_ref_id
        ulid custom_field_option_id FK
    }
    boards {
        ulid id PK
        ulid project_id
        string name
        string board_type
        text filter_pql
        string swimlane_mode
    }
    board_columns {
        ulid id PK
        ulid board_id FK
        string name
        json status_ids
        int wip_limit
        int sort_order
    }
    sprints {
        ulid id PK
        ulid board_id FK
        string name
        text goal
        string state
        date start_date
        date end_date
        int committed_points
        int capacity_minutes
    }
    saved_filters {
        ulid id PK
        ulid owner_id
        string name
        text pql
        bool is_shared
        json columns
    }

    issue_types ||--o{ issue_type_translations : "translated in"
    issue_types ||--o{ project_issue_types : "enabled in"
    issue_types ||--o{ issues : types
    issue_priorities ||--o{ issue_priority_translations : "translated in"
    issue_priorities ||--o{ issues : prioritizes
    issues ||--o{ issues : "parent of"
    issues ||--o{ issue_history : "changed in"
    issue_link_types ||--o{ issue_links : types
    issues ||--o{ issue_links : links
    issues ||--o{ issue_comments : "discussed in"
    issues ||--o{ issue_watchers : "watched by"
    labels ||--o{ issue_labels : tags
    issues ||--o{ issue_labels : "tagged with"
    custom_fields ||--o{ custom_field_translations : "translated in"
    custom_fields ||--o{ custom_field_options : offers
    custom_field_options ||--o{ custom_field_option_translations : "translated in"
    custom_fields ||--o{ custom_field_contexts : "applies in"
    custom_fields ||--o{ custom_field_values : stores
    boards ||--o{ board_columns : shows
    boards ||--o{ sprints : plans
    sprints ||--o{ issues : contains
```

| Table | Key constraints and indexes | First release |
|---|---|---|
| issues | Unique `(tenant_id, issue_key)`, unique `(tenant_id, project_id, issue_no)`; index `(tenant_id, project_id, status_category, rank)`, `(tenant_id, assignee_id, status_category)`, `(tenant_id, sprint_id)`. `rank` is a lexicographic rank string (drag and drop without renumbering). `status_id` references `workflow_statuses` (Workflow module is required). `work_package_id` links time to controlling. | 1.0 |
| issue_counters | Row lock to allocate `issue_no`; issue keys survive project key renames through a key history in `issue_history`. | 1.0 |
| issue_history | Append-only change log; feeds PQL `WAS`/`CHANGED` operators and burndown. | 1.0 |
| custom_fields and values | `entity_type` allows reuse on work packages, service requests, ideas. Typed value columns keep PQL filters index-friendly on all engines; index `(tenant_id, custom_field_id, value_string)`, `(tenant_id, custom_field_id, value_number)`, `(tenant_id, custom_field_id, value_date)`, `(tenant_id, entity_type, entity_id)`. Multi-select = several rows. Built with one name per field and its choices, projects and types as JSON on `custom_fields`: few rows, read whole once per request. | 1.0 |
| boards, board_columns, sprints | `board_type` = kanban, scrum. Sprint capacity reduced by absences. | 1.0 |
| As built (Work) | `work_projects` (short name and next number of a project), `issue_types`, `issue_type_projects` (what a project does otherwise), `issues`, `issue_events` (history, append-only; `run_id` names the run of a rule that made the change, S-2013), `issue_comments`, `issue_links`, `issue_watchers`, `issue_labels` (the name itself), `issue_files`, `sprints` (plan and result as JSON), `boards` (one per project, columns as JSON). The number shown (`PRO-12`) is put together from both parts and not stored. `status` is the key in the workflow, `status_category` a copy for lists. | 1.0 |
| saved_filters | PQL text stored with English keywords; field names resolved at runtime. Built as `work_filters` (owner, name, query, shared) with `work_filter_tiles` (who has it on the dashboard). | 1.0 |
| issue_times | Built 11.12.2026: minutes a person booked on a task, with `time_entry_id` as a soft reference. The time entry alone counts for controlling and invoices; emptying it in the timesheet removes these rows. Instead of `time_entries.issue_id`, because one cell of the timesheet can hold the time of several tasks. | 1.0 |

---

## 14. Workflow engine

```mermaid
erDiagram
    workflow_definitions {
        ulid id PK
        string key
        string entity_type
        string scope_type
        ulid scope_id
        string template_key
        ulid current_version_id
        bool is_template
    }
    workflow_definition_translations {
        ulid id PK
        ulid workflow_definition_id FK
        string locale
        string name
        text description
    }
    workflow_versions {
        ulid id PK
        ulid workflow_definition_id FK
        int version_no
        string state
        json layout
        hash content_hash
        datetime published_at
        ulid published_by
    }
    workflow_statuses {
        ulid id PK
        ulid workflow_definition_id FK
        string key
        string name_string
        string category
        string color
    }
    workflow_status_translations {
        ulid id PK
        ulid workflow_status_id FK
        string locale
        string name
    }
    workflow_version_statuses {
        ulid workflow_version_id PK
        ulid workflow_status_id PK
        bool is_initial
        json position
    }
    workflow_transitions {
        ulid id PK
        ulid workflow_version_id FK
        string key
        ulid from_status_id FK
        ulid to_status_id FK
        string name_string
        int sort_order
    }
    workflow_transition_translations {
        ulid id PK
        ulid workflow_transition_id FK
        string locale
        string name
    }
    workflow_transition_rules {
        ulid id PK
        ulid workflow_transition_id FK
        string rule_kind
        string rule_key
        json config
        int sort_order
    }
    workflow_schemes {
        ulid id PK
        string entity_type
        ulid project_id
        ulid issue_type_id
        ulid workflow_definition_id FK
    }
    workflow_item_states {
        ulid id PK
        string entity_type
        ulid entity_id
        ulid workflow_version_id FK
        ulid workflow_status_id FK
        datetime entered_at
    }
    workflow_transition_log {
        ulid id PK
        string entity_type
        ulid entity_id
        ulid workflow_transition_id FK
        ulid from_status_id
        ulid to_status_id
        string actor_type
        ulid actor_id
        ulid causation_id
        datetime transitioned_at
    }
    workflow_migrations {
        ulid id PK
        ulid from_version_id FK
        ulid to_version_id FK
        json status_mapping
        string state
        int items_total
        int items_done
    }

    workflow_definitions ||--o{ workflow_definition_translations : "translated in"
    workflow_definitions ||--o{ workflow_versions : "versioned as"
    workflow_definitions ||--o{ workflow_statuses : owns
    workflow_statuses ||--o{ workflow_status_translations : "translated in"
    workflow_versions ||--o{ workflow_version_statuses : uses
    workflow_statuses ||--o{ workflow_version_statuses : "used in"
    workflow_versions ||--o{ workflow_transitions : defines
    workflow_transitions ||--o{ workflow_transition_translations : "translated in"
    workflow_transitions ||--o{ workflow_transition_rules : "guarded by"
    workflow_definitions ||--o{ workflow_schemes : "assigned by"
    workflow_versions ||--o{ workflow_item_states : governs
    workflow_transitions ||--o{ workflow_transition_log : "recorded in"
    workflow_versions ||--o{ workflow_migrations : "migrated from"
```

| Table | Key constraints and indexes | First release |
|---|---|---|
| workflow_definitions | Unique `(tenant_id, key)`. `entity_type` = issue, service_request, work_package, quote, invoice, absence_request, timesheet_period, idea. | 1.0 |
| workflow_versions | Unique `(workflow_definition_id, version_no)`; published versions immutable. | 1.0 |
| workflow_statuses | Stable across versions so items keep their status when a new version is published. `category` = todo, in_progress, done. | 1.0 |
| workflow_transitions | `from_status_id` NULL = global transition from any status. | 1.0 |
| workflow_transition_rules | `rule_kind` = condition, validator, post_function; `rule_key` refers to a registered, tested implementation; no user code. | 1.0 |
| workflow_schemes | Unique `(tenant_id, entity_type, project_id, issue_type_id)`; most specific wins. | 1.0 |
| workflow_item_states | Unique `(tenant_id, entity_type, entity_id)`. Issues store their status on `issues` for query speed; other entities use this table. | 1.0 |
| workflow_transition_log | Index `(tenant_id, entity_type, entity_id, transitioned_at)`. | 1.0 |
| workflow_migrations | Safe migration when a version changes; resumable batch job. | 1.0 |

---

## 15. Automation, approvals and SLA

Built in 1.0 (see the amendment of ADR-0007): `automation_rules` (`project_id` empty = whole company, `trigger`, `owner_id`, `runs_as_id` (a service account in place of the owner, without a foreign key so that a rule stops when it is gone), `enabled`, `paused`, `next_run_at`), `automation_rule_versions` (`definition` as JSON, immutable; `scope` since 0.33: the project the version was written for or "company", empty where that is not known) and `automation_runs` (status, item, `item_id` and `about` (trigger and record of another rule its texts tell of) since 0.33, log, steps left, `resume_at`, chain). `automation_heard` keeps what happened for 30 days, at most the newest 1,000 of each trigger, encrypted, so that a rule can be tried on it (S-2015). Runs, waits, logs and counters of the plan below are one table, `automation_runs`. Templates are shipped with the modules. Business adds `automation_connections` (webhooks in and out; secret encrypted, token as SHA-256), `automation_approvals` (`position` = the step that waits, `attempt` = it began anew, `plan` = all steps, encrypted, `sends_hash`, the item it is about, `started_by`, S-1909, `about`: trigger and record of the rule that asked; deleted a year after the answer), `automation_approval_votes` (one for each person, step and attempt, with the hash of what was shown and `decided_by` for a deputy), `automation_questions` (what a contact of a customer was asked and said, S-2000: text as shown, encrypted, with `shown_hash`; `ended_at` when the contact is gone; no foreign key to the contact; when the contact is erased an answer stays without name, address and words) and `automation_accounts` (the users of the kind Service that rules may run as, S-2006). The other tables are planned. 
```mermaid
erDiagram
    automation_rules {
        ulid id PK
        string name
        string scope_type
        ulid scope_id
        ulid owner_id
        string run_as
        ulid service_actor_id
        bool enabled
        bool allow_ai_auto_run
        ulid current_version_id
        string template_key
    }
    automation_rule_versions {
        ulid id PK
        ulid automation_rule_id FK
        int version_no
        json definition
        hash content_hash
        ulid created_by
        datetime created_at
    }
    automation_rule_runs {
        ulid id PK
        ulid automation_rule_version_id FK
        ulid trigger_event_id
        string mode
        string status
        int causation_depth
        ulid causation_id
        datetime started_at
        datetime finished_at
        text error
    }
    automation_run_logs {
        bigint id PK
        ulid automation_rule_run_id FK
        int step_no
        string action_key
        json input
        json output
        string status
    }
    automation_waits {
        ulid id PK
        ulid automation_rule_run_id FK
        datetime resume_at
        string resume_on_event
        json state
        string status
    }
    automation_counters {
        ulid id PK
        ulid automation_rule_id FK
        string window_key
        int executions
    }
    automation_templates {
        string key PK
        string module_key
        string name_string
        json definition
        string min_edition
    }
    approval_requests {
        ulid id PK
        string subject_type
        ulid subject_id
        string policy
        string status
        ulid requested_by
        ulid workflow_transition_id
        datetime completed_at
    }
    approval_steps {
        ulid id PK
        ulid approval_request_id FK
        int step_no
        string mode
        string status
    }
    approval_assignees {
        ulid id PK
        ulid approval_step_id FK
        string approver_type
        ulid approver_id
        ulid delegated_from_id
    }
    approval_decisions {
        ulid id PK
        ulid approval_step_id FK
        ulid approval_assignee_id FK
        string decision
        text comment
        string channel
        datetime decided_at
    }
    business_calendars {
        ulid id PK
        string name
        string timezone
        ulid holiday_calendar_id
    }
    business_calendar_hours {
        ulid id PK
        ulid business_calendar_id FK
        int weekday
        int start_minute
        int end_minute
    }
    business_calendar_exceptions {
        ulid id PK
        ulid business_calendar_id FK
        date exception_date
        int start_minute
        int end_minute
        string reason
    }
    sla_policies {
        ulid id PK
        string name
        string scope_type
        ulid scope_id
        ulid business_calendar_id FK
        json pause_status_ids
        int priority
    }
    sla_goals {
        ulid id PK
        ulid sla_policy_id FK
        string metric
        ulid issue_priority_id
        int target_minutes
        int warn_at_pct
    }
    sla_timers {
        ulid id PK
        ulid sla_goal_id FK
        string subject_type
        ulid subject_id
        string status
        datetime started_at
        datetime paused_at
        int elapsed_minutes
        datetime due_at
        datetime warned_at
        datetime breached_at
        datetime stopped_at
    }
    sla_timer_events {
        bigint id PK
        ulid sla_timer_id FK
        string kind
        datetime occurred_at
    }

    automation_rules ||--o{ automation_rule_versions : "versioned as"
    automation_rule_versions ||--o{ automation_rule_runs : executes
    automation_rule_runs ||--o{ automation_run_logs : logs
    automation_rule_runs ||--o{ automation_waits : "paused in"
    automation_rules ||--o{ automation_counters : "limited by"
    automation_templates ||--o{ automation_rules : "instantiated as"
    approval_requests ||--o{ approval_steps : "consists of"
    approval_steps ||--o{ approval_assignees : "assigned to"
    approval_steps ||--o{ approval_decisions : "decided by"
    approval_assignees ||--o{ approval_decisions : makes
    business_calendars ||--o{ business_calendar_hours : "open during"
    business_calendars ||--o{ business_calendar_exceptions : "except on"
    business_calendars ||--o{ sla_policies : "times"
    sla_policies ||--o{ sla_goals : sets
    sla_goals ||--o{ sla_timers : tracks
    sla_timers ||--o{ sla_timer_events : records
```

| Table | Key constraints and indexes | First release |
|---|---|---|
| automation_rules | `scope_type` = project, company, global. `run_as` = owner, service_actor. | 1.0 (basic Community, full Business) |
| automation_rule_versions | `definition` = trigger, conditions, branches, actions as a validated JSON tree (ADR-0007). Immutable. | 1.0 |
| automation_rule_runs | Index `(tenant_id, automation_rule_version_id, started_at)`; `mode` = live, dry_run. `causation_depth` enforces loop limits. | 1.0 |
| automation_run_logs | Append-only; inputs/outputs redacted by field permissions of the run actor. Retention configurable (default 90 days). | 1.0 |
| automation_waits | Index `(status, resume_at)`: polled by the scheduler (cron on AMP). | 1.0 |
| automation_counters | Unique `(automation_rule_id, window_key)`; also per-tenant counters (rule id NULL). | 1.0 |
| automation_templates | Instance-scoped library. | 1.0 |
| approval_requests, steps, assignees, decisions | Single, multi-step and parallel; delegation via deputies; decision channel = app, portal, email_link. | 1.0 (engine), 1.1 (service desk) |
| business_calendars | Linked to an absence `holiday_calendar_id` as soft reference. | 1.1 |
| sla_policies, sla_goals, sla_timers | Index `(tenant_id, status, due_at)` for escalation scans; `metric` = first_response, resolution. Pause on "waiting for customer" status. | 1.1 |

---

## 16. Service desk

Built in 0.32 (S-1893 to S-1896, S-1970 to S-1994, ADR-0012), smaller than the target model below. A request is a task: status, assignee, notes and time stay in the tables of Tasks, which are reached through `Modules\Work\Contracts\Tasks` only. Every table carries the tenant in its foreign keys:

| Table | What it holds |
|---|---|
| service_desk_settings | One row for each tenant: next number of a request, how staff are named to customers, the greeting in each language, days in which a customer can open a closed request again. |
| portal_accounts | Ties an account of the type portal to one customer and one contact: invited, confirmed, closed, and whether it sees all requests. Unique `(tenant_id, user_id, company_id)`. Takes the place of `contacts.portal_user_id`. |
| request_types | A kind of request: texts by language and up to 20 questions as JSON, type and priority of the task. |
| service_places | Project and work package for the requests of a customer, for all kinds or for one. |
| service_public_statuses | What customers read for a status of a workflow, and whether the clocks stand still in it; no row for the usual. |
| service_queues | A queue the company adds: name, filter as JSON, order and its head (`head_id`, whom rules tell). What it holds is asked for each person; with `handed_only` only what a rule handed to it. |
| service_covers, service_handovers | Who stands in for whom on requests and until when, never why; each request that went to a deputy (`taken`), or stayed because the deputy may not open it. |
| service_sortings | What AI proposed for a request (S-1913): kind, queue, priority, what it was not sure of, a reason of one sentence, the rule that asked, the state, and for undoing what was set (`set`) and what stood there (`before`). The last one of a request counts. The reason goes when words of the customer are erased. |
| service_queue_people | Among whom a rule gives requests of a queue out: the place in the list and `turn`, the lowest is next. |
| service_hours | When the service works: time zone, seven days with their spans in minutes of the day, region of public holidays, own days. |
| service_target_sets | Minutes to the first reply and the solution by priority, for all, a customer or a contract (`scope`); `nobody_minutes` after which rules hear that nobody has a request. Unique `(tenant_id, scope)`. |
| service_clocks | Three for each request with targets, `reply`, `solve` and `nobody` (how long nobody has it, only for rules): target, minutes used before it was started last, since when it runs, when it warns and is due, when it was missed and when it ended. Counted, never ticked (ADR-0007, 13). |
| service_requests | Number, customer, contact, requester, subject, answers with the question as it was worded, channel, public status, and the task (`issue_id`, null while it waits for a project). `agreement` keeps the targets it arrived with, `said_solved_at` when the customer said it is solved while staff still have something to enter, `follows_id` the closed request it is about, `contract_id` the contract of the package it was put into: only another one changes its targets, `service_queue_id` the queue a rule handed it to. Unique `(tenant_id, number)` and `(tenant_id, sent_key)`. |
| service_messages | What both sides wrote. Append-only: only the text can be removed, with who and when. Notes of staff are comments of the task and never here. |
| service_message_files | Files of a message; the file itself is in `files`. |
| service_events | History of a request for staff. Append-only, without texts of customers. |
| service_mails | One mail to one address: kind, language, queued, sent or failed, and the hash of the key an answer is known by. |
| service_mail_stops | Which mails an address does not want: of one request, of one kind, or all; also that a mail to it came back. |
| service_mailboxes | A mailbox that is read for requests: server, user name, encrypted password, address, kind of request, how far it was read, last error, state of the test mail. |
| service_inbound_mails | One mail that came in and what became of it. Sender, subject and text are encrypted and stand here only while it waits for a person; the row goes after 90 days. Unique `(tenant_id, mail_key)`, a hash of the mail, so that it counts once. |
| service_inbound_files | Files of a mail that waits; the file itself is in `files`. |
| service_blocked_senders | An address, or a domain with all unknown senders, whose mails are spam. |

Target model:

```mermaid
erDiagram
    service_desks {
        ulid id PK
        ulid project_id
        string portal_key
        string name
        ulid brand_profile_id
        bool portal_enabled
    }
    request_type_groups {
        ulid id PK
        ulid service_desk_id FK
        string name_string
        int sort_order
    }
    request_types {
        ulid id PK
        ulid service_desk_id FK
        ulid request_type_group_id FK
        string key
        ulid issue_type_id
        string itil_process
        ulid workflow_definition_id
        ulid sla_policy_id
        string icon
    }
    request_type_translations {
        ulid id PK
        ulid request_type_id FK
        string locale
        string name
        text description
    }
    request_type_fields {
        ulid id PK
        ulid request_type_id FK
        string field_ref
        bool required
        bool visible_to_customer
        int sort_order
    }
    request_type_visibility {
        ulid request_type_id PK
        ulid company_id PK
    }
    service_requests {
        ulid id PK
        ulid issue_id UK
        ulid service_desk_id FK
        ulid request_type_id FK
        ulid requester_contact_id
        ulid company_id
        ulid contract_id
        string channel
        string impact
        string urgency
        bool is_major_incident
        datetime first_response_at
        datetime resolved_at
    }
    request_participants {
        ulid service_request_id PK
        ulid contact_id PK
    }
    queues {
        ulid id PK
        ulid service_desk_id FK
        string name
        text filter_pql
        string assignment_strategy
        int sort_order
    }
    queue_assignment_state {
        ulid queue_id PK
        ulid last_assignee_id
        int cursor
    }
    agent_skills {
        ulid id PK
        ulid user_id
        string skill_key
        int level
    }
    canned_responses {
        ulid id PK
        ulid service_desk_id FK
        string key
        bool is_shared
        ulid owner_id
    }
    canned_response_translations {
        ulid id PK
        ulid canned_response_id FK
        string locale
        string title
        text body
    }
    inbound_mailboxes {
        ulid id PK
        ulid service_desk_id FK
        string protocol
        string address
        enc config
        bool active
    }
    inbound_messages {
        ulid id PK
        ulid inbound_mailbox_id FK
        string message_id_header
        string thread_key
        string from_address
        string subject
        ulid raw_file_id
        ulid service_request_id FK
        string status
        datetime received_at
    }
    csat_surveys {
        ulid id PK
        ulid service_request_id FK
        ulid shared_link_id
        datetime sent_at
    }
    csat_responses {
        ulid id PK
        ulid csat_survey_id FK
        int score
        text comment
        datetime responded_at
    }
    support_quota_consumptions {
        ulid id PK
        ulid contract_id
        ulid service_request_id FK
        ulid time_entry_id
        string period_key
        int minutes
    }
    change_assessments {
        ulid id PK
        ulid service_request_id FK
        int risk_score
        string risk_level
        json answers
        ulid approval_request_id
    }
    kb_deflections {
        ulid id PK
        ulid request_type_id FK
        ulid page_id
        bool resolved_without_ticket
        datetime shown_at
    }
    customer_assets {
        ulid id PK
        ulid company_id
        ulid contract_id
        string name
        string kind
        json identifiers
    }
    asset_links {
        ulid customer_asset_id PK
        ulid service_request_id PK
    }

    service_desks ||--o{ request_type_groups : organizes
    service_desks ||--o{ request_types : offers
    request_type_groups ||--o{ request_types : groups
    request_types ||--o{ request_type_translations : "translated in"
    request_types ||--o{ request_type_fields : asks
    request_types ||--o{ request_type_visibility : "visible to"
    request_types ||--o{ service_requests : classifies
    service_desks ||--o{ service_requests : receives
    service_requests ||--o{ request_participants : involves
    service_desks ||--o{ queues : sorts
    queues ||--o| queue_assignment_state : rotates
    service_desks ||--o{ canned_responses : provides
    canned_responses ||--o{ canned_response_translations : "translated in"
    service_desks ||--o{ inbound_mailboxes : listens
    inbound_mailboxes ||--o{ inbound_messages : receives
    service_requests ||--o{ inbound_messages : threads
    service_requests ||--o| csat_surveys : surveys
    csat_surveys ||--o| csat_responses : answered
    service_requests ||--o{ support_quota_consumptions : consumes
    service_requests ||--o| change_assessments : assesses
    request_types ||--o{ kb_deflections : deflects
    customer_assets ||--o{ asset_links : "linked to"
    service_requests ||--o{ asset_links : concerns
```

A service request is an issue (Work module) plus a `service_requests` extension row, so boards, PQL, workflows and time booking work unchanged.

| Table | Key constraints and indexes | First release |
|---|---|---|
| service_desks | Unique `(tenant_id, portal_key)`. | 1.1 |
| request_types | `itil_process` = incident, service_request, problem, change, major_incident. | 1.1 |
| request_type_visibility | Service catalog per customer; no rows = visible to all. | 1.1 |
| service_requests | Unique `(issue_id)`; index `(tenant_id, company_id, resolved_at)`. | 1.1 |
| queue_assignment_state | Row lock for round robin. | 1.1 |
| inbound_messages | Unique `(inbound_mailbox_id, message_id_header)`: idempotent email ingestion. | 1.1 |
| csat_surveys, csat_responses | One survey per resolved request. | 1.1 |
| support_quota_consumptions | Index `(tenant_id, contract_id, period_key)`; fires quota-low events. | 1.1 |
| change_assessments | CAB approval through the approval engine. | 1.1 |
| kb_deflections | Requires Knowledge module (soft reference to pages). | 1.3 |
| customer_assets, asset_links | Assets light. | 1.3 |

---

## 17. Absences

Built in 0.13 (S-0998), smaller than the target model below. All days are counted in halves (integer), every table carries the tenant in its foreign keys:

| Table | What it holds |
|---|---|
| absence_requests | One absence: person, type (fixed list: vacation, sick, personal, training, travel, remote), first and last day with a half at either end, `halves`, or on one day `from_time`, `to_time` and `minutes` (S-1854), status (requested, approved, rejected, cancelled), deputy, note and reason of the decision (both encrypted), who decided when. Never deleted. |
| absence_approvers | Who decides on the absences of one person (1.0, PRD-ABS-03). The yes of that person is the first of two when the setting `second_step` is on: `first_by`, `first_at` of the request. Fixed steps in the module, not a workflow of PRD 5.10: those move items of a project, an absence belongs to a person. |
| absence_days | One row per working day of a live absence, so later changes of holidays do not change it. By the hour: `minutes` of the `day_minutes` the person works that day. Deleted when the absence is rejected or cancelled. |
| absence_allowances | Vacation of a person and year and what is carried over, in half days; `carried_parts` is what goes beyond them, 25,200 to half a day, so that hours of days of different length add up (S-1854). Without a row the module setting counts. |
| absence_regions | Public holidays of a person when they differ from the company. |
| absence_usual_weeks | The minutes of each weekday that count from a day on for everybody without a working time of their own (S-1788), unique `(tenant_id, valid_from)`. |
| absence_region_changes | Until which day other public holidays counted, for the company (without `user_id`) or one person (S-1788). |
| vat_status_changes | The VAT status of the company until the day before `valid_from` (S-1787); the setting holds the newest one. Kept at a data reset. |
| absence_company_days | Further days off of the whole company. |

Public holidays of Baden-Württemberg and the Federation of Bosnia and Herzegovina are computed in `Holidays`, not stored. Types, policies and the ledger as tables follow when a customer needs rules of its own (backlog BL-078).

Target model:

```mermaid
erDiagram
    absence_types {
        ulid id PK
        string key
        string name_string
        string color
        bool deducts_entitlement
        bool reason_is_private
        bool counts_as_work
        string unit
    }
    absence_type_translations {
        ulid id PK
        ulid absence_type_id FK
        string locale
        string name
    }
    absence_policies {
        ulid id PK
        ulid absence_type_id FK
        string accrual_mode
        int annual_minutes
        int carry_over_cap_minutes
        string carry_over_expiry
        json accrual_config
    }
    user_absence_policies {
        ulid id PK
        ulid user_id
        ulid absence_policy_id FK
        date valid_from
        date valid_to
    }
    absence_entitlements {
        ulid id PK
        ulid user_id
        ulid absence_type_id FK
        int year
        int entitled_minutes
        int carried_over_minutes
    }
    absence_balance_transactions {
        ulid id PK
        ulid user_id
        ulid absence_type_id FK
        int year
        string kind
        int minutes
        ulid absence_request_id FK
        datetime booked_at
    }
    absence_requests {
        ulid id PK
        ulid user_id
        ulid absence_type_id FK
        date start_date
        date end_date
        bool half_day_start
        bool half_day_end
        int total_minutes
        string status
        enc private_reason
        ulid deputy_user_id
        ulid approval_request_id
    }
    absence_request_days {
        ulid id PK
        ulid absence_request_id FK
        date absence_date
        int minutes
    }
    holiday_calendars {
        ulid id PK
        char2 country_code
        string region_code
        string source
        string name
    }
    holidays {
        ulid id PK
        ulid holiday_calendar_id FK
        date holiday_date
        string kind
        int minutes_off
        string name_string
    }
    holiday_translations {
        ulid id PK
        ulid holiday_id FK
        string locale
        string name
    }
    user_holiday_calendars {
        ulid id PK
        ulid user_id
        ulid holiday_calendar_id FK
        date valid_from
    }
    deputies {
        ulid id PK
        ulid user_id
        ulid deputy_user_id
        string scope
        date valid_from
        date valid_to
    }
    calendar_feeds {
        ulid id PK
        string owner_type
        ulid owner_id
        hash token_hash UK
        string scope
        datetime revoked_at
    }

    absence_types ||--o{ absence_type_translations : "translated in"
    absence_types ||--o{ absence_policies : "governed by"
    absence_policies ||--o{ user_absence_policies : "assigned via"
    absence_types ||--o{ absence_entitlements : entitles
    absence_types ||--o{ absence_balance_transactions : books
    absence_types ||--o{ absence_requests : classifies
    absence_requests ||--o{ absence_request_days : spans
    absence_requests ||--o{ absence_balance_transactions : deducts
    holiday_calendars ||--o{ holidays : lists
    holidays ||--o{ holiday_translations : "translated in"
    holiday_calendars ||--o{ user_holiday_calendars : "applies to"
```

| Table | Key constraints and indexes | First release |
|---|---|---|
| absence_types | Sick leave and similar types set `reason_is_private`; other users see only "absent". | 0.10 |
| absence_policies | `accrual_mode` = yearly, per_pay_period, per_hours_worked (US PTO). | 0.10 (yearly), 1.0 (US accrual) |
| absence_entitlements | Unique `(user_id, absence_type_id, year)`. | 0.10 |
| absence_balance_transactions | Ledger; balance = sum. `kind` = accrual, booking, reversal, adjustment, carry_over, expiry. | 0.10 |
| absence_requests, absence_request_days | Index `(tenant_id, user_id, start_date)`, `(tenant_id, absence_date)` on days for team calendars and capacity. Approval through the engine from 1.0; simple built-in approval in 0.10. | 0.10 |
| holiday_calendars, holidays | Seeded per country pack and region (Baden-Wuerttemberg, Federation of BiH, US federal and states). Shipped calendars layered instance rows; tenant closures as tenant rows. | 0.10 |
| deputies | `scope` = approvals, tickets, queues, all. | 0.10 |
| calendar_feeds | ICS subscription; token hashed. | 0.10 |

---

## 18. Knowledge

```mermaid
erDiagram
    spaces {
        ulid id PK
        string key
        string kind
        string owner_type
        ulid owner_id
        string name
        string default_locale
        ulid homepage_id
        datetime deleted_at
    }
    space_permissions {
        ulid id PK
        ulid space_id FK
        ulid page_id FK
        string principal_type
        ulid principal_id
        string access
    }
    pages {
        ulid id PK
        ulid space_id FK
        ulid parent_id FK
        string path
        int sort_order
        string title
        string status
        string locale
        ulid translation_group_id
        ulid current_version_id
        ulid page_template_id FK
        datetime deleted_at
    }
    page_versions {
        ulid id PK
        ulid page_id FK
        int version_no
        json content
        text content_text
        hash content_hash
        ulid author_id
        string change_note
        datetime created_at
    }
    page_comments {
        ulid id PK
        ulid page_id FK
        ulid page_version_id FK
        ulid parent_id FK
        json inline_anchor
        text body
        ulid author_id
        datetime resolved_at
    }
    page_templates {
        ulid id PK
        string key
        string source
        string name_string
    }
    page_template_translations {
        ulid id PK
        ulid page_template_id FK
        string locale
        string name
        json content
    }
    page_labels {
        ulid page_id PK
        ulid label_id PK
    }
    page_watchers {
        ulid page_id PK
        ulid user_id PK
    }
    page_links {
        ulid id PK
        ulid source_page_id FK
        string target_type
        ulid target_id
    }
    page_imports {
        ulid id PK
        ulid space_id FK
        string source_format
        ulid file_id
        string status
        json mapping
    }

    spaces ||--o{ pages : contains
    spaces ||--o{ space_permissions : "secured by"
    pages ||--o{ space_permissions : "restricted by"
    pages ||--o{ pages : "parent of"
    pages ||--o{ page_versions : "versioned as"
    pages ||--o{ page_comments : "discussed in"
    page_versions ||--o{ page_comments : "anchored in"
    page_comments ||--o{ page_comments : "replied by"
    page_templates ||--o{ page_template_translations : "translated in"
    page_templates ||--o{ pages : seeds
    pages ||--o{ page_labels : "tagged with"
    pages ||--o{ page_watchers : "watched by"
    pages ||--o{ page_links : "links from"
    spaces ||--o{ page_imports : "filled by"
```

| Table | Key constraints and indexes | First release |
|---|---|---|
| spaces | Unique `(tenant_id, key)`; `kind` = project, customer, team, global. | 1.3 (project templates may reference a space key earlier) |
| pages | Materialized path like work packages; language variants share `translation_group_id`. | 1.3 |
| page_versions | Unique `(page_id, version_no)`; ProseMirror JSON; `content_text` feeds search. Restore creates a new version. | 1.3 |
| page_comments | Inline anchors survive edits via relative positions. | 1.3 |
| page_links | Backlinks and macro targets (issue lists, project status). | 1.3 |
| page_imports | Wiki export HTML/XML of other tools, Markdown. | 1.3 |
| (real-time co-editing state) | Stored as Y.js update log in a later table `page_collab_updates`; not needed before 2.0. | 2.0 |

---

## 19. Product management

Decision: ADR-0014. A task keeps the id of its release (`issues.release_id`, no foreign key), there is no table `release_items`. Ids of tasks, clients and contacts have no foreign key either: those modules answer through contracts. Built with 0.35.

```mermaid
erDiagram
    products {
        ulid id PK
        string key
        string name
        ulid responsible_id
        text description
        string state
        string color
        string measure
        json ready_needs
    }
    product_projects {
        ulid product_id FK
        ulid project_id
    }
    product_goals {
        ulid id PK
        ulid product_id FK
        ulid parent_id FK
        string title
        date starts_on
        date ends_on
        string state
        json result
    }
    product_initiatives {
        ulid id PK
        ulid product_id FK
        ulid goal_id FK
        string title
        string state
        string horizon
        string rank
        date starts_on
        date ends_on
        boolean outside
    }
    product_initiative_items {
        ulid initiative_id FK
        ulid issue_id
        ulid project_id
    }
    product_backlog_items {
        ulid product_id FK
        ulid issue_id
        string rank
        string refinement
    }
    product_releases {
        ulid id PK
        ulid product_id FK
        string name
        string version
        string state
        date starts_on
        date planned_on
        date released_on
        boolean outside
        json result
    }
    product_release_notes {
        ulid id PK
        ulid release_id FK
        integer version
        json texts
        datetime published_at
    }
    product_ideas {
        ulid id PK
        ulid product_id FK
        string title
        text body
        string state
        text answer
        text internal_note
        ulid issue_id
        ulid initiative_id
    }
    product_idea_votes {
        ulid idea_id FK
        ulid user_id
    }
    product_idea_requests {
        ulid idea_id FK
        ulid company_id
        ulid contact_id
    }
    product_roadmap_shares {
        ulid id PK
        json product_ids
        json options
    }

    products ||--o{ product_projects : "built by"
    products ||--o{ product_goals : pursues
    product_goals ||--o{ product_goals : "parent of"
    products ||--o{ product_initiatives : plans
    product_goals ||--o{ product_initiatives : "achieved by"
    product_initiatives ||--o{ product_initiative_items : "delivered by"
    products ||--o{ product_backlog_items : orders
    products ||--o{ product_releases : ships
    product_releases ||--o{ product_release_notes : "described by"
    products ||--o{ product_ideas : collects
    product_ideas ||--o{ product_idea_votes : "voted by"
    product_ideas ||--o{ product_idea_requests : "asked for by"
```

| Table | Key constraints and indexes | First release |
|---|---|---|
| products, product_projects | Unique `(tenant_id, key)`; unique `(tenant_id, project_id)`: a project works for one product until S-2064. | 0.35 |
| product_goals, product_initiatives | `horizon` = now, next, later. Goals in two levels. Initiatives are deleted softly for 90 days. | 0.35 |
| product_initiative_items, product_backlog_items | Unique `(tenant_id, issue_id)`: a task is in one initiative and in one order at most. | 0.35 |
| product_releases | Sums of a release that is out are kept in `result`, by project. `shares` holds the percent of the time people have for it, only where it is not 100. | 0.35 |
| product_release_notes | One row per version; the draft has no version. A published version does not change. | 0.35 |
| product_ideas, product_idea_votes, product_idea_requests | Unique `(idea_id, user_id)`; public answer and internal note are two columns. Votes of contacts come with S-2071. | 0.35 |
| product_events | History of initiatives, releases and ideas. | 0.35 |
| product_roadmap_shares | What a shared link shows (S-1937); the link itself is one of the core. | 0.35 |
| scores (RICE, WSJF, MoSCoW, value and effort) | Planned with S-1940. | open |

---

## 20. Licensing

```mermaid
erDiagram
    license_plans {
        ulid id PK
        string key
        string edition
        string name_string
        int term_months
        int price_lock_months
        bool is_founding
        json included_addons
        bool active
    }
    license_price_regions {
        ulid id PK
        string key
        json country_codes
        char3 currency
    }
    plan_prices {
        ulid id PK
        ulid license_plan_id FK
        ulid license_price_region_id FK
        string billing_period
        string item_type
        decimal unit_price
        char3 currency
        date valid_from
        date valid_to
    }
    license_partners {
        ulid id PK
        ulid company_id
        string tier
        int discount_ppm
        bool white_label_rights
    }
    license_customers {
        ulid id PK
        ulid company_id
        ulid license_partner_id FK
        ulid portal_contact_id
        string status
    }
    license_orders {
        ulid id PK
        ulid license_customer_id FK
        ulid quote_id
        ulid invoice_id
        string channel
        string status
        json requested_items
    }
    subscriptions {
        ulid id PK
        ulid license_customer_id FK
        ulid license_plan_id FK
        string status
        string channel
        string billing_period
        char3 currency
        date term_start
        date term_end
        date renewal_date
        date price_locked_until
        string mor_subscription_ref
    }
    subscription_items {
        ulid id PK
        ulid subscription_id FK
        string item_type
        int quantity
        decimal unit_price
    }
    subscription_events {
        ulid id PK
        ulid subscription_id FK
        string change_type
        json before_state
        json after_state
        ulid invoice_id
        datetime occurred_at
    }
    license_signing_keys {
        string kid PK
        string algorithm
        text public_key
        string status
        datetime activated_at
        datetime retired_at
    }
    licenses {
        ulid id PK
        ulid subscription_id FK
        string serial
        string status
        text token
        string signing_key_id FK
        json entitlements
        date valid_from
        date expires_at
        date grace_until
        ulid supersedes_license_id FK
    }
    activation_codes {
        ulid id PK
        ulid license_id FK
        hash code_hash UK
        string code_hint
        datetime expires_at
        datetime used_at
    }
    activations {
        ulid id PK
        ulid license_id FK
        string instance_id
        enc domain
        string status
        datetime activated_at
        datetime deactivated_at
        datetime last_check_in_at
    }
    license_check_ins {
        bigint id PK
        ulid activation_id FK
        string product_version
        int full_users
        int light_users
        datetime received_at
    }
    mor_events {
        ulid id PK
        string provider
        string provider_event_id
        string event_type
        json payload
        string status
        datetime processed_at
    }
    renewal_reminders {
        ulid id PK
        ulid subscription_id FK
        int days_before
        datetime sent_at
    }
    instance_licenses {
        ulid id PK
        string instance_id
        bigint serial
        text token
        string edition
        string status
        json entitlements
        date expires_at
        datetime verified_at
        datetime last_check_in_at
    }

    license_plans ||--o{ plan_prices : "priced in"
    license_price_regions ||--o{ plan_prices : "regionalizes"
    license_partners ||--o{ license_customers : resells
    license_customers ||--o{ license_orders : places
    license_customers ||--o{ subscriptions : holds
    license_plans ||--o{ subscriptions : "subscribed as"
    subscriptions ||--o{ subscription_items : includes
    subscriptions ||--o{ subscription_events : "history of"
    subscriptions ||--o{ licenses : "issued as"
    subscriptions ||--o{ renewal_reminders : reminds
    license_signing_keys ||--o{ licenses : signs
    licenses ||--o{ licenses : supersedes
    licenses ||--o{ activation_codes : "activated with"
    licenses ||--o{ activations : "bound to"
    activations ||--o{ license_check_ins : reports
```

The licensing module runs on the PROJEKTRA instance; its tables are tenant-owned by the PROJEKTRA tenant. `instance_licenses` is instance-scoped and exists on every installation (it stores the license applied to that installation). `license_signing_keys` holds public keys only; private keys stay in a key file or KMS outside the database.

| Table | Key constraints and indexes | First release |
|---|---|---|
| license_plans, plan_prices, license_price_regions | Prices are data. Founding Customer plan: Business edition, 24-month price lock. | 0.9 |
| license_customers | Unique `(tenant_id, company_id)`; linked to CRM company. | 0.9 |
| license_orders | Channel 1 (direct) links quote and invoice. | 0.9 |
| subscriptions, subscription_items, subscription_events | `status` = pending_payment, active, past_due, cancelled, expired. Every change logged. | 0.9 |
| licenses | Unique `(tenant_id, serial)`. Token status (inside the signed `PTKL1` token, ADR-0003) = active, pending_payment (14-day window), trial; row lifecycle adds expired, revoked, superseded. Every reissue (payment received, renewal, seat change) is a new row with a higher serial that supersedes the previous one; tokens are never edited. | 0.9 |
| license_signing_keys | Registry of `kid` and public keys with validity and status (mirrors the public key set shipped in every release). | 0.9 |
| activation_codes | Code shown once (`PTK-XXXX-XXXX-XXXX`), stored as peppered SHA-256; revocable; attempts rate limited. | 0.9 |
| activations | Unique `(license_id, instance_id)` while active; domain encrypted (confidential customer data). | 0.9 |
| license_check_ins | Daily; contains no business data. Retention 13 months. | 0.9 |
| mor_events | Unique `(provider, provider_event_id)`: idempotent webhook processing. | 1.0 |
| renewal_reminders | Unique `(subscription_id, days_before, term_end)` via period column in physical model. | 0.9 |
| instance_licenses | Instance-scoped, one active row. | 0.9 |

---

## 21. AI

```mermaid
erDiagram
    ai_tenant_settings {
        ulid id PK
        bool enabled
        ulid enabled_by
        datetime enabled_at
        bool redact_pii_default
        string terms_version_accepted
    }
    ai_providers {
        ulid id PK
        string name
        string adapter_key
        string deployment
        string endpoint_url
        enc api_key
        string key_fingerprint
        string data_region
        string status
        datetime key_rotated_at
    }
    ai_models {
        ulid id PK
        ulid ai_provider_id FK
        string model_key
        json capabilities
        bigint input_price_micro
        bigint output_price_micro
        char3 price_currency
        int context_tokens
    }
    ai_use_cases {
        string key PK
        string module_key
        string risk_class
        bool requires_approval
        string min_edition
        string first_release
    }
    ai_use_case_settings {
        ulid id PK
        string ai_use_case_key FK
        bool enabled
        ulid ai_provider_id FK
        ulid ai_model_id FK
        bool auto_run_allowed
        ulid ai_prompt_template_id FK
    }
    ai_data_categories {
        string key PK
        string name_string
        string sensitivity
        bool personal_data
    }
    ai_policies {
        ulid id PK
        string module_key
        string ai_data_category_key FK
        bool allowed
        bool redact_pii
        ulid updated_by
    }
    ai_usage_limits {
        ulid id PK
        string scope_type
        string scope_ref
        string period
        int max_requests
        bigint max_tokens
        bigint max_cost_minor
        char3 currency
        bool hard_stop
    }
    ai_usage_counters {
        ulid id PK
        ulid ai_usage_limit_id FK
        string period_key
        int requests
        bigint tokens_in
        bigint tokens_out
        bigint cost_minor
    }
    ai_requests {
        ulid id PK
        ulid user_id
        string actor_type
        string ai_use_case_key FK
        string module_key
        ulid ai_provider_id FK
        ulid ai_model_id FK
        json data_categories
        bool redaction_applied
        string subject_type
        ulid subject_id
        ulid automation_rule_run_id
        hash input_hash
        hash output_hash
        int tokens_in
        int tokens_out
        bigint cost_minor
        string status
        int latency_ms
        datetime created_at
    }
    ai_request_payloads {
        ulid ai_request_id PK
        enc prompt
        enc output
        datetime expires_at
    }
    ai_approvals {
        ulid id PK
        ulid ai_request_id FK
        string subject_type
        ulid subject_id
        string status
        ulid decided_by
        hash final_output_hash
        bool edited
        datetime decided_at
    }
    ai_prompt_templates {
        ulid id PK
        string ai_use_case_key FK
        string key
        string source
        ulid current_version_id
    }
    ai_prompt_template_versions {
        ulid id PK
        ulid ai_prompt_template_id FK
        string locale
        int version_no
        text body
        json variables
        ulid created_by
    }
    ai_feedback {
        ulid id PK
        ulid ai_request_id FK
        ulid user_id
        int rating
        text comment
    }

    ai_providers ||--o{ ai_models : offers
    ai_use_cases ||--o{ ai_use_case_settings : "configured by"
    ai_providers ||--o{ ai_use_case_settings : serves
    ai_models ||--o{ ai_use_case_settings : "selected in"
    ai_data_categories ||--o{ ai_policies : "governed by"
    ai_usage_limits ||--o{ ai_usage_counters : "measured by"
    ai_use_cases ||--o{ ai_requests : invokes
    ai_providers ||--o{ ai_requests : handles
    ai_models ||--o{ ai_requests : runs
    ai_requests ||--o| ai_request_payloads : "retains"
    ai_requests ||--o| ai_approvals : "approved by"
    ai_requests ||--o{ ai_feedback : "rated by"
    ai_use_cases ||--o{ ai_prompt_templates : "prompted by"
    ai_prompt_templates ||--o{ ai_prompt_template_versions : "versioned as"
    ai_prompt_templates ||--o{ ai_use_case_settings : "used in"
```

| Table | Key constraints and indexes | First release |
|---|---|---|
| ai_tenant_settings | Unique `(tenant_id)`; absent row or `enabled` false = no AI call possible (ADR-0009). | Tables 0.9 (empty), feature 1.0 |
| ai_providers | API key encrypted with the tenant data key; only the fingerprint is shown. `deployment` = cloud, self_hosted. No vendor names in code paths outside adapters. | 1.0 |
| ai_use_cases, ai_data_categories | Instance-scoped catalogs declared by modules (`module.json` `ai.use_cases`, `ai.data_categories`). | 1.0 |
| ai_use_case_settings | Unique `(tenant_id, ai_use_case_key)`. | 1.0 |
| ai_policies | Unique `(tenant_id, module_key, ai_data_category_key)`; default deny. | 1.0 |
| ai_usage_limits, ai_usage_counters | `scope_type` = tenant, module, user. Unique `(ai_usage_limit_id, period_key)`; counters incremented atomically before the call (reservation) and corrected after. | 1.0 |
| ai_requests | Index `(tenant_id, created_at)`, `(tenant_id, user_id, created_at)`, `(tenant_id, ai_use_case_key)`. Every call, including blocked and failed ones. Also mirrored as an `audit_log` entry. | 1.0 |
| ai_request_payloads | Optional retention (default off, max 30 days), encrypted; purged by job. | 1.0 |
| ai_approvals | Unique `(ai_request_id)`; required for customer-facing and financial use cases. | 1.0 |
| ai_prompt_templates, versions | Layered (system and tenant). Unique `(ai_prompt_template_id, locale, version_no)`. | 1.0 |

As built in 1.0 (migration `2026_12_12_140000_create_ai_tables`), four tables do the work, because nothing yet needs more:

- `ai_settings` is `ai_tenant_settings` together with `ai_usage_limits`: cost per month, calls per day, calls per day and person. Counters are counted from `ai_requests` under a lock of the settings row, so there is no `ai_usage_counters`.
- `ai_providers` holds one model per row with its prices; several models of a provider are several rows.
- `ai_use_cases` is `ai_use_case_settings` with `ai_policies`: switch, provider, allowed data categories (default none) and calls per day. Use cases and categories are declared in code (`App\Ai\UseCase`).
- `ai_requests` holds the decision of the person as well (`accepted`, `decided_by`, `decided_at`); `cost_micro` counts millionths of a minor unit, an exact integer. Texts are never kept, so there is no `ai_request_payloads`.

Prompts are strings (`<module>:ai.<name>_prompt`) and are changed per language like all other texts, so there are no prompt tables.

---

## 22. Reporting and dashboards

```mermaid
erDiagram
    dashboards {
        ulid id PK
        ulid owner_id
        string scope
        string name
        json layout
    }
    dashboard_widgets {
        ulid id PK
        ulid dashboard_id FK
        string widget_key
        string module_key
        json config
        json position
    }
    saved_reports {
        ulid id PK
        ulid owner_id
        string report_key
        string name
        json definition
        bool is_shared
    }
    report_schedules {
        ulid id PK
        ulid saved_report_id FK
        string cron
        json recipients
        string format
        bool active
        datetime last_run_at
    }
    report_runs {
        ulid id PK
        ulid report_schedule_id FK
        string status
        ulid file_id
        datetime started_at
    }
    project_health_rules {
        ulid id PK
        string scope_type
        ulid scope_id
        string metric
        json thresholds
    }
    project_health_snapshots {
        ulid id PK
        ulid project_id
        date snapshot_date
        string health
        json metrics
    }
    controlling_period_facts {
        ulid id PK
        ulid project_id
        ulid contract_id
        ulid work_package_id
        string period_key
        int planned_minutes
        int actual_minutes
        int billable_minutes
        bigint cost_minor
        bigint revenue_minor
        bigint invoiced_minor
        bigint eac_minor
        datetime computed_at
    }

    dashboards ||--o{ dashboard_widgets : shows
    saved_reports ||--o{ report_schedules : "delivered by"
    report_schedules ||--o{ report_runs : produces
    project_health_rules ||--o{ project_health_snapshots : evaluates
```

| Table | Key constraints and indexes | First release |
|---|---|---|
| dashboards, dashboard_widgets | Widgets declared by modules (extension point). | 0.9 (getting started, personal), 1.2 (shared, advanced) |
| saved_reports, report_schedules, report_runs | Report builder output XLSX/PDF. | 1.2 |
| project_health_rules, project_health_snapshots | Traffic light; unique `(project_id, snapshot_date)`. | 0.9 (default rule), 1.2 (configurable) |
| controlling_period_facts | Read model rebuilt from events (time approved, invoice finalized, incoming invoice assigned); unique `(tenant_id, project_id, contract_id, work_package_id, period_key)`. Keeps p95 under 300 ms with 100,000 entries. | 0.9 (budget consumption), 1.2 (EAC) |

---

## 23. Integration, import and onboarding

```mermaid
erDiagram
    import_jobs {
        ulid id PK
        string source
        ulid file_id
        json mapping
        bool dry_run
        string status
        json stats
        ulid started_by
    }
    import_job_items {
        ulid id PK
        ulid import_job_id FK
        string source_ref
        string target_type
        ulid target_id
        string status
        text error
    }
    onboarding_progress {
        ulid id PK
        ulid user_id
        string flow
        string step_key
        datetime completed_at
        datetime skipped_at
    }
    sample_data_sets {
        ulid id PK
        string locale
        json manifest
        datetime seeded_at
        datetime removed_at
    }
    calendar_connections {
        ulid id PK
        ulid user_id
        string provider
        enc credentials
        string sync_token
        datetime last_synced_at
    }
    payment_provider_accounts {
        ulid id PK
        string provider
        string mode
        enc credentials
        bool active
    }
    data_subject_requests {
        ulid id PK
        string subject_type
        ulid subject_id
        string kind
        string status
        ulid result_file_id
        datetime completed_at
    }

    import_jobs ||--o{ import_job_items : processes
```

| Table | Key constraints and indexes | First release |
|---|---|---|
| import_jobs, import_job_items | Unique `(import_job_id, source_ref)`; mapping from source IDs to Projektrack IDs makes re-runs idempotent. Sources: csv_clients (0.9), spreadsheet_reports (0.10), previous_tool (1.0), tracker_export, wiki_export, plan_xml (1.3). | 0.9 |
| onboarding_progress | Unique `(tenant_id, user_id, flow, step_key)`; tenant-level steps have `user_id` NULL. | 0.9 |
| sample_data_sets | Removal deletes exactly the manifest's rows. Built as `sample_records`: kind, id and given name of each record; `sample_set` keeps the sample of an empty company and that of the service desk (S-1988) apart. | 0.9 |
| calendar_connections | CalDAV, Microsoft 365, Google (described as calendar connectors). | 1.3 |
| payment_provider_accounts | Tenant is the merchant. | 1.1 |
| data_subject_requests | GDPR/CCPA export and erasure respecting retention. | 0.9 |

SaaS control plane data (instances, regions, rollout waves, backups, tenant routing, partner accounts) lives in a separate control plane database operated by PROJEKTRA and is not part of the product schema (ADR-0006).

---

## 24. Entity count summary

| Domain | Entities |
|---|---|
| Core A: tenancy, identity, access | 21 |
| Core B: platform services | 13 |
| Core C: files, documents, sharing, integration | 16 |
| CRM | 13 |
| Projects | 18 |
| Time | 17 |
| Rates | 10 |
| Service reports | 12 |
| Quotes | 9 |
| Invoicing A | 20 |
| Invoicing B | 16 |
| Work | 24 |
| Workflow engine | 13 |
| Automation, approvals, SLA | 18 |
| Service desk | 22 |
| Absences | 14 |
| Knowledge | 11 |
| Product | 15 |
| Licensing | 17 |
| AI | 15 |
| Reporting and dashboards | 8 |
| Integration, import, onboarding | 7 |
| **Total** | **328** |

---

## 25. Cross-module contracts

Modules never read or write another module's tables. They interact through:

1. **Domain events**, written to `outbox_events` in the same transaction as the change and dispatched after commit to in-process listeners, the queue, automation triggers and webhooks. Events are versioned (`schema_version`); a consumer must tolerate unknown fields. Payloads carry IDs and the minimum facts needed; consumers fetch more through contracts and permissions.
2. **Query and command contracts** (PHP interfaces in the core `Contracts` namespace, for example `TimeEntryQuery`, `RateResolver`, `TaxEngine`, `DocumentRenderer`, `WorkflowRuntime`, `AiGateway`). When the providing module is disabled, a null implementation returns empty results or a clear "module disabled" error.

### 25.1 Domain events

| Event | Publisher | Consumers | First release |
|---|---|---|---|
| TenantCreated | core | onboarding, licensing (seat counting), country packs (seed defaults) | 0.9 |
| UserInvited, UserActivated, UserDeactivated | core | licensing (seat count), notifications, absences, service desk (queues) | 0.9 |
| RoleChanged, PermissionsChanged | core | audit, search (permission filters), AI (field access cache) | 0.9 |
| ModuleEnabled, ModuleDisabled | core | navigation, scheduler, automation (suspend rules of disabled module) | 0.9 |
| SettingChanged | core | caches, audit | 0.9 |
| CompanyCreated, CompanyUpdated | crm | licensing (license customer), crm_activities projection, search | 0.9 |
| CompanyTaxStatusChanged | crm | invoices (tax preview for drafts), quotes | 0.9 |
| ProjectCreated, ProjectStatusChanged | projects | time, work (default board), knowledge (space), automation, reporting | 0.9 |
| ContractCreated, ContractChanged | projects | rates, service desk (quotas, SLA), invoices (recurring plans) | 0.9 |
| ContractBudgetThresholdReached | projects | notifications, automation, AI (risk alerts) | 0.9 |
| WorkPackageMoved, WorkPackageClosed | projects | time (booking validation), gantt, reporting | 0.9 |
| TimeEntryBooked, TimeEntryChanged | time | rates (valuation), reporting, service desk (quota), automation | 0.9 |
| TimesheetSubmitted | time | workflow/approvals, notifications, automation | 0.9 |
| TimesheetApproved (TimeEntryApproved per entry) | time | rates (freeze valuation), service reports, invoices (billable pool), reporting | 0.9 |
| TimesheetRejected | time | notifications | 0.9 |
| TimeEntryCorrected | time | rates, reporting, service reports (flag affected versions) | 0.9 |
| PeriodLocked, PeriodUnlocked | time | invoices, audit, reporting | 0.9 |
| RecurringBookingProposed | time | notifications | 0.10 |
| ExpenseSubmitted, ExpenseApproved | time | invoices (rebillable pool), reporting | 0.10 |
| RateRuleChanged | rates | time (revalue unapproved entries), quotes (price hints) | 0.9 |
| ServiceReportGenerated | service_reports | notifications, automation | 0.9 |
| ServiceReportApproved (version frozen) | service_reports | time (billing_status reported), invoices (create invoice from report) | 0.9 |
| ServiceReportSignedOff, ServiceReportCommented | service_reports | notifications, automation, invoices | 1.0 |
| QuoteSent, QuoteDeclined, QuoteExpired | quotes | crm timeline, automation, licensing (orders) | 0.10 |
| QuoteAccepted | quotes | projects (create project, contract, WBS), rates (rules), licensing (order), work and knowledge (optional board and space) | 0.10 |
| InvoiceFinalized | invoices | time and expenses (billing_status invoiced), licensing (pending-payment license), einvoicing, reporting, audit, accounting export | 0.9 |
| InvoiceSent | invoices | crm timeline, automation | 0.9 |
| InvoiceCancelled | invoices | time and expenses (release claims), licensing (revoke or adjust), reporting | 0.9 |
| PaymentRecorded, InvoicePaid | invoices | licensing (activate license), reporting, automation, AI (payment matching feedback) | 0.9 |
| InvoiceOverdue (not built) | invoices (scheduler) | dunning, automation, notifications | 0.10 |
| DunningNoticeIssued (not built) | dunning | crm timeline, licensing (past due) | 0.10 |
| EInvoiceGenerated, EInvoiceValidationFailed | einvoicing | invoices (block finalize or send), notifications | 0.9 |
| IncomingInvoiceReceived | einvoice_inbound | AI (extraction, coding proposal), notifications | 0.10 |
| IncomingInvoiceAssigned | einvoice_inbound | reporting (project cost), projects (budget consumption) | 0.10 |
| AbsenceRequested | absences | workflow/approvals, notifications | 0.10 |
| AbsenceApproved, AbsenceCancelled | absences | time (target hours), planning, gantt (auto-scheduling), work (sprint capacity), service desk (deputy reassignment), automation | 0.10 |
| HolidayCalendarChanged | absences | workflow (business calendars), SLA (recompute due dates), time | 0.10 |
| IssueCreated, IssueUpdated, IssueFieldChanged | work | automation, notifications, search, service desk, product (rollups) | 1.0 |
| IssueTransitioned (WorkflowTransitioned for other entities) | workflow | automation, SLA timers, service desk (CSAT on resolve), notifications, product | 1.0 |
| CommentAdded | work, knowledge | automation, notifications, service desk (public reply by email), SLA (first response) | 1.0 |
| SprintStarted, SprintCompleted | work | reporting (velocity), product (release burnup) | 1.0 |
| ApprovalRequested, ApprovalGranted, ApprovalRejected | workflow | originating module (time, absences, service desk, quotes, invoices), notifications, automation | 1.0 |
| AutomationRuleFailed, AutomationLimitReached | automation | notifications (rule owner), audit | 1.0 |
| SlaWarningReached, SlaBreached | sla (workflow) | automation (escalation), notifications, reporting | 1.1 |
| ServiceRequestCreated, ServiceRequestResolved | servicedesk | automation, SLA, CSAT, AI (triage), support quota | 1.1 |
| InboundEmailReceived | servicedesk | servicedesk (thread or create), automation | 1.1 |
| SupportQuotaLow | servicedesk | notifications (account manager), automation | 1.1 |
| CsatSubmitted | servicedesk | reporting, automation | 1.1 |
| PagePublished, PageUpdated | knowledge | search, AI (summaries, answers index), service desk (deflection) | 1.3 |
| product.idea_submitted, product.idea_answered (`Happened`) | product | notifications (requester feedback), automation | 1.2 |
| product.released (`Happened`) | product | knowledge (release notes page), notifications, shared roadmap | 1.2 |
| SubscriptionChanged | licensing | invoices (seat change invoice), licensing (refresh license) | 0.9 |
| LicenseIssued, LicenseActivated, LicenseExpired, LicenseRevoked | licensing | notifications (activation email), crm timeline, audit | 0.9 |
| LicenseCheckInReceived | licensing | licensing (true-up warnings), reporting (MRR/ARR) | 0.9 |
| MorWebhookReceived | licensing | licensing (subscription sync) | 1.0 |
| AiRequestCompleted, AiRequestBlocked | ai | audit, usage counters, originating module | 1.0 |
| AiOutputApproved, AiOutputRejected | ai | originating module (send reply, save quote lines, save booking) | 1.0 |
| AiPolicyChanged, AiProviderChanged | ai | audit, notifications (admins) | 1.0 |
| FileUploaded, FileScanCompleted | core | originating module, incoming invoices, AI (extraction) | 0.9 |
| SharedLinkAccessed | core | audit, notifications (optional) | 0.9 |

### 25.2 Contract rules

- Events are named in past tense, scoped by module, and never removed in a minor release; breaking payload changes increment `schema_version` and both versions are published for one minor release.
- Every consumer is idempotent (keyed by `outbox_events.id`), because the dispatcher guarantees at-least-once delivery.
- Events that cross a permission boundary (webhooks, automation, AI) are filtered by the receiving actor's permissions and field permissions before payload data leaves the module.
- Financial consumers (invoices, licensing) react to events but re-read the authoritative state through the contract inside their own transaction before writing.
