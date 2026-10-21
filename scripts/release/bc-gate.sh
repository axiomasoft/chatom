#!/usr/bin/env bash
# Package baseline enforcement: the PHP API against the pinned baseline tag
# (scripts/bc-check.php --mode=enforce) and every other public surface (scripts/release/surface-diff.php).
#
#   bash scripts/release/bc-gate.sh [--package=<slug> | --self-test]
#
# Run it from the repository (or worktree) that is compared. The tools are the ones next to this script, so a pull
# request job runs a copy checked out at the base SHA and compares the pull request tree (ci.yml job `bc`).
#
#   GITHUB_REF      on refs/tags/<slug>/v* the tag being qualified is not its own baseline;
#                   a tag run requires an earlier package baseline
#   BC_GATE_OUTPUT  directory for the reports (default: var/bc-gate in the compared repository)
#
# Exit: 0 pass, 1 tool error or missing baseline where one is required, 3 breaking change.
set -euo pipefail

tools="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

self_test() {
    local work status=0 cases=0
    work="$(mktemp -d "${TMPDIR:-/tmp}/chatom-bc-gate.XXXXXXXX")"
    trap 'rm -rf -- "$work"' RETURN

    # Real resolver, differ and gate; only Roave (bc-check) is a stub that exits with the code in `bc-exit`.
    mkdir -p "$work/tools/scripts/release" "$work/repo/packages/core/resources/contracts"
    cp "$tools/baseline-ref.php" "$tools/surface-diff.php" "$tools/package-metadata.php" "$tools/bc-gate.sh" "$work/tools/scripts/release/"
    printf '<?php\nexit((int) trim((string) @file_get_contents(__DIR__."/../bc-exit")));\n' >"$work/tools/scripts/bc-check.php"
    printf '0' >"$work/tools/bc-exit"

    git_in() { git -C "$work/repo" -c user.name=bc-gate -c user.email=bc-gate@localhost -c commit.gpgsign=false -c tag.gpgsign=false -c core.hooksPath=/dev/null "$@"; }
    git_in init --quiet --initial-branch=main
    printf '{"extra":{"chatom":{"packages":{"core":"1.0.0","forum":"1.0.0"}}}}\n' >"$work/repo/composer.json"
    printf '{"schema":"chatom-nodes/v1","nodes":[{"slug":"a","version":1}]}\n' >"$work/repo/packages/core/resources/contracts/nodes.json"
    git_in add --all
    git_in commit --quiet -m base

    # run <label> <expected exit> <expected output fragment> [VAR=value ...]
    run() {
        local label="$1" expected="$2" fragment="$3" code=0 output
        shift 3
        cases=$((cases + 1))
        output="$(cd "$work/repo" && env -u GITHUB_REF "$@" BC_GATE_OUTPUT="$work/out" bash "$work/tools/scripts/release/bc-gate.sh" --package=core 2>&1)" || code=$?
        if [[ "$code" -ne "$expected" ]] || ! grep -qF -- "$fragment" <<<"$output"; then
            printf 'FAILED  %s: exit %s (expected %s), output must contain [%s]:\n%s\n' "$label" "$code" "$expected" "$fragment" "$output"
            status=1
        fi
    }

    # No tag yet: the one place that may pass without a baseline, closed on tags and on a shallow clone.
    run 'no baseline on a pull request' 0 'no baseline yet'
    run 'no baseline on a branch push' 0 'no baseline yet' GITHUB_REF=refs/heads/main
    run 'no baseline on a candidate tag fails' 1 'no baseline' GITHUB_REF=refs/tags/candidate/1.0.0-2
    run 'no baseline on a release tag fails' 1 'no baseline' GITHUB_REF=refs/tags/v1.0.0
    git clone --quiet --depth 1 "file://$work/repo" "$work/shallow"
    shallow_code=0
    shallow_output="$(cd "$work/shallow" && env -u GITHUB_REF BC_GATE_OUTPUT="$work/out" bash "$work/tools/scripts/release/bc-gate.sh" --package=core 2>&1)" || shallow_code=$?
    cases=$((cases + 1))
    if [[ "$shallow_code" -ne 1 ]] || ! grep -qF 'shallow' <<<"$shallow_output"; then
        printf 'FAILED  shallow clone without a baseline must fail: exit %s\n%s\n' "$shallow_code" "$shallow_output"
        status=1
    fi

    # A baseline tag exists: the exception is gone for every event.
    git_in tag core/v1.0.0
    run 'first tag cannot be its own baseline' 1 'baseline-ref' GITHUB_REF=refs/tags/core/v1.0.0
    git_in commit --quiet --allow-empty -m next
    run 'baseline, nothing changed' 0 'baseline: core/v1.0.0'
    run 'baseline, nothing changed on a branch push' 0 'baseline: core/v1.0.0' GITHUB_REF=refs/heads/main
    printf '3' >"$work/tools/bc-exit"
    run 'baseline, PHP API break' 3 'bc-check: breaking'
    printf '1' >"$work/tools/bc-exit"
    run 'baseline, bc-check tool error' 1 'bc-check failed'
    printf '0' >"$work/tools/bc-exit"

    printf '{"schema":"chatom-nodes/v1","nodes":[]}\n' >"$work/repo/packages/core/resources/contracts/nodes.json"
    git_in commit --quiet -am 'drop node'
    run 'baseline, non-PHP surface break' 3 'surface-diff: breaking'
    run 'baseline, non-PHP surface break on a pull request' 3 'surface-diff: breaking' EVENT_NAME=pull_request

    # The run of a tag never takes its own tag as the baseline: a break tagged as the next candidate is caught.
    git_in tag core/v1.0.1
    run 'a tagged break is compared with the previous release' 3 'surface-diff: breaking' GITHUB_REF=refs/tags/core/v1.0.1
    git_in tag -d core/v1.0.1 >/dev/null

    # A new major accepts both reports.
    printf '{"extra":{"chatom":{"packages":{"core":"1.0.0","forum":"2.0.0"}}}}\n' >"$work/repo/composer.json"
    git_in commit --quiet -am forum-major
    printf '3' >"$work/tools/bc-exit"
    run 'forum major cannot accept a core break' 3 'bc-check: breaking'
    printf '{"extra":{"chatom":{"packages":{"core":"2.0.0","forum":"2.0.0"}}}}\n' >"$work/repo/composer.json"
    git_in commit --quiet -am 'major'
    printf '3' >"$work/tools/bc-exit"
    run 'new major accepts the breaking diff' 0 'new major'

    # The resolver must not be bypassable by deleting the tag in a later run: no tag + tag-ref still fails.
    git_in tag -d core/v1.0.0 >/dev/null
    run 'tag removed again, release ref fails' 1 'no baseline' GITHUB_REF=refs/tags/v2.0.0

    if [[ "$status" -ne 0 ]]; then
        echo 'bc-gate self-test FAILED' >&2
        return 1
    fi
    echo "bc-gate self-test: ok ($cases cases)"
}

