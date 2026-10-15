#!/usr/bin/env bash
# Packed Laravel consumer matrix (O3.5, G1, G9): the axiomasoft/chatom archive, installed no-dev with an authoritative
# classmap into disposable Laravel applications, one per row of tests/Consumer/matrix.json. A row's profile
# (tests/Consumer/projects/<profile>/composer.json) names the modules listed in chatom.modules; each row runs
# chatom:install, migrate and tests/Consumer/smoke.php uncached, after optimize and after optimize:clear.
#
#   CONSUMER_ROW_ID=<id>        run one row (an unknown id fails)
#   CONSUMER_PGSQL_DOCKER=1     give pgsql rows a disposable PostgreSQL container when DB_CONNECTION is not pgsql
#   CONSUMER_KEEP_IMAGE=1       keep the chatom-consumer-* images after the run
# Rows with "runtime": "minimal" run inside the chatom-consumer-php84-minimal image (tests/Consumer/docker/minimal):
# no ext-curl, no ext-redis. Docker is called through `sg docker -c`; images and containers are disposable.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
MATRIX="${ROOT}/tests/Consumer/matrix.json"
PROJECTS="${ROOT}/tests/Consumer/projects"
ARTIFACTS="${ROOT}/var/consumer-artifacts"
RECEIPTS="${ROOT}/tests/Consumer/receipts"
WORK_ROOT="${CONSUMER_WORK_ROOT:-${ROOT}/var/consumer-work}"
SMOKE_SRC="${ROOT}/tests/Consumer/smoke.php"
MINIMAL_IMAGE="chatom-consumer-php84-minimal"
PACKAGE_VERSION="$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["extra"]["chatom"]["release-version"];' "${ROOT}/composer.json")"
# Dependencies only a module needs; the receipt records who requires each one in the installed consumer.
OPTIONAL_DEPENDENCIES=(ext-curl ext-fileinfo ext-redis symfony/process predis/predis)
MODULE_PROVIDERS="Chatom\\Attachments\\AttachmentsServiceProvider,Chatom\\Poll\\PollServiceProvider,Chatom\\VoiceMessage\\VoiceMessageServiceProvider,Chatom\\Webhooks\\WebhooksServiceProvider,Chatom\\Forum\\ForumServiceProvider"
IMAGES_BUILT=()

log() { printf '[consumer] %s\n' "$*"; }
die() { log "ERROR: $*"; exit 1; }

require_cmd() {
  command -v "$1" >/dev/null 2>&1 || die "missing command: $1"
}

row_field() {
  php -r '$row = json_decode(file_get_contents($argv[1]), true); echo $row[$argv[2]] ?? "";' "$1" "$2"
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

# docker through the docker group, with an empty client config: only public images are pulled, and a host
# credential helper (docker-credential-desktop) must not be required for that.
docker_cmd() {
  local config
  config="${WORK_ROOT}/docker-config"
  mkdir -p "$config"
  [[ -f "$config/config.json" ]] || printf '{}\n' > "$config/config.json"
  local quoted
  printf -v quoted '%q ' "$@"
  sg docker -c "DOCKER_CONFIG=$(printf '%q' "$config") docker ${quoted}"
}

# The archive is built from the files git tracks (and new, not ignored ones) in packages/core, so an ignored
# build product (var/, vendor/, dist/) can never make a profile pass; .gitattributes export-ignore applies.
stage_package_archive() {
  local pkg_path="$1"
  local artifact_basename="$2"
  local staging
  staging="$(mktemp -d)"
  # A tracked file deleted in the working tree is still listed by git: stage what exists.
  (cd "$ROOT" && git ls-files -co --exclude-standard -- "${pkg_path#"$ROOT"/}") | sed "s|^${pkg_path#"$ROOT"/}/||" \
    | while IFS= read -r file; do if [[ -e "${pkg_path}/${file}" ]]; then printf '%s\n' "$file"; fi; done > "${staging}.files"
  rsync -a --files-from="${staging}.files" "$pkg_path/" "$staging/"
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
  find "$ARTIFACTS" -maxdepth 1 -name '*.zip' -delete
  stage_package_archive "${ROOT}/packages/core" "axiomasoft-chatom"
  php "${ROOT}/tests/Consumer/archive-check.php" "${ARTIFACTS}/axiomasoft-chatom-${PACKAGE_VERSION}.zip" "$ROOT" | tee "${ARTIFACTS}/archive-check.txt"
  php -r '
    foreach (glob($argv[1]."/*.zip") as $file) {
      echo basename($file), " ", hash_file("sha256", $file), "\n";
    }
  ' "$ARTIFACTS" > "${ARTIFACTS}/SHA256SUMS"
}

# chatom.modules of a profile, comma separated (acme-badge installs core and the external plugin only).
profile_modules() {
  local fragment="${PROJECTS}/$1/composer.json"
  if [[ "$1" == "acme-badge" ]]; then
    echo ""
    return 0
  fi
  [[ -f "$fragment" ]] || die "unknown profile: $1 (no ${fragment})"
  php -r '$data = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR); echo implode(",", $data["extra"]["chatom"]["modules"]);' "$fragment"
}

# Every module provider of the archive is discovered and loaded; activation alone decides what registers.
profile_providers() {
  case "$1" in
    acme-badge) echo "Chatom\\ChatomServiceProvider,${MODULE_PROVIDERS},Acme\\ChatomBadge\\BadgeServiceProvider" ;;
    *) echo "Chatom\\ChatomServiceProvider,${MODULE_PROVIDERS}" ;;
  esac
}

