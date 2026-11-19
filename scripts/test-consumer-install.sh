#!/usr/bin/env bash
# Packed Laravel consumer matrix: the axiomasoft/chatom archive, installed no-dev with an authoritative
# classmap into disposable Laravel applications, one per row of tests/Consumer/matrix.json. A row's profile
# (tests/Consumer/projects/<profile>/composer.json) requires the package archives it installs; each row runs
# chatom:install, migrate and tests/Consumer/smoke.php uncached, after optimize and after optimize:clear.
#
#   CONSUMER_ROW_ID=<id>        run one row (an unknown id fails)
#   CONSUMER_PGSQL_DOCKER=1     give pgsql rows a disposable PostgreSQL container when DB_CONNECTION is not pgsql
#   CONSUMER_KEEP_IMAGE=1       keep the chatom-consumer-* images after the run
#   resolution_mode=lowest      Composer --prefer-lowest --prefer-stable against the initial core catalogue
#   scenario=forum-lifecycle    core, forum, caches, disable, remove, reinstall, uninstall, fresh schema
# Server lifecycle rows call scripts/test-consumer-db.sh. CONSUMER_DB_WRAPPER=1 means that wrapper already
# supplied an isolated loopback database. The wrapper flag alone does not authorize migration: the child
# still requires the sentinel, container identity, ownership label, mapped port and database name.
# A missing Forum source is not autoloadable from this workspace.
# Rows with "runtime": "minimal" run inside the chatom-consumer-php84-minimal image (tests/Consumer/docker/minimal):
# no ext-curl, no ext-redis. Docker is called through `sg docker -c`; images and containers are disposable.
set -euo pipefail
export COMPOSER_ROOT_VERSION="${COMPOSER_ROOT_VERSION:-1.0.0}"

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
MATRIX="${ROOT}/tests/Consumer/matrix.json"
PROJECTS="${ROOT}/tests/Consumer/projects"
ARTIFACTS=''
RECEIPTS="${CONSUMER_RECEIPTS_ROOT:-${ROOT}/tests/Consumer/receipts}"
WORK_ROOT="${CONSUMER_WORK_ROOT:-${ROOT}/var/consumer-work}"
SMOKE_SRC="${ROOT}/tests/Consumer/smoke.php"
MINIMAL_IMAGE="chatom-consumer-php84-minimal"
PACKAGE_VERSION="$(php -r 'echo json_decode(file_get_contents($argv[1]), true)["extra"]["chatom"]["packages"]["core"];' "${ROOT}/composer.json")"
# shellcheck source=scripts/consumer-archive.sh
source "${ROOT}/scripts/consumer-archive.sh"
# shellcheck source=scripts/consumer-workspace.sh
source "${ROOT}/scripts/consumer-workspace.sh"
# Dependencies only a module needs; the receipt records who requires each one in the installed consumer.
OPTIONAL_DEPENDENCIES=(ext-curl ext-fileinfo ext-redis symfony/process predis/predis)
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

# upper, pairwise and lowest are the only resolution modes. Anything else fails before install.
consumer_resolution_mode() {
  case "$1" in
    upper|pairwise|lowest) return 0 ;;
    *) printf 'unknown resolution mode: %s\n' "$1" >&2; return 1 ;;
  esac
}

