#!/usr/bin/env bash
# Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
# SPDX-License-Identifier: AGPL-3.0-only
#
# Makes and signs the list of versions and security notices (S-1876) that
# installations ask for once a day where the operator wants it, or that is put
# into storage/releases by hand. Signed with the key of the releases, on the
# machine of the maintainer: see docs/admin/releases.md. Needs PHP and OpenSSL 3.
#
#   deploy/release/version-list.sh <private key, PEM> <output folder> [source]
#
# The source (default: versions-source.json beside this file) holds the
# versions with their day and the notices; the notes come from
# resources/release-notes (NOTES names another folder).
set -Eeuo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
key="${1:-}"
out="${2:-}"
source="${3:-${here}/versions-source.json}"
[[ -f "${key}" && -n "${out}" ]] || { echo 'Usage: version-list.sh <private key, PEM> <output folder> [source]' >&2; exit 2; }

mkdir -p "${out}"
rm -f "${out}/versions.json" "${out}/versions.json.sig"
# A list that is not signed is not left behind.
trap 'rm -f "${out}/versions.json" "${out}/versions.json.sig"' ERR
php "${here}/version-list.php" "${source}" "${NOTES:-${here}/../../resources/release-notes}" "${out}/versions.json"
openssl pkeyutl -sign -inkey "${key}" -rawin -in "${out}/versions.json" -out "${out}/versions.json.sig"
[[ "$(wc -c < "${out}/versions.json.sig")" -eq 64 ]] || { echo 'The key is not an Ed25519 key.' >&2; false; }
echo "${out}/versions.json"
