#!/usr/bin/env bash
# Qualify P12.1 dist/p12.1 archives in empty consumers. Never rebuilds from the workspace.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PHP_ARTIFACTS="${ROOT}/dist/p12.1/php"
NPM_ARTIFACTS="${ROOT}/dist/p12.1/npm"
LEGACY_ARTIFACTS="${ROOT}/var/consumer-artifacts"
RECEIPTS="${ROOT}/tests/Consumers/P12/receipts"
WORK_ROOT="${CONSUMER_WORK_ROOT:-${ROOT}/var/consumer-work}"
SMOKE_SRC="${ROOT}/tests/Consumer/smoke.php"
VERSION="0.5.0"
COMPOSER_BIN="$(command -v composer)"
ONLY="${P12_QUALIFY_ONLY:-}"
ORIG_PATH="${PATH}"

log() { printf '[p12-qualify] %s\n' "$*"; }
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
    die "refusing to mutate the monorepo root"
  fi
}

want() {
  [[ -z "$ONLY" || "$ONLY" == "$1" ]]
}

artifact_hashes_json() {
  local dir="$1"
  php -r '
    $hashes = [];
    foreach (scandir($argv[1]) ?: [] as $name) {
      if (str_ends_with($name, ".zip") || str_ends_with($name, ".tgz")) {
        $hashes[$name] = hash_file("sha256", $argv[1]."/".$name);
      }
    }
    ksort($hashes);
    echo json_encode($hashes, JSON_UNESCAPED_SLASHES);
  ' "$dir"
}

write_receipt() {
  local out="$1"
  local payload="$2"
  printf '%s' "$payload" | php "${ROOT}/scripts/p12-qualify-receipt.php" "$out" -
}

profile_requirements() {
  case "$1" in
    core-only) echo "axioma-studio/chatom" ;;
    batteries) echo "axioma-studio/chatom-full" ;;
    delivery) echo "axioma-studio/chatom-delivery" ;;
    attachments) echo "axioma-studio/chatom-attachments" ;;
    presence) echo "axioma-studio/chatom-presence" ;;
    search) echo "axioma-studio/chatom-search" ;;
    push) echo "axioma-studio/chatom-push" ;;
    forum-poll) echo "axioma-studio/chatom chatom/forum chatom/poll" ;;
    full-stack) echo "axioma-studio/chatom chatom/forum chatom/poll chatom/voice" ;;
    forum) echo "axioma-studio/chatom chatom/forum" ;;
    poll) echo "axioma-studio/chatom chatom/poll" ;;
    voice) echo "axioma-studio/chatom chatom/voice" ;;
    *) die "unknown profile: $1" ;;
  esac
}

profile_providers() {
  case "$1" in
    core-only) echo "Chatom\\ChatomServiceProvider" ;;
    batteries) echo "Chatom\\ChatomServiceProvider,Chatom\\Delivery\\DeliveryServiceProvider,Chatom\\Attachments\\AttachmentsServiceProvider,Chatom\\Presence\\Package\\PresenceServiceProvider" ;;
    delivery) echo "Chatom\\ChatomServiceProvider,Chatom\\Delivery\\DeliveryServiceProvider" ;;
    attachments) echo "Chatom\\ChatomServiceProvider,Chatom\\Attachments\\AttachmentsServiceProvider" ;;
    presence) echo "Chatom\\ChatomServiceProvider,Chatom\\Presence\\Package\\PresenceServiceProvider" ;;
    search) echo "Chatom\\ChatomServiceProvider,Chatom\\Search\\SearchServiceProvider" ;;
    push) echo "Chatom\\ChatomServiceProvider,Chatom\\Push\\PushServiceProvider" ;;
    forum-poll) echo "Chatom\\ChatomServiceProvider,Chatom\\Forum\\ForumServiceProvider,Chatom\\Poll\\PollServiceProvider" ;;
    full-stack) echo "Chatom\\ChatomServiceProvider,Chatom\\Forum\\ForumServiceProvider,Chatom\\Poll\\PollServiceProvider,Chatom\\Voice\\VoiceServiceProvider,Chatom\\Attachments\\AttachmentsServiceProvider" ;;
    forum) echo "Chatom\\ChatomServiceProvider,Chatom\\Forum\\ForumServiceProvider" ;;
    poll) echo "Chatom\\ChatomServiceProvider,Chatom\\Poll\\PollServiceProvider" ;;
    voice) echo "Chatom\\ChatomServiceProvider,Chatom\\Voice\\VoiceServiceProvider,Chatom\\Attachments\\AttachmentsServiceProvider" ;;
    *) echo "Chatom\\ChatomServiceProvider" ;;
  esac
}

