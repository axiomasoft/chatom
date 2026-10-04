#!/usr/bin/env bash
set -euo pipefail
p=plans/2026.09.26-№1-CHATOM-STABLE-API
e="$p/artifacts/design-reaudit-2026-09-27-round2"
export PHP84_IMAGE=chatom-remediation-20260927-php84
source "$p/artifacts/P01-design/code/scripts/db-test-env.sh"
trap db_cleanup EXIT
db_setup
docker rename "${DB_OWN_IDS[0]}" "chatom-reaudit-r2-pg17-$$"
docker rename "${DB_OWN_IDS[1]}" "chatom-reaudit-r2-mysql-$$"
printf '%s\n' "$DB_NETWORK_ID" "${DB_OWN_IDS[@]}" > "$e/owned-resource-ids.txt"
for driver in pgsql mysql; do
    db_use "$driver"
    PHP84 php -r 'echo "SUITE_MARKER\n";' > "$e/wrapper-$driver.log" 2>&1
    PHP84 php "$p/artifacts/P01-design/code/scripts/db-preflight.php" > "$e/ci-preflight-$driver.log" 2>&1
    saved_host=$DB_HOST
    export DB_HOST=127.0.0.1
    if PHP84 php -r 'echo "FORBIDDEN_MARKER\n";' > "$e/connection-negative-$driver.log" 2>&1; then exit 1; fi
    if rg -q FORBIDDEN_MARKER "$e/connection-negative-$driver.log"; then exit 1; fi
    export DB_HOST=$saved_host
    saved_database=$DB_DATABASE
    export DB_DATABASE=unsafe_database
    if PHP84 php -r 'echo "FORBIDDEN_MARKER\n";' > "$e/preflight-negative-$driver.log" 2>&1; then exit 1; fi
    if rg -q FORBIDDEN_MARKER "$e/preflight-negative-$driver.log"; then exit 1; fi
    export DB_DATABASE=$saved_database
    printf "%s: wrapper marker passed; configured identity and connection failures prevented marker\n" "$driver"
    PHP84 php "$e/fk-proof.php" "$driver" > "$e/fk-$driver.log" 2>&1
done
printf '%s\n' "${DB_OWN_IDS[@]}" > "$e/all-owned-container-ids.txt"
docker inspect "${DB_OWN_IDS[@]}" > "$e/containers-before-cleanup.json"
docker network inspect "$DB_NETWORK_ID" > "$e/network-before-cleanup.json"
db_cleanup
trap - EXIT
printf 'cleanup completed for own IDs only\n'

