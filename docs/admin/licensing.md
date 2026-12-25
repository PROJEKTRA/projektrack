# Licenses

A license is a signed text (`PTKL1...`) that an instance checks offline with the public keys of its release (S-0974, ADR-0003). Without a license an instance is Community; nothing is ever locked or deleted.

## Install a license

In the browser: **Admin > License** shows the instance id, edition, users in use and licensed, expiry and what the plan includes, and installs a license from a file or pasted text. It is open to administrators of the operator tenant with the permission `core.license.manage`. On the console:

1. `php artisan projektrack:license:show` prints the instance id (`inst_...`). Send it and the host name to PROJEKTRA. The id stays the same after an update and after a restore.
2. Put the license you receive into a file and run `php artisan projektrack:license:install <file>`. With Docker: `docker compose exec -T app php artisan ...`, with the file in the storage volume.

A license is refused if it was changed, is signed with an unknown or revoked key, belongs to another installation, has not started or has ended, or is an earlier issue of one that was installed before. The installed license then stays.

| State | Meaning |
|---|---|
| `active`, `pending_payment`, `grace` | Commercial features work. Grace follows the expiry, for the days the license names |
| `read_only`, `not_yet_valid` | Commercial features can be viewed and exported, not changed |
| `invalid` | The installed license was changed, or its key is not trusted any more: like `read_only`, with the reason in `license:show` and the log |

The state is computed from the system clock. If the clock is more than 48 hours behind a time seen earlier, `license:show` warns and the log says so; an installed license is not locked, but a new license is not installed until the clock is right again. After a clock that ran wild into the future, clear it with `UPDATE instance_state SET latest_time = NULL`. Installations with several tenants set `DOCTOR_OPERATOR_TENANT`, so that a new license is recorded in that tenant's audit log.

## Trial

**Admin > License > Start the 30 days**, or `--trial` with the first `projektrack:install`, opens all functions of Business for 30 days (PRD-LIC-10). It works once per installation, needs no license file and sends nothing. Afterwards these functions are read-only, as after the end of a license. An installation that has or had a license gets no trial.

## Order more users or a license

**Admin > License > Add users** writes the order as a text with the instance id, the address and the number of users; a person sends it. Set `LICENSE_ORDER_EMAIL` to offer an e-mail with that text, and `LICENSE_BUY_URL` (the page `/licensing/buy` of the licensor) to offer buying online.

## Issue a license (licensor)

On a trusted machine with a checkout, never on an instance:

```
export LICENSE_KEY_PASSPHRASE=...   # at least 16 characters
php ee/licensing/issue.php keygen ptk-2026-01 /safe/place/license-key.json
php ee/licensing/issue.php issue /safe/place/license-key.json payload.json > license.txt
```

`keygen` prints the entry for `config/license-keys.php`; it must be in a release before the first license of that key is installed. The key file is encrypted with the passphrase; keep both apart, and never in the repository or on GitHub. The license key is not the release key.

The payload is the example of ADR-0003 section 3. `kid` and `issued_at` are set by the tool, which also checks the result as an instance of this checkout would, and warns if the key is not in it yet. Give every new issue of the same `license_id` a higher `serial`.

Rotation: ship the new key one release before it is used, set the old one to `retired` when the new one is in use. After a compromise set it to `revoked`, ship a release, and issue every affected license anew: on instances a license whose key is revoked becomes `invalid`. Use `revoked`, never `retired`, for a stolen key: who holds it can date a license back into its validity.

## Sell a license (licensor)

On the licensor's own instance only: `VENDOR_INSTANCE=true` in `.env`, then `php artisan projektrack:modules:enable <slug> licensing`. Under "License sale":

1. Create the plan once (prices per user and term, onboarding).
2. Confirm an order: it drafts the invoice (check and issue it as usual) and opens 14 days of grace.
3. Download the file for signing, sign it on the trusted machine (`issue.php issue`), enter the license text and send it to the customer.
4. When the invoice is paid, the order asks for a new issue with the next serial: download, sign, enter, send.

The private key does not come to this instance unless you switch signing here on (below). Orders that are not paid in time are told to the managers once. When the invoice differs from the order, is credited or a payment is returned, the order is "to review" and nothing can be signed. After a partial credit, credit and refund the rest first. An invoice that is cancelled, or credited and refunded in full, is drafted again from the order at the agreed prices; an order is cancelled after its invoice. The start is today or up to 31 days back.

### More users and the next term

On the order, **Add users** drafts an invoice for the days left in the term, and **Renew now** one for the next term. Nothing changes until that invoice is paid in full; the order then asks for a new issue. One change at a time; **Withdraw the open change** takes it back (cancel an issued invoice first). Users added after the next term was paid are invoiced for that term too. The invoice of the next term names its period and is marked as billed in advance; which date of supply it needs is for your accountant (open tax question 11).

"To review" means: another amount was paid, or money was given back. The history says which. **Checked, issue the license** accepts what was paid as it is, takes back users or a term whose invoice was refunded in full, and asks for a new issue. An invoice that is not paid has to be settled first. A term goes back only after the users added in it were refunded too, and not while another change is open. A corrected invoice is followed to the one that replaces it.

**New prices** on a plan count for new orders and for the next term of licenses sold directly whose price is no longer locked. A license bought online keeps its price until it is bought anew.

Every day the order is compared with its invoices. Managers are told 60, 30 and 7 days before the end. At 30 days the invoice for the next term is drafted, unless the order does not renew by itself; a person checks and issues it. While the price is locked, the agreed prices count, afterwards those of the plan. The table above the orders shows what the licenses bring per month and year, what ends in 90 days and what was not renewed in the last 12 months.

### Sell online

A merchant of record sells in its own name, sends the buyer the invoice with the tax of the country and pays the licensor. Built in is Polar, because it pays out to companies in Bosnia and Herzegovina (checked on 11.12.2026).

1. Create a product there whose term is that of the plan (for example every 12 months), in the currency of the plan. Its price does not matter: every checkout sends the price of the plan.
2. Create an access token that may create checkouts, and a webhook to `https://<your address>/licensing/payments` with the events `order.paid`, `order.refunded`, `subscription.canceled`, `subscription.uncanceled` and `subscription.revoked`.
3. Set `POLAR_ACCESS_TOKEN` and `POLAR_WEBHOOK_SECRET` in `.env`; with `POLAR_SANDBOX=true` the payments run in the test environment of the provider. An order from a test payment is always "to review", so nothing is signed for it by itself; cancel it.
4. Create a plan with that product ID and without onboarding. The page is `/licensing/buy`; it does not exist while no plan is sold online.

Only a signed message of the provider makes an order, never the return of the buyer. An order with another amount, a refund or a change made at the provider is "to review"; **Checked, issue the license** goes on. Cancelling an order here does not end the subscription at the provider: end it there.

### Sign on this instance

Without more, every license is signed offline as above, also those bought online, and the buyer waits for it. To issue them at once, the signing key has to be here: put the key file outside the web root, readable only by the user of the queue worker, and set `LICENSE_SIGNING_KEY_FILE` and `LICENSE_SIGNING_PASSPHRASE`. Whoever takes over this server can then sign licenses. Use a key of its own for this (`keygen`), so that it can be revoked without touching the licenses signed offline.

The vendor build: `VENDOR=1 deploy/release/build-zip.sh <version> <folder>`. Every other release contains nothing of `ee/`.
