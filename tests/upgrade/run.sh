#!/usr/bin/env bash
# Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
# SPDX-License-Identifier: AGPL-3.0-only
#
# Update from a release, on the database of the environment (DB_*, emptied
# first): the old release is installed and gets invoices, quotes, time, a running
# timer, a recurring booking and roles, this code migrates the same database and
# storage, then every earlier row is compared and the open documents are finished.
# Runs from the repository root; needs the tag (git fetch --tags).
#
# The default start is v0.15.0, the release that production runs or a later one is
# updated from; UPGRADE_FROM sets another release tag. By hand, for the oldest release
# that may still be installed (needs the tag and the database of the environment; it
# has no quotes and no recurring bookings, the scripts leave those out for it; not
# run yet, so read its output):
#   UPGRADE_FROM=v0.12.0 bash tests/upgrade/run.sh
#
# It empties the database (migrate:fresh), so it refuses to start unless DB_DATABASE
# contains "test" or "upgrade" (a database of its own, never a development or live
# one) or CI=true (the throwaway database of a CI job). Exit code 2 otherwise.
set -Eeuo pipefail

if [[ "${CI:-}" != "true" && "${DB_DATABASE:-}" != *test* && "${DB_DATABASE:-}" != *upgrade* ]]; then
    echo "Refusing to run migrate:fresh on DB_DATABASE='${DB_DATABASE:-}': use a database with \"test\" or \"upgrade\" in its name, or set CI=true on a throwaway database." >&2
    exit 2
fi

from="${UPGRADE_FROM:-v0.15.0}"
# The scripts read the start version to know what its code can write and what is to come.
export UPGRADE_FROM="${from}"
root="$(pwd)"
work="$(mktemp -d)"
trap 'rm -rf "${work}"' EXIT
# PHP on Windows needs a drive path.
if command -v cygpath >/dev/null; then root="$(cygpath -m "${root}")"; work="$(cygpath -m "${work}")"; fi

export APP_ENV=testing APP_URL=http://127.0.0.1 QUEUE_CONNECTION=database CACHE_STORE=array SESSION_DRIVER=array MAIL_MAILER=array
APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
export APP_KEY

mkdir "${work}/old"
git archive "${from}" | tar -x -C "${work}/old"
mkdir -p "${work}/old/storage/framework/"{views,cache,sessions} "${work}/old/storage/logs" "${work}/old/bootstrap/cache"

cd "${work}/old"
if git -C "${root}" diff --quiet "${from}" -- composer.lock; then
    cp -r "${root}/vendor" vendor
else
    composer install --no-interaction --no-progress --prefer-dist
fi
php artisan migrate:fresh --force
php artisan db:seed --class=E2eSeeder --force
php "${root}/tests/upgrade/seed.php"
php "${root}/tests/upgrade/rows.php" save "${work}/rows.json"

# The update: the new code over the same database and storage.
cd "${root}"
export LARAVEL_STORAGE_PATH="${work}/old/storage"
php artisan migrate --force
php tests/upgrade/rows.php compare "${work}/rows.json"
php artisan projektrack:audit:verify
php tests/upgrade/check.php
php artisan projektrack:audit:verify
