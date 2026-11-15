#!/usr/bin/env bash
# Source from repository root; owns and cleans up only its disposable test resources.
DB_PREFLIGHT_REL="${BASH_SOURCE[0]%/*}/db-preflight.php"
DB_PREFLIGHT_REL="${DB_PREFLIGHT_REL#./}"
DB_REPO_ROOT="$PWD"
PHP84_IMAGE=${PHP84_IMAGE:-chatom-test-php84}
PHP85_IMAGE=${PHP85_IMAGE:-chatom-test-php85}
PG_IMAGE=${PG_IMAGE:-postgres:18}
MYSQL_IMAGE=${MYSQL_IMAGE:-mysql:9.7}
DB_OWN_IDS=()
DB_OWN_IDS_FILE=''
DB_NETWORK_ID=''
DB_ENGINES_STARTED=()
declare -A DB_ENGINE_IDS=()
# Optional speed knobs for disposable databases: DB_FAST=1 disables durability; DB_TMPFS=1 keeps data in RAM.
# DB_TMPFS defaults to DB_FAST; DB_FAST=0 DB_TMPFS=1 keeps server durability defaults with data in RAM.
DB_FAST=${DB_FAST:-0}
DB_TMPFS=${DB_TMPFS:-$DB_FAST}
# DB_KEEP=1 reuses long-lived containers (`chatom-keep-<engine>` on network `chatom-keep`) and leaves them running;
# `scripts/t --stop` removes them.
DB_KEEP=${DB_KEEP:-0}

db_cleanup() {
    local own
    local -A removed=()
    if [[ -n "$DB_OWN_IDS_FILE" && -f "$DB_OWN_IDS_FILE" ]]; then
        while IFS= read -r own; do [[ -z "$own" ]] || DB_OWN_IDS+=("$own"); done < "$DB_OWN_IDS_FILE"
    fi
    for own in "${DB_OWN_IDS[@]}"; do
        [[ -z "${removed[$own]:-}" ]] || continue
        removed[$own]=1
        if [[ "$DB_KEEP" != 1 && "$own" == "${DB_ENGINE_IDS[mysql]:-}" ]]; then
            # A rootless daemon may be unable to signal mysqld's subordinate UID; its own authenticated shutdown
            # exits cleanly before container removal. Only this run's disposable MySQL ID reaches this branch.
            docker exec -e MYSQL_PWD=design_root "$own" mysqladmin --connect-timeout=5 -h 127.0.0.1 -uroot shutdown >/dev/null 2>&1 || true
        fi
        docker rm -fv "$own" >/dev/null 2>&1 || printf 'Could not remove owned test container: %s\n' "$own" >&2
    done
    if [[ -n "$DB_OWN_IDS_FILE" ]]; then rm -f "$DB_OWN_IDS_FILE"; fi
    DB_OWN_IDS_FILE=''
    DB_OWN_IDS=()
    DB_ENGINES_STARTED=()
    DB_ENGINE_IDS=()
    if [[ -n "$DB_NETWORK_ID" && "$DB_KEEP" != 1 ]]; then docker network rm "$DB_NETWORK_ID" >/dev/null 2>&1 || true; fi
    DB_NETWORK_ID=''
}

_db_register_owned() {
    DB_OWN_IDS+=("$1")
    # PHP runners execute in the streaming pipeline's subshell. The parent EXIT cleanup must retain their IDs too.
    if [[ -n "$DB_OWN_IDS_FILE" ]]; then printf '%s\n' "$1" >> "$DB_OWN_IDS_FILE"; fi
}

