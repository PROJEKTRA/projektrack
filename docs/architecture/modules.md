# Projektrack module catalog

Status: Phase 0 baseline, 16.11.2026. Owner: solution architecture. Mechanism: ADR-0002.

The core (`core`) is always active. Every other entry below is a module with its own `module.json`, migrations, language files, permissions and tests. Community modules live in `/modules/<Key>`, commercial modules in `/ee/modules/<Key>`. Module keys are stable identifiers and never change; display names are string identifiers (`<key>:module_name`).

Editions: **C** = Community (AGPL-3.0), **B** = Business, **E** = Enterprise, **P** = Partner, **V** = vendor-only (runs on the PROJEKTRA instance, not sold). A higher edition always includes the lower ones.

"Requires" lists hard dependencies (foreign keys allowed, module cannot be enabled without them). "Optional" lists soft integrations used through events and contracts when the other module is enabled.

## 1. Catalog

| Key | Name | Edition | Requires | Optional | First release | Permissions |
|---|---|---|---|---|---|---|
| core | Core platform | C | (none) | (none) | 0.9 | `core.admin`, `core.users.manage`, `core.roles.manage`, `core.settings.manage`, `core.modules.manage`, `core.strings.customize`, `core.audit.view`, `core.audit.export`, `core.files.upload`, `core.api_tokens.manage`, `core.shared_links.manage`, `core.branding.manage`, `core.license.manage`, `core.data_requests.manage` |
| onboarding | Onboarding and setup | C | core | crm, projects | 0.9 | `onboarding.workspace.run`, `onboarding.sample_data.manage`, `onboarding.import.run` |
| crm | Customers and contacts | C | core | invoices, quotes | 0.9 | `crm.view`, `crm.manage`, `crm.contacts.manage`, `crm.tax_profile.manage`, `crm.price_lists.manage`, `crm.export` |
| projects | Projects, contracts and work packages | C | core, crm | timesheets, gantt, work | 0.9 | `projects.view`, `projects.create`, `projects.manage`, `projects.members.manage`, `projects.contracts.manage`, `projects.wbs.manage`, `projects.budget.view`, `projects.templates.manage` |
| rates | Rates and price rules | C | core, crm, projects | timesheets, quotes | 0.9 | `rates.view_sales`, `rates.view_cost`, `rates.manage`, `rates.exchange_rates.manage`, `rates.job_roles.manage` |
| timesheets | Time tracking | C | core, projects, rates | work, servicedesk, absences | 0.9 | `timesheets.view`, `timesheets.book`, `timesheets.book_for_others`, `timesheets.approve`, `timesheets.view_rates`, `timesheets.set_rate`, `timesheets.lock_period`, `timesheets.correct`, `timesheets.recurring.manage`, `timesheets.working_time.manage`, `timesheets.view_utilization` (no role has it from the start) |
| service_reports | Service reports | C | core, projects, timesheets | invoices, signoff | 0.9 | `service_reports.view`, `service_reports.generate`, `service_reports.approve`, `service_reports.view_amounts`, `service_reports.templates.manage`, `service_reports.batch.run`, `service_reports.import` |
| invoices | Invoicing and payments | C | core, crm | timesheets, service_reports, quotes, expenses | 0.9 | `invoices.view`, `invoices.create`, `invoices.finalize`, `invoices.approve`, `invoices.cancel`, `invoices.tax_override`, `tax.legal_notice.override`, `invoices.payments.record`, `invoices.numbering.manage`, `invoices.export` |
| taxpack_de | Country pack Germany | C | core, invoices | absences | 0.9 | `taxpack_de.manage` |
| taxpack_ba | Country pack Bosnia and Herzegovina | C | core, invoices | absences | 0.9 | `taxpack_ba.manage` |
| taxpack_eu | Country pack EU generic | C | core, invoices | (none) | 0.9 | `taxpack_eu.manage` |
| einvoicing | E-invoice creation and validation (ZUGFeRD/Factur-X, XRechnung) | C | core, invoices | (none) | 0.9 | `einvoicing.generate`, `einvoicing.validate`, `einvoicing.send`, `einvoicing.settings.manage` |
| licensing | Licensing and license portal | V | core, crm, invoices | quotes | 0.9 | `licensing.view`, `licensing.plans.manage`, `licensing.subscriptions.manage`, `licensing.licenses.issue`, `licensing.licenses.revoke`, `licensing.keys.manage`, `licensing.revenue.view` |
| quotes | Quotes and costing | C | core, crm, projects, timesheets, rates, service_reports, invoices | none | 0.13 | `quotes.view`, `quotes.create`, `quotes.send`, `quotes.approve`, `quotes.convert` (costs: `rates.view_cost`) |
| expenses | Expenses and travel | C | core, projects | invoices | 0.13 | `expenses.view`, `expenses.submit`, `expenses.approve`, `expenses.types.manage` |
| absences | Absence calendar | C | core | projects, timesheets, workflow, planning | 0.13 | `absences.request`, `absences.approve`, `absences.view_team`, `absences.view_reasons`, `absences.manage` |
| einvoice_inbound | Incoming e-invoices | B | core, crm, projects, timesheets, rates, service_reports, invoices | | 0.13 | `einvoice_inbound.view`, `einvoice_inbound.receive`, `einvoice_inbound.assign`, `einvoice_inbound.mailbox.manage` |
| dunning | Dunning | B | core, crm, projects, timesheets, rates, service_reports, invoices | automation | 0.13 | `dunning.view`, `dunning.run`, `dunning.levels.manage` |
| accounting_export | Accounting exports (CSV, IIF; DATEV from 1.3) | C (CSV), B (DATEV) | core, invoices | einvoice_inbound | 0.10 | `accounting_export.run`, `accounting_export.settings.manage` |
| bank | Bank accounts, statements, payments and cash book (ADR-0011) | C | core | invoices, expenses | 0.17 | `bank.view`, `bank.accounts.manage`, `bank.import`, `bank.match`, `bank.cash.write` |
| signoff | Customer sign-off | B | core, crm, projects, timesheets, rates, service_reports | workflow | 0.13 | `signoff.request`, `signoff.view_evidence` |
| workflow | Workflow engine and designer | C | core | work, servicedesk, absences, quotes, invoices | 1.0 | `workflow.view`, `workflow.design` (also publishes and moves items; approvals come with the automation) |
| automation | Automation (basic: event triggers, simple actions) | C | core, workflow | ai | 1.0 | `automation.view`, `automation.manage`, `automation.run_manual`, `automation.logs.view` |
| automation_pro | Automation (scheduled rules, branching, delays, approvals, template library) | B | core, projects, timesheets, automation | ai_pro | 1.0 | `automation_pro.send`, `automation_pro.connections.manage`, `automation_pro.service_actor.manage` |
| work | Tasks, boards, backlog, sprints, PQL | C | core, projects, workflow | timesheets, product | 1.0 | `work.view`, `work.create`, `work.edit`, `work.delete`, `work.transition`, `work.assign`, `work.comment`, `work.bulk_edit`, `work.boards.manage`, `work.sprints.manage`, `work.custom_fields.manage`, `work.issue_types.manage` |
| gantt | Gantt (basic) | C | core, projects | absences, work | 1.0 | `gantt.view`, `gantt.edit` |
| taxpack_us | Country pack United States (sales tax, US formats, holidays) | C | core, invoices | absences | 1.0 | `taxpack_us.manage`, `taxpack_us.nexus.manage` |
| ai | AI provider layer and basic assists (off by default) | C | core | timesheets, quotes, automation | 1.0 | `ai.settings.manage`, `ai.providers.manage`, `ai.policies.manage`, `ai.usage.view`, `ai.use`, `ai.approve_output` |
| ai_pro | AI actions in automation, proposal drafts, service desk, finance and controlling assists | B | core, ai | automation_pro, servicedesk, einvoice_inbound | 1.0 | `ai_pro.use_advanced`, `ai_pro.auto_run.manage` |
| quote_drafts | Drafts of quotes with AI | B | core, ai, projects, rates, quotes | | 0.13 | none of its own |
| command_window | Assistant: typed commands and documents become filled forms, a person confirms each | B | core, ai, projects | work, invoices, quotes, crm, timesheets, expenses, absences, rates | 0.30 | none of its own (`ai.use` and the rights of the action) |
| imports | Imports (clients CSV in core; previous work tool 1.0; other project and wiki tools, project plan files 1.3) | C | core, projects | work, wiki | 1.0 | `imports.run`, `imports.view_logs` |
| sso_enterprise | SAML and SCIM | E | core | (none) | 1.0 | `sso_enterprise.manage` |
| white_label | Full white label (remove "Powered by", custom login, sender domain) | E (B as add-on) | core | (none) | 1.0 | `white_label.manage` |
| servicedesk | Service desk and customer portal | B | core, crm, projects, work, workflow | absences, timesheets | 0.32 | `servicedesk.view_queues`, `servicedesk.agent`, `servicedesk.reply_public`, `servicedesk.request_types.manage`, `servicedesk.sla.manage`, `servicedesk.reports.view`, `servicedesk.mailboxes.manage`, `servicedesk.portal.manage`, `servicedesk.portal.invite`, `servicedesk.portal.use` (the only right an account of a customer can hold) |
| payment_links | Online payment links for tenant invoices | B | core, invoices | (none) | 1.1 | `payment_links.manage`, `payment_links.providers.manage` |
| gantt_pro | Advanced Gantt (critical path, baselines, auto-scheduling, portfolio) | B | core, projects, gantt | absences | 1.2 | `gantt_pro.baselines.manage`, `gantt_pro.portfolio.view` |
| planning | Planned hours of people on work packages, capacity against plan (S-1925, S-1926); hours to work come from `TeamHours`, who sees figures of people from `PeoplePrivacy` | B | core, projects, timesheets | absences, rates | 0.34 | `planning.view`, `planning.plan` |
| product | Product roadmaps, ideas and prioritization (ADR-0014) | B | core, projects, work | crm, service desk | 0.35 | `product.view`, `product.manage`, `product.ideas.submit`, `product.ideas.manage`, `product.roadmaps.share` |
| controlling | Earned value and forecast of projects (S-1918), revenue of customers and projects (S-1920) and expected revenue (S-2032); own dashboards (S-2048), reports to take along (S-2049), sharing (S-1922) and reports by mail (S-1924). It reads the figures and contracts of other modules; it keeps only the layout of dashboards and the schedules | B | core, crm, projects, timesheets, rates | invoices, quotes | 0.34 | `controlling.view`, `controlling.share` |
| controlling_pro | Advanced controlling, dashboards and report builder | B | core, projects, timesheets | invoices, einvoice_inbound | 1.2 | `controlling_pro.view_margin`, `controlling_pro.reports.manage`, `controlling_pro.dashboards.share` |
| multi_company | Multi-company console | E | core | (none) | 1.2 | `multi_company.view`, `multi_company.manage` |
| wiki | Knowledge base | C | core | projects, work, servicedesk | 1.3 | `wiki.view`, `wiki.edit`, `wiki.spaces.manage`, `wiki.templates.manage`, `wiki.import` |
| mcp | MCP server | B | core | timesheets, work, service_reports | 1.3 | `mcp.connect`, `mcp.clients.manage` |
| calendar_sync | Calendar sync (ICS in absences from 0.10; CalDAV and calendar connectors) | C (ICS, CalDAV), B (connectors) | core | absences | 1.3 | `calendar_sync.connect` |
| partner_console | Partner console | P | core, licensing | white_label | 2.0 | `partner_console.view`, `partner_console.manage` |
| marketplace | Public plugin SDK and marketplace | C | core | (none) | 2.0 | `marketplace.install`, `marketplace.review_capabilities` |
| peppol | Peppol transmission | B | core, einvoicing | einvoice_inbound | 2.0 | `peppol.manage` |
| fiscal_ba | Fiscalization Bosnia and Herzegovina | C | core, invoices, taxpack_ba | (none) | 2.0 | `fiscal_ba.manage` |

