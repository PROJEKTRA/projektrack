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
# The way to the internet over IPv6, as the server of the test has it.
cat > "${work}/bin/ip" <<'SH'
#!/usr/bin/env bash
[[ "$*" != '-6 route show default' || "${IPV6:-0}" == 0 ]] || echo 'default via fe80::1 dev eth0'
SH
chmod +x "${work}/bin/docker" "${work}/bin/ip"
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
check 'by its name with the port: nothing is started' refused 'was not checked' --image ghcr.io:443/projektra/projektrack:1.2.3
check 'by its name in capitals: nothing is started' refused 'was not checked' --image GHCR.IO/projektra/projektrack:1.2.3
# An OpenSSL that does not know -rawin, as every one before 3.0.
mkdir "${work}/old"
printf '#!/usr/bin/env bash\n[[ "$*" != *-help* ]] || echo "Usage: pkeyutl [options]"\nexit 1\n' > "${work}/old/openssl"
chmod +x "${work}/old/openssl"
check 'an OpenSSL that cannot check the signature: it says that, and nothing is started' env PATH="${work}/old:${PATH}" bash -c "$(declare -f install refused); work='${work}'; refused 'OpenSSL 3' --release '${work}/good'"
check 'a folder that is none: nothing is started' refused 'Give --release' --release "${work}/none"
check 'a signed release is taken' install --release "${work}/good"
check 'and its version is named' grep -q 'release 1\.2\.3' "${work}/out"
check 'with the image it names' grep -qx "PROJEKTRACK_IMAGE=${IMAGE}" "${work}/app/deploy/docker/.env"
fresh() { rm -rf "${work}/app/deploy/docker/.env" "${work}/app/deploy/docker/backup-identity.txt"; }
# Once, whatever the choice: a second line would replace the first.
files() { [[ "$(grep '^COMPOSE_FILE=' "${work}/app/deploy/docker/.env")" == "COMPOSE_FILE=$1" ]]; }
check 'without IPv6 on the server only compose.yaml is read' files compose.yaml
fresh
IPV6=1 install --release "${work}/good"
check 'with IPv6 on the server the network of the stack has it too' files compose.yaml:compose.ipv6.yaml
fresh
IPV6=1 install --release "${work}/good" --edge
check 'behind the edge proxy the choice is with that one' files compose.yaml:compose.edge.yaml
check 'the usual network of the edge proxy needs no line' bash -c '! grep -q "^EDGE_SUBNET=" "$1"' _ "${work}/app/deploy/docker/.env"
fresh
install --image projektrack:local --edge --edge-ip 10.99.7.10
check 'another one is written down for the system check' grep -qx 'EDGE_SUBNET=10.99.7.0/24' "${work}/app/deploy/docker/.env"
fresh
check 'an own build is taken, and it says that nothing was checked' install --image projektrack:local
check 'it says so' grep -q 'no signature was checked' "${work}/out"

echo "Result: ${failures} failed"
[[ ${failures} -eq 0 ]]