# Writes stay under a disposable directory that carries .consumer-sentinel. The monorepo is not that directory.
consumer_guard_write() {
  local sentinel="$1" target="$2" real_sentinel real_target parent
  [[ -f "$sentinel/.consumer-sentinel" ]] || { printf 'missing ownership sentinel\n' >&2; return 1; }
  real_sentinel="$(cd "$sentinel" && pwd -P)"
  parent="$(dirname "$target")"
  [[ -d "$parent" ]] || { printf 'refusing to write outside the disposable sentinel: %s\n' "$target" >&2; return 1; }
  real_target="$(cd "$parent" && pwd -P)/$(basename "$target")"
  case "$real_target" in
    "$real_sentinel"/*) return 0 ;;
    *) printf 'refusing to write outside the disposable sentinel: %s\n' "$target" >&2; return 1 ;;
  esac
}

assert_no_workspace_fallback() {
  if ! php "$ROOT/scripts/consumer-matrix-rows.php" --assert-no-workspace-fallback "$1" "$ROOT"; then
    die "refusing workspace source fallback"
  fi
}

require_isolated_database() {
  local engine="$1"
  if [[ "$engine" == "sqlite" ]]; then
    return 0
  fi
  bash "$ROOT/scripts/test-consumer-db.sh" --check-identity "$engine"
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

build_artifacts() {
  mkdir -p "$ARTIFACTS"
  find "$ARTIFACTS" -maxdepth 1 -name '*.zip' -delete
  local manifest slug artifact_basename version
  for manifest in "$ROOT"/packages/*/composer.json; do
    slug="$(basename "$(dirname "$manifest")")"
    artifact_basename="axiomasoft-chatom-$slug"
    [[ "$slug" != core ]] || artifact_basename=axiomasoft-chatom
    version="$(php -r '$m = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR); echo $m["extra"]["chatom"]["packages"][$argv[2]] ?? throw new RuntimeException("Missing package version");' "$ROOT/composer.json" "$slug")"
    PACKAGE_VERSION="$version" stage_package_archive "$(dirname "$manifest")" "$artifact_basename"
  done
  stage_package_archive "$ROOT/examples/acme-badge" acme-chatom-badge
  stage_packman_archives
  php "${ROOT}/tests/Consumer/archive-check.php" "${ARTIFACTS}/axiomasoft-chatom-${PACKAGE_VERSION}.zip" "$ROOT" | tee "${ARTIFACTS}/archive-check.txt"
  php -r '
    foreach (glob($argv[1]."/*.zip") as $file) {
      echo basename($file), " ", hash_file("sha256", $file), "\n";
    }
  ' "$ARTIFACTS" > "${ARTIFACTS}/SHA256SUMS"
}

# Plugin ids of the packages a profile installs, comma separated: axiomasoft/chatom-<slug> is plugin chatom.<slug>
# (acme-badge installs core and the external plugin only).
profile_packages() {
  local fragment="${PROJECTS}/$1/composer.json"
  if [[ "$1" == "acme-badge" ]]; then
    echo ""
    return 0
  fi
  [[ -f "$fragment" ]] || die "unknown profile: $1 (no ${fragment})"
  php -r '$data = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR); $ids = []; foreach (array_keys($data["require"] ?? []) as $name) { if (str_starts_with($name, "axiomasoft/chatom-")) { $ids[] = "chatom.".substr($name, strlen("axiomasoft/chatom-")); } } echo implode(",", $ids);' "$fragment"
}

profile_requirements() {
  php -r '
    $path = $argv[1];
    $profile = is_file($path) ? json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR) : [];
    $requirements = $profile["require"] ?? ($argv[3] === "acme-badge" ? ["acme/chatom-badge" => "@release-version"] : []);
    if ($requirements === []) {
      throw new RuntimeException("Consumer profile has no requirements: ".$path);
    }
    $root = $argv[4];
    $metadata = json_decode(file_get_contents($root."/composer.json"), true, flags: JSON_THROW_ON_ERROR);
    $versions = [];
    foreach ($metadata["extra"]["chatom"]["packages"] as $slug => $version) {
      $manifest = json_decode(file_get_contents($root."/packages/".$slug."/composer.json"), true, flags: JSON_THROW_ON_ERROR);
      $versions[$manifest["name"]] = $version;
    }
    foreach ($requirements as $name => $constraint) {
      echo $name, ":", str_replace("@release-version", $versions[$name] ?? $argv[2], $constraint), "\n";
    }
  ' "$PROJECTS/$1/composer.json" "$PACKAGE_VERSION" "$1" "$ROOT"
}

