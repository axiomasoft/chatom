#!/usr/bin/env bash
# Build the P12.1 release-candidate archives once. Does not publish or tag.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
VERSION="${CANDIDATE_VERSION:-0.5.0}"
DIST="${ROOT}/dist/p12.1"
PHP_DIST="${DIST}/php"
NPM_DIST="${DIST}/npm"
FINDINGS="${ROOT}/plans/archive/2026.09.22-№1-CHATOM-PRODUCT-FOUNDATION/findings/P12"

log() { printf '[p12.1] %s\n' "$*"; }
die() { log "ERROR: $*"; exit 1; }

require_cmd() {
  command -v "$1" >/dev/null 2>&1 || die "missing command: $1"
}

stage_php_archive() {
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
  ' "$staging/composer.json" "$VERSION"
  touch -t 202001010000 "$staging/composer.json"
  mkdir -p "$PHP_DIST"
  (cd "$staging" && composer archive --format=zip --dir="$PHP_DIST" --file="${artifact_basename}-${VERSION}" >/dev/null)
  rm -rf "$staging"
}

rewrite_npm_manifest() {
  local path="$1"
  php -r '
    $path = $argv[1];
    $version = $argv[2];
    $data = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    $data["version"] = $version;
    foreach (["dependencies", "peerDependencies", "optionalDependencies"] as $key) {
      if (!isset($data[$key]) || !is_array($data[$key])) {
        continue;
      }
      foreach ($data[$key] as $name => $constraint) {
        if (str_starts_with((string) $name, "@chatom/") && in_array($constraint, ["*", "workspace:*"], true)) {
          $data[$key][$name] = $version;
        }
      }
    }
    unset($data["devDependencies"]);
    file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
  ' "$path" "$VERSION"
}

pack_npm() {
  local src="$1"
  local staging
  staging="$(mktemp -d)"
  rsync -a --exclude '.git' --exclude 'node_modules' --exclude 'src' --exclude 'tests' \
    --exclude '__tests__' --exclude '*.tsbuildinfo' "$src/" "$staging/"
  [[ -f "$staging/package.json" ]] || die "missing package.json in $src"
  rewrite_npm_manifest "$staging/package.json"
  mkdir -p "$NPM_DIST"
  (cd "$staging" && npm pack --pack-destination "$NPM_DIST" >/dev/null)
  rm -rf "$staging"
}

build_php() {
  mkdir -p "$PHP_DIST"
  stage_php_archive "${ROOT}/packages/core" "axioma-studio-chatom"
  stage_php_archive "${ROOT}/packages/full" "axioma-studio-chatom-full"
  stage_php_archive "${ROOT}/packages/delivery" "axioma-studio-chatom-delivery"
  stage_php_archive "${ROOT}/packages/attachments" "axioma-studio-chatom-attachments"
  stage_php_archive "${ROOT}/packages/presence" "axioma-studio-chatom-presence"
  stage_php_archive "${ROOT}/packages/search" "axioma-studio-chatom-search"
  stage_php_archive "${ROOT}/packages/push" "axioma-studio-chatom-push"
  stage_php_archive "${ROOT}/packages/forum" "chatom-forum"
  stage_php_archive "${ROOT}/packages/poll" "chatom-poll"
  stage_php_archive "${ROOT}/packages/voice" "chatom-voice"
}

build_npm() {
  require_cmd npm
  require_cmd node
  (
    cd "${ROOT}/clients"
    if [[ ! -d node_modules ]]; then
      if [[ -f package-lock.json ]]; then
        npm ci
      else
        npm install
      fi
    fi
    npm run build --workspace=@chatom/client
    npm run build --workspace=@chatom/vue
    npm run build --workspace=@chatom/forum
    npm run build --workspace=@chatom/react
    npm run build --workspace=@chatom/poll
    npm run build --workspace=@chatom/voice
    npm run build --workspace=@chatom/widget
  )
  mkdir -p "$NPM_DIST"
  pack_npm "${ROOT}/clients/client"
  pack_npm "${ROOT}/clients/vue"
  pack_npm "${ROOT}/clients/forum"
  pack_npm "${ROOT}/clients/react"
  pack_npm "${ROOT}/clients/poll"
  pack_npm "${ROOT}/clients/voice"
  pack_npm "${ROOT}/clients/widget"
}

write_sums() {
  mkdir -p "$DIST"
  php -r '
    $dir = $argv[1];
    $out = $argv[2];
    $lines = [];
    foreach (["php", "npm"] as $kind) {
      $path = $dir."/".$kind;
      if (!is_dir($path)) {
        continue;
      }
      foreach (scandir($path) ?: [] as $name) {
        if (!str_ends_with($name, ".zip") && !str_ends_with($name, ".tgz")) {
          continue;
        }
        $file = $path."/".$name;
        $rel = $kind."/".$name;
        $lines[] = hash_file("sha256", $file)."  ".$rel;
      }
    }
    sort($lines);
    file_put_contents($out, implode("\n", $lines)."\n");
  ' "$DIST" "${DIST}/SHA256SUMS"
  mkdir -p "$FINDINGS"
  cp "${DIST}/SHA256SUMS" "${FINDINGS}/SHA256SUMS"
}

main() {
  require_cmd php
  require_cmd composer
  require_cmd rsync
  mkdir -p "$PHP_DIST" "$NPM_DIST" "$FINDINGS"
  build_php
  build_npm
  write_sums
  php "${ROOT}/scripts/p12-candidate-gate.php" --write-manifest
  log "candidate ${VERSION} frozen under dist/p12.1"
}

main "$@"
