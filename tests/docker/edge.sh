#!/usr/bin/env bash
# Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
# SPDX-License-Identifier: AGPL-3.0-only
#
# CI test of the edge mode: the shared edge proxy of deploy/edge owns ports 80
# and 443 and passes one host name on to Projektrack, installed with
# setup.sh --edge. Checks TLS at the edge, the mandatory headers, the redirect,
# unknown hosts, and that the application sees the client address and HTTPS
# but believes no forged forwarding header. Runs after stack.sh in the same CI
# job and reuses its image. Needs Docker with Compose v2 and curl; runs from
# the repository root.
set -Eeuo pipefail

cd "$(dirname "$0")/../../deploy/docker"

DOMAIN=projektrack.localhost
IMAGE=projektrack:ci
EDGE_IP=172.31.250.10
# A client on the network "edge" with a fixed address below the dynamic range.
CLIENT_IP=172.31.250.20
SITE=../edge/sites/ci-projektrack.caddy
failures=0

say() { printf '\n== %s\n' "$*"; }
check() { local name="$1"; shift; if "$@"; then printf 'ok    %s\n' "${name}"; else printf 'FAIL  %s\n' "${name}"; failures=$((failures + 1)); fi; }

edge() { (cd ../edge && ACME_EMAIL=ops@example.test docker compose "$@"); }
as_root() { docker run --rm --user 0:0 --network none --entrypoint sh -v "$PWD/backups:/backups" "${IMAGE}" -c "$1"; }

cleanup() {
    status=$?
    if [[ ${status} -ne 0 || ${failures} -ne 0 ]]; then
        docker compose ps -a || true
        docker compose logs --no-color --tail=200 || true
        edge logs --no-color --tail=100 || true
    fi
    docker compose down -v --remove-orphans >/dev/null 2>&1 || true
    edge down -v --remove-orphans >/dev/null 2>&1 || true
    if [[ -d backups ]]; then
        as_root 'rm -rf /backups/* /backups/.[!.]*' 2>/dev/null || true
    fi
    rm -rf .env backup-identity.txt backups "${SITE}"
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

say 'Edge stack with the example site file'
# As an operator copies it; certificates from Caddy's own CA for the test name.
sed -e "s/app\.example\.com/${DOMAIN}/g" -e "/^${DOMAIN} {/a tls internal" ../edge/sites/projektrack.caddy.example > "${SITE}"
check 'the site file serves the test host' grep -q "^${DOMAIN} {" "${SITE}"
edge up -d

say 'Projektrack in edge mode'
./setup.sh --domain "${DOMAIN}" --email ops@example.test --image "${IMAGE}" --edge >/dev/null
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

say 'Headers and answers through the edge proxy'
login_headers="$(curl_edge -o /dev/null -D - "https://${DOMAIN}/login")"
check 'sign-in page answers 200' status_is 200 "${login_headers}"
check 'X-Robots-Tag noindex' grep -qi '^x-robots-tag: noindex, nofollow, noarchive, nosnippet, noimageindex, notranslate' <<<"${login_headers}"
check 'Referrer-Policy no-referrer' grep -qi '^referrer-policy: no-referrer' <<<"${login_headers}"
check 'nonce-based CSP of the app' grep -qi "^content-security-policy: .*'nonce-" <<<"${login_headers}"
check 'HSTS of the app (request seen as HTTPS)' grep -qi '^strict-transport-security: max-age=31536000; includeSubDomains' <<<"${login_headers}"
check 'secure session cookie' grep -qi '^set-cookie: __Host-sid=.*secure' <<<"${login_headers}"
check 'no Server header' no_header server "${login_headers}"
check 'no X-Powered-By header' no_header x-powered-by "${login_headers}"
check 'each header once' bash -c '[[ $(grep -ci "^x-robots-tag:" <<<"$1") -eq 1 && $(grep -ci "^content-security-policy:" <<<"$1") -eq 1 && $(grep -ci "^strict-transport-security:" <<<"$1") -eq 1 ]]' _ "${login_headers}"

redirect="$(curl -s -o /dev/null -D - --resolve "${DOMAIN}:80:127.0.0.1" "http://${DOMAIN}/login")"
check 'HTTP redirects to HTTPS' grep -qi "^location: https://${DOMAIN}/login" <<<"${redirect}"
check 'redirect carries X-Robots-Tag' grep -qi '^x-robots-tag: noindex' <<<"${redirect}"
check 'redirect: no Server header' no_header server "${redirect}"

unknown="$(curl -s -o /dev/null -D - -H 'Host: unknown.example.test' http://127.0.0.1/)"
check 'unknown host: 404' status_is 404 "${unknown}"
check 'unknown host: X-Robots-Tag' grep -qi '^x-robots-tag: noindex' <<<"${unknown}"
check 'unknown host: no Server header' no_header server "${unknown}"
check 'HTTPS with another Host header is refused' bash -c '[[ "$1" != 200 ]]' _ "$(curl_edge -o /dev/null -w '%{http_code}' -H 'Host: unknown.example.test' "https://${DOMAIN}/")"

say 'Client address and scheme'
check 'the application sees the client behind both proxies' status_is 200 "$(from_client "https://${DOMAIN}/health")"
check 'health from the host: 404' test "$(curl_edge -o /dev/null -w '%{http_code}' "https://${DOMAIN}/health")" = 404
check 'forged X-Forwarded-For from outside is not believed' test "$(curl_edge -o /dev/null -w '%{http_code}' -H "X-Forwarded-For: ${CLIENT_IP}" "https://${DOMAIN}/health")" = 404
forged="$(curl_edge -o /dev/null -D - -H 'X-Forwarded-Proto: http' -H 'X-Forwarded-Host: forged.example.test' "https://${DOMAIN}/")"
check 'forged X-Forwarded-Proto and -Host: links stay https://<host>' grep -qi "^location: https://${DOMAIN}/dashboard" <<<"${forged}"
check 'a neighbour on the network "edge" cannot pass as the edge proxy' status_is 404 \
    "$(from_neighbour http://projektrack-proxy/health "Host: ${DOMAIN}" "X-Forwarded-For: ${CLIENT_IP}" 'X-Forwarded-Proto: https')"

say 'Errors of the edge proxy itself'
docker compose stop proxy >/dev/null
down_headers="$(curl_edge -o /dev/null -D - "https://${DOMAIN}/login")"
check 'Projektrack proxy down: 502' status_is 502 "${down_headers}"
check 'Projektrack proxy down: X-Robots-Tag' grep -qi '^x-robots-tag: noindex' <<<"${down_headers}"
check 'Projektrack proxy down: no Server header' no_header server "${down_headers}"

say "Result: ${failures} failed"
[[ ${failures} -eq 0 ]]