run_php_cell() {
  local row_id="$1" php_ver="$2" laravel="$3" database="$4" profile="$5"
  local php_bin="php${php_ver}"
  command -v "$php_bin" >/dev/null 2>&1 || php_bin="php"
  local bindir
  bindir="$(mktemp -d "${WORK_ROOT}/phpbin.XXXXXX")"
  ln -sf "$(command -v "$php_bin")" "${bindir}/php"
  export PATH="${bindir}:${ORIG_PATH}"
  php_bin="${bindir}/php"

  local app_dir
  app_dir="$(mktemp -d "${WORK_ROOT}/${row_id}.XXXXXX")"
  guard_disposable_target "$app_dir"
  log "row ${row_id}: php=${php_ver} laravel=${laravel} db=${database} profile=${profile}"

  "$php_bin" "$COMPOSER_BIN" create-project "laravel/laravel:${laravel}" "$app_dir" --prefer-dist --no-interaction

  (
    cd "$app_dir"
    "$php_bin" "$COMPOSER_BIN" config repositories.chatom-artifact artifact "$PHP_ARTIFACTS"
    local reqs=() pkg
    # shellcheck disable=SC2046
    for pkg in $(profile_requirements "$profile"); do
      reqs+=("${pkg}:${VERSION}")
    done
    "$php_bin" "$COMPOSER_BIN" require "${reqs[@]}" --no-interaction --with-all-dependencies
    cp "$SMOKE_SRC" ./smoke.php

    if [[ "$database" == "sqlite" ]]; then
      export DB_CONNECTION=sqlite
      export DB_DATABASE="${app_dir}/database/database.sqlite"
      touch "$DB_DATABASE"
    else
      export DB_CONNECTION=pgsql
      export DB_HOST="${DB_HOST:-127.0.0.1}"
      export DB_PORT="${DB_PORT:-5432}"
      export DB_DATABASE="${DB_DATABASE:-chatom_test}"
      export DB_USERNAME="${DB_USERNAME:-chatom}"
      export DB_PASSWORD="${DB_PASSWORD:-secret}"
    fi

    export CHATOM_SMOKE_PROVIDERS
    CHATOM_SMOKE_PROVIDERS="$(profile_providers "$profile")"
    "$php_bin" artisan config:cache --no-interaction
    "$php_bin" smoke.php

    local resolved
    resolved="$("$php_bin" "$COMPOSER_BIN" show axioma-studio/chatom 2>/dev/null | grep versions || true)"
    local leak
    leak="$(php -r '$lock=json_decode(file_get_contents("composer.lock"),true); foreach($lock["packages"] as $p){ if(str_contains($p["name"]??"","chatom") && isset($p["dist"]["type"]) && $p["dist"]["type"]!=="zip"){ fwrite(STDERR,"path leak ".$p["name"]."\n"); exit(1);} }')"
    write_receipt "${RECEIPTS}/${row_id}.json" "$(php -r '
      [$id,$php,$laravel,$db,$profile,$resolved,$hashes,$app]=array_slice($argv, 1);
      echo json_encode([
        "row_id"=>$id,
        "status"=>"green",
        "expect"=>"green",
        "php_cli"=>$php,
        "laravel"=>$laravel,
        "database"=>$db,
        "profile"=>$profile,
        "resolved_engine"=>$resolved,
        "artifact_sha256"=>json_decode($hashes,true),
        "install_root"=>$app,
        "path_or_vcs"=>false,
      ], JSON_UNESCAPED_SLASHES);
    ' "$row_id" "$("$php_bin" -r 'echo PHP_VERSION;')" "$laravel" "$database" "$profile" "$resolved" "$(artifact_hashes_json "$PHP_ARTIFACTS")" "$app_dir")"
  )
}