Notes:
- Field permissions (for example `field:time_entries.sales_amount`, `field:quote_lines.unit_cost_minor`) are declared by modules in `field_permissions` and appear in the permission matrix with risk hints. A declaration can name a module permission (for example `timesheets.view_rates`) that grants read access to the field, so admins grant one permission instead of many fields. No module declares a field yet; before the first one, `FieldGate` has to ask for the roles of the person looked as while somebody views the program as another role (S-1786).
- The Light set is owned by the core, not by module manifests, because it decides what a customer pays: `timesheets.view`, `timesheets.book`, `timesheets.approve`, `expenses.view`, `expenses.submit`, `expenses.approve`, `absences.request`, `absences.approve`, `work.view`, `work.transition`, `work.comment`, `core.files.upload`. A user is Light while every permission their global and project roles grant is in this set, and Full otherwise (ADR-0003); a role's licensed user type is derived the same way.
- `permission_info` says what Admin > Roles shows beside a permission (S-1785): why it deserves a second look (`risk`), whether it opens rates, costs or amounts (`sensitive`), without which others it does nothing (`needs`) and whether a role in a project can give it (`project`). Name and explanation are the strings `<module>:rights.<permission without its module, dots as _>` and the same with `_help`; every permission needs both in every language.
- `role_defaults` and `project_role_defaults` suggest grants for the role templates. They are applied once, when a tenant first enables the module. A permission added by a later module version is granted to no role until an admin grants it (deny by default).
- Edition gating is checked at enable time and on every request (expired commercial license: read-only).

