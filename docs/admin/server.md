# Preparing a server for production

For operators who set up a new cloud server for Projektrack: the host itself, DNS, the shared edge proxy, a live instance, a staging instance on the same host, mail, backups, checks and updates. The application steps are in [Running Projektrack with Docker Compose](docker.md); this guide links to them instead of repeating them.

Placeholders used below: server address `203.0.113.10`, host names `app.example.com` (live) and `staging.example.com` (staging), operator address `ops@example.com`, mail server `smtp.example.com`. Replace them with your own values.

## Requirements

- A cloud server with 2 vCPU, 4 GB RAM and 40 GB disk, a public IPv4 address and access to the provider's console and rescue system. This size carries one live and one staging instance.
- Ubuntu 24.04 LTS.
- A DNS zone in which you can add A records.
- An existing mailbox that accepts mail submission on port 587 with STARTTLS.
- A password vault for `.env`, the backup key and the mail password.
- A workstation with an SSH agent.
- A verified release of Projektrack ([releases](releases.md)). Its ZIP holds the folders `deploy/docker/` and `deploy/edge/`.

Layout on the host:

| Path | Content |
|---|---|
| `/opt/projektrack/deploy/docker` | Live instance |
| `/opt/projektrack/deploy/edge` | Shared edge proxy (ports 80 and 443) |
| `/opt/projektrack-staging/deploy/docker` | Staging instance |
| `/opt/projektrack-src` | Source tree, only for development builds before the first signed release |

## 1. Admin user and SSH key

On the workstation, create a key with a passphrase and load it into the agent:

```
ssh-keygen -t ed25519 -a 100 -C ops@workstation
ssh-add ~/.ssh/id_ed25519
```

Sign in to the new server once as `root` with the key you gave the provider, then create the user `ops`:

```
adduser --disabled-password --gecos '' ops
usermod -aG sudo ops
install -d -m 700 -o ops -g ops /home/ops/.ssh
install -m 600 -o ops -g ops /dev/null /home/ops/.ssh/authorized_keys
echo 'ssh-ed25519 AAAA...your public key... ops@workstation' >> /home/ops/.ssh/authorized_keys
echo 'ops ALL=(ALL) NOPASSWD:ALL' > /etc/sudoers.d/90-ops
chmod 440 /etc/sudoers.d/90-ops
visudo -cf /etc/sudoers.d/90-ops
```

Keep the root session open. In a second terminal, check that the new account works: `ssh ops@203.0.113.10 sudo true`. Continue as `ops` from here on.

## 2. Time zone, NTP and swap

```
sudo timedatectl set-timezone Europe/Sarajevo
sudo timedatectl set-ntp true
timedatectl
```

Expect `System clock synchronized: yes` and `NTP service: active` (systemd-timesyncd). Projektrack stores every time in UTC. On MySQL and MariaDB a new install sets `DB_TIMEZONE=+00:00` in `.env`, so the session zone does not depend on the host. An install that was written while the database server ran in another zone keeps its older values readable only without that line: do not add `DB_TIMEZONE` to such an `.env` unless the stored times were converted first. The system check warns when the session zone is not UTC. The host time zone otherwise only affects the host's own logs.

A swap file of 2 GB catches memory peaks during builds and updates:

```
sudo fallocate -l 2G /swapfile
sudo chmod 600 /swapfile
sudo mkswap /swapfile
sudo swapon /swapfile
echo '/swapfile none swap sw 0 0' | sudo tee -a /etc/fstab
```

## 3. SSH: keys only

Create `/etc/ssh/sshd_config.d/00-projektra.conf`:

```
PermitRootLogin no
PasswordAuthentication no
KbdInteractiveAuthentication no
PubkeyAuthentication yes
AllowUsers ops
MaxAuthTries 3
X11Forwarding no
```

The name matters. sshd takes the first value it reads for each setting and reads the drop-ins in name order, before the rest of `sshd_config`. Cloud images ship drop-ins of their own (for example `50-cloud-init.conf` with `PasswordAuthentication yes`). A file starting with `00-` is read first, so its values win.

Check the syntax and the values sshd really uses, then reload:

