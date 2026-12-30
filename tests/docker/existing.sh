#!/usr/bin/env bash
# Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
# SPDX-License-Identifier: AGPL-3.0-only
#
# CI test of an installation from before (S-1949, S-1950): it runs with the
# Docker files of an earlier release and gets those of this commit.
#   1. new files, then "docker compose up -d"
#   2. new files, then "./projektrack update"
#   3. the shared edge proxy gets new files while an application is attached
# Nothing may be lost, no network may be made anew, and the site answers.
# Needs Docker with Compose v2, curl, openssl and the tags of the repository;
# runs from the repository root.
set -Eeuo pipefail

cd "$(dirname "$0")/../.."
NEW="$PWD"

DOMAIN=projektrack.localhost
REPO=127.0.0.1:5000/projektrack
failures=0
work="$(mktemp -d)"
OLD="${work}/old"

say() { printf '\n== %s\n' "$*"; }
check() { local name="$1"; shift; if "$@"; then printf 'ok    %s\n' "${name}"; else printf 'FAIL  %s\n' "${name}"; failures=$((failures + 1)); fi; }
edge() { (cd "${OLD}/deploy/edge" && ACME_EMAIL=ops@example.test docker compose "$@"); }
# Ends the instance with its data and brings the files of the earlier release back.
fresh() {
    docker compose --profile update down -v --remove-orphans >/dev/null 2>&1 || true
    docker run --rm --user 0:0 --network none --entrypoint sh -v "${OLD}/deploy/docker:/old" projektrack:v1 -c 'rm -rf /old/backups /old/.env /old/.lock /old/.update-state /old/backup-identity.txt' || true
    git -C "${OLD}" checkout -q -f HEAD -- deploy
    git -C "${OLD}" clean -qfd deploy
}

cleanup() {
    status=$?
    if [[ ${status} -ne 0 || ${failures} -ne 0 ]]; then
        docker compose ps -a || true
        sudo -n ss -tulpn 2>/dev/null | grep -E ':(80|443) ' || true
        docker compose logs --no-color --tail=120 || true
        [[ -d "${OLD}/deploy/edge" ]] && edge logs --no-color --tail=60 || true
    fi
    if [[ -d "${OLD}" ]]; then
        fresh
        edge down -v --remove-orphans >/dev/null 2>&1 || true
    fi
    docker rm -f ci-registry >/dev/null 2>&1 || true
    cd "${NEW}"
    git worktree remove --force "${OLD}" >/dev/null 2>&1 || true
    rm -rf "${work}"
}
trap cleanup EXIT