## 2. module.json schema

Every module ships `module.json` in its root. The registry validates it against the schema below on install and on every update; an invalid manifest blocks installation with a readable error.

Example:

```json
{
  "$schema": "https://schemas.projektrack.example/module.schema.json",
  "key": "timesheets",
  "name_string": "timesheets:module_name",
  "description_string": "timesheets:module_description",
  "version": "1.0.0",
  "core": "^0.9 || ^1.0",
  "edition": "community",
  "vendor": "projektra",
  "requires": ["core", "projects", "rates"],
  "optional": ["work", "servicedesk", "absences"],
  "conflicts": [],
  "permissions": [
    "timesheets.view",
    "timesheets.book",
    "timesheets.approve",
    "timesheets.view_rates"
  ],
  "field_permissions": [
    { "entity": "time_entries", "field": "sales_amount", "default": "hidden", "risk": "financial", "permission": "timesheets.view_rates" }
  ],
  "role_defaults": {
    "employee": ["timesheets.view", "timesheets.book"],
    "controller": ["timesheets.view", "timesheets.approve", "timesheets.view_rates"]
  },
  "project_role_defaults": {
    "project_lead": ["timesheets.approve"]
  },
  "navigation": [
    { "label_string": "timesheets:nav", "route": "timesheets.index", "icon": "clock", "permission": "timesheets.view" }
  ],
  "settings_schema": "settings.schema.json",
  "capabilities_required": ["db.read", "db.write", "files.write", "mail.send"],
  "events": {
    "publishes": ["TimeEntryBooked", "TimesheetSubmitted", "TimesheetApproved"],
    "consumes": ["AbsenceApproved", "RateRuleChanged"]
  },
  "contracts": {
    "provides": ["TimeEntryQuery"],
    "uses": ["RateResolver"]
  },
  "extension_points": {
    "provides": ["timesheets.row_actions"],
    "uses": ["core.dashboard_widgets", "automation.triggers"]
  },
  "ai": {
    "use_cases": ["timesheets.improve_description", "timesheets.booking_suggestions"],
    "data_categories": ["time_descriptions", "project_metadata"]
  },
  "feature_flags": ["timesheets.calendar_view"],
  "signature": "signature.json"
}
```

