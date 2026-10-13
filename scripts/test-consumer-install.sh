#!/usr/bin/env bash
# Artifact-only Laravel consumer matrix.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
MATRIX="${ROOT}/tests/Consumer/matrix.json"
ARTIFACTS="${ROOT}/var/consumer-artifacts"
RECEIPTS="${ROOT}/tests/Consumer/receipts"
WORK_ROOT="${CONSUMER_WORK_ROOT:-${ROOT}/var/consumer-work}"
SMOKE_SRC="${ROOT}/tests/Consumer/smoke.php"
PACKAGE_VERSION="$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["extra"]["chatom"]["release-version"];' "${ROOT}/composer.json")"

log() { printf '[consumer] %s\n' "$*"; }
die() { log "ERROR: $*"; exit 1; }

require_cmd() {
  command -v "$1" >/dev/null 2>&1 || die "missing command: $1"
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

guard_original_checkout() {
  if [[ "${CONSUMER_DISPOSABLE_COPY:-}" == "1" ]]; then
    local copy_root="${CONSUMER_COPY_ROOT:?set CONSUMER_COPY_ROOT}"
    guard_disposable_target "$copy_root"
    [[ "${CONSUMER_COPY_ACK:-}" == "1" ]] || die "disposable copy requires CONSUMER_COPY_ACK=1"
    log "disposable-copy ack: target=$copy_root head=$(git -C "$ROOT" rev-parse HEAD)"
  fi
}

stage_package_archive() {
  local pkg_path="$1"
  local artifact_basename="$2"
  local staging
  staging="$(mktemp -d)"
  rsync -a --prune-empty-dirs --exclude '.git' --exclude 'vendor' --exclude 'node_modules' "$pkg_path/" "$staging/"
  php -r '
    $path = $argv[1];
    $version = $argv[2];
    $data = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    $data["version"] = $version;
    file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
  ' "$staging/composer.json" "$PACKAGE_VERSION"
  touch -t 202001010000 "$staging/composer.json"
  mkdir -p "$ARTIFACTS"
  (cd "$staging" && composer archive --format=zip --dir="$ARTIFACTS" --file="${artifact_basename}-${PACKAGE_VERSION}" >/dev/null)
}

build_artifacts() {
  mkdir -p "$ARTIFACTS"
  stage_package_archive "${ROOT}/packages/core" "axiomasoft-chatom"
  stage_package_archive "${ROOT}/packages/full" "axiomasoft-chatom-full"
  stage_package_archive "${ROOT}/packages/webhooks" "axiomasoft-chatom-webhooks"
  stage_package_archive "${ROOT}/packages/broadcasting" "axiomasoft-chatom-broadcasting"
  stage_package_archive "${ROOT}/packages/attachments" "axiomasoft-chatom-attachments"
  stage_package_archive "${ROOT}/packages/presence" "axiomasoft-chatom-presence"
  stage_package_archive "${ROOT}/packages/search" "axiomasoft-chatom-search"
  stage_package_archive "${ROOT}/packages/forum" "axiomasoft-chatom-forum"
  stage_package_archive "${ROOT}/packages/poll" "axiomasoft-chatom-poll"
  stage_package_archive "${ROOT}/packages/voice-message" "axiomasoft-chatom-voice"
  php -r '
    foreach (glob($argv[1]."/*.zip") as $file) {
      echo basename($file), " ", hash_file("sha256", $file), "\n";
    }
  ' "$ARTIFACTS" > "${ARTIFACTS}/SHA256SUMS"
}

profile_requirements() {
  case "$1" in
    core-only) echo "axiomasoft/chatom" ;;
    batteries) echo "axiomasoft/chatom-full" ;;
    webhooks) echo "axiomasoft/chatom-webhooks" ;;
    broadcasting) echo "axiomasoft/chatom-broadcasting" ;;
    attachments) echo "axiomasoft/chatom-attachments" ;;
    presence) echo "axiomasoft/chatom-presence" ;;
    search) echo "axiomasoft/chatom-search" ;;
    forum-poll) echo "axiomasoft/chatom axiomasoft/chatom-forum axiomasoft/chatom-poll" ;;
    full-stack) echo "axiomasoft/chatom axiomasoft/chatom-forum axiomasoft/chatom-poll axiomasoft/chatom-voice-message" ;;
    forum) echo "axiomasoft/chatom axiomasoft/chatom-forum" ;;
    poll) echo "axiomasoft/chatom axiomasoft/chatom-poll" ;;
    voice-message) echo "axiomasoft/chatom axiomasoft/chatom-voice-message" ;;
    acme-badge) echo "acme/chatom-badge" ;;
    *) die "unknown profile: $1" ;;
  esac
}

