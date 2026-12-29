#!/usr/bin/env bash
# Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
# SPDX-License-Identifier: AGPL-3.0-only
#
# Writes the .env of the Docker Compose stack once (S-0923): every secret is
# generated from the system's random source, none is a default. Also creates
# the backup key pair: the public key goes into .env, the private key into
# backup-identity.txt, which belongs off this host (see docs/admin/docker.md).
#
#   ./setup.sh --domain app.example.com --email ops@example.com --release <folder>
#   ./setup.sh --domain app.example.com --email ops@example.com --image <ref>
#
# --release: a folder with SHA256SUMS, SHA256SUMS.sig and projektrack-X.Y.Z.image.txt of a release. The image named
# there is used after the signature was checked with the keys beside this script (S-1949). --image is for an image of
# your own; one of the maker is taken only with --release.
# --edge: behind the shared edge proxy of deploy/edge (compose.edge.yaml);
# --edge-ip <address> is its address in the network "edge" (172.31.250.10).
set -Eeuo pipefail

cd "$(dirname "$0")"

fail() { echo "setup: $*" >&2; exit 1; }

domain=''
email=''
image="${PROJEKTRACK_IMAGE:-projektrack:local}"
repository="${PROJEKTRACK_REPOSITORY:-ghcr.io/projektra/projektrack}"
release=''
# Frontend network: the proxy has a fixed address below the range Docker
# hands out dynamically, so no other container can ever take it.
prefix='172.31.240'
edge=0
edge_ip=''

while [[ $# -gt 0 ]]; do
    case "$1" in
        --domain) domain="${2:-}"; shift 2 ;;
        --email) email="${2:-}"; shift 2 ;;
        --image) image="${2:-}"; shift 2 ;;
        --release) release="${2:-}"; [[ -d "${release}" ]] || fail 'Give --release as the folder with the files of the release.'; shift 2 ;;
        --network) prefix="${2:-}"; shift 2 ;;
        --edge) edge=1; shift ;;
        --edge-ip) edge_ip="${2:-}"; shift 2 ;;
        *) fail "unknown option $1" ;;
    esac
done

[[ "${prefix}" =~ ^(10\.[0-9]{1,3}|172\.(1[6-9]|2[0-9]|3[01])|192\.168)\.[0-9]{1,3}$ ]] \
    || fail 'Give --network as the first three parts of a private /24 network, for example 172.31.240.'
if [[ "${edge}" == 1 ]]; then
    edge_ip="${edge_ip:-172.31.250.10}"
    [[ "${edge_ip}" =~ ^(10\.[0-9]{1,3}|172\.(1[6-9]|2[0-9]|3[01])|192\.168)\.[0-9]{1,3}\.[0-9]{1,3}$ ]] \
        || fail 'Give --edge-ip as the private address of the edge proxy in the network "edge", for example 172.31.250.10.'
elif [[ -n "${edge_ip}" ]]; then
    fail '--edge-ip needs --edge.'
fi
subnet="${prefix}.0/24"
ip_range="${prefix}.128/25"
proxy_ip="${prefix}.10"
# With IPv6 on the server, visitors over IPv6 keep their own address (S-1950).
# In edge mode they arrive at the edge proxy, so that one has the choice (deploy/edge/compose.ipv6.yaml).
files='compose.yaml'
if [[ "${edge}" == 1 ]]; then
    files+=':compose.edge.yaml'
elif [[ -n "$(ip -6 route show default 2>/dev/null || true)" ]]; then
    files+=':compose.ipv6.yaml'
fi

domain="${domain,,}"
[[ "${domain}" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$ ]] || fail 'Give the host name with --domain, for example app.example.com.'
[[ "${email}" =~ ^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$ ]] || fail 'Give the operator address with --email (certificate notices).'
[[ "${image}" =~ ^[A-Za-z0-9._/:@-]+$ ]] || fail 'The image reference has unexpected characters.'
[[ -e .env ]] && fail '.env exists already. Secrets are written once; remove it only to start a new instance.'
[[ -e backup-identity.txt ]] && fail 'backup-identity.txt exists already.'
command -v docker >/dev/null || fail 'Docker is not installed.'

umask 077

