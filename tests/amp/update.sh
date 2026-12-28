#!/usr/bin/env bash
# Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
# SPDX-License-Identifier: AGPL-3.0-only
#
# CI test of the update on plain hosting (S-1876 to S-1880), on MariaDB and
# MySQL: a release from a ZIP on Apache, updated by the scheduler to one with
# a higher version, and taken back. Then releases that are broken on purpose,
# and an update whose process is killed in each step: every time the version
# before runs again, with every file and every row as before. At last 100,000
# entries of time within the promised time, and a web server that never looks
# whether a file has changed. Needs a ZIP of deploy/release/build-zip.sh.
# Usage: tests/amp/update.sh <built ZIP> [mariadb|mysql ...]
set -Eeuo pipefail

zip="$(realpath "${1:?built ZIP}")"
shift
databases=("$@")
[[ ${#databases[@]} -gt 0 ]] || databases=(mariadb mysql)
declare -A images=(
    [mariadb]='mariadb:11.4@sha256:221c31c85c2243416cd7067326bc803694243bcf1d1edd3e655bee3e3124a476'
    [mysql]='mysql:8.4@sha256:dda33f32f0a2dce4cdbf3ffc3ea4db2a99d8f3fa4f22ad41986995f5b9fa46e5'
)
here="$(cd "$(dirname "$0")" && pwd)"
work="$(mktemp -d)"
failures=0
say() { printf '\n== %s\n' "$*"; }
check() { local name="$1"; shift; if "$@"; then printf 'ok    %s\n' "${name}"; else printf 'FAIL  %s\n' "${name}"; failures=$((failures + 1)); fi; }

cleanup() {
    status=$?
    if [[ ${status} -ne 0 || ${failures} -ne 0 ]]; then
        docker exec upd-web sh -c 'cat /srv/site/storage/update/state.json; tail -n 80 /srv/site/storage/logs/*.log' 2>/dev/null || true
    fi
    docker rm -f upd-web upd-db >/dev/null 2>&1 || true
    docker network rm upd >/dev/null 2>&1 || true
    rm -rf "${work}"
}
trap cleanup EXIT

say 'Releases'
php "${here}/update-releases.php" "${zip}" "${work}/releases"
# Names for the sample data: a release does not carry the package that makes them up.
faker="$(php -r 'foreach (json_decode(file_get_contents($argv[1]), true)["packages-dev"] as $p) { if ($p["name"] === "fakerphp/faker") { echo $p["version"]; } }' "${here}/../../composer.lock")"
composer require --quiet --no-interaction --working-dir="$(mkdir "${work}/faker" && echo "${work}/faker")" "fakerphp/faker:${faker}"
chmod -R a+rX "${work}"

docker build -q -t upd-web - >/dev/null <<'DOCKER'
FROM php:8.4-apache@sha256:95c1a1dfaaffef4bcfee563838c50620457a3c00196c4bf5ddb66934d707fea2
RUN apt-get update -qq && apt-get install -y -qq libicu-dev libpng-dev libzip-dev unzip procps >/dev/null \
 && docker-php-ext-install -j"$(nproc)" intl pdo_mysql bcmath gd zip opcache >/dev/null \
 && a2enmod rewrite headers >/dev/null \
 && sed -i 's#/var/www/html#/srv/site/public#' /etc/apache2/sites-available/000-default.conf \
 && printf '<Directory /srv/>\nAllowOverride All\nRequire all granted\n</Directory>\nServerTokens Prod\n' > /etc/apache2/conf-enabled/site.conf \
 && mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" && mkdir /srv/site && chown www-data:www-data /srv/site
DOCKER
docker network create upd >/dev/null

in_() { docker exec -u www-data -w /srv/site upd-web "$@"; }
php_() { in_ php artisan "$@"; }
state() { in_ php -r '$s = json_decode((string) @file_get_contents("storage/update/state.json"), true); echo $s[$argv[1]] ?? "";' "$1"; }
version() { in_ cat VERSION; }
page() { in_ curl -s -o /dev/null -w '%{http_code}' http://test.localhost/login; }
# Every file of the program, and every row of every table. Left out is what the update writes about itself, the
# time the program was seen last, and "stay signed in", which ends when it is taken back by hand.
files() { in_ sh -c 'find . -type f ! -path "./storage/*" ! -path "./bootstrap/cache/*" ! -path "./tests/*" -print0 | sort -z | xargs -0 sha256sum'; }
rows() { in_ php -d memory_limit=2G tests/backup/checksum.php audit_log audit_chain_heads app_notifications notifications check_results instance_state.latest_time users.remember_token; }
offer() { in_ sh -c 'rm -f storage/releases/*'; for file in "${work}/releases/$1"/*; do docker exec -i -u www-data upd-web sh -c "cat > /srv/site/storage/releases/$(basename "${file}")" < "${file}"; done; }
ask() { offer "$1"; php_ projektrack:update:check >"${work}/check" 2>&1 || { cat "${work}/check"; return 1; }; rows > "${work}/rows"; in_ php /tmp/update-ask.php; }
as_before() {
    check "$1: version" test "$(version)" = 0.30.1
    check "$1: pages are open" test "$(page)" = 200
    files > "${work}/files.now"; check "$1: every file" cmp "${work}/files" "${work}/files.now"
    rows > "${work}/rows.now"; check "$1: every row" diff "${work}/rows" "${work}/rows.now"
    check "$1: no snapshot stays" test -z "$(in_ sh -c 'ls storage/snapshots')"
    check "$1: the audit chain holds" php_ projektrack:audit:verify
}

for database in "${databases[@]}"; do
    say "${database}: install 0.30.1"
    docker rm -f upd-web upd-db >/dev/null 2>&1 || true
    if [[ ${database} == mysql ]]; then health='mysqladmin ping -h 127.0.0.1 -usite -psynthetic-password'; else health='healthcheck.sh --connect --innodb_initialized'; fi
    docker run -d --name upd-db --network upd \
        -e MARIADB_RANDOM_ROOT_PASSWORD=1 -e MARIADB_DATABASE=site -e MARIADB_USER=site -e MARIADB_PASSWORD=synthetic-password \
        -e MYSQL_RANDOM_ROOT_PASSWORD=1 -e MYSQL_DATABASE=site -e MYSQL_USER=site -e MYSQL_PASSWORD=synthetic-password \
        --health-cmd "${health}" --health-interval 3s --health-retries 40 "${images[${database}]}" >/dev/null
    docker run -d --name upd-web --network upd -v "${work}/releases:/releases:ro" -v "${work}/faker:/faker:ro" -v "${here}/update-ask.php:/tmp/update-ask.php:ro" upd-web >/dev/null
    in_ sh -c 'unzip -q /releases/from/*.zip -d /tmp/x && cp -r /tmp/x/*/. /srv/site/ && rm -rf /tmp/x && mkdir -p tests/backup'
    docker exec -i -u www-data upd-web sh -c 'cat > /srv/site/tests/backup/checksum.php' < "${here}/../backup/checksum.php"
    for _ in $(seq 1 60); do [[ "$(docker inspect -f '{{.State.Health.Status}}' upd-db)" == healthy ]] && break; sleep 2; done
    php_ projektrack:install >/dev/null
    for pair in APP_URL=http://test.localhost DB_CONNECTION="${database}" DB_HOST=upd-db DB_DATABASE=site DB_USERNAME=site DB_PASSWORD=synthetic-password \
        APP_ENV=staging MAIL_MAILER=log LOG_LEVEL=debug MAIL_FROM_ADDRESS=noreply@example.test DOCTOR_OPERATOR_TENANT=test; do
        in_ sed -i "s|^${pair%%=*}=.*|${pair}|" .env
    done
    php_ projektrack:install --slug=test --name='Test d.o.o.' --admin-email=admin@example.test --admin-name='Test Admin' >/dev/null
    php_ projektrack:backup:key > "${work}/keys"
    for name in BACKUP_PUBLIC_KEY BACKUP_SIGNING_KEY; do in_ sed -i "s|^${name}=.*|$(grep "^${name}=" "${work}/keys")|" .env; done
    # Entries of time, approved ones, issued invoices, in a company of its own beside the operator.
    in_ env APP_URL=http://sample.localhost php -d auto_prepend_file=/faker/vendor/autoload.php artisan db:seed --class=PerformanceSeeder --force >/dev/null
    in_ mkdir -p public/.well-known && in_ sh -c 'echo host > public/.well-known/acme'
    php_ schedule:run >/dev/null
    page >/dev/null
    files > "${work}/files"
    in_ sha256sum .env > "${work}/env"

    say "${database}: broken on purpose"
    for broken in database web; do
        ask "${broken}"
        saved="$(in_ sh -c 'ls storage/backups | wc -l')"
        php_ schedule:run
        check "${broken}: a backup was made" test "$(in_ sh -c 'ls storage/backups | wc -l')" -gt "${saved}"
        check "${broken}: failed" test "$(state phase)" = failed
        as_before "${broken}"
        php_ schedule:run >/dev/null
        check "${broken}: the operator is told, without a message of an error" in_ sh -c 'cat storage/logs/laravel*.log > /tmp/mails && grep -q "To: .*admin@example.test" /tmp/mails && ! grep -h -A60 "^Subject:" /tmp/mails | grep -q "broken on purpose"'
    done

    say "${database}: the process is killed"
    for step in prepare backup close snapshot exchange migrate check; do
        # The release that does not answer gets as far as the last step.
        if [[ ${step} == check ]]; then ask web; else ask database; fi
        in_ php artisan schedule:run >/dev/null 2>&1 &
        for _ in $(seq 1 3000); do [[ "$(state step)" == "${step}" || "$(state phase)" == back || "$(state phase)" == failed ]] && break; done
        docker exec upd-web pkill -9 -f 'artisan schedule:run' || true
        wait || true
        # A child that still works holds the lock: the scheduler waits for it, and only then goes back.
        for _ in $(seq 1 60); do php_ schedule:run >/dev/null 2>&1 || true; [[ "$(state phase)" == failed ]] && break; sleep 5; done
        check "killed in ${step}: failed" test "$(state phase)" = failed
        as_before "killed in ${step}"
    done

    say "${database}: 100,000 entries of time"
    # The web server never looks whether a file has changed.
    docker exec upd-web sh -c 'printf "opcache.enable=1\nopcache.validate_timestamps=0\n" > /usr/local/etc/php/conf.d/zz-old.ini && apache2ctl graceful'
    page >/dev/null
    ask good
    start=${SECONDS}
    in_ php artisan schedule:run >/dev/null 2>&1 &
    seen=''
    while [[ "$(state phase)" != done && "$(state phase)" != failed && $((SECONDS - start)) -lt 900 ]]; do
        [[ -n "${seen}" || "$(page)" != 503 ]] || seen="$(in_ curl -s -D - http://test.localhost/login)"
        # The files of an update are for their owner only.
        if in_ test -f storage/update/state.json; then modes="$(in_ sh -c 'stat -c %a storage/update storage/snapshots storage/update/state.json; for f in storage/snapshots/*; do [ -f "$f" ] && stat -c %a "$f"; done' 2>/dev/null | sort -u | tr '\n' ' ')"; fi
        sleep 1
    done
    wait || true
    took=$((SECONDS - start))
    closed="$(in_ php -r '$s = json_decode(file_get_contents("storage/update/state.json"), true); echo $s["opened"] - $s["closed"];')"
    echo "took ${took} s, closed for ${closed} s, rights ${modes:-}"
    check 'the new version runs' test "$(version)" = 0.31.1
    check 'its pages answer' test "$(page)" = 200
    check 'less than 5 minutes' test "${took}" -lt 300
    check 'closed for less than 3 of them' test "${closed}" -lt 180
    check 'everybody saw the page for maintenance, noindex and without a name' bash -c 'grep -q " 503" <<<"$1" && grep -qi "x-robots-tag: noindex" <<<"$1" && ! grep -qiE "projektra|laravel|0\.3[01]\.1" <<<"$1"' _ "${seen}"
    check 'for the owner only' test "${modes:-}" = '600 700 '
    check 'files of the old version are gone' in_ sh -c '! test -e app/OnlyOld.php && ! test -e public/only-old.txt && test -e public/only-new.txt'
    check 'what the host put there stays' in_ grep -q host public/.well-known/acme
    check '.env is untouched' bash -c 'docker exec -u www-data -w /srv/site upd-web sha256sum .env | cmp - "$1"' _ "${work}/env"
    check 'the scheduler goes on' php_ schedule:run
    check 'a second update has to wait for the word that this one is good' bash -c '! docker exec -u www-data -w /srv/site upd-web php artisan projektrack:update:check >/dev/null 2>&1'

    say "${database}: taken back by hand"
    check 'another version typed: nothing happens' bash -c '! docker exec -u www-data -w /srv/site upd-web php artisan projektrack:update:back --to=0.1.0 >/dev/null'
    php_ projektrack:update:back --to=0.30.1 | tee "${work}/back"
    check 'it says what is the same' grep -qE '[0-9]+ / [0-9a-f]{16}' "${work}/back"
    as_before 'by hand'
    check 'nothing to go back to any more' bash -c '! docker exec -u www-data -w /srv/site upd-web php artisan projektrack:update:back --to=0.30.1 >/dev/null'
done

say "Result: ${failures} failed"
[[ ${failures} -eq 0 ]]
