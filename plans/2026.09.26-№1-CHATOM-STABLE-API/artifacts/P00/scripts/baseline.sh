#!/usr/bin/env bash
# PLAN2.P00.1 — measured baseline of the monorepo on one commit. Nothing is fixed: a failing
# command is a measurement (exit code + parsed result), never a reason to stop.
#
#   WT=<detached worktree at HEAD> PLAN=<abs plan dir in main worktree> bash baseline.sh
#
# Env: IMAGE (default chatom-php84), OUT (default $WT/var/p00-baseline), DRY_RUN=1 prints every
# command instead of running it, ONLY=<comma list of steps> (env,resolve,tests,types,coverage,
# phpstan,infection,mutation,js,size) runs a subset. PHP runs in the PHP 8.4 + pcov container,
# JS and jq on the host. Output: $PLAN/findings/P00/baseline.{json,md}.
set -euo pipefail

WT=${WT:?WT = detached worktree}
PLAN=${PLAN:?PLAN = absolute plan directory in the main worktree}
IMAGE=${IMAGE:-chatom-php84}
OUT=${OUT:-$WT/var/p00-baseline}
DRY_RUN=${DRY_RUN:-0}
ONLY=${ONLY:-env,resolve,tests,types,coverage,phpstan,infection,mutation,js,size}
MUTATION_BUDGET_S=${MUTATION_BUDGET_S:-1800}

