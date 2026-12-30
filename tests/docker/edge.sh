#!/usr/bin/env bash
# Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
# SPDX-License-Identifier: AGPL-3.0-only
#
# CI test of the edge mode: the shared edge proxy of deploy/edge owns ports 80
# and 443 and passes one host name on to Projektrack, installed with
# setup.sh --edge. Checks TLS at the edge, the mandatory headers, the redirect,
# unknown hosts, and that the application sees the client address and HTTPS
# but believes no forged forwarding header. Then an update, a forced failing
# update that rolls back, and a backup restored into an empty instance, each
# followed by the same checks through the edge proxy (as in update.sh, with a
# local registry and a throwaway release key). Runs after stack.sh in the same
# CI job and reuses its image. Needs Docker with Compose v2, curl and openssl;
# runs from the repository root.
set -Eeuo pipefail

cd "$(dirname "$0")/../../deploy/docker"

DOMAIN=projektrack.localhost
IMAGE=projektrack:ci
REPO=127.0.0.1:5000/projektrack
work="$(mktemp -d)"
EDGE_IP=172.31.250.10
# A client on the network "edge" with a fixed address below the dynamic range.
CLIENT_IP=172.31.250.20
SITE=../edge/sites/ci-projektrack.caddy
OWN_SITE=../edge/sites/ci-own-addresses.caddy
failures=0

say() { printf '\n== %s\n' "$*"; }
check() { local name="$1"; shift; if "$@"; then printf 'ok    %s\n' "${name}"; else printf 'FAIL  %s\n' "${name}"; failures=$((failures + 1)); fi; }

edge() { (cd ../edge && ACME_EMAIL=ops@example.test CERTIFICATE_ASK="${ask:-}" docker compose "$@"); }
as_root() { docker run --rm --user 0:0 --network none --entrypoint sh -v "$PWD/backups:/backups" "${IMAGE}" -c "$1"; }

cleanup() {
    status=$?
    if [[ ${status} -ne 0 || ${failures} -ne 0 ]]; then
        docker compose ps -a || true
        docker compose logs --no-color --tail=200 || true
        edge logs --no-color --tail=100 || true
    fi
    docker compose --profile update down -v --remove-orphans >/dev/null 2>&1 || true
    edge down -v --remove-orphans >/dev/null 2>&1 || true
    docker rm -f ci-registry >/dev/null 2>&1 || true
    if [[ -d backups ]]; then
        as_root 'rm -rf /backups/* /backups/.[!.]*' 2>/dev/null || true
    fi
    rm -rf .env .lock .update-state backup-identity.txt backups "${SITE}" "${OWN_SITE}" "${work}"
}
trap cleanup EXIT

curl_edge() { curl -sk --resolve "${DOMAIN}:443:127.0.0.1" "$@"; }
no_header() { ! grep -qi "^$1:" <<<"$2"; }
status_is() { grep -q "^HTTP/[0-9.]* $1" <<<"$2"; }
# The status line of a GET from a container on the network "edge": <url> [header ...]
php_get='$c = stream_context_create(["http" => ["header" => array_slice($argv, 2), "ignore_errors" => true, "follow_location" => 0, "timeout" => 10], "ssl" => ["verify_peer" => false, "verify_peer_name" => false]]); @file_get_contents($argv[1], false, $c); echo $http_response_header[0] ?? "no answer";'
from_client() { docker run --rm --network edge --ip "${CLIENT_IP}" --add-host "${DOMAIN}:${EDGE_IP}" --entrypoint php "${IMAGE}" -r "${php_get}" -- "$@"; }
from_neighbour() { docker run --rm --network edge --entrypoint php "${IMAGE}" -r "${php_get}" -- "$@"; }

