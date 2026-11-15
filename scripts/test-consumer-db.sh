#!/usr/bin/env bash
# Ephemeral PostgreSQL or MySQL for one packed consumer lifecycle row.
#
#   scripts/test-consumer-db.sh <pgsql|mysql> --row <row-id>
#   scripts/test-consumer-db.sh --check-identity <pgsql|mysql>
#
# The container, network and sentinel belong to this process. Credentials stay in the
# child environment and are never written to receipts or logs. Cleanup removes only the
# ids this run recorded. CONSUMER_DB_WRAPPER=1 is not ownership: the sentinel, container
# identity, ownership label, mapped port and database name must all name this container.
# This script does not source scripts/db-test-env.sh.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CONSUMER_DB_PGSQL_IMAGE="${CONSUMER_DB_PGSQL_IMAGE:-postgres:18}"
CONSUMER_DB_MYSQL_IMAGE="${CONSUMER_DB_MYSQL_IMAGE:-mysql:9.7}"
CONSUMER_DB_CONTAINER="${CONSUMER_DB_CONTAINER:-}"
CONSUMER_DB_NETWORK="${CONSUMER_DB_NETWORK:-}"
CONSUMER_DB_SENTINEL="${CONSUMER_DB_SENTINEL:-}"

consumer_db_docker() {
  if [[ -n "${CONSUMER_DB_DOCKER_BIN:-}" ]]; then
    "$CONSUMER_DB_DOCKER_BIN" "$@"
    return
  fi
  local config quoted
  config="${CONSUMER_DB_DOCKER_CONFIG:-${TMPDIR:-/tmp}/chatom-consumer-docker-config}"
  mkdir -p "$config"
  [[ -f "$config/config.json" ]] || printf '{}\n' > "$config/config.json"
  printf -v quoted '%q ' "$@"
  sg docker -c "DOCKER_CONFIG=$(printf '%q' "$config") docker ${quoted}"
}

consumer_db_assert_name() {
  local name="$1"
  [[ "$name" =~ ^[a-z][a-z0-9_]*_test$ ]]
}

consumer_db_require_connection() {
  local engine="$1"
  if [[ "${DB_CONNECTION:-}" != "$engine" ]]; then
    printf 'refusing to fall back: %s row has DB_CONNECTION=%s\n' "$engine" "${DB_CONNECTION:-unset}" >&2
    return 1
  fi
  if ! consumer_db_assert_name "${DB_DATABASE:-}"; then
    printf 'refusing non-test database\n' >&2
    return 1
  fi
  if [[ "${DB_HOST:-}" != "127.0.0.1" && "${DB_HOST:-}" != "localhost" ]]; then
    printf 'refusing non-loopback database host\n' >&2
    return 1
  fi
  if ! [[ "${DB_PORT:-}" =~ ^[0-9]+$ ]]; then
    printf 'refusing unset database port\n' >&2
    return 1
  fi
  consumer_db_assert_owned "$engine"
}

consumer_db_field() {
  php -r '
    $wanted = $argv[2];
    if (!is_file($argv[1])) { fwrite(STDERR, "ownership sentinel missing\n"); exit(1); }
    foreach (file($argv[1], FILE_IGNORE_NEW_LINES) as $line) {
      $pos = strpos($line, "=");
      if ($pos === false) { continue; }
      if (substr($line, 0, $pos) === $wanted) { echo substr($line, $pos + 1); exit(0); }
    }
    fwrite(STDERR, "ownership sentinel missing ".$wanted."\n");
    exit(1);
  ' "$1" "$2"
}

consumer_db_subnet() {
  php -r '
    $hash = hash("sha256", $argv[1]);
    $second = 200 + (hexdec(substr($hash, 0, 2)) % 50);
    $third = hexdec(substr($hash, 2, 2)) % 250;
    echo "10.$second.$third.0/24";
  ' "$1"
}