JSON Schema (draft 2020-12):

```json
{
  "$schema": "https://json-schema.org/draft/2020-12/schema",
  "$id": "https://schemas.projektrack.example/module.schema.json",
  "title": "Projektrack module manifest",
  "type": "object",
  "additionalProperties": false,
  "required": ["key", "name_string", "version", "core", "edition", "requires", "permissions"],
  "properties": {
    "$schema": { "type": "string" },
    "key": { "type": "string", "pattern": "^[a-z][a-z0-9_]{1,40}$" },
    "name_string": { "$ref": "#/$defs/stringId" },
    "description_string": { "$ref": "#/$defs/stringId" },
    "version": { "$ref": "#/$defs/semver" },
    "core": { "type": "string", "description": "Composer-style constraint on the core version." },
    "edition": { "enum": ["community", "business", "enterprise", "partner", "vendor"] },
    "vendor": { "type": "string", "pattern": "^[a-z][a-z0-9-]{1,40}$" },
    "requires": { "$ref": "#/$defs/moduleKeys" },
    "optional": { "$ref": "#/$defs/moduleKeys" },
    "conflicts": { "$ref": "#/$defs/moduleKeys" },
    "permissions": {
      "type": "array",
      "items": { "type": "string", "pattern": "^[a-z][a-z0-9_]*(\\.[a-z][a-z0-9_]*)+$" },
      "uniqueItems": true
    },
    "permission_info": {
      "type": "object",
      "additionalProperties": {
        "type": "object",
        "additionalProperties": false,
        "properties": {
          "risk": { "enum": ["none", "money", "people", "outside", "final", "security"] },
          "sensitive": { "type": "boolean" },
          "needs": { "type": "array", "items": { "type": "string" } },
          "project": { "type": "boolean" }
        }
      }
    },
    "field_permissions": {
      "type": "array",
      "items": {
        "type": "object",
        "additionalProperties": false,
        "required": ["entity", "field", "default"],
        "properties": {
          "entity": { "type": "string", "pattern": "^[a-z][a-z0-9_]*$" },
          "field": { "type": "string", "pattern": "^[a-z][a-z0-9_]*$" },
          "default": { "enum": ["hidden", "read", "write"] },
          "risk": { "enum": ["none", "personal", "financial", "security"] },
          "permission": { "type": "string", "description": "A permission of this module that grants read access to the field." }
        }
      }
    },
    "role_defaults": { "$ref": "#/$defs/roleGrants" },
    "project_role_defaults": { "$ref": "#/$defs/roleGrants" },
    "navigation": {
      "type": "array",
      "items": {
        "type": "object",
        "additionalProperties": false,
        "required": ["label_string", "route"],
        "properties": {
          "label_string": { "$ref": "#/$defs/stringId" },
          "route": { "type": "string" },
          "icon": { "type": "string" },
          "permission": { "type": "string" },
          "group": { "type": "string" },
          "order": { "type": "integer" }
        }
      }
    },
    "settings_schema": { "type": "string", "description": "Relative path to a JSON Schema for module settings (section 3)." },
    "notifications": {
      "type": "array",
      "description": "Notification types of the module (section 4).",
      "items": {
        "type": "object",
        "additionalProperties": false,
        "required": ["type", "label_string"],
        "properties": {
          "type": { "type": "string", "pattern": "^[a-z][a-z0-9_]{1,40}\\.[a-z][a-z0-9_.]{0,79}$" },
          "label_string": { "$ref": "#/$defs/stringId" },
          "mandatory": { "type": "boolean", "default": false }
        }
      }
    },
    "capabilities_required": {
      "type": "array",
      "uniqueItems": true,
      "items": {
        "enum": [
          "db.read", "db.write", "files.read", "files.write", "mail.send", "mail.receive",
          "http.outbound", "queue.dispatch", "schedule.register", "ui.inject",
          "api.routes", "webhooks.receive", "ai.invoke", "secrets.store"
        ]
      }
    },
    "events": {
      "type": "object",
      "additionalProperties": false,
      "properties": {
        "publishes": { "$ref": "#/$defs/names" },
        "consumes": { "$ref": "#/$defs/names" }
      }
    },
    "contracts": {
      "type": "object",
      "additionalProperties": false,
      "properties": {
        "provides": { "$ref": "#/$defs/names" },
        "uses": { "$ref": "#/$defs/names" }
      }
    },
    "extension_points": {
      "type": "object",
      "additionalProperties": false,
      "properties": {
        "provides": { "$ref": "#/$defs/dottedNames" },
        "uses": { "$ref": "#/$defs/dottedNames" }
      }
    },
    "ai": {
      "type": "object",
      "additionalProperties": false,
      "properties": {
        "use_cases": { "$ref": "#/$defs/dottedNames" },
        "data_categories": {
          "type": "array",
          "items": { "type": "string", "pattern": "^[a-z][a-z0-9_]*$" },
          "uniqueItems": true
        }
      }
    },
    "feature_flags": { "$ref": "#/$defs/dottedNames" },
    "signature": { "type": "string", "description": "Relative path to the detached Ed25519 signature file over the module archive checksum list." }
  },
  "$defs": {
    "stringId": { "type": "string", "pattern": "^[a-z][a-z0-9_]*:[a-z0-9_.]+$" },
    "semver": { "type": "string", "pattern": "^(0|[1-9]\\d*)\\.(0|[1-9]\\d*)\\.(0|[1-9]\\d*)(-[0-9A-Za-z.-]+)?$" },
    "moduleKeys": {
      "type": "array",
      "items": { "type": "string", "pattern": "^[a-z][a-z0-9_]{1,40}$" },
      "uniqueItems": true
    },
    "names": {
      "type": "array",
      "items": { "type": "string", "pattern": "^[A-Z][A-Za-z0-9]+$" },
      "uniqueItems": true
    },
    "dottedNames": {
      "type": "array",
      "items": { "type": "string", "pattern": "^[a-z][a-z0-9_]*(\\.[a-z][a-z0-9_]*)+$" },
      "uniqueItems": true
    },
    "roleGrants": {
      "type": "object",
      "description": "Role template key to the permissions of this module suggested for it.",
      "propertyNames": { "pattern": "^[a-z][a-z0-9_]{0,63}$" },
      "additionalProperties": { "$ref": "#/$defs/dottedNames" }
    }
  }
}
```

