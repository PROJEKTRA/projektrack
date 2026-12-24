#!/usr/bin/env bash
# Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
# SPDX-License-Identifier: AGPL-3.0-only
#
# Checks the tier rules. From the project root: bash .github/scripts/selftest.sh
set -uo pipefail
script=${1:-.github/scripts/resolve-tier.sh}
risk=${2:-.github/test-risk-paths.txt}
fail=0
t() { # expected event ref labels level files
  local want=$1; shift
  local out; out=$(mktemp)
  EVENT=$1 REF=$2 LABELS=$3 LEVEL=$4 CHANGED_FILES=$5 RISK_FILE=$risk GITHUB_OUTPUT=$out bash "$script" >/dev/null 2>&1
  local got; got=$(grep '^tier=' "$out" | cut -d= -f2); rm -f "$out"
  if [[ $got == "$want" ]]; then echo "ok   $want  $1 $2 ${3:+[$3]} $(echo "$5" | tr '\n' ' ')"
  else echo "FAIL expected $want, got '${got}'  $1 $2 $3 $5"; fail=1; fi
}
t quick    pull_request refs/pull/1/merge "" "" "src/app.ts"
t quick    pull_request refs/pull/1/merge "" "" "docs/user/de/start.md"
t quick    pull_request refs/pull/1/merge "" "" "docs/api/openapi.json"
t quick    pull_request refs/pull/1/merge "" "" "docs/admin/server.md"
t quick    pull_request refs/pull/1/merge "" "" "resources/release-notes/0.16/en.md"
t docs     pull_request refs/pull/1/merge "" "" "CHANGELOG.md"
t docs     pull_request refs/pull/1/merge "" "" $'README.md\ndocs/a.md'
t quick    pull_request refs/pull/1/merge "" "" $'README.md\nsrc/x.ts'
t standard pull_request refs/pull/1/merge "" "" $'src/x.ts\nsrc/Auth/Login.php'
t standard pull_request refs/pull/1/merge "" "" "package-lock.json"
t standard pull_request refs/pull/1/merge "" "" ".github/workflows/ci.yml"
t standard pull_request refs/pull/1/merge "" "" "db/upgrade.php"
t full     pull_request refs/pull/1/merge "test:full" "" "README.md"
t standard pull_request refs/pull/1/merge "bug,test:standard" "" "src/x.ts"
t standard push refs/heads/main "" "" ""
t standard push refs/tags/v1.4.0 "" "" ""
t standard push refs/tags/v1.4.2 "" "" ""
t full     push refs/tags/v2.0.0 "" "" ""
t full     push refs/tags/v3.0.0-rc.1 "" "" ""
t full     push refs/tags/release-x "" "" ""
t full     schedule refs/heads/main "" "" ""
t full     workflow_dispatch refs/heads/main "" "" ""
t quick    workflow_dispatch refs/heads/main "" quick ""
t standard merge_group refs/heads/gh-readonly-queue "" "" ""
exit $fail