run_npm() {
  local client_tgz="${NPM_ARTIFACTS}/chatom-client-0.5.0.tgz"
  local forum_tgz="${NPM_ARTIFACTS}/chatom-forum-0.5.0.tgz"
  local vue_tgz="${NPM_ARTIFACTS}/chatom-vue-0.5.0.tgz"
  [[ -f "$client_tgz" && -f "$forum_tgz" ]] || die "missing npm candidate tarballs"
  local listing
  listing="$(tar -tzf "$client_tgz")"
  printf '%s\n' "$listing" | grep -F -- "package/dist/index.js" >/dev/null || die "client tarball missing dist"
  if printf '%s\n' "$listing" | grep -E '^package/src/' >/dev/null; then
    die "client tarball contains src/"
  fi
  local app_dir
  app_dir="$(mktemp -d "${WORK_ROOT}/typescript-chat.XXXXXX")"
  log "npm consumer ${app_dir}"
  (
    cd "$app_dir"
    npm init -y >/dev/null
    npm install "$client_tgz" "$forum_tgz" "$vue_tgz"
    node -e "const p=require.resolve('@chatom/client'); if (p.includes('/clients/client/')) process.exit(1);"
    cp "${ROOT}/examples/typescript-chat/scenarios.mjs" ./scenarios.mjs
    node ./scenarios.mjs > "${app_dir}/report.json"
    node --input-type=commonjs -e "const c=require('@chatom/client'); if (typeof c.ChatomClient !== 'function') process.exit(1);"
    node --input-type=commonjs -e "const f=require('@chatom/forum'); if (typeof f.ForumClient !== 'function') process.exit(1);"
    node --input-type=module -e "import { ForumClient } from '@chatom/forum'; if (typeof ForumClient !== 'function') process.exit(1);"
    node --input-type=module -e "
      import { createRequire } from 'node:module';
      const require = createRequire(import.meta.url);
      const pkg = require('@chatom/forum/package.json');
      const vue = pkg.exports['./vue'];
      if (!vue) process.exit(1);
    "
    node --input-type=module -e "
      import { createRequire } from 'node:module';
      const require = createRequire(import.meta.url);
      for (const file of ['tokens.css', 'chatom.css']) {
        const resolved = require.resolve('@chatom/vue/theme/' + file);
        if (!resolved.includes('/node_modules/@chatom/vue/dist/theme/')) process.exit(1);
      }
    "
  )
  local report
  report="$(cat "${app_dir}/report.json")"
  write_receipt "${RECEIPTS}/typescript-forum-npm-pack.json" "$(php -r '
    [$report,$hashes,$node,$npm]=array_slice($argv, 1);
    echo json_encode([
      "row_id"=>"typescript-forum-npm-pack",
      "status"=>"green",
      "expect"=>"green",
      "node"=>$node,
      "npm"=>$npm,
      "artifact_sha256"=>json_decode($hashes,true),
      "report"=>json_decode($report,true),
      "workspace_or_link"=>false,
    ], JSON_UNESCAPED_SLASHES);
  ' "$report" "$(artifact_hashes_json "$NPM_ARTIFACTS")" "$(node -v)" "$(npm -v)")"
}

