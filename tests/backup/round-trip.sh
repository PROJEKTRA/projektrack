#!/usr/bin/env bash
# Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
# SPDX-License-Identifier: AGPL-3.0-only
#
# CI round trip of the plain hosting backup on MySQL and MariaDB (BL-036):
# demo data, a signed backup, an empty database of the same version, the
# restore with the verify key, then every table compared with before. Runs
# from the repository root with the database of the environment (DB_*).
set -Eeuo pipefail

work="$(mktemp -d)"
trap 'rm -rf "${work}"' EXIT

# Changed on purpose by a restore, and only these columns: sign-in tokens,
# expired access, queued mails that are never sent, and the audit entries of
# the backup and the restore themselves.
CHANGED=(users.remember_token api_tokens.expires_at shared_links.expires_at
    invoice_deliveries.updated_at 'invoice_deliveries.status:queued=failed' audit_log audit_chain_heads)

php artisan migrate:fresh --force --no-interaction
php artisan projektrack:tenant:create --slug=roundtrip --name='Round Trip d.o.o.' \
    --domain=roundtrip.example.test --admin-email=admin@example.test --admin-name='Round Trip Admin'
php artisan projektrack:demo roundtrip

php artisan projektrack:backup:key > "${work}/keys"
BACKUP_PUBLIC_KEY="$(sed -n 's/^BACKUP_PUBLIC_KEY=//p' "${work}/keys")"
BACKUP_SIGNING_KEY="$(sed -n 's/^BACKUP_SIGNING_KEY=//p' "${work}/keys")"
export BACKUP_PUBLIC_KEY BACKUP_SIGNING_KEY
awk '/secret key away/ { getline; print; exit }' "${work}/keys" > "${work}/secret"
verify="$(awk '/verify key with it/ { getline; print; exit }' "${work}/keys")"
test -s "${work}/secret" && test -n "${verify}" && test -n "${BACKUP_SIGNING_KEY}"

php tests/backup/checksum.php "${CHANGED[@]}" > "${work}/before"
php artisan projektrack:backup
file="$(ls -1 storage/backups/backup-*.ptkbak | tail -n 1)"

# A backup without the signature of this installation is refused.
php artisan migrate:fresh --force --no-interaction
if php artisan projektrack:restore "${file}" --key-file="${work}/secret"; then
    echo 'A restore without the verify key was accepted.' >&2
    exit 1
fi

# The verify key of another installation is refused.
php artisan projektrack:backup:key > "${work}/foreign"
foreign="$(awk '/verify key with it/ { getline; print; exit }' "${work}/foreign")"
test -n "${foreign}" && test "${foreign}" != "${verify}"
if php artisan projektrack:restore "${file}" --key-file="${work}/secret" --verify-key="${foreign}" > "${work}/out" 2>&1; then
    echo 'A restore with a foreign verify key was accepted.' >&2
    exit 1
fi
grep -q 'signature does not fit' "${work}/out"

# One changed byte is refused.
php -r '$d = file_get_contents($argv[1]); $i = intdiv(strlen($d), 2); $d[$i] = chr(ord($d[$i]) ^ 1); file_put_contents($argv[2], $d);' \
    "${file}" "${work}/changed.ptkbak"
if php artisan projektrack:restore "${work}/changed.ptkbak" --key-file="${work}/secret" --verify-key="${verify}" > "${work}/out" 2>&1; then
    echo 'A restore of a changed backup was accepted.' >&2
    exit 1
fi
grep -q 'signature does not fit' "${work}/out"

php artisan projektrack:restore "${file}" --key-file="${work}/secret" --verify-key="${verify}"
php tests/backup/checksum.php "${CHANGED[@]}" > "${work}/after"

if ! diff -u "${work}/before" "${work}/after"; then
    echo 'The restored database differs from the backed up one.' >&2
    exit 1
fi
echo "Round trip on ${DB_CONNECTION}: $(wc -l < "${work}/after") tables equal."
