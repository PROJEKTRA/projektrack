#!/usr/bin/env bash
# Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
# SPDX-License-Identifier: AGPL-3.0-only
#
# S-1778: the source of the Community edition holds nothing of the commercial
# ones, and is refused when it would. With INSTALL=1 it is also installed,
# built and tested on its own. Runs on a clone: the checkout is not touched.
set -Eeuo pipefail

root="$(git rev-parse --show-toplevel)"
work="$(mktemp -d)"
trap 'rm -rf "${work}"' EXIT
export GIT_AUTHOR_NAME=test GIT_AUTHOR_EMAIL=test@example.test GIT_COMMITTER_NAME=test GIT_COMMITTER_EMAIL=test@example.test
git clone -q --no-hardlinks "${root}" "${work}/clone"
cd "${work}/clone"
fail() { echo "FAILED: $*" >&2; exit 1; }
make() { deploy/release/community-source.sh "$1" "${work}/source" > "${work}/log" 2>&1; }

echo '# Old' > docs/admin/old.md && git add docs/admin/old.md && git commit -qm old
git tag v9.9.8
make v9.9.8 || { cat "${work}/log" >&2; fail 'no source was made'; }
[[ "$(git -C "${work}/source" log --format=%s)" == 'Projektrack 9.9.8' ]] || fail 'not one commit with the version'
for path in ee docs/stories docs/qa docs/product docs/security .github CLAUDE.md DEPLOY.md deploy/community; do
    [[ ! -e "${work}/source/${path}" ]] || fail "${path} slipped out"
done
for path in README.md CONTRIBUTING.md LICENSE SECURITY.md CHANGELOG.md modules/Invoices/module.json deploy/docker/compose.yaml; do
    [[ -e "${work}/source/${path}" ]] || fail "${path} is missing"
done
! grep -qE '/api/v1/(dunning|products|signoffs|incoming-invoices|approvals|service-desk)' "${work}/source/docs/api/openapi.json" || fail 'the API of a commercial edition is described'
grep -q '/api/v1/quotes' "${work}/source/docs/api/openapi.json" || fail 'the API is missing'
! grep -qE 'ee/licensing|cannot enforce' "${work}"/source/docs/admin/*.md || fail 'internal procedures slipped out'
echo 'ok: complete, and nothing of the commercial editions'

# Each of these must stop it, and leave the source of before as it is.
stops() {
    git add -A && git commit -qm "$1" && git tag -f v9.9.9 > /dev/null
    ! make v9.9.9 || fail "$1: a source was made"
    grep -q 'No source made' "${work}/log" || { cat "${work}/log" >&2; fail "$1: stopped for another reason"; }
    [[ "$(git -C "${work}/source" log --format=%s)" == 'Projektrack 9.9.8' && -z "$(git -C "${work}/source" status --porcelain)" ]] || fail "$1: the source was changed"
    git reset -q --hard v9.9.8
    echo "ok: refused, $1"
}
printf '<?php\n\nuse Modules\\Signoff\\Domain\\SignoffRequest;\n' > app/Slip.php
stops 'a class of a commercial edition'
cp ee/modules/Signoff/Domain/SignoffRequest.php app/Slip.php && sed -i '/^namespace/d' app/Slip.php
stops 'a commercial license'
cp ee/modules/Signoff/lang/en/signoff.json lang/en/slip.json
stops 'a text of a commercial edition'
mkdir modules/Slip && sed 's/"signoff"/"slip"/' ee/modules/Signoff/module.json > modules/Slip/module.json
stops 'a module of a commercial edition'
printf 'https://%s.projektra.net\n' App > docs/admin/slip.md
stops 'a server of the company'

# The next release is the next commit, and files that went are gone.
git rm -q docs/admin/old.md && git commit -qm next && git tag -f v9.9.9 > /dev/null
make v9.9.9 || { cat "${work}/log" >&2; fail 'no second source'; }
[[ "$(git -C "${work}/source" rev-list --count HEAD)" == 2 && ! -e "${work}/source/docs/admin/old.md" ]] || fail 'the second release is wrong'
echo 'ok: one commit for each release'
# Not over somebody's own work.
echo x > "${work}/source/own.txt"
! make v9.9.9 || fail 'written over a folder with changes'
rm "${work}/source/own.txt"
echo 'ok: a folder with changes is left alone'
echo SECRET=x > "${work}/source/.env"
! make v9.9.9 || fail 'written over a folder with ignored files'
[[ -e "${work}/source/.env" ]] || fail 'an ignored file is gone'
rm "${work}/source/.env"
echo 'ok: ignored files are left alone'
# A checkout of the private repository would publish its history with the next push.
git clone -q --no-hardlinks "${work}/clone" "${work}/private"
! deploy/release/community-source.sh v9.9.9 "${work}/private" > "${work}/log" 2>&1 || fail 'written over a private checkout'
[[ -d "${work}/private/ee" && "$(git -C "${work}/private" rev-parse HEAD)" == "$(git rev-parse HEAD)" ]] || fail 'the private checkout was changed'
echo 'ok: a checkout with another history is left alone'

if [[ "${INSTALL:-}" == 1 ]]; then
    cd "${work}/source"
    composer install --prefer-dist --no-interaction --no-progress
    npm ci --no-audit --no-fund
    cp .env.example .env
    php artisan key:generate --no-interaction
    npm run build
    npm run lint
    npm run format:check
    npm run typecheck
    npm test
    php vendor/bin/pint --test
    php vendor/bin/phpstan analyse --memory-limit=1G --no-progress
    php vendor/bin/pest --parallel
    git diff --exit-code
    echo 'ok: it installs, builds and passes its own tests'
fi