run_comments() {
  local example="${ROOT}/examples/laravel-comments/app"
  local runner="${ROOT}/scripts/laravel-comments-scenario-runner.php"
  [[ -d "$example" && -f "$runner" ]] || die "missing laravel comments example"
  local php_bin=php
  local app_dir
  app_dir="$(mktemp -d "${WORK_ROOT}/laravel-comments.XXXXXX")"
  guard_disposable_target "$app_dir"
  log "laravel comments ${app_dir}"
  "$php_bin" "$COMPOSER_BIN" create-project "laravel/laravel:^13.0" "$app_dir" --prefer-dist --no-interaction
  (
    cd "$app_dir"
    "$php_bin" "$COMPOSER_BIN" config repositories.chatom-artifact artifact "$PHP_ARTIFACTS"
    "$php_bin" "$COMPOSER_BIN" require "axioma-studio/chatom:${VERSION}" --no-interaction --with-all-dependencies
    rsync -a "${example}/" "${app_dir}/app/"
    cp "$runner" "${app_dir}/chatom-scenarios.php"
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
    php artisan chatom:panel:migrations site_a
    php artisan chatom:panel:migrations site_b
    php artisan migrate --force --no-interaction
    php artisan config:cache --no-interaction
    php artisan route:cache --no-interaction
    php chatom-scenarios.php > "${app_dir}/chatom-scenario-report.json"
  )
  local report
  report="$(cat "${app_dir}/chatom-scenario-report.json")"
  write_receipt "${RECEIPTS}/laravel-comments-php84-l13-sqlite.json" "$(php -r '
    [$report,$hashes]=array_slice($argv, 1);
    echo json_encode([
      "row_id"=>"laravel-comments-php84-l13-sqlite",
      "status"=>"green",
      "expect"=>"green",
      "php_cli"=>PHP_VERSION,
      "artifact_sha256"=>json_decode($hashes,true),
      "p09_core_match"=>false,
      "candidate"=>"0.5.0",
      "report"=>json_decode($report,true),
    ], JSON_UNESCAPED_SLASHES);
  ' "$report" "$(artifact_hashes_json "$PHP_ARTIFACTS")")"
}