# db_setup [engine...] — own network plus the requested engines (pgsql, mysql); default DB_ENGINES or both.
# DB_PARALLEL=N also creates N per-worker databases for `pest --parallel --processes=N` (see TestDatabaseGuard).
db_setup() {
    [[ -z "$DB_NETWORK_ID" ]] || return 1
    local run engine
    DB_OWN_IDS_FILE=$(mktemp "${TMPDIR:-/tmp}/chatom-db-owned-XXXXXXXX") || return
    run="$(date +%s)_$$_${RANDOM}"
    TEST_NETWORK="chatom-round2-${run//_/-}"
    export DB_DATABASE="chatom_${run}_test" DB_USERNAME=chatom DB_PASSWORD=design_test
    if [[ "$DB_KEEP" == 1 ]]; then
        TEST_NETWORK=chatom-keep
        export DB_DATABASE=chatom_keep_test
        DB_NETWORK_ID=$(docker network inspect --format '{{.Id}}' "$TEST_NETWORK" 2>/dev/null) \
            || DB_NETWORK_ID=$(docker network create --driver bridge "$TEST_NETWORK" 2>/dev/null) \
            || DB_NETWORK_ID=$(docker network inspect --format '{{.Id}}' "$TEST_NETWORK") || return
    else
        DB_NETWORK_ID=$(docker network create --driver bridge "$TEST_NETWORK") || return
    fi
    DB_ENGINES_STARTED=()
    local engines=("$@")
    [[ ${#engines[@]} -gt 0 ]] || read -r -a engines <<< "${DB_ENGINES:-pgsql mysql}"
    for engine in "${engines[@]}"; do
        _db_start "$engine" || return
    done
    for engine in "${engines[@]}"; do
        _db_wait "$engine" || return
    done
    if [[ "${DB_FORUM_PROFILE:-0}" == 1 ]]; then
        [[ -n "${DB_ENGINE_IDS[pgsql]:-}" && "${DB_PARALLEL:-0}" == 0 ]] || { printf 'forum_testing profile requires isolated serial PostgreSQL\n' >&2; return 1; }
        export CHATOM_TEST_FORUM_CONNECTION=forum_testing CHATOM_TEST_FORUM_DATABASE="${DB_DATABASE%_test}_forum_test"
        docker exec "${DB_ENGINE_IDS[pgsql]}" psql -q -U "$DB_USERNAME" -d "$DB_DATABASE" -c "CREATE DATABASE \"$CHATOM_TEST_FORUM_DATABASE\"" >/dev/null || return
    fi
    if [[ -n "${DB_ENGINE_IDS[mysql]:-}" ]]; then
        # Parallel test processes create `<database>_test_<token>` databases next to the owned one.
        docker exec "${DB_ENGINE_IDS[mysql]}" mysql -h 127.0.0.1 -uroot -pdesign_root -e \
            "GRANT ALL PRIVILEGES ON \`${DB_DATABASE//_/\\_}\\_test\\_%\`.* TO '${DB_USERNAME}'@'%'" 2>/dev/null || return
    fi
    printf 'Own network ID: %s; own container IDs: %s\n' "$DB_NETWORK_ID" "${DB_OWN_IDS[*]}"
}

_db_start() {
    local engine="$1" own name=()
    [[ " ${DB_ENGINES_STARTED[*]:-} " != *" $engine "* ]] || return 0
    if [[ "$DB_KEEP" == 1 ]]; then
        own=$(docker ps -q --filter "name=^chatom-keep-$engine\$") || return
        if [[ -n "$own" ]]; then
            DB_ENGINES_STARTED+=("$engine")
            DB_ENGINE_IDS[$engine]="$own"
            return 0
        fi
        docker container remove -f -v "chatom-keep-$engine" >/dev/null 2>&1 || true
        name=(--name "chatom-keep-$engine" --label "chatom-keep=$engine")
    fi
    case "$engine" in
        pgsql)
            local pg_tmpfs=() pg_args=() pg_image_tag="${PG_IMAGE%%@*}" pg_tmpfs_path=/var/lib/postgresql/data
            if [[ "$DB_TMPFS" == 1 ]]; then
                pg_image_tag="${pg_image_tag##*/}"
                if [[ "$pg_image_tag" == *:* ]]; then
                    pg_image_tag="${pg_image_tag##*:}"
                else
                    pg_image_tag=""
                fi
                # PostgreSQL 18+ uses PGDATA beneath a versioned directory in this parent mount.
                if [[ "$pg_image_tag" =~ ^([0-9]+)([.-]|$) ]] && ((10#${BASH_REMATCH[1]} >= 18)); then
                    pg_tmpfs_path=/var/lib/postgresql
                fi
                pg_tmpfs=(--tmpfs "$pg_tmpfs_path:rw,mode=1777")
            fi
            if [[ "$DB_FAST" == 1 ]]; then
                pg_args=(-c fsync=off -c synchronous_commit=off -c full_page_writes=off)
            fi
            own=$(docker run -d "${name[@]}" --network "$DB_NETWORK_ID" --network-alias postgres "${pg_tmpfs[@]}" \
                -e POSTGRES_DB="$DB_DATABASE" -e POSTGRES_USER="$DB_USERNAME" -e POSTGRES_PASSWORD="$DB_PASSWORD" \
                --health-cmd='pg_isready -U "$POSTGRES_USER" -d "$POSTGRES_DB"' \
                --health-interval=1s --health-timeout=3s --health-retries=90 "$PG_IMAGE" "${pg_args[@]}") || return
            ;;
        mysql)
            local mysql_tmpfs=() mysql_args=()
            if [[ "$DB_TMPFS" == 1 ]]; then
                mysql_tmpfs=(--tmpfs /var/lib/mysql:rw,mode=1777)
            fi
            if [[ "$DB_FAST" == 1 ]]; then
                mysql_args=(--innodb-flush-log-at-trx-commit=0 --sync-binlog=0 --skip-log-bin --innodb-doublewrite=0)
            fi
            own=$(docker run -d "${name[@]}" --network "$DB_NETWORK_ID" --network-alias mysql "${mysql_tmpfs[@]}" \
                -e MYSQL_DATABASE="$DB_DATABASE" -e MYSQL_USER="$DB_USERNAME" -e MYSQL_PASSWORD="$DB_PASSWORD" -e MYSQL_ROOT_PASSWORD=design_root \
                --health-cmd='mysqladmin ping -h 127.0.0.1 -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" --silent' \
                --health-interval=1s --health-timeout=3s --health-retries=90 "$MYSQL_IMAGE" --log-bin-trust-function-creators=1 "${mysql_args[@]}") || return
            ;;
        *) return 1 ;;
    esac
    [[ "$DB_KEEP" == 1 ]] || _db_register_owned "$own"
    DB_ENGINES_STARTED+=("$engine")
    DB_ENGINE_IDS[$engine]="$own"
}

_db_startup_failure() {
    printf 'Database startup failed: engine=%s container=%s state=%s\n' "$1" "$2" "$3" >&2
    # Setup failures precede the suite's server-log capture; print before the owning EXIT cleanup removes it.
    docker logs "$2" >&2 || true
    return 1
}

_db_wait() {
    local engine="$1" own="${DB_ENGINE_IDS[$1]:-}" state i n
    [[ -n "$own" ]] || return 1
    for ((i=0;i<120;i++)); do
        state=$(docker inspect --format '{{if or (eq .State.Status "exited") (eq .State.Status "dead")}}{{.State.Status}}{{else}}{{.State.Health.Status}}{{end}}' "$own") || { _db_startup_failure "$engine" "$own" inspect-failed; return 1; }
        [[ "$state" != unhealthy && "$state" != exited && "$state" != dead ]] || { _db_startup_failure "$engine" "$own" "$state"; return 1; }
        [[ "$state" != healthy ]] || break
        sleep 1
    done
    [[ "$state" == healthy ]] || { _db_startup_failure "$engine" "$own" "$state"; return 1; }
    # Databases for parallel workers: TEST_TOKEN 1..N selects `<database>_<token>`.
    for ((n=1;n<=${DB_PARALLEL:-0};n++)); do
        case "$engine" in
            pgsql) docker exec "$own" psql -q -U "$DB_USERNAME" -d "$DB_DATABASE" -tc "SELECT 1 FROM pg_database WHERE datname='${DB_DATABASE%_test}_w${n}_test'" | grep -q 1 \
                || docker exec "$own" psql -q -U "$DB_USERNAME" -d "$DB_DATABASE" -c "CREATE DATABASE \"${DB_DATABASE%_test}_w${n}_test\"" >/dev/null || return ;;
            mysql)
                local worker_database="${DB_DATABASE%_test}_w${n}_test"
                docker exec -e MYSQL_PWD=design_root "$own" mysql -h 127.0.0.1 -uroot -e "CREATE DATABASE IF NOT EXISTS \`$worker_database\`; GRANT ALL ON \`$worker_database\`.* TO '$DB_USERNAME'@'%'; GRANT ALL ON \`${worker_database//_/\\_}\\_test\\_%\`.* TO '$DB_USERNAME'@'%'" || return
                ;;
        esac
    done
}

