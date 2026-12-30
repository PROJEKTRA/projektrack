# Developer guide

How another program reads and writes data here, and how the program itself is put together. Every endpoint is listed on the page about the REST API; a machine reads the same list from `docs/api/openapi.json` (OpenAPI 3.1).

## The first call

1. Sign in, open the menu with your name, then **Settings** > **API tokens**. You need the right to use tokens, and two-factor authentication if your role asks for it.
2. Give the token a name, tick the scope `core:read` and create it. It is shown once. It ends after 90 days unless you choose another time, at most a year.
3. Ask who you are. Put in your own address and your own token:

```
curl https://projects.example.com/api/v1/me \
  -H "Accept: application/json" \
  -H "Authorization: Bearer YOUR_TOKEN"
```

The answer of `GET /api/v1/me`, shortened:

```json
{
    "id": "01k5x0c9m3v7q2t8r4n6w1z5ab",
    "name": "Amra Example",
    "email": "amra@example.com",
    "permissions": ["core.api_tokens.manage", "crm.view"],
    "scopes": ["core:read"]
}
```

Keep a token like a password: never in the code, never in an address. Take it back on the same page when it is no longer needed.

## Scopes and rights

A call needs two things: the **scope** of the operation on the token, and the **right** of the person the token belongs to. The token never allows more than the person may do on the pages. Each endpoint names both.

- A module has a scope to read and one to write, for example `crm:read` and `crm:write`.
- `core:admin`, `core:people` and `core:privacy` belong to the administration.
- Tokens that may issue documents (scopes that end in `:issue`) or change people and their data end after 30 days at the latest.
- What the pages confirm with a fresh code cannot be done by a connected app, only by a token a person made.

Everything happens inside one company: the one whose address you call.

## Write something

`POST /api/v1/crm/companies` adds a client. It needs `crm:write` and answers with status 201 and the new client.

```json
{
    "name": "Lipa Example",
    "kind": "customer",
    "document_locale": "en",
    "currency": "BAM",
    "payment_days": 14,
    "einvoice_format": "pdf",
    "tax": {
        "tax_status": "domestic",
        "country_code": "BA",
        "tax_number": "4200000000000"
    },
    "address": {
        "line1": "Main Street 1",
        "postal_code": "72270",
        "city": "Travnik",
        "country_code": "BA"
    }
}
```

- `domestic` means the country of your own company; the example is for one in Bosnia and Herzegovina.
- Send JSON with `Content-Type: application/json`. Files go as `multipart/form-data`.
- Fields that end in `_minor` are whole numbers in the smallest unit of the currency: 12.50 EUR is `1250`. All other amounts, prices and rates are text with decimals: a payment of 12.50 EUR is `"12.50"`. A number without decimals in such a field means whole units: `"1250"` is 1,250.00.
- Durations are whole minutes, days are `YYYY-MM-DD`, points in time are UTC.
- Identifiers are texts of 26 characters. Do not take them apart.

## When something goes wrong

Every error is JSON with a `message` in the language of the person.

| Status | What it means                                                    | What to do                           |
| ------ | ---------------------------------------------------------------- | ------------------------------------ |
| 401    | No token, or it ended or was taken back                          | Make a new one                       |
| 403    | The scope or the right is missing                                | Look at both on the endpoint         |
| 404    | It does not exist, or you may not know that it does              | Check the identifier and the project |
| 409    | Something else stands in the way, for example it is still in use | Read the message                     |
| 422    | The data is not valid                                            | Correct the fields in `errors`       |
| 429    | Too many calls                                                   | Wait as long as `Retry-After` says   |
| 503    | Maintenance                                                      | Try again later                      |

An answer with status 422 names each field:

```json
{
    "message": "The name field is required.",
    "errors": { "name": ["The name field is required."] }
}
```

A call that was refused changed nothing. After a lost connection ask first whether your change is there before you send it again.

## How many calls

A token may make 60 calls a minute, and all tokens of a person together 120. Searches with a query of their own have a lower limit. Every answer tells you where you stand:

- `X-RateLimit-Limit` and `X-RateLimit-Remaining`: the limit and what is left of it
- `Retry-After`: the seconds to wait, with status 429

Ask for lists instead of single items, and let a web hook tell you about changes instead of asking again and again.

## Pages of a list

Long lists come in pages, most of them with 50 items. Ask for the next one with `page`:

```
GET /api/v1/crm/companies?page=2&search=lipa
```

```json
{ "data": [], "page": 2, "pages": 2 }
```

Go on until `page` is `pages`. The endpoint says which filters a list knows and how long a page is.

## Figures for a report

Ask for figures instead of adding up entries yourself: then your report says what the pages say.

`GET /api/v1/figures` lists what the token may ask for: the key, the unit, the name, how it is counted, and what it can be asked by. `GET /api/v1/figures/values` answers:

```
GET /api/v1/figures/values?figures=approved_minutes,margin&by=project&from=2027-01-01&to=2027-03-31
```

- `by` takes `project`, `customer`, `person` and `month`, also several with a comma. Without it the answer is by project.
- Amounts are in the smallest unit and stand once for each currency. They are never added over currencies.
- `state` is `known` or `not_known`. With `not_known` there is no value, and `missing` says how many entries lack a rate or a cost. Do not read it as zero.
- Only projects the person may open count. A figure for which a right or a scope is missing is not in the list, and asking for it answers 403.
- A question spans 120 months at most, by month or person 24.

