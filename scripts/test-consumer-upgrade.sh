#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
LEGACY_REF="bf1710d70ec221d29238fe91e82c3dfeea0ca37a"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/chatom-upgrade.XXXXXX")"
ARTIFACTS="${WORK}/artifacts"
APP="${WORK}/app"
UPGRADE_DATABASE="${CHATOM_UPGRADE_DB:-sqlite}"
UPGRADE_LARAVEL="${CHATOM_UPGRADE_LARAVEL:-13}"
UPGRADE_ID_STRATEGY="${CHATOM_UPGRADE_ID_STRATEGY:-uuid7}"
RECEIPTS="${CHATOM_UPGRADE_RECEIPT_DIR:-${ROOT}/tests/Consumer/receipts}"
mkdir -p "$ARTIFACTS"

if [[ "$UPGRADE_DATABASE" != sqlite && "$UPGRADE_DATABASE" != pgsql ]]; then
  echo "CHATOM_UPGRADE_DB must be sqlite or pgsql" >&2
  exit 1
fi

if [[ "$UPGRADE_LARAVEL" != 11 && "$UPGRADE_LARAVEL" != 12 && "$UPGRADE_LARAVEL" != 13 ]]; then
  echo "CHATOM_UPGRADE_LARAVEL must be 11, 12 or 13" >&2
  exit 1
fi

if [[ "$UPGRADE_ID_STRATEGY" != uuid7 && "$UPGRADE_ID_STRATEGY" != ulid && "$UPGRADE_ID_STRATEGY" != bigint ]]; then
  echo "CHATOM_UPGRADE_ID_STRATEGY must be uuid7, ulid or bigint" >&2
  exit 1
fi

if [[ "$UPGRADE_DATABASE" == pgsql && "${DB_DATABASE:-}" != *_test ]]; then
  echo "PostgreSQL upgrade requires a disposable DB_DATABASE ending in _test" >&2
  exit 1
fi

archive_package() {
  local source="$1" basename="$2" version="$3" staging
  staging="$(mktemp -d "${WORK}/stage.XXXXXX")"
  rsync -a --prune-empty-dirs --exclude '.git' --exclude 'vendor' --exclude 'node_modules' "$source/" "$staging/"
  php -r '$p=$argv[1]; $j=json_decode(file_get_contents($p),true,512,JSON_THROW_ON_ERROR); $j["version"]=$argv[2]; file_put_contents($p,json_encode($j,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");' "$staging/composer.json" "$version"
  touch -t 202001010000 "$staging/composer.json"
  (cd "$staging" && composer archive --format=zip --dir="$ARTIFACTS" --file="${basename}-${version}" >/dev/null)
}

mkdir -p "${WORK}/legacy"
git -C "$ROOT" archive "$LEGACY_REF" packages/core | tar -x -C "${WORK}/legacy"
archive_package "${WORK}/legacy/packages/core" axioma-studio-chatom 0.1.0
archive_package "${ROOT}/packages/core" axioma-studio-chatom 0.1.1
archive_package "${ROOT}/packages/attachments" axioma-studio-chatom-attachments 0.1.1
archive_package "${ROOT}/packages/delivery" axioma-studio-chatom-delivery 0.1.1

composer create-project "laravel/laravel:^${UPGRADE_LARAVEL}.0" "$APP" --prefer-dist --no-interaction --quiet
(
  cd "$APP"
  export CHATOM_ID_STRATEGY="$UPGRADE_ID_STRATEGY"
  composer config repositories.chatom-artifact artifact "$ARTIFACTS"
  composer require 'axioma-studio/chatom:0.1.0' --no-interaction --quiet
  if [[ "$UPGRADE_DATABASE" == sqlite ]]; then
    export DB_CONNECTION=sqlite DB_DATABASE="${APP}/database/database.sqlite"
    touch "$DB_DATABASE"
  else
    export DB_CONNECTION=pgsql
  fi
  php artisan migrate --force --quiet
  cp "${ROOT}/tests/Consumer/upgrade.php" ./upgrade.php
  php upgrade.php seed
  composer require 'axioma-studio/chatom:0.1.1' 'axioma-studio/chatom-attachments:0.1.1' 'axioma-studio/chatom-delivery:0.1.1' --with-all-dependencies --no-interaction --quiet
  php artisan migrate --force --quiet
  php upgrade.php verify
)

mkdir -p "$RECEIPTS"
php -r '
  [$script, $directory, $artifacts, $laravel, $database, $strategy, $legacy] = $argv;
  $php = PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;
  $hashes = [];
  foreach (glob($artifacts."/*.zip") as $archive) {
    $hashes[basename($archive)] = hash_file("sha256", $archive);
  }
  ksort($hashes);
  $receipt = [
    "id" => "upgrade-php".str_replace(".", "", $php)."-l".$laravel."-".$database."-".$strategy,
    "status" => "green",
    "php_cli" => PHP_VERSION,
    "laravel_requested" => $laravel,
    "database" => $database,
    "id_strategy" => $strategy,
    "legacy_ref" => $legacy,
    "archive_sha256" => $hashes,
    "observed_at" => gmdate("c"),
  ];
  $path = $directory."/".$receipt["id"].".json";
  file_put_contents($path, json_encode($receipt, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
  echo "receipt: ".$path."\n";
' "$RECEIPTS" "$ARTIFACTS" "$UPGRADE_LARAVEL" "$UPGRADE_DATABASE" "$UPGRADE_ID_STRATEGY" "$LEGACY_REF"

printf 'populated extraction upgrade passed on Laravel %s/%s/id=%s (legacy core %s -> core/attachments/delivery 0.1.1)\n' "$UPGRADE_LARAVEL" "$UPGRADE_DATABASE" "$UPGRADE_ID_STRATEGY" "$LEGACY_REF"