consumer_db_write_sentinel() {
  local engine="$1" port="$2" database="$3"
  printf 'container=%s\nnetwork=%s\nengine=%s\nhost=%s\nport=%s\ndatabase=%s\nlabel=%s\n' \
    "$CONSUMER_DB_CONTAINER" "$CONSUMER_DB_NETWORK" "$engine" "127.0.0.1" "$port" "$database" "chatom.consumer-db=1" \
    > "$CONSUMER_DB_SENTINEL"
}

consumer_db_assert_owned() {
  local engine="$1"
  local sentinel="${CONSUMER_DB_SENTINEL:-}" container="${CONSUMER_DB_CONTAINER:-}" network="${CONSUMER_DB_NETWORK:-}"
  if [[ ! -f "$sentinel" ]]; then
    printf 'refusing database without an ownership sentinel\n' >&2
    return 1
  fi
  if [[ -z "$container" || -z "$network" ]]; then
    printf 'refusing database without container identity\n' >&2
    return 1
  fi
  local s_container s_network s_engine s_host s_port s_database s_label
  s_container="$(consumer_db_field "$sentinel" container)" || return 1
  s_network="$(consumer_db_field "$sentinel" network)" || return 1
  s_engine="$(consumer_db_field "$sentinel" engine)" || return 1
  s_host="$(consumer_db_field "$sentinel" host)" || return 1
  s_port="$(consumer_db_field "$sentinel" port)" || return 1
  s_database="$(consumer_db_field "$sentinel" database)" || return 1
  s_label="$(consumer_db_field "$sentinel" label)" || return 1
  if [[ "$s_container" != "$container" || "$s_network" != "$network" || "$s_engine" != "$engine" \
      || "$s_host" != "${DB_HOST:-}" || "$s_port" != "${DB_PORT:-}" || "$s_database" != "${DB_DATABASE:-}" \
      || "$s_label" != "chatom.consumer-db=1" ]]; then
    printf 'refusing database ownership mismatch\n' >&2
    return 1
  fi
  local inspect
  if ! inspect="$(consumer_db_docker inspect --format '{{json .}}' "$container")"; then
    printf 'refusing database without container inspect\n' >&2
    return 1
  fi
  php -r '
    require $argv[1];
    try {
      consumerDbAssertOwned($argv[2], $argv[3], $argv[4], $argv[5], $argv[6], $argv[7]);
    } catch (Throwable $error) {
      fwrite(STDERR, $error->getMessage()."\n");
      exit(1);
    }
  ' "$ROOT/scripts/consumer-matrix-rows.php" "$inspect" "$engine" "$container" "$network" "${DB_PORT}" "${DB_DATABASE}"
}

consumer_db_port_from_json() {
  php -r '
    require $argv[1];
    try {
      echo consumerDbHostPort($argv[2]);
    } catch (Throwable $error) {
      fwrite(STDERR, $error->getMessage(), "\n");
      exit(1);
    }
  ' "$ROOT/scripts/consumer-matrix-rows.php" "$1"
}