PACKAGES=(core delivery attachments presence search push forum poll voice)
# Dependency order (ts-imports edges): a workspace is built before anything that imports its dist.
WORKSPACES=(client vue poll voice forum react widget playground)
ZONES=('Chatom\Services\ChannelTypes' 'Chatom\Pipeline\Pipes' 'Chatom\Http\Resources' 'Chatom\Services\Extensions')
PHP84=(docker run --rm -v "$WT":/app -w /app -u "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp/composer -e HOME=/tmp --network host "$IMAGE")

mkdir -p "$OUT/metrics" "$OUT/raw"

wants() { [[ ",$ONLY," == *",$1,"* ]]; }

# fragment <json-path> <json-value>: one metric fragment, merged by assemble().
fragment() {
    local path=$1 value=$2
    [[ $DRY_RUN == 1 ]] && return 0
    jq -n --arg path "$path" --argjson value "$value" '{path: ($path | split(".")), value: $value}' \
        > "$OUT/metrics/$path.json"
}

# run_metric <raw-log-name> <command...>: runs, keeps stdout+stderr in raw/, sets RC and DURATION.
run_metric() {
    local log=$1; shift
    if [[ $DRY_RUN == 1 ]]; then
        printf 'DRY:'; printf ' %q' "$@"; printf '\n'
        RC=0; DURATION=0
        return 0
    fi
    local start=$SECONDS
    set +e
    "$@" > "$OUT/raw/$log" 2>&1
    RC=$?
    set -e
    DURATION=$((SECONDS - start))
}

record() { # record <json-path> <command-string> <result-json>
    fragment "$1" "$(jq -n --arg cmd "$2" --argjson rc "$RC" --argjson d "$DURATION" --argjson r "$3" \
        '{command: $cmd, exit_code: $rc, duration_s: $d, result: $r}')"
}

php_in() { "${PHP84[@]}" "$@"; }

step_env() {
    run_metric image-id docker image inspect --format '{{.Id}}' "$IMAGE"
    local image_id; image_id=$([[ $DRY_RUN == 1 ]] && echo dry || tr -d '\n' < "$OUT/raw/image-id")
    run_metric php-v php_in php -v
    run_metric pcov php_in php --ri pcov
    run_metric composer-v php_in composer -V
    [[ $DRY_RUN == 1 ]] && return 0
    fragment environment "$(jq -n \
        --arg image "$image_id" \
        --arg php "$(head -1 "$OUT/raw/php-v")" \
        --arg pcov "$(grep -m1 -E '^PCOV version' "$OUT/raw/pcov" | sed 's/.*=> *//' || true)" \
        --arg composer "$(head -1 "$OUT/raw/composer-v")" \
        --arg node "$(node -v)" --arg npm "$(npm -v)" \
        '{image_id: $image, php: $php, pcov: (if $pcov == "" then null else $pcov end), composer: $composer, node: $node, npm: $npm}')"
}

step_resolve() {
    run_metric composer-update php_in composer update --no-interaction --prefer-dist --no-progress
    record resolution.composer_update "composer update --no-interaction --prefer-dist --no-progress" null
    [[ $DRY_RUN == 1 ]] && return 0
    php_in composer show --format=json > "$OUT/raw/composer-show.json"
    fragment resolution.observed_at "\"$(date -u +%Y-%m-%dT%H:%M:%SZ)\""
    fragment resolution.lock_sha256 "\"$(sha256sum "$WT/composer.lock" | cut -d' ' -f1)\""
    fragment resolution.packages "$(jq '[.installed[] | select(.name | IN("laravel/framework","orchestra/testbench","pestphp/pest","pestphp/pest-plugin-mutate","phpstan/phpstan","larastan/larastan","rector/rector","nikic/php-parser","phpunit/phpunit")) | {(.name): .version}] | add' "$OUT/raw/composer-show.json")"
}

step_tests() {
    run_metric pest-tests php_in php -d memory_limit=1G vendor/bin/pest --log-junit var/p00-baseline/raw/junit.xml
    local result=null
    if [[ $DRY_RUN != 1 && -s "$OUT/raw/junit.xml" ]]; then
        result=$(php_in php -r '$x = simplexml_load_file("var/p00-baseline/raw/junit.xml"); $s = $x->testsuite[0];
            echo json_encode(["tests" => (int) $s["tests"], "failures" => (int) $s["failures"], "errors" => (int) $s["errors"], "skipped" => (int) $s["skipped"]]);')
        result=$(jq --argjson failed "$(grep -oE '(FAILED|⨯) +[^ ].*' "$OUT/raw/pest-tests" | head -3 | jq -R . | jq -s .)" '. + {first_failed: $failed}' <<< "$result")
    fi
    record php.tests "php -d memory_limit=1G vendor/bin/pest --log-junit <raw>/junit.xml" "$result"
}

step_types() {
    run_metric pest-types php_in vendor/bin/pest --type-coverage --min=0
    local pct=null
    [[ $DRY_RUN != 1 ]] && pct=$(grep -oE 'Total: *[0-9]+(\.[0-9]+)?' "$OUT/raw/pest-types" | grep -oE '[0-9.]+$' | tail -1 || true)
    record php.type_coverage "vendor/bin/pest --type-coverage --min=0" "${pct:-null}"
}

step_coverage() {
    run_metric pest-coverage php_in php -d memory_limit=1G vendor/bin/pest --coverage-clover var/p00-baseline/raw/clover.xml
    local pct=null
    if [[ $DRY_RUN != 1 && -s "$OUT/raw/clover.xml" ]]; then
        pct=$(php_in php -r '$m = simplexml_load_file("var/p00-baseline/raw/clover.xml")->project->metrics;
            printf("%.2f", 100 * (int) $m["coveredstatements"] / max(1, (int) $m["statements"]));')
    fi
    record php.coverage_lines "php -d memory_limit=1G vendor/bin/pest --coverage-clover <raw>/clover.xml" "$pct"
}

phpstan_run() { # phpstan_run <package> <mode:max|max_strict> <neon>
    local p=$1 mode=$2 neon=$3 raw="phpstan-$1-$2.json"
    local cmd=(vendor/bin/phpstan analyse -c "$neon" "packages/$p/src" --level=10 --no-progress --error-format=json --memory-limit=2G)
    run_metric "$raw" php_in "${cmd[@]}"
    local result='{"status":"dry"}'
    if [[ $DRY_RUN != 1 ]]; then
        # exit 0 = clean, 1 = errors found; anything else or non-JSON output = crash (not "0 errors").
        if [[ $RC -le 1 ]] && jq -e '.totals' "$OUT/raw/$raw" > /dev/null 2>&1; then
            result=$(jq -c '{status: "ok", errors: .totals.errors, file_errors: .totals.file_errors,
                top_identifiers: ([.files[].messages[].identifier // "none"] | group_by(.) | map({identifier: .[0], count: length}) | sort_by(-.count, .identifier) | .[:10])}' "$OUT/raw/$raw")
        else
            result=$(jq -n --arg first "$(grep -m1 -v '^\s*$' "$OUT/raw/$raw" | cut -c1-300)" '{status: "crash", first_line: $first}')
        fi
    fi
    record "php.phpstan.$p.$mode" "${cmd[*]}" "$result"
}

step_phpstan() {
    local dist="$PLAN/artifacts/P00/phpstan"
    [[ $DRY_RUN == 1 ]] || { cp "$dist/level-max.neon.dist" "$WT/phpstan-p00.neon"; cp "$dist/level-max-strict.neon.dist" "$WT/phpstan-p00-strict.neon"; }
    for p in "${PACKAGES[@]}"; do phpstan_run "$p" max phpstan-p00.neon; done
    run_metric strict-require php_in composer require --dev --no-interaction phpstan/phpstan-strict-rules:^2.0
    for p in "${PACKAGES[@]}"; do phpstan_run "$p" max_strict phpstan-p00-strict.neon; done
}

step_infection() {
    run_metric infection-install php_in composer install -d tools/quality --prefer-dist --no-interaction --no-progress
    run_metric infection-run php_in bash -c 'cd tools/quality && mkdir -p var && composer exec infection -- run --configuration=infection.json5 --only-covered --min-msi=0 --no-progress'
    local first=null
    [[ $DRY_RUN != 1 ]] && first=$(grep -m1 -iE 'error|exception|not supported|invalid|unknown' "$OUT/raw/infection-run" | cut -c1-300 | jq -R . || echo null)
    record php.infection_as_configured "cd tools/quality && composer exec infection -- run --configuration=infection.json5 --only-covered --min-msi=0 --no-progress" "{\"first_error_line\": ${first:-null}}"
}

step_mutation() {
    local started=$SECONDS scope=full zones='[]'
    for zone in "${ZONES[@]}"; do
        local remaining=$((MUTATION_BUDGET_S - (SECONDS - started)))
        if (( remaining <= 0 )); then scope=reduced; zones=$(jq -c --arg z "$zone" '. + [{zone: $z, status: "skipped-budget"}]' <<< "$zones"); continue; fi
        run_metric "mutate-${zone//\\/_}" php_in timeout "$remaining" vendor/bin/pest --mutate --everything --covered-only --parallel "--class=$zone"
        local score=null status=ok
        if [[ $DRY_RUN != 1 ]]; then
            score=$(grep -oE 'Score: *[0-9]+(\.[0-9]+)?' "$OUT/raw/mutate-${zone//\\/_}" | grep -oE '[0-9.]+$' | tail -1 || true)
            [[ $RC == 124 ]] && { status=timeout; scope=reduced; }
        fi
        zones=$(jq -c --arg z "$zone" --arg s "$status" --argjson rc "$RC" --argjson d "$DURATION" --argjson score "${score:-null}" \
            '. + [{zone: $z, status: $s, exit_code: $rc, duration_s: $d, msi: $score}]' <<< "$zones")
    done
    fragment php.mutation "$(jq -n --arg scope "$scope" --argjson zones "$zones" --argjson budget "$MUTATION_BUDGET_S" \
        '{method: "pest --mutate --everything --covered-only --parallel --class=<zone>", budget_s: $budget, scope: $scope, zones: $zones}')"
}

step_js() {
    RC=0; DURATION=0
    run_metric npm-install npm --prefix "$WT/clients" install --no-audit --no-fund
    record js_install "npm --prefix clients install --no-audit --no-fund" null
    for w in "${WORKSPACES[@]}"; do
        local result='{}'
        for script in typecheck test build; do
            run_metric "npm-$w-$script" npm --prefix "$WT/clients" run "$script" -w "$w" --if-present
            result=$(jq -c --arg s "$script" --argjson rc "$RC" --argjson d "$DURATION" '. + {($s): {exit_code: $rc, duration_s: $d}}' <<< "$result")
        done
        local dist=null gzip_entry=null
        if [[ $DRY_RUN != 1 && -d "$WT/clients/$w/dist" ]]; then
            dist=$(du -sb "$WT/clients/$w/dist" | cut -f1)
            local entry; entry=$(jq -r '.module // .main // empty' "$WT/clients/$w/package.json")
            [[ -n $entry && -f "$WT/clients/$w/$entry" ]] && gzip_entry=$(gzip -c "$WT/clients/$w/$entry" | wc -c)
        fi
        fragment "js.$w" "$(jq -c --argjson dist "$dist" --argjson gz "$gzip_entry" '. + {dist_bytes: $dist, entry_gzip_bytes: $gz}' <<< "$result")"
    done
}

step_size() {
    for p in "${PACKAGES[@]}"; do
        local files lines
        files=$(git -C "$WT" ls-files "packages/$p/src/*.php" | wc -l)
        lines=$(git -C "$WT" ls-files -z "packages/$p/src/*.php" | (cd "$WT" && xargs -0 -r cat) | wc -l)
        fragment "size.$p" "{\"files\": $files, \"lines\": $lines}"
    done
    for w in "${WORKSPACES[@]}"; do
        local files
        files=$(git -C "$WT" ls-files "clients/$w/src/*.ts" "clients/$w/src/*.tsx" "clients/$w/src/*.vue" | wc -l)
        fragment "size.clients_$w" "{\"files\": $files}"
    done
}

# F01 (findings/01-repo-baseline.md, @18fdea8) — drift is any measured value that differs.
F01_SIZE='{"core":[342,26855],"delivery":[27,3117],"attachments":[8,906],"presence":[5,442],"search":[4,330],"push":[1,16],"forum":[136,11332],"poll":[9,1205],"voice":[5,559]}'

assemble() {
    local json="$PLAN/findings/P00/baseline.json"
    mkdir -p "$PLAN/findings/P00"
    jq -s -S --arg commit "$(git -C "$WT" rev-parse HEAD)" --arg at "$(date -u +%Y-%m-%dT%H:%M:%SZ)" --argjson f01 "$F01_SIZE" '
        (reduce .[] as $f ({}; setpath($f.path; $f.value))) as $b
        | $b + {commit: $commit, observed_at: $at,
            drift: [ $f01 | to_entries[] | . as $e
                     | ($b.size[$e.key] // {}) as $m
                     | select($m.files != $e.value[0] or $m.lines != $e.value[1])
                     | {metric: ("size." + $e.key), f01: {files: $e.value[0], lines: $e.value[1]}, measured: $m} ]}' \
        "$OUT"/metrics/*.json > "$json"
    render_md "$json" > "$PLAN/findings/P00/baseline.md"
}

render_md() {
    jq -r '
      def cmdrow(name; m): if m == null then "| \(name) | not-run | — | — |" else "| \(name) | \(m.result | tojson) | \(m.exit_code) | `\(m.command)` |" end;
      "# P00.1 — Baseline @ `\(.commit)`\n",
      "Observed: \(.observed_at) · image `\(.environment.image_id)` · \(.environment.php) · pcov \(.environment.pcov) · \(.environment.composer) · node \(.environment.node) / npm \(.environment.npm)\n",
      "Resolution: composer.lock sha256 `\(.resolution.lock_sha256)`; packages: \((.resolution.packages // {}) | to_entries | map("`\(.key)` \(.value)") | join(", "))\n",
      "## PHP\n", "| Metric | Result | Exit | Reproduce |", "|:--|:--|--:|:--|",
      cmdrow("tests"; .php.tests), cmdrow("type coverage %"; .php.type_coverage), cmdrow("coverage lines %"; .php.coverage_lines),
      cmdrow("infection as-configured"; .php.infection_as_configured),
      ((.php.phpstan // {}) | to_entries[] | .key as $p | .value | to_entries[] | cmdrow("phpstan \($p) \(.key)"; .value)),
      "\n## Mutation (Pest-native, scope: \(.php.mutation.scope // "not-run"))\n", "| Zone | Status | MSI | Exit | Duration s |", "|:--|:--|--:|--:|--:|",
      ((.php.mutation.zones // [])[] | "| `\(.zone)` | \(.status) | \(.msi) | \(.exit_code) | \(.duration_s) |"),
      "\nReproduce: `\(.php.mutation.method // "—")`\n",
      "## JS (`npm --prefix clients run <script> -w <workspace> --if-present`)\n", "| Workspace | typecheck | test | build | dist bytes | entry gzip |", "|:--|--:|--:|--:|--:|--:|",
      ((.js // {}) | to_entries[] | "| \(.key) | \(.value.typecheck.exit_code) | \(.value.test.exit_code) | \(.value.build.exit_code) | \(.value.dist_bytes) | \(.value.entry_gzip_bytes) |"),
      "\n## Size (`git ls-files packages/<p>/src/*.php | xargs cat | wc -l`)\n", "| Package | Files | Lines |", "|:--|--:|--:|",
      ((.size // {}) | to_entries[] | select(.key | startswith("clients_") | not) | "| \(.key) | \(.value.files) | \(.value.lines) |"),
      "\n## Drift vs F01\n",
      (if (.drift | length) == 0 then "Нет расхождений по размерам с F01 (`findings/01-repo-baseline.md`)." else (.drift[] | "- `\(.metric)`: F01 \(.f01 | tojson) → measured \(.measured | tojson)") end),
      "\n## Limits\n",
      ([ ((.php.phpstan // {}) | to_entries[] | .key as $p | .value | to_entries[] | select(.value.result.status == "crash") | "- phpstan \($p) \(.key): crash — \(.value.result.first_line)"),
         ((.php.mutation.zones // [])[] | select(.status != "ok") | "- mutation `\(.zone)`: \(.status)"),
         (if (.php.infection_as_configured.exit_code // 0) != 0 then "- infection as-configured: exit \(.php.infection_as_configured.exit_code) — \(.php.infection_as_configured.result.first_error_line)" else empty end),
         "- coverage lines — только `packages/core/src` (`phpunit.xml` `<source>`); СУБД — только SQLite in-memory (PostgreSQL/MySQL — PLAN2.P01.4); performance suite не запускается (PLAN3.P11)." ] | join("\n"))
    ' "$1"
}

wants env && step_env
wants resolve && step_resolve
wants tests && step_tests
wants types && step_types
wants coverage && step_coverage
wants phpstan && step_phpstan
wants infection && step_infection
wants mutation && step_mutation
wants js && step_js
wants size && step_size
[[ $DRY_RUN == 1 ]] || assemble