```
sudo sshd -t
sudo sshd -T | grep -Ei '^(permitrootlogin|passwordauthentication|kbdinteractiveauthentication|pubkeyauthentication|allowusers|maxauthtries|x11forwarding) '
sudo systemctl reload ssh
```

Before you close the root session, sign in again as `ops` in a new terminal. `ssh root@203.0.113.10` must now be refused.

## 4. Firewall, fail2ban, updates, audit

```
sudo apt update && sudo apt -y full-upgrade
sudo apt -y install ufw fail2ban unattended-upgrades auditd
sudo ufw default deny incoming
sudo ufw default allow outgoing
sudo ufw allow 22/tcp
sudo ufw allow 80/tcp
sudo ufw allow 443/tcp
sudo ufw allow 443/udp
sudo ufw enable
sudo ufw status verbose
```

`443/udp` is optional and only serves HTTP/3.

Docker writes its own packet filter rules for published container ports, and ufw does not see them. In this setup only the edge proxy publishes ports (80 and 443), which are open anyway. Never publish another container port on this host: database and cache stay on internal Docker networks.

fail2ban: create `/etc/fail2ban/jail.d/sshd.local`:

```
[sshd]
enabled = true
maxretry = 5
bantime = 1h
```

```
sudo systemctl enable --now fail2ban
sudo systemctl restart fail2ban
sudo fail2ban-client status sshd
```

Security updates every day:

```
sudo dpkg-reconfigure -plow unattended-upgrades
cat /etc/apt/apt.conf.d/20auto-upgrades
```

The file must contain:

```
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
```

The host does not reboot by itself. When `/var/run/reboot-required` exists, reboot in a quiet hour; the containers start again on their own.

Audit and AppArmor:

```
sudo systemctl enable --now auditd
sudo aa-status
```

`aa-status` must report that AppArmor is loaded.

## 5. Docker

Install Docker Engine and the Compose plugin from Docker's own apt repository (the Ubuntu packages are too old for edge mode, which needs Compose 2.24 or newer):

```
sudo install -m 0755 -d /etc/apt/keyrings
sudo curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
sudo chmod a+r /etc/apt/keyrings/docker.asc
echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu $(. /etc/os-release && echo "$VERSION_CODENAME") stable" | sudo tee /etc/apt/sources.list.d/docker.list > /dev/null
sudo apt update
sudo apt -y install docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
```

Create `/etc/docker/daemon.json`:

```json
{
  "log-driver": "local",
  "log-opts": { "max-size": "20m", "max-file": "5" },
  "live-restore": true,
  "no-new-privileges": true
}
```

```
sudo systemctl restart docker
sudo usermod -aG docker ops
```

Sign out and in again, then check: `docker version` and `docker compose version`.

- `live-restore` keeps containers running while the Docker daemon itself restarts, for example during a security update.
- `no-new-privileges` applies to every container, also those of other applications.
- The Projektrack and edge stacks set their own log rotation (10 x 10 MB per container). The values in `daemon.json` cover every other container.
- Membership in the group `docker` is equivalent to root on the host. Give it to `ops` only.

## 6. DNS

At your DNS provider, add an A record for each host name, pointing to the server:

| Name | Type | Value |
|---|---|---|
| `app.example.com` | A | `203.0.113.10` |
| `staging.example.com` | A | `203.0.113.10` |