profile_providers() {
  case "$1" in
    core-only) echo "Chatom\\ChatomServiceProvider" ;;
    batteries) echo "Chatom\\ChatomServiceProvider,Chatom\\Webhooks\\WebhooksServiceProvider,Chatom\\Broadcasting\\BroadcastingServiceProvider,Chatom\\Attachments\\AttachmentsServiceProvider,Chatom\\Presence\\PresenceServiceProvider" ;;
    webhooks) echo "Chatom\\ChatomServiceProvider,Chatom\\Webhooks\\WebhooksServiceProvider" ;;
    broadcasting) echo "Chatom\\ChatomServiceProvider,Chatom\\Broadcasting\\BroadcastingServiceProvider" ;;
    attachments) echo "Chatom\\ChatomServiceProvider,Chatom\\Attachments\\AttachmentsServiceProvider" ;;
    presence) echo "Chatom\\ChatomServiceProvider,Chatom\\Presence\\PresenceServiceProvider" ;;
    search) echo "Chatom\\ChatomServiceProvider,Chatom\\Search\\SearchServiceProvider" ;;
    forum-poll) echo "Chatom\\ChatomServiceProvider,Chatom\\Forum\\ForumServiceProvider,Chatom\\Poll\\PollServiceProvider" ;;
    full-stack) echo "Chatom\\ChatomServiceProvider,Chatom\\Forum\\ForumServiceProvider,Chatom\\Poll\\PollServiceProvider,Chatom\\VoiceMessage\\VoiceMessageServiceProvider,Chatom\\Attachments\\AttachmentsServiceProvider" ;;
    forum) echo "Chatom\\ChatomServiceProvider,Chatom\\Forum\\ForumServiceProvider" ;;
    poll) echo "Chatom\\ChatomServiceProvider,Chatom\\Poll\\PollServiceProvider" ;;
    voice-message) echo "Chatom\\ChatomServiceProvider,Chatom\\VoiceMessage\\VoiceMessageServiceProvider,Chatom\\Attachments\\AttachmentsServiceProvider" ;;
    acme-badge) echo "Chatom\\ChatomServiceProvider,Acme\\ChatomBadge\\BadgeServiceProvider" ;;
    *) echo "Chatom\\ChatomServiceProvider" ;;
  esac
}

# Plugin ids of the modules a profile installs: a module runs only when chatom.modules lists it (D8).
profile_modules() {
  local providers ids=()
  providers="$(profile_providers "$1")"
  [[ "$providers" == *'Attachments\AttachmentsServiceProvider'* ]] && ids+=("chatom.attachments")
  [[ "$providers" == *'Forum\ForumServiceProvider'* ]] && ids+=("chatom.forum")
  [[ "$providers" == *'Poll\PollServiceProvider'* ]] && ids+=("chatom.poll")
  [[ "$providers" == *'VoiceMessage\VoiceMessageServiceProvider'* ]] && ids+=("chatom.voice-message")
  [[ "$providers" == *'Webhooks\WebhooksServiceProvider'* ]] && ids+=("chatom.webhooks")
  local IFS=,
  echo "${ids[*]:-}"
}

write_receipt() {
  local row_file="$1"
  local app_dir="$2"
  local status="$3"
  php "$ROOT/scripts/consumer-receipt.php" "$row_file" "$app_dir" "$status" "$ARTIFACTS" "$RECEIPTS"
}

check_smoke_output() {
  local path="$1"
  php -r '
    $output = file_get_contents($argv[1]);
    if (!preg_match("/^smoke: ok providers=[0-9]+ routes=[0-9]+$/m", $output)
      || !preg_match("/^chatom-definitions-digest=[a-f0-9]{64}$/m", $output)
      || !preg_match("/^chatom-settings=[0-9]+$/m", $output)) {
      fwrite(STDERR, "smoke: missing success or definitions evidence in ".$argv[1]."\n");
      exit(1);
    }
  ' "$path"
}

