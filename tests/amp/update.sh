#!/usr/bin/env bash
# Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
# SPDX-License-Identifier: AGPL-3.0-only
#
# CI test of the update on plain hosting (S-1876 to S-1880), on MariaDB,
# MySQL and SQLite: a release from a ZIP on Apache, and an update by the
# scheduler that is broken on purpose in each step, stopped in the middle of
# each step, and whose way back is stopped or fails: every time the version
# before runs again, with every file and every row as before. Then one that
# works, with 100,000 entries of time, within the promised time and with a web
# server that never looks whether a file has changed; it is taken back after
# somebody has worked. At last what is left of it after a day.
# Needs a ZIP of deploy/release/build-zip.sh.
# Usage: tests/amp/update.sh <built ZIP> [mariadb|mysql|sqlite ...]
set -Eeuo pipefail

zip="$(realpath "${1:?built ZIP}")"
shift
databases=("$@")
[[ ${#databases[@]} -gt 0 ]] || databases=(mariadb mysql sqlite)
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
php -d memory_limit=2G "${here}/update-releases.php" "${zip}" "${work}/releases"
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
# time the program was seen last, and "stay signed in" and shared links, which end when it is taken back by hand.
files() { in_ sh -c 'find . -type f ! -path "./storage/*" ! -path "./bootstrap/cache/*" ! -path "./tests/*" -print0 | sort -z | xargs -0 sha256sum'; }
rows() { in_ php -d memory_limit=2G tests/backup/checksum.php audit_log audit_chain_heads app_notifications notifications check_results instance_state.latest_time users.remember_token shared_links.expires_at; }
offer() { in_ sh -c 'rm -f storage/releases/*'; for file in "${work}/releases/$1"/*; do docker exec -i -u www-data upd-web sh -c "cat > /srv/site/storage/releases/$(basename "${file}")" < "${file}"; done; }
ask() { offer "$1"; php_ projektrack:update:check >"${work}/check" 2>&1 || { cat "${work}/check"; return 1; }; rows > "${work}/rows"; in_ sh -c ': > storage/logs/update.log'; in_ php /tmp/update-ask.php; }
# Waits inside the site until something is so.
until_() { in_ timeout 600 sh -c "until $1; do sleep 0.1; done" 2>/dev/null; }
hold() { in_ touch "storage/hold-$1"; }
go_on() { in_ sh -c 'rm -f storage/held-*'; }
# The entries that PerformanceSeeder makes have no chain, so its company is broken from there on: the same as before.
chain() { php_ projektrack:audit:verify | grep -v ': intact, '; }
# What the program compares and names itself: the same in the snapshot and after the way back.
kept() { in_ sh -c 'grep -hoE "[^ ].*: [0-9]+ / [0-9a-f]{16}$" storage/logs/update.log'; }
kept_twice() { [[ "$(kept | sort -u | wc -l)" -ge 5 && -z "$(kept | sort | uniq -u)" ]]; }
as_before() {
    check "$1: version" test "$(version)" = 0.30.1
    check "$1: pages are open" test "$(page)" = 200
    files > "${work}/files.now"; check "$1: every file" cmp "${work}/files" "${work}/files.now"
    rows > "${work}/rows.now"; check "$1: every row" diff "${work}/rows" "${work}/rows.now"
    check "$1: no snapshot stays" test -z "$(in_ sh -c 'ls storage/snapshots')"
    check "$1: the audit chain holds" test "$(chain)" = "${chain_before}"
    check "$1: no work folder stays" in_ sh -c '! ls -d storage/framework/backup-*/ 2>/dev/null'
}

# The company of the operator, and one with entries of time, approved ones, and issued invoices.
fill() {
    php_ projektrack:install --slug=test --name='Test d.o.o.' --admin-email=admin@example.test --admin-name='Test Admin' >/dev/null
    in_ env APP_URL=http://sample.localhost php -d auto_prepend_file=/faker/vendor/autoload.php artisan db:seed --class=PerformanceSeeder --force >/dev/null
    php_ schedule:run >/dev/null
    page >/dev/null
    files > "${work}/files"
    chain_before="$(chain || true)"
    check 'the chains of the other companies hold' test "$(php_ projektrack:audit:verify | grep -c ': intact, ')" -ge 2
    echo "before: $(wc -l < "${work}/files") files"; in_ php -d memory_limit=2G tests/backup/checksum.php | grep -E '^(invoices|time_entries|audit_log|number_sequences) '
}

for database in "${databases[@]}"; do
    say "${database}: install 0.30.1"
    docker rm -f upd-web upd-db >/dev/null 2>&1 || true
    if [[ ${database} == mysql ]]; then health='mysqladmin ping -h 127.0.0.1 -usite -psynthetic-password'; else health='healthcheck.sh --connect --innodb_initialized'; fi
    [[ ${database} == sqlite ]] || docker run -d --name upd-db --network upd \
        -e MARIADB_RANDOM_ROOT_PASSWORD=1 -e MARIADB_DATABASE=site -e MARIADB_USER=site -e MARIADB_PASSWORD=synthetic-password \
        -e MYSQL_RANDOM_ROOT_PASSWORD=1 -e MYSQL_DATABASE=site -e MYSQL_USER=site -e MYSQL_PASSWORD=synthetic-password \
        --health-cmd "${health}" --health-interval 3s --health-retries 40 "${images[${database}]}" >/dev/null
    docker run -d --name upd-web --network upd -v "${work}/releases:/releases:ro" -v "${work}/faker:/faker:ro" -v "${here}/update-ask.php:/tmp/update-ask.php:ro" upd-web >/dev/null
    in_ sh -c 'unzip -q /releases/from/*.zip -d /tmp/x && cp -r /tmp/x/*/. /srv/site/ && rm -rf /tmp/x && mkdir -p tests/backup'
    docker exec -i -u www-data upd-web sh -c 'cat > /srv/site/tests/backup/checksum.php' < "${here}/../backup/checksum.php"
    [[ ${database} == sqlite ]] || for _ in $(seq 1 60); do [[ "$(docker inspect -f '{{.State.Health.Status}}' upd-db)" == healthy ]] && break; sleep 2; done
    php_ projektrack:install >/dev/null
    name=site
    if [[ ${database} == sqlite ]]; then name=/srv/site/storage/site.sqlite; in_ touch "${name}"; fi
    for pair in APP_URL=http://test.localhost DB_CONNECTION="${database}" DB_HOST=upd-db DB_DATABASE="${name}" DB_USERNAME=site DB_PASSWORD=synthetic-password \
        APP_ENV=staging MAIL_MAILER=log LOG_LEVEL=debug MAIL_FROM_ADDRESS=noreply@example.test DOCTOR_OPERATOR_TENANT=test; do
        in_ sed -i "s|^${pair%%=*}=.*|${pair}|" .env
    done
    php_ projektrack:backup:key > "${work}/keys"
    for name in BACKUP_PUBLIC_KEY BACKUP_SIGNING_KEY; do in_ sed -i "s|^${name}=.*|$(grep "^${name}=" "${work}/keys")|" .env; done
    in_ mkdir -p public/.well-known && in_ sh -c 'echo host > public/.well-known/acme'
    in_ sha256sum .env > "${work}/env"
    # Many rounds: little of everything. The last one gets all of it.
    in_ cp database/seeders/PerformanceSeeder.php storage/seeder
    in_ sed -i -e 's/ENTRIES = 100_000/ENTRIES = 6_000/' -e 's/INVOICES = 2_000/INVOICES = 200/' -e 's/TASKS = 50_000/TASKS = 1_000/' -e 's/CHANGES = 60_000/CHANGES = 2_000/' -e 's/TASKS_OF_ONE = 10_000/TASKS_OF_ONE = 500/' database/seeders/PerformanceSeeder.php
    fill

    say "${database}: a step fails"
    for step in prepare backup snapshot exchange migrate check; do
        saved="$(in_ sh -c 'ls storage/backups | wc -l')"
        case ${step} in
            prepare) ask database; in_ sh -c 'echo x >> storage/releases/projektrack-0.31.1.zip'; php_ schedule:run || true ;;
            backup) ask database; in_ sed -i 's/^BACKUP_PUBLIC_KEY=/&x/' .env; php_ schedule:run || true; in_ sed -i 's/^BACKUP_PUBLIC_KEY=x/BACKUP_PUBLIC_KEY=/' .env ;;
            snapshot | exchange)
                ask database; hold "before-${step}"; php_ schedule:run &
                until_ "test -f storage/held-before-${step}"
                if [[ ${step} == snapshot ]]; then in_ sh -c 'rm -rf storage/snapshots && touch storage/snapshots'; else in_ rm storage/update/new/artisan; fi
                go_on; wait || true
                [[ ${step} == exchange ]] || in_ sh -c 'rm -f storage/snapshots && mkdir storage/snapshots' ;;
            migrate) ask database; php_ schedule:run ;;
            check) ask web; php_ schedule:run ;;
        esac
        check "${step} fails: said so" test "$(state phase) $(state failed) $(state told)" = "failed ${step} 1"
        case ${step} in
            prepare | backup) check "${step} fails: nobody was kept from working" test -z "$(state closed)" ;;
            *) check "${step} fails: a backup was made" test "$(in_ sh -c 'ls storage/backups | wc -l')" -gt "${saved}" ;;
        esac
        as_before "${step} fails"
        if [[ ${step} == migrate || ${step} == check ]]; then
            check "${step} fails: numbers, documents, approved time and audit chain are named and the same" kept_twice
            kept | sort -u
        fi
        php_ schedule:run >/dev/null
    done
    check 'the operator is told each time, without a message of an error' in_ sh -c 'cat storage/logs/laravel*.log > /tmp/mails && test "$(grep -c "^To: .*admin@example.test" /tmp/mails)" -ge 6 && ! grep -h -A60 "^Subject:" /tmp/mails | grep -q "broken on purpose"'

    say "${database}: stopped in the middle"
    # <place> <run: the scheduler alone, what it started goes on; all: every process> <release> <what is there then>
    working='ls -d storage/framework/backup-*/ >/dev/null 2>&1'
    at() { printf "grep -q '\"%s\": \"%s\"' storage/update/state.json" "$1" "$2"; }
    while read -r place how release there <&3; do
        name="stopped in ${place} (${how})"
        in_ sh -c 'rm -f storage/hold-* storage/held-* storage/in-migrate storage/slow-migrate'
        ask "${release}"
        [[ ${there} != hold ]] || { hold "${place}"; there="test -f storage/held-${place}"; }
        [[ ${place} != migrate ]] || in_ touch storage/slow-migrate
        case ${there} in work:*) there="$(at "${there#*:}" "${place}") && ${working}" ;; step) there="$(at step "${place}")" ;; back) there="$(at phase back) && ${working}" ;; esac
        php_ schedule:run >/dev/null 2>&1 &
        until_ "${there}" || true
        if [[ ${how} == run ]]; then docker exec upd-web pkill -9 -f 'artisan schedule:run' || true; else docker exec upd-web pkill -9 php || true; fi
        wait || true
        phase="$(state phase)"
        check "${name}: it was" test "${phase}" = "$(case ${place} in undo-* | put-back) echo back ;; finish) echo committed ;; *) echo running ;; esac)"
        in_ sh -c 'rm -f storage/hold-* storage/held-* storage/slow-migrate'
        # What still works holds the lock: the scheduler waits for it, and only then goes back.
        for _ in $(seq 1 60); do php_ schedule:run >/dev/null 2>&1 || true; [[ "$(state told)" == 1 || "$(state phase)" == done || "$(state phase)" == stuck ]] && break; sleep 2; done
        if [[ ${place} == finish ]]; then
            check "${name}: the new version was well, so it goes on" test "$(state phase) $(version) $(page)" = 'done 0.31.1 200'
            php_ projektrack:update:back --to=0.30.1 >/dev/null
        else
            check "${name}: the next run goes back" test "$(state phase)" = failed
        fi
        as_before "${name}"
    done 3<<PLACES
prepare all database test -d storage/update/new/vendor
backup run database work:step
backup all database work:step
before-close all database hold
after-close all database hold
snapshot run database work:step
snapshot all database work:step
half-vendor all database hold
half-public_index.php all database hold
after-exchange all database hold
migrate run database test -f storage/in-migrate
migrate all database test -f storage/in-migrate
after-migrate all database hold
check all web step
undo-public_index.php all database hold
put-back all database back
finish all good hold
PLACES

    say "${database}: going back fails as well"
    ask database
    hold after-migrate
    php_ schedule:run &
    until_ 'test -f storage/held-after-migrate'
    in_ sh -c 'mkdir -p storage/aside && mv storage/snapshots/*.key storage/aside/'
    go_on; wait || true
    for _ in 1 2 3; do php_ schedule:run >/dev/null 2>&1 || true; done
    check 'stuck: it says what to do' bash -c '[[ "$1" == stuck && "$2" == *"php storage/update/run.php back"* ]]' _ "$(state phase)" "$(state help)"
    check 'stuck: the pages stay closed' test "$(page)" = 503
    check 'stuck: the snapshot stays' in_ sh -c 'ls storage/snapshots/*.ptkbak'
    check 'stuck: no job runs in half changed data' bash -c 'test -z "$(docker exec -u www-data -w /srv/site upd-web php artisan schedule:run)"'
    in_ sh -c 'mv storage/aside/*.key storage/snapshots/ && rmdir storage/aside'
    in_ php storage/update/run.php back || true
    as_before 'stuck, then back by hand'

    say "${database}: 100,000 entries of time"
    in_ mv storage/seeder database/seeders/PerformanceSeeder.php
    php_ migrate:fresh --force >/dev/null
    fill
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
        if in_ test -f storage/update/state.json; then modes="$(in_ sh -c 'stat -c %a storage/update storage/snapshots storage/update/state.json; for f in storage/snapshots/*; do [ -f "$f" ] && stat -c %a "$f"; done; true' 2>/dev/null | sort -u | tr '\n' ' ')"; fi
        sleep 1
    done
    wait || true
    took=$((SECONDS - start))
    closed="$(in_ php -r '$s = json_decode(file_get_contents("storage/update/state.json"), true); echo $s["opened"] - $s["closed"];')"
    echo "took ${took} s, closed for ${closed} s, rights ${modes:-}"
    check 'the new version runs' test "$(version)" = 0.31.1
    check 'its pages answer' test "$(page)" = 200
    # Only what its migration has added is different: a column and an empty table.
    in_ php -d memory_limit=2G tests/backup/checksum.php audit_log audit_chain_heads app_notifications notifications check_results synthetic_things instance_state.latest_time users.remember_token shared_links.expires_at time_entries.synthetic > "${work}/rows.now"
    check 'every row that was there is unchanged' diff "${work}/rows" "${work}/rows.now"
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
    in_ php /tmp/update-ask.php work
    rows > "${work}/rows.now"
    check 'somebody has worked' bash -c '! cmp -s "$1" "$2"' _ "${work}/rows" "${work}/rows.now"
    php_ projektrack:update:back --to=0.30.1 | tee "${work}/back"
    check 'it says what is the same' grep -qE '[0-9]+ / [0-9a-f]{16}' "${work}/back"
    check 'by hand: numbers, documents, approved time and audit chain are the same' kept_twice
    as_before 'by hand'
    check 'nothing to go back to any more' bash -c '! docker exec -u www-data -w /srv/site upd-web php artisan projektrack:update:back --to=0.30.1 >/dev/null'

    say "${database}: after a day"
    ask good
    php_ schedule:run
    check 'updated once more' test "$(state phase) $(version)" = 'done 0.31.1'
    in_ sh -c 'touch -d "27 hours ago" storage/snapshots/*'
    php_ projektrack:doctor > "${work}/doctor" || true
    check 'the system check warns of the old snapshot' grep -qi snapshot "${work}/doctor"
    in_ php -r '$f = "storage/update/state.json"; $s = json_decode(file_get_contents($f), true); $s["opened"] -= 25 * 3600; file_put_contents($f, json_encode($s));'
    check 'no way back any more' bash -c '! docker exec -u www-data -w /srv/site upd-web php artisan projektrack:update:back --to=0.30.1 >/dev/null'
    php_ projektrack:update:confirm --old
    check 'snapshot, key and the version before are gone' in_ sh -c 'test -z "$(ls storage/snapshots)" && ! test -e storage/update/old'
    check 'and the new version runs on' test "$(version) $(page)" = '0.31.1 200'
done

say "Result: ${failures} failed"
[[ ${failures} -eq 0 ]]
