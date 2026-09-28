#!/usr/bin/env bash
# Packed Laravel comments consumer (P11.2). Installs only the P09 artifact zip.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ARTIFACTS="${ROOT}/var/consumer-artifacts"
RECEIPTS="${ROOT}/tests/Consumers/Laravel/receipts"
WORK_ROOT="${CONSUMER_WORK_ROOT:-${ROOT}/var/consumer-work}"
EXAMPLE_APP="${ROOT}/examples/laravel-comments/app"
RUNNER_SRC="${ROOT}/scripts/laravel-comments-scenario-runner.php"
P09_RECEIPT="${ROOT}/tests/Consumer/receipts/cell-php84-l13-sqlite-core.json"
PACKAGE_VERSION="$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["extra"]["chatom"]["release-version"];' "${ROOT}/composer.json")"
CORE_ZIP="axiomasoft-chatom-${PACKAGE_VERSION}.zip"

log() { printf '[laravel-consumer] %s\n' "$*"; }
die() { log "ERROR: $*"; exit 1; }

require_cmd() {
  command -v "$1" >/dev/null 2>&1 || die "missing command: $1"
}

stage_engine_zip() {
  require_cmd rsync
  log "staging ${CORE_ZIP} from packages/core"
  local staging
  staging="$(mktemp -d "${WORK_ROOT}/stage-core.XXXXXX")"
  rsync -a --prune-empty-dirs --exclude '.git' --exclude 'vendor' --exclude 'node_modules' "${ROOT}/packages/core/" "$staging/"
  php -r '
    $path = $argv[1];
    $version = $argv[2];
    $data = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    $data["version"] = $version;
    file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
  ' "$staging/composer.json" "$PACKAGE_VERSION"
  touch -t 202001010000 "$staging/composer.json"
  mkdir -p "$ARTIFACTS"
  (cd "$staging" && composer archive --format=zip --dir="$ARTIFACTS" --file="axiomasoft-chatom-${PACKAGE_VERSION}" >/dev/null)
}

guard_disposable_target() {
  local target="$1"
  local real_root real_target
  real_root="$(cd "$ROOT" && pwd -P)"
  if [[ -d "$target" ]]; then
    real_target="$(cd "$target" && pwd -P)"
  else
    real_target="$(cd "$(dirname "$target")" && pwd -P)/$(basename "$target")"
  fi
  if [[ "$real_target" == "$real_root" ]]; then
    die "refusing to mutate the monorepo root (disposable-project guard)"
  fi
}

main() {
  require_cmd composer
  require_cmd php
  require_cmd rsync

  local actual_php
  actual_php="$(php -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;')"
  if [[ "$actual_php" != "8.4" ]]; then
    die "requires PHP 8.4, active CLI is PHP ${actual_php}"
  fi

  [[ -f "$P09_RECEIPT" ]] || die "missing P09 receipt ${P09_RECEIPT}"
  [[ -d "$EXAMPLE_APP" ]] || die "missing example app ${EXAMPLE_APP}"
  [[ -f "$RUNNER_SRC" ]] || die "missing scenario runner ${RUNNER_SRC}"

  mkdir -p "$WORK_ROOT"
  stage_engine_zip
  [[ -f "${ARTIFACTS}/${CORE_ZIP}" ]] || die "failed to stage ${ARTIFACTS}/${CORE_ZIP}"
  local app_dir
  app_dir="$(mktemp -d "${WORK_ROOT}/laravel-comments.XXXXXX")"
  guard_disposable_target "$app_dir"
  log "create-project laravel/laravel:^13 in ${app_dir}"

  composer create-project "laravel/laravel:^13.0" "$app_dir" --prefer-dist --no-interaction

  (
    cd "$app_dir"
    composer config repositories.chatom-artifact artifact "$ARTIFACTS"
    composer config minimum-stability RC
    composer config prefer-stable true
    composer require "axiomasoft/chatom:${PACKAGE_VERSION}" --no-interaction --with-all-dependencies

    rsync -a "${EXAMPLE_APP}/" "${app_dir}/app/"
    cp "$RUNNER_SRC" "${app_dir}/chatom-scenarios.php"
    php "${ROOT}/scripts/patch-laravel-comments-consumer.php" "$app_dir"

    mkdir -p database
    : > database/database.sqlite
    : > database/site_a.sqlite
    : > database/site_b.sqlite

    export DB_CONNECTION=sqlite
    export DB_DATABASE="${app_dir}/database/database.sqlite"
    export QUEUE_CONNECTION=sync
    export CACHE_STORE=array
    export CACHE_DRIVER=array

    php artisan chatom:install --force --no-interaction
    php artisan chatom:space:migrations site_a
    php artisan chatom:space:migrations site_b
    php artisan migrate --force --no-interaction
    php artisan config:cache --no-interaction
    php artisan route:cache --no-interaction

    php chatom-scenarios.php > "${app_dir}/chatom-scenario-report.json"
  )

  php "${ROOT}/scripts/write-laravel-comments-receipt.php" \
    "$ROOT" "$app_dir" "${app_dir}/chatom-scenario-report.json" "$P09_RECEIPT" "$RECEIPTS" "$ARTIFACTS"
  log "done"
}

main "$@"