consumer_db_read_port() {
  local container="$1" private="$2" json
  json="$(consumer_db_docker inspect --format "{{json (index .NetworkSettings.Ports \"${private}/tcp\")}}" "$container")"
  consumer_db_port_from_json "$json"
}

consumer_db_ready_probe() {
  if [[ -n "${CONSUMER_DB_READY_PROBE:-}" ]]; then
    "$CONSUMER_DB_READY_PROBE"
    return
  fi
  local engine="${1:?}" container="${2:?}" database="${3:?}" user="${4:?}"
  if [[ "$1" == "pgsql" ]]; then
    consumer_db_docker exec "$2" pg_isready -h 127.0.0.1 -U "$4" -d "$3" >/dev/null 2>&1
    return
  fi
  # The root password is the container's own env value, passed only as this process's exec argument.
  consumer_db_docker exec "$2" mysqladmin ping -h 127.0.0.1 -uroot -p"$5" --silent >/dev/null 2>&1
}

consumer_db_wait_ready() {
  local attempts="${CONSUMER_DB_READY_ATTEMPTS:-60}" pause="${CONSUMER_DB_READY_SLEEP:-1}" i
  for ((i = 1; i <= attempts; i++)); do
    if consumer_db_ready_probe "$@"; then
      return 0
    fi
    if [[ "$pause" != "0" ]]; then
      sleep "$pause"
    fi
  done
  printf 'isolated database was not ready\n' >&2
  return 1
}

consumer_db_enable_mysql_triggers() {
  local container="${1:?}" password="${2:?}"
  consumer_db_docker exec "$container" mysql -uroot -p"$password" --batch -e "SET GLOBAL log_bin_trust_function_creators = 1"
}

consumer_db_assert_auth() {
  if [[ -n "${CONSUMER_DB_AUTH_PROBE:-}" ]]; then
    "$CONSUMER_DB_AUTH_PROBE"
    return
  fi
  php "$ROOT/scripts/consumer-matrix-rows.php" --db-auth
}

consumer_db_wait_auth() {
  local attempts="${CONSUMER_DB_AUTH_ATTEMPTS:-30}" pause="${CONSUMER_DB_AUTH_SLEEP:-1}" i
  [[ "$attempts" =~ ^[1-9][0-9]*$ ]] || { printf 'invalid authentication attempt limit\n' >&2; return 1; }
  for ((i = 1; i <= attempts; i++)); do
    if consumer_db_assert_auth 2>/dev/null; then
      return 0
    fi
    if ((i < attempts)) && [[ "$pause" != "0" ]]; then
      sleep "$pause"
    fi
  done
  printf 'isolated database authentication failed after %s attempts\n' "$attempts" >&2
  return 1
}

consumer_db_cleanup() {
  local container="${CONSUMER_DB_CONTAINER:-}" network="${CONSUMER_DB_NETWORK:-}" sentinel="${CONSUMER_DB_SENTINEL:-}"
  if [[ -n "$container" ]]; then
    consumer_db_docker rm -f "$container" >/dev/null 2>&1 || true
  fi
  if [[ -n "$network" ]]; then
    consumer_db_docker network rm "$network" >/dev/null 2>&1 || true
  fi
  if [[ -n "$sentinel" && -e "$sentinel" ]]; then
    rm -f "$sentinel"
  fi
  if [[ -z "${CONSUMER_DB_DOCKER_CONFIG:-}" ]]; then
    rm -rf -- "${TMPDIR:-/tmp}/chatom-consumer-docker-config" 2>/dev/null || true
  fi
}

consumer_db_arm_trap() {
  trap 'consumer_db_cleanup; exit 143' INT TERM
  trap consumer_db_cleanup EXIT
}

consumer_db_row_engine() {
  local row="$1"
  php -r '
    $matrix = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
    foreach ($matrix["rows"] as $item) {
      if ($item["id"] === $argv[2]) {
        if (!in_array($item["scenario"] ?? "install", ["install", "forum-lifecycle"], true)
            || !in_array($item["database"] ?? "", ["pgsql", "mysql"], true)
            || ($item["expect"] ?? "") !== "green") {
          fwrite(STDERR, "row is not a supported green server consumer row\n");
          exit(1);
        }
        echo $item["database"];
        exit(0);
      }
    }
    fwrite(STDERR, "unknown server consumer row\n");
    exit(1);
  ' "$ROOT/tests/Consumer/matrix.json" "$row"
}

consumer_db_main() {
  local engine="" row=""
  engine="${1:?usage: test-consumer-db.sh <pgsql|mysql> --row <row-id>}"
  shift
  case "$engine" in
    pgsql|mysql) ;;
    *) printf 'usage: test-consumer-db.sh <pgsql|mysql> --row <row-id>\n' >&2; return 2 ;;
  esac
  while [[ $# -gt 0 ]]; do
    case "$1" in
      --row) row="${2:?--row needs an id}"; shift 2 ;;
      *) printf 'unknown argument %s\n' "$1" >&2; return 2 ;;
    esac
  done
  [[ -n "$row" ]] || { printf 'missing --row\n' >&2; return 2; }
  local expected
  expected="$(consumer_db_row_engine "$row")"
  [[ "$expected" == "$engine" ]] || { printf 'row database does not match wrapper engine\n' >&2; return 1; }

  local run_id private image database user password port
  run_id="chatomcdb$(date +%s)$$"
  database="${engine}_consumer_${run_id}_test"
  # The database name has to match the test-identity grammar and still be unique.
  database="$(php -r 'echo "c".substr(hash("sha256", $argv[1]), 0, 20)."_test";' "$run_id")"
  user="chatom"
  password="$(php -r 'echo bin2hex(random_bytes(16));')"
  if [[ "$engine" == "pgsql" ]]; then
    private=5432
    image="$CONSUMER_DB_PGSQL_IMAGE"
  else
    private=3306
    image="$CONSUMER_DB_MYSQL_IMAGE"
  fi
  CONSUMER_DB_NETWORK="${run_id}-net"
  CONSUMER_DB_CONTAINER="${run_id}"
  CONSUMER_DB_SENTINEL="${TMPDIR:-/tmp}/${run_id}.sentinel"
  printf '%s\n%s\n' "$CONSUMER_DB_CONTAINER" "$CONSUMER_DB_NETWORK" > "$CONSUMER_DB_SENTINEL"
  consumer_db_arm_trap
  local subnet="" created=0 attempt
  for attempt in 1 2 3 4 5 6 7 8; do
    subnet="$(consumer_db_subnet "${run_id}-${attempt}")"
    if consumer_db_docker network create --subnet "$subnet" "$CONSUMER_DB_NETWORK" >/dev/null; then
      created=1
      break
    fi
  done
  [[ "$created" == 1 ]] || { printf 'isolated database network was not created\n' >&2; return 1; }
  if [[ "$engine" == "pgsql" ]]; then
    consumer_db_docker run -d --name "$CONSUMER_DB_CONTAINER" --network "$CONSUMER_DB_NETWORK" \
      --label chatom.consumer-db=1 -e POSTGRES_USER="$user" -e POSTGRES_PASSWORD="$password" -e POSTGRES_DB="$database" \
      -p "127.0.0.1::${private}" "$image" >/dev/null
  else
    consumer_db_docker run -d --name "$CONSUMER_DB_CONTAINER" --network "$CONSUMER_DB_NETWORK" \
      --label chatom.consumer-db=1 -e MYSQL_USER="$user" -e MYSQL_PASSWORD="$password" -e MYSQL_DATABASE="$database" \
      -e MYSQL_ROOT_PASSWORD="$password" -p "127.0.0.1::${private}" "$image" >/dev/null
  fi
  consumer_db_wait_ready "$engine" "$CONSUMER_DB_CONTAINER" "$database" "$user" "$password"
  # MySQL refuses trigger creation while binary logging is on unless this session's
  # own container allows it. Same setting as the disposable CI service; not applied
  # to PostgreSQL or any database this process did not start.
  if [[ "$engine" == "mysql" ]]; then
    consumer_db_enable_mysql_triggers "$CONSUMER_DB_CONTAINER" "$password"
  fi
  port="$(consumer_db_read_port "$CONSUMER_DB_CONTAINER" "$private")"
  export DB_CONNECTION="$engine" DB_HOST=127.0.0.1 DB_PORT="$port" DB_DATABASE="$database" DB_USERNAME="$user" DB_PASSWORD="$password"
  consumer_db_write_sentinel "$engine" "$port" "$database"
  export CONSUMER_DB_CONTAINER CONSUMER_DB_NETWORK CONSUMER_DB_SENTINEL
  consumer_db_require_connection "$engine"
  consumer_db_wait_auth
  export CONSUMER_DB_WRAPPER=1 CONSUMER_ROW_ID="$row"
  bash "$ROOT/scripts/test-consumer-install.sh"
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
  if [[ "${1:-}" == "--check-identity" ]]; then
    consumer_db_require_connection "${2:?}"
    exit
  fi
  consumer_db_main "$@"
fi
