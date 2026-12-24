#!/usr/bin/env bash
# Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
# SPDX-License-Identifier: AGPL-3.0-only
#
# A release may be skipped for the live server, also several in a row (S-1747). The next one carries their
# changes, so its QA report names them, says that their functions passed, and its update test starts from
# the version that is live. From the project root: bash .github/scripts/check-skipped.sh X.Y
set -euo pipefail
version=${1:?usage: check-skipped.sh X.Y}
report="docs/qa/$version.md"
refuse() { echo "::error::$report: $1"; exit 1; }
older() { [[ $1 != "$2" && $(printf '%s\n%s\n' "$1" "$2" | sort -V | head -n 1) == "$1" ]]; }
line() { sed -nE "s/^$1: *(.*[^[:space:]])[[:space:]]*$/\1/p" "$report" | head -n 1; }

[[ -f $report ]] || refuse "is missing."
live=$(line 'Live version')
[[ $live =~ ^([0-9]+\.[0-9]+)\.[0-9]+$ ]] || refuse "needs a line \"Live version: X.Y.Z\"."
from=${BASH_REMATCH[1]}
older "$from" "$version" || refuse "the live version $live is not older than $version."
skipped=$(line 'Skipped releases')
[[ -n $skipped ]] || refuse "needs a line \"Skipped releases: none\" or their numbers."
named=$(if [[ $skipped != none ]]; then tr ',' '\n' <<<"$skipped" | tr -d ' ' | sort -V; fi)
carried=$(for file in docs/qa/*.md; do
  release=$(basename "$file" .md)
  if [[ $release =~ ^[0-9]+\.[0-9]+$ ]] && older "$from" "$release" && older "$release" "$version"; then echo "$release"; fi
done | sort -V)
[[ $named == "$carried" ]] || refuse "finished since $live, but not live: ${carried//$'\n'/, }. It names: $skipped."
for release in $carried; do
  grep -qE "^\| Functions of ${release//./\\.} \|.*\| passed \|" "$report" || refuse "the functions of the skipped release $release have not passed."
  [[ -f resources/release-notes/$release/en.md ]] || refuse "the skipped release $release has no release notes."
done
grep -qE "UPGRADE_FROM: v${live//./\\.}[[:space:]]*$" .github/workflows/ci.yml || refuse "the update test of the CI does not start from the live version $live."
echo "$version follows $live, carries: ${carried:-nothing else}"