db_use() {
    # An engine that db_setup was not asked to start comes up on first use.
    if [[ " ${DB_ENGINES_STARTED[*]:-} " != *" $1 "* ]]; then
        _db_start "$1" && _db_wait "$1" || return
    fi
    export DB_CONNECTION="$1"
    case "$1" in
        pgsql) export DB_HOST=postgres DB_PORT=5432 ;;
        mysql) export DB_HOST=mysql DB_PORT=3306 ;;
        *) return 1 ;;
    esac
    if (( ${DB_PARALLEL:-0} > 0 )); then export CHATOM_TEST_DB_PER_PROCESS=1; else unset CHATOM_TEST_DB_PER_PROCESS; fi
}

# The runner image is built from tools/testing/php on first use, so a fresh host (or one whose Docker storage was
# reset) runs the server engines without a manual step. PHP84 and PHP85 differ only in the PHP_VERSION build argument.
_db_image() {
    local image="$1" version
    docker image inspect "$image" >/dev/null 2>&1 && return
    case "$image" in
        "$PHP85_IMAGE") version=8.5 ;;
        *) version=8.4 ;;
    esac
    printf 'Building %s (PHP %s) from tools/testing/php, once per host...\n' "$image" "$version" >&2
    docker build -q --build-arg PHP_VERSION="$version" -t "$image" "$DB_REPO_ROOT/tools/testing/php" >/dev/null
}