say 'Image'
docker image inspect "${IMAGE}" >/dev/null 2>&1 || docker build -f Dockerfile -t "${IMAGE}" ../..
# 0.9.1 trusts a throwaway release key; 0.9.2 and a 0.9.3 whose health check fails, as in update.sh.
docker run -d --name ci-registry -p 127.0.0.1:5000:5000 registry:2@sha256:a3d8aaa63ed8681a604f1dea0aa03f100d5895b6a58ace528858a7b332415373 >/dev/null
openssl genpkey -algorithm ed25519 -out "${work}/key.pem" 2>/dev/null
public="$(openssl pkey -in "${work}/key.pem" -pubout -outform DER | tail -c 32 | base64)"
printf 'FROM %s\nUSER root\nRUN echo 0.9.1 > /app/VERSION && echo "%s" > /app/resources/release/public-keys.txt\nUSER www-data\n' "${IMAGE}" "${public}" | docker build -q -t projektrack:edge-v1 - >/dev/null
derive() { printf 'FROM projektrack:edge-v1\nUSER root\nRUN echo %s > /app/VERSION%s\nUSER www-data\n' "$2" "${3:-}" | docker build -q -t "$1" - >/dev/null; }
derive projektrack:edge-v2 0.9.2
derive projektrack:edge-broken 0.9.3 ' && sed -i "s/listen 8080/listen 8081/" /etc/nginx/nginx.conf'
publish() { docker tag "$1" "${REPO}:$2" && docker push -q "${REPO}:$2" >/dev/null && docker inspect --format '{{range .RepoDigests}}{{println .}}{{end}}' "${REPO}:$2" | grep "^${REPO}@"; }
release() {
    mkdir "${work}/$1"
    printf '%s\n' "$3" > "${work}/$1/projektrack-$2.image.txt"
    ../release/sign.sh "${work}/$1" "${work}/key.pem" >/dev/null
}
v1="$(publish projektrack:edge-v1 v1)"
v2="$(publish projektrack:edge-v2 v2)"
broken="$(publish projektrack:edge-broken v3)"
release r2 0.9.2 "${v2}"
release broken 0.9.3 "${broken}"

say 'Edge stack with the example site file'
# As an operator copies it; certificates from Caddy's own CA for the test name.
sed -e "s/app\.example\.com/${DOMAIN}/g" -e "/^${DOMAIN} {/a tls internal" ../edge/sites/projektrack.caddy.example > "${SITE}"
check 'the site file serves the test host' grep -q "^${DOMAIN} {" "${SITE}"
edge up -d || { echo 'Once more: port 443 of a rented machine is taken for a moment now and then.'; sleep 30; edge up -d; }

say 'Projektrack in edge mode'
./setup.sh --domain "${DOMAIN}" --email ops@example.test --image "${v1}" --edge >/dev/null
echo "PROJEKTRACK_REPOSITORY=${REPO}" >> .env
check 'setup selects the edge override' grep -qx 'COMPOSE_FILE=compose.yaml:compose.edge.yaml' .env
check 'setup writes the edge address' grep -qx "EDGE_PROXY_IP=${EDGE_IP}" .env
check 'setup refuses a public edge address' bash -c './setup.sh --domain x.localhost --email a@example.test --edge --edge-ip 8.8.8.8 2>&1 | grep -q -- --edge-ip'
# Only this client (and the container itself) may ask /health: shows which
# address the application sees.
sed -i "s/^HEALTH_ALLOWED_IPS=.*/HEALTH_ALLOWED_IPS=127.0.0.1,${CLIENT_IP}/" .env
docker compose up -d
for _ in $(seq 1 90); do
    [[ "$(docker compose ps -a --format '{{.Health}}' app 2>/dev/null)" == healthy ]] && break
    sleep 2