run_upgrade() {
  local php_bin=php
  local work app artifacts legacy_ref legacy_src
  work="$(mktemp -d "${WORK_ROOT}/upgrade.XXXXXX")"
  app="${work}/app"
  artifacts="${work}/artifacts"
  legacy_src="${work}/legacy"
  legacy_ref="bf1710d70ec221d29238fe91e82c3dfeea0ca37a"
  mkdir -p "$artifacts" "$legacy_src"
  git -C "$ROOT" archive "$legacy_ref" packages/core | tar -x -C "$legacy_src"
  local staging
  staging="$(mktemp -d "${work}/stage.XXXXXX")"
  rsync -a --prune-empty-dirs --exclude '.git' --exclude 'vendor' --exclude 'node_modules' \
    "${legacy_src}/packages/core/" "$staging/"
  php -r '$p=$argv[1]; $j=json_decode(file_get_contents($p),true,512,JSON_THROW_ON_ERROR); $j["version"]=$argv[2]; file_put_contents($p,json_encode($j,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");' \
    "$staging/composer.json" "0.1.0"
  touch -t 202001010000 "$staging/composer.json"
  (cd "$staging" && composer archive --format=zip --dir="$artifacts" --file=axioma-studio-chatom-0.1.0 >/dev/null)
  cp "${PHP_ARTIFACTS}/axioma-studio-chatom-0.5.0.zip" "$artifacts/"
  cp "${PHP_ARTIFACTS}/axioma-studio-chatom-attachments-0.5.0.zip" "$artifacts/"
  cp "${PHP_ARTIFACTS}/axioma-studio-chatom-delivery-0.5.0.zip" "$artifacts/"
  log "upgrade 0.1.0 (legacy ${legacy_ref}) -> 0.5.0 in ${app}"
  "$php_bin" "$COMPOSER_BIN" create-project "laravel/laravel:^13.0" "$app" --prefer-dist --no-interaction --quiet
  (
    cd "$app"
    export CHATOM_ID_STRATEGY=uuid7
    "$php_bin" "$COMPOSER_BIN" config repositories.chatom-artifact artifact "$artifacts"
    "$php_bin" "$COMPOSER_BIN" require 'axioma-studio/chatom:0.1.0' --no-interaction --quiet
    export DB_CONNECTION=sqlite DB_DATABASE="${app}/database/database.sqlite"
    touch "$DB_DATABASE"
    php artisan migrate --force --quiet
    cp "${ROOT}/tests/Consumer/upgrade.php" ./upgrade.php
    php upgrade.php seed
    "$php_bin" "$COMPOSER_BIN" require 'axioma-studio/chatom:0.5.0' 'axioma-studio/chatom-attachments:0.5.0' 'axioma-studio/chatom-delivery:0.5.0' --with-all-dependencies --no-interaction --quiet
    php artisan migrate --force --quiet
    php upgrade.php verify
  )
  write_receipt "${RECEIPTS}/upgrade-php84-l13-sqlite-uuid7.json" "$(php -r '
    $hashes=json_decode($argv[1],true);
    echo json_encode([
      "row_id"=>"upgrade-php84-l13-sqlite-uuid7",
      "status"=>"green",
      "expect"=>"green",
      "from"=>"0.1.0",
      "to"=>"0.5.0",
      "database"=>"sqlite",
      "id_strategy"=>"uuid7",
      "php_cli"=>PHP_VERSION,
      "artifact_sha256"=>$hashes,
      "irreversible"=>"forward-recovery-via-retained-migration-identity",
    ], JSON_UNESCAPED_SLASHES);
  ' "$(php -r '
    $hashes=[];
    foreach (["axioma-studio-chatom-0.1.0.zip","axioma-studio-chatom-0.5.0.zip","axioma-studio-chatom-attachments-0.5.0.zip","axioma-studio-chatom-delivery-0.5.0.zip"] as $name) {
      $path=$argv[1]."/".$name;
      if (is_file($path)) { $hashes[$name]=hash_file("sha256",$path); }
    }
    echo json_encode($hashes, JSON_UNESCAPED_SLASHES);
  ' "$artifacts")")"
}

run_mixed_negative() {
  local php_bin=php
  local app_dir artifacts
  app_dir="$(mktemp -d "${WORK_ROOT}/mixed.XXXXXX")"
  artifacts="$(mktemp -d "${WORK_ROOT}/mixed-art.XXXXXX")"
  cp "${LEGACY_ARTIFACTS}/chatom-forum-0.1.0.zip" "$artifacts/"
  cp "${PHP_ARTIFACTS}/axioma-studio-chatom-0.5.0.zip" "$artifacts/"
  cp "${PHP_ARTIFACTS}/chatom-forum-0.5.0.zip" "$artifacts/"
  guard_disposable_target "$app_dir"
  log "mixed-version negative ${app_dir}"
  "$php_bin" "$COMPOSER_BIN" create-project "laravel/laravel:^13.0" "$app_dir" --prefer-dist --no-interaction --quiet
  local status="red"
  local reason="composer rejected mixed 0.5.0 engine + 0.1.0 forum (lockstep)"
  if (
    cd "$app_dir"
    "$php_bin" "$COMPOSER_BIN" config repositories.chatom-artifact artifact "$artifacts"
    "$php_bin" "$COMPOSER_BIN" require 'axioma-studio/chatom:0.5.0' 'chatom/forum:0.1.0' --no-interaction --with-all-dependencies
  ); then
    status="red"
    reason="composer installed mixed versions; lockstep ^0.5 forbids 0.1.0 forum with 0.5.0 engine"
  else
    status="green"
    reason="composer failed closed on mixed 0.5.0 engine + 0.1.0 forum"
  fi
  write_receipt "${RECEIPTS}/mixed-engine050-forum010.json" "$(php -r '
    echo json_encode([
      "row_id"=>"mixed-engine050-forum010",
      "status"=>$argv[1],
      "expect"=>"red-install-or-green-reject",
      "reason"=>$argv[2],
    ], JSON_UNESCAPED_SLASHES);
  ' "$status" "$reason")"
  if [[ "$status" != "green" ]]; then
    die "$reason"
  fi
}

