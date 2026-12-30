#!/usr/bin/env bash
# Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
# SPDX-License-Identifier: AGPL-3.0-only
#
# CI test of the Docker Compose stack (S-0923): start it as an operator would,
# check secrets, headers, health, workers and database rights, take a backup
# and restore it into a second, empty stack (the restore drill). Then limits
# and rights of the parts (S-1949), and visitors over IPv6 (S-1950) from a
# network namespace of their own, a full cache, and a Docker that hands every
# visitor over IPv6 on with its own address. Needs Docker with Compose v2, curl,
# jq, and sudo for the namespace and for the settings of Docker; runs from the
# repository root.
set -Eeuo pipefail

cd "$(dirname "$0")/../../deploy/docker"

DOMAIN=projektrack.localhost
IMAGE=projektrack:ci
SECOND=projektrack-restore
MAILPIT_IMAGE=axllent/mailpit:v1.21.0@sha256:4d0fba94d7410f80317c0736185b6f3a966f227d078975768a2984289e072f02
FORGED=19990101T000000Z
failures=0
work="$(mktemp -d)"

say() { printf '\n== %s\n' "$*"; }
ok() { printf 'ok    %s\n' "$*"; }
bad() { printf 'FAIL  %s\n' "$*"; failures=$((failures + 1)); }
check() { local name="$1"; shift; if "$@"; then ok "${name}"; else bad "${name}"; fi; }

compose() { docker compose "$@"; }
second() {
    PROJEKTRACK_SUBNET=172.31.241.0/24 PROJEKTRACK_IP_RANGE=172.31.241.128/25 PROXY_IP=172.31.241.10 \
        COMPOSE_PROJECT_NAME="${SECOND}" docker compose "$@"
}
as_root() { docker run --rm --user 0:0 --network none --entrypoint sh -v "$PWD/backups:/backups" "${IMAGE}" -c "$1"; }

cleanup() {
    status=$?
    if [[ ${status} -ne 0 || ${failures} -ne 0 ]]; then
        compose ps -a || true
        # Port 443 was taken twice on a rented machine (25.12.2026): say by whom.
        sudo -n ss -tulpn 2>/dev/null | grep -E ':(80|443) ' || true
        compose logs --no-color --tail=200 || true
        second logs --no-color --tail=100 || true
    fi
    docker rm -f ci-mailpit >/dev/null 2>&1 || true
    sudo -n ip netns del ci-visitor >/dev/null 2>&1 || true
    compose --profile scan down -v --remove-orphans >/dev/null 2>&1 || true
    second --profile restore down -v --remove-orphans >/dev/null 2>&1 || true
    if [[ -d backups ]]; then
        as_root 'rm -rf /backups/* /backups/.[!.]*' 2>/dev/null || true
    fi
    if [[ -e "${work}/daemon.json" ]]; then
        sudo -n cp "${work}/daemon.json" /etc/docker/daemon.json && sudo -n systemctl restart docker || true
    fi
    sudo -n rm -rf "${work}"
    rm -rf .env backup-identity.txt backups
}
trap cleanup EXIT

# Waits until a service reports healthy.
wait_healthy() {
    local runner="$1" service="$2" state
    for _ in $(seq 1 "${3:-90}"); do
        state="$(${runner} ps -a --format '{{.Health}}' "${service}" 2>/dev/null | head -n 1)"
        [[ "${state}" == 'healthy' ]] && return 0
        sleep 2
    done
    echo "${service} did not become healthy" >&2
    return 1
}