if [[ "${1:-}" == --self-test ]]; then
    self_test
    exit $?
fi
if [[ $# -eq 0 ]]; then
    package_lines="$(php -r '$m = json_decode(file_get_contents("composer.json"), true, flags: JSON_THROW_ON_ERROR); echo implode("\n", array_keys($m["extra"]["chatom"]["packages"] ?? throw new RuntimeException("Missing package versions")));')"
    while IFS= read -r slug; do bash "$tools/bc-gate.sh" --package="$slug"; done <<<"$package_lines"
    exit 0
fi
[[ $# -eq 1 && "$1" == --package=* ]] || { echo 'usage: bc-gate.sh [--package=<slug> | --self-test]' >&2; exit 1; }
package="${1#--package=}"
[[ "$package" =~ ^[a-z][a-z0-9]*(-[a-z0-9]+)*$ ]] || { echo 'Invalid package slug' >&2; exit 1; }

repo="$(git rev-parse --show-toplevel)"
ref="${GITHUB_REF:-}"
output="${BC_GATE_OUTPUT:-$repo/var/bc-gate}/$package"
mkdir -p "$output"

# The run of a tag qualifies that tag: it must be compared with the baseline before it, never with itself.
exclude=()
[[ "$ref" == refs/tags/* ]] && exclude=(--exclude="${ref#refs/tags/}")
baseline_code=0
baseline="$(cd "$repo" && php "$tools/baseline-ref.php" --package="$package" "${exclude[@]}" 2>"$output/baseline-ref.err")" || baseline_code=$?

if [[ "$baseline_code" -eq 0 && "$baseline" == none ]]; then
    # The only exception to enforcement: no baseline tag exists yet, on a pull request or a branch push, in a clone that
    # has the whole history. A tag run, or a clone that may simply lack the tags, never passes without a baseline.
    if [[ "$ref" == refs/tags/* ]]; then
        echo "FAILED  no baseline: $(cat "$output/baseline-ref.err")" >&2
        exit 1
    fi
    if [[ "$(git -C "$repo" rev-parse --is-shallow-repository)" == true ]]; then
        echo 'FAILED  no baseline found in a shallow clone: fetch the full history and the tags (fetch-depth: 0)' >&2
        exit 1
    fi
    php "$tools/../bc-check.php" --mode=prepare --package="$package" --to=HEAD --output="$output/bc-check" >"$output/bc-check.json"
    echo "$package: no baseline yet; first package release preparation only"
    exit 0
fi
if [[ "$baseline_code" -ne 0 ]]; then
    echo "FAILED  baseline-ref: $(cat "$output/baseline-ref.err")" >&2
    exit 1
fi
echo "baseline: $baseline"

head_sha="$(git -C "$repo" rev-parse HEAD)"
bc_code=0
php "$tools/../bc-check.php" --mode=enforce --package="$package" --from="$baseline" --to="$head_sha" --output="$output/bc-check" >"$output/bc-check.json" || bc_code=$?
sd_code=0
(cd "$repo" && php "$tools/surface-diff.php" --package="$package" --from="$baseline" --to=HEAD --output="$output/surface-diff.json" >/dev/null) || sd_code=$?

if [[ "$bc_code" -ne 0 && "$bc_code" -ne 3 ]]; then
    echo "FAILED  bc-check failed (exit $bc_code)" >&2
    exit 1
fi
if [[ "$sd_code" -ne 0 && "$sd_code" -ne 3 ]]; then
    echo "FAILED  surface-diff failed (exit $sd_code)" >&2
    exit 1
fi

# surface-diff reports a major bump (HEAD major > baseline major) in its report; the same rule lets bc-check break.
if grep -q '"major": true' "$output/surface-diff.json"; then
    echo "new major over $baseline: breaking changes are accepted (reports in $output)"
    exit 0
fi
[[ "$bc_code" -ne 3 ]] || { echo "FAILED  bc-check: breaking PHP API change against $baseline (report: $output/bc-check.json)" >&2; exit 3; }
[[ "$sd_code" -ne 3 ]] || { echo "FAILED  surface-diff: breaking change against $baseline (report: $output/surface-diff.json)" >&2; exit 3; }
echo "ok: no breaking change against $baseline"
