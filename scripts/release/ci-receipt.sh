#!/usr/bin/env bash
# The CI receipt of one workflow run (knowledge/p4-release#evidence): what ran, on which SHA, with which result, on which
# runner. Evidence for the plan, not input for CI.
#
#   bash scripts/release/ci-receipt.sh <run-id> > receipt.json
#   bash scripts/release/ci-receipt.sh --self-test
#
# {run_id, run_attempt, workflow, event, head_branch, head_sha, conclusion, html_url,
#  jobs: [{name, conclusion, runner_name, started_at, completed_at}]}
set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=scripts/release/gh-api.sh
source "$here/gh-api.sh"

receipt() {
    local run_id="$1" run jobs
    [[ "$run_id" =~ ^[0-9]+$ ]] || { echo "not a run id: $run_id" >&2; return 1; }
    run="$(gh_api "repos/$GH_REPO/actions/runs/$run_id")" || return 1
    jobs="$(gh_api "repos/$GH_REPO/actions/runs/$run_id/jobs?per_page=100")" || return 1
    if [[ "$(jq '.total_count' <<<"$jobs")" -gt "$(jq '.jobs | length' <<<"$jobs")" ]]; then
        echo "run $run_id has more jobs than one page lists" >&2
        return 1
    fi
    jq -n --argjson run "$run" --argjson jobs "$jobs" '{
        run_id: $run.id,
        run_attempt: $run.run_attempt,
        workflow: ($run.path // $run.name),
        event: $run.event,
        head_branch: $run.head_branch,
        head_sha: $run.head_sha,
        conclusion: $run.conclusion,
        html_url: $run.html_url,
        jobs: [$jobs.jobs[] | {name, conclusion, runner_name, started_at, completed_at}]
    }'
}

self_test() {
    local out
    export GH_FIXTURE_DIR="$here/../../tests/Fixtures/Release/runs/green"
    out="$(receipt 101)"
    jq -e '.run_id == 101 and .workflow == ".github/workflows/ci.yml" and .event == "push" and .conclusion == "success"
           and (.head_sha | length == 40) and (.jobs | length == 9)
           and (.jobs | all(has("name") and has("conclusion") and has("runner_name") and has("started_at") and has("completed_at")))' <<<"$out" >/dev/null \
        || { echo "ci-receipt self-test FAILED: unexpected receipt: $out" >&2; return 1; }
    if receipt 999 >/dev/null 2>&1; then echo 'ci-receipt self-test FAILED: an unknown run produced a receipt' >&2; return 1; fi
    if receipt '101; rm' >/dev/null 2>&1; then echo 'ci-receipt self-test FAILED: a non-numeric run id was accepted' >&2; return 1; fi
    echo 'ci-receipt self-test: ok'
}

case "${1:-}" in
    --self-test) self_test ;;
    '') echo 'usage: ci-receipt.sh <run-id> | --self-test' >&2; exit 1 ;;
    *) receipt "$1" ;;
esac
