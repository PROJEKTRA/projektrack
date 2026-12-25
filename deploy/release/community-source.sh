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
work="$(mktemp -d)"
trap 'rm -rf "${work}"' EXIT

# Named one by one: a new file of the company stays out until somebody adds it here.
keep=(
    .dockerignore .editorconfig .env.example .gitattributes .gitignore .gitleaks.toml .htaccess .npmrc .pre-commit-config.yaml .prettierrc.json .semgrep .trivyignore
    CHANGELOG.md LICENSE SECURITY.md THIRD_PARTY_NOTICES.md
    app artisan bootstrap components.json composer.json composer.lock config database deploy docs/admin docs/api docs/cards docs/user eslint.config.js lang modules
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
for file in README.md CONTRIBUTING.md; do git -C "${root}" show "${commit}:deploy/community/${file}" > "${file}"; done

# Nothing slips out: the last look before anything is written.
refuse() {
    echo "No source made: $1" >&2
    printf '%s\n' "$2" >&2
    exit 1
}
commercial="$(git -C "${root}" ls-tree --name-only "${commit}:ee/modules" | paste -sd'|')"
[[ -n "${commercial}" ]] || refuse 'the commercial modules were not found, so nothing could be compared.' "${commit}"
found="$(grep -rnIE "Modules\\\\+(${commercial})([^A-Za-z0-9_]|$)" . || true)"
[[ -z "${found}" ]] || refuse 'a class of a commercial edition is named.' "${found}"
found="$(grep -rlI 'Proprietary\. Not part of the Community Edition' . || true)"
[[ -z "${found}" ]] || refuse 'a file has the commercial license.' "${found}"
found="$(find . -ipath './ee/*' -o -iname 'CLAUDE*' -o -name '.env' -o -name '*.pem' -o -name '*.key')"
[[ -z "${found}" ]] || refuse 'a file does not belong here.' "${found}"
found="$(grep -rnIE '[a-z0-9-]+\.projektra\.(ba|net)' . || true)"
[[ -z "${found}" ]] || refuse 'a server of the company is named.' "${found}"

find "${out}" -mindepth 1 -maxdepth 1 ! -name .git -exec rm -rf {} +
cp -a . "${out}/"
cd "${out}"
[[ -d .git ]] || git init -q -b main
git add -A
# As the person who makes the release, also in a repository that is new.
name="$(git -C "${root}" config user.name || true)"
email="$(git -C "${root}" config user.email || true)"
git ${name:+-c "user.name=${name}"} ${email:+-c "user.email=${email}"} commit -q --allow-empty -m "Projektrack ${ref#v}"
echo "${out}: Projektrack ${ref#v}, $(git ls-files | wc -l | tr -d ' ') files. Nothing was published."
