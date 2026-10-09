#!/usr/bin/env bash
# Source from repository root; owns and cleans up only its disposable test resources.
DB_PREFLIGHT_REL="${BASH_SOURCE[0]%/*}/db-preflight.php"
DB_PREFLIGHT_REL="${DB_PREFLIGHT_REL#./}"
DB_REPO_ROOT="$PWD"
PHP84_IMAGE=${PHP84_IMAGE:-chatom-test-php84}
PHP85_IMAGE=${PHP85_IMAGE:-chatom-test-php85}
PG_IMAGE=${PG_IMAGE:-postgres:17}
MYSQL_IMAGE=${MYSQL_IMAGE:-mysql:8.4}
DB_OWN_IDS=()
DB_NETWORK_ID=''
# Optional speed knob for disposable databases: data in tmpfs and no fsync; behavior under test is unchanged.
DB_FAST=${DB_FAST:-0}

db_cleanup() {
    local own
    for own in "${DB_OWN_IDS[@]}"; do docker rm -fv "$own" >/dev/null || return; done
    DB_OWN_IDS=()
    if [[ -n "$DB_NETWORK_ID" ]]; then docker network rm "$DB_NETWORK_ID" >/dev/null || return; fi
    DB_NETWORK_ID=''
}

db_setup() {
    [[ -z "$DB_NETWORK_ID" ]] || return 1
    local run own state i
    run="$(date +%s)_$$_${RANDOM}"
    TEST_NETWORK="chatom-round2-${run//_/-}"
    export DB_DATABASE="chatom_${run}_test" DB_USERNAME=chatom DB_PASSWORD=design_test
    DB_NETWORK_ID=$(docker network create --driver bridge "$TEST_NETWORK") || return
    local pg_fast=() pg_args=() mysql_fast=() mysql_args=()
    if [[ "$DB_FAST" == 1 ]]; then
        pg_fast=(--tmpfs /var/lib/postgresql/data:rw,mode=1777)
        pg_args=(-c fsync=off -c synchronous_commit=off -c full_page_writes=off)
        mysql_fast=(--tmpfs /var/lib/mysql:rw,mode=1777)
        mysql_args=(--innodb-flush-log-at-trx-commit=0 --sync-binlog=0 --skip-log-bin --innodb-doublewrite=0)
    fi
    own=$(docker run -d --network "$DB_NETWORK_ID" --network-alias postgres "${pg_fast[@]}" \
        -e POSTGRES_DB="$DB_DATABASE" -e POSTGRES_USER="$DB_USERNAME" -e POSTGRES_PASSWORD="$DB_PASSWORD" \
        --health-cmd='pg_isready -U "$POSTGRES_USER" -d "$POSTGRES_DB"' \
        --health-interval=1s --health-timeout=3s --health-retries=90 "$PG_IMAGE" "${pg_args[@]}") || return
    DB_OWN_IDS+=("$own")
    own=$(docker run -d --network "$DB_NETWORK_ID" --network-alias mysql "${mysql_fast[@]}" \
        -e MYSQL_DATABASE="$DB_DATABASE" -e MYSQL_USER="$DB_USERNAME" -e MYSQL_PASSWORD="$DB_PASSWORD" -e MYSQL_ROOT_PASSWORD=design_root \
        --health-cmd='mysqladmin ping -h 127.0.0.1 -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" --silent' \
        --health-interval=1s --health-timeout=3s --health-retries=90 "$MYSQL_IMAGE" --log-bin-trust-function-creators=1 "${mysql_args[@]}") || return
    DB_OWN_IDS+=("$own")
    for own in "${DB_OWN_IDS[@]}"; do
        for ((i=0;i<120;i++)); do
            state=$(docker inspect --format '{{.State.Health.Status}}' "$own") || return
            [[ "$state" != unhealthy ]] || return 1
            [[ "$state" != healthy ]] || break
            sleep 1
        done
        [[ "$state" == healthy ]] || return 1
    done
    printf 'Own network ID: %s; own container IDs: %s\n' "$DB_NETWORK_ID" "${DB_OWN_IDS[*]}"
}

db_use() {
    export DB_CONNECTION="$1"
    case "$1" in
        pgsql) export DB_HOST=postgres DB_PORT=5432 ;;
        mysql) export DB_HOST=mysql DB_PORT=3306 ;;
        *) return 1 ;;
    esac
}

_db_php() {
    local image="$1" own result
    shift
    [[ -n "$DB_NETWORK_ID" && -n "${DB_CONNECTION:-}" ]] || return 1
    # All Docker options precede image. Preflight and suite share one container env.
    own=$(docker create --network "$DB_NETWORK_ID" -v "$DB_REPO_ROOT:/app" -w "/app${PWD#"$DB_REPO_ROOT"}" \
        -u "$(id -u):$(id -g)" -e APP_ENV=testing -e COMPOSER_HOME=/tmp/composer \
        -e DB_CONNECTION -e DB_HOST -e DB_PORT -e DB_DATABASE -e DB_USERNAME -e DB_PASSWORD \
        -e CI -e CHATOM_GOLDEN_UPDATE \
        --entrypoint bash "$image" -c 'php "$1" || exit; shift; exec "$@"' \
        bash "/app/$DB_PREFLIGHT_REL" "$@") || return
    DB_OWN_IDS+=("$own")
    docker start -a "$own"
    result=$(docker inspect --format '{{.State.ExitCode}}' "$own") || return
    return "$result"
}
PHP84() { _db_php "$PHP84_IMAGE" "$@"; }
PHP85() { _db_php "$PHP85_IMAGE" "$@"; }
