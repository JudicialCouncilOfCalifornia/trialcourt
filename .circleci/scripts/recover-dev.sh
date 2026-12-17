#!/bin/bash
set -euo pipefail

fail() {
  echo "Dev recovery refused: $*" >&2
  exit 1
}

[[ ${CIRCLE_BRANCH:-} == feature/pantheon-dev-recovery ]] || fail "wrong branch"
[[ $# == 1 ]] || fail "expected --check or a single site"
[[ ${RECOVERY_SITES:-} =~ ^[a-z]+(,[a-z]+)*$ ]] || fail "provide comma-separated site codes without spaces"

# Validate the whole request before calling any deploy or reset script.
IFS=, read -r -a requested <<< "$RECOVERY_SITES"
seen=,
selected=false
for site in "${requested[@]}"; do
  case "$site" in
    humboldt|yuba|sierra|sanbenito) ;;
    *) fail "unsupported site $site" ;;
  esac
  [[ $seen != *",$site,"* ]] || fail "duplicate site $site"
  seen+="$site,"

  unset SITE_CODE LIVE UUID
  source ".circleci/scripts/project-$site.sh"
  [[ ${SITE_CODE:-} == "$site" && ${LIVE:-} == false && -n ${UUID:-} ]] || fail "$site is not configured for Dev"
  if [[ $1 == --check ]]; then
    echo "$site.dev deploy-and-reset"
  elif [[ $1 == "$site" ]]; then
    selected=true
  fi
done

[[ $1 != --check ]] || exit 0
[[ $selected == true ]] || fail "site was not selected"

# The existing scripts map Pantheon's master branch to Dev when LIVE=false.
# Scope the override to these child processes, after checking the CI branch.
echo "Recovering $1.dev"
CIRCLE_BRANCH=master .circleci/scripts/deploy.sh "$1"
for step in cr updb cim fra cr; do
  CIRCLE_BRANCH=master ".circleci/scripts/deploy-$step.sh" "$1"
done
