#!/usr/bin/env bash
# Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
# SPDX-License-Identifier: AGPL-3.0-only
#
# Makes the source of the Community edition from a tag (S-1778), as one commit
# without the history before it: the history holds commercial code. Writes into
# an empty folder, or into the checkout of an earlier one. Publishes nothing.
#
#   deploy/release/community-source.sh <tag> <folder>
set -Eeuo pipefail

ref="${1:-}"
out="${2:-}"
[[ -n "${ref}" && -n "${out}" ]] || { echo 'Usage: community-source.sh <tag, e.g. v1.0.0> <folder>' >&2; exit 2; }

root="$(git rev-parse --show-toplevel)"
commit="$(git -C "${root}" rev-parse --verify --end-of-options "${ref}^{commit}")"
mkdir -p "${out}"
out="$(cd "${out}" && pwd)"
if [[ -n "$(ls -A "${out}")" ]] && { [[ ! -d "${out}/.git" ]] || [[ -n "$(git -C "${out}" status --porcelain)" ]]; }; then
    echo "${out} is neither empty nor a clean checkout of the Community source." >&2
    exit 1
fi
# Not `grep -q`: it stops reading early, and with pipefail the history of a large repository then counted as clean.
# Everything in it is replaced, and what is there gets published with it: nothing but earlier sources may be in its history.
if [[ -d "${out}/.git" ]] && { [[ -n "$(git -C "${out}" status --porcelain --ignored)" ]] || [[ -n "$(git -C "${out}" log --all --format=%s | grep -v '^Projektrack [0-9]')" ]]; }; then
    echo "${out} holds something else than the Community source: another history or ignored files." >&2
    exit 1
fi
work="$(mktemp -d)"
trap 'rm -rf "${work}"' EXIT

# Named one by one: a new file of the company stays out until somebody adds it here.
keep=(
    .dockerignore .editorconfig .env.example .gitattributes .gitignore .gitleaks.toml .htaccess .npmrc .pre-commit-config.yaml .prettierrc.json .semgrep .trivyignore
    CHANGELOG.md LICENSE SECURITY.md THIRD_PARTY_NOTICES.md
    app artisan bootstrap components.json composer.json composer.lock config database deploy docs/admin docs/api docs/cards docs/tutorials docs/user eslint.config.js lang modules
    package-lock.json package.json phpstan.neon phpunit.xml pint.json playwright.config.ts playwright.dast.config.ts playwright.docs.config.ts playwright.performance.config.ts
    public resources routes scripts storage tests tsconfig.json vite.config.ts vitest.config.ts
)
# Not `git archive`: it leaves out what .gitattributes keeps from the release ZIP.
GIT_INDEX_FILE="${work}/index" git -C "${root}" read-tree "${commit}"
(cd "${root}" && GIT_INDEX_FILE="${work}/index" git ls-files -z -- "${keep[@]}" | GIT_INDEX_FILE="${work}/index" git checkout-index -z --stdin --prefix="${work}/source/")
cd "${work}/source"

