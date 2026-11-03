#!/usr/bin/env bash
# Run-owned disposable applications. Keep compact observations, never installed trees.
CONSUMER_WORK_OWNER="${BASHPID}-${RANDOM}-${RANDOM}"
CONSUMER_WORK_OWNED=()

consumer_work_track() {
    local directory="$1" actual repository workspace
    [[ -d "$directory" && ! -L "$directory" ]] || return 1
    actual="$(cd "$directory" && pwd -P)"
    repository="$(cd "$ROOT" && pwd -P)"
    workspace="$(cd "$WORK_ROOT" && pwd -P)"
    [[ "$actual" == "$workspace"/* && "$actual" != "$repository" && "$repository" != "$actual"/* ]] \
        && [[ -z "$(find "$actual" -mindepth 1 -maxdepth 1 -print -quit)" ]] || {
        printf 'Refusing non-disposable consumer directory: %s\n' "$directory" >&2
        return 1
    }
    printf '%s\n' "$CONSUMER_WORK_OWNER" > "$actual.chatom-owner"
    CONSUMER_WORK_OWNED+=("$actual")
}

consumer_work_cleanup() {
    local directory actual repository receipts_actual observations_root report destination selected="${1:-}" status=0
    if [[ -n "$selected" ]]; then
        [[ -d "$selected" && ! -L "$selected" ]] || return 1
        selected="$(cd "$selected" 2>/dev/null && pwd -P)" || return 1
    fi
    repository="$(cd "$ROOT" 2>/dev/null && pwd -P)" || repository=""
    if [[ -n "${CONSUMER_OBSERVATIONS_ROOT:-}" ]]; then
        observations_root="$CONSUMER_OBSERVATIONS_ROOT"
    elif [[ -n "${RECEIPTS:-}" && -d "$RECEIPTS" ]]; then
        receipts_actual="$(cd "$RECEIPTS" 2>/dev/null && pwd -P)" || receipts_actual=""
        if [[ -n "$receipts_actual" && ( -z "$repository" || "$receipts_actual" != "$repository/tests"/* ) ]]; then
            observations_root="$receipts_actual/work-observations"
        else
            observations_root="$ROOT/var/consumer-observations"
        fi
    else
        observations_root="${RECEIPTS:-$ROOT/var/consumer-observations}/work-observations"
    fi
    for directory in "${CONSUMER_WORK_OWNED[@]}"; do
        [[ -z "$selected" || "$directory" == "$selected" ]] || continue
        [[ -e "$directory" || -L "$directory" ]] || continue
        if [[ -L "$directory" || ! -f "$directory.chatom-owner" || -L "$directory.chatom-owner" ]] \
            || [[ "$(cat "$directory.chatom-owner")" != "$CONSUMER_WORK_OWNER" ]]; then
            printf 'Refusing unowned consumer cleanup: %s\n' "$directory" >&2
            status=1
            continue
        fi
        actual="$(cd "$directory" 2>/dev/null && pwd -P)" || { status=1; continue; }
        [[ "$actual" == "$directory" ]] || { status=1; continue; }
        destination="$observations_root/${directory##*/}"
        for report in runtime.json lifecycle-report.json lifecycle-state.json lifecycle-identities.json graph.json report.json chatom-scenario-report.json; do
            if [[ -f "$directory/$report" && ! -L "$directory/$report" ]]; then
                mkdir -p "$destination" || { status=1; break; }
                cp -- "$directory/$report" "$destination/$report" || { status=1; break; }
            fi
        done
        if rm -rf -- "$directory"; then
            rm -f -- "$directory.chatom-owner" || status=1
        else
            status=1
        fi
    done
    return "$status"
}

consumer_work_on_exit() {
    local status=$?
    consumer_work_cleanup || status=1
    return "$status"
}