_db_php() {
    local image="$1" own result security_options runner_user start_status=0
    shift
    [[ -n "$DB_NETWORK_ID" && -n "${DB_CONNECTION:-}" ]] || return 1
    _db_image "$image" || return
    security_options=$(docker info --format '{{json .SecurityOptions}}') || return
    runner_user="$(id -u):$(id -g)"
    # In a rootless daemon container root maps to the invoking host user. Other container UIDs map to
    # subordinate host UIDs and cannot write the mounted repository's PHPUnit reports or Pest worker files.
    if [[ "$security_options" == *'"name=rootless"'* ]]; then runner_user=0:0; fi
    # All Docker options precede image. Preflight and suite share one container env.
    own=$(docker create --network "$DB_NETWORK_ID" -v "$DB_REPO_ROOT:/app" -w "/app${PWD#"$DB_REPO_ROOT"}" \
        -u "$runner_user" -e APP_ENV=testing -e COMPOSER_HOME=/tmp/composer -e npm_config_cache=/tmp/chatom-npm-cache \
        -e DB_CONNECTION -e DB_HOST -e DB_PORT -e DB_DATABASE -e DB_USERNAME -e DB_PASSWORD \
        -e CI -e CHATOM_GOLDEN_UPDATE -e CHATOM_RELOCATION_CAPTURE -e CHATOM_TEST_DB_PER_PROCESS \
        -e AUTH_MODEL -e CHATOM_PROOF_REPORT -e CHATOM_PROOF_OBSERVATIONS -e BENCH_EXPLAIN_CATALOG -e CHATOM_TEST_FORUM_CONNECTION -e CHATOM_TEST_FORUM_DATABASE \
        --entrypoint bash "$image" -c 'php "$1" || exit; shift; exec "$@"' \
        bash "/app/$DB_PREFLIGHT_REL" "$@") || return
    _db_register_owned "$own"
    docker start -a "$own" || start_status=$?
    result=$(docker inspect --format '{{.State.ExitCode}}' "$own") || return
    if (( result == 0 && start_status != 0 )); then return "$start_status"; fi
    return "$result"
}
PHP84() { _db_php "$PHP84_IMAGE" "$@"; }
PHP85() { _db_php "$PHP85_IMAGE" "$@"; }