# The same registry, also with its port and in capitals.
name="${image,,}"
name="${name/#${repository%%/*}:443\//${repository%%/*}/}"
if [[ -n "${release}" ]]; then
    [[ -f ../release/verify.sh && -f ../../resources/release/public-keys.txt ]] \
        || fail 'The check needs deploy/release/ and resources/release/ of the release ZIP, in the same places as there. Nothing was started.'
    # Asked first: an older one would say of every signature that it is wrong.
    [[ "$(openssl pkeyutl -help 2>&1 || true)" == *-rawin* ]] || fail 'OpenSSL 3 or newer is needed to check the signature. Nothing was started.'
    # A private copy, so nothing changes between the check and its use.
    copy="$(mktemp -d)"
    trap 'rm -rf "${copy}"' EXIT
    names=("${release}"/projektrack-*.image.txt)
    [[ ${#names[@]} -eq 1 && -f "${names[0]}" && -f "${release}/SHA256SUMS" && -f "${release}/SHA256SUMS.sig" ]] \
        || fail 'The folder must hold SHA256SUMS, SHA256SUMS.sig and the image.txt of exactly one release.'
    cp "${names[0]}" "${release}/SHA256SUMS" "${release}/SHA256SUMS.sig" "${copy}/"
    file="${names[0]##*/}"
    ../release/verify.sh "${copy}" ../../resources/release/public-keys.txt "${file}" >/dev/null 2>&1 \
        || fail 'The image is not from the maker: the release is not signed by a trusted key, or it was changed. Nothing was started.'
    image="$(cat "${copy}/${file}")"
    [[ "${image}" == "${repository}@sha256:"* && "${image##*@sha256:}" =~ ^[0-9a-f]{64}$ ]] \
        || fail "The release names no image of ${repository}. Nothing was started."
    # An older release has a genuine signature too, so the person has to see which one it is.
    version="${file#projektrack-}"
    echo "setup: installing release ${version%.image.txt}; its signature is right. Is it the one you meant to install?" >&2
elif [[ "${name}" == "${repository}" || "${name}" == "${repository}"[:@]* ]]; then
    fail 'The signature of this image was not checked. Give the folder of its release with --release (docs/admin/docker.md). Nothing was started.'
else
    echo "setup: ${image} is taken as an image of your own; no signature was checked." >&2
fi

# Letters and digits only, so no value needs quoting anywhere.
secret() { LC_ALL=C tr -dc 'A-Za-z0-9' < /dev/urandom 2>/dev/null | head -c "${1:-40}" || true; }
app_key="base64:$(head -c 32 /dev/urandom | base64 | tr -d '\n')"
db_password="$(secret 40)"
db_migrator_password="$(secret 40)"
redis_password="$(secret 40)"
backup_hmac_key="$(secret 40)"
for value in "${db_password}" "${db_migrator_password}" "${redis_password}" "${backup_hmac_key}"; do
    [[ ${#value} -eq 40 ]] || fail 'Could not read the random source.'
done
[[ ${#app_key} -eq 51 ]] || fail 'Could not read the random source.'

# The backup key pair, made with the age tool of the application image.
docker run --rm --network none --entrypoint age-keygen "${image}" > backup-identity.txt 2>/dev/null \
    || fail "Could not run ${image}; build it (docker compose build app) or pull it first."
recipient="$(grep -o 'age1[0-9a-z]*' backup-identity.txt | head -n 1)"
[[ -n "${recipient}" ]] || fail 'No public key in backup-identity.txt.'

# The backup folder belongs to the user of the application image (82).
mkdir -p backups
docker run --rm --network none --user 0:0 --entrypoint chown -v "$PWD/backups:/backups" "${image}" 82:82 /backups

cat > .env <<EOF
# Written by setup.sh on $(date -u +%Y-%m-%d). Keep a copy of this file and of
# backup-identity.txt in the password vault: a restore needs both.
PROJEKTRACK_IMAGE=${image}
PROJEKTRACK_DOMAIN=${domain}
ACME_EMAIL=${email}

APP_KEY=${app_key}
DB_PASSWORD=${db_password}
DB_MIGRATOR_PASSWORD=${db_migrator_password}
REDIS_PASSWORD=${redis_password}
BACKUP_AGE_RECIPIENT=${recipient}
BACKUP_HMAC_KEY=${backup_hmac_key}

# Frontend network; the proxy address is the only trusted proxy of the app and
# lies outside the range of dynamic addresses.
PROJEKTRACK_SUBNET=${subnet}
PROJEKTRACK_IP_RANGE=${ip_range}
PROXY_IP=${proxy_ip}
# The files every docker compose call here reads. compose.ipv6.yaml is among them when the server has IPv6: visitors
# keep their own address (docs/admin/docker.md, "Visitors over IPv6").
COMPOSE_FILE=${files}

# Who may ask GET /health (addresses or CIDR ranges, comma-separated).
HEALTH_ALLOWED_IPS=127.0.0.1

BACKUP_DIR=./backups
BACKUP_INTERVAL_HOURS=6
BACKUP_KEEP_DAYS=14

APP_LOCALE=bs
DOCTOR_OPERATOR_TENANT=

# Implicit TLS by default. For STARTTLS on 587 set MAIL_SCHEME=smtp and
# MAIL_PORT=587; MAIL_REQUIRE_TLS=true then refuses a server without TLS.
MAIL_MAILER=smtp
MAIL_SCHEME=smtps
MAIL_HOST=
MAIL_PORT=465
MAIL_REQUIRE_TLS=true
MAIL_USERNAME=
MAIL_PASSWORD=
MAIL_FROM_ADDRESS=
MAIL_FROM_NAME=
EOF

if [[ "${edge}" == 1 ]]; then
    cat >> .env <<EOF

# Behind the shared edge proxy (deploy/edge): every docker compose call here
# also reads compose.edge.yaml (COMPOSE_FILE). The edge proxy address is trusted as a second
# proxy; EDGE_ALIAS is the name its site file forwards to (unique per instance).
EDGE_PROXY_IP=${edge_ip}
EDGE_ALIAS=projektrack-proxy
EOF
    if [[ "${edge_ip}" != 172.31.250.* ]]; then
        cat >> .env <<EOF
# The network "edge", for the system check; the same as EDGE_SUBNET in deploy/edge/.env.
EDGE_SUBNET=${edge_ip%.*}.0/24
EOF
    fi
fi

cat <<EOF
Written .env and backup-identity.txt.

Next:
  1. Fill in the MAIL_ values in .env (the setup link of the first administrator goes by mail).
  2. Move backup-identity.txt off this host into the password vault, together with a copy of .env.
  3. docker compose up -d
  4. docker compose exec app php artisan projektrack:tenant:create --slug=... --name=... \\
       --domain=${domain} --admin-email=... --admin-name=...
EOF

if [[ "${edge}" == 1 ]]; then
    cat <<EOF

Edge mode, before step 3:
  - The edge stack runs: in deploy/edge, docker compose up -d (it creates the network "edge").
  - Copy deploy/edge/sites/projektrack.caddy.example to deploy/edge/sites/projektrack.caddy
    and set the host name in it to ${domain} (both places).
  - Restart the edge proxy: in deploy/edge, docker compose restart edge
EOF
fi