run_mysql_unsupported() {
  write_receipt "${RECEIPTS}/mysql-unsupported.json" "$(php -r '
    echo json_encode([
      "row_id"=>"mysql-unsupported",
      "status"=>"green",
      "expect"=>"unsupported",
      "reason"=>"D03 MySQL is unsupported; no candidate cell is promised",
    ], JSON_UNESCAPED_SLASHES);
  ')"
}

start_pg() {
  require_cmd docker
  docker rm -f chatom-p12-pg >/dev/null 2>&1 || true
  docker run --rm -d --name chatom-p12-pg \
    -e POSTGRES_USER=chatom \
    -e POSTGRES_PASSWORD=secret \
    -e POSTGRES_DB=chatom_test \
    -p 127.0.0.1:55436:5432 postgres:16 >/dev/null
  local i
  for i in $(seq 1 40); do
    if docker exec chatom-p12-pg pg_isready -U chatom -d chatom_test >/dev/null 2>&1; then
      return 0
    fi
    sleep 1
  done
  die "postgres container did not become ready"
}

stop_pg() {
  docker rm -f chatom-p12-pg >/dev/null 2>&1 || true
}

main() {
  require_cmd composer
  require_cmd php
  require_cmd php8.3
  require_cmd npm
  require_cmd node
  require_cmd rsync
  [[ -d "$PHP_ARTIFACTS" ]] || die "missing ${PHP_ARTIFACTS}"
  [[ -d "$NPM_ARTIFACTS" ]] || die "missing ${NPM_ARTIFACTS}"
  mkdir -p "$WORK_ROOT" "$RECEIPTS"

  php "${ROOT}/scripts/p12-candidate-gate.php" --verify
  php "${ROOT}/scripts/p12-qualify-exports.php"
  run_mysql_unsupported

  if want cell-php83-l11-sqlite-core; then
    run_php_cell cell-php83-l11-sqlite-core 8.3 "11.*" sqlite core-only
  fi
  if want cell-php84-l13-sqlite-core; then
    run_php_cell cell-php84-l13-sqlite-core 8.4 "13.*" sqlite core-only
  fi
  if want cell-php84-l13-sqlite-batteries; then
    run_php_cell cell-php84-l13-sqlite-batteries 8.4 "13.*" sqlite batteries
  fi
  if want cell-php84-l13-sqlite-forum; then
    run_php_cell cell-php84-l13-sqlite-forum 8.4 "13.*" sqlite forum
  fi
  if want cell-php84-l13-sqlite-voice; then
    run_php_cell cell-php84-l13-sqlite-voice 8.4 "13.*" sqlite voice
  fi
  if want typescript-forum-npm-pack; then
    run_npm
  fi
  if want laravel-comments-php84-l13-sqlite; then
    run_comments
  fi
  if want upgrade-php84-l13-sqlite-uuid7; then
    run_upgrade
  fi
  if want mixed-engine050-forum010; then
    run_mixed_negative
  fi
  if want cell-php84-l13-pgsql-core; then
    start_pg
    trap stop_pg EXIT
    DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=55436 DB_DATABASE=chatom_test \
      DB_USERNAME=chatom DB_PASSWORD=secret \
      run_php_cell cell-php84-l13-pgsql-core 8.4 "13.*" pgsql core-only
    stop_pg
    trap - EXIT
  fi

  log "done"
}

main "$@"
