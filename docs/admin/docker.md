# Running Projektrack with Docker Compose

For operators of the Docker Compose profile and of managed instances (S-0923, infrastructure profiles sections 4 and 7). All files are in `deploy/docker/`.

## What runs

| Service | Image | Job |
|---|---|---|
| `proxy` | Caddy | The only service with published ports (80, 443). Automatic TLS, mandatory headers, no `Server` header, no access log. |
| `app` | Projektrack | Nginx and PHP-FPM as an unprivileged user, read-only root file system. |
| `worker` | Projektrack | Queue worker (mails, notifications). |
| `scheduler` | Projektrack | Scheduled tasks (system check, audit verification). |
| `migrate` | Projektrack | Runs on every start: migrations, permission catalog, database rights. Then exits. It migrates an empty database, but an existing one only inside `deploy/docker/projektrack update`, after the snapshot; a `docker compose up` with a newer image stops with a message that points there. It refuses a database of a newer release. |
| `backup` | Projektrack | Encrypted backups every 6 hours, kept 14 days. |
| `db` | MariaDB 11.4 | Data volume, not reachable from outside. |
| `redis` | Valkey 8 | Cache and queue, password protected, internal only. |

Two networks: `frontend` (proxy, app, worker, scheduler; the worker needs it to send mail) and the internal `backend` without internet access (database, cache, migrations, backups). The proxy cannot reach the database. It has a fixed address that the application trusts as its only proxy; Docker hands out other addresses only from the upper half of the network, so no container can take it.

Two database accounts: `projektrack_migrator` owns the schema; the application runs as `projektrack`, which reads and writes rows, cannot change the schema and can only add to the audit log. The database root password is random and never needed.

Not yet in the stack: Meilisearch, Gotenberg, MinIO and Reverb. The application uses its built-in fallbacks for them (infrastructure profiles section 2).

## Requirements

Ubuntu 24.04 LTS, Docker Engine 27 or newer with Compose v2, 2 vCPU, 4 GB RAM, 40 GB disk, ports 80 and 443 reachable, and a DNS name pointing to the host. Harden the host as in infrastructure profiles section 7 (SSH keys only, firewall, unattended upgrades).

Preparing a new server step by step (host, DNS, edge proxy, mail, staging): [server.md](server.md).

## First installation

1. Get the release. Unpack the verified ZIP (`docs/admin/releases.md`) and put `SHA256SUMS`, `SHA256SUMS.sig` and `projektrack-X.Y.Z.image.txt` of the same release into an empty folder. Before a signed release exists, build the image from the repository root: `docker build -f deploy/docker/Dockerfile -t projektrack:local .`
2. In `deploy/docker/`, write the secrets once:

   ```
   ./setup.sh --domain app.example.com --email ops@example.com --release /path/to/folder
   ```

   It checks the signature with the keys of the ZIP (`resources/release/public-keys.txt`) and takes the image named there. If the image does not fit its signature, nothing is written or started. An image you built yourself has no signature: give it with `--image projektrack:local` instead of `--release`.

   This writes `.env` and `backup-identity.txt` (both readable by you only), and the folder `backups/`. Every secret is generated; the script refuses to overwrite an existing `.env`. If the network `172.31.240.0/24` is in use on the host, add `--network 10.99.7` (the first three parts of a free private /24 network). Build from a clean checkout: everything in the folder that is not excluded ends up in the image.
3. Enter the mail server in the `MAIL_` lines of `.env`. The default is implicit TLS on port 465 (`MAIL_SCHEME=smtps`). If the host cannot reach port 465 (some providers block it on new servers), use STARTTLS: `MAIL_SCHEME=smtp` and `MAIL_PORT=587`, and keep `MAIL_REQUIRE_TLS=true`, so mail is refused rather than sent readable when the TLS offer is stripped on the way. `projektrack:tenant:create` refuses to run while no mail server is set.
4. Move `backup-identity.txt` off the host into the password vault, together with a copy of `.env`. Without both, no backup can be restored.
5. Start the stack: `docker compose up -d`. Caddy obtains the certificate on the first request.
6. Create the tenant and its first administrator:

   ```
   docker compose exec app php artisan projektrack:tenant:create --slug=acme --name="Acme d.o.o." \
     --domain=app.example.com --admin-email=admin@example.com --admin-name="Ana Admin" \
     --locale=bs --country=BA --currency=BAM --timezone=Europe/Sarajevo
   ```

   The administrator receives a setup link by mail, valid for 60 minutes, and sets their own password and second factor. The link is never shown to the operator. If it expires, the administrator uses "Forgot password" on the sign-in page.
