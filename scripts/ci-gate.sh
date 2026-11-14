#!/usr/bin/env bash
# CI gate: the one status a pull request needs, whatever jobs a run skips.
#
# Reads the `needs` context of the gate job (JSON) and fails unless every job ended the way this run expects:
# `success` always, or `skipped` only where the workflow's own conditions skip it. A `failure`, `cancelled` or an
# unexpected `skipped` fails the gate, so a job that silently stops running cannot turn the check green.
#
#   NEEDS_JSON   toJSON(needs) of the gate job
#   EVENT_NAME   github.event_name
#   QUALITY_ONLY 'true' when the manual run defers product qualification (jobs `if: !inputs.quality_only` are skipped)
#   SKIP_JS      'true' when the manual run reuses qualified JS evidence
#   CODEQL_REQUIRED workflow policy: public repositories always require CodeQL; private repositories opt in with
#                CHATOM_CODEQL_ENABLED=true. Missing policy metadata defaults to required.
#   GITHUB_REF   the ref of the run (set by the runner); on a tag (`v*` release, `candidate/*` qualification) the one
#                PR-only skip is `commits`; the CodeQL repository policy still applies. Quality-only or JS reuse is refused.
set -euo pipefail

needs="${NEEDS_JSON:?NEEDS_JSON is required}"
event="${EVENT_NAME:-}"
quality_only="${QUALITY_ONLY:-false}"
skip_js="${SKIP_JS:-false}"
codeql_required="${CODEQL_REQUIRED:-true}"
ref="${GITHUB_REF:-}"
status=0

case "$codeql_required" in
    true|false) ;;
    *) printf 'FAILED  %-34s invalid policy value: %s\n' CODEQL_REQUIRED "$codeql_required"; status=1 ;;
esac

# A tag qualifies the whole product: a manual run of a tag cannot defer product qualification or reuse JS evidence.
if [[ "$ref" == refs/tags/* ]]; then
    if [[ "$quality_only" == true ]]; then printf 'FAILED  %-34s not allowed on %s\n' quality_only "$ref"; status=1; fi
    if [[ "$skip_js" == true ]]; then printf 'FAILED  %-34s not allowed on %s\n' skip_js "$ref"; status=1; fi
    quality_only=false
    skip_js=false
fi

# Jobs that exist only on pull requests.
pull_request_only=(commits)
# Jobs the workflow skips when the manual run is quality-only.
product=(test coverage consumer-install consumer-install-postgres laravel-reference-consumer typescript-reference-consumer test-postgres packages-postgres packages-mysql gate-sensitivity packages test-mysql security bc)

contains() {
    local needle="$1" item
    shift
    for item in "$@"; do [[ "$item" == "$needle" ]] && return 0; done
    return 1
}

# Every job of the workflow the gate stands for. A job missing from `needs` would never be checked.
expected=(lint commits "${product[@]}" js workflow-security codeql)
mapfile -t received < <(jq -r 'keys[]' <<<"$needs")
for job in "${expected[@]}"; do
    contains "$job" "${received[@]}" || { printf 'FAILED  %-34s not among the jobs the gate needs\n' "$job"; status=1; }
done
for job in "${received[@]}"; do
    contains "$job" "${expected[@]}" || { printf 'FAILED  %-34s unknown job: add it to scripts/ci-gate.sh\n' "$job"; status=1; }
done

while IFS=$'\t' read -r job result; do
    allowed_skip=0
    if contains "$job" "${pull_request_only[@]}" && [[ "$event" != pull_request ]]; then allowed_skip=1; fi
    if contains "$job" "${product[@]}" && [[ "$quality_only" == true ]]; then allowed_skip=1; fi
    if [[ "$job" == js && "$quality_only" == true && "$skip_js" == true ]]; then allowed_skip=1; fi
    if [[ "$job" == codeql && "$codeql_required" == false ]]; then allowed_skip=1; fi

    if [[ "$result" == success ]] || [[ "$result" == skipped && "$allowed_skip" == 1 ]]; then
        printf 'ok      %-34s %s\n' "$job" "$result"
    else
        printf 'FAILED  %-34s %s\n' "$job" "$result"
        status=1
    fi
done < <(jq -r 'to_entries[] | [.key, .value.result] | @tsv' <<<"$needs")

[[ "$(jq 'length' <<<"$needs")" -gt 0 ]] || { printf 'FAILED  the gate received no jobs\n'; status=1; }

exit "$status"