Validation rules beyond the schema (enforced by the registry):
- `requires` must form an acyclic graph; every required module must be installed and enabled first. Disabling a module that others require is refused with a plain-language list of dependents.
- Every permission must start with the module key (or `field:` for field permissions declared separately). The only exception is the reserved `tax.` namespace, owned by the tax engine shipped with the `invoices` module (for example `tax.legal_notice.override`, ADR-0004).
- Fields with risk `financial` or `security` must default to `hidden`. A field's `permission` and every permission in `role_defaults` and `project_role_defaults` must be declared in the module's own `permissions`.
- Every string identifier used in the manifest must exist in the module's `lang/en` and `lang/bs` files.
- A module with `edition` other than `community` loads only when the installed license covers it; otherwise it is installed but not enableable.
- Third-party modules (`vendor` not `projektra`) display their `capabilities_required` to the admin, who must approve them before enabling; the approval is stored in `tenant_modules.approved_capabilities` and audited.

## 3. settings.schema.json (S-0912)

A module's settings are a JSON Schema (draft 2020-12) object; Admin > Settings renders one form per module from it, validates input against it and shows the defaults. The core declares its own in `resources/settings/settings.schema.json`.

```json
{
  "type": "object",
  "properties": {
    "week_start": {
      "type": "string",
      "default": "monday",
      "enum": ["monday", "sunday"],
      "x-enum-labels": ["timesheets:settings.week_start.monday", "timesheets:settings.week_start.sunday"],
      "x-label": "timesheets:settings.week_start.label",
      "x-help": "timesheets:settings.week_start.help"
    },
    "max_hours_per_day": { "type": "integer", "default": 12, "minimum": 1, "maximum": 24, "x-label": "timesheets:settings.max_hours.label" }
  }
}
```