7. Check from outside: `docker compose exec app php artisan projektrack:doctor`.

The certificate is published in Certificate Transparency logs; choose an unobvious host name (infrastructure profiles section 7).

A server with IPv6: see [Visitors over IPv6](#visitors-over-ipv6) before you publish an AAAA record.

## Visitors over IPv6

Sign-in limits, the audit log and the sign-in networks need the real address of each visitor. With the file `compose.ipv6.yaml` the network of the stack has IPv6 too, and a visitor over IPv6 keeps the own address. The line `COMPOSE_FILE=compose.yaml:compose.ipv6.yaml` in `.env` chooses it; `setup.sh` writes it when the server has a way to the internet over IPv6. Before you publish an AAAA record beside the A record, read the point about the sign-in networks below.

- **An instance that runs already:** run `docker compose down`, put the line `COMPOSE_FILE=compose.yaml:compose.ipv6.yaml` into `.env`, then `docker compose up -d`: Docker changes a network only when it makes it anew. Your data stays. Behind the edge proxy leave the `.env` of the instance as it is and put the same line into `deploy/edge/.env`. The network `edge` can be made anew only while no other application uses it, so first run `docker compose down` in the folder of each application, then in `deploy/edge/`, add the line, and start them again in the opposite order. To switch IPv6 off again, do the same without `:compose.ipv6.yaml`.
- **A server without IPv6, or IPv6 switched off in Docker** (`"ip6tables": false` in `/etc/docker/daemon.json`): leave `compose.ipv6.yaml` out and publish an A record only, no AAAA record. Docker would pass visitors over IPv6 on with the one address of its own gateway: one person with wrong passwords would lock out all of them, and a list of sign-in networks would let in everybody or nobody.
- **Lists of sign-in networks (Admin > Sign-in networks):** browsers prefer IPv6. If a company lets people in from its IPv4 addresses only, the whole office is shut out as soon as the AAAA record is there. So first ask every company with such a list to add its IPv6 network, usually a /56 or /48 from its provider; the page suggests the /64 of the person who looks. A single IPv6 address is no good in a list, because devices change it by themselves, often every day. If somebody is shut out all the same, see [Nobody gets in after the office got a new address](#nobody-gets-in-after-the-office-got-a-new-address).
- **People who come from the inside with IPv6 addresses of a private network (`fc00::/7`):** Projektrack takes such an address for the gateway of Docker and warns. If your people really come with one, name only the networks of Docker in `.env`, for example `PROXY_NETWORKS=172.31.240.0/24` (in edge mode also `,172.31.250.0/24`), and the system check stays quiet.

The system check warns when a sign-in of the last day came with an address of the internal networks (`PROXY_NETWORKS`, set by `compose.yaml`), and while your own address arrives like that, the sign-in networks cannot be switched on. The application believes only the proxy (`PROXY_IP`, and `EDGE_PROXY_IP` in edge mode) when it names the address of a visitor, over IPv4 and IPv6 alike; what a visitor writes into such a header counts for nothing.

## Several applications on one server (edge proxy)

By default the stack owns ports 80 and 443. To run Projektrack at `app.example.com` and other applications at other subdomains of the same host, a shared edge proxy (`deploy/edge/`) owns the ports instead: one Caddy that obtains the certificate of every host name and passes each one on to its application over the Docker network `edge`. Projektrack then runs in edge mode: its proxy publishes no port, serves plain HTTP inside the network `edge` with the same headers, and trusts only the fixed address of the edge proxy to pass on the client address and HTTPS. Sign-in limits and `HEALTH_ALLOWED_IPS` keep seeing the real client address. Edge mode needs Docker Compose 2.24 or newer.

On a fresh Ubuntu host (requirements as above):

1. DNS: an A record for every host name (for example `app.example.com` and `other.example.com`) pointing to the host. For IPv6 see [Visitors over IPv6](#visitors-over-ipv6).
2. Start the edge stack once, in `deploy/edge/`:

   ```
   echo 'ACME_EMAIL=ops@example.com' > .env
   docker compose up -d
   ```

   It creates the network `edge` (`172.31.250.0/24`, edge proxy at `172.31.250.10`). If that network is in use on the host, set `EDGE_SUBNET`, `EDGE_IP_RANGE` and `EDGE_PROXY_IP` in this `.env` (the address below the range, like the defaults) and give the same address to `setup.sh` with `--edge-ip`. Keep `deploy/edge/` next to `deploy/docker/`: it uses the header snippet `deploy/docker/headers.caddy`.
3. Add the site file of Projektrack in `deploy/edge/`: `cp sites/projektrack.caddy.example sites/projektrack.caddy`, replace `app.example.com` in both places with your host name, then `docker compose restart edge`. Do not add `encode` to it: Projektrack compresses static files only.
4. Install Projektrack as in "First installation", with `--edge` in step 2:

   ```
   ./setup.sh --domain app.example.com --email ops@example.com --image projektrack:local --edge
   ```

   This also writes `COMPOSE_FILE=compose.yaml:compose.edge.yaml`, `EDGE_PROXY_IP` and `EDGE_ALIAS` into `.env`, so every `docker compose` call in `deploy/docker/` and every `./projektrack` command (backup, restore, update) uses edge mode without further options. `ACME_EMAIL` stays required, although the edge proxy obtains the certificates.
5. Continue with steps 3 to 7 of "First installation". While the Projektrack proxy is stopped, for example during an update, the edge proxy answers 502 with the mandatory headers.

Another application on a subdomain: let its web service join the external network `edge` under an alias and without published ports (an example is in `deploy/edge/sites/other-app.caddy.example`). Copy that example to `sites/other-app.caddy`, fill in host name and alias, add the A record and run `docker compose restart edge` in `deploy/edge/`. The edge proxy has no admin interface, so a change of a site file needs this restart; it drops open connections for a moment.

A second Projektrack instance on the same host: a second copy of the release in its own folder, `setup.sh` there with `--edge` and a network of its own (for example `--network 172.31.241`), then in its `.env` a `COMPOSE_PROJECT_NAME` and an `EDGE_ALIAS` of its own, and a second site file in `deploy/edge/sites/` that forwards to that alias. Two instances with the same alias would share requests between them.

Warning: set `COMPOSE_PROJECT_NAME` in the `.env` of the second instance before its first `docker compose up`. Without it, the second instance uses the project name `projektrack` and takes over the containers and volumes of the default instance.

An existing instance moves to edge mode like this: free the ports with `docker compose stop proxy` in `deploy/docker/`, do steps 2 and 3, add the three lines `COMPOSE_FILE`, `EDGE_PROXY_IP` and `EDGE_ALIAS` to its `.env` as `setup.sh --edge` writes them, and run `docker compose up -d` in `deploy/docker/`.

## Limits and rights of each part

Every part may use only so much memory, so many processors and so many processes. One that wants more is stopped and started again by itself, and the others go on. The values are upper limits that fit a server with 4 GB; to change one, put the line into `.env` and run `docker compose up -d`. Together they come to about 4.75 GB, without `clamav`, `validator` and a second instance: the limits hold back one part that fails, but not several that grow at the same moment. On a server with 4 GB that also carries staging, keep some swap and look at `docker stats` now and then.

| Part | Memory | Processors | Processes |
|---|---|---|---|
| `proxy` | `PROXY_MEMORY=256m` | `PROXY_CPUS=1` | `PROXY_PIDS=200` |
| `app` | `APP_MEMORY=1536m` | `APP_CPUS=2` | `APP_PIDS=300` |
| `worker`, `scheduler`, `migrate`, `backup`, `restore`, `snapshot`, each | `JOB_MEMORY=512m` | `JOB_CPUS=1` | `JOB_PIDS=200` |
| `db` | `DB_MEMORY=1g` | `DB_CPUS=2` | `DB_PIDS=500` |
| `redis` | `REDIS_MEMORY=512m` | `REDIS_CPUS=1` | `REDIS_PIDS=100` |
| `clamav` | `CLAMAV_MEMORY=4g` | `CLAMAV_CPUS=1` | `CLAMAV_PIDS=200` |
| `validator` | `VALIDATOR_MEMORY=1g` | `VALIDATOR_CPUS=1` | `VALIDATOR_PIDS=200` |
| `edge` (in `deploy/edge/.env`) | `EDGE_MEMORY=256m` | `EDGE_CPUS=1` | `EDGE_PIDS=200` |

A server with one processor: Docker refuses more processors than there are, so set `APP_CPUS=1` and `DB_CPUS=1`.

**The cache when it is full.** It takes at most `REDIS_MAXMEMORY` (256 MB), half of its part, because writing its file anew can need as much again. When that is reached it drops nothing, neither locks of the sign-in nor waiting jobs, but takes nothing new: nobody can sign in, no mail and no other job is accepted, and pages can fail until there is room. The system check warns when it is four fifths full. For more room put both lines into `.env`, for example `REDIS_MEMORY=1g` and `REDIS_MAXMEMORY=512mb`, and run `docker compose up -d`.

Rights that stay, and why:

- `proxy` and `edge`: `NET_BIND_SERVICE`, to answer on the ports 80 and 443.
- `clamav`: `CHOWN`, `DAC_OVERRIDE`, `FOWNER`, `SETGID` and `SETUID`; it starts as root and hands over to its own user.
- All others, the database and the cache too: none. They do not start as root, no part can gain a right later, and their file system cannot be written. The database writes only to its data, its folder for temporary files and the folder of its socket, the cache only to its data.

Every image is named with its digest, so nobody can put another one in its place. That also means that `docker compose pull` brings no repaired web server, database or cache any more: these come with the files of each release, see [Updates](#updates).

## E-invoices by the official rules

Before an e-invoice is issued, Projektrack checks it against the schema and its own rules. The official rules of EN 16931 and XRechnung need software that plain webspace does not have. On a server of your own you can run it beside Projektrack; every invoice issued as an e-invoice is then checked there as well, and one that breaks an official rule is not issued.

1. Make the folder `deploy/docker/validator` and put into it, from their releases on GitHub (`itplr-kosit/validator` and `itplr-kosit/validator-configuration-xrechnung`), the KoSIT validator 1.6.3 as `validator.jar`, and the configuration for XRechnung of 2026-08-31, unpacked, as the folder `rules`. Everyone must be able to read them (`chmod -R a+rX validator`). Compare both files with these SHA-256 sums before you use them (`sha256sum <file>`):

```text
799e64befca97d4080e03608c80b85dd5a5ecc5f4ae4f35d1116ec2855b9a7c9  validator-1.6.3-standalone.jar
2530cd107c414511c5d0462ec10f886910395abfca820db82e83d70bf01221a8  xrechnung-3.0.2-validator-configuration-2026-08-31.zip
```

2. Put `KOSIT_VALIDATOR_URL=http://validator:8081` into `.env`. Without the setting nothing changes, and the page of a draft says that the official rules are not checked.
3. Start it and hand the setting to the application: `docker compose --profile einvoice up -d`. On an instance installed before 0.28.0, first copy the new `compose.yaml` from the verified release ZIP.

The whole invoice goes to this address and to no other. The service asks for no password, so it sits on the internal network of the stack, publishes no port and has no way to the internet. Never enter the address of a service on the internet. The system check (**Administration** > **System check**) says whether it answers. When it gives no answer within 10 seconds, it is not asked again for half a minute, and the invoice can still be issued after the own checks; its page then says, for your company only, that the official check is missing. Cancellations and credit notes are not asked, so what was issued can always be taken back. An XRechnung in the form UBL is checked against the schema in the form CII, from which it is made; only this service checks the UBL itself. New rules come out about twice a year; the new folder must still know the version of XRechnung that Projektrack writes (3.0), otherwise nothing is checked and the invoices say so: replace the folder and run `docker compose --profile einvoice restart validator`.

## Reports of security problems

Set `SECURITY_CONTACT` in `.env` to an e-mail address or an https page of your own, and `/.well-known/security.txt` tells whoever finds a security problem where to report it, and until when the address holds (always the next 30 days). It names neither product nor version. Without the setting the address is not found, like any other unknown one. In the Docker stack run `docker compose up -d` again afterwards.

## Own addresses of organizations

An administrator can open the workspace at an address of the organization's own domain, under Admin > Address: they enter it, make two entries at the domain provider (TXT as the proof, CNAME to this server) and choose Check now. Only then does the address open the workspace.

So that such an address gets a certificate by itself, let the web server ask the application first:

1. Create a secret, for example with `openssl rand -hex 32`, and set it as `CERTIFICATE_KEY` in `.env`.
2. Run `docker compose up -d`.

The answer is yes only for a proved address of an active workspace; without the secret nobody gets an answer. Without the setting everything stays as it is: only the main address of the stack is served.

Behind a shared edge proxy do both steps for the instance, then follow the steps at the top of `deploy/edge/sites/own-addresses.caddy.example`. One instance per edge proxy can have own addresses.

When the domain of an address changed hands, its new owner cannot enter it. Free it with `docker compose exec app php artisan projektrack:tenant:release-address projects.example.com`.

Every Monday the `scheduler` checks where the own addresses lead. When one leads elsewhere at two looks in a row, the administrators of that organization get a notice, once. Nothing is removed by itself. A protection service in front of the address looks the same and needs no action.

## Companies sign up by themselves (optional)

Off by default. When it is on, a company opens its workspace at `https://<domain>/signup`. It gets a mail with a link, and only the link opens the workspace, at a random address below the domain. What nobody confirms is deleted after 24 hours.

1. Set `DOCTOR_OPERATOR_TENANT` to the slug of your own workspace, so the system check and the license stay yours when there are others.
2. Choose a domain of its own, for example `start.example.com`, never the address of a workspace. Point `start.example.com` and `*.start.example.com` to this server.
3. Set `CERTIFICATE_KEY` as described under "Own addresses of organizations": the web server then gets a certificate for the sign-up and for each new address by itself. Certificate authorities limit how many certificates one domain gets in a week, and they publish the names. If you expect many workspaces, use a wildcard certificate instead.
4. Publish your terms of use and your data processing agreement, and set `SIGNUP_TERMS_URL` and `SIGNUP_PROCESSING_URL` to their addresses. Whoever signs up must accept them; the audit log of the workspace keeps which addresses were accepted. Until then the system check warns.
5. Set `SIGNUP_DOMAIN=start.example.com` and run `docker compose up -d`.

A workspace opened this way holds three active people (`SIGNUP_PEOPLE` for new ones) and the Community modules, also when your installation has a license. To change that for one workspace:

```
docker compose exec app php artisan projektrack:tenant:people abc123.start.example.com 10
```

`all` instead of a number removes the limit and gives the workspace the modules of your license. As long as it has a limit of people, such a workspace has room for 1 GB of files; without one it is 10 GB.

It writes to 50 addresses a day at most, in the name of your installation, so no stranger sends spam with your mail server. At most 20 workspaces open in a day (`SIGNUP_PER_DAY`); the system check says when the limit is reached.

## Health check

`GET /health` answers `OK` only to the addresses in `HEALTH_ALLOWED_IPS` (default: the container itself). Add the address of your monitoring host, comma-separated, and run `docker compose up -d` again. The `app` container reports its own health to Docker.

## Backups

The `backup` service writes a folder `backups/<UTC time>/` every 6 hours (`BACKUP_INTERVAL_HOURS`) and removes folders older than 14 days (`BACKUP_KEEP_DAYS`). Each folder holds:

- `database.sql.gz.age`: the database,
- `files.tar.gz.age`: uploaded files and keys from the storage volume (no caches or logs),
- `SHA256SUMS`: checksums of both,
- `SHA256SUMS.hmac`: a signature of the checksums with `BACKUP_HMAC_KEY` from `.env`.

Both files are encrypted to the public key in `.env` while they are written; nothing unencrypted reaches the disk. Only the private key in the vault can decrypt them, so copying the folder off-site (for example with `rsync` or `rclone` from the host) keeps it confidential. Because the public key is not secret, anyone could encrypt a backup of their own; the signature is what proves that a backup comes from this instance, and a restore refuses any backup without a valid one.

Today backups stay on the host until you copy them off-site yourself. Set that up from day one for a managed instance (second EU location, infrastructure profiles section 7). The `backup` container turns unhealthy when the last success is older than the interval plus one hour; monitor that state.

A backup now: `docker compose exec backup projektrack-backup run`.

## Restore drill

Rehearse monthly on a scratch host, and restore the same way after a loss. CI runs this drill on every change (`tests/docker/stack.sh`).

1. On the new host, put the vault copies of `.env` and `backup-identity.txt` into `deploy/docker/` (`chmod 600` both), and the backup folders into `backups/`. The same `APP_KEY` is needed, or encrypted values cannot be read.
2. Start only the database and cache: `docker compose up -d db redis`
3. Restore one backup into the empty instance:

   ```
   docker compose --profile restore run --rm restore restore 20261123T020000Z
   ```

   The script checks the signature and the checksums and decrypts both files once as a trial before it writes anything. It refuses to write into a database or storage volume that holds data. `BACKUP_HMAC_KEY` in `.env` must be the one of the instance the backup came from.
4. Start everything: `docker compose up -d`. The `migrate` service brings the schema to the version of the image and sets the database rights.
5. Remove `backup-identity.txt` from the host again.

Targets for managed instances: RPO 6 hours, RTO 4 hours (business hours).

## Nobody gets in after the office got a new address

A company can let people in from its own networks only (**Admin** > **Sign-in networks**). When its address changes, set `SIGN_IN_ADDRESSES=off` in `.env` and run `docker compose up -d`. Everybody then gets in again, in every company of this installation. Correct the list, take the line out again, and the lists count as before; the system check warns until then. Behind a proxy the lists work only when exactly this proxy is named in `TRUSTED_PROXIES`.

## When somebody else knows `APP_KEY`

The key comes from `.env` beside `compose.yaml`, so you change it there:

1. Make a backup. In `.env`, copy the value of `APP_KEY` to `APP_PREVIOUS_KEYS` (add the line; more keys are separated by commas), and put a new one into `APP_KEY`: `echo "base64:$(openssl rand -base64 32)"`.
2. `docker compose up -d`
3. `docker compose exec app php artisan projektrack:key:rotate --values-only --sign-out`. Without `--sign-out` people stay signed in.
4. Ten minutes later run it once more with `--values-only` alone.

What stays, what ends and which copies to keep: see the same heading in [plain-hosting.md](plain-hosting.md).

## Logs

Containers log to Docker (`docker compose logs`), rotated at 10 x 10 MB per container. No log contains request paths, because paths can carry one-time tokens (password reset, shared links): access logs leave them out, Nginx logs only critical errors and Caddy's request error entries are switched off. For 90-day retention on managed instances, ship the Docker logs to the host's journal.

With `MAIL_MAILER=log` no mail leaves: every mail, including setup and password reset links, is written to the log of the `worker` service. Use that setting on test instances with synthetic data only.

## Updates

Download `SHA256SUMS`, `SHA256SUMS.sig` and `projektrack-X.Y.Z.image.txt` of the release into an empty folder on the host, then in `deploy/docker/`:

```
./projektrack update /path/to/folder
```

The command:

1. verifies the signature with the release keys of the running version (`docs/admin/releases.md`), takes the image digest from the verified file, and refuses a version that is not newer than the running one;
2. checks the health and the disk space, takes an encrypted backup, enables maintenance mode, ends running requests and jobs and stops the background services;
3. takes a local snapshot of database and files, then runs the migrations of the new version (visitors see the maintenance page);
4. stops the proxy, starts the new version, checks its health and opens it again.

If a step fails, it restores the snapshot, starts the previous version, checks its health and ends with exit code 1. The snapshot is needed because the private key of the backups is off the host; it sits in its own Docker volume only while an update runs.

If the new version is healthy but a service does not start afterwards, there is no rollback any more, because users may already have written data; the command says so.

**After every update, copy the files too.** Copy `deploy/docker/` and `deploy/edge/` from the verified release ZIP over yours and run `docker compose up -d` in each of the two folders you use, then `docker compose restart proxy` (in `deploy/edge/`: `docker compose restart edge`), so that the proxy reads its new files. Your `.env`, `backup-identity.txt`, `backups/` and site files stay. The versions of the web server, the database and the cache are in these files, and `./projektrack update` replaces only the image of Projektrack: whoever leaves the files as they are keeps every hole that is found in the other parts. Own changes to `compose.yaml` belong into a file of their own that `COMPOSE_FILE` names as well.

### Before you update to 0.31

- **Copy the new files of `deploy/docker/`** (and `deploy/edge/`) from the verified release ZIP, best right after the update; before it works too. The limits, the few rights of the database and the cache, the digests and IPv6 are in these files; `./projektrack update` replaces the image only. Without them everything runs as before, but nothing of this is there, and the system check does not notice when visitors come with the address of a gateway. Then run `docker compose up -d`, which makes the parts anew with your data.
- **Your `.env` stays as it is.** Every new setting has a value without it. An own `CADDY_IMAGE`, `MARIADB_IMAGE`, `VALKEY_IMAGE`, `CLAMAV_IMAGE` or `VALIDATOR_IMAGE` still counts; without one you get the image with its digest. Did you change `EDGE_SUBNET` in `deploy/edge/.env`? Then put the same line into the `.env` of the instance, so the system check knows that network.
- **A server with one processor:** put `APP_CPUS=1` and `DB_CPUS=1` into `.env` before `docker compose up -d`; Docker refuses more processors than there are.
- **A volume you once copied by hand:** the database and the cache no longer start as root, so they do not repair the owner of their files any more. If one of them does not start and names missing rights, give it its files back: `docker compose run --rm --no-deps --user 0:0 --cap-add CHOWN --cap-add DAC_OVERRIDE --entrypoint chown db -R mysql:mysql /var/lib/mysql`, and for the cache the same with `redis -R valkey:valkey /data`.
- **Visitors over IPv6:** see [Visitors over IPv6](#visitors-over-ipv6). It stays off until you switch it on.

### Before you update to 0.24

- **Deleted tasks and comments go for good.** From 0.24 on they are removed 90 days after they were deleted. The first run, in the night after the update, removes everything that was deleted more than 90 days ago, however old it is. That cannot be undone. Does somebody still need a deleted task or comment? Copy a backup from before the update off the host, because older folders are removed after 14 days; only there it still exists. Tasks with booked time keep their number and title, but lose description, comments and files.
- **A new right decides who may let rules send to the outside.** It is called `automation_pro.send` and covers the steps "Send an e-mail" and "Send to another system" of Advanced automation. The update gives it once to every role that may manage rules, so nothing stops working. By default these are administrators and project leads: check that only people who may write to the outside for the company hold these roles. A role it is taken from later does not get it back.

### When an update was interrupted

Exit code 2 means the rollback failed too: the proxy stays stopped and the snapshot is kept. A power loss leaves the file `.update-state` with the previous image. The command refuses further updates until this is resolved:

1. Stop everything that writes: `docker compose stop proxy app worker scheduler backup`, and remove leftovers with `docker rm -f projektrack-update-snapshot projektrack-update-migrate`.
2. If `.update-state` contains `committed=1`, the new version was healthy and may already hold new data: keep it and skip to step 5.
3. Set `PROJEKTRACK_IMAGE` in `.env` to `previous` from `.update-state`.
4. Restore: `docker compose --profile update run --rm snapshot projektrack-snapshot restore`. If it says that there is no complete snapshot, the database was not touched yet (without `committed=1`). If it says that the snapshot is damaged, restore the encrypted backup on a new host.
5. Start only the application, with the proxy still stopped: `docker compose up -d --no-deps app`, `docker compose exec app php artisan up`, and check `docker compose exec app wget -q -O - http://127.0.0.1:8080/health` answers `OK` (it takes a few seconds after the start).
6. Only when it is fine: `docker compose --profile update run --rm snapshot projektrack-snapshot drop`, delete `.update-state` and open the instance with `docker compose up -d`.

The snapshot holds unencrypted data, like the database volume. Exclude the volume `projektrack_snapshot` from host backups.

The names `projektrack-update-snapshot`, `projektrack-update-migrate` and `projektrack_snapshot` carry the project name. For an instance with `COMPOSE_PROJECT_NAME=<name>` in its `.env`, they are `<name>-update-snapshot`, `<name>-update-migrate` and `<name>_snapshot`.

Pre-releases such as `0.9.0-rc1` count as older than `0.9.0` and can be installed like any signed release.
The command does not update the files in `deploy/docker/` themselves; take those from the verified release ZIP after each update (see above and `docs/admin/releases.md`). It replaces the image only (`PROJEKTRACK_IMAGE` in `.env`). A new `compose.yaml` or `clamd.conf` therefore reaches your instance only when you copy it yourself: for the release 0.16.0 that is needed before `UPLOAD_CLAMD` and the profile `scan` work (see below). Keep your own changes to `compose.yaml` in mind when you copy.

## Virus scan of uploads (optional)

The profile `scan` adds ClamAV. It needs 4 GB of RAM more and downloads its signatures from the ClamAV project, which is the one call to the outside this service makes, so it is off until you turn it on.

On an instance installed before 0.16.0, first copy the new `compose.yaml` and `clamd.conf` from the verified release ZIP into `deploy/docker/`. `./projektrack update` replaces only the image: the old `compose.yaml` does not pass `UPLOAD_CLAMD` to the application and has no profile `scan`. Then:

1. Put `UPLOAD_CLAMD=tcp://clamav:3310` into `.env`. Set it only together with the scanner: while it is set and no scanner answers, every upload is refused.
2. Start it: `docker compose --profile scan up -d`. The first start downloads the signatures and can take a few minutes; the application refuses uploads until the scanner answers.
3. The Doctor (`docker compose exec app php artisan projektrack:doctor`, and the system check page of the administrator) asks the scanner PING and the EICAR test string and warns when it does not answer.

The scanner sits on its own network, which the web application, the worker and the scheduler join (the last two scan mailed invoices and run the daily check), and publishes no port. `clamd.conf` sets `AlertExceedsMax yes` and `StreamMaxLength 26M`: without them clamd calls a file over its limits clean, which the application cannot see. An infected file, and a file that could not be checked, are refused and never stored. Files stored before the scan was turned on are scanned afterwards with `docker compose exec app php artisan projektrack:files:rescan` (200 files per company and run; run it again while it reports files). A file found infected is locked, not deleted: it can no longer be downloaded or mailed, and the audit log has an entry; an administrator decides what to do with it.

## Commands

| Command | Does |
|---|---|
| `./projektrack install --domain ... --email ... --release <folder>` | Checks the signature of the image and writes the secrets (`setup.sh`) |
| `./projektrack backup` | One encrypted backup now |
| `./projektrack restore <backup>` | Restores a backup into an empty instance and starts it |
| `./projektrack update <folder>` | Update with automatic rollback |

Commands of the application run in the `app` container: `docker compose exec app php artisan <command>`. Their options and what they do are in [plain-hosting.md](plain-hosting.md) (the commands are the same):

| Command | Does |
|---|---|
| `projektrack:files:rescan` | Scans files stored before the virus scan was on; an infected file is locked, never deleted. Run by hand. |
| `projektrack:files:locked` | Lists the locked files; `--release=<id>` unlocks one only if a new scan finds it clean. Run by hand. |
| `projektrack:files:orphans` | Lists uploaded files that no record knows of; with `--delete` removes them. Run by hand. |
| `projektrack:status-reports:prune` | Empties notes and replaces addresses of mailed status reports after 90 and 365 days. The `scheduler` runs it daily. |
| `projektrack:invoices:clear-mails` | Deletes texts and extra files of mailed invoices after the time each company chose. The `scheduler` runs it daily. |
| `projektrack:service-reports:prune` | Replaces addresses of mailed service reports after 365 days. The `scheduler` runs it daily. |
| `projektrack:quotes:reminders` | Tells before a sent quote runs out. The `scheduler` runs it daily. |
| `projektrack:work:prune` | Removes tasks and comments for good that were deleted more than 90 days ago. The `scheduler` runs it daily. |
| `projektrack:addresses:look` | Tells administrators when an own address leads elsewhere at two looks in a row. The `scheduler` runs it on Mondays. |
| `projektrack:servicedesk:clocks` | Tells who has a request that its target is about to run out or has run out. The `scheduler` runs it every minute. |
