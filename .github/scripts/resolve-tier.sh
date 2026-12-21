#!/usr/bin/env bash
# Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
# SPDX-License-Identifier: AGPL-3.0-only
#
# Chooses how thoroughly CI tests: docs | quick | standard | full
#
# Input (set from the GitHub context):
#   EVENT          github.event_name
#   REF            github.ref
#   LEVEL          choice of a manual run (quick|standard|full)
#   LABELS         labels of the pull request, comma separated
#   CHANGED_FILES  optional, one file per line (else git diff HEAD^1 HEAD)
#   RISK_FILE      patterns that raise a pull request to "standard"
#
# Output: tier=<tier> and reason=<text> to $GITHUB_OUTPUT
set -euo pipefail

RISK_FILE=${RISK_FILE:-.github/test-risk-paths.txt}
EVENT=${EVENT:-}
REF=${REF:-}
LEVEL=${LEVEL:-}
LABELS=${LABELS:-}

tier=standard
reason="default"

semver_tier() {
  local tag=${1#v}
  if [[ ! $tag =~ ^[0-9]+\.[0-9]+\.[0-9]+(-.+)?$ ]]; then
    echo full; return
  fi
  local core=${tag%%-*}
  local minor patch
  IFS=. read -r _ minor patch <<<"$core"
  # X.0.0 and X.0.0-rc.N are major releases
  if [[ $minor == 0 && $patch == 0 ]]; then echo full; else echo standard; fi
}

changed_files() {
  if [[ -n ${CHANGED_FILES:-} ]]; then
    printf '%s\n' "$CHANGED_FILES"
  else
    # A pull request is checked out as the merge commit; HEAD^1 is the target branch
    git diff --name-only HEAD^1 HEAD
  fi
}

is_docs() {
  case $1 in
    # The guides and the release notes are part of the program and the API description is checked against
    # the code, so they are tested like code. A "*" in a pattern also matches "/".
    docs/user/* | docs/admin/* | docs/api/*) return 1 ;;
    docs/* | .github/ISSUE_TEMPLATE/* | LICENSE*) return 0 ;;
    */*) return 1 ;;
    *.md) return 0 ;;
    *) return 1 ;;
  esac
}

is_risky() {
  local file=${1,,} pattern
  [[ -f $RISK_FILE ]] || return 1
  while IFS= read -r pattern || [[ -n $pattern ]]; do
    pattern=${pattern%%#*}
    pattern=${pattern//[[:space:]]/}
    [[ -z $pattern ]] && continue
    # shellcheck disable=SC2053  # the glob comparison is intended
    if [[ $file == ${pattern,,} ]]; then
      echo "$pattern"; return 0
    fi
  done <"$RISK_FILE"
  return 1
}

case $EVENT in
  workflow_dispatch)
    tier=${LEVEL:-full}; reason="started by hand" ;;
  schedule)
    tier=full; reason="weekly full run" ;;
  push)
    if [[ $REF == refs/tags/* ]]; then
      tier=$(semver_tier "${REF#refs/tags/}"); reason="Release ${REF#refs/tags/}"
    else
      tier=standard; reason="push to ${REF#refs/heads/}"
    fi ;;
  merge_group)
    tier=standard; reason="Merge Queue" ;;
  pull_request)
    if [[ ",$LABELS," == *",test:full,"* ]]; then
      tier=full; reason="Label test:full"
    elif [[ ",$LABELS," == *",test:standard,"* ]]; then
      tier=standard; reason="Label test:standard"
    else
      if ! files=$(changed_files); then
        tier=standard; reason="diff not readable, standard to be safe"
      elif [[ -z $files ]]; then
        tier=quick; reason="no file changed"
      else
        tier=docs; reason="only documentation changed"
        while IFS= read -r f; do
          [[ -z $f ]] && continue
          if hit=$(is_risky "$f"); then
            tier=standard; reason="sensitive file $f (pattern $hit)"; break
          fi
          is_docs "$f" || { tier=quick; reason="ordinary pull request"; }
        done <<<"$files"
      fi
    fi ;;
esac

case $tier in docs|quick|standard|full) ;; *) echo "Unknown tier: $tier" >&2; exit 1 ;; esac

out=${GITHUB_OUTPUT:-/dev/stdout}
{ echo "tier=$tier"; echo "reason=$reason"; } >>"$out"
if [[ -n ${GITHUB_STEP_SUMMARY:-} ]]; then
  echo "Test tier: **$tier** ($reason)" >>"$GITHUB_STEP_SUMMARY"
fi
