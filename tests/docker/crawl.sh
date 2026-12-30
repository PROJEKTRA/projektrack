#!/usr/bin/env bash
# Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
# SPDX-License-Identifier: AGPL-3.0-only
#
# CI test of the finished stack from outside (S-1951): starts it as an operator
# would and runs the crawl of tests/e2e/crawl.spec.ts against it, signed out and
# signed in. Needs Docker with Compose v2, Node with the packages and the browser
# of the repository, and sudo for one line in /etc/hosts; runs from the
# repository root.
set -Eeuo pipefail

cd "$(dirname "$0")/../.."
root="$PWD"

# A name that says nothing: the crawl looks for the name of the product in every answer.
DOMAIN=crawl.localhost
IMAGE=projektrack:ci

cleanup() {
    status=$?
    cd "${root}/deploy/docker"
    if [[ ${status} -ne 0 ]]; then
        docker compose ps -a || true
        docker compose logs --no-color --tail=200 || true
    fi
    docker compose down -v --remove-orphans >/dev/null 2>&1 || true
    docker run --rm --user 0:0 --network none --entrypoint sh -v "$PWD/backups:/backups" "${IMAGE}" -c 'rm -rf /backups/* /backups/.[!.]*' 2>/dev/null || true
    rm -rf .env backup-identity.txt backups
}
trap cleanup EXIT

docker build -f deploy/docker/Dockerfile -t "${IMAGE}" .
cd deploy/docker
./setup.sh --domain "${DOMAIN}" --email ops@example.test --image "${IMAGE}" >/dev/null
# A mail server that does not exist: a company is made only with one. The certificate is from the own authority of the proxy.
sed -i 's/^MAIL_HOST=.*/MAIL_HOST=mail.example.test/' .env
echo 'CADDY_GLOBAL_OPTIONS=local_certs' >> .env
docker compose up -d || { echo 'Once more: port 443 of a rented machine is taken for a moment now and then.'; sleep 30; docker compose up -d; }

# The browser knows names below .localhost, the requests of the test ask the system.
grep -q " ${DOMAIN}\$" /etc/hosts || echo "127.0.0.1 ${DOMAIN}" | sudo -n tee -a /etc/hosts >/dev/null
for _ in $(seq 1 90); do
    [[ "$(docker compose ps -a --format '{{.Health}}' app 2>/dev/null)" == healthy ]] && break
    sleep 2
done

docker compose exec -T app php artisan projektrack:tenant:create --slug=ci --name='Demo d.o.o.' \
    --domain="${DOMAIN}" --admin-email=e2e-crawl@example.test --admin-name='Amra'
# The person of the crawl (tests/e2e/support.ts) with the synthetic password and second factor of the tests, in a
# company with every module that has pages.
docker compose exec -T -e HOME=/tmp -e XDG_CONFIG_HOME=/tmp/config app php artisan tinker --execute="app(App\Tenancy\TenantContext::class)->run(tap(App\Models\Tenant::query()->sole())->forceFill(['setup_offered_at' => now()]), function () {
    app(App\Tenancy\TenantContext::class)->current()->save();
    foreach (['service_reports', 'invoices', 'absences', 'quotes', 'expenses', 'work', 'bank'] as \$module) {
        app(App\Modules\TenantModules::class)->enable(\$module);
    }
    App\Models\User::query()->where('email', 'e2e-crawl@example.test')->sole()->forceFill(['password' => 'e2e-password-not-secret', 'email_verified_at' => now(), 'locale' => 'bs', 'two_factor_secret' => encrypt('KRSXG5DDOJQXOZBA'), 'two_factor_recovery_codes' => json_encode([]), 'two_factor_confirmed_at' => now(), 'tour_seen_at' => now(), 'asks_profile' => false])->save();
});"
for _ in $(seq 1 30); do
    [[ "$(curl -sk -o /dev/null -w '%{http_code}' "https://${DOMAIN}/login")" == 200 ]] && break
    sleep 2
done

cd "${root}"
CRAWL_URL="https://${DOMAIN}" npx playwright test tests/e2e/crawl.spec.ts