write_receipt() {
  local row_file="$1"
  local app_dir="$2"
  local status="$3"
  php "$ROOT/scripts/consumer-receipt.php" "$row_file" "$app_dir" "$status" "$ARTIFACTS" "$RECEIPTS"
}

# The deterministic smoke lines: boot evidence, then one line per check of the profile.
check_smoke_output() {
  local path="$1"
  local modules="$2"
  php -r '
    $output = file_get_contents($argv[1]);
    $modules = array_filter(explode(",", $argv[2]));
    $required = ["/^smoke: ok providers=[0-9]+ routes=[0-9]+$/m", "/^chatom-definitions-digest=[a-f0-9]{64}$/m", "/^chatom-settings=[0-9]+$/m",
      "/^core: send=ok history=ok read=ok$/m", "/^doctor: errors=0$/m"];
    $required[] = in_array("chatom.webhooks", $modules, true) ? "/^webhooks: register=ok relay=ok delivered=ok$/m" : "/^core: relay=ok$/m";
    foreach (["chatom.poll" => "/^poll: vote=ok$/m", "chatom.attachments" => "/^attachments: upload=ok type=image$/m",
      "chatom.voice-message" => "/^voice-message: upload=ok duration_ms=[0-9]+$/m", "chatom.forum" => "/^forum: create-topic=201$/m"] as $id => $line) {
      if (in_array($id, $modules, true)) {
        $required[] = $line;
      }
    }
    foreach ($required as $pattern) {
      if (! preg_match($pattern, $output)) {
        fwrite(STDERR, "smoke: missing {$pattern} in ".$argv[1]."\n");
        exit(1);
      }
    }
  ' "$path" "$modules"
}