An AAAA record only with IPv6 in Docker (see [Visitors over IPv6](docker.md#visitors-over-ipv6)). Check from the workstation: `dig +short app.example.com A`. Certificates are issued automatically as soon as the names resolve. Host names appear in public certificate logs, so prefer names that are not easy to guess.

## 7. Files on the host

```
sudo install -d -o ops -g ops /opt/projektrack /opt/projektrack-staging
```

Unpack the verified release ZIP in a temporary folder and copy its `deploy/docker/` and `deploy/edge/` to `/opt/projektrack/deploy/`, and its `deploy/docker/` once more to `/opt/projektrack-staging/deploy/`. Copy `deploy/release/` and `resources/release/` to the same places of both folders too: `setup.sh` checks the signature of the image with them. Copy from the release, never from a live folder: that one holds the `.env`, the backup key and the backups of the live instance.

## 8. Edge proxy

The edge proxy owns ports 80 and 443 and obtains the certificates for all host names. Details: [Several applications on one server](docker.md#several-applications-on-one-server-edge-proxy).

```
cd /opt/projektrack/deploy/edge
echo 'ACME_EMAIL=ops@example.com' > .env
docker compose up -d
```

It creates the Docker network `edge` (`172.31.250.0/24`) with the edge proxy at `172.31.250.10`. The container runs with a read-only file system, without any capability except binding ports 80 and 443.

Site file of the live instance:

```
cp sites/projektrack.caddy.example sites/projektrack.caddy
sed -i 's/app\.example\.com/<live host name>/g' sites/projektrack.caddy
chmod 644 sites/projektrack.caddy
docker compose restart edge
```

The `sed` line sets your host name in both places of the file. The file must be readable for everyone (mode 644): the edge container has no capability to read a file that only `ops` may read. After every change of a site file, run `docker compose restart edge`.

## 9. Live instance

Get the files of the release as in [First installation](docker.md#first-installation), step 1, then write the secrets:

```
cd /opt/projektrack/deploy/docker
./setup.sh --domain app.example.com --email ops@example.com --release <folder> --edge --edge-ip 172.31.250.10
```

The instance uses the network `172.31.240.0/24` and joins `edge` under the alias `projektrack-proxy`, which the site file forwards to. Do not start it yet: mail comes first.

## 10. Mail over port 587

Many providers block outgoing ports 25 and 465 on new cloud servers. Check from the host:

```
nc -vz -w 5 smtp.example.com 465
nc -vz -w 5 smtp.example.com 587
```

If 465 times out and 587 connects, use STARTTLS on 587 with an existing mailbox. Set these lines in `.env`:

```
MAIL_MAILER=smtp
MAIL_SCHEME=smtp
MAIL_HOST=smtp.example.com
MAIL_PORT=587
MAIL_REQUIRE_TLS=true
MAIL_USERNAME=ops@example.com
MAIL_FROM_ADDRESS=ops@example.com
MAIL_FROM_NAME="Example Ltd"
```

`MAIL_REQUIRE_TLS=true` refuses to send when the server does not offer TLS, so no mail leaves in plain text.

Never type the mail password on the command line (it lands in the shell history and the process list) and never paste it into a chat or ticket. Use a small helper that reads it hidden. Save it as `/opt/projektrack/set-mail-password` with mode 700:

```bash
#!/usr/bin/env bash
# Writes MAIL_PASSWORD into the .env of one instance. The password is read
# without echo and never appears on a command line.
set -Eeuo pipefail
env_file="${1:?Usage: set-mail-password <path to .env>}"
[[ -f "${env_file}" ]] || { echo "No file ${env_file}" >&2; exit 1; }
read -rsp 'Mail password: ' password; echo
[[ -n "${password}" ]] || { echo 'Empty password, nothing changed.' >&2; exit 1; }
# Single quotes keep the value literal for Docker Compose; it cannot hold one itself.
[[ "${password}" != *"'"* ]] || { echo 'The password contains a single quote; change it at the mail provider.' >&2; exit 1; }
tmp="$(mktemp "${env_file}.XXXXXX")"
grep -v '^MAIL_PASSWORD=' "${env_file}" > "${tmp}" || true
printf "MAIL_PASSWORD='%s'\n" "${password}" >> "${tmp}"
unset password
mv "${tmp}" "${env_file}"
echo "MAIL_PASSWORD set in ${env_file}. Apply it with: docker compose up -d"
```

```
chmod 700 /opt/projektrack/set-mail-password
/opt/projektrack/set-mail-password /opt/projektrack/deploy/docker/.env
```

`mktemp` creates the new file readable by you only, so `.env` keeps mode 600.

## 11. Start the live instance and create the first tenant

```
cd /opt/projektrack/deploy/docker
docker compose up -d
docker compose ps
```

All services must be `running` (and `healthy` where they report health); `migrate` has exited with code 0. Then create the tenant as in [First installation](docker.md#first-installation), step 6, with your company, `--domain=app.example.com` and the address of the first administrator. Defaults are Bosnian, BA, BAM and Europe/Sarajevo.

The administrator receives a setup link by mail, sets a password and must then set up two-factor authentication before anything else: the administrator role requires it. This mail is also the first real test of the mail settings. If it does not arrive, see [Troubleshooting](#troubleshooting).

## 12. Backup key off the host

`setup.sh` wrote the private backup key `backup-identity.txt` next to `.env`. The host must not keep it. From the workstation:

```
scp ops@203.0.113.10:/opt/projektrack/deploy/docker/.env ./live.env
scp ops@203.0.113.10:/opt/projektrack/deploy/docker/backup-identity.txt ./live-backup-identity.txt
```

Store both files in the password vault, delete the local copies, then on the server:

```
shred -u /opt/projektrack/deploy/docker/backup-identity.txt
```

A restore needs both files. The backup service writes an encrypted backup every 6 hours and keeps it 14 days; take a first one at once with `./projektrack backup` and check that a folder appears in `backups/`. Copying backups to a second location and the monthly restore drill: [Backups](docker.md#backups) and [Restore drill](docker.md#restore-drill).

## 13. Staging instance

Staging runs on the same host with synthetic data only. Every update goes to staging first.

```
cd /opt/projektrack-staging/deploy/docker
./setup.sh --domain staging.example.com --email ops@example.com --release <folder> --network 172.31.241 --edge
sed -i -e 's/^EDGE_ALIAS=.*/EDGE_ALIAS=projektrack-staging-proxy/' -e 's/^MAIL_MAILER=.*/MAIL_MAILER=log/' .env
echo 'COMPOSE_PROJECT_NAME=projektrack-staging' >> .env
```

Set `COMPOSE_PROJECT_NAME` before the first start. Without it, staging uses the project name `projektrack` and takes over the containers and volumes of the live instance. `MAIL_MAILER=log` makes sure staging never sends mail to anyone.

Site file, in the edge folder:

```
cd /opt/projektrack/deploy/edge
sed -e 's/app\.example\.com/staging.example.com/g' -e 's/projektrack-proxy:80/projektrack-staging-proxy:80/' sites/projektrack.caddy.example > sites/staging.caddy
chmod 644 sites/staging.caddy
docker compose restart edge
```

Start staging and add a test tenant with sample data:

```
cd /opt/projektrack-staging/deploy/docker
docker compose up -d
docker compose run --rm -T --no-deps -e APP_ENV=staging app php artisan projektrack:tenant:create \
  --slug=demo --name="Demo d.o.o." --domain=staging.example.com \
  --admin-email=test-admin@example.test --admin-name="Test Admin"
docker compose run --rm -T --no-deps -e APP_ENV=staging app php artisan projektrack:demo demo
```

The stack always runs with `APP_ENV=production`. `projektrack:demo` refuses that, and `projektrack:tenant:create` refuses it while mail goes to the log only. Both therefore run once in a one-off container with `APP_ENV=staging`; the running services stay as they are.

The setup link of the test administrator is written to the log of the queue worker: `docker compose logs worker`. Open it, set a password and two-factor authentication, and keep the credentials only in a file on the server that only you can read:

```
install -m 600 /dev/null /opt/projektrack-staging/test-account.txt
nano /opt/projektrack-staging/test-account.txt
```

Because staging holds synthetic data only, its `backup-identity.txt` may stay on the host. Keep a copy of its `.env` in the vault all the same.

## 14. Checks

On each instance:

```
docker compose exec app php artisan projektrack:doctor
```

Every line must be OK. From the workstation, for each host name:

```
curl -sSIL https://app.example.com/ | grep -iE '^(HTTP/|strict-transport-security|x-robots-tag|server|via)'
curl -sS https://app.example.com/robots.txt
curl -sSI http://app.example.com/ | head -n 1
```

Expect:

- the last status line `200`;
- `strict-transport-security` and `x-robots-tag: noindex, ...` present;
- no `server` and no `via` header, so nothing names the software or its version;
- `robots.txt` with `Disallow: /` for every user agent;
- plain HTTP answered with `308` to HTTPS.

Optional, from outside: `nmap -Pn 203.0.113.10` lists only ports 22, 80 and 443.

## 15. Updates

Updates with database changes run only through the signed release path, on staging first, then on live:

```
cd /opt/projektrack-staging/deploy/docker
./projektrack update /path/to/release
# staging healthy and checked: then the same for live
cd /opt/projektrack/deploy/docker
./projektrack update /path/to/release
```

The command checks the signature, takes a backup and a snapshot, enables maintenance mode, migrates, checks the health and rolls back automatically on failure: [Updates](docker.md#updates). After it, copy the new `deploy/docker/` and, once for the host, `deploy/edge/` too and run `docker compose up -d` there, on staging first: the repaired web server, database and cache come with these files only. A plain `docker compose up -d` with a newer image refuses pending migrations on a database that holds data. That is by design: it would migrate without a backup and without a way back.

Until the first signed release exists, an image built from the source tree (`docker build -f deploy/docker/Dockerfile -t projektrack:<commit> .` in `/opt/projektrack-src`) can replace the running one only if it brings no database changes: set `PROJEKTRACK_IMAGE` in `.env` and run `docker compose up -d`, again staging first.

## Troubleshooting

**An administrator lost the phone and the recovery codes.** If there is another administrator, they choose **Reset two-factor** in Admin > Users. If not, remove the setup on the server. First make sure, in person or by phone, that the request really comes from that person. They are signed out everywhere, told by mail, and set up two-factor sign-in again after the next sign-in with their password. The step is in the audit log.

```
docker compose exec app php artisan projektrack:auth:reset-two-factor <tenant> <email>
```

**Mail does not leave.** `docker compose logs worker` shows a connection timeout to port 465 or 25: the provider blocks these ports on new servers. Use port 587 with STARTTLS (section 10). An error about TLS means the mail server offers no STARTTLS; ask the mail provider, do not set `MAIL_REQUIRE_TLS=false`. After a change of `.env`, run `docker compose up -d`.

**SSH key rejected.** First check on the workstation: `ssh-add -l` lists the key, `ssh -v ops@203.0.113.10` shows which key is offered. If you are locked out, boot the provider's rescue system, mount the server disk and put the public key back:

```
mount /dev/sda1 /mnt
grep '^ops:' /mnt/etc/passwd      # third and fourth field: user and group id, usually 1000
echo 'ssh-ed25519 AAAA... ops@workstation' >> /mnt/home/ops/.ssh/authorized_keys
chmod 700 /mnt/home/ops/.ssh
chmod 600 /mnt/home/ops/.ssh/authorized_keys
chown -R 1000:1000 /mnt/home/ops/.ssh
umount /mnt
reboot
```

The disk name can differ (`lsblk` shows it). Inside the rescue system the name `ops` is unknown, so use the numeric ids from `/mnt/etc/passwd`. Leave the rescue system in the provider console if it does not end with the reboot.

**sshd ignores a setting.** Another drop-in sorts before yours and sets the same option. `ls /etc/ssh/sshd_config.d/` shows the order and `sudo sshd -T` the values in effect. Keep your file at `00-projektra.conf`.

**No certificate.** Check that `dig +short app.example.com A` returns the server address, that no AAAA record points elsewhere, and that ports 80 and 443 are open in ufw and in any firewall of the provider. `docker compose logs edge` in `/opt/projektrack/deploy/edge` shows the reason. Once DNS resolves, `docker compose restart edge` tries again at once. After several failed attempts the certificate authority waits for an hour before it tries the name again.

**The edge proxy answers 502.** The instance is stopped (normal during an update) or the alias in the site file differs from `EDGE_ALIAS` in the `.env` of the instance.

**The edge proxy does not serve a site.** The site file is not readable for the container: `chmod 644 sites/*.caddy`, then `docker compose restart edge`. A syntax error in a site file shows in `docker compose logs edge`.

**Sample data refused on staging.** `Not on a production installation (APP_ENV)` means the command ran inside the running stack: run it in a one-off container with `-e APP_ENV=staging` (section 13). `This tenant has customers already` means sample data goes into an empty tenant only.

**`docker compose up` stops with pending migrations.** By design: use `./projektrack update` with a signed release (section 15).
