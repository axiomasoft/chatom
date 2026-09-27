#!/usr/bin/env bash
set -euo pipefail
cd "$(git rev-parse --show-toplevel)"
base=""
dry_run=0
while (($#)); do
  case "$1" in
    --base) [[ $# -ge 2 ]] || { echo 'Missing --base ref' >&2; exit 2; }; base="$2"; shift 2 ;;
    --dry-run) dry_run=1; shift ;;
    *) echo "Unknown argument: $1" >&2; exit 2 ;;
  esac
done
[[ -n "$base" ]] || base="$(git merge-base HEAD main)"
git rev-parse --verify "$base^{commit}" >/dev/null
plan_file="$(mktemp)"
trap 'unlink "$plan_file"' EXIT
# Preserve spaces and unusual filenames, and propagate PHP planning failures.
{ git diff --name-only -z "$base"; git ls-files --others --exclude-standard -z; } | php scripts/check-affected-plan.php > "$plan_file"
mapfile -t commands < "$plan_file"
for command in "${commands[@]}"; do
  printf '%s\n' "$command"
  if [[ "$dry_run" -eq 0 ]]; then bash -euo pipefail -c "$command"; fi
done