# What the installed consumer proves about optional dependencies and the install mode; written into the app and
# copied into the receipt. Fails when chatom itself requires a module-only dependency or dev packages got installed.
record_runtime() {
  local app_dir="$1"
  local runtime="$2"
  local dependency
  : > "${app_dir}/runtime-why.txt"
  for dependency in "${OPTIONAL_DEPENDENCIES[@]}"; do
    printf '## %s\n' "$dependency" >> "${app_dir}/runtime-why.txt"
    (cd "$app_dir" && composer why "$dependency" --no-interaction 2>/dev/null || true) >> "${app_dir}/runtime-why.txt"
  done
  php -m > "${app_dir}/runtime-modules.txt"
  php -r '
    [$script, $app, $runtime, $deps] = $argv;
    $why = [];
    $current = null;
    foreach (file($app."/runtime-why.txt", FILE_IGNORE_NEW_LINES) as $line) {
      if (str_starts_with($line, "## ")) {
        $current = substr($line, 3);
        $why[$current] = [];
      } elseif ($current !== null && trim($line) !== "") {
        $why[$current][] = strtok(trim($line), " ");
      }
    }
    $modules = array_map("strtolower", array_map("trim", file($app."/runtime-modules.txt", FILE_IGNORE_NEW_LINES)));
    $installed = json_decode(file_get_contents($app."/vendor/composer/installed.json"), true, 512, JSON_THROW_ON_ERROR);
    $problems = [];
    foreach ($why as $dependency => $by) {
      if (in_array("axiomasoft/chatom", $by, true)) {
        $problems[] = "axiomasoft/chatom requires {$dependency}";
      }
    }
    if (($installed["dev"] ?? true) !== false || ($installed["dev-package-names"] ?? []) !== []) {
      $problems[] = "the consumer installed dev packages";
    }
    if ($runtime === "minimal") {
      foreach (["curl", "redis"] as $extension) {
        if (in_array($extension, $modules, true)) {
          $problems[] = "the minimal runtime has ext-{$extension}";
        }
      }
    }
    $record = ["runtime" => $runtime, "php" => PHP_VERSION, "php_modules" => array_values(array_filter($modules, static fn (string $m): bool => $m !== "" && $m[0] !== "[")),
      "optional_dependencies" => $why, "no_dev" => ($installed["dev"] ?? true) === false, "classmap_authoritative" => is_file($app."/vendor/composer/autoload_classmap.php")];
    file_put_contents($app."/runtime.json", json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    if ($problems !== []) {
      fwrite(STDERR, "runtime: ".implode("; ", $problems)."\n");
      exit(1);
    }
    echo "runtime: ", $runtime, " no-dev optional-dependencies-not-required-by-chatom\n";
  ' "$app_dir" "$runtime"
}

# Create, install and smoke one consumer in $app_dir (on the host, or inside the minimal image).
install_and_smoke() {
  local row_file="$1"
  local app_dir="$2"
  local profile laravel database runtime modules
  profile="$(row_field "$row_file" profile)"
  laravel="$(row_field "$row_file" laravel)"
  database="$(row_field "$row_file" database)"
  runtime="$(row_field "$row_file" runtime)"
  runtime="${runtime:-host}"
  modules="$(profile_modules "$profile")"

  if [[ "$database" == "sqlite" ]]; then
    export DB_CONNECTION=sqlite
    export DB_DATABASE="${app_dir}/database/database.sqlite"
  fi

  # Composer hooks bootstrap Laravel too: use this row's database from creation.
  composer create-project "laravel/laravel:${laravel}" "$app_dir" --prefer-dist --no-interaction --no-dev
  cd "$app_dir"
  composer config repositories.chatom-artifact artifact "$ARTIFACTS"
  composer config minimum-stability RC
  composer config prefer-stable true
  local reqs="axiomasoft/chatom"
  if [[ "$profile" == "acme-badge" ]]; then
    reqs="acme/chatom-badge"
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
  composer require "${reqs}:${PACKAGE_VERSION}" --no-interaction --with-all-dependencies --update-no-dev
  composer dump-autoload --no-dev --optimize --classmap-authoritative --no-interaction
  record_runtime "$app_dir" "$runtime"
  cp "$SMOKE_SRC" ./smoke.php

  export CHATOM_SMOKE_PROVIDERS="$(profile_providers "$profile")"
  # An installed module stays off until chatom.modules lists it; the profile lists its modules.
  export CHATOM_MODULES="$modules"
  printf '%s\n' '<?php' '' "return ['modules' => array_values(array_filter(explode(',', (string) env('CHATOM_MODULES', '')))), ];" > config/chatom.php
  php artisan chatom:install --no-interaction
  php artisan migrate --force --no-interaction
  php smoke.php > smoke-uncached.txt
  check_smoke_output smoke-uncached.txt "$modules"
  php artisan optimize --no-interaction
  test -f bootstrap/cache/chatom.php || die "chatom:optimize did not run under optimize"
  php smoke.php > smoke-optimized.txt
  check_smoke_output smoke-optimized.txt "$modules"
  php artisan optimize:clear --no-interaction
  test ! -f bootstrap/cache/chatom.php || die "chatom:clear did not run under optimize:clear"
  php smoke.php > smoke-cleared.txt
  check_smoke_output smoke-cleared.txt "$modules"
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
}

build_minimal_image() {
  if [[ " ${IMAGES_BUILT[*]:-} " == *" ${MINIMAL_IMAGE} "* ]]; then
    return 0
  fi
  log "building ${MINIMAL_IMAGE}"
  docker_cmd build -q -t "$MINIMAL_IMAGE" "${ROOT}/tests/Consumer/docker/minimal" >/dev/null
  IMAGES_BUILT+=("$MINIMAL_IMAGE")
}

# The row inside the minimal image: the repository is mounted read-only at its own path (artifacts, smoke and
# profiles keep their paths), the work root read-write, the host composer phar read-only.
run_in_minimal_image() {
  local row_file="$1"
  local app_dir="$2"
  local row_copy="${WORK_ROOT}/$(basename "$row_file")"
  local composer_bin
  composer_bin="$(readlink -f "$(command -v composer)")"
  cp "$row_file" "$row_copy"
  build_minimal_image
  mkdir -p "${WORK_ROOT}/home"
  docker_cmd run --rm --name "chatom-consumer-$(basename "$app_dir" | tr -c 'a-zA-Z0-9_.-' '-')" \
    --user "$(id -u):$(id -g)" \
    -e HOME="${WORK_ROOT}/home" -e COMPOSER_HOME="${WORK_ROOT}/home/.composer" -e CONSUMER_WORK_ROOT="$WORK_ROOT" \
    -v "${ROOT}:${ROOT}:ro" -v "${WORK_ROOT}:${WORK_ROOT}" -v "${composer_bin}:/usr/local/bin/composer:ro" \
    -w "$WORK_ROOT" "$MINIMAL_IMAGE" \
    bash "${ROOT}/scripts/test-consumer-install.sh" --inside "$row_copy" "$app_dir"
}

# A disposable PostgreSQL for a pgsql row when the caller did not provide one (CONSUMER_PGSQL_DOCKER=1).
PG_CONTAINER=""
start_postgres() {
  PG_CONTAINER="chatom-consumer-pgsql-$$"
  docker_cmd run -d --rm --name "$PG_CONTAINER" -e POSTGRES_USER=chatom -e POSTGRES_PASSWORD=secret -e POSTGRES_DB=chatom_consumer \
    -p 127.0.0.1::5432 postgres:16-alpine >/dev/null
  local port="" attempt
  for attempt in $(seq 1 60); do
    if docker_cmd exec "$PG_CONTAINER" pg_isready -U chatom -d chatom_consumer >/dev/null 2>&1; then
      port="$(docker_cmd port "$PG_CONTAINER" 5432/tcp | head -1 | sed 's/.*://')"
      break
    fi
    sleep 1
  done
  [[ -n "$port" ]] || die "postgres container ${PG_CONTAINER} did not become ready"
  export DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT="$port" DB_DATABASE=chatom_consumer DB_USERNAME=chatom DB_PASSWORD=secret
}

stop_postgres() {
  if [[ -n "$PG_CONTAINER" ]]; then
    docker_cmd rm -f "$PG_CONTAINER" >/dev/null 2>&1 || true
    PG_CONTAINER=""
    # The next pgsql row must start its own database, not inherit the address of this removed one.
    unset DB_CONNECTION DB_HOST DB_PORT DB_DATABASE DB_USERNAME DB_PASSWORD
  fi
}

run_row() {
  local row_file="$1"
  local row_id expect profile php laravel database runtime
  row_id="$(row_field "$row_file" id)"
  expect="$(row_field "$row_file" expect)"
  profile="$(row_field "$row_file" profile)"
  php="$(row_field "$row_file" php)"
  laravel="$(row_field "$row_file" laravel)"
  database="$(row_field "$row_file" database)"
  runtime="$(row_field "$row_file" runtime)"
  runtime="${runtime:-host}"

  if [[ "$expect" == "red" ]]; then
    write_receipt "$row_file" "$ROOT" "red"
    return 0
  fi

  if [[ "$runtime" == "host" ]]; then
    local actual_php
    actual_php="$(php -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;')"
    if [[ "$actual_php" != "$php" ]]; then
      die "${row_id} requires PHP ${php}, but the active CLI is PHP ${actual_php}; refusing a false green receipt"
    fi
  fi

  if [[ "$database" == "pgsql" && "${DB_CONNECTION:-}" != "pgsql" ]]; then
    if [[ "${CONSUMER_PGSQL_DOCKER:-}" == "1" ]]; then
      start_postgres
    elif [[ -n "${CONSUMER_ROW_ID:-}" ]]; then
      die "${row_id} needs PostgreSQL: set DB_CONNECTION=pgsql (and DB_*) or CONSUMER_PGSQL_DOCKER=1"
    else
      log "skip ${row_id}: postgres not configured (no receipt written)"
      return 0
    fi
  fi

  mkdir -p "$WORK_ROOT"
  local app_dir
  app_dir="$(mktemp -d "${WORK_ROOT}/${row_id}.XXXXXX")"
  guard_disposable_target "$app_dir"
  log "row ${row_id}: php=${php} laravel=${laravel} db=${database} profile=${profile} runtime=${runtime} modules=[$(profile_modules "$profile")]"

  if [[ "$runtime" == "minimal" ]]; then
    run_in_minimal_image "$row_file" "$app_dir"
  else
    (install_and_smoke "$row_file" "$app_dir")
  fi
  stop_postgres

  write_receipt "$row_file" "$app_dir" "green"
}

cleanup() {
  stop_postgres
  if [[ "${CONSUMER_KEEP_IMAGE:-}" != "1" && ${#IMAGES_BUILT[@]} -gt 0 ]]; then
    docker_cmd rmi -f "${IMAGES_BUILT[@]}" >/dev/null 2>&1 || true
  fi
}

main() {
  if [[ "${1:-}" == "--inside" ]]; then
    # Inside the minimal image: the artifacts are already built and the host writes the receipt.
    install_and_smoke "$2" "$3"
    return 0
  fi
  require_cmd composer
  require_cmd php
  require_cmd rsync
  require_cmd git
  guard_original_checkout
  trap cleanup EXIT
  build_artifacts
  mkdir -p "$RECEIPTS" "$WORK_ROOT"

  local rows
  rows="$(php "$ROOT/scripts/consumer-matrix-rows.php" "$MATRIX" "${CONSUMER_ROW_ID:-}")"
  while IFS= read -r row_file; do
    run_row "$row_file"
  done <<< "$rows"

  log "done"
}

main "$@"