healthy() { for _ in $(seq 1 120); do [[ "$(docker compose ps -a --format '{{.Health}}' app 2>/dev/null)" == healthy ]] && return 0; sleep 2; done; return 1; }
online() { for _ in $(seq 1 30); do [[ "$(curl -sk --resolve "${DOMAIN}:443:127.0.0.1" -o /dev/null -w '%{http_code}' "https://${DOMAIN}/login")" == 200 ]] && return 0; sleep 2; done; return 1; }
networks() { docker network inspect --format '{{.Name}} {{.Id}}' projektrack_frontend projektrack_backend projektrack_scan; }
new_files() { cp -r "${NEW}/deploy/docker/." .; }
publish() { docker tag "$1" "${REPO}:$2" && docker push -q "${REPO}:$2" >/dev/null && docker inspect --format '{{range .RepoDigests}}{{println .}}{{end}}' "${REPO}:$2" | grep "^${REPO}@"; }

# install [options of setup.sh]: an instance with the files of the earlier release, a company and a file.
install() {
    ./setup.sh --domain "${DOMAIN}" --email ops@example.test --image "${v1}" "$@" >/dev/null
    printf 'CADDY_GLOBAL_OPTIONS=local_certs\nPROJEKTRACK_REPOSITORY=%s\n' "${REPO}" >> .env
    # On a rented machine port 443 is taken for a moment now and then: once more, and say by whom.
    docker compose up -d || { sudo -n ss -tulpn | grep -E ':(80|443) ' || true; sleep 15; docker compose up -d; }
    healthy
    docker compose exec -T -e HOME=/tmp -e XDG_CONFIG_HOME=/tmp/config app php artisan tinker --execute="app(App\Tenancy\TenantContext::class)->run(App\Models\Tenant::query()->create(['slug' => 'ci', 'name' => 'CI d.o.o.', 'status' => 'active', 'country_code' => 'BA', 'default_locale' => 'bs', 'base_currency' => 'BAM', 'timezone' => 'Europe/Sarajevo', 'region' => 'eu', 'edition' => 'community']), fn () => App\Models\TenantDomain::query()->create(['host' => '${DOMAIN}', 'kind' => 'custom', 'is_primary' => true, 'verified_at' => now()]));"
    docker compose exec -T app sh -c 'printf "keep me\n" > storage/app/private/keep.txt'
    docker compose exec -T redis valkey-cli SET ci:keep kept >/dev/null
    check 'the earlier installation answers' online
}

# kept: what every installation has after it got the new files.
kept() {
    check 'the site answers' online
    check 'the files are kept' docker compose exec -T app grep -q 'keep me' storage/app/private/keep.txt
    check 'the cache is kept' test "$(docker compose exec -T redis valkey-cli GET ci:keep | tr -d '\r')" = kept
    check 'no network was made anew' test "$(networks)" = "${networks_before}"
    check 'db: runs as its own user' test "$(docker compose exec -T db id -un)" = mysql
    check 'redis: runs as its own user' test "$(docker compose exec -T redis id -un)" = valkey
    check 'db: its folder for temporary files' test "$(docker compose exec -T db stat -c '%U:%G %a' /tmp)" = 'root:root 1777'
    check 'db: all data is its own' test -z "$(docker compose exec -T db find /var/lib/mysql ! -user mysql)"
    check 'redis: all data is its own' test -z "$(docker compose exec -T redis find /data ! -user valkey)"
    for service in db redis; do
        check "${service}: no right at all" grep -Eq '^CapBnd:[[:space:]]0+$' <<<"$(docker compose exec -T "${service}" cat /proc/1/status)"
        check "${service}: its file system is read-only" test "$(docker inspect --format '{{.HostConfig.ReadonlyRootfs}}' "$(docker compose ps -q "${service}")")" = true
    done
}

say 'The files of the earlier release'
tag=v0.30.0
git rev-parse -q --verify "refs/tags/${tag}" >/dev/null || tag=v0.29.0
echo "From ${tag}"
git worktree add -q --detach "${OLD}" "${tag}"
cd "${OLD}/deploy/docker"

say 'Images: 0.9.1 and 0.9.2 of this commit, with a throwaway release key'
docker build -q -f "${NEW}/deploy/docker/Dockerfile" --build-arg PROJEKTRACK_VERSION=0.9.1 -t projektrack:v0 "${NEW}" >/dev/null
docker run -d --name ci-registry -p 127.0.0.1:5000:5000 registry:2@sha256:a3d8aaa63ed8681a604f1dea0aa03f100d5895b6a58ace528858a7b332415373 >/dev/null
openssl genpkey -algorithm ed25519 -out "${work}/key.pem" 2>/dev/null
public="$(openssl pkey -in "${work}/key.pem" -pubout -outform DER | tail -c 32 | base64)"
printf 'FROM projektrack:v0\nUSER root\nRUN echo "%s" > /app/resources/release/public-keys.txt\nUSER www-data\n' "${public}" | docker build -q -t projektrack:v1 - >/dev/null
printf 'FROM projektrack:v1\nUSER root\nRUN echo 0.9.2 > /app/VERSION\nUSER www-data\n' | docker build -q -t projektrack:v2 - >/dev/null
v1="$(publish projektrack:v1 v1)"
v2="$(publish projektrack:v2 v2)"
mkdir "${work}/r2"
printf '%s\n' "${v2}" > "${work}/r2/projektrack-0.9.2.image.txt"
"${NEW}/deploy/release/sign.sh" "${work}/r2" "${work}/key.pem" >/dev/null

say '1. New files, then "docker compose up -d"'
install
networks_before="$(networks)"
new_files
check 'the start succeeds' docker compose up -d
check 'the application becomes healthy' healthy
kept

say '2. New files, then "./projektrack update"'
fresh
install
networks_before="$(networks)"
new_files
check 'the update succeeds' ./projektrack update "${work}/r2"
check '0.9.2 runs' test "$(docker compose exec -T app cat /app/VERSION)" = 0.9.2
kept

say '3. New files for the shared edge proxy only'
fresh
# The certificate comes from Caddy's own CA.
sed -e "s/app\.example\.com/${DOMAIN}/g" -e "/^${DOMAIN} {/a tls internal" "${OLD}/deploy/edge/sites/projektrack.caddy.example" > "${OLD}/deploy/edge/sites/ci-projektrack.caddy"
edge up -d
install --edge
edge_before="$(docker network inspect --format '{{.Id}}' edge)"
cp "${NEW}/deploy/edge/compose.yaml" "${NEW}/deploy/edge/Caddyfile" "${OLD}/deploy/edge/"
check 'the start succeeds' edge up -d
check 'the network "edge" is the same' test "$(docker network inspect --format '{{.Id}}' edge)" = "${edge_before}"
check 'the site answers' online

say "Result: ${failures} failed"
[[ ${failures} -eq 0 ]]