# How PROJEKTRA releases, and the tests of it.
rm -rf deploy/community deploy/release/approve.sh deploy/release/community-source.sh deploy/release/sign.sh docs/admin/deploy.md docs/admin/*/deploy.md \
    tests/release tests/Unit/ReleaseWorkflowTest.php tests/Unit/WorkflowSecurityTest.php
# A path that is not there stops the static analysis.
sed -i '/^ *- ee\//d' phpstan.neon
# How PROJEKTRA sells, signs and cuts releases stands at the end of these two.
sed -i '/^## Issue a license (licensor)/,$d' docs/admin/licensing.md
sed -i '/^## Release key (maintainers)/,$d' docs/admin/releases.md
for file in README.md CONTRIBUTING.md; do git -C "${root}" show "${commit}:deploy/community/${file}" > "${file}"; done

# Nothing slips out: the last look before anything is written.
refuse() {
    echo "No source made: $1" >&2
    printf '%s\n' "$2" >&2
    exit 1
}
commercial="$(git -C "${root}" ls-tree --name-only "${commit}:ee/modules" | paste -sd'|')"
[[ -n "${commercial}" ]] || refuse 'the commercial modules were not found, so nothing could be compared.' "${commit}"
# The description of the API without that of the commercial modules, as this source describes itself.
keys="$(git -C "${root}" ls-tree -r --name-only "${commit}" ee/modules | grep 'module\.json$' | while read -r file; do git -C "${root}" show "${commit}:${file}" | sed -n 's/^ *"key": *"\([a-z_]*\)".*/\1/p' | head -1; done | paste -sd'|')"
[[ -n "${keys}" ]] || refuse 'the keys of the commercial modules were not found.' "${commit}"
node -e '
const fs = require("node:fs");
const [file, keys] = process.argv.slice(1);
const commercial = new RegExp(`(^|\\.)(${keys})[.:]`);
const modules = keys.split("|");
const api = JSON.parse(fs.readFileSync(file, "utf8"));
for (const [path, operations] of Object.entries(api.paths)) {
    if (Object.values(operations).some((o) => [o.operationId, o["x-scope"], o["x-permission"]].some((name) => commercial.test(name ?? "")) || (o.tags ?? []).some((tag) => modules.includes(tag)))) delete api.paths[path];
}
fs.writeFileSync(file, JSON.stringify(api, null, 4) + "\n");
' docs/api/openapi.json "${keys}"
# grep: 0 found, 1 not found; anything else is a fault, not a clean source.
look() { grep "$@" . || [[ $? == 1 ]]; }
found="$(look -rnE "\"(x-scope|x-permission)\": \"(${keys})[.:]" --include=openapi.json)"
[[ -z "${found}" ]] || refuse 'the API of a commercial edition is described.' "${found}"
found="$(look -rlE '"edition": *"(business|enterprise)"' --include=module.json)"
[[ -z "${found}" ]] || refuse 'a module of a commercial edition is here.' "${found}"
git -C "${root}" ls-tree -r "${commit}" ee | awk '{print $3}' | sort -u > "${work}/commercial"
found="$(find . -type f -size +0 -print0 | xargs -0 git hash-object | sort -u | comm -12 - "${work}/commercial")"
[[ -z "${found}" ]] || refuse 'a file is the copy of a commercial one.' "${found}"
found="$(look -rnE "Modules\\\\+(${commercial})([^A-Za-z0-9_]|$)")"
[[ -z "${found}" ]] || refuse 'a class of a commercial edition is named.' "${found}"
found="$(look -rl 'Proprietary\. Not part of the Community Edition')"
[[ -z "${found}" ]] || refuse 'a file has the commercial license.' "${found}"
found="$(find . -ipath './ee/*' -o -iname 'CLAUDE*' -o -name '.env*' ! -name .env.example -o -name '*.pem' -o -name '*.key')"
[[ -z "${found}" ]] || refuse 'a file does not belong here.' "${found}"
found="$(look -rniE '[a-z0-9-]+\.projektra\.(ba|net)')"
[[ -z "${found}" ]] || refuse 'a server of the company is named.' "${found}"

find "${out}" -mindepth 1 -maxdepth 1 ! -name .git -exec rm -rf {} +
cp -a . "${out}/"
cd "${out}"
[[ -d .git ]] || git init -q -b main
# With -f: what is in Git there stays in it here, also where .gitignore names its folder.
git add -Af
# As the person who makes the release, also in a repository that is new.
name="$(git -C "${root}" config user.name || true)"
email="$(git -C "${root}" config user.email || true)"
git ${name:+-c "user.name=${name}"} ${email:+-c "user.email=${email}"} commit -q --allow-empty -m "Projektrack ${ref#v}"
echo "${out}: Projektrack ${ref#v}, $(git ls-files | wc -l | tr -d ' ') files. Nothing was published."
