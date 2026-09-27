#!/usr/bin/env bash
set -euo pipefail
p=plans/2026.09.26-№1-CHATOM-STABLE-API
e="$p/artifacts/design-reaudit-2026-09-27-round2"
export PHP84_IMAGE=chatom-remediation-20260927-php84
source "$p/artifacts/P01-design/code/scripts/db-test-env.sh"
trap db_cleanup EXIT
db_setup
docker rename "${DB_OWN_IDS[0]}" "chatom-reaudit-r2-metadata-pg17-$$"
docker rename "${DB_OWN_IDS[1]}" "chatom-reaudit-r2-metadata-mysql-$$"
printf '%s\n' "$DB_NETWORK_ID" "${DB_OWN_IDS[@]}" > "$e/metadata-owned-resource-ids.txt"
for driver in pgsql mysql; do
    db_use "$driver"
    PHP84 php "$e/metadata-proof.php" "$driver" > "$e/metadata-$driver.log" 2>&1
done
printf '%s\n' "${DB_OWN_IDS[@]}" > "$e/metadata-all-owned-container-ids.txt"
docker inspect "${DB_OWN_IDS[@]}" > "$e/metadata-containers-before-cleanup.json"
docker network inspect "$DB_NETWORK_ID" > "$e/metadata-network-before-cleanup.json"
db_cleanup
trap - EXIT
printf 'cleanup completed for own IDs only\n'

