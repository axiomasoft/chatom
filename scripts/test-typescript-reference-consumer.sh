#!/usr/bin/env bash
# Packed TypeScript + forum consumers install core and companion pnpm-pack tarballs.
# Each fixture imports one public entry, is type-checked with tsc and bundled with esbuild.
# Headless entries reach no framework/transport; companion entries reach no sibling package.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ARTIFACTS=''
RECEIPTS="${CONSUMER_TS_RECEIPTS_ROOT:-${ROOT}/tests/Consumers/TypeScript/receipts}"
WORK_ROOT="${CONSUMER_WORK_ROOT:-${ROOT}/var/consumer-work}"
# shellcheck source=scripts/consumer-workspace.sh
source "${ROOT}/scripts/consumer-workspace.sh"
SCENARIO="${ROOT}/examples/typescript-chat/scenarios.mjs"
SUBPATH_FIXTURES="${ROOT}/tests/Consumers/TypeScript/fixtures/packed"
PACKAGE_NAMES=(chatom chatom-attachments chatom-poll chatom-voice-message chatom-forum)
TARBALLS=()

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
    pnpm --filter @axiomasoft/chatom --filter @axiomasoft/chatom-attachments --filter @axiomasoft/chatom-poll --filter @axiomasoft/chatom-voice-message --filter @axiomasoft/chatom-forum build
    local name
    for name in "${PACKAGE_NAMES[@]}"; do
      pnpm --filter "@axiomasoft/${name}" pack --pack-destination "$ARTIFACTS"
    done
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
  local app_dir="$1"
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
    npm install --no-audit --no-fund "${TARBALLS[@]}" "vue@${vue}" "react@${react}" "react-dom@${react}" \
      "@types/react@${types_react}" "@types/react-dom@${types_react_dom}" "typescript@${typescript}" "esbuild@${esbuild}"
    npx --no-install tsc -p tsconfig.json
    node check-graph.mjs > graph.json
  ) || die "subpath consumers failed; see ${app_dir}/graph.json"
}

main() {
  trap 'exit 143' INT TERM
  trap consumer_work_on_exit EXIT
  require_cmd npm
  require_cmd pnpm
  require_cmd node
  require_cmd tar
  [[ -f "$SCENARIO" ]] || die "missing ${SCENARIO}"

  mkdir -p "$WORK_ROOT" "$RECEIPTS"
  WORK_ROOT="$(cd "$WORK_ROOT" && pwd -P)"
  ARTIFACTS="$(mktemp -d "${WORK_ROOT}/npm-artifacts.XXXXXX")"
  consumer_work_track "$ARTIFACTS"
  pack_workspace

  local name tgz
  for name in "${PACKAGE_NAMES[@]}"; do
    tgz="${ARTIFACTS}/axiomasoft-${name}-1.0.0.tgz"
    [[ -f "$tgz" ]] || die "missing ${name} tarball"
    TARBALLS+=("$tgz")
  done
  local client_tgz="${TARBALLS[0]}"
  local forum_tgz="${ARTIFACTS}/axiomasoft-chatom-forum-1.0.0.tgz"
  assert_tarball "$client_tgz" "package/dist/core/index.js"
  assert_tarball "$client_tgz" "package/dist/vue/index.js"
  assert_tarball "$client_tgz" "package/dist/react/index.js"
  assert_tarball "$client_tgz" "package/dist/widget/chatom-widget.mjs"
  assert_tarball "$forum_tgz" "package/dist/headless/index.js"
  assert_tarball "$forum_tgz" "package/dist/headless/index.d.ts"
  assert_tarball "$forum_tgz" "package/dist/vue/index.js"
  assert_tarball "$forum_tgz" "package/dist/vue/index.d.ts"
  assert_tarball "$forum_tgz" "package/dist/vue/style.css"
  for name in attachments poll voice-message; do
    assert_tarball "${ARTIFACTS}/axiomasoft-chatom-${name}-1.0.0.tgz" "package/dist/vue/index.js"
    assert_tarball "${ARTIFACTS}/axiomasoft-chatom-${name}-1.0.0.tgz" "package/dist/react/index.js"
  done
  assert_tarball "${ARTIFACTS}/axiomasoft-chatom-attachments-1.0.0.tgz" "package/dist/headless/index.js"

  local app_dir
  app_dir="$(mktemp -d "${WORK_ROOT}/typescript-chat.XXXXXX")"
  consumer_work_track "$app_dir"
  log "disposable consumer ${app_dir}"

  (
    cd "$app_dir"
    npm init -y >/dev/null
    npm install --no-audit --no-fund "$client_tgz" "$forum_tgz"
    node --input-type=module -e 'import { readFileSync, lstatSync } from "node:fs";
      for (const name of ["@axiomasoft/chatom", "@axiomasoft/chatom-forum"]) {
        if (lstatSync(`node_modules/${name}`).isSymbolicLink()) throw new Error(`linked package: ${name}`);
        const manifest = JSON.parse(readFileSync(new URL(import.meta.resolve(`${name}/package.json`)), "utf8"));
        if (JSON.stringify(manifest).includes("workspace:")) throw new Error(`workspace protocol in ${name}`);
        if (JSON.stringify(manifest.exports).includes("require")) throw new Error(`CJS export in ${name}`);
      }
      const core = JSON.parse(readFileSync(new URL(import.meta.resolve("@axiomasoft/chatom/package.json")), "utf8"));
      if (Object.keys(core.exports).some((key) => /^\.\/(forum|attachments|poll|voice-message)(\/|$)/.test(key))) throw new Error("companion export in core");'
    cp "$SCENARIO" ./scenarios.mjs
    node ./scenarios.mjs > "${app_dir}/report.json"
    node --input-type=module -e "const c=await import('@axiomasoft/chatom'); const f=await import('@axiomasoft/chatom-forum'); if (typeof c.ChatomClient !== 'function' || typeof f.ForumClient !== 'function') process.exit(1);"
  )

  local subpaths_dir
  subpaths_dir="$(mktemp -d "${WORK_ROOT}/typescript-subpaths.XXXXXX")"
  consumer_work_track "$subpaths_dir"
  log "subpath consumers ${subpaths_dir}"
  run_subpath_consumers "$subpaths_dir"

  php -r '
    $app = $argv[1];
    $artifacts = $argv[2];
    $outDir = $argv[3];
    $subpaths = $argv[4];
    $report = json_decode(file_get_contents($app."/report.json"), true, 512, JSON_THROW_ON_ERROR);
    $graph = json_decode(file_get_contents($subpaths."/graph.json"), true, 512, JSON_THROW_ON_ERROR);
    $hashes = [];
    foreach (array_slice($argv, 5) as $tgz) {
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
  ' "$app_dir" "$ARTIFACTS" "$RECEIPTS" "$subpaths_dir" "${TARBALLS[@]}"

  log "done"
}

main "$@"
