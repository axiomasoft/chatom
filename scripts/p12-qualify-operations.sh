#!/usr/bin/env bash
# UX06 against dist/p12.1. Dry-run only: never passes --apply and never rebuilds archives.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_ARTIFACTS="${ROOT}/dist/p12.1/php"
RECEIPTS="${ROOT}/tests/Consumers/P12/receipts"
WORK_ROOT="${CONSUMER_WORK_ROOT:-${ROOT}/var/consumer-work}"
VERSION="0.5.0"
ROW_ID="ux06-php84-l13-sqlite-operations"
PHP_BIN="${PHP_BIN:-php}"
COMPOSER_BIN="$(command -v composer)"

mkdir -p "$WORK_ROOT" "$RECEIPTS"
app_dir="$(mktemp -d "${WORK_ROOT}/${ROW_ID}.XXXXXX")"
log() { printf '[p12-ops] %s\n' "$*"; }

log "create ${app_dir}"
"$PHP_BIN" "$COMPOSER_BIN" create-project "laravel/laravel:^13.0" "$app_dir" --prefer-dist --no-interaction

(
  cd "$app_dir"
  "$PHP_BIN" "$COMPOSER_BIN" config repositories.chatom-artifact artifact "$PHP_ARTIFACTS"
  "$PHP_BIN" "$COMPOSER_BIN" require "axioma-studio/chatom:${VERSION}" "axioma-studio/chatom-delivery:${VERSION}" --no-interaction --with-all-dependencies

  python3 - <<'PY'
from pathlib import Path
path = Path("config/database.php")
text = path.read_text()
needle = "'sqlite' => ["
insert = """'restore_probe' => [
            'driver' => 'sqlite',
            'database' => database_path('restore-probe.sqlite'),
            'prefix' => '',
            'foreign_key_constraints' => true,
        ],
        'sqlite' => ["""
if "restore_probe" not in text:
    if needle not in text:
        raise SystemExit("sqlite connection block not found")
    path.write_text(text.replace(needle, insert, 1))
Path("database/restore-probe.sqlite").touch()
PY

  export DB_CONNECTION=sqlite
  export DB_DATABASE="${app_dir}/database/database.sqlite"
  touch "$DB_DATABASE"
  "$PHP_BIN" artisan config:clear --no-interaction
  "$PHP_BIN" artisan migrate --force --no-interaction

  set +e
  doctor_file="$(mktemp)"
  repair_file="$(mktemp)"
  redrive_file="$(mktemp)"
  restore_file="$(mktemp)"
  refuse_file="$(mktemp)"
  "$PHP_BIN" artisan chatom:doctor --format=json --no-interaction >"$doctor_file" 2>"${doctor_file}.err"
  doctor_code=$?
  "$PHP_BIN" artisan chatom:repair PRJ-MEMBER-COUNT --panel=default --no-interaction >"$repair_file" 2>"${repair_file}.err"
  repair_code=$?
  "$PHP_BIN" artisan chatom:redrive --no-interaction >"$redrive_file" 2>"${redrive_file}.err"
  redrive_code=$?
  "$PHP_BIN" artisan chatom:restore-rehearse --database=sqlite --no-interaction >"$refuse_file" 2>"${refuse_file}.err"
  refuse_code=$?
  "$PHP_BIN" artisan chatom:restore-rehearse --database=restore_probe --no-interaction >"$restore_file" 2>"${restore_file}.err"
  restore_code=$?
  set -e

  python3 - "$RECEIPTS/${ROW_ID}.json" "$doctor_code" "$repair_code" "$redrive_code" "$refuse_code" "$restore_code" \
    "$doctor_file" "$repair_file" "$redrive_file" "$refuse_file" "$restore_file" "$app_dir" \
    "$PHP_ARTIFACTS/axioma-studio-chatom-0.5.0.zip" \
    "$PHP_ARTIFACTS/axioma-studio-chatom-delivery-0.5.0.zip" <<'PY'
import hashlib, json, sys
from pathlib import Path
(out, doctor_code, repair_code, redrive_code, refuse_code, restore_code,
 doctor_file, repair_file, redrive_file, refuse_file, restore_file, app,
 engine_archive, delivery_archive) = sys.argv[1:]

def load(path, code):
    raw = Path(path).read_text(errors="replace").strip()
    err = Path(path + ".err").read_text(errors="replace").strip()
    parsed = None
    if raw:
        try:
            parsed = json.loads(raw)
        except json.JSONDecodeError:
            parsed = None
    body = parsed if parsed is not None else raw[:400]
    secretish = ("topsecret", "signing_secret", "password")
    blob = json.dumps(body) if not isinstance(body, str) else body
    leaked = [token for token in secretish if token in blob.lower() and token != "password"]
    return {"exit": int(code), "body": body, "stderr_excerpt": err[:240], "secret_markers": leaked}

commands = {
    "chatom:doctor": load(doctor_file, doctor_code),
    "chatom:repair": load(repair_file, repair_code),
    "chatom:redrive": load(redrive_file, redrive_code),
    "chatom:restore-rehearse-same-connection": load(refuse_file, refuse_code),
    "chatom:restore-rehearse": load(restore_file, restore_code),
}
green = (
    commands["chatom:doctor"]["exit"] == 0
    and commands["chatom:repair"]["exit"] == 0
    and commands["chatom:redrive"]["exit"] == 0
    and commands["chatom:restore-rehearse-same-connection"]["exit"] != 0
    and commands["chatom:restore-rehearse"]["exit"] == 0
    and all(not item["secret_markers"] for item in commands.values())
)
receipt = {
    "row_id": "ux06-php84-l13-sqlite-operations",
    "candidate_version": "0.5.0",
    "status": "green" if green else "red",
    "profile": "core+delivery",
    "database": "sqlite",
    "apply": False,
    "artifact_sha256": {
        "axioma-studio-chatom-0.5.0.zip": hashlib.sha256(Path(engine_archive).read_bytes()).hexdigest(),
        "axioma-studio-chatom-delivery-0.5.0.zip": hashlib.sha256(Path(delivery_archive).read_bytes()).hexdigest(),
    },
    "commands": commands,
    "app_dir": app,
    "command": "scripts/p12-qualify-operations.sh",
}
Path(out).write_text(json.dumps(receipt, indent=2) + "\n")
print(json.dumps({"status": receipt["status"], "exits": {k: v["exit"] for k, v in commands.items()}}))
sys.exit(0 if green else 1)
PY
)
