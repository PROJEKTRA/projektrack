#!/usr/bin/env bash
# Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
# SPDX-License-Identifier: AGPL-3.0-only
#
# The snapshot before an update and the way back on MySQL and MariaDB (S-1878),
# where a change of a table cannot be taken back by the database: 100,000 entries of time, a
# snapshot, a database ruined as a bad update may leave it, then every table
# compared with before, how it is made and every row. Runs from the repository
# root with the database of the environment (DB_*), which it empties: DB_DATABASE
# has to contain "test" or "update", or CI has to be true. Exit code 2 otherwise.
set -Eeuo pipefail

if [[ "${CI:-}" != "true" && "${DB_DATABASE:-}" != *test* && "${DB_DATABASE:-}" != *update* ]]; then
    echo "Refusing to empty DB_DATABASE='${DB_DATABASE:-}'." >&2
    exit 2
fi
work="$(mktemp -d)"
trap 'rm -rf "${work}"' EXIT

php artisan migrate:fresh --force --no-interaction --quiet
# 100,000 entries of time, approved ones, issued invoices with their numbers.
php artisan db:seed --class=PerformanceSeeder --force > /dev/null

php tests/update/snapshot.php structure > "${work}/tables.before"
php tests/backup/checksum.php > "${work}/rows.before"
php tests/update/snapshot.php make
php tests/update/snapshot.php ruin
if php tests/backup/checksum.php > "${work}/rows.ruined" 2>/dev/null && cmp -s "${work}/rows.before" "${work}/rows.ruined"; then
    echo 'Nothing was ruined, so this proves nothing.' >&2
    exit 1
fi
php tests/update/snapshot.php put-back
php tests/update/snapshot.php structure > "${work}/tables.after"
php tests/backup/checksum.php > "${work}/rows.after"
diff -u "${work}/tables.before" "${work}/tables.after"
diff -u "${work}/rows.before" "${work}/rows.after"
grep -q 'invoices [1-9]' "${work}/rows.after"
echo "Snapshot and way back on ${DB_CONNECTION}: $(wc -l < "${work}/rows.after") tables equal."
