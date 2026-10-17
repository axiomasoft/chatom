#!/usr/bin/env bash
# Source-able GitHub API access of the release tools. `gh_api <endpoint>` prints the JSON of a GET.
#
#   GH_REPO         owner/name (default axiomasoft/chatom)
#   GH_FIXTURE_DIR  self-tests only: read $GH_FIXTURE_DIR/<endpoint with every non-alphanumeric run replaced by _>.json
#                   instead of calling `gh`; a missing fixture is an error, never an empty answer

GH_REPO="${GH_REPO:-axiomasoft/chatom}"

gh_fixture_name() {
    printf '%s' "$1" | sed -E 's/[^A-Za-z0-9]+/_/g'
}

gh_api() {
    local endpoint="$1"
    if [[ -n "${GH_FIXTURE_DIR:-}" ]]; then
        local file
        file="$GH_FIXTURE_DIR/$(gh_fixture_name "$endpoint").json"
        [[ -f "$file" ]] || { echo "gh_api: no fixture for $endpoint ($file)" >&2; return 1; }
        cat "$file"
    else
        gh api "$endpoint"
    fi
}
