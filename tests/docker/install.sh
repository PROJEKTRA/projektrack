#!/usr/bin/env bash
# Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
# SPDX-License-Identifier: AGPL-3.0-only
#
# "projektrack install" takes an image of the maker only with a signed release
# (S-1949): a throwaway key, a copy of the files of a release, and a "docker"
# that writes down how it was called. Needs openssl 3, no Docker.
set -Eeuo pipefail

cd "$(dirname "$0")/../.."

work="$(mktemp -d)"
trap 'rm -rf "${work}"' EXIT
failures=0
check() { local name="$1"; shift; if "$@"; then printf 'ok    %s\n' "${name}"; else printf 'FAIL  %s\n' "${name}"; failures=$((failures + 1)); fi; }

mkdir -p "${work}/bin" "${work}/app/resources/release"
cp -r deploy "${work}/app/"
rm -f "${work}/app/deploy/docker/.env" "${work}/app/deploy/docker/backup-identity.txt"
cat > "${work}/bin/docker" <<'SH'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "${CALLS}"
[[ "$*" == *age-keygen* ]] && echo '# public key: age1synthetic0key'
exit 0
SH
chmod +x "${work}/bin/docker"
export PATH="${work}/bin:${PATH}" CALLS="${work}/calls"

openssl genpkey -algorithm ed25519 -out "${work}/key.pem" 2>/dev/null
openssl genpkey -algorithm ed25519 -out "${work}/other.pem" 2>/dev/null
openssl pkey -in "${work}/key.pem" -pubout -outform DER | tail -c 32 | base64 > "${work}/app/resources/release/public-keys.txt"

IMAGE="ghcr.io/projektra/projektrack@sha256:$(printf 'a%.0s' {1..64})"
# release <folder> <image> <key>: the three files an operator downloads, of a release that has more.
release() {
    mkdir "${work}/$1"
    printf '%s\n' "$2" > "${work}/$1/projektrack-1.2.3.image.txt"
    echo zip > "${work}/$1/projektrack-1.2.3.zip"
    deploy/release/sign.sh "${work}/$1" "$3" >/dev/null
    rm "${work}/$1/projektrack-1.2.3.zip"
}
release good "${IMAGE}" "${work}/key.pem"
release forged "${IMAGE}" "${work}/other.pem"
release elsewhere "registry.example.test/projektrack@sha256:$(printf 'a%.0s' {1..64})" "${work}/key.pem"
release changed "${IMAGE}" "${work}/key.pem"
printf '%s\n' "${IMAGE/@sha256:a/@sha256:b}" > "${work}/changed/projektrack-1.2.3.image.txt"
release unnamed "${IMAGE}" "${work}/key.pem"
mv "${work}/unnamed/projektrack-1.2.3.image.txt" "${work}/unnamed/projektrack-9.9.9.image.txt"

install() { : > "${CALLS}"; (cd "${work}/app/deploy/docker" && ./projektrack install --domain app.example.test --email ops@example.test "$@") > "${work}/out" 2>&1; }
refused() { ! install "${@:2}" && grep -q -- "$1" "${work}/out" && [[ ! -s "${CALLS}" && ! -e "${work}/app/deploy/docker/.env" ]]; }

check 'a release somebody else signed: nothing is started' refused 'not from the maker' --release "${work}/forged"
check 'an image that was changed: nothing is started' refused 'not from the maker' --release "${work}/changed"
check 'a file the release does not name: nothing is started' refused 'not from the maker' --release "${work}/unnamed"
check 'an image of another repository: nothing is started' refused 'names no image of' --release "${work}/elsewhere"
check 'an image of the maker by its name alone: nothing is started' refused 'was not checked' --image "${IMAGE}"
check 'by its tag: nothing is started' refused 'was not checked' --image ghcr.io/projektra/projektrack:1.2.3
check 'a folder that is none: nothing is started' refused 'Give --release' --release "${work}/none"
check 'a signed release is taken' install --release "${work}/good"
check 'with the image it names' grep -qx "PROJEKTRACK_IMAGE=${IMAGE}" "${work}/app/deploy/docker/.env"
check '.env says whether the server has IPv6' grep -Eqx 'PROJEKTRACK_IPV6=(true|false)' "${work}/app/deploy/docker/.env"
rm -rf "${work}/app/deploy/docker/.env" "${work}/app/deploy/docker/backup-identity.txt"
check 'an own build is taken, and it says that nothing was checked' install --image projektrack:local
check 'it says so' grep -q 'no signature was checked' "${work}/out"

echo "Result: ${failures} failed"
[[ ${failures} -eq 0 ]]
