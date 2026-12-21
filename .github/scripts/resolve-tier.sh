#!/usr/bin/env bash
# Legt fest, wie gründlich die CI testet: docs | quick | standard | full
#
# Eingaben (in der CI aus dem GitHub-Kontext gesetzt):
#   EVENT          github.event_name
#   REF            github.ref
#   LEVEL          Auswahl beim manuellen Start (quick|standard|full)
#   LABELS         PR-Labels, kommagetrennt
#   CHANGED_FILES  optional, eine Datei pro Zeile (sonst git diff HEAD^1 HEAD)
#   RISK_FILE      Muster, die eine PR auf "standard" heben
#
# Ausgabe: tier=<stufe> und reason=<text> nach $GITHUB_OUTPUT
set -euo pipefail

RISK_FILE=${RISK_FILE:-.github/test-risk-paths.txt}
EVENT=${EVENT:-}
REF=${REF:-}
LEVEL=${LEVEL:-}
LABELS=${LABELS:-}

tier=standard
reason="Standard"

semver_tier() {
  local tag=${1#v}
  if [[ ! $tag =~ ^[0-9]+\.[0-9]+\.[0-9]+(-.+)?$ ]]; then
    echo full; return
  fi
  local core=${tag%%-*}
  local minor patch
  IFS=. read -r _ minor patch <<<"$core"
  # X.0.0 und X.0.0-rc.N sind Major-Releases
  if [[ $minor == 0 && $patch == 0 ]]; then echo full; else echo standard; fi
}

changed_files() {
  if [[ -n ${CHANGED_FILES:-} ]]; then
    printf '%s\n' "$CHANGED_FILES"
  else
    # PR-Checkout ist der Merge-Commit, HEAD^1 ist der Stand des Zielbranches
    git diff --name-only HEAD^1 HEAD
  fi
}

is_docs() {
  case $1 in
    # Hier: die Anleitungen (docs/user) werden mit ausgeliefert und getestet, die API-Beschreibung (docs/api) gegen den Code geprüft.
    docs/user/*|docs/api/*) return 1 ;;
    *.md|*.mdx|docs/*|LICENSE*|CHANGELOG*|.github/ISSUE_TEMPLATE/*) return 0 ;;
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
    # shellcheck disable=SC2053  # Glob-Vergleich ist gewollt
    if [[ $file == ${pattern,,} ]]; then
      echo "$pattern"; return 0
    fi
  done <"$RISK_FILE"
  return 1
}

case $EVENT in
  workflow_dispatch)
    tier=${LEVEL:-full}; reason="manuell gestartet" ;;
  schedule)
    tier=full; reason="wöchentlicher Volllauf" ;;
  push)
    if [[ $REF == refs/tags/* ]]; then
      tier=$(semver_tier "${REF#refs/tags/}"); reason="Release ${REF#refs/tags/}"
    else
      tier=standard; reason="Push auf ${REF#refs/heads/}"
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
        tier=standard; reason="Diff nicht lesbar, sicherheitshalber standard"
      elif [[ -z $files ]]; then
        tier=quick; reason="keine Dateiänderung"
      else
        tier=docs; reason="nur Dokumentation geändert"
        while IFS= read -r f; do
          [[ -z $f ]] && continue
          if hit=$(is_risky "$f"); then
            tier=standard; reason="riskante Datei $f (Muster $hit)"; break
          fi
          is_docs "$f" || { tier=quick; reason="normale PR"; }
        done <<<"$files"
      fi
    fi ;;
esac

case $tier in docs|quick|standard|full) ;; *) echo "Unbekannte Stufe: $tier" >&2; exit 1 ;; esac

out=${GITHUB_OUTPUT:-/dev/stdout}
{ echo "tier=$tier"; echo "reason=$reason"; } >>"$out"
if [[ -n ${GITHUB_STEP_SUMMARY:-} ]]; then
  echo "Teststufe: **$tier** ($reason)" >>"$GITHUB_STEP_SUMMARY"
fi