run_row() {
  local row_file="$1"
  local row_id expect profile php laravel database
  row_id="$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["id"];' "$row_file")"
  expect="$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["expect"];' "$row_file")"
  profile="$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["profile"];' "$row_file")"
  php="$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["php"];' "$row_file")"
  laravel="$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["laravel"];' "$row_file")"
  database="$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["database"];' "$row_file")"

  if [[ "$expect" == "red" ]]; then
    write_receipt "$row_file" "$ROOT" "red"
    return 0
  fi

  local actual_php
  actual_php="$(php -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;')"
  if [[ "$actual_php" != "$php" ]]; then
    die "${row_id} requires PHP ${php}, but the active CLI is PHP ${actual_php}; refusing a false green receipt"
  fi

  if [[ "$database" == "pgsql" && "${DB_CONNECTION:-}" != "pgsql" ]]; then
    log "skip ${row_id}: postgres not configured"
    return 0
  fi

  mkdir -p "$WORK_ROOT"
  local app_dir
  app_dir="$(mktemp -d "${WORK_ROOT}/${row_id}.XXXXXX")"
  guard_disposable_target "$app_dir"
  log "row ${row_id}: php=${php} laravel=${laravel} db=${database} profile=${profile}"

  (
    if [[ "$database" == "sqlite" ]]; then
      export DB_CONNECTION=sqlite
      export DB_DATABASE="${app_dir}/database/database.sqlite"
    else
      export DB_CONNECTION=pgsql
      export DB_HOST="${DB_HOST:-127.0.0.1}"
      export DB_PORT="${DB_PORT:-5432}"
      export DB_DATABASE="${DB_DATABASE:-chatom_test}"
      export DB_USERNAME="${DB_USERNAME:-chatom}"
      export DB_PASSWORD="${DB_PASSWORD:-secret}"
    fi

    # Composer hooks bootstrap Laravel too: use this row's database from creation.
    composer create-project "laravel/laravel:${laravel}" "$app_dir" --prefer-dist --no-interaction
    cd "$app_dir"
    composer config repositories.chatom-artifact artifact "$ARTIFACTS"
    composer config minimum-stability RC
    composer config prefer-stable true
    if [[ "$profile" == "acme-badge" ]]; then
      # Copy both owning sources: the disposable app must never consume symlinks.
      php -r '
        $path = $argv[1];
        $root = $argv[2];
        $version = $argv[3];
        $data = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $repos = [];
        foreach (["core" => "axiomasoft/chatom", "../../examples/acme-badge" => "acme/chatom-badge"] as $dir => $name) {
          $url = $dir === "core" ? $root."/packages/core" : $root."/examples/acme-badge";
          $repos[] = ["type" => "path", "url" => $url, "options" => ["symlink" => false, "versions" => [$name => $version]]];
        }
        $data["repositories"] = [...$repos, ...array_values($data["repositories"] ?? [])];
        file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
      ' composer.json "$ROOT" "$PACKAGE_VERSION"
    fi
    reqs="$(profile_requirements "$profile")"
    # shellcheck disable=SC2086
    composer require $reqs:"$PACKAGE_VERSION" --no-interaction --with-all-dependencies
    cp "$SMOKE_SRC" ./smoke.php

    export CHATOM_SMOKE_PROVIDERS="$(profile_providers "$profile")"
    # An installed module stays off until chatom.modules lists it; the artifact consumer lists the profile's modules.
    export CHATOM_MODULES="$(profile_modules "$profile")"
    printf '%s\n' '<?php' '' "return ['modules' => array_values(array_filter(explode(',', (string) env('CHATOM_MODULES', '')))), ];" > config/chatom.php
    php smoke.php > smoke-uncached.txt
    check_smoke_output smoke-uncached.txt
    php artisan optimize --no-interaction
    test -f bootstrap/cache/chatom.php || die "chatom:optimize did not run under optimize"
    php smoke.php > smoke-optimized.txt
    check_smoke_output smoke-optimized.txt
    php artisan optimize:clear --no-interaction
    test ! -f bootstrap/cache/chatom.php || die "chatom:clear did not run under optimize:clear"
    php smoke.php > smoke-cleared.txt
    check_smoke_output smoke-cleared.txt
    diff -u smoke-uncached.txt smoke-optimized.txt || die "smoke differs under optimize"
    diff -u smoke-uncached.txt smoke-cleared.txt || die "smoke differs after optimize:clear"
    if [[ "$profile" == "acme-badge" ]]; then
      cp "$ROOT/tests/Consumer/acme-badge-smoke.php" ./acme-badge-smoke.php
      # Seed through the real public send API of a historical v1 release. A new
      # PHP process after restoring v2 proves package upgrade without editing core tables.
      cp vendor/acme/chatom-badge/src/BadgePlugin.php badge-current-plugin.php
      cp "$ROOT/tests/Consumer/fixtures/acme-badge-v1/BadgePlugin.php" vendor/acme/chatom-badge/src/BadgePlugin.php
      php acme-badge-smoke.php --seed-v1 | tee acme-badge-seed.txt
      cp badge-current-plugin.php vendor/acme/chatom-badge/src/BadgePlugin.php
      php acme-badge-smoke.php | tee acme-badge-smoke.txt
    fi
  )

  write_receipt "$row_file" "$app_dir" "green"
}

main() {
  require_cmd composer
  require_cmd php
  require_cmd rsync
  guard_original_checkout
  build_artifacts
  mkdir -p "$RECEIPTS" "$WORK_ROOT"

  php "$ROOT/scripts/consumer-matrix-rows.php" "$MATRIX" "${CONSUMER_ROW_ID:-}" | while IFS= read -r row_file; do
    run_row "$row_file"
  done

  log "done"
}

main "$@"