- Supported keywords: `type` (`string`, `integer`, `number`, `boolean`, each optionally with `null`), `default`, `enum`, `minimum`, `maximum`, `maxLength`, `pattern`, `description`. Extensions: `x-label` and `x-help` (string identifiers, required label), `x-enum-labels` (one identifier per enum value), `x-null-label`, `x-options` (`languages`, `formats`, `timezones`: lists the application provides) `x-secret` (plain strings only: stored encrypted, never sent to the browser, an empty input keeps the stored value, audited by name only; S-0909) and, for the core only, `x-tenant-attribute` (`default_locale`, `timezone`: the value lives on the tenant record).
- A schema with any other keyword or type, an invalid `pattern` or a path outside the module directory is refused when it is read: that module's settings are left out and the problem is logged; the core and all other pages keep working.
- Values are read with `app(App\Settings\Settings::class)->get('<module>.<name>')`. Only values that differ from the default are stored (`settings`, scope `tenant`), so a changed default in a module update applies to every tenant that kept it. Changes are audited as `settings.changed` with the changed names and their old and new values (settings hold no personal data or secrets).

## 4. Notifications (S-0912)

- A module declares its types in `module.json` (`notifications`), each under its own key (`timesheets.week_submitted`); types under another key are ignored. Only core types can be mandatory (security notices, always e-mailed); a module's `mandatory` flag is ignored, so no module can override a user's or the organization's choice.
- A notification extends `App\Notifications\AppNotice`: `type()`, `message()` (a string identifier), optional `arguments()`, `url()` (a path inside the application) and `subject()`. It is stored in-app for the bell and Notifications page and e-mailed unless the user turned the type off in Settings > Notifications or the organization turned e-mail off (`core.email_notifications`).
- Texts are written in the recipient's language: in-app when shown, e-mail when sent. Whether to e-mail and the e-mail itself are decided in the recipient's tenant, whoever sends. Arguments are escaped, so user data in an e-mail stays text and never becomes a link. E-mails contain no images from other servers, no tracking pixels and links exactly as given; changed e-mail choices are audited (`notifications.preferences_changed`, types only).
## 5. REST API (S-0913)

- Routes live under `/api/v1` and accept personal access tokens only. Each route needs a scope (`scope:<module>:<access>`) and the same permission as the UI (`permission:`); the tenant comes from the host as for web requests.
- A module declares its scopes in `module.json`: `"api_scopes": [{"scope": "timesheets:read", "label_string": "timesheets:api.scopes.read"}]`, each under its own key.
- Every controller action of an API route carries `#[App\Api\ApiOperation]` (summary, scope, permission, request and response schemas). `php artisan projektrack:api:openapi` writes `docs/api/openapi.json`; CI (`--check`) fails on an undocumented route or an out-of-date document.