## Report a fault to the service desk

A program can open a request for a customer, for example when your monitoring finds a server that does not answer. The token needs `servicedesk:write`, its person the right to work on requests:

```
POST /api/v1/service-desk/requests
```

```json
{
    "company_id": "01k5x0c9m3v7q2t8r4n6w1z5ab",
    "request_type_id": "01k5x0c9m3v7q2t8r4n6w1z5ae",
    "subject": "Server srv-01 does not answer",
    "body": "No answer since 08:55.",
    "answers": { "01k5x0c9m3v7q2t8r4n6w1z5af": "srv-01" },
    "key": "alarm-77"
}
```

The answer is status 201 with `id` and `number`, for example `R-1042`.

- Send a `key` of yours for each fault, at most 64 characters. The same key of the same person never makes a second request: the answer names the first one, also days later. So a new fault needs a new key.
- `GET /api/v1/service-desk/kinds` lists the kinds and the questions of each. A question that needs an answer and has none is a 422 that names it as `answers.<id of the question>`.
- The request belongs to no contact unless you send `contact_id`. Then this contact reads it in the portal, and with `"receipt": true` gets a mail. Contacts who see all requests of the customer read it in any case: put nothing into it the customer must not know.
- An answer to the customer and a note inside are two endpoints: `POST /api/v1/service-desk/requests/{item}/messages` goes to the customer, `POST /api/v1/tasks/{issue}/comments` stays with your team.

## Web hooks

With a web hook the program calls you when something happens. An administrator adds it on the page about connections, or you do it with `POST /api/v1/connections/webhooks`:

```json
{
    "name": "Our hub",
    "url": "https://hub.example.com/hook",
    "events": ["work.created"]
}
```

The answer holds the `secret` of the signature once. `GET /api/v1/connections` lists under `events` what can be listened to. A call to you looks like this:

```json
{
    "event": "work.created",
    "at": "2027-01-15T09:30:00Z",
    "item": {
        "id": "01k5x0c9m3v7q2t8r4n6w1z5ab",
        "url": "https://projects.example.com/tasks/PRO-12"
    },
    "project": "01k5x0c9m3v7q2t8r4n6w1z5ac",
    "actor": "01k5x0c9m3v7q2t8r4n6w1z5ad",
    "details": {}
}
```

It says what happened to which item, not what is in it: ask the API for the rest, with your own rights. The one exception is the public answer to a request, below.

### Events of the service desk

| Event                       | When                                                     | In `details`                |
| --------------------------- | -------------------------------------------------------- | --------------------------- |
| `servicedesk.arrived`       | A request came: portal, mail, by hand or through the API | `number`, `channel`         |
| `servicedesk.replied`       | Your team answered the customer                          | `number`, `message`, `text` |
| `servicedesk.solved`        | The customer reads that it is solved                     | `number`                    |
| `servicedesk.target_missed` | The time for the first reply or the solution is over     | `number`, `target`          |

- `item.id` is the request: `GET /api/v1/service-desk/requests/{item}` gives the rest. `project` is empty in `servicedesk.arrived`, because the request gets its project a moment later.
- `text` is the public answer as the customer got it. It is the text of the message `message`, without its files.
- There is no event for an internal note and none for a request only the requester may see.

Check the signature before you believe a call. The header `X-Signature` holds `t=<time>,v1=<signature>`; the signature is the HMAC-SHA256 of the time, a dot and the body as it came, with your secret:

```php
preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $_SERVER['HTTP_X_SIGNATURE'] ?? '', $m);
$body = file_get_contents('php://input');
$good = $m && abs(time() - (int) $m[1]) < 300
    && hash_equals(hash_hmac('sha256', "{$m[1]}.{$body}", $secret), $m[2]);
```

- Answer with a status from 200 to 299 at once and do the work afterwards.
- Without such an answer the call comes again after 1 minute, 10 minutes, 1 hour and 6 hours, with a new time and the same `X-Call`: use it to notice a call you already had.
- After ten calls in a row that never arrived, the web hook is switched off.
- `POST /api/v1/connections/webhooks/{webhook}/try` sends you the event `ping`.

## How a module is built

The program is one application made of a core and modules. A company switches modules on and off; a module that is off has no pages, no endpoints and no jobs, and keeps its data.

| In the folder of a module | What it is                                                            |
| ------------------------- | --------------------------------------------------------------------- |
| `module.json`             | Its key, version, what it needs, its rights, scopes, menu and notices |
| `Domain/`                 | The rules and the models                                              |
| `Http/`                   | Pages and endpoints, with `routes.php`                                |
| `Database/Migrations/`    | Its tables                                                            |
| `lang/<language>/`        | Every text, at least in Bosnian and English                           |
| `resources/js/`           | The pages in the browser                                              |
| `tests/`                  | Its tests                                                             |

Rules that a test or a review enforces:

- A module never touches the tables of another one. It uses a contract of that module or listens to an event.
- `requires` names the modules it cannot do without. There are no circles.
- Every page and every endpoint names the right it needs. Without a right the answer is no.
- Every query stays inside the company of the call.
- Texts are never written in the code: each has a name such as `crm:title`.
- Whatever a person can do on a page has an endpoint. The description of the endpoints is written from the code, and a check keeps both the same.

There is no public kit for extensions from outside yet.
