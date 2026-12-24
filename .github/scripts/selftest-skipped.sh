#!/usr/bin/env bash
# Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
# SPDX-License-Identifier: AGPL-3.0-only
#
# Checks the rule on skipped releases. From the project root: bash .github/scripts/selftest-skipped.sh
set -uo pipefail
script="$PWD/.github/scripts/check-skipped.sh"
fail=0
t() { # expected(ok|refused) name version live skipped passed-functions upgrade-from [reports]
  local dir; dir=$(mktemp -d)
  mkdir -p "$dir/docs/qa" "$dir/.github/workflows"
  for r in ${8:-0.9 0.9.3 0.15 0.16 0.17 0.18 0.19}; do
    echo "# QA report $r" > "$dir/docs/qa/$r.md"; mkdir -p "$dir/resources/release-notes/$r"; echo x > "$dir/resources/release-notes/$r/en.md"
  done
  {
    [[ -n $4 ]] && echo "Live version: $4"
    [[ -n $5 ]] && echo "Skipped releases: $5"
    for f in $6; do echo "| Functions of ${f%%=*} | walked through | ${f##*=} | workstation |"; done
  } >> "$dir/docs/qa/$3.md"
  echo "          UPGRADE_FROM: $7" > "$dir/.github/workflows/ci.yml"
  local got=refused; (cd "$dir" && bash "$script" "$3") >/dev/null 2>&1 && got=ok
  rm -rf "${dir:?}"
  if [[ $got == "$1" ]]; then echo "ok   $2"; else echo "FAIL $2: expected $1, got $got"; fail=1; fi
}
t ok      "one release skipped and tested"            0.18 0.16.0 "0.17"       "0.17=passed"             v0.16.0
t ok      "two releases skipped and tested"           0.19 0.16.0 "0.17, 0.18" "0.17=passed 0.18=passed" v0.16.0
t ok      "nothing skipped"                           0.18 0.17.0 "none"       ""                        v0.17.0
t ok      "a fix release is live"                     0.18 0.17.2 "none"       ""                        v0.17.2
t refused "a skipped release is not named"            0.18 0.16.0 "none"       ""                        v0.16.0
t refused "one of two is not named"                   0.19 0.16.0 "0.18"       "0.18=passed"             v0.16.0
t refused "its functions were not tested"             0.18 0.16.0 "0.17"       ""                        v0.16.0
t refused "its functions failed"                      0.18 0.16.0 "0.17"       "0.17=failed"             v0.16.0
t refused "a live release is called skipped"          0.18 0.17.0 "0.17"       "0.17=passed"             v0.17.0
t refused "the update starts from another version"    0.18 0.16.0 "0.17"       "0.17=passed"             v0.15.0
t refused "the live version is missing"               0.18 ""     "0.17"       "0.17=passed"             v0.16.0
t refused "the line on skipped releases is missing"   0.18 0.17.0 ""           ""                        v0.17.0
t refused "the live version is newer"                 0.18 0.19.0 "none"       ""                        v0.19.0
exit $fail
