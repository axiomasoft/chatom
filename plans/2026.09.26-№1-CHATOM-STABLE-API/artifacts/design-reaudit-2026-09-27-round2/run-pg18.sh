#!/usr/bin/env bash
set -euo pipefail
p=plans/2026.09.26-№1-CHATOM-STABLE-API
e="$p/artifacts/design-reaudit-2026-09-27-round2"
export PHP84_IMAGE=chatom-remediation-20260927-php84
source "$p/artifacts/P01-design/code/scripts/db-test-env.sh"
trap db_cleanup EXIT
export DB_CONNECTION=pgsql DB_HOST=postgres DB_PORT=5432
export DB_DATABASE="chatom_reaudit_pg18_$$_test" DB_USERNAME=chatom DB_PASSWORD=design_test
DB_NETWORK_ID=$(docker network create --driver bridge "chatom-reaudit-r2-pg18-$$")
printf '%s\n' "$DB_NETWORK_ID" > "$e/pg18-network-id.txt"
own=$(docker run -d --name "chatom-reaudit-r2-pg18-$$" --network "$DB_NETWORK_ID" --network-alias postgres \
    -e POSTGRES_DB="$DB_DATABASE" -e POSTGRES_USER="$DB_USERNAME" -e POSTGRES_PASSWORD="$DB_PASSWORD" \
    --health-cmd='pg_isready -U "$POSTGRES_USER" -d "$POSTGRES_DB"' \
    --health-interval=1s --health-timeout=3s --health-retries=90 postgres:18)
DB_OWN_IDS+=("$own")
printf '%s\n' "$own" > "$e/pg18-owned-container-ids.txt"
for ((i=0;i<120;i++)); do
    state=$(docker inspect --format '{{.State.Health.Status}}' "$own")
    [[ "$state" != unhealthy ]] || exit 1
    [[ "$state" != healthy ]] || break
    sleep 1
done
[[ "$state" == healthy ]]
PHP84 php -r 'echo "PG18_SUITE_MARKER\n";' > "$e/wrapper-pg18.log" 2>&1
PHP84 php "$e/pg18-proof.php" pgsql > "$e/pg18-proof.log" 2>&1
printf '%s\n' "${DB_OWN_IDS[@]}" > "$e/pg18-owned-container-ids.txt"
docker inspect "${DB_OWN_IDS[@]}" > "$e/pg18-containers-before-cleanup.json"
docker network inspect "$DB_NETWORK_ID" > "$e/pg18-network-before-cleanup.json"
db_cleanup
trap - EXIT
printf 'PG18 proof passed; own IDs cleaned\n'