# Installed package manifests describe exactly the providers available to this consumer.
profile_providers() {
  php -r '
    $installed = json_decode(file_get_contents($argv[1]."/vendor/composer/installed.json"), true, 512, JSON_THROW_ON_ERROR);
    $providers = [];
    foreach ($installed["packages"] ?? $installed as $package) {
      array_push($providers, ...($package["extra"]["laravel"]["providers"] ?? []));
    }
    echo implode(",", array_unique($providers));
  ' "$1"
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
  local packages="$2"
  php -r '
    $output = file_get_contents($argv[1]);
    $packages = array_filter(explode(",", $argv[2]));
    $required = ["/^smoke: ok providers=[0-9]+ routes=[0-9]+$/m", "/^chatom-definitions-digest=[a-f0-9]{64}$/m", "/^chatom-settings=[0-9]+$/m",
      "/^core: send=ok history=ok read=ok$/m", "/^doctor: errors=0$/m"];
    $required[] = in_array("chatom.webhooks", $packages, true) ? "/^webhooks: register=ok relay=ok delivered=ok$/m" : "/^core: relay=ok$/m";
    foreach (["chatom.poll" => "/^poll: vote=ok$/m", "chatom.attachments" => "/^attachments: upload=ok type=image$/m",
      "chatom.voice-message" => "/^voice-message: upload=ok duration_ms=[0-9]+$/m", "chatom.forum" => "/^forum: create-topic=201$/m"] as $id => $line) {
      if (in_array($id, $packages, true)) {
        $required[] = $line;
      }
    }
    foreach ($required as $pattern) {
      if (! preg_match($pattern, $output)) {
        fwrite(STDERR, "smoke: missing {$pattern} in ".$argv[1]."\n");
        exit(1);
      }
    }
  ' "$path" "$packages"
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
    [, $app, $runtime] = $argv;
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
      "optional_dependencies" => $why, "no_dev" => ($installed["dev"] ?? true) === false, "classmap_authoritative" => str_contains((string) @file_get_contents($app."/vendor/composer/autoload_real.php"), "setClassMapAuthoritative(true)")];
    file_put_contents($app."/runtime.json", json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    if ($problems !== []) {
      fwrite(STDERR, "runtime: ".implode("; ", $problems)."\n");
      exit(1);
    }
    echo "runtime: ", $runtime, " no-dev optional-dependencies-not-required-by-chatom\n";
  ' "$app_dir" "$runtime"
}

