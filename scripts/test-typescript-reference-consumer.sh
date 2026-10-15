#!/usr/bin/env bash
# Packed TypeScript + forum consumer. Installs only the npm-pack tarball of @axiomasoft/chatom.
# Then the subpath consumers (O3.5): tests/Consumers/TypeScript/fixtures/packed/src/<consumer>.ts each import one
# subpath set of the tarball; they are type-checked with tsc and bundled with esbuild, and the bundle graph of each
# is checked (headless entries reach no Vue/React/laravel-echo/module code, a module entry no other module).
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ARTIFACTS="${ROOT}/var/npm-pack"
RECEIPTS="${ROOT}/tests/Consumers/TypeScript/receipts"
WORK_ROOT="${CONSUMER_WORK_ROOT:-${ROOT}/var/consumer-work}"
SCENARIO="${ROOT}/examples/typescript-chat/scenarios.mjs"
SUBPATH_FIXTURES="${ROOT}/tests/Consumers/TypeScript/fixtures/packed"

log() { printf '[ts-consumer] %s\n' "$*"; }
die() { log "ERROR: $*"; exit 1; }

require_cmd() {
  command -v "$1" >/dev/null 2>&1 || die "missing command: $1"
}

pack_workspace() {
  mkdir -p "$ARTIFACTS"
  (
    cd "$ROOT"
    pnpm install --frozen-lockfile
    pnpm --filter @axiomasoft/chatom build
    pnpm --filter @axiomasoft/chatom pack --pack-destination "$ARTIFACTS"
  )
}

assert_tarball() {
  local tgz="$1"
  local dist_entry="$2"
  local listing
  listing="$(tar -tzf "$tgz")"
  printf '%s\n' "$listing" | grep -F -- "$dist_entry" >/dev/null \
    || die "${tgz} missing ${dist_entry}"
  if printf '%s\n' "$listing" | grep -E '^package/(src|js)/' >/dev/null; then
    die "${tgz} contains sources; packed proof must be dist exports"
  fi
}

# The version the workspace resolved for a package, so the consumer installs what the package was built against.
workspace_version() {
  (cd "${ROOT}/packages/core" && node -p "require(require.resolve('$1/package.json', { paths: [process.cwd(), require.resolve('vite')] })).version")
}

run_subpath_consumers() {
  local client_tgz="$1"
  local app_dir="$2"
  local vue react types_react types_react_dom typescript esbuild
  vue="$(workspace_version vue)"
  react="$(workspace_version react)"
  types_react="$(workspace_version @types/react)"
  types_react_dom="$(workspace_version @types/react-dom)"
  typescript="$(cd "$ROOT" && node -p "require('typescript/package.json').version")"
  esbuild="$(workspace_version esbuild)"
  cp -R "${SUBPATH_FIXTURES}/." "$app_dir/"
  (
    cd "$app_dir"
    npm init -y >/dev/null
    npm pkg set type=module >/dev/null
    npm install --no-audit --no-fund "$client_tgz" "vue@${vue}" "react@${react}" "react-dom@${react}" \
      "@types/react@${types_react}" "@types/react-dom@${types_react_dom}" "typescript@${typescript}" "esbuild@${esbuild}"
    npx --no-install tsc -p tsconfig.json
    node check-graph.mjs > graph.json
  ) || die "subpath consumers failed; see ${app_dir}/graph.json"
}

main() {
  require_cmd npm
  require_cmd pnpm
  require_cmd node
  require_cmd tar
  [[ -f "$SCENARIO" ]] || die "missing ${SCENARIO}"

  mkdir -p "$WORK_ROOT" "$RECEIPTS"
  pack_workspace

  local client_tgz
  client_tgz="${ARTIFACTS}/axiomasoft-chatom-1.0.0-rc.1.tgz"
  [[ -f "$client_tgz" ]] || die "missing client tarball"
  assert_tarball "$client_tgz" "package/dist/core/index.js"
  assert_tarball "$client_tgz" "package/dist/vue/index.js"
  assert_tarball "$client_tgz" "package/dist/react/index.js"
  assert_tarball "$client_tgz" "package/dist/widget/chatom-widget.mjs"
  assert_tarball "$client_tgz" "package/dist/forum/core/index.js"
  assert_tarball "$client_tgz" "package/dist/forum/vue/index.js"

  local app_dir
  app_dir="$(mktemp -d "${WORK_ROOT}/typescript-chat.XXXXXX")"
  log "disposable consumer ${app_dir}"

  (
    cd "$app_dir"
    npm init -y >/dev/null
    npm install "$client_tgz"
    node --input-type=module -e "const p=import.meta.resolve('@axiomasoft/chatom'); if (p.includes('/packages/core/')) process.exit(1);"
    node --input-type=module -e 'import { readFileSync } from "node:fs"; const manifest=JSON.parse(readFileSync(new URL(import.meta.resolve("@axiomasoft/chatom/package.json")), "utf8")); if (JSON.stringify(manifest.exports).includes("require")) throw new Error("CJS export in @axiomasoft/chatom");'
    cp "$SCENARIO" ./scenarios.mjs
    node ./scenarios.mjs > "${app_dir}/report.json"
    node --input-type=module -e "const c=await import('@axiomasoft/chatom'); const f=await import('@axiomasoft/chatom/forum'); if (typeof c.ChatomClient !== 'function' || typeof f.ForumClient !== 'function') process.exit(1);"
  )

  local subpaths_dir
  subpaths_dir="$(mktemp -d "${WORK_ROOT}/typescript-subpaths.XXXXXX")"
  log "subpath consumers ${subpaths_dir}"
  run_subpath_consumers "$client_tgz" "$subpaths_dir"

  php -r '
    $app = $argv[1];
    $artifacts = $argv[2];
    $outDir = $argv[3];
    $subpaths = $argv[4];
    $report = json_decode(file_get_contents($app."/report.json"), true, 512, JSON_THROW_ON_ERROR);
    $graph = json_decode(file_get_contents($subpaths."/graph.json"), true, 512, JSON_THROW_ON_ERROR);
    $hashes = [];
    foreach (glob($artifacts."/*.tgz") ?: [] as $tgz) {
      $hashes[basename($tgz)] = hash_file("sha256", $tgz);
    }
    $receipt = [
      "row_id" => "typescript-forum-npm-pack",
      "status" => "green",
      "expect" => "green",
      "observed_at" => gmdate("c"),
      "node" => trim((string) shell_exec("node -v")),
      "npm" => trim((string) shell_exec("npm -v")),
      "command" => "scripts/test-typescript-reference-consumer.sh",
      "artifact_sha256" => $hashes,
      "report" => $report,
      "subpaths" => $graph,
    ];
    $out = rtrim($outDir, "/")."/typescript-forum-npm-pack.json";
    file_put_contents($out, json_encode($receipt, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    fwrite(STDOUT, "receipt: {$out}\n");
  ' "$app_dir" "$ARTIFACTS" "$RECEIPTS" "$subpaths_dir"

  log "done"
}

main "$@"
