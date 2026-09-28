#!/usr/bin/env bash
# Packed TypeScript + forum consumers (P11.3). Installs only npm-pack tarballs.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ARTIFACTS="${ROOT}/var/npm-pack"
RECEIPTS="${ROOT}/tests/Consumers/TypeScript/receipts"
WORK_ROOT="${CONSUMER_WORK_ROOT:-${ROOT}/var/consumer-work}"
SCENARIO="${ROOT}/examples/typescript-chat/scenarios.mjs"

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
    pnpm --filter @axiomasoft/chatom-forum... build
    pnpm --filter @axiomasoft/chatom pack --pack-destination "$ARTIFACTS"
    pnpm --filter @axiomasoft/chatom-forum pack --pack-destination "$ARTIFACTS"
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

main() {
  require_cmd npm
  require_cmd pnpm
  require_cmd node
  require_cmd tar
  [[ -f "$SCENARIO" ]] || die "missing ${SCENARIO}"

  mkdir -p "$WORK_ROOT" "$RECEIPTS"
  pack_workspace

  local client_tgz forum_tgz
  client_tgz="${ARTIFACTS}/axiomasoft-chatom-1.0.0-rc.1.tgz"
  forum_tgz="${ARTIFACTS}/axiomasoft-chatom-forum-1.0.0-rc.1.tgz"
  [[ -f "$client_tgz" ]] || die "missing client tarball"
  [[ -f "$forum_tgz" ]] || die "missing forum tarball"
  assert_tarball "$client_tgz" "package/dist/core/index.js"
  assert_tarball "$client_tgz" "package/dist/vue/index.js"
  assert_tarball "$client_tgz" "package/dist/react/index.js"
  assert_tarball "$client_tgz" "package/dist/widget/chatom-widget.mjs"
  assert_tarball "$forum_tgz" "package/dist/core/index.js"
  assert_tarball "$forum_tgz" "package/dist/vue/index.js"

  local app_dir
  app_dir="$(mktemp -d "${WORK_ROOT}/typescript-chat.XXXXXX")"
  log "disposable consumer ${app_dir}"

  (
    cd "$app_dir"
    npm init -y >/dev/null
    npm install "$client_tgz" "$forum_tgz"
    node --input-type=module -e "const p=import.meta.resolve('@axiomasoft/chatom'); if (p.includes('/packages/core/')) process.exit(1);"
    node --input-type=module -e 'import { readFileSync } from "node:fs"; for (const name of ["@axiomasoft/chatom", "@axiomasoft/chatom-forum"]) { const manifest=JSON.parse(readFileSync(new URL(import.meta.resolve(name+"/package.json")), "utf8")); if (JSON.stringify(manifest.exports).includes("require")) throw new Error("CJS export in "+name); }'
    cp "$SCENARIO" ./scenarios.mjs
    node ./scenarios.mjs > "${app_dir}/report.json"
    node --input-type=module -e "const c=await import('@axiomasoft/chatom'); const f=await import('@axiomasoft/chatom-forum'); if (typeof c.ChatomClient !== 'function' || typeof f.ForumClient !== 'function') process.exit(1);"
  )

  php -r '
    $app = $argv[1];
    $artifacts = $argv[2];
    $outDir = $argv[3];
    $report = json_decode(file_get_contents($app."/report.json"), true, 512, JSON_THROW_ON_ERROR);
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
    ];
    $out = rtrim($outDir, "/")."/typescript-forum-npm-pack.json";
    file_put_contents($out, json_encode($receipt, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    fwrite(STDOUT, "receipt: {$out}\n");
  ' "$app_dir" "$ARTIFACTS" "$RECEIPTS"

  log "done"
}

main "$@"