lifecycle_record_command() {
  local report="$1" stage="$2" code="$3" name="$4"
  php -r '
    [, $path, $stage, $code, $name] = $argv;
    $report = is_file($path) ? json_decode((string) file_get_contents($path), true) : [];
    if (!is_array($report)) { $report = []; }
    $commands = is_array($report["commands"] ?? null) ? $report["commands"] : [];
    $commands[] = ["stage" => $stage, "name" => $name, "exit" => (int) $code];
    $report["commands"] = $commands;
    file_put_contents($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
  ' "$report" "$stage" "$code" "$name"
}

lifecycle_exec() {
  local report="$1" stage="$2"
  shift 2
  set +e
  "$@"
  local code=$?
  set -e
  lifecycle_record_command "$report" "$stage" "$code" "$*"
  return "$code"
}

# Create, install and smoke one consumer in $app_dir (on the host, or inside the minimal image).
install_and_smoke() {
  local row_file="$1"
  local app_dir="$2"
  local profile laravel database runtime packages
  profile="$(row_field "$row_file" profile)"
  laravel="$(row_field "$row_file" laravel)"
  database="$(row_field "$row_file" database)"
  runtime="$(row_field "$row_file" runtime)"
  runtime="${runtime:-host}"
  packages="$(profile_packages "$profile")"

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
  local requirements=() requirement_lines mode composer_flags
  mode="$(row_field "$row_file" resolution_mode)"
  consumer_resolution_mode "$mode"
  requirement_lines="$(profile_requirements "$profile")"
  mapfile -t requirements <<< "$requirement_lines"
  composer_flags=(--no-interaction --with-all-dependencies --update-no-dev)
  if [[ "$mode" == "lowest" ]]; then
    composer config platform.php "$(php -r 'echo PHP_VERSION;')"
    php "$ROOT/scripts/consumer-matrix-rows.php" --check-minimum "$ROOT" "$row_file" "$ARTIFACTS" "$app_dir/minimum.json"
    composer_flags+=(--prefer-lowest --prefer-stable)
  fi
  composer require "${requirements[@]}" "${composer_flags[@]}"
  assert_no_workspace_fallback "$app_dir"
  composer dump-autoload --no-dev --optimize --classmap-authoritative --no-interaction
  record_runtime "$app_dir" "$runtime"
  cp "$SMOKE_SRC" ./smoke.php

  export CHATOM_SMOKE_PROVIDERS="$(profile_providers "$app_dir")"
  # An installed package runs; the profile installs its packages, so the smoke expects exactly those plugin ids.
  export CHATOM_PACKAGES="$packages"
  php artisan chatom:install --no-interaction
  php artisan migrate --force --no-interaction
  # The getting-started walkthrough checks the install with these two commands.
  php artisan config:show chatom --no-interaction > /dev/null
  php artisan migrate:status --no-interaction > /dev/null
  php smoke.php > smoke-uncached.txt
  check_smoke_output smoke-uncached.txt "$packages"
  # Measure in the actual installed no-dev consumer before caches are enabled.
  php -d display_errors=stderr "$ROOT/scripts/observe-installed-package.php" "$app_dir" > package-budgets.json
  php artisan optimize --no-interaction
  test -f bootstrap/cache/chatom.php || die "chatom:optimize did not run under optimize"
  php smoke.php > smoke-optimized.txt
  check_smoke_output smoke-optimized.txt "$packages"
  php artisan optimize:clear --no-interaction
  test ! -f bootstrap/cache/chatom.php || die "chatom:clear did not run under optimize:clear"
  php smoke.php > smoke-cleared.txt
  check_smoke_output smoke-cleared.txt "$packages"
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
MINIMAL_CONTAINER=""
run_in_minimal_image() {
  local row_file="$1"
  local app_dir="$2"
  local composer_bin
  composer_bin="$(readlink -f "$(command -v composer)")"
  build_minimal_image
  local minimal_home
  minimal_home="$(mktemp -d "${WORK_ROOT}/minimal-home.XXXXXX")"
  consumer_work_track "$minimal_home"
  local row_copy="${minimal_home}/$(basename "$row_file")"
  cp "$row_file" "$row_copy"
  MINIMAL_CONTAINER="chatom-consumer-$(basename "$app_dir" | tr -c 'a-zA-Z0-9_.-' '-')"
  docker_cmd run --rm --name "$MINIMAL_CONTAINER" \
    --user "$(id -u):$(id -g)" \
    -e HOME="$minimal_home" -e COMPOSER_HOME="$minimal_home/.composer" -e CONSUMER_WORK_ROOT="$WORK_ROOT" \
    -e CONSUMER_ARTIFACTS_ROOT="$ARTIFACTS" \
    -v "${ROOT}:${ROOT}:ro" -v "${WORK_ROOT}:${WORK_ROOT}" -v "${composer_bin}:/usr/local/bin/composer:ro" \
    -w "$WORK_ROOT" "$MINIMAL_IMAGE" \
    bash "${ROOT}/scripts/test-consumer-install.sh" --inside "$row_copy" "$app_dir"
  MINIMAL_CONTAINER=""
  consumer_work_cleanup "$minimal_home"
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

# One disposable database: core only, then the forum archive, caches, disable, code removal,
# reinstall, component uninstall, and a fresh forum schema. Core data is hashed between stages.
install_forum_lifecycle() {
  local row_file="$1"
  local app_dir="$2"
  local laravel database
  laravel="$(row_field "$row_file" laravel)"
  database="$(row_field "$row_file" database)"
  require_isolated_database "$database"
  consumer_guard_write "$WORK_ROOT" "$app_dir/.consumer-write"

  if [[ "$database" == "sqlite" ]]; then
    export DB_CONNECTION=sqlite
    export DB_DATABASE="${app_dir}/database/database.sqlite"
  fi

  composer create-project "laravel/laravel:${laravel}" "$app_dir" --prefer-dist --no-interaction --no-dev
  cd "$app_dir"
  composer config repositories.chatom-artifact artifact "$ARTIFACTS"
  composer config minimum-stability RC
  composer config prefer-stable true
  if [[ "$database" == "sqlite" ]]; then
    mkdir -p database
    touch "$DB_DATABASE"
  fi
  cp "$ROOT/tests/Consumer/lifecycle.php" "$ROOT/tests/Consumer/lifecycle-rules.php" "$ROOT/tests/Consumer/lifecycle-actors.php" .
  php -r '
    $archives = [];
    foreach (glob($argv[2]."/*.zip") ?: [] as $zip) {
      $archives[basename($zip)] = hash_file("sha256", $zip);
    }
    $source = trim((string) shell_exec("git -C ".escapeshellarg($argv[1])." rev-parse HEAD"));
    file_put_contents($argv[3], json_encode(["source_sha" => $source, "archives" => $archives], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
  ' "$ROOT" "$ARTIFACTS" "$app_dir/lifecycle-identities.json"
  local report="$app_dir/lifecycle-report.json"
  lifecycle_exec "$report" core-only composer require "axiomasoft/chatom:${PACKAGE_VERSION}" --no-interaction --with-all-dependencies --update-no-dev
  lifecycle_exec "$report" core-only assert_no_workspace_fallback "$app_dir"
  lifecycle_exec "$report" core-only composer dump-autoload --no-dev --optimize --classmap-authoritative --no-interaction
  lifecycle_exec "$report" core-only record_runtime "$app_dir" host
  lifecycle_exec "$report" core-only php artisan chatom:install --no-interaction
  lifecycle_exec "$report" core-only php artisan migrate --force --no-interaction
  lifecycle_exec "$report" core-only php lifecycle.php core-only | tee lifecycle-core-only.txt
  grep -q 'forum-source=unautoloadable' lifecycle-core-only.txt || die "missing Forum source is not autoloadable"

  lifecycle_exec "$report" forum-installed composer require "axiomasoft/chatom-forum:${PACKAGE_VERSION}" --no-interaction --with-all-dependencies --update-no-dev
  lifecycle_exec "$report" forum-installed assert_no_workspace_fallback "$app_dir"
  lifecycle_exec "$report" forum-installed composer dump-autoload --no-dev --optimize --classmap-authoritative --no-interaction
  lifecycle_exec "$report" forum-installed php artisan chatom:schema:sync --no-interaction
  lifecycle_exec "$report" forum-installed php artisan migrate --force --no-interaction
  lifecycle_exec "$report" forum-installed php lifecycle.php forum-installed
  lifecycle_exec "$report" cache-parity php artisan optimize --no-interaction
  lifecycle_exec "$report" cache-parity php lifecycle.php cache-parity
  lifecycle_exec "$report" cache-parity-cleared php artisan optimize:clear --no-interaction
  lifecycle_exec "$report" cache-parity-cleared php lifecycle.php cache-parity-cleared

  lifecycle_exec "$report" disabled-retain php lifecycle.php set-disabled
  lifecycle_exec "$report" disabled-retain php artisan optimize:clear --no-interaction
  lifecycle_exec "$report" disabled-retain php lifecycle.php disabled-retain
  lifecycle_exec "$report" disabled-retain php lifecycle.php clear-disabled
  lifecycle_exec "$report" code-removed php artisan route:cache --no-interaction
  cp bootstrap/cache/routes*.php lifecycle-stale-routes.php
  lifecycle_exec "$report" code-removed php artisan route:clear --no-interaction
  lifecycle_exec "$report" code-removed composer remove axiomasoft/chatom-forum --no-interaction --update-no-dev
  lifecycle_exec "$report" code-removed composer dump-autoload --no-dev --optimize --classmap-authoritative --no-interaction
  lifecycle_exec "$report" code-removed php artisan optimize:clear --no-interaction
  lifecycle_exec "$report" code-removed php artisan route:cache --no-interaction
  lifecycle_exec "$report" code-removed php lifecycle.php code-removed
  lifecycle_exec "$report" code-removed php artisan route:clear --no-interaction

  lifecycle_exec "$report" reinstalled composer require "axiomasoft/chatom-forum:${PACKAGE_VERSION}" --no-interaction --with-all-dependencies --update-no-dev
  lifecycle_exec "$report" reinstalled assert_no_workspace_fallback "$app_dir"
  lifecycle_exec "$report" reinstalled composer dump-autoload --no-dev --optimize --classmap-authoritative --no-interaction
  lifecycle_exec "$report" reinstalled php artisan chatom:schema:sync --no-interaction
  lifecycle_exec "$report" reinstalled php artisan migrate --force --no-interaction | tee migrate-reinstall.txt
  lifecycle_exec "$report" reinstalled php lifecycle.php reinstalled
  lifecycle_exec "$report" uninstall-component php lifecycle.php uninstall-component

  lifecycle_exec "$report" core-after-removal composer remove axiomasoft/chatom-forum --no-interaction --update-no-dev
  lifecycle_exec "$report" core-after-removal composer dump-autoload --no-dev --optimize --classmap-authoritative --no-interaction
  lifecycle_exec "$report" core-after-removal php artisan optimize:clear --no-interaction
  lifecycle_exec "$report" core-after-removal php lifecycle.php core-after-removal

  lifecycle_exec "$report" fresh-reinstall composer require "axiomasoft/chatom-forum:${PACKAGE_VERSION}" --no-interaction --with-all-dependencies --update-no-dev
  lifecycle_exec "$report" fresh-reinstall assert_no_workspace_fallback "$app_dir"
  lifecycle_exec "$report" fresh-reinstall composer dump-autoload --no-dev --optimize --classmap-authoritative --no-interaction
  lifecycle_exec "$report" fresh-reinstall php artisan chatom:schema:sync --no-interaction
  lifecycle_exec "$report" fresh-reinstall php artisan migrate --force --no-interaction
  lifecycle_exec "$report" fresh-reinstall php lifecycle.php fresh-reinstall
  lifecycle_exec "$report" fresh-reinstall record_runtime "$app_dir" host
}

run_row() {
  local row_file="$1"
  local row_id expect profile php laravel database runtime mode scenario
  row_id="$(row_field "$row_file" id)"
  expect="$(row_field "$row_file" expect)"
  profile="$(row_field "$row_file" profile)"
  php="$(row_field "$row_file" php)"
  laravel="$(row_field "$row_file" laravel)"
  database="$(row_field "$row_file" database)"
  runtime="$(row_field "$row_file" runtime)"
  mode="$(row_field "$row_file" resolution_mode)"
  scenario="$(row_field "$row_file" scenario)"
  runtime="${runtime:-host}"
  scenario="${scenario:-install}"
  consumer_resolution_mode "$mode"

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

  if [[ "$scenario" == "forum-lifecycle" && "$database" != "sqlite" && "${DB_CONNECTION:-}" != "$database" ]]; then
    die "${row_id} needs scripts/test-consumer-db.sh; refusing to fall back"
  fi

  if [[ "$database" == "mysql" && "${DB_CONNECTION:-}" != "mysql" ]]; then
    die "${row_id} needs the isolated MySQL wrapper (scripts/test-consumer-db.sh); refusing to fall back"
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
  [[ -f "$WORK_ROOT/.consumer-sentinel" ]] || : > "$WORK_ROOT/.consumer-sentinel"
  local app_dir
  app_dir="$(mktemp -d "${WORK_ROOT}/${row_id}.XXXXXX")"
  guard_disposable_target "$app_dir"
  consumer_work_track "$app_dir"
  log "row ${row_id}: php=${php} laravel=${laravel} db=${database} profile=${profile} runtime=${runtime} scenario=${scenario} mode=${mode} packages=[$(profile_packages "$profile")]"

  if [[ "$runtime" == "minimal" ]]; then
    run_in_minimal_image "$row_file" "$app_dir"
  elif [[ "$scenario" == "forum-lifecycle" ]]; then
    (install_forum_lifecycle "$row_file" "$app_dir")
  else
    (install_and_smoke "$row_file" "$app_dir")
  fi
  stop_postgres

  write_receipt "$row_file" "$app_dir" "green"
  consumer_work_cleanup "$app_dir"
}

cleanup() {
  local status=$?
  if [[ -n "${MINIMAL_CONTAINER:-}" ]]; then
    docker_cmd rm -f "$MINIMAL_CONTAINER" >/dev/null 2>&1 || true
    MINIMAL_CONTAINER=""
  fi
  stop_postgres
  if [[ "${CONSUMER_KEEP_IMAGE:-}" != "1" && ${#IMAGES_BUILT[@]} -gt 0 ]]; then
    docker_cmd rmi -f "${IMAGES_BUILT[@]}" >/dev/null 2>&1 || true
  fi
  consumer_work_cleanup || status=1
  if [[ "${CONSUMER_DB_WRAPPER:-}" != "1" ]]; then
    rm -rf -- "${WORK_ROOT}/docker-config" "${TMPDIR:-/tmp}/chatom-consumer-rows" 2>/dev/null || true
  fi
  return "$status"
}

main() {
  if [[ "${1:-}" == "--inside" ]]; then
    # Inside the minimal image: the artifacts are already built and the host writes the receipt.
    ARTIFACTS="${CONSUMER_ARTIFACTS_ROOT:?missing owning artifact directory}"
    install_and_smoke "$2" "$3"
    return 0
  fi
  require_cmd composer
  require_cmd php
  require_cmd rsync
  require_cmd git
  guard_original_checkout
  trap 'exit 143' INT TERM
  trap cleanup EXIT
  mkdir -p "$RECEIPTS" "$WORK_ROOT"
  WORK_ROOT="$(cd "$WORK_ROOT" && pwd -P)"
  if [[ -n "${CONSUMER_ARTIFACTS_ROOT:-}" && -d "${CONSUMER_ARTIFACTS_ROOT}" ]]; then
    ARTIFACTS="$CONSUMER_ARTIFACTS_ROOT"
  else
    ARTIFACTS="$(mktemp -d "${WORK_ROOT}/php-artifacts.XXXXXX")"
    consumer_work_track "$ARTIFACTS"
    build_artifacts
  fi

  mkdir -p "$WORK_ROOT"
  [[ -f "$WORK_ROOT/.consumer-sentinel" ]] || : > "$WORK_ROOT/.consumer-sentinel"
  local rows scenario database row_id
  rows="$(php "$ROOT/scripts/consumer-matrix-rows.php" "$MATRIX" "${CONSUMER_ROW_ID:-}")"
  while IFS= read -r row_file; do
    scenario="$(row_field "$row_file" scenario)"
    database="$(row_field "$row_file" database)"
    row_id="$(row_field "$row_file" id)"
    if [[ "$database" != "sqlite" && "${CONSUMER_DB_WRAPPER:-}" != "1" ]]; then
      CONSUMER_ARTIFACTS_ROOT="$ARTIFACTS" bash "$ROOT/scripts/test-consumer-db.sh" "$database" --row "$row_id"
      continue
    fi
    run_row "$row_file"
  done <<< "$rows"

  log "done"
}

if [[ "${BASH_SOURCE[0]}" == "$0" ]]; then
  main "$@"
fi