done
docker compose exec -T -e HOME=/tmp -e XDG_CONFIG_HOME=/tmp/config app php artisan tinker --execute="app(App\Tenancy\TenantContext::class)->run(App\Models\Tenant::query()->create(['slug' => 'ci', 'name' => 'CI d.o.o.', 'status' => 'active', 'country_code' => 'BA', 'default_locale' => 'bs', 'base_currency' => 'BAM', 'timezone' => 'Europe/Sarajevo', 'region' => 'eu', 'edition' => 'community']), fn () => App\Models\TenantDomain::query()->create(['host' => '${DOMAIN}', 'kind' => 'custom', 'is_primary' => true, 'verified_at' => now()]));"
for _ in $(seq 1 30); do
    [[ "$(curl_edge -o /dev/null -w '%{http_code}' "https://${DOMAIN}/login")" == 200 ]] && break
    sleep 2
done
check 'the Projektrack proxy publishes no port' test -z "$(docker port "$(docker compose ps -q proxy)")"
check 'the application trusts both proxies' test "$(docker compose exec -T app printenv TRUSTED_PROXIES)" = "172.31.240.10,${EDGE_IP}"
# The scheduler as well: it writes the report the administrator sees (S-1950).
for service in app scheduler; do
    check "${service}: knows the networks of gateways, that of the edge proxy too" test "$(docker compose exec -T "${service}" printenv PROXY_NETWORKS)" = 172.31.240.0/24,172.31.250.0/24,fc00::/7
done

say 'Headers and answers through the edge proxy'
login_headers="$(curl_edge -o /dev/null -D - "https://${DOMAIN}/login")"
check 'sign-in page answers 200' status_is 200 "${login_headers}"
check 'X-Robots-Tag noindex' grep -qi '^x-robots-tag: noindex, nofollow, noarchive, nosnippet, noimageindex, notranslate' <<<"${login_headers}"
check 'Referrer-Policy no-referrer' grep -qi '^referrer-policy: no-referrer' <<<"${login_headers}"
check 'nonce-based CSP of the app' grep -qi "^content-security-policy: .*'nonce-" <<<"${login_headers}"
check 'HSTS of the app (request seen as HTTPS)' grep -qi '^strict-transport-security: max-age=31536000; includeSubDomains' <<<"${login_headers}"
check 'secure session cookie' grep -qi '^set-cookie: __Host-sid=.*secure' <<<"${login_headers}"
check 'no Server header' no_header server "${login_headers}"
check 'no Via header (names the proxy software)' no_header via "${login_headers}"
check 'no X-Powered-By header' no_header x-powered-by "${login_headers}"
check 'each header once' bash -c '[[ $(grep -ci "^x-robots-tag:" <<<"$1") -eq 1 && $(grep -ci "^content-security-policy:" <<<"$1") -eq 1 && $(grep -ci "^strict-transport-security:" <<<"$1") -eq 1 ]]' _ "${login_headers}"

redirect="$(curl -s -o /dev/null -D - --resolve "${DOMAIN}:80:127.0.0.1" "http://${DOMAIN}/login")"
check 'HTTP redirects to HTTPS' grep -qi "^location: https://${DOMAIN}/login" <<<"${redirect}"
check 'redirect carries X-Robots-Tag' grep -qi '^x-robots-tag: noindex' <<<"${redirect}"
check 'redirect: no Server header' no_header server "${redirect}"
check 'redirect: no Via header' no_header via "${redirect}"

unknown="$(curl -s -o /dev/null -D - -H 'Host: unknown.example.test' http://127.0.0.1/)"
check 'unknown host: 404' status_is 404 "${unknown}"
check 'unknown host: X-Robots-Tag' grep -qi '^x-robots-tag: noindex' <<<"${unknown}"
check 'unknown host: no Server header' no_header server "${unknown}"
check 'unknown host: no Via header' no_header via "${unknown}"
# Checked again below, when the site of own addresses takes every other name.
wrong_host() {
    local h
    h="$(curl_edge -D - -H 'Host: example.test' "https://${DOMAIN}/")"
    check "$1: 421" status_is 421 "${h}"
    check "$1: X-Robots-Tag with all six words" grep -qi '^x-robots-tag: noindex, nofollow, noarchive, nosnippet, noimageindex, notranslate' <<<"${h}"
    check "$1: Referrer-Policy" grep -qi '^referrer-policy: no-referrer' <<<"${h}"
    check "$1: no Server header" no_header server "${h}"
    check "$1: no Via header" no_header via "${h}"
    check "$1: no text" test -z "$(curl_edge -H 'Host: example.test' "https://${DOMAIN}/")"
}
wrong_host 'HTTPS with another Host header'

say 'Client address and scheme'
check 'the application sees the client behind both proxies' status_is 200 "$(from_client "https://${DOMAIN}/health")"
check 'health from the host: 404' test "$(curl_edge -o /dev/null -w '%{http_code}' "https://${DOMAIN}/health")" = 404
check 'forged X-Forwarded-For from outside is not believed' test "$(curl_edge -o /dev/null -w '%{http_code}' -H "X-Forwarded-For: ${CLIENT_IP}" "https://${DOMAIN}/health")" = 404
forged="$(curl_edge -o /dev/null -D - -H 'X-Forwarded-Proto: http' -H 'X-Forwarded-Host: forged.example.test' "https://${DOMAIN}/")"
check 'forged X-Forwarded-Proto and -Host: links stay https://<host>' grep -qi "^location: https://${DOMAIN}/dashboard" <<<"${forged}"
check 'a neighbour on the network "edge" cannot pass as the edge proxy' status_is 404 \
    "$(from_neighbour http://projektrack-proxy/health "Host: ${DOMAIN}" "X-Forwarded-For: ${CLIENT_IP}" 'X-Forwarded-Proto: https')"

say 'Own addresses of an organization'
own() { curl -sk -o /dev/null -w '%{http_code}' --resolve "$1:443:127.0.0.1" "https://$1/login"; }
docker compose exec -T -e HOME=/tmp -e XDG_CONFIG_HOME=/tmp/config app php artisan tinker --execute="app(App\Tenancy\TenantContext::class)->run(App\Models\Tenant::query()->sole(), fn () => App\Models\TenantDomain::query()->create(['host' => 'own.example.test', 'kind' => 'custom', 'is_primary' => false, 'verified_at' => now()]));"
check 'not set up: an own address gets no certificate' test "$(own own.example.test)" = 000
echo 'CERTIFICATE_KEY=0123456789abcdef' >> .env
docker compose up -d
ask='http://projektrack-proxy/certificate?key=0123456789abcdef'
sed -e 's/^\ttls {$/\ttls internal {/' ../edge/sites/own-addresses.caddy.example > "${OWN_SITE}"
edge up -d --force-recreate
for _ in $(seq 1 60); do [[ "$(own own.example.test)" == 200 ]] && break; sleep 2; done
check 'a proved address gets a certificate and opens the workspace' test "$(own own.example.test)" = 200
check 'an unknown address gets no certificate' test "$(own unknown.example.test)" = 000
check 'the main address still answers' test "$(own "${DOMAIN}")" = 200
check 'own address: HTTP redirects to HTTPS' bash -c 'curl -s -o /dev/null -D - -H "Host: own.example.test" http://127.0.0.1/login | grep -qi "^location: https://own.example.test/login"'
wrong_host 'HTTPS with another Host header, with own addresses'

# Helpers of update.sh.
version_running() { docker compose exec -T app cat /app/VERSION; }
password() { sed -n 's/^DB_MIGRATOR_PASSWORD=//p' .env; }
data() { docker compose exec -T -e MYSQL_PWD="$(password)" db mariadb-dump -uprojektrack_migrator --single-transaction --skip-dump-date --skip-comments --no-tablespaces --ignore-table=projektrack.permissions projektrack | sha256sum; }
eventually_online() { for _ in $(seq 1 30); do [[ "$(curl_edge -o /dev/null -w '%{http_code}' "https://${DOMAIN}/login")" == 200 ]] && return 0; sleep 2; done; return 1; }
no_snapshot() { [[ -z "$(docker compose --profile update run --rm -T snapshot ls -A /snapshot)" ]]; }
quiet() { docker compose stop proxy scheduler worker >/dev/null 2>&1; }
fails() { ! "$@" >"${work}/out" 2>&1; }
said() { grep -q "$1" "${work}/out"; }
# The checks above again, briefly: still edge mode, the headers, HTTPS, the client address.
served() {
    local h
    check "$1: online through the edge proxy" eventually_online
    h="$(curl_edge -o /dev/null -D - "https://${DOMAIN}/login")"
    check "$1: X-Robots-Tag noindex" grep -qi '^x-robots-tag: noindex' <<<"${h}"
    check "$1: Referrer-Policy no-referrer" grep -qi '^referrer-policy: no-referrer' <<<"${h}"
    check "$1: nonce-based CSP" grep -qi "^content-security-policy: .*'nonce-" <<<"${h}"
    check "$1: HSTS (request seen as HTTPS)" grep -qi '^strict-transport-security: max-age=31536000; includeSubDomains' <<<"${h}"
    check "$1: secure session cookie" grep -qi '^set-cookie: __Host-sid=.*secure' <<<"${h}"
    check "$1: no Server header" no_header server "${h}"
    check "$1: no Via header" no_header via "${h}"
    check "$1: the Projektrack proxy publishes no port" test -z "$(docker port "$(docker compose ps -q proxy)")"
    check "$1: the application trusts both proxies" test "$(docker compose exec -T app printenv TRUSTED_PROXIES)" = "172.31.240.10,${EDGE_IP}"
    check "$1: the application sees the client" status_is 200 "$(from_client "https://${DOMAIN}/health")"
}

say 'Update in edge mode'
check 'update to 0.9.2 succeeds' ./projektrack update "${work}/r2"
check '0.9.2 runs' test "$(version_running)" = 0.9.2
check '.env names the new image' grep -qx "PROJEKTRACK_IMAGE=${v2}" .env
check 'the snapshot is gone' no_snapshot
served 'after the update'

say 'Forced failure in edge mode: the new version is not healthy'
quiet
before_data="$(data)"
check 'update fails' fails ./projektrack update "${work}/broken"
cat "${work}/out"
check 'it rolled back' said 'previous version runs again'
quiet
check '0.9.2 runs again' test "$(version_running)" = 0.9.2
check '.env names the previous image' grep -qx "PROJEKTRACK_IMAGE=${v2}" .env
check 'database is the same' test "$(data)" = "${before_data}"
check 'the snapshot is gone' no_snapshot
docker compose up -d >/dev/null 2>&1
served 'after the rollback'

say 'Backup in edge mode, restored into an empty instance'
docker compose exec -T app sh -c 'mkdir -p storage/app/private && printf "edge restore\n" > storage/app/private/edge.txt'
check 'a backup is written by the CLI' ./projektrack backup
stamp="$(as_root 'ls /backups' | grep -E '^[0-9]{8}T[0-9]{6}Z$' | tail -n 1)"
docker compose --profile update down -v >/dev/null 2>&1
check 'the instance is empty' test -z "$(docker volume ls -q --filter name=projektrack_db)"
check 'restore succeeds' ./projektrack restore "${stamp}"
check 'files are back' docker compose exec -T app grep -q 'edge restore' storage/app/private/edge.txt
served 'after the restore'

say 'Errors of the edge proxy itself'
docker compose stop proxy >/dev/null
down_headers="$(curl_edge -o /dev/null -D - "https://${DOMAIN}/login")"
check 'Projektrack proxy down: 502' status_is 502 "${down_headers}"
check 'Projektrack proxy down: X-Robots-Tag' grep -qi '^x-robots-tag: noindex' <<<"${down_headers}"
check 'Projektrack proxy down: no Server header' no_header server "${down_headers}"
check 'Projektrack proxy down: no Via header' no_header via "${down_headers}"

say "Result: ${failures} failed"
[[ ${failures} -eq 0 ]]