curl_https() { curl -sk --resolve "${DOMAIN}:443:127.0.0.1" "$@"; }
env_value() { grep "^$1=" .env | cut -d= -f2-; }
no_header() { ! grep -qi "^$1:" <<<"$2"; }
body_without_nginx() { ! grep -qi nginx <<< "$(curl_https "https://${DOMAIN}$1")"; }

say 'Build the image'
docker build -f Dockerfile -t "${IMAGE}" ../..

say 'Write secrets'
./setup.sh --domain "${DOMAIN}" --email ops@example.test --image "${IMAGE}" >/dev/null
# Test mail server instead of a real one; certificates from Caddy's own CA.
sed -i -e 's/^MAIL_SCHEME=.*/MAIL_SCHEME=smtp/' -e 's/^MAIL_HOST=.*/MAIL_HOST=mailpit/' -e 's/^MAIL_PORT=.*/MAIL_PORT=1025/' \
    -e 's/^MAIL_FROM_ADDRESS=.*/MAIL_FROM_ADDRESS=noreply@example.test/' -e 's/^MAIL_FROM_NAME=.*/MAIL_FROM_NAME=Projektrack/' \
    -e 's/^MAIL_REQUIRE_TLS=.*/MAIL_REQUIRE_TLS=false/' .env
echo 'CADDY_GLOBAL_OPTIONS=local_certs' >> .env
echo 'SECURITY_CONTACT=security@example.test' >> .env
# IPv6 is switched on below, whatever the machine of the test has.
sed -i 's/^COMPOSE_FILE=.*/COMPOSE_FILE=compose.yaml/' .env
check '.env is readable by the owner only' test "$(stat -c %a .env)" = 600
check 'backup key is readable by the owner only' test "$(stat -c %a backup-identity.txt)" = 600
for key in DB_PASSWORD DB_MIGRATOR_PASSWORD REDIS_PASSWORD BACKUP_HMAC_KEY; do
    check "${key} is a generated 40-character secret" grep -Eq "^${key}=[A-Za-z0-9]{40}$" .env
done
check 'APP_KEY is 32 random bytes' grep -Eq '^APP_KEY=base64:[A-Za-z0-9+/]{43}=$' .env
check 'setup refuses to overwrite secrets' bash -c '! ./setup.sh --domain other.localhost --email a@example.test --image '"${IMAGE}"' 2>/dev/null'
DB_PASSWORD="$(env_value DB_PASSWORD)"
DB_MIGRATOR_PASSWORD="$(env_value DB_MIGRATOR_PASSWORD)"

say 'Start the stack'
compose up -d || { echo 'Once more: port 443 of a rented machine is taken for a moment now and then.'; sleep 30; compose up -d; }
docker run -d --name ci-mailpit --network projektrack_backend --network-alias mailpit "${MAILPIT_IMAGE}" >/dev/null
wait_healthy compose app
for service in proxy worker scheduler backup db redis; do
    check "${service} runs" test "$(compose ps --format '{{.State}}' "${service}")" = running
done
check 'migrations ran and exited' test "$(compose ps -a --format '{{.ExitCode}}' migrate)" = 0

say 'Create the tenant and its administrator'
compose exec -T app php artisan projektrack:tenant:create --slug=ci --name='CI Company d.o.o.' \
    --domain="${DOMAIN}" --admin-email=admin@example.test --admin-name='CI Admin'
mails() { compose exec -T app wget -q -O - http://mailpit:8025/api/v1/messages 2>/dev/null || true; }
for _ in $(seq 1 30); do
    mails | grep -q 'admin@example.test' && break
    sleep 2
done
check 'the setup link reached the administrator by mail' bash -c 'grep -q "admin@example.test" <<<"$1"' _ "$(mails)"
check 'the worker sent it' bash -c "docker compose logs worker | grep -q 'ResetPasswordLink.*DONE'"
check 'no setup token in the logs' bash -c "! docker compose logs | grep -qi 'reset-password/'"
check 'the start leaves no warnings in the logs (QA-32)' bash -c "! docker compose logs | grep -qi \"can't preserve\""

say 'Headers and answers through the proxy'
login_headers="$(curl_https -o /dev/null -D - "https://${DOMAIN}/login")"
check 'sign-in page answers 200' grep -q '^HTTP/[0-9.]* 200' <<<"${login_headers}"
check 'X-Robots-Tag noindex' grep -qi '^x-robots-tag: noindex, nofollow, noarchive, nosnippet, noimageindex, notranslate' <<<"${login_headers}"
check 'Referrer-Policy no-referrer' grep -qi '^referrer-policy: no-referrer' <<<"${login_headers}"
check 'nonce-based CSP of the app' grep -qi "^content-security-policy: .*'nonce-" <<<"${login_headers}"
check 'HSTS of the app (request seen as HTTPS)' grep -qi '^strict-transport-security: max-age=31536000; includeSubDomains' <<<"${login_headers}"
check 'secure session cookie' grep -qi '^set-cookie: __Host-sid=.*secure' <<<"${login_headers}"
check 'no Server header' no_header server "${login_headers}"
check 'no Via header (names the proxy software)' no_header via "${login_headers}"
check 'no X-Powered-By header' no_header x-powered-by "${login_headers}"
check 'each header once' bash -c '[[ $(grep -ci "^x-robots-tag:" <<<"$1") -eq 1 && $(grep -ci "^content-security-policy:" <<<"$1") -eq 1 ]]' _ "${login_headers}"

static_headers="$(curl_https -o /dev/null -D - "https://${DOMAIN}/favicon.svg")"
check 'static file: strict CSP' grep -qi "^content-security-policy: default-src 'none'" <<<"${static_headers}"
check 'static file: X-Robots-Tag' grep -qi '^x-robots-tag: noindex' <<<"${static_headers}"
check 'static file: no Server header' no_header server "${static_headers}"
check 'static file: no Via header' no_header via "${static_headers}"

check 'robots.txt disallows everything' bash -c 'curl -sk --resolve "$1:443:127.0.0.1" "https://$1/robots.txt" | grep -q "^Disallow: /$"' _ "${DOMAIN}"
check 'asset manifest is not served' test "$(curl_https -o /dev/null -w '%{http_code}' "https://${DOMAIN}/build/manifest.json")" = 404

check 'security.txt names the address of the operator' bash -c 'curl -sk --resolve "$1:443:127.0.0.1" "https://$1/.well-known/security.txt" | grep -q "^Contact: mailto:security@example.test$"' _ "${DOMAIN}"
for path in /.well-known/other /index.php /x.php /.env /.git/config; do
    check "${path}: 404" test "$(curl_https -o /dev/null -w '%{http_code}' "https://${DOMAIN}${path}")" = 404
    check "${path}: body names no server" body_without_nginx "${path}"
done

big_cookie="x=$(head -c 9000 /dev/zero | tr '\0' a)"
check 'oversized cookie: body names no server' bash -c '! curl -sk --resolve "$1:443:127.0.0.1" -H "Cookie: $2" "https://$1/login" | grep -qi nginx' _ "${DOMAIN}" "${big_cookie}"

redirect="$(curl -s -o /dev/null -D - --resolve "${DOMAIN}:80:127.0.0.1" "http://${DOMAIN}/login")"
check 'HTTP redirects to HTTPS' grep -qi "^location: https://${DOMAIN}/login" <<<"${redirect}"
check 'redirect carries X-Robots-Tag' grep -qi '^x-robots-tag: noindex' <<<"${redirect}"

unknown="$(curl -s -o /dev/null -D - -H 'Host: unknown.example.test' http://127.0.0.1/)"
check 'unknown host: 404' grep -q '^HTTP/[0-9.]* 404' <<<"${unknown}"
check 'unknown host: X-Robots-Tag' grep -qi '^x-robots-tag: noindex' <<<"${unknown}"
wrong_host="$(curl_https -D - -H 'Host: example.test' "https://${DOMAIN}/")"
check 'HTTPS with another Host header: 421' grep -q '^HTTP/[0-9.]* 421' <<<"${wrong_host}"
check 'another Host header: X-Robots-Tag with all six words' grep -qi '^x-robots-tag: noindex, nofollow, noarchive, nosnippet, noimageindex, notranslate' <<<"${wrong_host}"
check 'another Host header: Referrer-Policy' grep -qi '^referrer-policy: no-referrer' <<<"${wrong_host}"
check 'another Host header: no Server header' no_header server "${wrong_host}"
check 'another Host header: no Via header' no_header via "${wrong_host}"
check 'another Host header: no text' test -z "$(curl_https -H 'Host: example.test' "https://${DOMAIN}/")"

check 'health from outside: 404' test "$(curl_https -o /dev/null -w '%{http_code}' "https://${DOMAIN}/health")" = 404
check 'health inside the container: OK' test "$(compose exec -T app wget -q -O - http://127.0.0.1:8080/health)" = OK
check 'forged X-Forwarded-For is ignored' test "$(curl_https -o /dev/null -w '%{http_code}' -H 'X-Forwarded-For: 127.0.0.1' "https://${DOMAIN}/health")" = 404

say 'Own addresses of an organization'
own() { curl -sk -o /dev/null -w '%{http_code}' --resolve "$1:443:127.0.0.1" "https://$1/login"; }
compose exec -T -e HOME=/tmp -e XDG_CONFIG_HOME=/tmp/config app php artisan tinker --execute="app(App\Tenancy\TenantContext::class)->run(App\Models\Tenant::query()->sole(), fn () => App\Models\TenantDomain::query()->create(['host' => 'own.example.test', 'kind' => 'custom', 'is_primary' => false, 'verified_at' => now()]));"
check 'without a key an own address gets no certificate' test "$(own own.example.test)" = 000
echo 'CERTIFICATE_KEY=0123456789abcdef' >> .env
compose up -d
wait_healthy compose app
for _ in $(seq 1 30); do [[ "$(own own.example.test)" == 200 ]] && break; sleep 2; done
check 'a proved address gets a certificate and opens the workspace' test "$(own own.example.test)" = 200
check 'an unknown address gets no certificate' test "$(own unknown.example.test)" = 000
check 'the main address still answers' test "$(own "${DOMAIN}")" = 200
check 'own address: HTTP redirects to HTTPS' bash -c 'curl -s -o /dev/null -D - -H "Host: own.example.test" http://127.0.0.1/login | grep -qi "^location: https://own.example.test/login"'
check 'nobody learns from outside which addresses exist' test "$(curl_https -o /dev/null -w '%{http_code}' "https://${DOMAIN}/certificate?domain=own.example.test")" = 404

say 'Isolation and database rights'
check 'the proxy cannot reach the database' bash -c '! docker compose exec -T proxy nc -z -w 3 db 3306 2>/dev/null'
runtime_sql() { compose exec -T -e MYSQL_PWD="${DB_PASSWORD}" db mariadb -uprojektrack projektrack -e "$1"; }
refused() { ! runtime_sql "$1" >/dev/null 2>&1; }
check 'runtime account reads' runtime_sql 'SELECT COUNT(*) FROM tenants'
check 'runtime account cannot delete from the audit log' refused 'DELETE FROM audit_log'
check 'runtime account cannot update the audit log' refused 'UPDATE audit_log SET action = action'
check 'runtime account cannot change the schema' refused 'CREATE TABLE probe (id INT)'
check 'the app container has no migrations password' bash -c '! docker compose exec -T app env | grep -q "$1"' _ "${DB_MIGRATOR_PASSWORD}"

say 'Limits and rights of each part (S-1949)'
for service in proxy app worker scheduler backup db redis; do
    limits="$(docker inspect --format '{{.HostConfig.Memory}} {{.HostConfig.NanoCpus}} {{.HostConfig.PidsLimit}}' "$(compose ps -q "${service}")")"
    check "${service}: memory, processors and processes are limited" grep -Eq '^[1-9][0-9]* [1-9][0-9]* [1-9][0-9]*$' <<<"${limits}"
done
check 'a value of .env replaces a limit' bash -c 'JOB_MEMORY=600m docker compose config worker | grep -q "mem_limit: \"629145600\""'
for service in db redis; do
    check "${service}: no right at all" bash -c 'docker compose exec -T "$1" cat /proc/1/status | grep -Eq "^CapBnd:[[:space:]]0+$"' _ "${service}"
    check "${service}: not root" bash -c '[[ "$(docker compose exec -T "$1" id -u)" != 0 ]]' _ "${service}"
    check "${service}: its file system is read-only" test "$(docker inspect --format '{{.HostConfig.ReadonlyRootfs}}' "$(compose ps -q "${service}")")" = true
    check "${service}: cannot write outside its folders" bash -c '! docker compose exec -T "$1" sh -c "touch /usr/local/probe || touch /etc/probe || touch /var/probe" 2>/dev/null' _ "${service}"
done
check 'db: writes to its data and its folder for temporary files' compose exec -T db sh -c 'touch /tmp/probe /var/lib/mysql/probe && rm /tmp/probe /var/lib/mysql/probe'
check 'redis: writes to its data' compose exec -T redis sh -c 'touch /data/probe && rm /data/probe'

worker="$(compose ps -q worker)"
others() { docker inspect --format '{{.Name}} {{.State.StartedAt}} {{.RestartCount}}' $(compose ps -q proxy app scheduler backup db redis); }
others_before="$(others)"
: > "${work}/answers"
(while true; do curl_https -o /dev/null -m 10 -w '%{http_code}\n' "https://${DOMAIN}/login" >> "${work}/answers" || true; sleep 0.5; done) &
asking=$!
greedy=0
compose exec -T worker php -d memory_limit=-1 -r '$all = []; while (true) { $all[] = str_repeat("x", 1 << 20); }' >/dev/null 2>&1 || greedy=$?
check 'a job over the memory of its part is ended by the system' test "${greedy}" = 137
# The main process of the part, as when the system picks that one.
sudo -n kill -9 "$(docker inspect --format '{{.State.Pid}}' "${worker}")"
for _ in $(seq 1 30); do [[ "$(docker inspect --format '{{.State.Running}} {{.RestartCount}}' "${worker}")" == 'true 1' ]] && break; sleep 1; done
check 'the part starts again by itself' test "$(docker inspect --format '{{.State.Running}} {{.RestartCount}}' "${worker}")" = 'true 1'
kill "${asking}" 2>/dev/null || true
wait "${asking}" 2>/dev/null || true
check 'the sign-in page answered all the time' test "$(sort -u "${work}/answers")" = 200
check 'no other part was started again' test "$(others)" = "${others_before}"

say 'Backup'
compose exec -T app sh -c 'mkdir -p storage/app/private && printf "restore drill\n" > storage/app/private/drill.txt'
compose exec -T backup projektrack-backup run
stamp="$(as_root 'ls /backups' | grep -E '^[0-9]{8}T[0-9]{6}Z$' | tail -n 1)"
check 'a backup folder was written' test -n "${stamp}"
check 'backup files are encrypted' bash -c 'grep -q "age-encryption.org/v1" <<<"$1"' _ "$(as_root "head -c 21 /backups/${stamp}/database.sql.gz.age")"
check 'checksum list is signed' as_root "test -s /backups/${stamp}/SHA256SUMS.hmac"
check 'backup health check passes' compose exec -T backup projektrack-backup check

dump() { "$1" exec -T -e MYSQL_PWD="${DB_MIGRATOR_PASSWORD}" db mariadb-dump -uprojektrack_migrator --single-transaction --skip-dump-date --skip-comments --no-tablespaces projektrack | sha256sum; }
files() { "$1" exec -T "$2" sh -c 'cd /app/storage && find app -type f -exec sha256sum {} + | sort' | sha256sum; }
before_db="$(dump compose)"
before_files="$(files compose app)"

say 'Restore drill into a second, empty stack'
second up -d db redis
wait_healthy second db

# A backup with a changed checksum list must be refused before anything is written.
as_root "cp -a /backups/${stamp} /backups/${FORGED} && sha256sum /dev/null > /backups/${FORGED}/SHA256SUMS"
check 'a forged backup is refused' bash -c '
    PROJEKTRACK_SUBNET=172.31.241.0/24 PROJEKTRACK_IP_RANGE=172.31.241.128/25 PROXY_IP=172.31.241.10 COMPOSE_PROJECT_NAME="$1" \
        docker compose --profile restore run --rm -T restore restore "$2" 2>&1 | grep -q "HMAC mismatch"' _ "${SECOND}" "${FORGED}"

second --profile restore run --rm -T restore restore "${stamp}"
after_db="$(dump second)"
check 'database identical after restore' test "${before_db}" = "${after_db}"
second up -d app
wait_healthy second app
after_files="$(files second app)"
check 'files identical after restore' test "${before_files}" = "${after_files}"
check 'restored instance is healthy' test "$(second exec -T app wget -q -O - http://127.0.0.1:8080/health)" = OK
check 'restore refuses a non-empty instance' bash -c '
    PROJEKTRACK_SUBNET=172.31.241.0/24 PROJEKTRACK_IP_RANGE=172.31.241.128/25 PROXY_IP=172.31.241.10 COMPOSE_PROJECT_NAME="$1" \
        docker compose --profile restore run --rm -T restore restore "$2" 2>&1 | grep -q "not empty"' _ "${SECOND}" "${stamp}"

say 'Virus scan of a large file within its limits (S-1949)'
echo 'UPLOAD_CLAMD=tcp://clamav:3310' >> .env
compose --profile scan up -d
# The first start downloads the signatures.
# Without its profile Compose does not know the service.
check 'the scanner becomes healthy' wait_healthy 'compose --profile scan' clamav 300
wait_healthy compose app
check 'a file of 25 MB is scanned' grep -q 'scan says clean' <<<"$(compose exec -T -e HOME=/tmp -e XDG_CONFIG_HOME=/tmp/config app php artisan tinker --execute="echo 'scan says '.app(App\Files\MalwareScan::class)->scan(random_bytes(25 * 1024 * 1024));" 2>&1)"
scanner="$(compose --profile scan ps -q clamav)"
check 'the updater of the signatures runs' bash -c '! docker logs "$1" 2>&1 | grep -qE "init failed|Initialization error"' _ "${scanner}"
check 'the scanner was not stopped for its memory' test "$(docker inspect --format '{{.State.OOMKilled}} {{.RestartCount}}' "${scanner}")" = 'false 0'
docker inspect --format 'Scanner: ended for memory {{.State.OOMKilled}}, restarts {{.RestartCount}}, {{json .State.Health}}' "${scanner}" | cut -c1-1500
docker stats --no-stream --format 'Scanner: {{.MemUsage}}' "${scanner}"
docker logs --tail 60 "${scanner}" 2>&1 || true
compose --profile scan stop clamav >/dev/null
sed -i '/^UPLOAD_CLAMD=/d' .env

say 'The address of a visitor, over IPv4 and IPv6 (S-1950)'
# Visitors of their own, not the host: a request of the host itself gets another address on the way.
sudo -n ip netns add ci-visitor
sudo -n ip link add ci-host type veth peer name ci-guest netns ci-visitor
sudo -n ip addr add 198.51.100.1/24 dev ci-host
# A /48 on the way, so visitors come from several networks of /64.
sudo -n ip -6 addr add 2001:db8::1/48 dev ci-host nodad
sudo -n ip link set ci-host up
in_visitor() { sudo -n ip netns exec ci-visitor "$@"; }
in_visitor ip link set lo up
in_visitor ip addr add 198.51.100.25/24 dev ci-guest
OFFICE=2001:db8:0:25::1
for address in "${OFFICE}" $(seq -f '2001:db8:0:66::%g' 1 25); do in_visitor ip -6 addr add "${address}/48" dev ci-guest nodad; done
in_visitor ip link set ci-guest up
# visit <own address> <curl options ...>
visit() {
    local from="$1" to=198.51.100.1; shift
    [[ "${from}" == *:* ]] && to='[2001:db8::1]'
    in_visitor curl -sk -m 20 --interface "${from}" --resolve "${DOMAIN}:443:${to}" "$@"
}
# sign_in <own address> <e-mail> <password> [curl options]: the status of the answer.
sign_in() {
    local from="$1" mail="$2" password="$3" jar="${work}/jar" token; shift 3
    sudo -n rm -f "${jar}"
    visit "${from}" -c "${jar}" -o /dev/null "https://${DOMAIN}/login"
    token="$(sudo -n awk '$6 == "XSRF-TOKEN" { print $7 }' "${jar}")"
    visit "${from}" -b "${jar}" -o /dev/null -w '%{http_code}' -H 'Accept: application/json' -H "X-XSRF-TOKEN: $(printf '%b' "${token//%/\\x}")" \
        --data-urlencode "email=${mail}" --data-urlencode "password=${password}" "$@" "https://${DOMAIN}/login"
}
last_sign_in() { compose exec -T -e MYSQL_PWD="${DB_PASSWORD}" db mariadb -uprojektrack -N projektrack -e "SELECT ip_address FROM audit_log WHERE action = 'auth.login' ORDER BY id DESC LIMIT 1"; }
password="$(openssl rand -hex 16)"
compose up -d
wait_healthy compose app
compose exec -T -e HOME=/tmp -e XDG_CONFIG_HOME=/tmp/config app php artisan tinker --execute="app(App\Tenancy\TenantContext::class)->run(App\Models\Tenant::query()->sole(), fn () => App\Models\User::query()->where('email', 'admin@example.test')->sole()->forceFill(['password' => '${password}'])->save());"

check 'without IPv6 the network of the stack is IPv4 only' test "$(docker network inspect --format '{{.EnableIPv6}}' projektrack_frontend)" = false
check 'without IPv6: a sign-in over IPv4 works' test "$(sign_in 198.51.100.25 admin@example.test "${password}")" = 200
check 'without IPv6: the audit log names the visitor' test "$(last_sign_in)" = 198.51.100.25

# As the guide says for an instance that runs already.
sed -i 's/^COMPOSE_FILE=.*/COMPOSE_FILE=compose.yaml:compose.ipv6.yaml/' .env
docker rm -f ci-mailpit >/dev/null
second --profile restore down -v >/dev/null 2>&1
compose down
compose up -d
wait_healthy compose app
for _ in $(seq 1 30); do [[ "$(curl_https -o /dev/null -w '%{http_code}' "https://${DOMAIN}/login")" == 200 ]] && break; sleep 2; done
check 'compose.ipv6.yaml gives the network IPv6' test "$(docker network inspect --format '{{.EnableIPv6}}' projektrack_frontend)" = true
check 'over IPv6: a sign-in works' test "$(sign_in "${OFFICE}" admin@example.test "${password}")" = 200
check 'over IPv6: the audit log names the visitor' test "$(last_sign_in)" = "${OFFICE}"
check 'with IPv6: a sign-in over IPv4 works' test "$(sign_in 198.51.100.25 admin@example.test "${password}")" = 200
check 'with IPv6: the audit log names the visitor over IPv4' test "$(last_sign_in)" = 198.51.100.25
# Another address and another name each time, so only the limit for the network can end it. All within its minute.
for number in $(seq 1 25); do locked="$(sign_in "2001:db8:0:66::${number}" "somebody${number}@example.test" wrong)"; [[ "${locked}" == 429 ]] && break; done
check 'wrong passwords from ever new addresses lock out their network of /64' test "${locked}" = 429
check 'and no other one; an address somebody claims is not believed' test "$(sign_in "${OFFICE}" admin@example.test "${password}" -H 'X-Forwarded-For: 2001:db8:0:66::1' -H 'Forwarded: for="[2001:db8:0:66::1]"')" = 200
check 'the audit log names the real address' test "$(last_sign_in)" = "${OFFICE}"
check 'the application trusts the proxy only' test "$(compose exec -T app printenv TRUSTED_PROXIES)" = 172.31.240.10
found="$(compose exec -T app php artisan projektrack:doctor 2>&1 || true)"
check 'the system check runs' test "$(grep -c '^OK ' <<<"${found}")" -gt 5
check 'and names no address of a gateway' bash -c '! grep -Eq "\((172\.31\.240\.1|f[cd][0-9a-f:]+)\)" <<<"$1"' _ "${found}"
for service in app scheduler; do
    check "${service}: knows the networks of gateways" test "$(compose exec -T "${service}" printenv PROXY_NETWORKS)" = 172.31.240.0/24,fc00::/7
done

say 'A full cache refuses to write and drops nothing (S-1949)'
cache() { compose exec -T redis valkey-cli "$@"; }
cache SET ci:lock held EX 3600 >/dev/null
check 'the limit of the cache is below that of its part' test "$(cache CONFIG GET maxmemory | tail -n 1 | tr -d '\r')" = 268435456
# Ordinary writes of 1 MB each, more than fit.
filled="$(compose exec -T redis sh -c 'for number in $(seq 1 300); do head -c 1048576 /dev/zero | tr "\0" x | valkey-cli -x SET "ci:fill:${number}" 2>&1; done' | grep OOM | tail -n 1 || true)"
check 'a write over the limit is refused' grep -q OOM <<<"${filled}"
# Time for it to write its file anew, which needs memory too.
sleep 30
check 'the cache was neither ended nor started again' test "$(docker inspect --format '{{.State.Running}} {{.State.OOMKilled}} {{.RestartCount}}' "$(compose ps -q redis)")" = 'true false 0'
check 'what was there is still there' test "$(cache GET ci:lock | tr -d '\r')" = held
check 'the system check says so' grep -q REDIS_MAXMEMORY <<<"$(compose exec -T app php artisan projektrack:doctor --external="https://${DOMAIN}" 2>&1 || true)"
compose restart redis >/dev/null
check 'with all of it, it starts again' wait_healthy compose redis
check 'and still knows what was there' test "$(cache GET ci:lock | tr -d '\r')" = held
compose exec -T redis sh -c 'for number in $(seq 1 300); do echo "DEL ci:fill:${number}"; done | valkey-cli' >/dev/null
check 'with room again a sign-in works' test "$(sign_in "${OFFICE}" admin@example.test "${password}")" = 200

say 'Errors of the proxy itself'
compose stop app >/dev/null
down_headers="$(curl_https -o /dev/null -D - "https://${DOMAIN}/login")"
check 'application down: 502' grep -q '^HTTP/[0-9.]* 502' <<<"${down_headers}"
check 'application down: X-Robots-Tag' grep -qi '^x-robots-tag: noindex' <<<"${down_headers}"
check 'application down: no Server header' no_header server "${down_headers}"
check 'application down: no Via header' no_header via "${down_headers}"

say 'A Docker that hands visitors over IPv6 on with its own address is named (S-1950)'
[[ -e /etc/docker/daemon.json ]] || echo '{}' | sudo -n tee /etc/docker/daemon.json >/dev/null
cp /etc/docker/daemon.json "${work}/daemon.json"
jq '. + {"ip6tables": false}' "${work}/daemon.json" | sudo -n tee /etc/docker/daemon.json >/dev/null
sudo -n systemctl restart docker
compose down
compose up -d
wait_healthy compose app
for _ in $(seq 1 30); do [[ "$(curl_https -o /dev/null -w '%{http_code}' "https://${DOMAIN}/login")" == 200 ]] && break; sleep 2; done
check 'a sign-in over IPv6 works' test "$(sign_in "${OFFICE}" admin@example.test "${password}")" = 200
between="$(last_sign_in)"
echo "The application saw ${between}."
check 'the application sees a gateway' grep -Eq '^(172\.31\.240\.1|f[cd][0-9a-f:]+)$' <<<"${between}"
check 'the system check names it' grep -qF "(${between})" <<<"$(compose exec -T scheduler php artisan projektrack:doctor 2>&1 || true)"

say "Result: ${failures} failed"
[[ ${failures} -eq 0 ]]
