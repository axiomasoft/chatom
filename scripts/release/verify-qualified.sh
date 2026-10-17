#!/usr/bin/env bash
# The aggregated qualification of one commit (knowledge/p4-release#candidate-identity, step 3): every required workflow of
# tests/Fixtures/Release/gate-map.json has a run on this SHA from the push of a `candidate/*` or `v*` tag that ended
# `success`, no job failed, was cancelled or timed out, every executed job ran on a named runner, every job the gate map
# names is among the jobs, and a job was skipped only where scripts/ci-gate.sh allows it on a tag run.
#
#   bash scripts/release/verify-qualified.sh <sha>
#   bash scripts/release/verify-qualified.sh --self-test
#
# Needs gh (authenticated, actions: read), jq, and composer dependencies (the workflow files are parsed with symfony/yaml).
# Exit: 0 qualified, 1 not qualified or a tool error.
set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
root="$(cd "$here/../.." && pwd)"
# shellcheck source=scripts/release/gh-api.sh
source "$here/gh-api.sh"

gate_map="$root/tests/Fixtures/Release/gate-map.json"
workflows_dir="$root"
ci_gate="$root/scripts/ci-gate.sh"
fixtures="$root/tests/Fixtures/Release/runs"

# Self-test mode (GH_FIXTURE_DIR set): the fixture gate map and workflow files stand in for the real ones.
if [[ -n "${GH_FIXTURE_DIR:-}" ]]; then
    gate_map="$fixtures/gate-map.json"
    workflows_dir="$fixtures/workflow-root"
    [[ -f "$GH_FIXTURE_DIR/gate-map.json" ]] && gate_map="$GH_FIXTURE_DIR/gate-map.json"
fi

# One line per job of a workflow file: "<job id>\t<regex of the names the API reports>\t<1 when the workflow's ci-gate judges it>".
# A matrix job is reported as "<name> (<matrix values>)", a templated name has its expressions expanded.
job_patterns() {
    php -r 'require $argv[1]."/vendor/autoload.php";
        $w = Symfony\Component\Yaml\Yaml::parseFile($argv[2]);
        $judged = (array) ($w["jobs"]["ci-gate"]["needs"] ?? []);
        foreach ($w["jobs"] as $id => $job) {
            $name = (string) ($job["name"] ?? $id);
            $re = implode(".+", array_map(static fn (string $part): string => preg_quote($part, "/"), preg_split("/\\$\\{\\{.*?\\}\\}/", $name)));
            if (isset($job["strategy"]["matrix"]) && ! str_contains($name, "\${{")) { $re .= "( \\(.+\\))?"; }
            echo $id, "\t^", $re, "$\t", in_array($id, $judged, true) ? "1" : "0", "\n";
        }' "$root" "$1"
}

verify() {
    local sha="$1" status=0
    [[ "$sha" =~ ^[0-9a-f]{40}$ ]] || { echo "FAILED  not a full commit SHA: $sha" >&2; return 1; }

    # The gate map is the contract: an unreadable or empty one must never read as "nothing to check".
    local required=()
    mapfile -t required < <(jq -er '.required_workflows[]' "$gate_map") || true
    if [[ "${#required[@]}" -eq 0 ]]; then
        echo "FAILED  $gate_map names no required workflow" >&2
        return 1
    fi

    local runs
    runs="$(gh_api "repos/$GH_REPO/actions/runs?head_sha=$sha&per_page=100")" || return 1
    if [[ "$(jq '.total_count' <<<"$runs")" -gt "$(jq '.workflow_runs | length' <<<"$runs")" ]]; then
        echo "FAILED  $sha has more runs than one page lists" >&2
        return 1
    fi

    # The jobs a tag run may skip in ci: the pull-request-only ones of scripts/ci-gate.sh.
    local pr_only
    pr_only="$(sed -nE 's/^pull_request_only=\((.*)\)$/\1/p' "$ci_gate")"
    [[ -n "$pr_only" ]] || { echo "FAILED  cannot read pull_request_only from scripts/ci-gate.sh" >&2; return 1; }

    local workflow path
    for workflow in "${required[@]}"; do
        path="$(jq -r --arg w "$workflow" '.workflows[$w] // empty' "$gate_map")"
        [[ -n "$path" ]] || { printf 'FAILED  %-8s not a workflow of the gate map\n' "$workflow"; status=1; continue; }

        local gate_jobs=()
        mapfile -t gate_jobs < <(jq -er --arg w "$workflow" '[.gates[].jobs[] | select(startswith($w + ":")) | ltrimstr($w + ":")] | unique[]' "$gate_map") || true
        if [[ "${#gate_jobs[@]}" -eq 0 ]]; then
            printf 'FAILED  %-8s no gate of the map names a job of it\n' "$workflow"
            status=1
            continue
        fi

        # Runs of this workflow on this SHA from the push of a candidate/* or v* tag. A run that has not completed (the
        # v* push starts the same workflows next to release.yml) is not a result; the latest completed one decides.
        local matching completed run
        matching="$(jq -c --arg path "$path" --arg sha "$sha" '
            [.workflow_runs[]
                | select((.path // "") | startswith($path))
                | select(.event == "push" and .head_sha == $sha and ((.head_branch // "") | test("^(candidate/.+|v.+)$")))]' <<<"$runs")"
        if [[ "$(jq 'length' <<<"$matching")" -eq 0 ]]; then
            printf 'FAILED  %-8s no push run of a candidate/* or v* tag on %s\n' "$workflow" "$sha"
            status=1
            continue
        fi
        completed="$(jq -c '[.[] | select(.status == "completed")] | sort_by([.created_at, (.run_attempt // 1)]) | last // empty' <<<"$matching")"
        if [[ -z "$completed" ]]; then
            printf 'FAILED  %-8s no completed run yet: %s\n' "$workflow" "$(jq -r '[.[] | "\(.id) \(.status)"] | join(", ")' <<<"$matching")"
            status=1
            continue
        fi
        run="$completed"

        local id conclusion
        id="$(jq -r '.id' <<<"$run")"
        conclusion="$(jq -r '.conclusion // "none"' <<<"$run")"
        if [[ "$conclusion" != success ]]; then
            printf 'FAILED  %-8s run %s ended %s\n' "$workflow" "$id" "$conclusion"
            status=1
            continue
        fi

        local jobs
        jobs="$(gh_api "repos/$GH_REPO/actions/runs/$id/jobs?per_page=100")" || { status=1; continue; }
        if [[ "$(jq '.total_count' <<<"$jobs")" -gt "$(jq '.jobs | length' <<<"$jobs")" ]]; then
            printf 'FAILED  %-8s run %s has more jobs than one page lists\n' "$workflow" "$id"
            status=1
            continue
        fi

        local patterns
        patterns="$(job_patterns "$workflows_dir/$path")" || { printf 'FAILED  %-8s cannot read %s\n' "$workflow" "$path"; status=1; continue; }
        local problems=() line

        # Broken jobs, and executed jobs without a runner.
        while IFS= read -r line; do problems+=("$line"); done < <(jq -r '
            .jobs[]
            | if (.conclusion // "none") | IN("success", "skipped") | not then "job [\(.name)] ended \(.conclusion // "none")"
              elif .conclusion == "success" and ((.runner_name // "") == "") then "job [\(.name)] has no runner_name"
              else empty end' <<<"$jobs")

        # A skipped job must be one the workflow itself leaves out of a tag run: a pull-request-only job of ci
        # (scripts/ci-gate.sh), or a job that neither a gate of the map nor the workflow's own ci-gate depends on.
        local skipped_name job_id job_re judged named skip_ok
        while IFS= read -r skipped_name; do
            skip_ok=0
            job_id=''
            while IFS=$'\t' read -r candidate job_re judged; do
                [[ -n "$(jq -rn --arg n "$skipped_name" --arg re "$job_re" 'select($n | test($re)) | "y"')" ]] || continue
                job_id="$candidate"
                named=0
                for gate_job in "${gate_jobs[@]}"; do [[ "$gate_job" == "$job_id" ]] && named=1; done
                if [[ "$workflow" == ci && " $pr_only " == *" $job_id "* ]]; then skip_ok=1; fi
                if [[ "$named" -eq 0 && "$judged" == 0 ]]; then skip_ok=1; fi
                break
            done <<<"$patterns"
            [[ "$skip_ok" -eq 1 ]] || problems+=("job [$skipped_name] was skipped, which a tag run of $workflow must not do")
        done < <(jq -r '.jobs[] | select(.conclusion == "skipped") | .name' <<<"$jobs")

        # Every job the gate map names for this workflow ran and succeeded (a matrix: at least one cell, all are checked above).
        local gate_job display_re found
        for gate_job in "${gate_jobs[@]}"; do
            display_re="$(awk -F'\t' -v id="$gate_job" '$1 == id { print $2 }' <<<"$patterns")"
            if [[ -z "$display_re" ]]; then
                problems+=("gate-map job [$workflow:$gate_job] is not a job of $path")
                continue
            fi
            found="$(jq -r --arg re "$display_re" '[.jobs[] | select(.conclusion == "success" and (.name | test($re)))] | length' <<<"$jobs")"
            [[ "$found" -gt 0 ]] || problems+=("gate-map job [$workflow:$gate_job] (/$display_re/) is missing among the successful jobs of run $id")
        done

        if [[ "${#problems[@]}" -gt 0 ]]; then
            printf 'FAILED  %-8s run %s\n' "$workflow" "$id"
            printf '          %s\n' "${problems[@]}"
            status=1
        else
            printf 'ok      %-8s run %s success, %s jobs\n' "$workflow" "$id" "$(jq '.jobs | length' <<<"$jobs")"
        fi
    done

    return "$status"
}

self_test() {
    local failures=0 cases=0 dir name expect fragment output code
    for dir in "$fixtures"/*/; do
        [[ -f "$dir/expect.txt" ]] || continue
        name="$(basename "$dir")"
        expect="$(sed -n 1p "$dir/expect.txt")"
        fragment="$(sed -n 2p "$dir/expect.txt")"
        cases=$((cases + 1))
        code=0
        output="$(GH_FIXTURE_DIR="$dir" bash "${BASH_SOURCE[0]}" "$(cat "$dir/sha.txt")" 2>&1)" || code=$?
        if [[ "$expect" == pass && "$code" -ne 0 ]] || [[ "$expect" == fail && "$code" -eq 0 ]] || ! grep -qF -- "$fragment" <<<"$output"; then
            printf 'FAILED  case %s: exit %s, expected %s containing [%s]\n%s\n' "$name" "$code" "$expect" "$fragment" "$output"
            failures=$((failures + 1))
        fi
    done
    # A malformed SHA is refused before any call.
    cases=$((cases + 1))
    if bash "${BASH_SOURCE[0]}" main >/dev/null 2>&1; then
        echo 'FAILED  case bad-sha: a branch name was accepted as a SHA'
        failures=$((failures + 1))
    fi
    if [[ "$failures" -ne 0 ]]; then
        echo "verify-qualified self-test FAILED ($failures of $cases)" >&2
        return 1
    fi
    echo "verify-qualified self-test: ok ($cases cases)"
}

case "${1:-}" in
    --self-test) self_test ;;
    '') echo 'usage: verify-qualified.sh <sha> | --self-test' >&2; exit 1 ;;
    *) verify "$1" ;;
esac
